<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\ProgramInput;
use CodeMode\Process\Exchange;
use CodeMode\Process\Session;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Bridges\MailboxBridge;
use CodeMode\Sandbox\Bridges\ReplayBridge;
use CodeMode\Sandbox\Bridges\RunContext;
use CodeMode\Sandbox\Exceptions\SandboxGone;

/**
 * Runs a program with the engine of the process runner (codemode-engine,
 * static musl build) in a new container for each run (rule 12.3).
 *
 * The isolation is the container around the engine's own layers (no I/O
 * code, seccomp, rlimits). The host does not trust the engine: it uses the
 * Session of the process runner for every message.
 *
 * Faults (section 11): the daemon does not answer → unreachable; the image
 * is missing → not_installed; the image has no protocol 2 label →
 * misconfigured; the container is removed while the program runs → lost.
 */
final class SandboxRunner implements CodeRunner
{
    public const DRIVER = 'sandbox';

    /** Seconds a container may live after the end of the run's time, before it ends by itself. */
    private const AGE_MARGIN = 30;

    private bool $imageChecked = false;

    /**
     * @param  DockerCliAdapter  $adapter  the docker or podman CLI
     * @param  int  $startTimeoutMs  the start bound of rule 8.2: container start and engine start, up to `ready`
     */
    public function __construct(
        private readonly DockerCliAdapter $adapter = new DockerCliAdapter,
        public readonly Bridge $bridge = Bridge::Stdin,
        public readonly string $image = Image::TAG,
        public readonly int $startTimeoutMs = 10_000,
        private readonly int $maxLineBytes = 4_194_304,
        private readonly int $maxDecodeBytes = 33_554_432,
    ) {}

    public function adapter(): DockerCliAdapter
    {
        return $this->adapter;
    }

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        $limits ??= new Limits;
        $inputs = ($inputs ?? new RunInputs)->resolve();
        $inputJson = ProgramInput::encode($input);
        if (ProgramInput::tooDeep($inputJson)) {
            return ProgramInput::limit($inputs);
        }
        $maxAge = (int) ceil(($this->startTimeoutMs + $limits->timeoutMs + Exchange::KILL_AFTER_MS) / 1000) + self::AGE_MARGIN;
        $spec = SandboxSpec::forLimits($limits, $this->image, maxAgeSeconds: $maxAge);
        $stats = [];

        // Rule 11.4: one retry of a start fault, after 20 to 50 ms, only before the program started.
        for ($attempt = 1; ; $attempt++) {
            $started = false;
            try {
                if (! $this->imageChecked) {
                    Image::check($this->adapter->binary, $this->image, $this->startTimeoutMs / 1000);
                    $this->imageChecked = true;
                }

                return $this->bridge === Bridge::Stdin
                    ? $this->runStdin($source, $bridge, $limits, $inputs, $spec, $stats, $started, $inputJson)
                    : $this->runInBox($source, $bridge, $limits, $inputs, $spec, $stats, $started, $inputJson);
            } catch (RunnerUnavailable $e) {
                if ($started || $e->reason !== RunnerFault::Unreachable) {
                    throw $e;
                }
                // A start that failed: say why when the image is the cause (not_installed, misconfigured).
                $this->imageChecked = false;
                Image::check($this->adapter->binary, $this->image, max(1.0, $this->startTimeoutMs / 1000));
                $this->imageChecked = true;
                if ($attempt > 1) {
                    throw $e;
                }
                usleep(random_int(20_000, 50_000));
            }
        }
    }

    /**
     * The engine is the main process of the container. The loop is the one of the process runner.
     *
     * @param  array<string, int|float>  $stats
     */
    private function runStdin(string $source, ToolBridge $bridge, Limits $limits, RunInputs $inputs, SandboxSpec $spec, array $stats, bool &$started, string $inputJson): RunResult
    {
        $name = $this->adapter->newName();
        $session = new Session($limits, $bridge, bin2hex(random_bytes(16)), $this->maxLineBytes, 'seccomp', $this->maxDecodeBytes, Image::SCRIPT.' --build');
        $exchange = new Exchange(self::DRIVER, $this->adapter->engineCommand($spec, $name), $session, $bridge, $limits, $inputs, $this->startTimeoutMs, $this->maxLineBytes, null, Proc::environment(), $inputJson);
        try {
            return $exchange->run($source, $stats);
        } finally {
            $started = $session->ready;
            if (! $session->done) {
                // The engine did not end by itself: the host killed the docker client, which does not stop the container (rule 12.6).
                $this->adapter->remove($name);
            }
        }
    }

    /**
     * A container that sleeps; the engine runs in it through `docker exec`.
     *
     * @param  array<string, int|float>  $stats
     */
    private function runInBox(string $source, ToolBridge $bridge, Limits $limits, RunInputs $inputs, SandboxSpec $spec, array $stats, bool &$started, string $inputJson): RunResult
    {
        $ctx = new RunContext($source, $bridge, $limits, $inputs, $this->startTimeoutMs, $this->maxLineBytes, $this->maxDecodeBytes, $inputJson);
        $box = $this->adapter->start($spec, $ctx->startSeconds());
        $ctx->user = $box->runUser();
        try {
            return $this->bridge === Bridge::Mailbox
                ? MailboxBridge::run($box, $ctx, $stats)
                : ReplayBridge::run($box, $ctx, $stats);
        } catch (SandboxGone $e) {
            throw $ctx->programStarted()
                ? new RunnerUnavailable(self::DRIVER, RunnerFault::Lost, 'the sandbox was removed or stopped while the program ran: '.$e->getMessage(), $ctx->toolCalls, $e)
                : new RunnerUnavailable(self::DRIVER, RunnerFault::Unreachable, 'the sandbox was removed or stopped before the program started: '.$e->getMessage(), 0, $e);
        } finally {
            $started = $ctx->programStarted();
            $box->stop();
        }
    }
}
