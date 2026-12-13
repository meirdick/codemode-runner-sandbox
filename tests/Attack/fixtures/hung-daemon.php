<?php

declare(strict_types=1);

// A docker daemon that accepts connections and never answers, then one run with
// start_timeout_ms 2000. Usage: php hung-daemon.php <bridge>
// Prints "DONE <seconds> <outcome>".

require __DIR__.'/../../../vendor/autoload.php';

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\Sandbox\Adapters\DockerCliAdapter;
use CodeMode\Sandbox\Bridge;
use CodeMode\Sandbox\SandboxRunner;
use CodeMode\Testing\FakeBridge;

// Own process group, so that the test can stop the fake daemon and the docker client with it.
posix_setsid();

$socket = sys_get_temp_dir().'/codemode-hung-'.getmypid().'.sock';
$server = stream_socket_server('unix://'.$socket);
$pid = pcntl_fork();
if ($pid === 0) {
    $held = [];
    $until = time() + 40;
    while (time() < $until) {
        $c = @stream_socket_accept($server, 1);
        if ($c !== false) {
            $held[] = $c;
        }
    }
    @unlink($socket);
    exit(0);
}
register_shutdown_function(function () use ($pid, $socket) {
    posix_kill($pid, 9); // SIGKILL; the constant needs the pcntl extension
    @unlink($socket);
});
putenv('DOCKER_HOST=unix://'.$socket);

$t = microtime(true);
try {
    $r = (new SandboxRunner(new DockerCliAdapter, Bridge::from($argv[1] ?? 'stdin'), startTimeoutMs: 2_000))
        ->run('return 1;', new FakeBridge, new Limits(timeoutMs: 1_000));
    $outcome = $r->ok ? 'ok' : 'failed: '.$r->error?->message;
} catch (RunnerUnavailable $e) {
    $outcome = 'RunnerUnavailable '.$e->reason->value.': '.$e->getMessage();
} catch (Throwable $e) {
    $outcome = get_class($e).': '.$e->getMessage();
}
printf("DONE %.1f %s\n", microtime(true) - $t, str_replace("\n", ' ', $outcome));
