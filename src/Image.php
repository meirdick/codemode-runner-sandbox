<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Process\EngineChecksums;
use CodeMode\Process\Session;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Adapters\Proc;

/**
 * The sandbox image and its labels: protocol and engine SHA-256 (rules 12.4, 15.5, 15.6).
 */
final class Image
{
    /** The image tag of this package version, 0.2.0 (rule 15.6). */
    public const TAG = 'codemode-sandbox:0.2';

    /** The label that holds the engine protocol of the image. */
    public const LABEL = 'codemode.protocol';

    /** The label that holds the SHA-256 of the engine in the image. */
    public const ENGINE_LABEL = 'codemode.engine.sha256';

    /** The command that builds or pulls the image. */
    public const SCRIPT = 'vendor/bin/codemode-sandbox-image';

    private function __construct() {}

    /**
     * Check that the image exists, carries the engine protocol and holds a pinned static musl
     * engine of this version. Throws the fault of section 11: the daemon does not answer
     * (unreachable), the image is missing (not_installed), a label is wrong or missing
     * (misconfigured). One `image inspect` call reads all labels.
     *
     * The engine label stops a stale image: an engine patch release keeps the tag
     * codemode-sandbox:0.2, so an image of the old engine has the right tag and protocol.
     *
     * @throws RunnerUnavailable
     */
    public static function check(string $binary, string $image, float $timeoutSeconds): void
    {
        $result = Proc::run([Proc::resolve($binary), 'image', 'inspect', '--format', '{{json .Config.Labels}}', $image], timeoutSeconds: $timeoutSeconds);
        if ($result->timedOut) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, sprintf('%s did not answer within %.1f s (start_timeout_ms)', basename($binary), $timeoutSeconds));
        }
        if ($result->exitCode !== 0) {
            $reason = self::faultOf($result->stderr);
            $detail = $reason === RunnerFault::NotInstalled
                ? "the image {$image} is missing. Run ".self::SCRIPT.' --build.'
                : basename($binary).' image inspect failed: '.trim($result->stderr);
            throw new RunnerUnavailable(SandboxRunner::DRIVER, $reason, $detail);
        }
        $labels = json_decode(trim($result->stdout), true);
        $labels = is_array($labels) ? $labels : [];

        $label = is_string($labels[self::LABEL] ?? null) ? $labels[self::LABEL] : '';
        if ($label !== (string) Session::PROTOCOL) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Misconfigured, sprintf(
                'the image %s has %s, contract 1 needs %s=%d. Run %s --build.',
                $image,
                $label === '' ? 'no '.self::LABEL.' label' : self::LABEL.'='.$label,
                self::LABEL,
                Session::PROTOCOL,
                self::SCRIPT,
            ));
        }

        $sha256 = is_string($labels[self::ENGINE_LABEL] ?? null) ? $labels[self::ENGINE_LABEL] : '';
        if (! self::isPinnedEngine($sha256)) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Misconfigured, sprintf(
                'the image %s has %s, this version needs the static musl engine %s of version %s. Rebuild the image: run %s --build.',
                $image,
                $sha256 === '' ? 'no '.self::ENGINE_LABEL.' label' : self::ENGINE_LABEL.'='.$sha256,
                implode(' or ', self::pinnedEngines()),
                EngineChecksums::VERSION,
                self::SCRIPT,
            ));
        }
    }

    /** True when $sha256 is the pinned SHA-256 of a static musl engine of this version. */
    public static function isPinnedEngine(string $sha256): bool
    {
        return $sha256 !== '' && in_array(strtolower($sha256), self::pinnedEngines(), true);
    }

    /**
     * The pinned SHA-256 values of the static musl engines (EngineChecksums of codemode/runner-process).
     *
     * @return list<string>
     */
    public static function pinnedEngines(): array
    {
        $out = [];
        foreach (EngineChecksums::SHA256 as $asset => $sha256) {
            if (str_ends_with($asset, '-musl')) {
                $out[] = $sha256;
            }
        }

        return $out;
    }

    /** The fault of a failed docker or podman command, from its stderr. */
    public static function faultOf(string $stderr): RunnerFault
    {
        if (preg_match('/No such image|image not known|Unable to find image|no such object|pull access denied|manifest unknown/i', $stderr) === 1) {
            return RunnerFault::NotInstalled;
        }

        return RunnerFault::Unreachable;
    }
}
