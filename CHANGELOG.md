# Changelog

This changelog starts at v1.0.0 — the first stable release. Everything
before it lives in the git history and the ADR record
(`docs/adr/`, `kurrentdb-php-client-handoff.md` §5.9).

The format follows [Keep a Changelog](https://keepachangelog.com/).

## [1.0.0] — 2026-12-13

First stable release of the pure-PHP KurrentDB gRPC client: the frozen
core plus every capability, validated by an implementation-agnostic
contract suite (109 tests) against real KurrentDB (PHP 8.4/8.5 ×
KurrentDB latest/LTS in CI), with PHPStan level max and Rector
dry-run gates in CI.

Pairs with `m4t1t0/kurrentdb-contracts` v1.4.0.

### Added (client)

- **Client lifecycle (ADR-0011)**: `close()` — terminal, idempotent;
  stops every live subscription (each marks `ClientStopped`) via a
  WeakMap registry, then closes the transport; post-close calls refuse
  with `'the client is closed'` (subscribe entry points eagerly).
  `isClosed()` / `connectionName()` parity with the Python client.
- **`connection-name` header (ADR-0011)**: one fresh UUIDv4 per client,
  sent on every call (server profiling parity; observable via
  `connectionName()`).
- **Catch-up subscriptions**: historical replay + live push, fell-behind
  re-anchoring (sentinel-first, last-delivered fallback, re-anchor
  budget), `$all` + single-stream axes, server- and client-side filters.
- **Persistent subscriptions**: stream- and `$all`-based groups, explicit
  ack/nack, `retryCount` on deliveries (0 first, +1 per redelivery),
  parked-message replay, full maintenance + info/list.
- **Liveness & post-mortem**: `CallOptions::inactivityTimeoutSec`
  (dead-peer deadline) and `SubscriptionLifecycle::endState()`
  (ClientStopped / ServerEnded / Failed).
- **Transport hardening**: gossip cluster discovery with the credential
  gate (ADR-0010 — seeds always, discovered endpoints only over TLS),
  TLS with pinned CA, leader redirects validated, server-text
  sanitization on every exception path, ConsumerTooSlow mapping.
- **Runnable quickstart**: `examples/quickstart.php` /
  `make quickstart` — append → read → live subscription → close.

### Fixed (client)

- **Structured-UUID corruption**: a uint64 half with bit 63 set (≈half of
  all v4 UUIDs) could corrupt the high 32 bits during parsing — pure-PHP
  digit-wise halving now handles both the int and string wire forms.
- **Server-side-filtered `$all` reads** re-filtered resolved links
  client-side (an ignored constructor argument) and could drop events
  the server deliberately delivered — the belt flag is honored now.
- **Post-close zombie subscriptions**: a straggler pump could re-enter
  the transport after `close()` and resurrect the dropped client; pumps
  now end cleanly (`ClientStopped`) through their cancellation tokens.
- **Fell-behind zero sentinels**: a legitimate resume anchor of revision
  or position 0 was invisible (proto3 zero-omission) and silently
  re-delivered duplicates.
- Server text bound for exceptions is sanitized everywhere (C0/DEL
  strip + cap); passwords never echo in errors.

### Tooling

- PHPStan level max with zero errors (no baseline) and Rector as a
  dry-run architecture validator, both CI-gated alongside the acceptance
  suite. Protoc-generated stubs excluded; the frozen interface
  (ADR-0005) is untouched by both.

[1.0.0]: https://github.com/m4t1t0/kurrentdb-php/releases/tag/client/v1.0.0
