<?php

declare(strict_types=1);

// The replay bridge against its journal, on a local stand-in for a sandbox: the static engine of
// codemode/runner-process runs as a local process. No container is needed.
//
// A round replays the recorded calls of the journal. When the program asks for another call than
// the journal holds, the run fails with runtime and a message that names both calls. The engine is
// deterministic (rule 9.1), so a live run meets this only when the journal is not of this program.

use CodeMode\ErrorType;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\Sandbox\Bridges\Journal;
use CodeMode\Sandbox\Bridges\ReplayBridge;
use CodeMode\Sandbox\Bridges\RunContext;
use CodeMode\Sandbox\Contracts\SandboxInstance;
use CodeMode\Sandbox\ExecResult;
use CodeMode\Sandbox\SandboxSpec;
use CodeMode\Testing\FakeBridge;

/**
 * A sandbox that is a local directory, with local processes. With
 * $lateCleanup, an exec that is stopped removes its input file late: at the
 * next write, after the file is written. A sandbox whose exec goes on after
 * the stop (docker exec: killing the client does not stop the command) can
 * do the same. With $ownUser, the box has a run user and a private
 * environment: the files of a run are in a directory of the run user.
 */
final class LocalBox implements SandboxInstance
{
    private string $dir;

    private ?string $late = null;

    public function __construct(private readonly string $engine, private readonly bool $lateCleanup = false, private readonly bool $ownUser = false)
    {
        $this->dir = sys_get_temp_dir().'/codemode-replay-'.bin2hex(random_bytes(4)).'/';
        mkdir($this->dir, 0o700);
    }

    public function id(): string
    {
        return 'local';
    }

    public function spec(): SandboxSpec
    {
        return new SandboxSpec(engine: $this->engine);
    }

    public function scratch(): string
    {
        return $this->dir;
    }

    public function exec(array $argv, int $timeoutSeconds, ?Closure $onOutput = null, array $env = [], ?string $user = null): ExecResult
    {
        $proc = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env === [] ? null : [...getenv(), ...$env]);
        $stdout = '';
        $stderr = '';
        $stopped = true;
        try {
            while (! feof($pipes[1])) {
                $chunk = (string) fread($pipes[1], 65536);
                $stdout .= $chunk;
                if ($chunk !== '' && $onOutput !== null) {
                    $onOutput('stdout', $chunk);
                }
            }
            $stderr = (string) stream_get_contents($pipes[2]);
            $stopped = false;
        } finally {
            if ($stopped && $this->lateCleanup) {
                $this->late = $argv[3] ?? $env['CM_FILE'] ?? null;
            }
            proc_terminate($proc, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
        }

        return new ExecResult($stdout, $stderr, $code);
    }

    public function privateEnv(): bool
    {
        return $this->ownUser;
    }

    public function inlineLimit(): int
    {
        return 0;
    }

    public function runUser(): ?string
    {
        return $this->ownUser ? '65534:65534' : null;
    }

    public function write(string $path, string $contents, ?string $user = null, float $timeoutSeconds = 30.0): void
    {
        if ($user !== null && ! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o700);
        }
        file_put_contents($path, $contents);
        if ($this->late !== null) {
            @unlink($this->late);
            $this->late = null;
        }
    }

    public function read(string $path, float $timeoutSeconds = 30.0): string
    {
        return (string) file_get_contents($path);
    }

    public function release(string $prefix): void
    {
        foreach (glob($prefix.'*') ?: [] as $file) {
            @unlink($file);
        }
        if (str_ends_with($prefix, '/')) {
            @rmdir($prefix);
        }
    }

    public function alive(): bool
    {
        return true;
    }

    public function age(): float
    {
        return 0.0;
    }

    public function stop(): void
    {
        @rmdir($this->dir);
    }
}

function replayRun(string $source, Journal $journal, FakeBridge $tools, bool $lateCleanup = false, bool $ownUser = false): CodeMode\RunResult
{
    $box = new LocalBox(dirname(__DIR__, 3).'/runner-process/bin/codemode-engine-musl', $lateCleanup, $ownUser);
    $ctx = new RunContext($source, $tools, new Limits(timeoutMs: 5_000), new RunInputs(1_796_083_200_000, 1), 10_000, 4_194_304, 33_554_432);
    $ctx->user = $box->runUser();
    try {
        return ReplayBridge::run($box, $ctx, [], $journal);
    } finally {
        $box->stop();
    }
}

function recorded(int $id, string $name, string $args, string $value): array
{
    return ['name' => $name, 'args' => $args, 'line' => '{"t":"result","id":'.$id.',"ok":true,"value":'.$value."}\n"];
}

it('replays a recorded call and does not run it again', function () {
    $ran = 0;
    $tools = new FakeBridge(['add' => function (array $a) use (&$ran) {
        $ran++;

        return $a['x'] + 1;
    }]);
    $journal = new Journal;
    $journal->entries[1] = recorded(1, 'add', '{"x":1}', '41');

    $result = replayRun('const a = await tools.add({ x: 1 }); const b = await tools.add({ x: a }); return [a, b];', $journal, $tools);

    expect($result->json)->toBe('[41,42]')
        ->and($ran)->toBe(1)
        ->and($journal->count())->toBe(2);
});

it('fails with runtime when the program asks for another tool than the journal holds', function () {
    $journal = new Journal;
    $journal->entries[1] = recorded(1, 'other', '{"x":1}', '1');

    $result = replayRun('return await tools.add({ x: 1 });', $journal, new FakeBridge(['add' => fn () => 1, 'other' => fn () => 1]));

    expect($result->ok)->toBeFalse()
        ->and($result->error->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toStartWith('Replay mismatch at tool call 1: the program asked for tools.add({"x":1}), but the journal has tools.other({"x":1}).')
        ->and($result->stats['replayMismatch'] ?? null)->toBe(1);
});

it('fails with runtime when the arguments differ from the journal', function () {
    $journal = new Journal;
    $journal->entries[1] = recorded(1, 'add', '{"x":2}', '1');

    $result = replayRun('return await tools.add({ x: 1 });', $journal, new FakeBridge(['add' => fn () => 1]));

    expect($result->error?->type)->toBe(ErrorType::Runtime)
        ->and($result->error->message)->toContain('tools.add({"x":1}), but the journal has tools.add({"x":2})');
});

it('gives each round its own input file, so that a late cleanup of a stopped round does not remove the input of the next round', function () {
    $tools = new FakeBridge(['add' => fn (array $a) => $a['x'] + 1]);

    $result = replayRun('const a = await tools.add({ x: 1 }); const b = await tools.add({ x: a }); return [a, b];', new Journal, $tools, lateCleanup: true);

    expect($result->error)->toBeNull()
        ->and($result->json)->toBe('[2,3]');
});

it('gives each round its own input file also when the run has its own user and directory', function () {
    $tools = new FakeBridge(['add' => fn (array $a) => $a['x'] + 1]);

    $result = replayRun('const a = await tools.add({ x: 1 }); const b = await tools.add({ x: a }); return [a, b];', new Journal, $tools, lateCleanup: true, ownUser: true);

    expect($result->error)->toBeNull()
        ->and($result->json)->toBe('[2,3]');
});
