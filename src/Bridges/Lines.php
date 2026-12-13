<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use CodeMode\Process\Session;

/** @internal Take what a Session queued for the engine, as lines. */
final class Lines
{
    /** @var resource */
    private $memory;

    public function __construct()
    {
        $this->memory = fopen('php://memory', 'w+b');
    }

    /** @return list<string> complete lines, each with its "\n" */
    public function drain(Session $session): array
    {
        if (! $session->pending()) {
            return [];
        }
        $session->flush($this->memory);
        rewind($this->memory);
        $data = (string) stream_get_contents($this->memory);
        ftruncate($this->memory, 0);
        rewind($this->memory);
        $lines = [];
        foreach (explode("\n", $data) as $line) {
            if ($line !== '') {
                $lines[] = $line."\n";
            }
        }

        return $lines;
    }
}
