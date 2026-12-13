<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Adapters;

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Contracts\SandboxAdapter;
use CodeMode\Sandbox\Contracts\SandboxInstance;
use CodeMode\Sandbox\Image;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Sandbox\SandboxSpec;

/**
 * A sandbox is a container, driven by the docker or podman CLI.
 *
 * Every container gets: no ENTRYPOINT of the image, an init that reaps orphans (PID 1), no network, a
 * read-only root, no /tmp, no /dev/shm and no IPC objects, no capabilities,
 * no-new-privileges, a pids limit, a memory limit with no swap, a CPU limit,
 * a non-root user, no log driver, and a 16 MiB tmpfs workspace. A container
 * of the mailbox and replay bridges runs `sleep <maxAgeSeconds>` with
 * `--rm`: it ends and is removed at its maximum age even if no PHP process
 * is left. A watchdog on the host removes it as soon as the PHP process that
 * started it dies.
 */
final class DockerCliAdapter implements SandboxAdapter
{
    /**
     * @param  string  $binary  docker or podman, a name in PATH or a path
     * @param  string|null  $runtime  an OCI runtime, for example "runsc" (gVisor)
     * @param  string  $namePrefix  the prefix of the container names
     */
    public function __construct(
        public readonly string $binary = 'docker',
        public readonly ?string $runtime = null,
        public readonly string $namePrefix = 'codemode-sbx-',
    ) {}

    public function name(): string
    {
        return basename($this->binary).'-cli';
    }

    public function podman(): bool
    {
        return str_contains(basename($this->binary), 'podman');
    }

    /** A new container name. */
    public function newName(): string
    {
        return $this->namePrefix.bin2hex(random_bytes(6));
    }

    public function start(SandboxSpec $spec, float $timeoutSeconds = 60.0): SandboxInstance
    {
        $binary = Proc::resolve($this->binary);
        $name = $this->newName();
        // Armed before the container exists: if PHP dies during `docker run`, the container is removed too.
        $watchdog = HostWatchdog::start([[$binary, 'rm', '-f', $name]]);
        $result = Proc::run(
            [$binary, 'run', '-d', '--rm', '--name', $name, ...$this->flags($spec), $spec->image, 'sleep', (string) max(1, $spec->maxAgeSeconds)],
            timeoutSeconds: $timeoutSeconds,
            env: Proc::environment(),
        );
        if ($result->timedOut || $result->exitCode !== 0) {
            // The daemon may still create the container after the client gave up: the watchdog removes it.
            $watchdog->fire();
            if ($result->timedOut) {
                throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, sprintf('the sandbox did not start within %.1f s (%s run): the daemon did not answer', $timeoutSeconds, $binary));
            }
            throw new RunnerUnavailable(SandboxRunner::DRIVER, Image::faultOf($result->stderr), "the sandbox did not start ({$binary} run, exit {$result->exitCode}): ".trim($result->stderr));
        }

        return new DockerCliInstance($binary, $name, $spec, $watchdog, $this->podman());
    }

    /**
     * The command of a stdin run: one container whose main process is the engine.
     *
     * @return list<string>
     */
    public function engineCommand(SandboxSpec $spec, string $name): array
    {
        return [Proc::resolve($this->binary), 'run', '-i', '--rm', '--name', $name, ...$this->flags($spec), $spec->image, $spec->engine];
    }

    /** Remove a container; no error when it is gone. */
    public function remove(string $name): void
    {
        Proc::run([Proc::resolve($this->binary), 'rm', '-f', $name], timeoutSeconds: 15, env: Proc::environment());
    }

    /**
     * The isolation flags of every container this adapter starts.
     *
     * @return list<string>
     */
    public function flags(SandboxSpec $spec): array
    {
        return [
            '--pull', 'never',
            '--label', 'codemode.sandbox=1',
            // No ENTRYPOINT of the image: the container runs only the command of the runner.
            // Image::check reads only the labels, and does not see an ENTRYPOINT.
            '--entrypoint', '',
            '--init',
            '--network', $spec->network ? 'bridge' : 'none',
            '--read-only',
            // No /dev/shm, and no System V or POSIX IPC objects.
            '--ipc', 'none',
            '--sysctl', 'fs.mqueue.queues_max=0',
            '--sysctl', 'kernel.shmmni=0',
            '--sysctl', 'kernel.msgmni=0',
            '--sysctl', 'kernel.sem=0 0 0 0',
            '--tmpfs', "{$spec->workdir}:rw,nosuid,nodev,noexec,size=".SandboxSpec::WORKSPACE_BYTES.',mode=1777',
            '--cap-drop', 'ALL',
            '--security-opt', 'no-new-privileges',
            '--pids-limit', (string) $spec->pids,
            // A core limit of exactly 1 byte: the kernel then skips the core of a process in the
            // container (sh, awk) also when the core_pattern of the host is a pipe. Docker does not
            // pass the limit of its client on. The engine also turns cores off itself.
            '--ulimit', 'core=1:1',
            '--memory', (string) $spec->memoryBytes,
            '--memory-swap', (string) $spec->memoryBytes,
            '--cpus', rtrim(rtrim(sprintf('%.2f', $spec->cpus), '0'), '.'),
            '--user', $spec->user,
            '--log-driver', 'none',
            '-w', $spec->workdir,
            ...($this->runtime !== null ? ['--runtime', $this->runtime] : []),
        ];
    }
}
