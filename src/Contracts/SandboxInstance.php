<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Contracts;

use Closure;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Sandbox\Exceptions\SandboxGone;
use CodeMode\Sandbox\Exceptions\SandboxLimit;
use CodeMode\Sandbox\ExecResult;
use CodeMode\Sandbox\SandboxSpec;

/** One running sandbox. */
interface SandboxInstance
{
    public function id(): string;

    public function spec(): SandboxSpec;

    /**
     * A directory in the sandbox where the runner writes the files of a run.
     * It ends with a slash.
     */
    public function scratch(): string;

    /**
     * Run a command in the sandbox and wait for it. No stdin. The sandbox
     * stops the command after $timeoutSeconds.
     *
     * @param  list<string>  $argv
     * @param  (Closure(string $stream, string $chunk): void)|null  $onOutput  called with "stdout" or "stderr" and a raw chunk, while the command runs. A throw stops the wait and is rethrown.
     * @param  array<string, string>  $env  variables for the command. Use only when privateEnv() is true: then the adapter keeps them out of every process list.
     * @param  string|null  $user  "uid:gid" for this command (from runUser()), or null for the sandbox user
     *
     * @throws SandboxGone when the sandbox is gone or stopped
     * @throws SandboxLimit when the output does not fit what the backend can hold
     * @throws RunnerUnavailable when the backend fails
     */
    public function exec(array $argv, int $timeoutSeconds, ?Closure $onOutput = null, array $env = [], ?string $user = null): ExecResult;

    /**
     * True when exec() can pass $env without putting the values in an argv
     * that other users of the host or of the sandbox can read.
     */
    public function privateEnv(): bool;

    /**
     * Bytes of input that the runner may pass in $env instead of a write
     * before the exec. 0: always write. Linux caps one variable at 128 KiB.
     */
    public function inlineLimit(): int;

    /**
     * A new user ("uid:gid") for the run: not the sandbox user. Null when
     * every command runs as the sandbox user. The files and pipes of the run
     * then belong to a user that no other exec in the container has.
     */
    public function runUser(): ?string;

    /**
     * Write a whole file. Not atomic. With a $user, the file belongs to that
     * user, and its directory is created (mode 0700) when it does not exist.
     *
     * @throws SandboxLimit when the workspace is full
     * @throws SandboxGone when the sandbox is gone or stopped
     */
    public function write(string $path, string $contents, ?string $user = null, float $timeoutSeconds = 30.0): void;

    public function read(string $path, float $timeoutSeconds = 30.0): string;

    /** The runner is done with the files whose path starts with $prefix. */
    public function release(string $prefix): void;

    /** Ask the backend if the sandbox still runs. */
    public function alive(): bool;

    /** Seconds since the sandbox started. */
    public function age(): float;

    /** Stop and remove the sandbox. Safe to call twice. */
    public function stop(): void;
}
