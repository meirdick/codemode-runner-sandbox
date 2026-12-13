# The image of the sandbox runner: busybox (sh, timeout, sleep, cat, mkdir for
# the mailbox and replay bridges) and the static musl engine. About 3.5 MB:
# busybox 1.7 MB and the engine 1.8 MB. podman shows 3.5 MB, docker 5.1 MB.
# bin/codemode-sandbox-image --build adds the labels codemode.protocol,
# codemode.version and codemode.engine.sha256.
#
# The base image is pinned by the digest of its multi-arch index. To update it:
# 1. Read the new digest (the line "Digest:" at the top of the output):
#      docker buildx imagetools inspect busybox:1.37-musl
# 2. Replace the digest below.
# 3. Build the image with docker and with podman, and run the suite with
#    SANDBOX_REQUIRE_IMAGE=1.
FROM busybox:1.37-musl@sha256:f6a95d611e0a8780fabdb2aec43e31275b2720dfefa3e41b16835bfc42454478
COPY codemode-engine /usr/local/bin/codemode-engine
RUN mkdir -p /workspace && chown 65534:65534 /workspace && chmod 0700 /workspace
USER 65534:65534
WORKDIR /workspace
CMD ["sleep", "infinity"]
