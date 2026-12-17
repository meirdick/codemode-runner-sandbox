<?php

declare(strict_types=1);

use CodeMode\Process\EngineChecksums;
use CodeMode\Process\Session;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\Image;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Sandbox\SandboxRunnerFactory;

// Rules 12.13, 14.6, 14.9: the factory, its keys, and the composer metadata.

it('builds the runner with the defaults', function () {
    $runner = (new SandboxRunnerFactory)->make(['driver' => 'sandbox']);

    expect($runner)->toBeInstanceOf(SandboxRunner::class)
        ->and($runner->bridge)->toBe(Bridge::Stdin)
        ->and($runner->image)->toBe(Image::TAG)
        ->and($runner->startTimeoutMs)->toBe(10_000)
        ->and($runner->adapter()->binary)->toBe('docker');
});

it('has the image tag of the package version 0.2.0 (rule 15.6)', function () {
    expect(Image::TAG)->toBe('codemode-sandbox:0.2');
});

it('takes provider, image, bridge and start_timeout_ms', function () {
    $runner = (new SandboxRunnerFactory)->make([
        'driver' => 'sandbox',
        'start_timeout_ms' => '2500',
        'provider' => 'podman',
        'image' => 'registry.example.com/team/codemode-sandbox:0.1',
        'bridge' => 'replay',
    ]);

    expect($runner->bridge)->toBe(Bridge::Replay)
        ->and($runner->image)->toBe('registry.example.com/team/codemode-sandbox:0.1')
        ->and($runner->startTimeoutMs)->toBe(2_500)
        ->and($runner->adapter()->binary)->toBe('podman');
});

it('takes null as the default of each key, as an absent key (F19)', function () {
    $runner = (new SandboxRunnerFactory)->make(['driver' => null, 'start_timeout_ms' => null, 'provider' => null, 'image' => null, 'bridge' => null]);

    expect($runner->bridge)->toBe(Bridge::Stdin)
        ->and($runner->image)->toBe(Image::TAG)
        ->and($runner->startTimeoutMs)->toBe(10_000)
        ->and($runner->adapter()->binary)->toBe('docker');
});

it('refuses an unknown or removed key (rule 12.13)', function (string $key) {
    (new SandboxRunnerFactory)->make(['driver' => 'sandbox', $key => 1]);
})->throws(InvalidArgumentException::class)->with(['lifetime', 'grace_ms', 'connect_timeout_ms', 'mode', 'engine', 'bwrap', 'keep_connection', 'workspace']);

it('refuses a bad value', function (array $config) {
    (new SandboxRunnerFactory)->make(['driver' => 'sandbox', ...$config]);
})->throws(InvalidArgumentException::class)->with([
    'driver' => [['driver' => 'process']],
    'provider' => [['provider' => 'lxc']],
    'bridge' => [['bridge' => 'websocket']],
    'bridge type' => [['bridge' => 1]],
    'image' => [['image' => 'bad image; rm -rf /']],
    'image type' => [['image' => ['x']]],
    'start_timeout_ms zero' => [['start_timeout_ms' => 0]],
    'start_timeout_ms text' => [['start_timeout_ms' => 'soon']],
]);

it('declares the driver in composer.json, requires contract 1 and has no Laravel dependency', function () {
    $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true);

    expect($composer['extra']['laravel']['codemode-runners'])->toBe(['sandbox' => SandboxRunnerFactory::class])
        ->and($composer['require'])->toBe(['php' => '^8.2', 'codemode/codemode' => '^0.2.0', 'codemode/runner-process' => '^0.2'])
        ->and($composer['bin'])->toBe(['bin/codemode-sandbox-image'])
        ->and(implode(' ', array_keys($composer['require-dev'] ?? [])))->not->toContain('illuminate');
});

/** Run bin/codemode-sandbox-image with arguments: [exit code, stdout, stderr]. */
function imageScript(string ...$args): array
{
    return imageScriptIn(null, ...$args);
}

/**
 * Run bin/codemode-sandbox-image with the environment $env (null: this one).
 *
 * @param  array<string, string>|null  $env
 */
function imageScriptIn(?array $env, string ...$args): array
{
    $proc = proc_open([PHP_BINARY, __DIR__.'/../../bin/codemode-sandbox-image', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);

    return [proc_close($proc), $out, $err];
}

it('says that no image is published and that only --build works', function () {
    [$code, , $err] = imageScript();

    expect($code)->toBe(1)
        ->and($err)->toContain('no image is published for version '.EngineChecksums::VERSION)
        ->and($err)->toContain('--build');
});

it('refuses an unknown argument, a bad provider and an engine that is not the musl build of this version', function (array $args, string $text) {
    [$code, , $err] = imageScript(...$args);

    expect($code)->toBe(1)->and($err)->toContain($text);
})->with([
    'argument' => [['--pull'], 'unknown argument --pull'],
    'provider' => [['--build', '--provider=lxc'], '--provider must be docker or podman'],
    'missing engine' => [['--build', '--engine=/nonexistent/engine'], 'no static musl engine of version '.EngineChecksums::VERSION.' at /nonexistent/engine'],
    'glibc engine' => [['--build', '--engine='.dirname((string) (new ReflectionClass(EngineChecksums::class))->getFileName(), 2).'/bin/codemode-engine'], 'no static musl engine'],
]);

it('names the install commands of a Composer user when no engine is installed', function () {
    [$code, , $err] = imageScript('--build', '--engine=/nonexistent/engine');

    expect($code)->toBe(1)
        ->and($err)->toContain('php artisan codemode:install sandbox')
        ->and($err)->not->toContain('codemode:install process')
        ->and($err)->toContain('vendor/bin/codemode-engine-install')
        ->and($err)->toContain('vendor/bin/codemode-sandbox-image --build again')
        ->and($err)->not->toContain('engine-rust');
});

it('says that docker is not in PATH, with no PHP warning, when no docker or podman is installed', function (string $provider, string $other) {
    $dir = sys_get_temp_dir().'/codemode-nopath-'.bin2hex(random_bytes(4));
    mkdir($dir, 0o700);
    $engine = dirname((string) (new ReflectionClass(EngineChecksums::class))->getFileName(), 2).'/bin/codemode-engine-musl';
    try {
        [$code, $out, $err] = imageScriptIn(['PATH' => $dir], '--build', '--provider='.$provider, '--engine='.$engine);
    } finally {
        rmdir($dir);
    }

    expect($code)->toBe(1)
        ->and($err)->toContain("{$provider} is not in PATH")
        ->and($err)->toContain('Install docker or podman')
        ->and($err)->toContain("--provider={$other}")
        ->and($out.$err)->not->toContain('Warning')
        ->and($out.$err)->not->toContain('proc_open')
        ->and($out.$err)->not->toContain('exit 127');
})->with([['docker', 'podman'], ['podman', 'docker']]);

it('has built the image with the protocol label and an engine of this version', function (string $provider) {
    requireImage($provider);
    $labels = json_decode(Proc::run([$provider, 'image', 'inspect', '--format', '{{json .Config.Labels}}', Image::TAG], env: Proc::environment())->stdout, true);

    expect($labels[Image::LABEL])->toBe((string) Session::PROTOCOL)
        ->and($labels['codemode.version'])->toBe(EngineChecksums::VERSION)
        ->and(EngineChecksums::assetOf($labels['codemode.engine.sha256']))->toBe('codemode-engine-x86_64-linux-musl');
})->with(providers());
