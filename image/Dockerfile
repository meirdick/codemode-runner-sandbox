# The image of the sandbox runner: busybox (sh, timeout, sleep, cat, mkdir for
# the mailbox and replay bridges) and the static musl engine. About 3 MB.
# bin/codemode-sandbox-image --build adds the labels codemode.protocol,
# codemode.version and codemode.engine.sha256.
FROM busybox:1.37-musl
COPY codemode-engine /usr/local/bin/codemode-engine
RUN mkdir -p /workspace && chown 65534:65534 /workspace && chmod 0700 /workspace
USER 65534:65534
WORKDIR /workspace
CMD ["sleep", "infinity"]
