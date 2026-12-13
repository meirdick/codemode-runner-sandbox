<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\RunnerFactory;
use CodeMode\Process\ProcessRunnerFactory;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use InvalidArgumentException;

/**
 * Builds the sandbox runner from its config block (rules 12.13, 14.6).
 *
 * Keys: `driver` ("sandbox"), `start_timeout_ms` (default 10000),
 * `provider` ("docker" or "podman", default "docker"), `image` (default
 * codemode-sandbox:0.1), `bridge` ("stdin", "mailbox" or "replay", default
 * "stdin"). Any other key throws InvalidArgumentException. A key with the
 * value null takes its default, as an absent key does (an env variable that
 * is not set).
 */
final class SandboxRunnerFactory implements RunnerFactory
{
    public const KEYS = ['driver', 'start_timeout_ms', 'provider', 'image', 'bridge'];

    public const PROVIDERS = ['docker', 'podman'];

    /** @param  array<string, mixed>  $config */
    public function make(array $config): CodeRunner
    {
        foreach (array_keys($config) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                throw new InvalidArgumentException("Unknown key \"{$key}\" in the sandbox runner block. Keys: ".implode(', ', self::KEYS).'.');
            }
        }
        if (($config['driver'] ?? null) !== null && $config['driver'] !== SandboxRunner::DRIVER) {
            throw new InvalidArgumentException('The sandbox runner block must have driver "sandbox", got '.var_export($config['driver'], true).'.');
        }
        $provider = $config['provider'] ?? 'docker';
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException('The sandbox runner key "provider" must be "docker" or "podman", got '.var_export($provider, true).'.');
        }
        $image = $config['image'] ?? Image::TAG;
        if (! is_string($image) || preg_match('/\A[a-z0-9][a-z0-9._\/:@-]*\z/i', $image) !== 1) {
            throw new InvalidArgumentException('The sandbox runner key "image" must be an image reference, got '.var_export($image, true).'.');
        }
        $bridge = is_string($config['bridge'] ?? 'stdin') ? Bridge::tryFrom($config['bridge'] ?? 'stdin') : null;
        if ($bridge === null) {
            throw new InvalidArgumentException('The sandbox runner key "bridge" must be "stdin", "mailbox" or "replay", got '.var_export($config['bridge'], true).'.');
        }

        return new SandboxRunner(
            adapter: new DockerCliAdapter($provider),
            bridge: $bridge,
            image: $image,
            startTimeoutMs: ProcessRunnerFactory::positiveInt($config, 'start_timeout_ms', 10_000),
        );
    }
}
