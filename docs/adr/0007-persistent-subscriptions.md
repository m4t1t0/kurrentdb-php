# Persistent subscriptions: stream-based groups, explicit ack/nack, expendable connections

## Status

Accepted 2026-12-04 (v0.3). Extends ADR-0004's post-freeze capability
pattern with the second subscription capability.

## Options considered

1. **Sparse settings on the wire** (send only the caller's knobs, let the
   server apply defaults) — REJECTED: unset int32 fields arrive as proto3
   zeros and the server validates them — the create failed with
   "ReadBatchSize may not be greater than or equal to BufferSize". The
   official clients never send a sparse settings message.
2. **The settings VO carries explicit official-client defaults, and the
   wire builder sends the FULL set** — CHOSEN.
3. **Subscription exchanges on the SHARED connection pool** — REJECTED:
   the teardown RSTs a stream whose body writer may still be winding
   down; Kestrel answers that violation with a connection-wide GOAWAY
   that poisons every unary call on the pool (wire-verified).
4. **A dedicated expendable connection per persistent subscription** —
   CHOSEN.
5. **amphp's default `RetryRequests(2)` interceptor** — REJECTED: gRPC
   calls are non-idempotent (a retried append could double-apply) and
   one-shot streamed request bodies break re-dispatch ("The content has
   already been streamed") — `retry(0)` globally, recorded in
   Consequences.

## Context

Persistent subscriptions are server-managed: a group owns the checkpoint,
redelivery and consumer distribution. The wire shape is fundamentally
different from catch-up subscriptions — the Read exchange is BIDIRECTIONAL
(events down, `Ack`/`Nack` frames up on the SAME HTTP/2 stream), and group
settings must ride in FULL (sparse settings arrive as proto3 zeros; the
server rejects them with "ReadBatchSize may not be greater than or equal to
BufferSize" — the error that taught us the official clients never send a
sparse settings message).

## Decisions

1. **`PersistentSubscribable` is an optional capability interface**
   (ADR-0004 pattern; the frozen core stays untouched). v0.3 scope:
   STREAM-based groups — `createPersistentSubscription`,
   `updatePersistentSubscription` (settings required, matching the wire),
   `deletePersistentSubscription`, `subscribeToPersistent`. The deferred
   items ($all groups, management calls) shipped as ADR-0008.
2. **Explicit ack/nack, not fire-and-forget.** The contract handle
   (`PersistentSubscription`) requires the consumer to `ack()` or `nack()`
   every delivery — unacked events redeliver after the group's message
   timeout (at-least-once semantics). `NackAction` mirrors the wire enum
   (Park/Retry/Skip/Stop; `Unknown=0` is not exposed).
3. **The settings VO carries official defaults, never "server defaults".**
   Because unset int32 fields arrive as zeros and fail server validation,
   `PersistentSubscriptionSettings` defaults to the official-client table
   (message timeout 30s, max retry 10, RoundRobin) and the wire builder
   always sends the complete set (liveBufferSize 500, readBatchSize 20,
   historyBufferSize 500, checkpoint counts 10/1000, maxSubscriberCount 0).
   `startFrom` default = END of the stream (the official default — groups
   deliver NEW events unless explicitly anchored at a revision, where 0 =
   the beginning).
4. **One expendable HTTP/2 connection per persistent subscription.** The
   subscription's teardown RSTs a stream whose body writer may still be
   winding down; Kestrel answers a protocol violation on that stream with a
   connection-wide GOAWAY. Unary calls therefore NEVER share a connection
   with a subscription exchange (fresh pool per subscription, built by the
   same builder as the shared pool).
5. **amphp retries are DISABLED globally (`retry(0)`)** — this predates the
   persistent work but is recorded here: `HttpClientBuilder` installs
   `RetryRequests(2)` by default, which (a) re-dispatches non-idempotent
   gRPC calls (a retried append could double-apply), and (b) breaks on
   one-shot streamed request bodies ("The content has already been streamed
   and can't be streamed again" — the error that exposed the default).

## Consequences

- The bidi exchange requires the request body to stay OPEN between acks —
  `AckOutbound` suspends its `read()` between pushes and EOFs on stop (the
  half-close). The pump EOFs the outbound and yields one event-loop tick
  before cancelling, so the writer's END_STREAM never trails the RST.
- Update-on-running-group semantics follow the server's (connections drop
  and reconnect); not tested end-to-end yet — the update path is pinned at
  the wire-byte level instead.
