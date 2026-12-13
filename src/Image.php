<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Process\Session;
use CodeMode\RunnerFault;
use CodeMode\Sandbox\Adapters\Proc;

/**
 * The sandbox image and its protocol label (rules 12.4, 15.5, 15.6).
 */
final class Image
{
    /** The image tag of this package version, 0.1.0 (rule 15.6). */
    public const TAG = 'codemode-sandbox:0.1';

    /** The label that holds the engine protocol of the image. */
    public const LABEL = 'codemode.protocol';

    /** The command that builds or pulls the image. */
    public const SCRIPT = 'vendor/bin/codemode-sandbox-image';

    private function __construct() {}

    /**
     * Check that the image exists and carries protocol 2. Throws the fault of
     * section 11: the daemon does not answer (unreachable), the image is
     * missing (not_installed), the label is wrong (misconfigured).
     *
     * @throws RunnerUnavailable
     */
    public static function check(string $binary, string $image, float $timeoutSeconds): void
    {
        $result = Proc::run([Proc::resolve($binary), 'image', 'inspect', '--format', '{{ index .Config.Labels "'.self::LABEL.'" }}', $image], timeoutSeconds: $timeoutSeconds);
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
        $label = trim($result->stdout);
        if ($label !== (string) Session::PROTOCOL) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Misconfigured, sprintf(
                'the image %s has %s, contract 1 needs %s=%d. Run %s --build.',
                $image,
                $label === '' || $label === '<no value>' ? 'no '.self::LABEL.' label' : self::LABEL.'='.$label,
                self::LABEL,
                Session::PROTOCOL,
                self::SCRIPT,
            ));
        }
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
