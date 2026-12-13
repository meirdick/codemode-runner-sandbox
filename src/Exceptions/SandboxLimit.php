<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Exceptions;

use RuntimeException;

/**
 * The data of a run does not fit a fixed size of the sandbox: the inbox
 * (results the engine has not read yet) or the output of one exec that the
 * backend keeps in memory. The program caused it with its tool calls, so
 * the bridge returns a `limit` RunResult with this message, not
 * RunnerUnavailable. The message is written for the model.
 */
final class SandboxLimit extends RuntimeException {}
