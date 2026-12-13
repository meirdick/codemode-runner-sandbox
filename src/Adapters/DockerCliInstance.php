<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Adapters;

use Closure;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Bridges\RoundRunner;
use CodeMode\Sandbox\Contracts\SandboxInstance;
use CodeMode\Sandbox\Exceptions\SandboxGone;
use CodeMode\Sandbox\Exceptions\SandboxLimit;
use CodeMode\Sandbox\ExecResult;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Sandbox\SandboxSpec;

/** One container of the mailbox or replay bridge. */
final class DockerCliInstance implements SandboxInstance
{
    /**
     * Write a file as the run's user, in the run's own directory. Only the run
     * message (0.in) may make the directory (mode 0700); a later file needs it
     * to exist and to belong to the user, so a late write after the end of a
     * run fails and leaves nothing.
     */
    public const WRITE_OWN = 'f=$CM_FILE; d=${f%/*}; if [ ! -d "$d" ]; then case "$f" in */0.in) mkdir -m 700 "$d" || exit 1;; *) echo "$d is gone" >&2; exit 1;; esac; fi; [ -O "$d" ] || { echo "$d does not belong to this run" >&2; exit 1; }; cat > "$f"';

    private bool $stopped = false;

    private readonly float $startedAt;

    public function __construct(
        private readonly string $binary,
        private readonly string $name,
        private readonly SandboxSpec $spec,
        private readonly ?HostWatchdog $watchdog = null,
        private readonly bool $podman = false,
    ) {
        $this->startedAt = microtime(true);
    }

    public function id(): string
    {
        return $this->name;
    }

    public function spec(): SandboxSpec
    {
        return $this->spec;
    }

    public function scratch(): string
    {
        return rtrim($this->spec->workdir, '/').'/';
    }

    public function privateEnv(): bool
    {
        // `docker exec -e NAME` takes the value from the client's environment: no value in any argv.
        return true;
    }

    public function inlineLimit(): int
    {
        return 65_536;
    }

    public function runUser(): string
    {
        // Rootful docker without userns-remap: container uids are host uids. Pick uids far above
        // the range of real users. Rootless podman maps only about 65,536 uids.
        $uid = $this->podman ? random_int(10_000, 60_000) : 2_000_000_000 + random_int(0, 16_777_215);

        return "{$uid}:{$uid}";
    }

    public function exec(array $argv, int $timeoutSeconds, ?Closure $onOutput = null, array $env = [], ?string $user = null): ExecResult
    {
        // `timeout` inside the container: killing the docker client does not stop the command.
        $result = Proc::run(
            [$this->binary, 'exec', ...self::userFlags($user), ...self::envFlags($env), $this->name, 'timeout', '-s', 'KILL', (string) max(1, $timeoutSeconds), ...$argv],
            onOutput: $onOutput,
            timeoutSeconds: $timeoutSeconds + 5,
            env: [...Proc::environment(), ...$env],
        );
        $this->ensureRunning($result);

        return $result;
    }


