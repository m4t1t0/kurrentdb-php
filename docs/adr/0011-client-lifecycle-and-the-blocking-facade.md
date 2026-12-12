# Client lifecycle: the "blocking facade" resolves to `close()` + `connection-name` on the shipped synchronous API

## Status

Accepted 2026-12-11. Resolves the last unimplemented v1.0 DoD item; amends
the deferral list in `docs/product-spec.md` (the `close()` /
`connection-name` deferral is lifted). No frozen-contract change.

## Context

The v1.0 DoD (product-spec.md) names a **blocking facade**. The original
Python-client plan assumed PHP would get an async surface first and then
wrap it in a blocking one — but that is not what shipped: every frozen
method is ALREADY a synchronous, blocking call. `GrpcTransport::sync()`
opens one Revolt suspension per call and resumes it on completion; the
caller never sees a Future or coroutine. The public API *is* the blocking
facade.

So the remaining question is not "how do we build a blocking facade" but
"what is actually missing for v1.0 lifecycle parity". Two concrete gaps
against the Python client (python-client-api-mapping.md §1.3, §8):

1. **`close()`** — the Python client closes all in-flight streaming
   iterators, then the channel. PHP subscriptions own `stop()`
   (ADR-0009), but the client itself has no way to tear everything down:
   a caller holding N subscriptions must stop each by hand, and the
   underlying HTTP/2 connections are only released when the client is
   garbage-collected. Long-lived CLI/queue-consumer processes need an
   explicit, deterministic shutdown.
2. **`connection-name` metadata** — the Python client sends a
   per-client-constant `connection-name` header on **every** call (a
   fresh UUIDv4 by default; server-side profiling/observability parity).
   The amphp client sends none.

Both were explicitly deferred at the 2026-12-10 review ("client `close()`
+ `connection-name` metadata parity"). ADR-0011 lifts the deferral.

Constraint: `KurrentClientInterface` is frozen (ADR-0005) — adding a
method to it is a BC break for other implementors and needs its own
deliberate contracts release. Any lifecycle surface must therefore land
on the concrete amphp class first, unless we choose to grow contracts.

## Options considered

1. **Documentation-only: declare the shipped synchronous API the blocking
   facade and defer `close()` again** — REJECTED (partially): the wording
   would be honest but hollow. The API is genuinely blocking, yes, but
   the *lifecycle* gap is real and small: without `close()`, a process
   that forgets to stop one subscription leaks an open HTTP/2 exchange,
   and there is no deterministic way to release the pool. "Hollow DoD"
   was exactly the failure mode the 0009 review gate was built to catch.

2. **A separate `BlockingKurrentClient` decorator class** (the DoD's
   literal wording — "a package-level add around the same frozen
   methods") — REJECTED: it would wrap an already-synchronous class and
   delegate every method 1:1, changing nothing but adding a second
   public type to learn, to keep in sync, and to test. The canonical
   Middle Man smell (CODING_STANDARDS baseline); pure Speculative
   Generality — there is no async implementation it could ever wrap.

3. **A new `Closable` capability interface in contracts** (`close():
   void`), implemented by the amphp client — DEFERRED: the repo grows
   contracts only when a second implementation or a caller-facing
   polymorphism need exists (the CatchupSubscribable/PersistentSubscribable
   pattern). Today there is exactly one implementation and no code that
   consumes clients through a `Closable` seam. Extracting the interface
   later is a trivial minor bump; shipping it now is speculative.

4. **Concrete-class lifecycle: `close()`/`isClosed()` + `connectionName`
   on `AmphpKurrentClient`/`GrpcTransport`, DoD wording amended to name
   what actually ships** — CHOSEN. The API is already the blocking
   facade; what v1.0 needs is the lifecycle that goes with it. No
   frozen-contract change, no new wrapper type, full Python parity for
   the two named gaps. The DoD wording is amended to describe reality
   (the same standard applied to every ADR since 0009: docs follow code
   semantics).

## Decision

**Option 4.**

- **`GrpcTransport::close()` + `isClosed()`**: idempotent; sets a closed
  flag and drops the shared HttpClient reference (the pool's connections
  are then unreferenced and close). Closed is terminal for EVERY exchange
  — shared-pool unary/streaming/discovery AND subscription exchanges —
  but an already-cancelled caller cancellation WINS: `grpcAt` throws
  `CancelledException` first, so pump exchanges end through their
  sanctioned terminator (the token), and the pumps' catch arms convert
  any closed-surfaced throw into the clean `ClientStopped` iterator end.
  (The first implementation exempted subscription exchanges
  carrying their own client; the v1.0.0 gate review showed that lets a
  straggler pump resurrect the dropped client via `ensureServerReady`.)
  In-flight unary calls are not aborted — amphp keeps the live
  connection handle, so a half-sent append may still commit normally.
- **`connection-name`**: one fresh UUIDv4 per client instance
  (`EventData::newId()`, the same generator as event ids), sent as the
  `connection-name` header on every `grpcAt()` call — per-client
  constant, never per-call, matching Python. Header, not an option: the
  Python reference sends it unconditionally.
- **`AmphpKurrentClient::close()`**: idempotent; closes the transport
  FIRST (this freezes the registry — after this point no subscription
  can register, because every entry guard refuses), then stops every
  LIVE subscription the client created (a `\WeakMap` registry keyed by
  the subscription handles — auto-GC when the caller drops a handle, so
  the registry never pins subscriptions the caller has abandoned; the
  handles' `stop()` already marks `ClientStopped` end-state, ADR-0009).
  `stop()` cancels the pumps' tokens, it does not await them — pumps
  unwind on their next suspension and end cleanly. Public-method guards
  on the four subscribe entry points so a post-close `subscribe*()`
  throws the same 'client is closed' failure **at call time**, not
  lazily on first iteration.
- **`isClosed()`** on the client delegates to the transport (Python's
  `is_closed` parity).
- **Contracts untouched**: `close()` is concrete-class surface until a
  second implementation (the deferred FrankenPHP/Go variant) or a
  caller seam justifies the `Closable` extraction (option 3).
- **DoD wording amended**: "blocking facade" becomes "synchronous
  (blocking) API surface with an explicit `close()` lifecycle" — the
  facade was never a separate artifact.

Documented caller contract (docblocks + README + GLOSSARY): `close()`
is not callable from *inside* a subscription's consumption loop on the
same fiber (the loop blocks the only fiber; the suspension would never
resolve) — from inside a loop use the subscription's own `stop()`;
`close()` is for the "I'm done with this client" moment, and a delayed
fiber/task may close while other fibers consume.

## Consequences

- Deterministic shutdown: one call releases every exchange the client
  owns; abandoned subscriptions are stopped, caller-held ones marked
  `ClientStopped`.
- Server operators get the `connection-name` profiling parity the
  Python client already provides.
- `grpcAt` gains one early-exit branch; the four subscribe methods gain
  one guard each; both subscription builders gain one registry line.
- The registry is keyed on the live handles, so close() semantics for
  caller-abandoned subscriptions are identical to caller-held ones —
  no "orphaned pump" state to reason about.
- A future `Closable` extraction (option 3) is additive and safe: the
  concrete method already exists with the right shape.
