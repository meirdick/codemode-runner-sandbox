<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Adapters;

/**
 * @internal Removes a sandbox when the PHP process that started it is gone.
 *
 * A small shell on the host, in its own session (so a signal to the PHP
 * process group does not reach it), waits on a pipe from PHP. When PHP
 * removed the sandbox itself, it writes one line and the shell exits. When
 * PHP dies (SIGKILL, OOM killer, a fatal error), the pipe closes and the
 * shell runs the clean-up script: `docker rm -f` and the removal of the
 * host directory of bind mode. The shell does not wait on PHP: proc_open
 * returns at once, and PHP never blocks on it.
 *
 * What it does not cover: a kill of the whole cgroup (systemd stops a
 * service with KillMode=control-group), a host reboot. For those the
 * sandbox ends by itself at its maximum age (SandboxSpec::maxAgeSeconds).
 */
final class HostWatchdog
{
    private const SHELL = <<<'SH'
        exec 3<&0 </dev/null
        (
          trap '' HUP INT TERM PIPE
          if read -r _ <&3; then exit 0; fi
          exec 3<&-
          sh -c "$1"
        ) &
        SH;

    /** @var resource|null */
    private $process;

    /** @var resource|null */
    private $pipe;

    /** @param  string  $script  shell commands that remove the sandbox */
    private function __construct(string $script)
    {
        $pipes = [];
        $argv = Proc::exists('setsid') ? [Proc::resolve('setsid'), 'sh', '-c', self::SHELL, 'sh', $script] : ['sh', '-c', self::SHELL, 'sh', $script];
        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, Proc::environment());
        if (is_resource($proc)) {
            $this->process = $proc;
            $this->pipe = $pipes[0];
        }
    }

    /**
     * @param  list<list<string>>  $commands  argv lists, run one after the other, each with a time limit of 60 s
     * @param  list<string>  $directories  host directories to remove after the commands
     */
    public static function start(array $commands, array $directories = []): self
    {
        $lines = [];
        $timeout = Proc::exists('timeout') ? Proc::resolve('timeout').' -k 5 60 ' : '';
        foreach ($commands as $argv) {
            $lines[] = $timeout.implode(' ', array_map(escapeshellarg(...), $argv)).' >/dev/null 2>&1';
        }
        foreach ($directories as $dir) {
            $lines[] = 'rm -rf -- '.escapeshellarg($dir);
        }

        return new self(implode("\n", $lines));
    }

    /** PHP removed the sandbox itself: the watchdog exits and does nothing. */
    public function release(): void
    {
        if ($this->pipe !== null) {
            @fwrite($this->pipe, "done\n");
        }
        $this->close();
    }

    /** Run the clean-up now, in the background (PHP could not remove the sandbox in time). */
    public function fire(): void
    {
        $this->close();
    }

    private function close(): void
    {
        if ($this->pipe !== null) {
            @fclose($this->pipe);
            $this->pipe = null;
        }
        if ($this->process !== null) {
            // The direct child has already put the watchdog in the background and exited.
            proc_close($this->process);
            $this->process = null;
        }
    }

    public function __destruct()
    {
        // Not released: the sandbox may still exist. Let the watchdog remove it.
        $this->close();
    }
}
