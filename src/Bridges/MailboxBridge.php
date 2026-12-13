<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Process\Session;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Sandbox\Adapters\DockerCliInstance;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Contracts\SandboxInstance;
use CodeMode\Sandbox\Exceptions\SandboxLimit;
use CodeMode\Sandbox\ExecResult;
use CodeMode\Sandbox\SandboxRunner;
use RuntimeException;
use Throwable;

/**
 * @internal One exec for the whole run. The engine runs with
 * `--inbox <prefix>`: it reads `<prefix>0.in` (the run message), then
 * `<prefix>1.in`, ... (results), and removes each file once read. Its calls
 * come back on stdout, streamed (onOutput). For each call the host runs the
 * tool and writes the next file.
 *
 * The prefix is a directory of the run's own user (mode 0700), and the run
 * message, the prefix and the engine path travel in the environment of the
 * exec, never in an argv.
 */
final class MailboxBridge
{
    /** Per-run directory: the exec makes it (when the run message is inline), runs the engine, removes it. */
    private const OWN = 'p=$CM_PREFIX; d=${p%/}; '
        .'if [ -n "$CM_RUN" ]; then mkdir -m 700 "$d" && printf "%s" "$CM_RUN" > "${p}0.in" || exit 90; fi; '
        .'unset CM_RUN; "$CM_ENGINE" --inbox "$p"; s=$?; rm -rf -- "$d" 2>/dev/null; exit $s';

    /** Shared sandbox user (a backend with no user for each run): files with a name prefix; the run message was written first. */
    private const SHARED = 'for f in "${0%cm-*}"cm-*; do case "$f" in "$0"*) ;; *) rm -f -- "$f";; esac; done 2>/dev/null; '
        .'"$1" --inbox "$0"; s=$?; rm -f -- "$0"* 2>/dev/null; exit $s';

