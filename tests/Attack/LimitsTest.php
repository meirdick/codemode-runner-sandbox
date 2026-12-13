<?php

declare(strict_types=1);

// Claims 2 and 5: limits hold, and results equal the process runner. These programs are valid
// and pass on the process runner with the same static engine on the host.

use CodeMode\Limits;
use CodeMode\Process\ProcessRunner;
use CodeMode\RunResult;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/Support.php';

function processReference(string $source, FakeBridge $bridge, Limits $limits): RunResult
{
    $root = dirname((string) (new ReflectionClass(ProcessRunner::class))->getFileName(), 2);

    return (new ProcessRunner($root.'/bin/codemode-engine-musl'))->run($source, $bridge, $limits);
}

it('[high] passes 20 tool results of 1 MB, as the process runner does', function (string $provider, Bridge $bridge) {
    // The mailbox removes each result file after the engine read it: the 16 MiB workspace holds
    // one result at a time. (Replay is in the next test.)
    requireImage($provider);
    $source = 'let n = 0; for (let i = 0; i < 20; i++) { n += (await tools.big({})).length; } return n;';
    $mb = str_repeat('a', 1_000_000);
    $limits = new Limits(timeoutMs: 30_000);
    $reference = processReference($source, new FakeBridge(['big' => fn () => $mb]), $limits);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))->run($source, new FakeBridge(['big' => fn () => $mb]), $limits);

    expect($reference->json)->toBe('20000000')
        ->and($result->ok)->toBeTrue()
        ->and($result->json)->toBe($reference->json);
})->with(array_filter(providerBridges(), fn ($v) => $v[1] !== Bridge::Replay));

it('[medium] gives limit, not a fault, when replay results outgrow the 16 MiB workspace', function (string $provider) {
    // Replay sends every earlier result again in each round. 20 results of 1 MB do not fit: a
    // local limit of the replay bridge (README). The run ends with limit and the calls that ran.
    requireImage($provider);
    $mb = str_repeat('a', 1_000_000);
    $tools = new FakeBridge(['big' => fn () => $mb]);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), Bridge::Replay))
        ->run('let n = 0; for (let i = 0; i < 20; i++) { n += (await tools.big({})).length; } return n;', $tools, new Limits(timeoutMs: 30_000));

    expect($result->ok)->toBeFalse()
        ->and($result->error->type->value)->toBe('limit')
        ->and($result->error->message)->toContain('16 MiB')
        ->and($result->toolCalls)->toBe(count($tools->calls))
        ->and($result->toolCalls)->toBeGreaterThan(10);
})->with(providers());

it('[medium] runs CPU work before 10 waves of calls within the time limit, as the process runner does', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $source = 'let x = 0; for (let i = 0; i < 4e6; i++) x += i % 7; for (let k = 0; k < 10; k++) await tools.echo({ k }); return x;';
    $limits = new Limits(timeoutMs: 1_200);
    $reference = processReference($source, new FakeBridge(['echo' => fn ($a) => $a]), $limits);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))->run($source, new FakeBridge(['echo' => fn ($a) => $a]), $limits);

    expect($reference->ok)->toBeTrue()
        ->and($result->ok)->toBeTrue()
        ->and($result->json)->toBe($reference->json);
})->with(array_filter(providerBridges(), fn ($v) => $v[1] !== Bridge::Replay));

it('[medium] counts later replay rounds in timeoutMs and reports the calls that ran (rule 8.2)', function (string $provider) {
    // Replay runs the program again in each round (waves + 1): 11 x the CPU work. Rule 8.2 puts
    // later rounds in timeoutMs, so the run ends with limit, the real time limit and the calls that ran.
    requireImage($provider);
    $source = 'let x = 0; for (let i = 0; i < 1.2e7; i++) x += i % 7; for (let k = 0; k < 10; k++) await tools.echo({ k }); return x;';
    $reference = processReference($source, new FakeBridge(['echo' => fn ($a) => $a]), new Limits(timeoutMs: 1_200));
    $tools = new FakeBridge(['echo' => fn ($a) => $a]);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), Bridge::Replay))->run($source, $tools, new Limits(timeoutMs: 1_200));

    expect($reference->ok)->toBeTrue()
        ->and($result->ok)->toBeFalse()
        ->and($result->error->type->value)->toBe('limit')
        ->and($result->error->message)->toBe('Time limit exceeded: the run took more than 1200 ms.')
        ->and(count($tools->calls))->toBeGreaterThan(0)
        ->and($result->toolCalls)->toBe(count($tools->calls))
        ->and($result->durationMs)->toBeLessThan(1_200.0 + 1_000.0);
})->with(providers());

it('[medium] does not count the start of the container against the program time (rule 8.2)', function (string $provider, Bridge $bridge) {
    // The tool call comes more than timeoutMs after run() starts, because the start of the
    // container and of the engine comes first. The host lets no call start after the program
    // deadline (rule 8.3), so the run is ok only if the deadline counts from the program start.
    // No assertion compares a time with a fixed bound: the exec latency of the daemon changes
    // with the load of the machine. On a host where the start is faster than timeoutMs, the
    // test checks the rest and is then skipped.
    requireImage($provider);
    $source = 'return await tools.echo({ a: 1 });';
    $limits = new Limits(timeoutMs: 100);
    $reference = processReference($source, new FakeBridge(['echo' => fn ($a) => $a]), $limits);
    $calledAt = null;
    $tools = new FakeBridge(['echo' => function ($a) use (&$calledAt) {
        $calledAt = hrtime(true);

        return $a;
    }]);
    $before = hrtime(true);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))->run($source, $tools, $limits);
    $wallMs = (hrtime(true) - $before) / 1e6;
    $calledMs = $calledAt === null ? 0.0 : ($calledAt - $before) / 1e6;

    expect($reference->ok)->toBeTrue()
        ->and($result->ok)->toBeTrue()
        ->and($result->json)->toBe($reference->json)
        ->and($result->stats['startMs'])->toBeGreaterThan(0)
        // durationMs counts from the program start: it and startMs do not overlap.
        ->and($result->durationMs + $result->stats['startMs'])->toBeLessThanOrEqual($wallMs);

    // The run above proves the rule only when the call came after timeoutMs. A host that starts a
    // container faster than that (a GitHub runner with docker: about 80 ms) cannot prove it by time.
    if ($calledMs <= $limits->timeoutMs) {
        test()->markTestSkipped(sprintf('The tool call came %.0f ms after the start of run(): not after the limit of %d ms, so this host cannot prove the rule by time.', $calledMs, $limits->timeoutMs));
    }
})->with(providerBridges());
