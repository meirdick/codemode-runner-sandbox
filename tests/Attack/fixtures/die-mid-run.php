<?php

declare(strict_types=1);

// A PHP worker that starts a run and then hangs in a tool, so that the test can kill it (SIGKILL).
// Usage: php die-mid-run.php <provider> <bridge> <container name prefix>
// Prints "READY" from inside the tool call.

require __DIR__.'/../../../vendor/autoload.php';

use CodeMode\Limits;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

$runner = new SandboxRunner(new DockerCliAdapter($argv[1], namePrefix: $argv[3]), Bridge::from($argv[2]));
$bridge = new FakeBridge(['wait' => function () {
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    sleep(120);

    return 1;
}]);
$runner->run('await tools.wait({}); return 1;', $bridge, new Limits(timeoutMs: 60_000));
