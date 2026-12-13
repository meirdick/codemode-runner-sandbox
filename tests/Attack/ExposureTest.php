<?php

declare(strict_types=1);

// Claim 1: what a run exposes on the host. /proc on this host has no hidepid, so any local
// user reads /proc/<pid>/cmdline of every process, the docker client and the processes in the
// container included.

use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/Support.php';

it('[medium] keeps tool results out of the host process list', function (string $provider, CodeMode\Sandbox\Bridge $bridge) {
    // Replay sends all earlier tool results again in each round; the mailbox writes each result
    // as a file. Neither may travel in an argv.
    requireImage($provider);
    $secret = 'SECRET-'.bin2hex(random_bytes(8));
    $seen = null;
    $tools = new FakeBridge([
        'secret' => fn () => $secret,
        'scan' => function () use ($secret, &$seen) {
            $seen = attackHostProcessesWith($secret);

            return 1;
        },
    ]);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))->run('const s = await tools.secret({}); await tools.scan({}); return s.length;', $tools);

    expect($result->ok)->toBeTrue()->and($seen)->toBe([]);
})->with(providerBridges());

it('[medium] keeps the program text and the run token out of the host process list', function (string $provider, CodeMode\Sandbox\Bridge $bridge) {
    requireImage($provider);
    $marker = 'MARK-'.bin2hex(random_bytes(8));
    $seen = null;
    $tools = new FakeBridge(['scan' => function () use ($marker, &$seen) {
        $seen = attackHostProcessesWith($marker);

        return 1;
    }]);
    (new SandboxRunner(new DockerCliAdapter($provider), $bridge))->run("const m = '{$marker}'; await tools.scan({}); return m.length;", $tools);

    expect($seen)->toBe([]);
})->with(providerBridges());
