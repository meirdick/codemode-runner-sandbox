<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use RuntimeException;

/**
 * @internal Thrown from an onOutput callback when the host needs no more
 * output of the exec: the engine sent `done`, or the host ended the run.
 * The adapter stops waiting (it kills its client; the command in the sandbox
 * ends by itself) and rethrows; the bridge catches it.
 */
final class StopExec extends RuntimeException {}
