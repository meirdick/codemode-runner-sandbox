# codemode/runner-sandbox

The sandbox runner for code mode, contract 1 (`packages/codemode/SPEC.md`).

1. It runs the program with the engine of `codemode/runner-process` (`codemode-engine`, the static musl build) in a **new container for each run** (rule 12.3), with docker or podman.
2. The container has no network, a read-only root, no capabilities, no-new-privileges, a non-root user, a pids limit, a memory limit with no swap, a CPU limit, no `/dev/shm`, no IPC objects and no `ENTRYPOINT` of the image. The engine adds its own layers inside it (no I/O code, seccomp, rlimits).
3. Tool calls go over engine protocol 3 ([../runner-process/PROTOCOL.md](../runner-process/PROTOCOL.md)). The host uses the same `Session` as the process runner and trusts nothing that the engine says.

Driver name: `sandbox`. Factory: `CodeMode\Sandbox\SandboxRunnerFactory`.

Documentation: <https://codemode-laravel.meirdick.com/docs/>

## Install

You need PHP 8.2 or later, Linux x86_64, and docker or podman. The image needs the static musl engine of `codemode/runner-process`.

In a Laravel app with `codemode/laravel`:

```bash
composer require codemode/runner-sandbox
php artisan codemode:install sandbox      # checks docker or podman, installs the engine, builds the image, checks one run, writes CODEMODE_RUNNER=sandbox
```

The command uses the provider of the config (`CODEMODE_SANDBOX_PROVIDER`, default `docker`). For podman, set `CODEMODE_SANDBOX_PROVIDER=podman` in `.env` first.

Without Laravel, or by hand:

```bash
composer require codemode/runner-sandbox
vendor/bin/codemode-engine-install                # the engine of codemode/runner-process
vendor/bin/codemode-sandbox-image --build         # or --build --provider=podman
```

**Run the image command again after each engine update.** The tag `codemode-sandbox:0.2` does not change with an engine patch release. The runner checks the label `codemode.engine.sha256` of the image before the first run. When the label is not the pinned SHA-256 of the static musl engine of this version, each run gets `misconfigured` with the rebuild command.

The check compares labels only. It does not verify the engine file in the image. It stops a stale image, not an image that a user with write access to the daemon made with the correct labels. The runner resets the `ENTRYPOINT` of the image (`--entrypoint ""`), so the container runs only the command of the runner.

**Only `--build` works.** No image is published for version 0.2.0, so the script without `--build` says so and exits with code 1. `--build` builds `codemode-sandbox:0.2` from `image/Dockerfile` and the installed engine. The image is about 3.5 MB: busybox 1.37 musl (1.7 MB) and the engine (1.8 MB). podman shows 3.5 MB, docker 5.1 MB. The script takes only a static musl engine whose SHA-256 is in `CodeMode\Process\EngineChecksums`, and it sets the labels `codemode.protocol=3`, `codemode.version=0.2.0` (`EngineChecksums::VERSION`) and `codemode.engine.sha256`. The base image `busybox:1.37-musl` is pinned by digest in `image/Dockerfile`. docker or podman pulls it once (about 1.7 MB) when it is not on the host.

With no engine, the script says so and names `php artisan codemode:install sandbox` and `vendor/bin/codemode-engine-install`. With no docker or podman in `PATH`, it says that the program is not in `PATH`.

## Use

```php
use CodeMode\Limits;
use CodeMode\Sandbox\SandboxRunnerFactory;

$runner = (new SandboxRunnerFactory)->make(['driver' => 'sandbox', 'provider' => 'docker']);

$result = $runner->run(
    'const user = await tools.get_user({ id: 7 }); return user.name;',
    $bridge,                                   // your CodeMode\Contracts\ToolBridge
    new Limits(timeoutMs: 5_000),
);
```

Config keys of the `sandbox` block (rule 12.13). These five keys are all; any other key throws `InvalidArgumentException`. A key with the value `null` takes its default, as an absent key does.

| Key | Default | Meaning |
|---|---|---|
| `driver` | `sandbox` | |
| `start_timeout_ms` | 10000 | The bound of one start attempt: image check, container start and engine start, up to `ready`. Past it: `RunnerUnavailable(unreachable)`. With the one retry of rule 11.4, a start fault comes at most 2 x `start_timeout_ms` + 50 ms after the call of `run()`. |
| `provider` | `docker` | `docker` or `podman`. |
| `image` | `codemode-sandbox:0.2` | The image. It must carry `codemode.protocol=3` and the label `codemode.engine.sha256` with the SHA-256 of the static musl engine of this version. |
| `bridge` | `stdin` | `stdin`, `mailbox` or `replay` (below). |

## Bridges

