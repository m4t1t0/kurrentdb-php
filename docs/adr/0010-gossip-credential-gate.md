# Gossip trust: credentials flow to seeds always, to discovered endpoints only over TLS

## Status

Accepted 2026-12-10 (full-project review fix). Amends the discovery
behavior shipped in v0.3/v0.5; no interface change.

## Context

Cluster discovery binds the client to a gossip-advertised endpoint and
then sends the connection-string credential (`authorization: Basic …`) to
it on every call. The verification gate was an unauthenticated
`GET /health/live` returning 200/204 — any host can pass that. A
compromised cluster member (or an on-path attacker in plaintext mode) can
advertise an attacker-controlled endpoint and harvest the credential; the
health probe also doubles as an internal port-scan oracle. The candidate
addresses are server-controlled bytes — the same trust class the
leader-redirect path already validates syntactically
(`safeRedirectHost`), but discovery additionally *vends the credential*.

## Options considered

1. **Trust gossip fully** (status quo ante): bind any healthy-advertised
   endpoint and send credentials — REJECTED: the credential is the one
   secret the client holds, and gossip is exactly the surface that
   redirects it. Official clients accept this trust because their gossip
   typically arrives over the cluster's own TLS mesh; a PHP plaintext
   client has no such guarantee.
2. **Allowlist discovered endpoints to the seed set** — REJECTED: defeats
   discovery's purpose (the leader is routinely *not* a seed; the whole
   point of gossip is finding it).
3. **Credentials to seeds always; to discovered endpoints only over TLS**
   (identity-verifiable transport) — CHOSEN: plaintext-with-auth is not a
   server mode (auth-enforcing servers speak TLS), so nothing legitimate
   breaks; over TLS the endpoint's certificate is verified against the
   peer name (pinned CA when `TlsCaFile` is set), and a compromised member
   advertising an external host still needs a certificate the client
   trusts *for that name*.
4. **Never send credentials to discovered endpoints** — REJECTED: a
   discovered leader on an auth-enforcing (TLS) cluster would then fail
   every authenticated call, making discovery useless exactly where it
   matters.

## Decisions

1. `ConnectionDetails::shouldSendCredentialsTo($authority)`: seed
   authorities always receive the credential; any other (discovered)
   authority receives it only when the connection is TLS.
2. `GrpcTransport::grpcAt` gates the `authorization` header on that check
   (the header value itself is unchanged and still closure-guarded).
3. Residual trust is documented, not hidden: over TLS with verification
   on, a hostile endpoint needs a certificate the client trusts for its
   name (system roots or the pinned CA); with `TlsVerifyCert=false` the
   caller has explicitly opted out of endpoint authentication and the
   credential follows the same opt-out.

## Consequences

- Plaintext single-node setups are unaffected (the seed receives the
  credential; `--insecure` servers don't check it).
- A discovered plaintext endpoint on an auth-enforcing setup is
  impossible to reach *with* credentials — correctly, since such a
  server mode does not exist.
