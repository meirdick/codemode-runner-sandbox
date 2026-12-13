<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Contracts;

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Sandbox\SandboxSpec;

/**
 * What the mailbox and replay bridges need from a sandbox backend: start a
 * container, exec in it, write a file, remove it. DockerCliAdapter is the
 * only implementation (docker or podman).
 */
interface SandboxAdapter
{
    /** A short name for stats and messages, for example "docker-cli". */
    public function name(): string;

    /**
     * Create and start one sandbox. Where the backend allows it, the sandbox
     * ends by itself after $spec->maxAgeSeconds, also when no PHP process is
     * left to remove it.
     *
     * @param  float  $timeoutSeconds  give up after this time (a backend that does not answer)
     *
     * @throws RunnerUnavailable when the backend cannot start a sandbox in time
     */
    public function start(SandboxSpec $spec, float $timeoutSeconds = 60.0): SandboxInstance;
}
