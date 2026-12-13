<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

/**
 * The journal of a replay run: for each tool call (id 1, 2, ...) its name,
 * its arguments as JSON, and the exact result line the engine gets. Plain
 * data: it can be stored, and the run can go on later in another sandbox.
 */
final class Journal
{
    /** @var array<int, array{name: string|null, args: string|null, line: string}> */
    public array $entries = [];

    public function count(): int
    {
        return count($this->entries);
    }

    /** @return string the result lines, in id order */
    public function lines(): string
    {
        ksort($this->entries);

        return implode('', array_column($this->entries, 'line'));
    }
}
