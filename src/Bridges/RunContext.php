<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use CodeMode\Contracts\ToolBridge;
use CodeMode\Limits;
use CodeMode\Process\Exchange;
use CodeMode\Process\Session;
use CodeMode\RunInputs;
use CodeMode\Sandbox\Image;

/**
 * @internal One run: the protocol 2 run message and the host's view of time.
 *
 * Time (rule 8.2): the start of the sandbox and of the engine, until the
 * first `ready`, is runner start, bounded by start_timeout_ms. The program
 * starts at the first `ready`; timeoutMs counts from it. In the replay
 * bridge only the first round's start is runner start: later rounds run
 * within timeoutMs.
 */
final class RunContext
{
    /** The host gives up this long after the program deadline (rule 8.3 allows 1000 ms). */
    public const KILL_AFTER_MS = 800;

    public readonly string $nonce;

    public readonly string $runId;

    /** @var list<string> */
    public readonly array $tools;

    public readonly int|float $started;

    /** The user of this run in the sandbox ("uid:gid"), or null for the sandbox user. */
    public ?string $user = null;

    /** Tool calls that the host ran, for a fault after the program start (rule 11.3). */
    public int $toolCalls = 0;

    /** hrtime of the first `ready`: the program start. */
    public int|float|null $readyAt = null;

    public function __construct(
        public readonly string $source,
        public readonly ToolBridge $bridge,
        public readonly Limits $limits,
        public readonly RunInputs $inputs,
        public readonly int $startTimeoutMs,
        public readonly int $maxLineBytes,
        public readonly int $maxDecodeBytes,
        public readonly string $inputJson = 'null',
    ) {
        $this->nonce = bin2hex(random_bytes(16));
        $this->runId = bin2hex(random_bytes(8));
        $this->tools = array_map(fn ($d) => $d->name, $bridge->definitions());
        $this->started = hrtime(true);
    }

    /** A new Session for one exec. After the program start, its deadline is the run's. */
    public function session(): Session
    {
        $session = new Session($this->limits, $this->bridge, $this->nonce, $this->maxLineBytes, 'seccomp', $this->maxDecodeBytes, Image::SCRIPT.' --build');
        if ($this->readyAt !== null) {
            $session->fixDeadline($this->programDeadline());
        }

        return $session;
    }

    /** Take the program start from the first session that is ready. */
    public function observe(Session $session): void
    {
        if ($this->readyAt === null && $session->ready) {
            $this->readyAt = $session->readyAt;
        }
    }

    public function programStarted(): bool
    {
        return $this->readyAt !== null;
    }

    /** hrtime after which the program has used its time (before the start: the start bound plus timeoutMs). */
    public function programDeadline(): int|float
    {
        return ($this->readyAt ?? $this->startDeadline()) + $this->limits->timeoutMs * 1_000_000;
    }

    public function startDeadline(): int|float
    {
        return $this->started + $this->startTimeoutMs * 1_000_000;
    }

    /** hrtime after which the host gives up on the sandbox. */
    public function hardDeadline(): int|float
    {
        return $this->programDeadline() + self::KILL_AFTER_MS * 1_000_000;
    }

    /** Seconds the sandbox may run a command, rounded up, plus one. */
    public function execSeconds(): int
    {
        return (int) ceil(max(0, $this->hardDeadline() - hrtime(true)) / 1e9) + 1;
    }

    /** Seconds left of the start bound, at least 1. */
    public function startSeconds(): float
    {
        return max(1.0, ($this->startDeadline() - hrtime(true)) / 1e9);
    }

    /** Milliseconds of program time left, at least 1. */
    public function remainingMs(): int
    {
        return max(1, intdiv((int) ($this->programDeadline() - hrtime(true)), 1_000_000));
    }

    /** The run message (one line with \n). A replay round gets the time left of the run. */
    public function runMessage(?int $timeoutMs = null): string
    {
        $limits = $timeoutMs === null ? $this->limits : new Limits(max(100, $timeoutMs), $this->limits->maxToolCalls, $this->limits->maxOutputBytes, $this->limits->maxMemoryBytes);

        return Exchange::runMessage($this->nonce, $this->source, $this->tools, $limits, $this->inputs, $this->maxLineBytes, $this->inputJson);
    }

    /** Milliseconds from the program start to now: RunResult::$durationMs. */
    public function durationMs(): float
    {
        return $this->readyAt === null ? 0.0 : max(0.0, (hrtime(true) - $this->readyAt) / 1e6);
    }

    public function startMs(): float
    {
        return round((($this->readyAt ?? hrtime(true)) - $this->started) / 1e6, 3);
    }
}
