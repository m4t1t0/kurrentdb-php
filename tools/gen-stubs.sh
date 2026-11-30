#!/bin/sh
# Generate the committed PHP stubs from the vendored protos.
#
# protoc --php_out generates the MESSAGE classes + GPBMetadata (the wire
# contract); no grpc_php_plugin is needed because this client implements the
# transport itself (no \Grpc\BaseStub service stubs — see ADR-0001).
#
# Scope: every v1 protocol file (the frozen core + the future subscription
# surfaces: gossip/persistent/projections). v2 files are not generated yet
# (the rich-status decoder hand-decodes google.rpc.Status; revisit when
# phase-2 completes).
#
# Output: packages/client/src/Kurrent/Db/Generated/ — committed to the repo
# (users never need protoc). Generated namespaces follow the proto packages
# (Event_store\Client\Streams\… etc.) — implementation detail, not the public
# contract. Apache-2.0 attribution rides the generated GPBMetadata headers
# (ADR-0002).
set -e
cd "$(dirname "$0")/.."

docker compose --profile protoc build protoc
# generate into a temp output dir FIRST: the committed stubs are only replaced
# after a successful generation (review-noted: rm-then-fail left the tree
# stub-less); the container runs as the invoking user (root-owned output files
# broke re-runs on Linux)
rm -rf output
mkdir -p output
docker compose --profile protoc run --rm --user "$(id -u):$(id -g)" protoc \
    sh -c "protoc -I spike/protos --php_out=/gen/output \
    kurrentdb/protocols/v1/code.proto \
    kurrentdb/protocols/v1/gossip.proto \
    kurrentdb/protocols/v1/persistent.proto \
    kurrentdb/protocols/v1/projections.proto \
    kurrentdb/protocols/v1/serverfeatures.proto \
    kurrentdb/protocols/v1/shared.proto \
    kurrentdb/protocols/v1/status.proto \
    kurrentdb/protocols/v1/streams.proto"

# the generated namespaces follow the proto packages:
# event_store.client.streams → Event_store\Client\Streams (underscores preserved)
rm -rf packages/client/src/Kurrent/Db/Generated
mkdir -p packages/client/src/Kurrent/Db/Generated
cp -r output/GPBMetadata output/Event_store packages/client/src/Kurrent/Db/Generated/
rm -rf output
echo "generated stubs committed under packages/client/src/Kurrent/Db/Generated/"
