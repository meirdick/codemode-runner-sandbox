<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunAborted;
use CodeMode\Exceptions\ToolCallFailed;
use CodeMode\Limits;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Adapters\DockerCliInstance;
use CodeMode\Sandbox\Adapters\Proc;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Sandbox\SandboxSpec;
use CodeMode\Testing\FakeBridge;

require_once __DIR__.'/../Attack/Support.php';

function boxShell(DockerCliInstance $box, string $script): string
{
    return $box->exec(['sh', '-c', '{ '.$script.'; } 2>&1'], 20)->stdout;
}

it('gives the container no network', function (string $provider) {
    requireImage($provider);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits(new Limits));
    try {
        $out = boxShell($box, 'cut -d: -f1 /proc/net/dev | tail -n +3 | tr -d " "; wget -T 2 -q -O- http://1.1.1.1/ ; echo "wget=$?"');
        expect(trim(explode("\n", $out)[0]))->toBe('lo')
            ->and($out)->toContain('wget=1')
            ->and($box->inspect()['HostConfig']['NetworkMode'])->toBe('none');
    } finally {
        $box->stop();
    }
})->with(providers());

it('has a read-only root, no capabilities, no-new-privileges, no /dev/shm and a non-root user', function (string $provider) {
    requireImage($provider);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits(new Limits));
    try {
        $out = boxShell($box, 'touch /usr/x; echo uid=$(id -u); grep -E "^(CapEff|CapBnd|NoNewPrivs)" /proc/self/status; ls /dev/shm');
        expect($out)->toContain('Read-only file system')
            ->and($out)->toContain('uid=65534')
            ->and($out)->toMatch('/CapEff:\s+0000000000000000/')
            ->and($out)->toMatch('/CapBnd:\s+0000000000000000/')
            ->and($out)->toMatch('/NoNewPrivs:\s+1/')
            ->and($out)->toContain('/dev/shm: No such file');
        $host = $box->inspect()['HostConfig'];
        expect($host['ReadonlyRootfs'])->toBeTrue()
            ->and($host['SecurityOpt'])->toContain('no-new-privileges')
            ->and($host['Init'])->toBeTrue()
            ->and($host['IpcMode'])->toBe('none');
    } finally {
        $box->stop();
    }
})->with(providers());

it('gives each process in the container a core limit of 1 byte', function (string $provider) {
    // awk and sh of the mailbox and replay bridges copy tool results. Docker does not pass the core
    // limit of its client to a container, so a crash of one of them went to the core handler of
    // the host. A limit of exactly 1 byte makes the kernel skip the core (packages/codemode/README.md).
    requireImage($provider);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits(new Limits));
    try {
        $sh = boxShell($box, 'grep "^Max core file size" /proc/self/limits');
        $awk = $box->exec(['awk', '/^Max core file size/ { print }', '/proc/self/limits'], 20)->stdout;
        $ulimits = $box->inspect()['HostConfig']['Ulimits'] ?? [];
    } finally {
        $box->stop();
    }

    expect($sh)->toMatch('/^Max core file size\s+1\s+1\s+bytes/')
        ->and($awk)->toMatch('/^Max core file size\s+1\s+1\s+bytes/')
        ->and(array_values(array_filter($ulimits, fn (array $u): bool => strtolower((string) ($u['Name'] ?? '')) === 'core' || strtolower((string) ($u['Name'] ?? '')) === 'rlimit_core')))
        ->toHaveCount(1);
})->with(providers());

it('sets memory, pids and CPU limits of the container from the Limits object', function (string $provider) {
    requireImage($provider);
    $limits = new Limits(maxMemoryBytes: 96 * 1_048_576);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits($limits));
    try {
        $host = $box->inspect()['HostConfig'];
        $expected = $limits->maxMemoryBytes + SandboxSpec::MEMORY_HEADROOM;
        expect($host['Memory'])->toBe($expected)
            ->and($host['MemorySwap'])->toBe($expected)
            ->and($host['PidsLimit'])->toBe(32)
            ->and($host['NanoCpus'])->toBe(1_000_000_000);
        $out = boxShell($box, 'i=0; while [ $i -lt 60 ]; do sleep 3 & i=$((i+1)); done; echo spawned $i');
        expect($out)->toMatch('/can\'t fork|Resource temporarily unavailable/');
    } finally {
        $box->stop();
    }
})->with(providers());

