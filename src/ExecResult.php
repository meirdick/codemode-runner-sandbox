<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

final readonly class ExecResult
{
    public function __construct(
        public string $stdout = '',
        public string $stderr = '',
        public ?int $exitCode = null,
        public bool $timedOut = false,
    ) {}
}
