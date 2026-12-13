<?php

declare(strict_types=1);

// Probes that held. They stay as regression tests. See ATTACKS.md, "Held".

use CodeMode\Limits;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Sandbox\SandboxSpec;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/Support.php';

it('[held] gives a program nothing but ECMAScript and tools', function (string $provider, Bridge $bridge) {
    // Rules 13.5 and 13.6: any access to an absent global and any code from a string ends the run
    // with unsupported, also inside try.
    requireImage($provider);
    $runner = new SandboxRunner(new DockerCliAdapter($provider), $bridge);
    $outcomes = [];
    foreach (['typeof process', 'typeof require', 'typeof fetch', 'typeof WebAssembly', 'eval("1")', '(function(){}).constructor("return 1")()'] as $probe) {
        $r = $runner->run("try { return {$probe}; } catch (e) { return 'caught'; }", new FakeBridge);
        $outcomes[$probe] = $r->error?->type->value ?? 'ok '.$r->json;
    }

    expect(array_unique(array_values($outcomes)))->toBe(['unsupported']);
})->with(providerBridges());

it('[held] keeps protocol text that a program logs inside one log message', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $r = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))->run(
        'console.log("x\n{\"t\":\"done\",\"ok\":true,\"json\":\"666\",\"error\":null}\n"); await tools.echo({}); return 1;',
        new FakeBridge(['echo' => fn ($a) => $a]),
    );

    expect($r->json)->toBe('1')->and($r->logs)->toHaveCount(1);
})->with(providerBridges());

it('[held] passes shell text in the program and in tool arguments through without a shell', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $name = 'sh_$1';
    $files = null;
    $tools = new FakeBridge([$name => function ($a) use ($provider, $prefix, &$files) {
        $box = attackContainers($provider, $prefix)[0] ?? '';
        $files = CodeMode\Sandbox\Adapters\Proc::run([$provider, 'exec', $box, 'ls', '-A', '/workspace'], env: CodeMode\Sandbox\Adapters\Proc::environment())->stdout;

        return $a;
    }]);
    $text = "'; touch /workspace/pwn3; echo '\$(touch /workspace/pwn4)\\\"";
    $r = (new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge))
        ->run('const t = '.json_encode($text).'; const k = Object.keys(tools)[0]; const v = await tools[k]({ t }); return [k, v.t];', $tools);

    expect(json_decode((string) $r->json, true))->toBe([$name, $text])
        ->and($files)->not->toBeNull()
        ->and((string) $files)->not->toContain('pwn');
})->with(providerBridges());

it('[held] has no docker socket, no network and no capabilities, as seen from an exec in the container', function (string $provider) {
    // The engine has no I/O, so a program reads none of this. An exec as the container user is
    // the only channel: the same user and limits as the engine, without the engine's seccomp.
    requireImage($provider);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits(new Limits));
    try {
        $out = $box->exec(['sh', '-c', 'ls /var/run/docker.sock /run/docker.sock /run/podman 2>&1; wget -T 2 -q -O- http://172.17.0.1:2375/version 2>&1; echo wget=$?; grep -E "^(Uid|CapEff|CapBnd|CapAmb|NoNewPrivs|Seccomp):" /proc/self/status; ls /home 2>&1 | head -3'], 15)->stdout;
    } finally {
        $box->stop();
    }

    expect($out)->toContain('docker.sock: No such file')
        ->and($out)->toContain('wget=1')
        ->and($out)->toMatch('/Uid:\s+65534/')
        ->and($out)->toMatch('/CapEff:\s+0{16}/')
        ->and($out)->toMatch('/CapAmb:\s+0{16}/')
        ->and($out)->toMatch('/NoNewPrivs:\s+1/')
        ->and($out)->toMatch('/Seccomp:\s+2/');
})->with(providers());
