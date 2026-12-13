<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use CodeMode\ErrorType;
use CodeMode\Process\Session;
use CodeMode\RunError;
use CodeMode\RunResult;
use CodeMode\Sandbox\Adapters\DockerCliInstance;
use CodeMode\Sandbox\Contracts\SandboxInstance;
use CodeMode\Sandbox\Exceptions\SandboxGone;
use CodeMode\Sandbox\Exceptions\SandboxLimit;
use CodeMode\Sandbox\ExecResult;
use CodeMode\Sandbox\SandboxSpec;

/**
 * @internal One engine run for each round, all in one exec (RoundRunner). The input of a round is the run
 * message and the result lines of the journal. The engine replays the
 * recorded calls (same nowMs, same seed), sends its new calls, and sees EOF
 * when it waits for them. The host runs the new calls, adds them to the
 * journal, and starts the next round.
 *
 * Time (rule 8.2): only the start of the first round is runner start. Later
 * rounds, the replay of earlier calls included, count in timeoutMs.
 */
final class ReplayBridge
{
    /** Input in the environment (never in an argv), the engine as the run's user. */
    private const OWN_INLINE = '{ printf "%s" "$CM_IN"; } | { unset CM_IN; exec "$CM_ENGINE"; }';

    /** Input in a file of the run's own directory; the round removes the directory. */
    private const OWN_FILE = '"$CM_ENGINE" --input "$CM_FILE"; s=$?; rm -rf -- "${CM_FILE%/*}" 2>/dev/null; exit $s';

    /** Shared sandbox user: input in a file with a name prefix. */
    private const SHARED_FILE = '"$1" --input "$0"; s=$?; rm -f -- "$0" 2>/dev/null; exit $s';

    private const FULL = 'Message limit exceeded: replay sends every tool result of the run again in each round, and they need more than the 16 MiB inbox of the sandbox.';

    /** @param  array<string, int|float>  $stats */
    public static function run(SandboxInstance $box, RunContext $ctx, array $stats, ?Journal $journal = null): RunResult
    {
        $journal ??= new Journal;
        // One exec for all rounds when the backend has it; else one exec for each round.
        $runner = $box instanceof DockerCliInstance && $ctx->user !== null ? $box->roundRunner(self::prefix($box, $ctx), $ctx->user) : null;
        $rounds = 0;
        $writeMs = 0.0;
        $execMs = 0.0;
        $writes = 0;
        try {
            while (true) {
                $rounds++;
                $round = self::round($box, $ctx, $journal, $runner, [
                    ...$stats,
                    'rounds' => $rounds,
                    'writes' => $writes,
                    'writeMs' => round($writeMs, 2),
                    'execMs' => round($execMs, 2),
                ]);
                $writeMs += $round['writeMs'];
                $writes += $round['writeMs'] > 0 ? 1 : 0;
                $execMs += $round['execMs'];
                if ($round['result'] !== null) {
                    return $round['result'];
                }
            }
        } catch (SandboxGone $e) {
            $ctx->toolCalls = $journal->count();

            throw $e;
        } finally {
            $runner?->stop();
            $box->release(self::prefix($box, $ctx));
        }
    }

