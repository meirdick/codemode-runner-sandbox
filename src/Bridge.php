<?php

declare(strict_types=1);

namespace CodeMode\Sandbox;

/** How tool calls travel between the engine in the sandbox and the host. */
enum Bridge: string
{
    /** The engine is the main process of the container (`docker run -i`). Protocol 2 on stdin and stdout, as in the process runner. */
    case Stdin = 'stdin';

    /** One exec for the whole run. Calls on stdout; each result is a file in the workspace that the engine waits for (`--inbox`). */
    case Mailbox = 'mailbox';

    /** One exec for each round. The run message and the journal go in as one input; new calls come back on stdout. */
    case Replay = 'replay';
}