| Bridge | How | Wall time of `run()`, median, with the container start (`php bench/bench.php 30`) |
|---|---|---|
| `stdin` | `docker run -i --rm … codemode-sandbox:0.2 codemode-engine`: the engine is the main process of the container, protocol 3 on its stdin and stdout. | 212 ms (docker), 148 ms (podman); 230 and 154 ms with 10 calls |
| `mailbox` | A container that runs `sleep <max age>`. One `docker exec` runs the engine with `--inbox`. A second exec (a busybox `awk` writer) turns each tool result into a file in the 16 MiB tmpfs workspace; the engine reads and removes it. | 307 ms (docker), 333 ms (podman); 313 and 335 ms with 10 calls |
| `replay` | The same container. One exec (a busybox `awk` loop) for the run. In each round the engine starts again with the run message and all earlier results (`--input`), runs until it waits for a new result, and ends. The host runs the new calls and starts the next round. | 300 ms (docker), 252 ms (podman); 345 and 334 ms with 10 calls |

`stdin` is the default and the fastest. `mailbox` and `replay` exist for backends whose exec has no stdin.

## Faults

`run()` throws `RunnerUnavailable` (runner `sandbox`) only for a fault of the runner.

| Cause | Reason |
|---|---|
| docker or podman not found | `not_installed` |
| The image is missing | `not_installed`, names `vendor/bin/codemode-sandbox-image --build` |
| The image has no `codemode.protocol` label, or another value | `misconfigured`, names the script (rule 12.4) |
| The image has no `codemode.engine.sha256` label, or a value that is not the static musl engine of this version (an old image) | `misconfigured`, names the script |
| The daemon does not run or does not answer within `start_timeout_ms` | `unreachable` (one retry after 20 to 50 ms, rule 11.4) |
| The container is removed or stopped while the program runs, or the engine dies with no tie to a limit | `lost`, with the tool calls that ran (rule 11.3) |

`RunAborted` and any other Throwable of the bridge stop the run: the runner removes the container and throws it again (rules 4.8, 12.6).

## Local limits

- The limits of the process runner apply (Intl subset, fixed caps: see its README).
- The workspace of `mailbox` and `replay` is a 16 MiB tmpfs. `mailbox` holds one result at a time. `replay` sends all earlier results again in each round and keeps 1 MiB of the workspace in reserve: when they need more than 15 MiB, the run ends with `limit`.
- `replay` runs the program again in each round. Rule 8.2 counts later rounds in `timeoutMs`, so CPU work before the calls counts once for each round.
- The container memory is `maxMemoryBytes` + 64 MiB (the engine's own limit acts first), with 32 pids and 1 CPU.
- Linux x86_64 hosts only: the engine has only an x86_64 build. Tested with docker 29.10 (rootful, runc) and podman 6.2 (rootless).
- Each docker or podman command runs under `setpriv --pdeathsig KILL`, so it dies with PHP. The runner probes `setpriv --pdeathsig KILL -- true` once. Without a setpriv that has `--pdeathsig` (none installed, or the setpriv of BusyBox on Alpine), commands run without this guard: a client that waits on a daemon that does not answer can then outlive a PHP worker that dies.
- `replay` needs a deterministic engine: a round that asks for another call than the journal holds fails with `runtime` ("Replay mismatch …"). The engine of this version is deterministic (rule 9.1), so a run meets this only with a journal of another program.

## Known limits

- A tool that runs past the deadline is not stopped. The host cannot stop a PHP tool that runs: the run ends with `limit` when the tool returns (as in the process runner).
- Rootful docker without userns-remap: the uid 65534 in the container is the host user `nobody`. A host process that runs as `nobody` can reach the processes of the container through `/proc`. This case is not tested: the suite runs on rootful docker, but no test runs a host process as `nobody`.
- gVisor is not tested. `new DockerCliAdapter(runtime: 'runsc')` passes `--runtime runsc` to docker or podman, but no test runs with it. The config has no key for it.
- The runner cannot give isolation against a kernel or container runtime bug.

## Tests and numbers

```bash
composer install
vendor/bin/pest                 # Conformance (6 variants), Feature, Attack
php bench/bench.php 30          # wall time of run() for each variant
```

`SANDBOX_VARIANTS="docker stdin,podman replay"` runs a part of the variants. A full run sets nothing: every case runs on every provider and bridge. A test that needs the image skips when the image `codemode-sandbox:0.2` is not there or is old (another `codemode.protocol` label, `codemode.version` or `codemode.engine.sha256`). The suite never builds or pulls it. `SANDBOX_REQUIRE_IMAGE=1` makes such a test fail instead. Every test removes the containers that it starts. In the last full run the conformance suite passed 1050 of 1050 (175 cases on 6 variants: docker and podman, each with stdin, mailbox and replay). The corpus of the project (770 model-written programs against the version 1 reference) gave on each variant: same 749, unsupported 21, different 0, as on the process runner. The attacks are in [ATTACKS.md](ATTACKS.md).
