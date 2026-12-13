<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use CodeMode\ErrorType;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Process\Session;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Sandbox\Contracts\SandboxInstance;
use CodeMode\Sandbox\Exceptions\SandboxGone;
use CodeMode\Sandbox\SandboxRunner;
use LogicException;

/**
 * @internal Turn the host's view of a run into a RunResult or a fault, with
 * the rules of section 11 and the exit codes of a sandbox: 124 and 137 from
 * `timeout`, 137 from the cgroup OOM killer, 152 for SIGXCPU, and a sandbox
 * that is gone.
 */
final class Finish
{
    /** Exit code of the mailbox command when it cannot make the private directory of the run. */
    public const NO_RUN_DIRECTORY = 90;

    /**
     * @param  array<string, int|float>  $stats
     * @param  int|null  $toolCalls  tool calls that the host ran, when not the session's count
     *
     * @throws RunnerUnavailable
     */
    public static function result(Session $session, RunContext $ctx, ?int $exitCode, string $stderr, bool $timedOut, array $stats, ?SandboxInstance $box = null, ?int $toolCalls = null): RunResult
    {
        $ctx->observe($session);
        $calls = max($toolCalls ?? 0, $session->toolCalls);
        if ($session->fault !== null) {
            throw new RunnerUnavailable(SandboxRunner::DRIVER, $session->fault, $session->faultDetail, $ctx->programStarted() ? $calls : 0);
        }
        $stderr = trim(substr($stderr, 0, 2_000));
        if (! $session->ended()) {
            if (! $ctx->programStarted()) {
                // The engine never started the program: a fault of the sandbox or of the runner.
                if (SandboxGone::matches($stderr) || ($box !== null && in_array($exitCode, [137, null], true) && ! $box->alive())) {
                    throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, "the sandbox is gone or stopped before the program started. {$stderr}");
                }
                if ($timedOut || hrtime(true) >= $ctx->hardDeadline()) {
                    throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, "the sandbox did not start the program within {$ctx->startTimeoutMs} ms (start_timeout_ms)");
                }
                if (str_contains($stderr, 'protocol mismatch')) {
                    throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Misconfigured, "{$stderr} Run {$session->command}.");
                }
                throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Unreachable, sprintf('the engine in the sandbox stopped before it started the program (exit code %s). %s', var_export($exitCode, true), $stderr));
            }
            if (hrtime(true) >= $ctx->hardDeadline() || ($timedOut && hrtime(true) >= $ctx->programDeadline()) || in_array($exitCode, [124, 152], true)) {
                $session->fail(ErrorType::Limit, $session->timeMessage());
            } elseif (preg_match('/out of memory|memory allocation of \d+ bytes failed/i', $stderr) === 1) {
                $session->fail(ErrorType::Limit, $session->memoryMessage());
            } else {
                // Removed or stopped from outside, or killed for a reason that is not a limit of this run.
                $gone = $box !== null && ! $box->alive() ? 'the sandbox was removed or stopped while the program ran' : 'the engine stopped while the program ran';
                throw new RunnerUnavailable(SandboxRunner::DRIVER, RunnerFault::Lost, sprintf('%s (exit code %s). %s', $gone, var_export($exitCode, true), $stderr), $calls);
            }
        }
        $outcome = $session->outcome ?? throw new LogicException('A run that ended has an outcome.');
        $stats = [...$stats, ...$session->engineStats, 'startMs' => $ctx->startMs()];
        $durationMs = $ctx->durationMs();

        return $outcome->ok
            ? RunResult::success((string) $outcome->json, $ctx->inputs, $outcome->noValue, $session->logs, $calls, $durationMs, $stats)
            : RunResult::failure($outcome->error ?? throw new LogicException('A failed outcome has an error.'), $ctx->inputs, $session->logs, $calls, $durationMs, $stats);
    }
}
