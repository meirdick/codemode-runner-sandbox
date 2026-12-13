<?php

declare(strict_types=1);

namespace CodeMode\Sandbox\Bridges;

use CodeMode\Contracts\ToolBridge;
use CodeMode\Json;

/**
 * @internal The ToolBridge that the Session of a replay round calls. A call
 * that the journal has is checked against it and not run again. A new call
 * goes to the real bridge.
 */
final class ReplayTools implements ToolBridge
{
    /** Id of the call line that the Session handles now. */
    public ?int $id = null;

    /** @var array<int, array{name: string, args: string}> new calls of this round */
    public array $fresh = [];

    public function __construct(private readonly ToolBridge $inner, private readonly Journal $journal) {}

    public function definitions(): array
    {
        return $this->inner->definitions();
    }

    public function call(string $name, array $arguments): mixed
    {
        $id = $this->id;
        // The arguments came from JSON text of the engine, so they are JSON data (Json::encode never throws here).
        $args = Json::encode($arguments);
        if ($id !== null && isset($this->journal->entries[$id])) {
            $entry = $this->journal->entries[$id];
            if ($entry['name'] !== null && ($entry['name'] !== $name || $entry['args'] !== $args)) {
                throw new ReplayMismatch(sprintf(
                    'Replay mismatch at tool call %d: the program asked for tools.%s(%s), but the journal has tools.%s(%s). The program must make the same tool calls in the same order each time it runs. Do not base a call on the time or on random numbers.',
                    $id,
                    $name,
                    self::cut($args),
                    $entry['name'],
                    self::cut((string) $entry['args']),
                ));
            }

            return null; // the engine gets the recorded line, not this value
        }
        if ($id !== null) {
            $this->fresh[$id] = ['name' => $name, 'args' => $args];
        }

        return $this->inner->call($name, $arguments);
    }

    private static function cut(string $text): string
    {
        return strlen($text) > 200 ? substr($text, 0, 200).'…' : $text;
    }
}
