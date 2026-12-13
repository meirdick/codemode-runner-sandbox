<?php

declare(strict_types=1);

use CodeMode\Process\EngineChecksums;
use CodeMode\Process\Session;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\Image;
use CodeMode\Sandbox\SandboxRunner;

// No test child may leave a core: a core can hold tool results (packages/codemode/README.md).
CodeMode\NoCoreDump::apply();

/**
 * The runner variants: each provider with each bridge (rule 16.2). Each
 * conformance case runs on each variant.
 *
 * @return array<string, array{0: string, 1: Bridge}>
 */
function sandboxVariants(): array
{
    $variants = [];
    foreach (['docker', 'podman'] as $provider) {
        foreach (Bridge::cases() as $bridge) {
            $variants["{$provider} {$bridge->value}"] = [$provider, $bridge];
        }
    }
    // SANDBOX_VARIANTS="docker stdin,podman replay" runs a part; a full run sets nothing.
    $only = getenv('SANDBOX_VARIANTS');
    if (is_string($only) && $only !== '') {
        $variants = array_intersect_key($variants, array_flip(explode(',', $only)));
    }

    return $variants;
}

/** @return array<string, array{0: string}> */
function providers(): array
{
    $out = [];
    foreach (sandboxVariants() as [$provider]) {
        $out[$provider] = [$provider];
    }

    return $out;
}

/** @return array<string, array{0: string, 1: Bridge}> */
function providerBridges(): array
{
    return sandboxVariants();
}

/** A new runner of a variant. */
function variantRunner(string $name, int $startTimeoutMs = 10_000): SandboxRunner
{
    [$provider, $bridge] = sandboxVariants()[$name];

    return new SandboxRunner(new DockerCliAdapter($provider), $bridge, startTimeoutMs: $startTimeoutMs);
}

/**
 * Skip the test when a provider or the image of this version is not here, or
 * when the image is old (another protocol label, engine version or engine
 * SHA-256). No image is published, so the suite must not fail on a host with
 * no image. The suite never builds or pulls the image. With
 * SANDBOX_REQUIRE_IMAGE=1 the test fails instead: a variant that cannot run
 * is then a finding (rule 16.2), not a skip.
 */
function requireImage(string $provider = 'docker'): void
{
    static $reasons = [];
    $reasons[$provider] ??= imageReason($provider);
    if ($reasons[$provider] === '') {
        return;
    }
    $text = "{$reasons[$provider]}. Run bin/codemode-sandbox-image --build --provider={$provider}.";
    if (getenv('SANDBOX_REQUIRE_IMAGE') === '1') {
        throw new RuntimeException($text);
    }
    PHPUnit\Framework\Assert::markTestSkipped($text);
}

/** Why the image of this version cannot run on a provider, or '' when it can. */
function imageReason(string $provider): string
{
    if (! Proc::exists($provider)) {
        return "{$provider} is not installed";
    }
    $result = Proc::run([$provider, 'image', 'inspect', '--format', '{{json .Config.Labels}}', Image::TAG], timeoutSeconds: 20, env: Proc::environment());
    if ($result->exitCode !== 0) {
        return 'the image '.Image::TAG." is not in {$provider}";
    }
    $labels = json_decode(trim($result->stdout), true);
    $labels = is_array($labels) ? $labels : [];
    $protocol = (string) ($labels[Image::LABEL] ?? '');
    $version = (string) ($labels['codemode.version'] ?? '');
    $engine = (string) ($labels[Image::ENGINE_LABEL] ?? '');
    if ($protocol !== (string) Session::PROTOCOL || $version !== EngineChecksums::VERSION || ! Image::isPinnedEngine($engine)) {
        return 'the image '.Image::TAG." in {$provider} is old: it has ".Image::LABEL."={$protocol}, codemode.version={$version} and ".Image::ENGINE_LABEL."={$engine}, this version needs "
            .Image::LABEL.'='.Session::PROTOCOL.', codemode.version='.EngineChecksums::VERSION.' and a pinned musl engine';
    }

    return '';
}

/** Names of the containers of this package (label codemode.sandbox=1), running or stopped. */
function sandboxContainers(string $provider = 'docker'): array
{
    $out = trim(Proc::run([$provider, 'ps', '-a', '--filter', 'label=codemode.sandbox=1', '--format', '{{.Names}}'], env: Proc::environment())->stdout);

    return $out === '' ? [] : explode("\n", $out);
}

/** Remove containers that a test made. */
function removeContainers(array $names, string $provider = 'docker'): void
{
    foreach (array_filter($names) as $name) {
        Proc::run([$provider, 'rm', '-f', $name], env: Proc::environment());
    }
}
