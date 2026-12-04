#!/bin/bash
# Test-only PKI for the TLS harness: a CA plus a node certificate whose SAN
# covers the docker-network alias `node.kurrent.dev` (the compose service
# kurrentdb-auth serves it in PRODUCTION mode: TLS + internal auth enforced).
#
# The generated certs/keys are COMMITTED (tests/tls/) — they protect a
# throwaway harness node, carry no secrets worth keeping out of git, and
# committing them means CI needs no cert-generation step. Regenerate with:
#   ./tests/tls/gen-certs.sh
set -euo pipefail
cd "$(dirname "$0")"

SAN="DNS:node.kurrent.dev,DNS:kurrentdb-auth,DNS:localhost,IP:127.0.0.1"

openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
    -keyout ca.key -out ca.pem \
    -subj "/CN=kurrentdb-php-test-ca" \
    -addext "basicConstraints=critical,CA:TRUE" \
    -addext "keyUsage=critical,keyCertSign,cRLSign"

openssl req -newkey rsa:2048 -nodes -days 3650 \
    -keyout node.key -out node.csr \
    -subj "/CN=node.kurrent.dev" \
    -addext "subjectAltName=$SAN"

printf "subjectAltName=%s\n" "$SAN" > node.ext
openssl x509 -req -in node.csr \
    -CA ca.pem -CAkey ca.key -CAcreateserial \
    -out node.pem -days 3650 -sha256 -extfile node.ext
rm node.csr node.ext ca.key

openssl x509 -in node.pem -noout -subject -ext subjectAltName
