<?php

declare(strict_types=1);

// No test child may leave a core: a core can hold tool results (packages/codemode/README.md,
// "No core dumps"). tests/Pest.php calls NoCoreDump::apply(), so the php children of the attack
// tests inherit a core limit of 1 byte.

it('gives each child of the test run a core limit of 1 byte', function () {
    $proc = proc_open(['cat', '/proc/self/limits'], [1 => ['pipe', 'w']], $pipes);
    $limits = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);

    expect(preg_match('/^Max core file size\s+(\S+)/m', $limits, $m))->toBe(1, $limits)
        ->and($m[1])->toBe('1');
})->skip(! is_file('/proc/self/limits'), 'needs Linux /proc');