    /** @param  array<string, int|float>  $stats */
    public static function run(SandboxInstance $box, RunContext $ctx, array $stats): RunResult
    {
        $user = $ctx->user;
        $own = $user !== null && $box->privateEnv();
        $prefix = $box->scratch().'cm-'.$ctx->runId.($own ? '/' : '.');
        $session = $ctx->session();
        $lines = new Lines;
        $next = 1;
        $buffer = '';
        $stderr = '';
        $ended = false;
        $writes = 0;
        $writeMs = 0.0;
        $writeFailed = null;

        // One writer exec for the run's results; a backend without it writes each file with its own exec.
        $writer = $box instanceof DockerCliInstance && $own ? $box->writer($prefix, $user) : null;
        $put = function (string $name, string $contents) use ($box, $ctx, $prefix, $user, $writer, &$writes, &$writeMs): void {
            $t = hrtime(true);
            if ($writer !== null && $name !== '0.in') {
                self::send($writer, $name."\t".rtrim($contents, "\n")."\n", $ctx);
            } else {
                $box->write($prefix.$name, $contents, $user, max(1.0, ($ctx->hardDeadline() - $t) / 1e9));
            }
            $writes++;
            $writeMs += (hrtime(true) - $t) / 1e6;
        };
        // A host-side end: EOF for the engine, so that it stops now. When the inbox is full, make room first.
        $end = function () use ($put, $box, $prefix, $user, $own, &$ended): void {
            if ($ended) {
                return;
            }
            $ended = true;
            try {
                $put('end', "\n");
            } catch (Throwable) {
                try {
                    $own
                        ? $box->exec(['sh', '-c', 'p=$CM_PREFIX; rm -f -- "$p"[0-9]*.in; : > "${p}end"'], 5, null, ['CM_PREFIX' => $prefix], $user)
                        : $box->exec(['sh', '-c', 'rm -f -- "$0"[0-9]*.in; : > "$0"end', $prefix], 5);
                } catch (Throwable) {
                    // The sandbox is gone; its own timeout ends the engine.
                }
            }
        };

        $onOutput = function (string $stream, string $chunk) use ($session, $ctx, $lines, $put, $end, &$next, &$buffer, &$stderr, &$writeFailed): void {
            if ($stream === 'stderr') {
                if (strlen($stderr) < 8_192) {
                    $stderr .= substr($chunk, 0, 8_192 - strlen($stderr));
                }

                return;
            }
            if ($session->ended()) {
                throw new StopExec;
            }
            $buffer .= $chunk;
            while (! $session->ended() && ($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = (string) substr($buffer, $pos + 1);
                $session->receive($line, $ctx->bridge);
                $ctx->observe($session);
                $ctx->toolCalls = $session->toolCalls;
                foreach ($lines->drain($session) as $result) {
                    if ($session->ended()) {
                        break;
                    }
                    try {
                        $put(($next++).'.in', $result);
                    } catch (SandboxLimit $e) {
                        $session->fail(ErrorType::Limit, $e->getMessage());
                    } catch (Throwable $e) {
                        // The engine may have ended already (a call it did not await): then its done
                        // line follows and decides. If it still waits, the end file stops it.
                        $writeFailed ??= $e;
                        $end();
                    }
                }
            }
            if (! $session->ended() && strlen($buffer) > $ctx->maxLineBytes) {
                $session->fail(ErrorType::Limit, Session::lineMessage($ctx->maxLineBytes));
            }
            if ($session->ended()) {
                if (! $session->done) {
                    $end();
                }
                throw new StopExec;
            }
        };

        $runMessage = $ctx->runMessage();
        $env = [];
        if ($own) {
            $env = ['CM_PREFIX' => $prefix, 'CM_ENGINE' => $box->spec()->engine];
            if (strlen($runMessage) <= $box->inlineLimit()) {
                // The run message travels in the exec's environment: one sandbox call less.
                $env['CM_RUN'] = $runMessage;
            } else {
                $put('0.in', $runMessage);
            }
            $argv = ['sh', '-c', self::OWN];
        } else {
            $put('0.in', $runMessage);
            $argv = ['sh', '-c', self::SHARED, $prefix, $box->spec()->engine];
        }
        $t = hrtime(true);
        try {
            $result = $box->exec($argv, $ctx->execSeconds(), $onOutput, $env, $user);
        } catch (StopExec) {
            $result = new ExecResult;
        } catch (SandboxLimit $e) {
            $session->fail(ErrorType::Limit, $e->getMessage());
            $end();
            $result = new ExecResult;
        } catch (Throwable $e) {
            try {
                $end();
            } catch (Throwable) {
                // The sandbox is gone; its own timeout ends the engine.
            }
            if ($writer !== null) {
                Proc::kill($writer[0], $writer[1]);
            }
            $box->release($prefix);
            throw $e;
        }
        $execMs = (hrtime(true) - $t) / 1e6;
        if ($writer !== null) {
            Proc::kill($writer[0], $writer[1], graceful: true);
            $writer = null;
        }
        $box->release($prefix);
        if (! $session->ended() && $buffer !== '') {
            try {
                $onOutput('stdout', "\n");
            } catch (StopExec) {
                // done
            }
        }
        if ($writeFailed !== null && self::waitedForHost($session)) {
            // A result could not reach an engine that waited for it: a fault of the sandbox or of
            // the host, never of the program. (With no outcome, Finish asks whether the sandbox is gone.)
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Lost, 'cannot write a tool result into the sandbox: '.$writeFailed->getMessage(), $session->toolCalls, $writeFailed);
        }

        return Finish::result($session, $ctx, $result->exitCode, $stderr, $result->timedOut, [
            ...$stats,
            'writes' => $writes,
            'writeMs' => round($writeMs, 2),
            'execMs' => round($execMs, 2),
        ], box: $box);
    }

    /**
     * Write one line to the writer exec, within the run's time.
     *
     * @param  array{0: resource, 1: array<int, resource>}  $writer
     */
    private static function send(array $writer, string $line, RunContext $ctx): void
    {
        $pipe = $writer[1][0];
        stream_set_blocking($pipe, false);
        for ($done = 0, $length = strlen($line); $done < $length;) {
            if (hrtime(true) >= $ctx->hardDeadline()) {
                throw new RuntimeException('the writer in the sandbox did not take a tool result in time');
            }
            set_error_handler(static fn (): bool => true);
            try {
                $n = fwrite($pipe, substr($line, $done, 65_536));
            } finally {
                restore_error_handler();
            }
            if ($n === false) {
                throw new RuntimeException('the writer in the sandbox ended: '.trim((string) stream_get_contents($writer[1][2])));
            }
            if ($n === 0) {
                $write = [$pipe];
                $none = null;
                @stream_select($none, $write, $none, 0, 50_000);
            }
            $done += $n;
        }
    }

    /** The engine ended because its input ended while the program waited for a result. */
    private static function waitedForHost(Session $session): bool
    {
        return $session->stdinClosed;
    }
}
