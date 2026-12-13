<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

use CodeMode\Limits;

/**
 * What a sandbox must look like for the runner. Adapters map it to their
 * backend. Limits of the sandbox (memory, CPU, pids) are a second layer:
 * the engine enforces the Limits of each run itself.
 */
final readonly class SandboxSpec
{
    /** Memory on top of maxMemoryBytes: shell, relay, engine binary, page cache of the tmpfs. */
    public const MEMORY_HEADROOM = 67_108_864;

    /** Size of the workspace: the inbox of results that the engine has not read yet (4 x the 4 MiB line cap). */
    public const WORKSPACE_BYTES = 16_777_216;

    /**
     * @param  int  $maxAgeSeconds  the sandbox ends by itself after this time, even when the PHP process that started it is gone
     */
    public function __construct(
        public string $image = Image::TAG,
        public string $engine = '/usr/local/bin/codemode-engine',
        public string $workdir = '/workspace',
        public int $memoryBytes = 134_217_728,
        public float $cpus = 1.0,
        public int $pids = 32,
        public bool $network = false,
        public string $user = '65534:65534',
        public int $maxAgeSeconds = 3_600,
    ) {}

    public static function forLimits(Limits $limits, string $image = Image::TAG, string $engine = '/usr/local/bin/codemode-engine', int $maxAgeSeconds = 3_600): self
    {
        return new self(
            image: $image,
            engine: $engine,
            memoryBytes: max(self::MEMORY_HEADROOM * 2, $limits->maxMemoryBytes + self::MEMORY_HEADROOM),
            maxAgeSeconds: $maxAgeSeconds,
        );
    }

    public function fits(Limits $limits): bool
    {
        return $limits->maxMemoryBytes + self::MEMORY_HEADROOM <= $this->memoryBytes;
    }

    public function with(?int $memoryBytes = null, ?string $engine = null, ?string $workdir = null, ?int $maxAgeSeconds = null): self
    {
        return new self(
            $this->image,
            $engine ?? $this->engine,
            $workdir ?? $this->workdir,
            $memoryBytes ?? $this->memoryBytes,
            $this->cpus,
            $this->pids,
            $this->network,
            $this->user,
            $maxAgeSeconds ?? $this->maxAgeSeconds,
        );
    }
}
