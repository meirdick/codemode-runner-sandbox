# Attacks on the sandbox runner

Target: `packages/runner-sandbox`, contract 1: `SandboxRunner`, the docker CLI adapter (docker and podman), the bridges stdin, mailbox and replay, the image `codemode-sandbox:0.1`. Machine: Arch Linux, kernel 7.3.6, docker 29.10.1 (rootful, runc, cgroup v2), podman 6.2.1 (rootless), PHP 8.6.

The engine and its own attacks are in `../runner-process/ATTACKS.md`. This page covers what the container and the host side add.

Each attack is a Pest test in `tests/Attack` or `tests/Feature`. Each runs on every provider and bridge where it applies. `vendor/bin/pest` runs them all. Nothing here needs a cloud account.

## Attacks and status

| Sev | Attack | Status | Test |
|---|---|---|---|
| high | A process left in the container of one run reads or forges the next run (result files, a `done` line into the exec's stdout, a `done` before `ready`) | holds: a new container for each run, removed after it (rule 12.3). A planted process with a forger script and a planted file are gone in the next run | `IsolationTest`: "gives the next run nothing that a process in the container of a run left" |
| high | A PHP worker that dies (SIGKILL) during a run leaves its container | holds: mailbox and replay arm a host watchdog (`setsid` shell, `docker rm -f`) before `docker run`; stdin uses `docker run -i --rm`, and the engine ends when its stdin closes. A mailbox or replay container also ends by itself after `start_timeout_ms` + `timeoutMs` + about 31 s | `HostHealthTest`: "removes the container when the PHP worker dies during a run" |
| high | A daemon that accepts and never answers holds the run | holds: the image check and the start are bounded by `start_timeout_ms`; then `unreachable` | `FaultTest`: "ends a run in about start_timeout_ms when the docker daemon does not answer" |
| high | 156 MB of tool calls under `memory_limit` 128M kill the PHP worker | holds: the CLI adapter caps what it keeps, the Session decode budget gives `limit` | `HostHealthTest`: "survives 156 MB of tool calls under memory_limit 128M" |
| high | 20 tool results of 1 MB fill the 16 MiB mailbox | holds: the engine removes each result file after it read it | `LimitsTest`: "passes 20 tool results of 1 MB, as the process runner does" |
| medium | Run data in an argv: any local user reads `/proc/<pid>/cmdline` | holds: the run message, the inbox prefix and the engine path travel in the environment of the exec (`docker exec -e NAME` takes the value from the client environment), never in an argv | `ExposureTest`: both tests |
| medium | A host with the setpriv of BusyBox (no `--pdeathsig`): every docker command fails, so the runner is down (F17) | holds: `Proc::guard()` probes `setpriv --pdeathsig KILL -- true` and runs without the guard when it fails | `ProcTest`: both tests |
| medium | Replay runs a recorded call again, or takes a journal of another program | holds: a recorded call is not run again; another name or other arguments give `runtime` with both calls named (F13) | `ReplayTest`: the three replay tests (a local stand-in for the sandbox) |
| medium | Replay counts the wrong tool calls or names the wrong limit after a timeout | holds: `toolCalls` is the number of bridge calls; the message names `timeoutMs` of the `Limits` | `LimitsTest`: "counts later replay rounds in timeoutMs …" |
| medium | The container start counts against the program time | holds: the program starts at `ready` (rule 8.2); a run with `timeoutMs` 150 passes | `LimitsTest`: "does not count the start of the container against the program time" |
| medium | A container removed during a run gets another answer on each bridge | holds: `lost` with the tool calls on all bridges | `FaultTest`: "gives lost with the tool calls when the container is removed …" |
| medium | A missing binary, a missing image or an image of another protocol gives an unclear message | holds: `not_installed` names the binary or the image script; `misconfigured` names the label and the script | `FaultTest` |
| medium | After an engine patch release the tag `codemode-sandbox:0.1` stays the same, so an image of the old engine runs and says nothing | holds: the image check compares the label `codemode.engine.sha256` with the pinned SHA-256 of the static musl engine; another value or no label gives `misconfigured` with the rebuild command | `FaultTest`: "gives misconfigured when the image holds another engine …"; `ImageTest` |
| low | An image with the correct labels and another `ENTRYPOINT` passes the image check (it reads only the labels), and the `ENTRYPOINT` runs before the engine | holds: every container starts with `--entrypoint ""`, so only the command of the runner runs. The check does not verify the engine file in the image: a user who can write images to the daemon can still put another engine under the correct labels | `FaultTest`: "runs its own command and not the ENTRYPOINT of the image" |
| medium | The engine crashes after `ready` and the run looks like a program fault, or like a start fault | holds: `lost` with the tool calls | `FaultTest`: "gives lost when the engine is killed while the program runs" |
| low | A crash of `sh` or `awk` in the container (they copy tool results for the mailbox and replay bridges) leaves a core on the host: Docker does not pass the core limit of its client on | holds: `docker run --ulimit core=1:1` on both providers; the engine also turns cores off itself | `IsolationTest`: "gives each process in the container a core limit of 1 byte" |
| medium | A tool result 300000 levels deep crashes the host PHP when it frees the value | holds: the host side is the `Session` of the process runner, which frees each result with `HostValue::release()` | `../runner-process` `HostTest`: "survives a deep tool result …" (same code; not run in a container) |

## Probe classes that hold

1. **Program reach.** Only ECMAScript and `tools`. Absent globals and code from strings end the run with `unsupported` (rules 13.5, 13.6), on every variant (`HeldTest`).
2. **Container reach, seen from an exec as the container user.** No docker or podman socket, no network (only `lo`; `wget` to the bridge gateway fails), `Uid 65534`, `CapEff`, `CapBnd` and `CapAmb` all 0, `NoNewPrivs 1`, `Seccomp 2` (the runtime's default profile; the engine adds its own filter). Read-only root, no `/dev/shm` (`--ipc none`), pids 32, memory with no swap (`HeldTest`, `IsolationTest`).
3. **Forgery from the program.** A log with protocol text stays one log line. Shell text in the program and in tool arguments reaches the tool unchanged and runs nothing (`HeldTest`).
4. **Limits.** A busy loop ends at `timeoutMs` and leaves no container. The memory limit gives `limit` with the rule text. 10 workers at once, 5 runs each, all correct on every variant (`IsolationTest`, `HostHealthTest`).
5. **Replay inputs.** Every round sends the same `nowMs` and `seed` (rule 9.3).

## Open risks

- Rootful docker without userns-remap: the container user 65534 is the host user `nobody`. A host process that runs as `nobody` could reach the container's processes through `/proc`. Not tested.
- The mailbox and replay runs use a uid of their own in the container (a random uid far above real users with docker; 10000 to 60000 with rootless podman). With docker these uids are host uids.
- Without a setpriv that has `--pdeathsig`, a docker client that waits on a dead daemon can outlive a PHP worker that dies (the container itself is still removed by the host watchdog or ends by itself).
- The engine patches and the CPU dependence of `Math.pow` of the process runner apply (see `../runner-process/ATTACKS.md`).
- A kernel or runc bug is outside what this package can stop. gVisor (`runsc`) can be set on the adapter but is not installed here and not tested.
