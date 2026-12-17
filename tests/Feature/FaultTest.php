<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\Process\Session;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\Image;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/../Attack/Support.php';

// Section 11: the reason of each fault of the sandbox runner.

const LABEL_1_IMAGE = 'codemode-sandbox-test:protocol-1';

const NO_LABEL_IMAGE = 'codemode-sandbox-test:no-label';

const OLD_ENGINE_IMAGE = 'codemode-sandbox-test:old-engine';

const ENTRYPOINT_IMAGE = 'codemode-sandbox-test:entrypoint';

/** Run once and return the fault, or null. */
function faultOf(SandboxRunner $runner, string $source = 'return 1;', ?FakeBridge $tools = null): ?RunnerUnavailable
{
    try {
        $runner->run($source, $tools ?? new FakeBridge, new Limits(timeoutMs: 5_000));
    } catch (RunnerUnavailable $e) {
        return $e;
    }

    return null;
}

/** An image with the label codemode.protocol=1, built from the image of Image::TAG (no download). */
function protocolOneImage(string $provider): string
{
    return testImage($provider, LABEL_1_IMAGE, 'FROM '.($provider === 'podman' ? 'localhost/' : '').Image::TAG."\nLABEL codemode.protocol=1\n");
}

/** An image with an engine label that is not pinned, built from the image of Image::TAG (no download). */
function oldEngineImage(string $provider): string
{
    return testImage($provider, OLD_ENGINE_IMAGE, 'FROM '.($provider === 'podman' ? 'localhost/' : '').Image::TAG."\nLABEL codemode.engine.sha256=".str_repeat('0', 64)."\n");
}

/** An image with the labels of Image::TAG and an ENTRYPOINT that ends at once with exit 7 (no download). */
function entrypointImage(string $provider): string
{
    return testImage($provider, ENTRYPOINT_IMAGE, 'FROM '.($provider === 'podman' ? 'localhost/' : '').Image::TAG."\nENTRYPOINT [\"/bin/sh\", \"-c\", \"exit 7\", \"x\"]\n");
}

/** An empty image with no codemode.protocol label, built FROM scratch (no download). */
function noLabelImage(string $provider): string
{
    return testImage($provider, NO_LABEL_IMAGE, "FROM scratch\nLABEL codemode.test=no-label\n");
}

/** Builds the image $tag from $dockerfile once for each provider, and removes it at the end. */
function testImage(string $provider, string $tag, string $dockerfile): string
{
    static $built = [];
    if (! isset($built[$provider][$tag])) {
        $dir = sys_get_temp_dir().'/codemode-label-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/Dockerfile', $dockerfile);
        $r = Proc::run([$provider, 'build', '-q', $provider === 'podman' ? '--pull=never' : '--pull=false', '-t', $tag, $dir], timeoutSeconds: 120, env: Proc::environment());
        unlink($dir.'/Dockerfile');
        rmdir($dir);
        expect($r->exitCode)->toBe(0, $r->stderr);
        $built[$provider][$tag] = true;
        register_shutdown_function(fn () => Proc::run([$provider, 'rmi', '-f', $tag], env: Proc::environment()));
    }

    return $tag;
}

it('gives not_installed that names the image script when the image is missing', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $e = faultOf(new SandboxRunner(new DockerCliAdapter($provider), $bridge, image: 'codemode-sandbox:missing-'.bin2hex(random_bytes(3))));

    expect($e?->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->runner)->toBe('sandbox')
        ->and($e->getMessage())->toContain('vendor/bin/codemode-sandbox-image --build')
        ->and($e->toolCalls)->toBe(0);
})->with(providerBridges());

it('gives misconfigured when the image has another protocol label (rule 12.4)', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $e = faultOf(new SandboxRunner(new DockerCliAdapter($provider), $bridge, image: protocolOneImage($provider)));

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('codemode.protocol=1')
        ->and($e->getMessage())->toContain('codemode.protocol='.Session::PROTOCOL)
        ->and($e->getMessage())->toContain('vendor/bin/codemode-sandbox-image --build');
})->with(providerBridges());

it('gives misconfigured for an image with no protocol label', function (string $provider) {
    requireImage($provider);
    $e = faultOf(new SandboxRunner(new DockerCliAdapter($provider), Bridge::Stdin, image: noLabelImage($provider)));

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('no codemode.protocol label')
        ->and($e->getMessage())->toContain('vendor/bin/codemode-sandbox-image --build');
})->with(providers());

it('gives misconfigured when the image holds another engine than the pinned musl engine', function (string $provider) {
    requireImage($provider);
    $e = faultOf(new SandboxRunner(new DockerCliAdapter($provider), Bridge::Stdin, image: oldEngineImage($provider)));

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('codemode.engine.sha256='.str_repeat('0', 64))
        ->and($e->getMessage())->toContain('vendor/bin/codemode-sandbox-image --build');
})->with(providers());

