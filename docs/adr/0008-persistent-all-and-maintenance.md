# Persistent subscriptions on `$all`, maintenance, and the DNS-seed boundary

## Status

Accepted 2026-12-05 (v0.4 capabilities). Extends ADR-0007, which had
explicitly deferred these.

## Context

ADR-0007 shipped stream-based persistent groups and deferred three things:
`$all`-based groups, the ReplayParked/GetInfo/List management calls, and
(implicitly) anything about DNS seeds. Shipping them raised two design
questions ADR-0007 did not answer: how to extend a TAGGED capability
interface without breaking implementers, and how far client-side
DNS resolution should go.

## Options considered

1. **Add the `$all` methods to the tagged `PersistentSubscribable`**
   (v1.2.0 minor) — REJECTED: a BC break for any alternate implementation
   that carries only the stream-based capability — the same scenario the
   freeze exists to prevent.
2. **A separate capability interface that EXTENDS the tagged one**
   (`PersistentSubscribableToAll extends PersistentSubscribable`) —
   CHOSEN: an implementation carrying only the stream capability stays
   valid; `$all` support is opt-in.
3. **DNS seed expansion to resolved IPs** (probe each A record of a
   hostname seed) — TRIED AND REMOVED: replacing the hostname with
   resolved IPs breaks TLS peer-name verification (certificates are
   issued for the NAME, not the client's resolved IP — wire-verified
   SAN-mismatch failure); amphp's connector resolves hostnames natively,
   so expansion added nothing.
4. **Update accepts a filter-bearing anchor** — REJECTED twice over: the
   proto's `UpdateReq.AllOptions` has NO filter oneof (the filter is
   create-only), and silently dropping the filter would leave the caller
   believing a data boundary moved — the update throws instead.
5. **Sparse settings** — REJECTED again here (same proto3-zeros failure as
   ADR-0007; see that ADR's option 1).

## Decisions

1. **`$all` groups ride a NEW interface that extends the existing one.**
   `PersistentSubscribableToAll extends PersistentSubscribable` — adding
   methods to the tagged `PersistentSubscribable` (v1.1.0) would be a BC
   break for any alternate implementation, the exact scenario ADR-0005's
   freeze exists to prevent. An implementation that only carries the
   stream-based capability stays valid; `$all` support is opt-in. The
   `$all` maintenance variants (replay, info) live on the same interface;
   cross-axis inspection (GetInfo/List for both axes) is a separate
   `PersistentSubscriptionsMaintenance` capability.
2. **An `$all` group's filter is CREATE-only.** The proto's
   `UpdateReq.AllOptions` has no filter oneof (unlike
   `CreateReq.AllOptions`), so `updatePersistentSubscriptionToAll` cannot
   change the filter — changing it means delete + re-create. The code
   sends `no_filter`/`filter` only on the create path.
3. **`PersistentAllOptions` anchors are UNREPRESENTABLE in combination**
   (private constructor + named constructors: fromStart/fromEnd/
   fromPosition), the same shape as `SubscribeOptions` — but validated by
   construction rather than by throwing.
4. **DNS seeds are NEVER replaced by their resolved IPs.** An earlier
   draft expanded a hostname seed into its A records to probe each node —
   it broke TLS outright: the peer name becomes the IP, and no certificate
   is issued for an IP the client resolved dynamically (wire-verified
   SAN-mismatch failure). amphp's connector already resolves hostnames
   (multi-record names included) and connects natively, so client-side
   expansion adds nothing and breaks verification. Seeds pass through
   verbatim; the health loop retries until a reachable node answers.
5. **`ReplayParked` has no count.** The proto's `ReplayParkedResp` is an
   empty message — the replay methods return void (mirrors the Go client).

## Consequences

- `PersistentSubscriptionInfo` carries the operational subset of the proto
  row; buffer diagnostics and per-connection detail stay server-internal
  (documented in the VO).
- The maintenance/info positions arrive as the server's STRING form
  ("C:1712/P:1712") and are not re-parsed.
- ADR-0007's deferral list is superseded by this ADR for `$all` groups and
  management; the remaining persistent deferral is automatic re-resolution
  on leader changes.
