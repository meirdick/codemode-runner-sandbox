<?php

// Latency of the sandbox runner: a trivial program and a program with 10 tool calls, for each
// provider and bridge, with the process runner (same static engine, no container) as a base.
// Usage: php bench/bench.php [runs=30] [filter]
// Method: hrtime() around run(), in this PHP process: container start, engine start, the run
// and the removal of the container are in it. 3 warm-up runs, then N runs. Tools: an
// in-process FakeBridge, so tool time is about 0. Writes bench/results.json.

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use CodeMode\Process\ProcessRunner;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

$runs = (int) ($argv[1] ?? 30);
$filter = $argv[2] ?? '';

$programs = ['trivial' => 'return 1 + 2;', 'tenCalls' => (string) file_get_contents(__DIR__.'/ten-calls.js')];
$items = [
    1 => ['id' => 1, 'name' => 'pen', 'price' => 10, 'tags' => ['office']],
    2 => ['id' => 2, 'name' => 'ink', 'price' => 20, 'tags' => ['office', 'refill']],
    3 => ['id' => 3, 'name' => 'pad', 'price' => 30, 'tags' => []],
];
$tools = [
    'list_ids' => fn () => ['items' => array_keys($items)],
    'get_item' => fn (array $a) => $items[$a['id']],
    'get_user' => fn (array $a) => ['id' => $a['id'], 'name' => 'Ada'],
];

/** @param  list<float>  $ms */
function stats(array $ms): array
{
    sort($ms);
    $n = count($ms);
    $median = $n % 2 ? $ms[intdiv($n, 2)] : ($ms[$n / 2 - 1] + $ms[$n / 2]) / 2;

    return ['n' => $n, 'median' => round($median, 2), 'p95' => round($ms[(int) ceil(0.95 * $n) - 1], 2), 'min' => round($ms[0], 2), 'max' => round($ms[$n - 1], 2)];
}

$processRoot = dirname((string) (new ReflectionClass(ProcessRunner::class))->getFileName(), 2);
$variants = ['process runner (musl engine, no container)' => fn () => new ProcessRunner($processRoot.'/bin/codemode-engine-musl')];
foreach (['docker', 'podman'] as $provider) {
    foreach (Bridge::cases() as $bridge) {
        $variants["{$provider} {$bridge->value}"] = fn () => new SandboxRunner(new DockerCliAdapter($provider), $bridge);
    }
}

$out = ['date' => date('c'), 'runs' => $runs, 'load' => trim((string) @file_get_contents('/proc/loadavg')), 'docker' => trim(Proc::run(['docker', 'version', '--format', '{{.Server.Version}}'])->stdout), 'podman' => trim(Proc::run(['podman', 'version', '--format', '{{.Version}}'])->stdout), 'variants' => []];
foreach ($variants as $name => $make) {
    if ($filter !== '' && ! str_contains($name, $filter)) {
        continue;
    }
    $runner = $make();
    foreach ($programs as $key => $source) {
        $ms = [];
        $parts = [];
        for ($i = -3; $i < $runs; $i++) {
            $t = hrtime(true);
            $r = $runner->run($source, new FakeBridge($tools));
            $elapsed = (hrtime(true) - $t) / 1e6;
            if (! $r->ok) {
                fwrite(STDERR, "{$name} {$key}: {$r->error?->message}\n");
                exit(1);
            }
            if ($i >= 0) {
                $ms[] = $elapsed;
                foreach (['startMs', 'engineMs'] as $part) {
                    $parts[$part][] = (float) ($r->stats[$part] ?? 0);
                }
                $parts['durationMs'][] = $r->durationMs;
            }
        }
        $out['variants'][$name][$key] = [...stats($ms), 'parts' => array_map(fn ($v) => stats($v)['median'], $parts)];
        printf("%-45s %-9s median %8.2f ms  p95 %8.2f ms  (start %.1f, run %.1f)\n", $name, $key, $out['variants'][$name][$key]['median'], $out['variants'][$name][$key]['p95'], $out['variants'][$name][$key]['parts']['startMs'], $out['variants'][$name][$key]['parts']['durationMs']);
    }
}
if ($filter === '') {
    file_put_contents(__DIR__.'/results.json', json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}
