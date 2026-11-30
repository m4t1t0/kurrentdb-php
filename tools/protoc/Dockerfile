# protoc generation image for the committed-stub workflow (tools/gen-stubs.sh).
#
# Supply-chain pinned: protoc 33.5 downloaded from the protobuf release and
# verified against this checksum (recorded when the pin was made). protoc 33.5
# pairs with the composer google/protobuf v4.33.x runtime that the client
# package requires.
FROM debian:bookworm-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip ca-certificates curl \
    && rm -rf /var/lib/apt/lists/* \
    && curl -sL https://github.com/protocolbuffers/protobuf/releases/download/v33.5/protoc-33.5-linux-x86_64.zip -o /tmp/protoc.zip \
    && echo "24e58fb231d50306ee28491f33a170301e99540f7e29ca461e0e80fd1239f8d1  /tmp/protoc.zip" | sha256sum -c - \
    && unzip -o /tmp/protoc.zip -d /usr/local \
    && rm /tmp/protoc.zip

WORKDIR /gen
RUN mkdir -p /gen/output
