<?php

declare(strict_types=1);

// A program that sends 40 tool calls of 3.9 MB each (156 MB on the engine's stdout), in a PHP
// process with the common memory_limit of 128M. Usage: php -d memory_limit=128M big-output.php <provider> <bridge>
// Prints "RESULT ..." if PHP survives.

require __DIR__.'/../../../vendor/autoload.php';

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

$runner = new SandboxRunner(new DockerCliAdapter($argv[1] ?? 'docker'), Bridge::from($argv[2] ?? 'mailbox'));
try {
    $result = $runner->run(
        "const s = 'x'.repeat(3900000); for (let i = 0; i < 40; i++) await tools.sink({ s }); return 40;",
        new FakeBridge(['sink' => fn () => 1]),
        new Limits(timeoutMs: 60_000),
    );
    printf("RESULT ok=%s type=%s calls=%d peak=%d\n", var_export($result->ok, true), $result->error?->type->value ?? '-', $result->toolCalls, memory_get_peak_usage());
} catch (RunnerUnavailable $e) {
    printf("RESULT unavailable=%s %s\n", $e->reason->value, $e->getMessage());
}
