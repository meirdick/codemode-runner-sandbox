<?php

declare(strict_types=1);

// Image::check() against a stand-in for the docker CLI: a shell script that prints the labels of
// `image inspect`. No container is needed.

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Process\EngineChecksums;
use CodeMode\Process\Session;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Image;

/** A script that prints $labels (the output of `image inspect --format '{{json .Config.Labels}}'`). */
function fakeInspect(string $labels): string
{
    $dir = sys_get_temp_dir().'/codemode-image-'.bin2hex(random_bytes(4));
    mkdir($dir, 0o700);
    $path = $dir.'/docker';
    file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' '".str_replace("'", "'\\''", $labels)."'\n");
    chmod($path, 0o700);
    register_shutdown_function(function () use ($dir, $path) {
        @unlink($path);
        @rmdir($dir);
    });

    return $path;
}

/** The fault of Image::check() for the labels, or null. */
function imageFault(array|string $labels): ?RunnerUnavailable
{
    $text = is_string($labels) ? $labels : json_encode($labels, JSON_THROW_ON_ERROR);
    try {
        Image::check(fakeInspect($text), Image::TAG, 5.0);
    } catch (RunnerUnavailable $e) {
        return $e;
    }

    return null;
}

function muslSha256(): string
{
    return EngineChecksums::SHA256['codemode-engine-x86_64-linux-musl'];
}

it('takes an image with the engine protocol and the pinned musl engine', function () {
    expect(imageFault([Image::LABEL => (string) Session::PROTOCOL, Image::ENGINE_LABEL => muslSha256()]))->toBeNull();
});

it('gives misconfigured with the rebuild command when the engine label is not a pinned musl engine', function () {
    $old = str_repeat('a', 64);
    $e = imageFault([Image::LABEL => (string) Session::PROTOCOL, Image::ENGINE_LABEL => $old]);

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->runner)->toBe('sandbox')
        ->and($e->getMessage())->toContain('codemode.engine.sha256='.$old)
        ->and($e->getMessage())->toContain(muslSha256())
        ->and($e->getMessage())->toContain('vendor/bin/codemode-sandbox-image --build');
});

it('gives misconfigured when the engine label holds the glibc engine', function () {
    $e = imageFault([Image::LABEL => (string) Session::PROTOCOL, Image::ENGINE_LABEL => EngineChecksums::SHA256['codemode-engine-x86_64-linux-gnu']]);

    expect($e?->reason)->toBe(RunnerFault::Misconfigured);
});

it('gives misconfigured with the rebuild command when the engine label is missing', function () {
    $e = imageFault([Image::LABEL => (string) Session::PROTOCOL]);

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('no codemode.engine.sha256 label')
        ->and($e->getMessage())->toContain('vendor/bin/codemode-sandbox-image --build');
});

it('gives misconfigured for an image with no labels', function () {
    $e = imageFault('null');

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('no codemode.protocol label');
});

it('checks the protocol label before the engine label', function () {
    $e = imageFault([Image::LABEL => '1', Image::ENGINE_LABEL => muslSha256()]);

    expect($e?->reason)->toBe(RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('codemode.protocol=1');
});
