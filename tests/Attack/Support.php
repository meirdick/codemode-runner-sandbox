<?php

declare(strict_types=1);

// Helpers of the attack tests (ATTACKS.md).

use CodeMode\Sandbox\Adapters\Proc;

const ATTACK_FIXTURES = __DIR__.'/fixtures';

/** A container name prefix of one test, so that the test sees only its own containers. */
function attackPrefix(): string
{
    return 'codemode-att-'.bin2hex(random_bytes(4)).'-';
}

/** Containers (running or stopped) whose name starts with $prefix. */
function attackContainers(string $provider, string $prefix): array
{
    $out = trim(Proc::run([$provider, 'ps', '-a', '--filter', 'name=^'.$prefix, '--format', '{{.Names}}'], env: Proc::environment())->stdout);

    return $out === '' ? [] : array_values(array_filter(explode("\n", $out), fn ($n) => str_starts_with($n, $prefix)));
}

/** Wait up to $seconds until no container of $prefix is left; return what is left. */
function attackWaitGone(string $provider, string $prefix, float $seconds = 20.0): array
{
    $until = microtime(true) + $seconds;
    do {
        $left = attackContainers($provider, $prefix);
        if ($left === []) {
            return [];
        }
        usleep(250_000);
    } while (microtime(true) < $until);
    removeContainers($left, $provider);

    return $left;
}

/**
 * Start a PHP fixture and read its stdout until a line starts with $marker, the process ends,
 * or $waitSeconds pass. Returns the process, all output read so far, and the marker line or null.
 *
 * @param  list<string>  $args
 * @return array{0: resource, 1: string, 2: string|null}
 */
function attackSpawn(array $args, string $marker, float $waitSeconds = 30.0): array
{
    $pipes = [];
    $proc = proc_open(['php', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $buffer = '';
    $until = microtime(true) + $waitSeconds;
    $find = function () use (&$buffer, $marker): ?string {
        foreach (explode("\n", $buffer) as $line) {
            if (str_starts_with($line, $marker)) {
                return $line;
            }
        }

        return null;
    };
    while (microtime(true) < $until) {
        $buffer .= (string) fread($pipes[1], 65_536).(string) fread($pipes[2], 65_536);
        if (($line = $find()) !== null) {
            return [$proc, $buffer, $line];
        }
        if (! proc_get_status($proc)['running']) {
            $buffer .= (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);

            return [$proc, $buffer, $find()];
        }
        usleep(50_000);
    }

    return [$proc, $buffer, null];
}

/** @param  resource  $proc */
function attackKill($proc): void
{
    if (proc_get_status($proc)['running']) {
        proc_terminate($proc, 9);
    }
    proc_close($proc);
}

/**
 * Kill a fixture that called posix_setsid(), with every process of its group.
 *
 * @param  resource  $proc
 */
function attackKillGroup($proc): void
{
    $pid = proc_get_status($proc)['pid'];
    @posix_kill(-$pid, 9); // SIGKILL; the constant needs the pcntl extension
    attackKill($proc);
}

/** Host processes whose command line holds $needle: [pid => owner uid]. */
function attackHostProcessesWith(string $needle): array
{
    $found = [];
    // A process can end between glob() and the read. PHPUnit reports that warning even under @,
    // so a handler drops the warnings of this scan only.
    set_error_handler(static fn (): bool => true);
    try {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $cmd = file_get_contents($file);
            if ($cmd !== false && str_contains($cmd, $needle)) {
                $found[(int) basename(dirname($file))] = fileowner(dirname($file));
            }
        }
    } finally {
        restore_error_handler();
    }
    unset($found[getmypid()]);

    return $found;
}
