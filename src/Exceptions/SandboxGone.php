<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Exceptions;

use RuntimeException;

/**
 * @internal The sandbox does not exist any more, or it stopped: `docker rm`,
 * a daemon restart, the end of its maximum age. A program cannot cause this.
 * The runner turns it into RunnerUnavailable: `unreachable` before the
 * program started, `lost` after (rule 11.3).
 */
final class SandboxGone extends RuntimeException
{
    /** Text of docker and podman for a container that is gone or stopped. */
    public const PATTERN = '/No such container|is not running|no container with (name|id)|container .* does not exist/i';

    public static function matches(string $stderr): bool
    {
        return preg_match(self::PATTERN, $stderr) === 1;
    }
}
