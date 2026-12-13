<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Adapters;

use Closure;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Sandbox\ExecResult;
use Throwable;

/**
 * @internal Run a host command (argv, no shell), stream its output, wait.
 *
 * Every command gets two guards:
 * - its binary must exist, else RunnerUnavailable names it (a missing binary
 *   would otherwise be an exit code 127 with no text);
 * - it dies with the PHP process (`setpriv --pdeathsig KILL`), so a docker
 *   client that waits on a daemon that does not answer is not left behind
 *   when PHP dies.
 */
final class Proc
{
    /** @var array<string, string> */
    private static array $resolved = [];

    private static ?array $guard = null;

    /**
     * @param  list<string>  $argv
     * @param  (Closure(string, string): void)|null  $onOutput
     * @param  int  $maxCapture  bytes of stdout and stderr kept in the result, each
     * @param  array<string, string>  $env  more variables for the command (on top of environment())
     */
    public static function run(array $argv, ?string $input = null, ?Closure $onOutput = null, float $timeoutSeconds = 60.0, int $maxCapture = 8_388_608, array $env = []): ExecResult
    {
        [$proc, $pipes] = self::open($argv, $env);
        if ($input !== null && $input !== '') {
            stream_set_blocking($pipes[0], true);
            for ($done = 0, $len = strlen($input); $done < $len;) {
                $n = @fwrite($pipes[0], substr($input, $done, 65_536));
                if ($n === false || $n === 0) {
                    break;
                }
                $done += $n;
            }
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = ['stdout' => '', 'stderr' => ''];
        $open = [1 => true, 2 => true];
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1e9);
        $timedOut = false;
        try {
            while ($open[1] || $open[2]) {
                $now = hrtime(true);
                if ($now >= $deadline) {
                    $timedOut = true;
                    break;
                }
                $read = [];
                foreach ($open as $i => $isOpen) {
                    if ($isOpen) {
                        $read[] = $pipes[$i];
                    }
                }
                $write = $except = null;
                $wait = intdiv($deadline - $now, 1000);
                if (@stream_select($read, $write, $except, intdiv($wait, 1_000_000), $wait % 1_000_000) === false) {
                    break;
                }
                foreach ($read as $stream) {
                    $i = $stream === $pipes[1] ? 1 : 2;
                    $name = $i === 1 ? 'stdout' : 'stderr';
                    $chunk = fread($stream, 65_536);
                    if (($chunk === '' || $chunk === false) && feof($stream)) {
                        $open[$i] = false;

                        continue;
                    }
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if (strlen($out[$name]) < $maxCapture) {
                        $out[$name] .= substr($chunk, 0, $maxCapture - strlen($out[$name]));
                    }
                    if ($onOutput !== null) {
                        $onOutput($name, $chunk);
                    }
                }
            }
        } catch (Throwable $e) {
            self::kill($proc, $pipes);
            throw $e;
        }

        $status = self::kill($proc, $pipes, graceful: ! $timedOut);

        return new ExecResult($out['stdout'], $out['stderr'], $status, $timedOut);
    }

    /**
     * Start a host command with pipes 0, 1 and 2, with both guards.
     *
     * @param  list<string>  $argv
     * @param  array<string, string>  $env
     * @return array{0: resource, 1: array<int, resource>}
     */
    public static function open(array $argv, array $env = []): array
    {
        $argv[0] = self::resolve($argv[0]);
        $pipes = [];
        $proc = @proc_open([...self::guard(), ...$argv], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [...self::environment(), ...$env]);
        if (! is_resource($proc)) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, "cannot start {$argv[0]}");
        }

        return [$proc, $pipes];
    }

    /**
     * The full path of a binary, or RunnerUnavailable that names it.
     */
    public static function resolve(string $binary): string
    {
        if (isset(self::$resolved[$binary])) {
            return self::$resolved[$binary];
        }
        if (str_contains($binary, '/')) {
            if (! is_file($binary) || ! is_executable($binary)) {
                throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::NotInstalled, "cannot run {$binary}: the file is not found or is not executable. Install docker or podman.");
            }

            return self::$resolved[$binary] = $binary;
        }
        $path = self::environment()['PATH'] ?? '/usr/local/bin:/usr/bin:/bin';
        foreach (explode(':', $path) as $dir) {
            $candidate = rtrim($dir === '' ? '.' : $dir, '/').'/'.$binary;
            if (is_file($candidate) && is_executable($candidate)) {
                return self::$resolved[$binary] = $candidate;
            }
        }

        throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::NotInstalled, "cannot run {$binary}: it is not found in PATH ({$path}). Install docker or podman.");
    }

    /** True when the binary exists, without an exception. */
    public static function exists(string $binary): bool
    {
        try {
            self::resolve($binary);

            return true;
        } catch (RunnerUnavailable) {
            return false;
        }
    }

    /**
     * The prefix that makes a command die with PHP. Empty when setpriv is
     * not installed, or when it has no --pdeathsig (the setpriv of BusyBox,
     * for example on Alpine): then a docker client that waits on a daemon
     * that does not answer can outlive a PHP process that dies. The probe
     * runs `setpriv --pdeathsig KILL -- true` once.
     *
     * @return list<string>
     */
    public static function guard(): array
    {
        return self::$guard ??= self::probeGuard();
    }

    /** @return list<string> */
    private static function probeGuard(): array
    {
        if (! self::exists('setpriv') || ! self::exists('true')) {
            return [];
        }
        $prefix = [self::resolve('setpriv'), '--pdeathsig', 'KILL', '--'];
        $pipes = [];
        $proc = @proc_open([...$prefix, self::resolve('true')], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, self::environment());
        if (! is_resource($proc)) {
            return [];
        }

        return proc_close($proc) === 0 ? $prefix : [];
    }

    /**
     * Forget the probed guard (a test that puts another setpriv in PATH).
     *
     * @internal
     */
    public static function resetGuard(): void
    {
        self::$guard = null;
        unset(self::$resolved['setpriv'], self::$resolved['true']);
    }

    /**
     * @param  resource  $proc
     * @param  array<int, resource>  $pipes
     */
    public static function kill($proc, array $pipes, bool $graceful = false): ?int
    {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $status = proc_get_status($proc);
        if ($status['running'] && $graceful) {
            $until = hrtime(true) + 2_000_000_000;
            while ($status['running'] && hrtime(true) < $until) {
                usleep(200);
                $status = proc_get_status($proc);
            }
        }
        if ($status['running']) {
            proc_terminate($proc, 9);
            $until = hrtime(true) + 1_000_000_000;
            while ($status['running'] && hrtime(true) < $until) {
                usleep(500);
                $status = proc_get_status($proc);
            }
        }
        proc_close($proc);
        if ($status['running']) {
            return null;
        }

        return $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
    }

    /**
     * The docker CLI needs PATH and HOME (for its config). Nothing else of
     * the host's environment goes to it.
     *
     * @return array<string, string>
     */
    public static function environment(): array
    {
        $env = [];
        foreach (['PATH', 'HOME', 'DOCKER_HOST', 'DOCKER_CONFIG', 'DOCKER_CONTEXT', 'XDG_RUNTIME_DIR', 'CONTAINER_HOST'] as $name) {
            $value = getenv($name);
            if (is_string($value)) {
                $env[$name] = $value;
            }
        }

        return $env;
    }
}