it('runs the engine with its own layers in the container', function (string $provider) {
    requireImage($provider);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits(new Limits));
    try {
        $out = boxShell($box, $box->spec()->engine.' --sandbox-selftest');
        expect($out)->toContain('layers: close-fds+rlimits+nodump+seccomp')
            ->and($out)->toContain('open(/etc/passwd) = -1 Operation not permitted')
            ->and($out)->toContain('socket(AF_INET) = -1 Operation not permitted')
            ->and($out)->toContain('execve(/bin/sh) = -1 Operation not permitted');
    } finally {
        $box->stop();
    }
})->with(providers());

/** Read the stdout of an exec until a line of type $type comes. Returns the line, or null after $seconds. */
function boxEngineLine($stdout, string &$buffer, string $type, float $seconds = 10.0): ?array
{
    $until = microtime(true) + $seconds;
    while (true) {
        while (($at = strpos($buffer, "\n")) !== false) {
            $line = json_decode(substr($buffer, 0, $at), true);
            $buffer = substr($buffer, $at + 1);
            if (is_array($line) && ($line['t'] ?? null) === $type) {
                return $line;
            }
        }
        $left = $until - microtime(true);
        if ($left <= 0) {
            return null;
        }
        $read = [$stdout];
        $write = $except = [];
        if (@stream_select($read, $write, $except, 0, (int) min(200_000, $left * 1e6)) > 0) {
            $chunk = fread($stdout, 65_536);
            if ($chunk === '' || $chunk === false) {
                return null;
            }
            $buffer .= $chunk;
        }
    }
}

