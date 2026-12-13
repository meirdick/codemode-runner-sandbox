<?php

declare(strict_types=1);

// Claim 6: the host stays healthy. A PHP worker that dies, a program with large output, many
// workers at once.

require_once __DIR__.'/Support.php';

it('[high] removes the container when the PHP worker dies during a run', function (string $provider, CodeMode\Sandbox\Bridge $bridge) {
    // A PHP worker that gets SIGKILL runs no destructor. Mailbox and replay: the host watchdog
    // removes the container. Stdin: docker closes the engine's stdin and --rm removes the container.
    requireImage($provider);
    $prefix = attackPrefix();
    [$proc, $out, $ready] = attackSpawn([ATTACK_FIXTURES.'/die-mid-run.php', $provider, $bridge->value, $prefix], 'READY');
    $mine = attackContainers($provider, $prefix);
    attackKill($proc);
    $left = attackWaitGone($provider, $prefix, 20.0);

    expect($ready)->not->toBeNull($out)
        ->and($mine)->toHaveCount(1)
        ->and($left)->toBe([]);
})->with(providerBridges());

it('[high] survives 156 MB of tool calls under memory_limit 128M', function (string $provider, CodeMode\Sandbox\Bridge $bridge) {
    requireImage($provider);
    [$proc, $out, $result] = attackSpawn(['-d', 'memory_limit=128M', ATTACK_FIXTURES.'/big-output.php', $provider, $bridge->value], 'RESULT', 120.0);
    attackKill($proc);

    expect($out)->not->toContain('Allowed memory size')
        ->and($result)->toContain('type=limit');
})->with(providerBridges());

it('[held] runs 10 workers at once, 5 runs each, all correct', function (string $provider, CodeMode\Sandbox\Bridge $bridge) {
    requireImage($provider);
    $procs = [];
    $outs = [];
    for ($i = 0; $i < 10; $i++) {
        $procs[] = proc_open(['php', ATTACK_FIXTURES.'/ten-at-once.php', $provider, $bridge->value], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outs[] = $pipes;
    }
    $lines = [];
    foreach ($procs as $i => $proc) {
        $lines[] = trim((string) stream_get_contents($outs[$i][1])).' '.trim((string) stream_get_contents($outs[$i][2]));
        proc_close($proc);
    }

    foreach ($lines as $line) {
        expect($line)->toStartWith('OK 5');
    }
})->with(providerBridges());