it('runs its own command and not the ENTRYPOINT of the image', function (string $provider, Bridge $bridge) {
    // The image check reads only the labels. An image with the correct labels and another
    // ENTRYPOINT passes it. The runner resets the ENTRYPOINT, so the ENTRYPOINT does not run.
    requireImage($provider);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge, image: entrypointImage($provider)))
        ->run('return await tools.echo({ a: 1 });', new FakeBridge(['echo' => fn ($a) => $a]), new Limits(timeoutMs: 5_000));

    expect($result->ok)->toBeTrue()
        ->and($result->json)->toBe('{"a":1}');
})->with(providerBridges());

it('gives unreachable when the docker daemon does not run',function (Bridge $bridge) {
    requireImage('docker');
    $old = getenv('DOCKER_HOST');
    putenv('DOCKER_HOST=unix:///nonexistent/docker.sock');
    try {
        $e = faultOf(new SandboxRunner(new DockerCliAdapter('docker'), $bridge));
    } finally {
        putenv($old === false ? 'DOCKER_HOST' : 'DOCKER_HOST='.$old);
    }

    expect($e?->reason)->toBe(RunnerFault::Unreachable)
        ->and($e->getMessage())->toContain('daemon');
})->with(Bridge::cases());

it('gives not_installed when the docker or podman binary is missing', function (Bridge $bridge) {
    $e = faultOf(new SandboxRunner(new DockerCliAdapter('/nonexistent/docker'), $bridge));

    expect($e?->reason)->toBe(RunnerFault::NotInstalled)
        ->and($e->getMessage())->toContain('/nonexistent/docker');
})->with(Bridge::cases());

it('gives lost with the tool calls when the container is removed while the program runs (rule 11.3)', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $tools = new FakeBridge([
        'echo' => fn ($a) => $a,
        'gone' => function () use ($provider, $prefix) {
            removeContainers(attackContainers($provider, $prefix), $provider);

            return 1;
        },
    ]);
    $e = faultOf(new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge), 'await tools.echo({}); await tools.gone({}); await tools.echo({}); return 1;', $tools);

    expect($e?->reason)->toBe(RunnerFault::Lost)
        ->and($e->toolCalls)->toBe(2)
        ->and(attackWaitGone($provider, $prefix, 5.0))->toBe([]);
})->with(providerBridges());

it('gives lost when the engine is killed while the program runs (rule 11.3)', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $tools = new FakeBridge(['crash' => function () use ($provider, $prefix) {
        $name = attackContainers($provider, $prefix)[0] ?? '';
        // The engine runs as the run's user; only that user may signal it (no CAP_KILL). In the
        // replay bridge no engine runs during a tool call, so the signal comes 0.5 s later, in the
        // busy loop of the next round. The uid is the one of the exec (or of the engine, stdin).
        $uid = trim(Proc::run([$provider, 'exec', $name, 'sh', '-c', 'for p in $(pgrep -f "^(timeout|awk|/usr/local/bin/codemode-engine)"); do stat -c %u /proc/$p; done | sort -n | tail -1'], env: Proc::environment())->stdout);
        Proc::run([$provider, 'exec', '-d', '-u', "{$uid}:{$uid}", $name, 'sh', '-c', 'sleep 0.5; pkill -ABRT -f "^/usr/local/bin/codemode-engine"'], env: Proc::environment());

        return 1;
    }]);
    $runner = new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge);
    $e = null;
    try {
        $runner->run('await tools.crash({}); while (true) {}', $tools, new Limits(timeoutMs: 8_000));
    } catch (RunnerUnavailable $e) {
    }

    expect($e?->reason)->toBe(RunnerFault::Lost)
        ->and($e->toolCalls)->toBe(1)
        ->and(attackWaitGone($provider, $prefix, 5.0))->toBe([]);
})->with(providerBridges());

it('ends a run in about start_timeout_ms when the docker daemon does not answer', function (string $bridge) {
    [$proc, $out, $done] = attackSpawn([ATTACK_FIXTURES.'/hung-daemon.php', $bridge], 'DONE', 30.0);
    attackKillGroup($proc);
    foreach (glob(sys_get_temp_dir().'/codemode-hung-*.sock') ?: [] as $socket) {
        @unlink($socket);
    }

    expect($done)->not->toBeNull('the run did not end within 30 s: '.$out);
    [, $seconds, $outcome] = explode(' ', (string) $done, 3);
    expect((float) $seconds)->toBeLessThan(8.0)
        ->and($outcome)->toStartWith('RunnerUnavailable unreachable');
})->with(['stdin', 'mailbox', 'replay']);
