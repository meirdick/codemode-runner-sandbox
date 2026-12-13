<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use Closure;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Exceptions\SandboxGone;
use CodeMode\Sandbox\ExecResult;
use RuntimeException;
use Throwable;

/**
 * @internal One exec for all rounds of a replay run. A busybox `awk` in the
 * container reads lines from the host:
 *
 * - `<name>\t<line>` appends `<line>` to the file `$CM_PREFIX<name>`;
 * - `!run\t<name>` closes that file, runs the engine with `--input` on it,
 *   removes it, and writes `#round <exit code>` on a line of its own.
 *
 * So a round costs no `docker exec` (65 ms with docker, 120 ms with podman).
 * The run directory is made in BEGIN, mode 0700, as the run's user.
 */
final class RoundRunner
{
    public const SCRIPT = 'BEGIN { p = ENVIRON["CM_PREFIX"]; system("mkdir -m 700 \"${CM_PREFIX%/}\"") } '
        .'{ i = index($0, "\t"); k = substr($0, 1, i - 1); v = substr($0, i + 1); '
        .'if (k == "!run") { close(p v); fflush(); system("\"$CM_ENGINE\" --input \"${CM_PREFIX}" v "\" </dev/null; s=$?; rm -f -- \"${CM_PREFIX}" v "\"; echo; echo \"#round $s\""); fflush() } '
        .'else { print v > (p k) } }';

    private const CHUNK = 65_536;

    private int $round = 0;

    private bool $dead = false;

    private string $stderr = '';

    /** @param  array{0: resource, 1: array<int, resource>}  $process */
    public function __construct(private array $process) {}

    /**
     * Run one round: write its input, then hand each stdout line of the
     * engine to $onOutput until the round ends. When $onOutput throws
     * StopExec, the later lines of the round are dropped.
     *
     * @param  Closure(string, string): void  $onOutput
     *
     * @throws SandboxGone when the container is gone
     */
    public function round(string $input, int|float $deadline, Closure $onOutput): ExecResult
    {
        if ($this->dead) {
            throw new RuntimeException('the round runner of this run has stopped');
        }
        $name = 'r'.(++$this->round).'.in';
        [$proc, $pipes] = $this->process;
        $text = '';
        foreach (explode("\n", rtrim($input, "\n")) as $line) {
            $text .= $name."\t".$line."\n";
        }
        $text .= "!run\t{$name}\n";
        $buffer = '';
        $exit = null;
        $open = [1 => true, 2 => true];
        $stopped = false;
        try {
            $this->send($text, $deadline);
            while ($exit === null) {
                if (hrtime(true) >= $deadline) {
                    $this->stop();

                    return new ExecResult('', $this->stderr, null, true);
                }
                $read = array_values(array_filter([$open[1] ? $pipes[1] : null, $open[2] ? $pipes[2] : null]));
                $none = null;
                if ($read === []) {
                    usleep(1_000);
                }
                $wait = (int) min(100_000, max(1_000, ($deadline - hrtime(true)) / 1_000));
                if ($read !== [] && @stream_select($read, $none, $none, 0, $wait) === false) {
                    break;
                }
                foreach ($read as $stream) {
                    $chunk = (string) fread($stream, self::CHUNK);
                    if ($chunk === '' && feof($stream)) {
                        $open[$stream === $pipes[1] ? 1 : 2] = false;

                        continue;
                    }
                    if ($stream === $pipes[2]) {
                        $this->stderr = substr($this->stderr.$chunk, 0, 8_192);

                        continue;
                    }
                    $buffer .= $chunk;
                    while (($pos = strpos($buffer, "\n")) !== false) {
                        $line = substr($buffer, 0, $pos);
                        $buffer = (string) substr($buffer, $pos + 1);
                        if (preg_match('/\A#round (\d+)\z/', $line, $m) === 1) {
                            $exit = (int) $m[1];

                            break;
                        }
                        if ($line !== '' && ! $stopped) {
                            try {
                                $onOutput('stdout', $line."\n");
                            } catch (StopExec) {
                                // The host needs no more lines of this round; the engine ends by itself.
                                $stopped = true;
                            }
                        }
                    }
                }
                if ($exit === null && ! proc_get_status($proc)['running']) {
                    $this->stderr .= (string) stream_get_contents($pipes[2]);
                    $this->dead = true;
                    if (SandboxGone::matches($this->stderr)) {
                        throw new SandboxGone('The sandbox is gone or stopped: '.trim($this->stderr));
                    }

                    return new ExecResult('', $this->stderr, 137, false);
                }
            }
        } catch (SandboxGone $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->stop();
            if (SandboxGone::matches($this->stderr)) {
                throw new SandboxGone('The sandbox is gone or stopped: '.trim($this->stderr), 0, $e);
            }

            throw $e;
        }

        return new ExecResult('', $this->stderr, $exit, false);
    }

    /** End the exec: close its stdin, then kill its client. */
    public function stop(): void
    {
        if (! $this->dead) {
            $this->dead = true;
            Proc::kill($this->process[0], $this->process[1]);
        }
    }

    private function send(string $text, int|float $deadline): void
    {
        $pipe = $this->process[1][0];
        stream_set_blocking($pipe, false);
        for ($done = 0, $length = strlen($text); $done < $length;) {
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('the sandbox did not take the input of a round in time');
            }
            set_error_handler(static fn (): bool => true);
            try {
                $n = fwrite($pipe, substr($text, $done, self::CHUNK));
            } finally {
                restore_error_handler();
            }
            if ($n === false) {
                $this->stderr .= (string) stream_get_contents($this->process[1][2]);
                throw new RuntimeException('the round runner in the sandbox ended: '.trim($this->stderr));
            }
            if ($n === 0) {
                $write = [$pipe];
                $none = null;
                @stream_select($none, $write, $none, 0, 50_000);
            }
            $done += $n;
        }
    }
}