    public function write(string $path, string $contents, ?string $user = null, float $timeoutSeconds = 30.0): void
    {
        $script = $user !== null ? self::WRITE_OWN : 'cat > "$CM_FILE"';
        $result = Proc::run(
            [$this->binary, 'exec', '-i', ...self::userFlags($user), '-e', 'CM_FILE', $this->name, 'sh', '-c', $script],
            input: $contents,
            timeoutSeconds: $timeoutSeconds,
            env: [...Proc::environment(), 'CM_FILE' => $path],
        );
        $this->ensureRunning($result);
        if ($result->exitCode !== 0) {
            if (stripos($result->stderr, 'No space left') !== false) {
                throw new SandboxLimit(self::fullMessage());
            }
            if ($result->timedOut) {
                throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, sprintf('cannot write %s into the sandbox: no answer within %.1f s', $path, $timeoutSeconds));
            }
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, "cannot write {$path} into the sandbox: ".trim($result->stderr));
        }
    }

    public function read(string $path, float $timeoutSeconds = 30.0): string
    {
        $result = Proc::run([$this->binary, 'exec', $this->name, 'cat', '--', $path], timeoutSeconds: $timeoutSeconds, env: Proc::environment());
        $this->ensureRunning($result);
        if ($result->exitCode !== 0) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, "cannot read {$path} from the sandbox: ".trim($result->stderr));
        }

        return $result->stdout;
    }

    public function release(string $prefix): void
    {
        // The exec command removed the files.
    }

    public function alive(): bool
    {
        $result = Proc::run([$this->binary, 'inspect', '-f', '{{.State.Running}}', $this->name], timeoutSeconds: 10, env: Proc::environment());

        return $result->exitCode === 0 && trim($result->stdout) === 'true';
    }

    public function age(): float
    {
        return microtime(true) - $this->startedAt;
    }

    public function stop(): void
    {
        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $result = Proc::run([$this->binary, 'rm', '-f', $this->name], timeoutSeconds: 15, env: Proc::environment());
        $removed = ! $result->timedOut && ($result->exitCode === 0 || SandboxGone::matches($result->stderr));
        // Removed: the watchdog exits. Not removed (a daemon that does not answer): the watchdog keeps trying, in the background.
        $removed ? $this->watchdog?->release() : $this->watchdog?->fire();
    }

    public function __destruct()
    {
        try {
            $this->stop();
        } catch (\Throwable) {
            // A destructor must not throw; the watchdog removes the container.
        }
    }

    /**
     * Start one exec that writes inbox files for the rest of the run: each line
     * `<name>\t<line>` from the host becomes the file `$CM_PREFIX<name>` with
     * `<line>\n`. One exec for the run instead of one exec for each tool result
     * (65 ms with docker, 120 ms with podman). A JSON line has no raw tab.
     *
     * @return array{0: resource, 1: array<int, resource>}
     */
    public function writer(string $prefix, ?string $user = null): array
    {
        $script = 'BEGIN { p = ENVIRON["CM_PREFIX"] } { i = index($0, "\t"); f = p substr($0, 1, i - 1); printf "%s\n", substr($0, i + 1) > f; close(f) }';
        [$proc, $pipes] = Proc::open([$this->binary, 'exec', '-i', ...self::userFlags($user), '-e', 'CM_PREFIX', $this->name, 'awk', $script], ['CM_PREFIX' => $prefix]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return [$proc, $pipes];
    }

    /** Start the exec that runs all rounds of a replay run (RoundRunner). */
    public function roundRunner(string $prefix, ?string $user = null): RoundRunner
    {
        [$proc, $pipes] = Proc::open([$this->binary, 'exec', '-i', ...self::userFlags($user), '-e', 'CM_PREFIX', '-e', 'CM_ENGINE', $this->name, 'awk', RoundRunner::SCRIPT], ['CM_PREFIX' => $prefix, 'CM_ENGINE' => $this->spec->engine]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        return new RoundRunner([$proc, $pipes]);
    }

    /** @return array<string, mixed> `docker inspect` of the container */
    public function inspect(): array
    {
        $result = Proc::run([$this->binary, 'inspect', $this->name], env: Proc::environment());

        return json_decode($result->stdout, true)[0] ?? [];
    }

    public static function fullMessage(): string
    {
        return sprintf('Message too large: the tool results that the program has not read yet need more than the %d MiB inbox of the sandbox. Await large tool calls one by one.', intdiv(SandboxSpec::WORKSPACE_BYTES, 1_048_576));
    }

    /** @return list<string> */
    private static function userFlags(?string $user): array
    {
        return $user === null ? [] : ['-u', $user];
    }

    /**
     * `-e NAME` with no value: docker takes the value from the client's environment.
     *
     * @param  array<string, string>  $env
     * @return list<string>
     */
    private static function envFlags(array $env): array
    {
        $flags = [];
        foreach (array_keys($env) as $name) {
            $flags[] = '-e';
            $flags[] = (string) $name;
        }

        return $flags;
    }


    private function ensureRunning(ExecResult $result): void
    {
        if ($result->exitCode !== 0 && SandboxGone::matches($result->stderr)) {
            throw new SandboxGone("The sandbox {$this->name} is gone or stopped: ".trim($result->stderr));
        }
    }
}
