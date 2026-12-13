<?php

declare(strict_types=1);

// One of 10 workers at once: 5 runs with one tool call each, a new container for each run.
// Usage: php ten-at-once.php <provider> <bridge>. Prints "OK <n correct> runs=<ms,...>".

require __DIR__.'/../../../vendor/autoload.php';

use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

$runner = new SandboxRunner(new DockerCliAdapter($argv[1] ?? 'docker'), Bridge::from($argv[2] ?? 'stdin'), startTimeoutMs: 30_000);
$ok = 0;
$times = [];
$token = bin2hex(random_bytes(4));
for ($i = 0; $i < 5; $i++) {
    $t = hrtime(true);
    try {
        $r = $runner->run('return (await tools.echo({ v: "'.$token.'" + '.$i.' })).v;', new FakeBridge(['echo' => fn ($a) => $a]));
        $ok += $r->json === json_encode($token.$i) ? 1 : 0;
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
    }
    $times[] = round((hrtime(true) - $t) / 1e6);
}
echo "OK {$ok} runs=".implode(',', $times)."\n";