it('makes the engine and the --inbox relay not dumpable in the container, from before the run message on', function (string $provider) {
    // A core of the engine or of the relay copies tool results out of the sandbox (to
    // systemd-coredump on the host). A process with PR_SET_DUMPABLE 0 makes no core, and its
    // /proc/<pid> files belong to root. The shell of the check is the control: it is dumpable and
    // its files belong to the container user. The end is SIGKILL, which makes no core.
    requireImage($provider);
    $box = (new DockerCliAdapter($provider))->start(SandboxSpec::forLimits(new Limits));
    $engine = $box->spec()->engine;
    $owners = [];
    $open = [];
    try {
        foreach (['stdin', 'input', 'inbox'] as $transport) {
            $args = match ($transport) {
                'stdin' => [],
                'input' => ['--input', '/workspace/nocore-in'],
                'inbox' => ['--inbox', '/workspace/nocore.'],
            };
            if ($transport === 'input') {
                // A FIFO: the engine waits in open() until a writer comes, before the run message.
                expect(boxShell($box, 'mkfifo /workspace/nocore-in && echo made'))->toContain('made');
            }
            $proc = proc_open([$provider, 'exec', '-i', $box->id(), $engine, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, Proc::environment());
            stream_set_blocking($pipes[1], false);
            $open[] = [$proc, $pipes];
            $buffer = '';
            $count = $transport === 'inbox' ? 2 : 1;
            $look = function (string $point) use ($box, $engine, $transport, $count, &$owners): void {
                $until = microtime(true) + 10.0;
                do {
                    $out = boxShell($box, 'echo "control $(stat -c %u /proc/$$/environ) 0"; for p in $(pgrep -f "^'.$engine.'"); do echo "$p $(stat -c %u /proc/$p/environ) $(cut -d" " -f4 /proc/$p/stat)"; done');
                    $rows = [];
                    foreach (explode("\n", trim($out)) as $row) {
                        [$pid, $owner, $parent] = explode(' ', $row) + [null, null, null];
                        $rows[$pid] = [(int) $owner, $parent];
                    }
                    $control = $rows['control'][0] ?? null;
                    unset($rows['control']);
                    $done = count($rows) === $count && array_sum(array_map(fn ($r) => $r[0], $rows)) === 0;
                    if (! $done) {
                        usleep(50_000);
                    }
                } while (! $done && microtime(true) < $until);
                $owners["{$transport} {$point} control"] = $control;
                foreach ($rows as [$owner, $parent]) {
                    // With --inbox the relay is the process whose parent is no engine.
                    $role = $transport === 'inbox' && ! isset($rows[$parent]) ? 'relay' : 'engine';
                    $owners["{$transport} {$point} {$role}"] = $owner;
                }
            };
            $feed = null;
            $send = function (string $line, int $n) use ($transport, $pipes, $box, $provider, &$feed, &$open): void {
                if ($transport === 'stdin') {
                    fwrite($pipes[0], $line);
                } elseif ($transport === 'input') {
                    if ($feed === null) {
                        // The writer of the FIFO: a cat in the container that the test feeds.
                        $proc = proc_open([$provider, 'exec', '-i', $box->id(), 'sh', '-c', 'cat > /workspace/nocore-in'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $feedPipes, null, Proc::environment());
                        $open[] = [$proc, $feedPipes];
                        $feed = $feedPipes[0];
                    }
                    fwrite($feed, $line);
                } else {
                    $box->write("/workspace/nocore.{$n}.in", $line);
                }
            };

            $look('before the run message');
            $send(CodeMode\Process\Exchange::runMessage(bin2hex(random_bytes(16)), 'await tools.wait({}); while (true) {}', ['wait'], new Limits(timeoutMs: 20_000), new CodeMode\RunInputs(0, 1), 4_194_304), 0);
            $call = boxEngineLine($pipes[1], $buffer, 'call');
            expect($call['name'] ?? null)->toBe('wait', "{$transport}: no call from the engine");
            $look('during a tool call');
            $send('{"t":"result","id":'.$call['id'].',"ok":true,"value":1}'."\n", 1);
            usleep(200_000);
            expect(boxEngineLine($pipes[1], $buffer, 'done', 0.2))->toBeNull();
            $look('in a busy program');
            boxShell($box, 'pkill -KILL -f "^'.$engine.'"');
        }
    } finally {
        $box->stop();
        foreach ($open as [$proc, $pipes]) {
            foreach ($pipes as $pipe) {
                is_resource($pipe) && fclose($pipe);
            }
            proc_close($proc);
        }
    }

    $want = [];
    foreach ($owners as $key => $owner) {
        $want[$key] = str_ends_with($key, 'control') ? 65534 : 0;
    }
    expect($owners)->toBe($want)
        ->and(count($owners))->toBe(3 * 2 + 3 * 2 + 3 * 3);
})->with(providers());

it('starts a new container for each run and removes it after the run (rule 12.3)', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $seen = [];
    $tools = new FakeBridge(['where' => function () use ($provider, $prefix, &$seen) {
        $seen[] = attackContainers($provider, $prefix);

        return 1;
    }]);
    $runner = new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge);
    $runner->run('await tools.where({}); return 1;', $tools);
    $runner->run('await tools.where({}); return 2;', $tools);

    expect($seen)->toHaveCount(2)
        ->and($seen[0])->toHaveCount(1)
        ->and($seen[1])->toHaveCount(1)
        ->and($seen[0][0])->not->toBe($seen[1][0])
        ->and(attackWaitGone($provider, $prefix, 5.0))->toBe([]);
})->with(providerBridges());

it('gives the next run nothing that a process in the container of a run left (rule 12.3)', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $planted = false;
    $plant = new FakeBridge(['plant' => function () use ($provider, $prefix, &$planted) {
        $name = attackContainers($provider, $prefix)[0] ?? '';
        $script = 'echo left > /workspace/left; '.file_get_contents(ATTACK_FIXTURES.'/forgers/file.sh');
        $planted = Proc::run([$provider, 'exec', '-d', $name, 'sh', '-c', $script], env: Proc::environment())->exitCode === 0;
        usleep(200_000);

        return 1;
    }]);
    $runner = new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge);
    $runner->run('await tools.plant({}); return 0;', $plant);
    $listing = null;
    $real = new FakeBridge(['real' => function () use ($provider, $prefix, &$listing) {
        $name = attackContainers($provider, $prefix)[0] ?? '';
        $listing = Proc::run([$provider, 'exec', $name, 'sh', '-c', 'ls -A /workspace; ps -o args | grep -c "while true" || true'], env: Proc::environment())->stdout;
        usleep(500_000);

        return 'REAL';
    }]);
    $result = $runner->run('return await tools.real({});', $real);

    expect($planted)->toBeTrue()
        ->and($result->json)->toBe('"REAL"')
        ->and((string) $listing)->not->toContain('left')
        ->and(attackWaitGone($provider, $prefix, 5.0))->toBe([]);
})->with(providerBridges());