    /**
     * One round. Returns a RunResult when the run ended, or null when it
     * waits for the calls that this round added to the journal.
     *
     * @param  array<string, int|float>  $stats  for the RunResult of the last round
     *
     * @return array{result: RunResult|null, writeMs: float, execMs: float}
     */
    public static function round(SandboxInstance $box, RunContext $ctx, Journal $journal, ?RoundRunner $runner = null, array $stats = []): array
    {
        $user = $ctx->user;
        $own = $user !== null && $box->privateEnv();
        $known = $journal->count();
        // Shared user: one file for each round (each round adds calls, so $known differs). An exec
        // that was stopped can go on and remove its own file late; it must not hit the next one.
        $file = $own ? self::prefix($box, $ctx).'0.in' : self::prefix($box, $ctx).'r'.$known.'.in';
        $session = $ctx->session();
        $tools = new ReplayTools($ctx->bridge, $journal);
        $lines = new Lines;
        $buffer = '';
        $stderr = '';
        $mismatch = null;

        $onOutput = function (string $stream, string $chunk) use ($session, $ctx, $tools, $lines, $journal, &$buffer, &$stderr, &$mismatch): void {
            if ($stream === 'stderr') {
                if (strlen($stderr) < 8_192) {
                    $stderr .= substr($chunk, 0, 8_192 - strlen($stderr));
                }

                return;
            }
            if ($session->ended() || $mismatch !== null) {
                throw new StopExec;
            }
            $buffer .= $chunk;
            while (! $session->ended() && $mismatch === null && ($pos = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $pos);
                $buffer = (string) substr($buffer, $pos + 1);
                // The engine writes `{"n":…,"t":"call","id":N,` in this order (main.rs).
                $tools->id = preg_match('/^\{"n":"[0-9a-f]+","t":"call","id":(\d+),/', $line, $m) === 1 ? (int) $m[1] : null;
                try {
                    $session->receive($line, $tools);
                } catch (ReplayMismatch $e) {
                    $mismatch = $e->getMessage();

                    throw new StopExec;
                }
                $ctx->observe($session);
                foreach ($lines->drain($session) as $result) {
                    $id = preg_match('/^\{"t":"result","id":(\d+),/', $result, $m) === 1 ? (int) $m[1] : null;
                    if ($id !== null && ! isset($journal->entries[$id])) {
                        $fresh = $tools->fresh[$id] ?? null;
                        $journal->entries[$id] = ['name' => $fresh['name'] ?? null, 'args' => $fresh['args'] ?? null, 'line' => $result];
                    }
                }
            }
            if (! $session->ended() && strlen($buffer) > $ctx->maxLineBytes) {
                $session->fail(ErrorType::Limit, Session::lineMessage($ctx->maxLineBytes));
            }
            if ($session->ended()) {
                throw new StopExec;
            }
        };

        // Round 1: the whole timeoutMs. A later round: the time left of the run.
        $input = $ctx->runMessage($ctx->programStarted() ? $ctx->remainingMs() : null).$journal->lines();
        $writeMs = 0.0;
        $env = [];
        if ($runner !== null) {
            if (strlen($input) > SandboxSpec::WORKSPACE_BYTES - 1_048_576) {
                $session->fail(ErrorType::Limit, self::FULL);

                return ['result' => Finish::result($session, $ctx, null, '', false, $stats, box: $box, toolCalls: $journal->count()), 'writeMs' => 0.0, 'execMs' => 0.0];
            }
            $t = hrtime(true);
            try {
                $result = $runner->round($input, $ctx->hardDeadline(), $onOutput);
            } catch (StopExec) {
                $result = new ExecResult;
            } catch (SandboxGone $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                if (! $box->alive()) {
                    throw new SandboxGone('The sandbox is gone or stopped: '.$e->getMessage(), 0, $e);
                }

                throw $e;
            }

            return self::after($session, $ctx, $journal, $known, $mismatch, $buffer, $onOutput, $result, $stderr.$result->stderr, $stats, $box, 0.0, (hrtime(true) - $t) / 1e6);
        }
        try {
            if ($own && strlen($input) <= $box->inlineLimit()) {
                // Small input travels in the exec's environment and reaches the engine's stdin through a pipe.
                $env = ['CM_IN' => $input, 'CM_ENGINE' => $box->spec()->engine];
                $argv = ['sh', '-c', self::OWN_INLINE];
            } else {
                $t = hrtime(true);
                $box->write($file, $input, $user, max(1.0, ($ctx->hardDeadline() - $t) / 1e9));
                $writeMs = (hrtime(true) - $t) / 1e6;
                if ($own) {
                    $env = ['CM_FILE' => $file, 'CM_ENGINE' => $box->spec()->engine];
                    $argv = ['sh', '-c', self::OWN_FILE];
                } else {
                    $argv = ['sh', '-c', self::SHARED_FILE, $file, $box->spec()->engine];
                }
            }
        } catch (SandboxLimit) {
            $session->fail(ErrorType::Limit, self::FULL);

            return ['result' => Finish::result($session, $ctx, null, '', false, $stats, box: $box, toolCalls: $journal->count()), 'writeMs' => $writeMs, 'execMs' => 0.0];
        }
        $t = hrtime(true);
        try {
            $result = $box->exec($argv, $ctx->execSeconds(), $onOutput, $env, $user);
        } catch (StopExec) {
            $result = new ExecResult;
        } catch (SandboxLimit $e) {
            $session->fail(ErrorType::Limit, $e->getMessage());
            $result = new ExecResult;
        }
        $execMs = (hrtime(true) - $t) / 1e6;

        return self::after($session, $ctx, $journal, $known, $mismatch, $buffer, $onOutput, $result, $stderr, $stats, $box, $writeMs, $execMs);
    }

    /**
     * The end of a round: the next round, or the RunResult.
     *
     * @param  array<string, int|float>  $stats
     * @return array{result: RunResult|null, writeMs: float, execMs: float}
     */
    private static function after(Session $session, RunContext $ctx, Journal $journal, int $known, ?string &$mismatch, string &$buffer, \Closure $onOutput, ExecResult $result, string $stderr, array $stats, SandboxInstance $box, float $writeMs, float $execMs): array
    {
        if (! $session->ended() && $mismatch === null && $buffer !== '') {
            try {
                $onOutput('stdout', "\n");
            } catch (StopExec) {
                // done
            }
        }

        if ($mismatch !== null) {
            // The program made other calls than the journal holds: it is not deterministic (rule 9.1 pins the inputs).
            return ['result' => RunResult::failure(new RunError(ErrorType::Runtime, $mismatch), $ctx->inputs, $session->logs, $journal->count(), $ctx->durationMs(), [...$stats, 'replayMismatch' => 1]), 'writeMs' => $writeMs, 'execMs' => $execMs];
        }

        // A later round ran with the time that was left: name the time limit of the run (rule 8.2).
        if ($known > 0 && $session->outcome?->error?->type === ErrorType::Limit && str_starts_with($session->outcome->error->message, 'Time limit exceeded')) {
            $session = self::timedOut($ctx, $session);
        }
        $waiting = $session->stdinClosed && $journal->count() > $known;
        if ($waiting && hrtime(true) < $ctx->programDeadline()) {
            return ['result' => null, 'writeMs' => $writeMs, 'execMs' => $execMs];
        }
        if ($waiting) {
            $session = self::timedOut($ctx, $session);
        }

        return ['result' => Finish::result($session, $ctx, $result->exitCode, $stderr, $result->timedOut, $stats, box: $box, toolCalls: $journal->count()), 'writeMs' => $writeMs, 'execMs' => $execMs];
    }

    /** Where the files of this run live: a directory of the run's user, or a name prefix. */
    private static function prefix(SandboxInstance $box, RunContext $ctx): string
    {
        return $box->scratch().'cm-'.$ctx->runId.($ctx->user !== null && $box->privateEnv() ? '/' : '.');
    }

    private static function timedOut(RunContext $ctx, Session $old): Session
    {
        $session = $ctx->session();
        $session->fail(ErrorType::Limit, $session->timeMessage());
        $session->toolCalls = $old->toolCalls;
        $session->logs = $old->logs;

        return $session;
    }
}
