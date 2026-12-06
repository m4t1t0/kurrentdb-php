# Subscription liveness and termination UX

## Status

Accepted 2026-12-06 (hardening round after v0.4).

## Context

A live subscription's exchange disables every transport timeout — `stop()`
is the terminator — which also means a peer that dies WITHOUT FIN (NAT
drop, node freeze) blocks `foreach` forever. And when an iterator ends for
any reason, the caller has no post-mortem: the clean-stop case produces a
silent `foreach` fall-through indistinguishable from a server-side end.

## Decisions

1. **Liveness rides `CallOptions::inactivityTimeoutSec`** (default null =
   off — the frozen method signatures did not change). It threads amphp's
   own per-stream inactivity watcher into streaming reads: no inbound data
   for N seconds → `TimeoutException` → the typed
   `DeadlineExceededException`. The knob is per-call, so quiet-stream
   trade-offs are the CALLER's, not a library default.
2. **The pre-SETTINGS handshake phase is NOT covered** (documented amphp
   limitation). A peer that dies before completing the HTTP/2 handshake
   hangs `initialize()`; a client-side composite-cancellation watchdog was
   tried and did not abort that await reliably (probed against a
   data-less-server harness). The knob covers the exchange after the
   handshake — the phase where events flow.
3. **Server keepalive PINGs do not reset the watcher** (amphp's
   `handlePing` only ACKs; the watcher resets only on the stream's own
   frames) — so a QUIET stream trips the deadline; documented, not hidden.
4. **Termination UX is a new capability interface**
   (`SubscriptionLifecycle.endState()`), NOT an addition to the tagged
   `CatchupSubscription`/`PersistentSubscription` interfaces — same
   implementer-BC reasoning as ADR-0008. States are first-wins
   (ClientStopped / ServerEnded / Failed); a server-initiated exchange end
   surfaces BOTH as a typed failure AND endState=Failed.
5. **Dead-peer simulation moved out of the acceptance suite.** A local
   fake-server harness reproduced the frozen-peer byte pattern but the
   test proved timing-flaky under the event loop; the knob's mechanism
   (amphp's watcher) is the same one the 20s unary timeout has used since
   v0.1. The boundary and the mechanism are recorded in handoff §5.9
   instead of a flaky CI test.

## Consequences

- A caller with an active stream sets the knob; a caller with a possibly
  quiet stream leaves it off and keeps application-level monitoring.
- The persistent-subscription dedicated connection inherits the knob
  (per-request inactivity watcher) — no extra plumbing.
