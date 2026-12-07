# Frozen contracts interface: full core surface, both read idioms, CallOptions

## Options considered

1. **Freeze the v0.1 shipping subset only** (append + single-stream read) —
   REJECTED: every later addition (the `$all` read idioms,
   delete/tombstone, version/position probes) would BC-break alternate
   implementations — the exact churn the split exists to prevent.
2. **Do not freeze; keep evolving the interface** — REJECTED: the
   stability promise to the FrankenPHP implementation and userland mocks
   IS the point of the contracts package; an unfrozen contract is just
   code.
3. **Freeze the FULL KurrentDB-native core surface decided 2026-11-07**
   (both read idioms, delete/tombstone, probes, CallOptions on every
   method; everything else rides post-freeze capability interfaces) —
   CHOSEN.

The contracts package (`m4t1t0/kurrentdb-contracts`) freezes with the full
KurrentDB-native core surface — not just the v0.1 shipping subset — so that
alternate implementations never face a BC break from later additions:

- `append(string $stream, iterable $events, int|ExpectedStreamState $expected, ?CallOptions $options = null): int`
  (returns the commit position of the last appended event — Python-client
  semantics: poll downstream processors until this point).
- `readAll(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): list<ResolvedEvent>`
  — eager (aggregate-reload idiom).
- `reader(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): Generator<ResolvedEvent>`
  — lazy single-stream, cancellable mid-iteration (`limit = null` means
  unbounded on the wire, `2^63-1` count; direction and `resolveLinks` come
  from `ReadOptions`; `$>`-link *pairing* shipped in v0.2 — paired
  envelopes with the link's own envelope on `->link`).
- `readAllEvents(?ReadOptions $readOptions = null, ?CallOptions $options = null): Generator<ResolvedEvent>`
  — lazy `$all`; the enum-shaped `ReadFilter` VO applies here (one filter
  axis at a time, explicit — no default filter excluding `$`-events,
  unlike the Python reference). Filters are SERVER-side since v0.2
  (the wire filter INCLUDES matching events).
- `deleteStream` / `tombstoneStream` (same `int|ExpectedStreamState` guard).
- `currentVersion(string $stream, ?CallOptions $options = null): int|ExpectedStreamState`,
  `globalCommitPosition(?CallOptions $options = null): int` (checkpoint bootstrap).
- Stream metadata management stays a separate capability interface (ADR-0004),
  post-freeze.
- Persistent/catch-up subscriptions: capability interfaces, post-freeze.

Every method carries a nullable `CallOptions` readonly VO as its last
parameter (per-call timeout + future per-call knobs); auth stays
connection-level (amphp has no per-call credentials). This replaces Python's
repeated `timeout=`/`credentials=` kwargs.

Typed exceptions at freeze: `WrongExpectedVersionException` (carrying
current/expected), `NotLeaderException` (with redirect target),
`StreamDeletedException`, `AccessDeniedException`, `DeadlineExceededException`,
`ServiceUnavailableException`, `ConsumerTooSlowException` — plus a catch-all
`KurrentException`. Rich `grpc-status-details-bin` decoding into further typed
exceptions is a later minor release; legacy `UNKNOWN` string-sniffing
workarounds from the Python reference are explicitly not copied.

`AmphpKurrentClient` completed the frozen core in v0.2 (2026-11-11):
`append`, `readAll`, `reader`, `readAllEvents`, `deleteStream`,
`tombstoneStream`, `currentVersion`, `globalCommitPosition`. The pass-1
deferrals that v0.2 closed: `$>`-link pairing (implemented in the envelope),
server-side filters (the wire INCLUDES matching events — documented in the
ReadFilter contract and handoff §5.9), the typed trio. Phase-2 remaining:
deeper rich-status detail types beyond the conflict/tombstone/not-leader set
(the minimal `grpc-status-details-bin` decode landed with v0.2).

Decided 2026-11-09 (grill session follow-up round). Precedent:
`docs/python-client-api-mapping.md` (kurrentdbclient v1.3.6).
