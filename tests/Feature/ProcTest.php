<?php

declare(strict_types=1);

// The host side of each docker or podman command (Proc): the guard that makes it die with PHP.

use CodeMode\Sandbox\Adapters\Proc;

/** Run $test with a directory first in PATH that holds a setpriv script with $body. */
function withSetpriv(string $body, Closure $test): mixed
{
    $dir = sys_get_temp_dir().'/codemode-setpriv-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/setpriv', "#!/bin/sh\n".$body."\n");
    chmod($dir.'/setpriv', 0o755);
    $path = (string) getenv('PATH');
    putenv("PATH={$dir}:{$path}");
    Proc::resetGuard();
    try {
        return $test();
    } finally {
        putenv("PATH={$path}");
        Proc::resetGuard();
        unlink($dir.'/setpriv');
        rmdir($dir);
    }
}

it('uses setpriv --pdeathsig when setpriv has it', function () {
    $guard = withSetpriv('[ "$1" = --pdeathsig ] && shift 3 && exec "$@"; exit 1', fn () => Proc::guard());

    expect($guard)->toHaveCount(4)
        ->and(array_slice($guard, 1))->toBe(['--pdeathsig', 'KILL', '--']);
});

it('runs commands without the guard when setpriv has no --pdeathsig (BusyBox)', function () {
    // The setpriv of BusyBox: "setpriv: unrecognized option '--pdeathsig'", exit 1.
    $guard = withSetpriv('echo "setpriv: unrecognized option \'$1\'" >&2; exit 1', fn () => Proc::guard());

    expect($guard)->toBe([]);
    $result = withSetpriv('exit 1', fn () => Proc::run(['echo', 'ok'], timeoutSeconds: 10));
    expect($result->exitCode)->toBe(0)->and(trim($result->stdout))->toBe('ok');
});
