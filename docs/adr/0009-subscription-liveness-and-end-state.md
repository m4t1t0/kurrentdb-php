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

Four liveness options were evaluated; two termination-UX options were
evaluated (plus two quickly rejected shapes). The rejected alternatives are
recorded here so a future contributor does not re-derive them.

### Options considered (liveness)

1. **HTTP/2 keepalive PINGs on the client connection** (the security
   review's original suggestion: N unanswered pings →
   `ServiceUnavailableException`) — REJECTED: amphp/http-client 5.x has no
   public API for periodic connection PINGs. The processor's `ping()`
   exists but is internal and only fires opportunistically during a
   request dispatch, not on a schedule; a future contributor re-proposing
   this against today's amphp API will not find the hook.
2. **A plain `TimeoutCancellation` wrapping the exchange** — REJECTED: an
   ABSOLUTE deadline, not inactivity. A perfectly healthy subscription
   dies at N seconds even while events flow.
3. **A client-side watchdog coroutine** (a timer raced against a reset
   signal on every inbound frame, tripping a `CompositeCancellation`
   merged into the exchange cancellation) — TRIED AND REMOVED. Two
   empirically-verified failures: `Amp\delay()`'s second parameter is a
   bool reference flag, NOT a cancellation (the watchdog died silently on
   a TypeError); reworked as a future-race, the watchdog tripped but the
   composite did not abort the pending exchange in the pre-SETTINGS phase
   — `initialize()`'s settings await held (probed against a data-less-
   server harness).
4. **amphp's own per-stream inactivity watcher, threaded via
   `CallOptions::inactivityTimeoutSec`** — CHOSEN: the same mechanism the
   20s unary inactivity timeout has used since v0.1 (battle-tested inside
   the library), zero custom machinery, and the failure maps to the typed
   `DeadlineExceededException`. Boundaries accepted: no pre-SETTINGS
   coverage, server PINGs do not reset it, quiet streams trip it.

### Options considered (termination UX)

1. **Adding `endState()` to the tagged
   `CatchupSubscription`/`PersistentSubscription` interfaces** — REJECTED:
   a BC break for alternate implementers; the capability-interface pattern
   (ADR-0004/0008) exists precisely to prevent that.
2. **Distinguishing end reasons by exception type/message** — REJECTED:
   exceptions are for failures — a clean `stop()` is not an error — and
   string-sniffing messages is banned by the standards.
3. **Callback/observer hooks on the handle** — REJECTED as
   over-engineered for a post-mortem read.
4. **A new capability interface `SubscriptionLifecycle.endState()` +
   `SubscriptionEndState`, first-wins** — CHOSEN.

### Decisions

1. **Liveness rides `CallOptions::inactivityTimeoutSec`** (default null =
   off — the frozen method signatures did not change). It threads amphp's
   own per-stream inactivity watcher into streaming reads: no inbound data
   for N seconds → `TimeoutException` → the typed
   `DeadlineExceededException`. The knob is per-call, so quiet-stream
   trade-offs are the CALLER's, not a library default.
2. **The pre-SETTINGS handshake phase is NOT covered** (documented amphp
   limitation). A peer that dies before completing the HTTP/2 handshake
   hangs `initialize()`; the watchdog option above did not abort that
   await reliably (probed against a data-less-server harness). The knob
   covers the exchange after the handshake — the phase where events flow.
3. **Server keepalive PINGs do not reset the watcher** (amphp's
   `handlePing` only ACKs; the watcher resets only on the stream's own
   frames) — so a QUIET stream trips the deadline; documented, not hidden.
4. **Termination UX is a new capability interface**
   (`SubscriptionLifecycle.endState()`), NOT an addition to the tagged
   `CatchupSubscription`/`PersistentSubscription` interfaces — same
   implementer-BC reasoning as ADR-0008. States are first-wins
   (ClientStopped / ServerEnded / Failed): a clean server-initiated EOF
   (grpc-status 0) marks ServerEnded and throws the typed failure; a
   status-mapped failure (e.g. deleting a subscribed group) marks Failed
   and throws the mapped typed exception.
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