it('stops a busy loop at the time limit and leaves no container', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $t = microtime(true);
    $loop = (new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge))->run('while (true) {}', new FakeBridge, new Limits(timeoutMs: 500));
    $ms = (microtime(true) - $t) * 1000;

    expect($loop->ok)->toBeFalse()
        ->and($loop->error->type->value)->toBe('limit')
        ->and($loop->error->message)->toBe('Time limit exceeded: the run took more than 500 ms.')
        ->and($loop->durationMs)->toBeLessThan(1_500.0)
        ->and($ms)->toBeLessThan(5_000.0)
        ->and(attackWaitGone($provider, $prefix, 5.0))->toBe([]);
})->with(providerBridges());

it('stops a program at the memory limit', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))
        ->run('const a = []; while (true) { a.push("x".repeat(1024) + a.length); }', new FakeBridge, new Limits(maxMemoryBytes: 16 * 1_048_576));

    expect($result->ok)->toBeFalse()
        ->and($result->error->type->value)->toBe('limit')
        ->and($result->error->message)->toBe('Memory limit exceeded: a run can use at most 16777216 bytes.');
})->with(providerBridges());

it('removes the container when the bridge throws RunAborted, and throws it again (rules 4.8, 12.6)', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $prefix = attackPrefix();
    $tools = new FakeBridge(['stop' => fn () => throw new RunAborted('user stop')]);
    $thrown = null;
    try {
        (new SandboxRunner(new DockerCliAdapter($provider, namePrefix: $prefix), $bridge))->run('await tools.stop({}); return 1;', $tools);
    } catch (RunAborted $e) {
        $thrown = $e->getMessage();
    }

    expect($thrown)->toBe('user stop')
        ->and(attackWaitGone($provider, $prefix, 10.0))->toBe([]);
})->with(providerBridges());

it('moves a 1 MB tool result and a failed tool call', function (string $provider, Bridge $bridge) {
    requireImage($provider);
    $big = str_repeat('a', 1_000_000);
    $tools = new FakeBridge([
        'big' => fn () => ['text' => $big],
        'fail' => fn () => throw new ToolCallFailed('no such user'),
    ]);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), $bridge))
        ->run('const r = await tools.big({}); let m; try { await tools.fail({}); } catch (e) { m = e.message; } return [r.text.length, m];', $tools);

    expect($result->json)->toBe('[1000000,"no such user"]')->and($result->toolCalls)->toBe(2);
})->with(providerBridges());

it('sends the same nowMs and seed in every replay round (rule 9.3)', function (string $provider) {
    requireImage($provider);
    $tools = new FakeBridge(['echo' => fn ($a) => $a]);
    $inputs = new CodeMode\RunInputs(nowMs: 1_700_000_000_000, seed: 42);
    $result = (new SandboxRunner(new DockerCliAdapter($provider), Bridge::Replay))
        ->run('const a = [Date.now(), Math.random()]; await tools.echo({}); await tools.echo({}); return [...a, Date.now(), Math.random()];', $tools, null, $inputs);
    $value = json_decode((string) $result->json, true);

    expect($result->ok)->toBeTrue()
        ->and($result->stats['rounds'])->toBe(3)
        ->and($value[0])->toBe(1_700_000_000_000)
        ->and($value[2])->toBe(1_700_000_000_000)
        ->and($result->inputs->seed)->toBe(42);
})->with(providers());
