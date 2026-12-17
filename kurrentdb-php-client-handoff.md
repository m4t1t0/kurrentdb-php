# KurrentDB PHP Client — Research & Project Handoff

> Handoff notes for continuing this side project with another agent.
> Research compiled on **2026-11-04**. Facts marked *(verified)* were checked against sources at that date; items marked *(to verify)* are open questions or my own reasoning.

---

## 1. Goal

Build a PHP client for **KurrentDB** and publish it as useful open source.

This is a side project **not tied to any specific application**. Its two purposes (set 2026-11-05):

1. **Learning** — build deep understanding of gRPC and the stack around it (HTTP/2, protobuf, async PHP) by implementing them, not by wrapping someone else's client.
2. **Sharing** — fill the verified gap: no maintained, properly licensed gRPC client for PHP, usable by anyone from any runtime via `composer install`.

Audience constraint: shared hosting is **not** a target. Plain PHP + Composer is.

Architecture (priority flipped 2026-11-05 — pure PHP first because it teaches gRPC and serves the widest audience):

- A shared PHP interface (`KurrentClientInterface`) plus PHP value objects and exceptions.
- **Implementation A (first):** a pure-PHP gRPC client on **amphp** (amphp's async HTTP/2 client + protoc-generated stubs). No extensions, no custom binary, nothing to compile.
- **Implementation B (later, optional):** a PHP extension written in Go via **FrankenPHP's extension generator**, wrapping the **official KurrentDB Go client** — a raw-speed variant behind the same interface.
- Ruled out for now: `ext-grpc` — the compile burden is acceptable, but it hides exactly the gRPC internals this project exists to teach.

---

## 2. Background: what KurrentDB is

- KurrentDB is the renamed **EventStoreDB**. Event Store (company and product) rebranded as Kurrent; **v25.0** was the first release under the new name. Older EventStoreDB docs/tutorials mostly still apply. *(verified)*
- It is an **event-native database**: instead of overwriting rows, you append immutable events to named **streams** (e.g. `orders-42` containing `OrderPlaced`, `PaymentReceived`, `OrderShipped`). Current state is derived by replaying events.
- Key capabilities: full history / audit trail, replay and time-travel, projections into new read models, real-time subscriptions (catch-up and persistent), optimistic concurrency via expected stream revision.
- Main use cases: event sourcing, microservices, CDC, sync/local-first, and (per Kurrent's marketing) agentic AI.
- Deployment: Kurrent Cloud (managed: AWS, GCP, Azure), Kurrent Enterprise (self-hosted, licensed), Kurrent Community (local dev, core features).
- Official clients: **.NET, Java, Go, Python, Node.js, Rust**. **No official PHP client.** *(verified)*

### Licensing of the server

- Since v25.0 the server is under **Kurrent License v1 (KLv1)**: source-available, not OSI open source. Enterprise features need a license key. *(verified)*
- License-gated features include: auto-scavenge, most connectors (Kafka, MongoDB, RabbitMQ, Elasticsearch; the HTTP sink is free), stream policies, encryption-at-rest, LDAPS/OAuth auth, logs/OTLP endpoints, archiving. *(verified)*
- KLv1 governs the server; it should not affect a client that talks to it over the network.

### Protocols

- **gRPC** is the only officially supported client protocol. *(verified)*
- **TCP** (legacy) was removed; last version with it was EventStoreDB 23.10. Now only available to paying customers as a licensed plugin. *(verified)*
- **HTTP / AtomPub**: disabled by default since v20, less efficient, and Kurrent plans to remove it in a future version (the management HTTP API will remain). *(verified)*

---

## 3. Existing PHP options (and why there's still a gap)

| Project | Protocol | Status / notes |
|---|---|---|
| `friendsofouro/kurrentdb` (core: `friendsofouro/kurrentdb-core`, formerly `dbellettini/geteventstore-core`) | HTTP / AtomPub | Most maintained. PHP 8.4+, MIT, PSR-7/PSR-18, Symfony bundle available. Not endorsed by Kurrent. Depends on a protocol being phased out. |
| `prooph/event-store-client` | Legacy TCP | Effectively unusable with current KurrentDB (TCP removed / paid plugin). |
| `heroyt/eventstoredb` | gRPC (`ext-grpc`) | Right approach, but only `dev-master`, no license info, appears to be early-stage personal work. |

**Gap:** a maintained, properly licensed **gRPC** PHP client. Worth contacting the friendsofouro maintainer and checking heroyt's repo before starting.

Links:
- https://github.com/FriendsOfOuro/kurrentdb-php-core
- https://packagist.org/packages/friendsofouro/kurrentdb
- https://packagist.org/packages/heroyt/eventstoredb

---

## 4. Architecture decisions so far

### Why not just Swoole or FrankenPHP for a pure-PHP client?

- A gRPC client needs **outgoing HTTP/2** with long-lived streams.
- **Swoole** provides a coroutine runtime and HTTP/2 client — but it's itself a C extension.
- **FrankenPHP** is an application server for **incoming** requests; it does *not* give PHP code an HTTP/2 client.
- Only **amphp** is truly pure PHP (runs anywhere).
- `ext-grpc` (PECL C extension) is the official route but is painful to compile and unavailable on shared hosting.

### The FrankenPHP Go-extension route (now Implementation B — deferred)

- FrankenPHP can build PHP extensions **in Go** using `frankenphp extension-init`, with directives like `//export_php:function`, `//export_php:class`, `//export_php:method`, `//export_php:const`, `//export_php:namespace`. No C/CGO needed for simple cases. *(verified)*
- Wrapping the **official Go client** means discovery, TLS, leader redirection, and reconnection are already done and tested by Kurrent.
- **Trade-off:** only works with a custom FrankenPHP binary (built with `xcaddy`). Not usable on PHP-FPM / Apache / standard PHP images. Hence the shared interface so a portable implementation can follow.

### 2026-11-05 decision: flip the order — pure PHP on amphp first

Reframing the project (learning gRPC + widest usefulness) changed the calculus:

- Wrapping the Go client outsources **everything that teaches gRPC** (HTTP/2, trailers, deadlines, streaming) — it becomes a bridging exercise, not a gRPC education.
- Pure PHP on amphp gives the artifact to the **widest audience**: any PHP 8.4+ runtime, `composer require`, no extension, no custom binary, nothing to compile.
- The `ext-grpc` compile pain was re-examined: with shared hosting out of scope it only burdens CI and `pecl`/`pie` users — an acceptable cost — but it still hides the internals, so amphp wins on both goals.
- FrankenPHP remains a potential later **raw-speed variant** behind the shared interface; all verified FrankenPHP research below stays valid for that attempt.

### Target layering

```
Your app / EventSauce / Ecotone adapters
        │
KurrentClientInterface  (PHP, shared)
PHP value objects + typed exceptions  (PHP, shared)
        │
 ┌──────┴────────────────────┐
 │                           │
FrankenPhpKurrentClient     (future) AmphpKurrentClient
 (Go extension wrapping       (pure PHP: amphp HTTP/2 client
  the official Go client,      + protoc-generated protos —
  thin strings-and-arrays      the gRPC implementation itself
  driver)                      lives here; this is the learning)
 │.
gRPC over HTTP/2 (implemented in the PHP layer)
 │
KurrentDB
```

The Go extension should be a **thin native driver** exchanging only strings and arrays. All ergonomics (value objects, exceptions) live in the shared PHP layer.

---

## 5. Verification checklist

Priority note (2026-11-05): 5.1, 5.2, 5.4, 5.7, 5.8 apply to the pure-PHP route; 5.3 and 5.5–5.6 are deferred along with FrankenPHP (Implementation B).

### 5.1 Licensing
- [x] Go client is **Apache-2.0** per pkg.go.dev. *(verified)*
- [ ] One repo aggregator lists it as "other" — **read the LICENSE file in the repo directly**.
- [x] FrankenPHP is **MIT**. *(verified)*
- [ ] Apache-2.0 requires preserving attribution / NOTICE — include in distribution.
- [ ] The Go client ships a `protos` package. **Confirm those proto files are Apache-2.0** — if so, use them (not the KLv1 server repo) to generate PHP classes for the future pure-PHP implementation.

### 5.2 Go client version
- [ ] pkg.go.dev shows v1.0.1 (Aug 2025) with a warning that it's **not the latest version of the module** → find the current major version.
- [ ] Check supported server versions (repo has CI for LTS and previous LTS) and API stability.
- [ ] Do **not** use the old `eventstore-client-go` (archived, deprecated).

Links:
- https://github.com/kurrent-io/KurrentDB-Client-Go
- https://pkg.go.dev/github.com/kurrent-io/KurrentDB-Client-Go

### 5.3 FrankenPHP generator type limits
- Supported: `string`, `int`, `float`, `bool`, `array`, `void` (return), nullable scalars. *(verified)*
- Arrays: `frankenphp.AssociativeArray` (ordered) or packed arrays ↔ `[]any`; nested arrays OK; objects inside arrays become `null`. *(verified)*
- **Objects not supported** as params/returns. **Opaque classes** backed by Go structs are supported (good for client handles and subscription handles). *(verified)*
- `callable` via `frankenphp.CallPHPCallable()` — **experimental**. *(verified)*
- [ ] Docs changed across versions (an older revision said class methods couldn't take arrays). **Pin a FrankenPHP version and re-read its docs.**

Links:
- https://frankenphp.dev/docs/extensions/
- https://les-tilleuls.coop/ (blog post: "Writing PHP extensions in Go with FrankenPHP", Aug 2025)

### 5.4 Errors / exceptions
- [ ] Can generator-built functions **throw PHP exceptions**? *(to verify)*
- If not: Go returns a structured error array; the PHP layer throws typed exceptions:
  - `WrongExpectedVersionException`
  - `StreamNotFoundException`
  - `StreamDeletedException`
  - `NotLeaderException`
  - plus connection / auth / timeout errors
- Needed anyway so both implementations behave identically.

### 5.5 Subscriptions & threading (highest risk — prototype early)
- The Go client delivers subscription events from goroutines; PHP runs on its own thread.
- **Proposed design:** pull-based opaque class, e.g. `$sub->next(int $timeoutMs): ?array`, with Go buffering events in a channel. Avoid pushing into PHP callbacks from goroutines. *(to verify with FrankenPHP docs/maintainers)*
- [ ] In **worker mode**, can one Go client / gRPC connection be created once and reused across requests? Would be a real performance win. *(to verify)*

### 5.6 CLI & distribution
- [x] `frankenphp php-cli script.php` works with Go extensions (shown by the `franken-zstd-go` project). Needed for long-running subscription workers. *(verified)*
- [ ] `franken-zstd-go` reports possible **module registration issues with `php-server`** and recommends a Caddyfile — test both.
- [ ] Use `franken-zstd-go` as a reference for build tooling (it uses `xcaddy` + a justfile).
- [ ] Ship a **Dockerfile** and clear build instructions from day one (users need a custom binary).

Link: https://pkg.go.dev/github.com/phillarmonic/franken-zstd-go

### 5.7 PHP interface design
- [ ] Study what PHP event-sourcing libs expect before freezing the interface: **EventSauce** (message repository), **Ecotone**, **prooph**, **Broadway**.
- [ ] Decide representations for:
  - stream positions / revisions and `$all` positions (commit/prepare)
  - expected state: `any`, `no_stream`, `stream_exists`, exact revision
  - event data as **bytes/strings** (JSON encoded by caller or helper)
  - metadata, event IDs (UUID), content type

### 5.8 People / community
- [ ] Review `heroyt/eventstoredb` code.
- [ ] Contact the friendsofouro maintainer (dbellettini).
- [ ] Reach out to the amphp community if HTTP/2 trailers support turns out to be missing.
- [ ] Reach out to the FrankenPHP community — a real-world DB client via the generator may interest them (when Implementation B is revisited).

### 5.9 Pure-PHP (amphp) route — primary
- [x] **Trailers: amphp HTTP/2 client surfaces HTTP/2 trailers.** *(verified twice)*
  Source-level: `Response::getTrailers(): Future<Trailers>` in amphp/http-client 5.x, regression-tested HEADERS→DATA→trailing HEADERS. Runtime: the 2026-11-08 spike received `grpc-status` via trailers from a real KurrentDB 26.2.3 (see `spike/`).
- [x] gRPC wire conventions: 5-byte message prefix, `application/grpc` content-type, client-streaming message framing, half-close sign-off. *(verified in `spike/` 2026-11-08)*
  Wire facts: send one DATA chunk per frame, no `content-length`, `requires-leader: true` on appends, `ReadReq` requires `uuid_option`, `StreamIdentifier.stream_name`=field 3 (bytes), `shared.UUID{structured=1|string=2}`, server generates `created` metadata, `WrongExpectedVersion` comes in the response body with `grpc-status` still 0.
- [x] Read-side wire facts *(contract-suite round, 2026-11-10)*:
  `ReadResp.ReadEvent.RecordedEvent.stream_revision` = field 3 (uint64, omitted when 0); `ReadReq.Options.read_direction` = field 3 enum (`Backwards=1`, Forwards=0 omitted — an `end`-anchored read *without* Backwards is a server error: "fromEventNumber should be non negative"); `end`+`Backwards` and `start`+`Forwards` are the only sane null-position anchors; not-leader redirects travel as `exception: not-leader` + `leader-endpoint-host`/`leader-endpoint-port` trailers; every gRPC frame must carry the 5-byte prefix or the server handler throws.
- [x] Hardening wire facts *(round-4/5 gates, 2026-11-30)*:
  every gRPC frame must pass the 17 MiB cap in `Protobuf::grpcFrames` (the KurrentDB Go client's `maxInboundMessageLength`, `impl.go`) — the cap lives at ONE framer, all paths delegate to it;
  hostile 10-byte length varints (bit 63 set) decode negative and are rejected in `fields()` (the unguarded form hangs the parser astronomically);
  `resolve_links` = `ReadReq.Options` field 4 (bool) — needed for `$>`-pairing on any read;
  rich-status details (`grpc-status-details-bin`, base64) carry sint64 revisions zigzag-zigzag-decoded with -1/-2/-4 sentinels mapped to no_stream/any/stream_exists.
- [x] Filter wire facts *(server-side filter wiring, 2026-11-11)*:
  a server-side `$all` filter **INCLUDES the matching events** (grpcurl-verified: prefix `$` returns only `$`-streams — the intuitive "exclude" reading is backwards);
  `FilterOptions` REQUIRES a window (`max` uint32 or `count` empty — a filter without one is "The combination of (All, None, Forwards, Filter) is invalid");
  `Options.count` must also be present for filtered reads;
  the contract's include direction maps to the prefix list, exclude to a negative-lookahead regex `^(?!(?:…))`;
  grpcurl JSON keys for oneofs are the MEMBER field names (oneof names like `filter`/`window` are not fields).
- [x] All-side wire facts *(backwards-`$all` contract test, 2026-11-10)*:
  `ReadReq.Options.AllOptions.end` = field **3** (streams.proto:57 — *asymmetric* with the single-stream StreamOptions, where `end` = field 4); count accepts the full `2^63-1` "unbounded" convention; client-side white-lists for the uuid `string` form are equivalent to `structured` on reads.
- [x] Subscription wire facts *(v0.3 catch-up subscriptions, 2026-12-01)*:
  subscription mode switches the `count_option` oneof from `count` (field 5) to `SubscriptionOptions{}` (field 6, empty message is valid);
  sentinel oneofs ride `ReadResp.content`: `confirmation` (field 2, carries the server-assigned `subscription_id`), `checkpoint` (field 3), `caught_up` (field 8), `fell_behind` (field 9) — caught_up/fell_behind carry their own resume checkpoint inside (`stream_revision`=2 / `position`=3), which the v0.3 fell-behind resume re-anchors from;
  a catch-up subscription to a nonexistent stream is legal — the server confirms and waits for the first event (no `stream_not_found` is sent);
  `grpc-timeout` + transfer/inactivity timeouts must be DISABLED on streaming reads (a live subscription holds the connection indefinitely; `stop()` is the terminator);
  every request frame still needs the 5-byte prefix (found via the tap: an unframed payload made the server read `0a 21 0a 17` as the gRPC prefix → "Exception was thrown by handler");
  `FilterOptions.checkpoint_interval_multiplier` (field 5) governs CHECKPOINT CADENCE on filtered `$all` subscriptions (we hard-code 1 — one checkpoint per event, discarded by the pump; tunable knob is a later addition);
  anchors are INCLUSIVE: resuming from `globalCommitPosition()`/`currentVersion()` re-delivers the event AT that position — the docblocks pin this (glossary rule: never say "latest position" without the qualifier);
  fell-behind resume (v0.3): the `fell_behind` sentinel carries its own resume checkpoints (stream_revision=2 for stream subs, position=3 for `$all` — optional, proto3-omitted when unpopulated) and the pump RE-ANCHORS the read there (falling back to the last delivered event); the exchange is abandoned with a plain RST (safe — no trailing frame, unlike the persistent case) and the iteration continues seamlessly; NOT integration-testable (a server-side event drop cannot be forced in the harness) — pinned at the parse level instead.
- [x] Auth wire facts *(v0.3, 2026-12-01)*:
  credentials from the `kurrentdb://` userinfo ride `authorization: Basic <base64(user:pass)>` on EVERY gRPC call (tap-verified) — percent-decoded parts, CRLF-in-decoded-credential rejected at parse (header-injection guard);
  the secret lives ONLY as a variable captured by a private closure (ADR-0006): print_r/var_export/(array) render closures opaque, var_dump is redacted via __debugInfo, json_encode skips private props, serialize/unserialize reject outright — the redaction test pins every rendering against plaintext AND base64 (base64-only grepping had masked a real print_r/var_export/(array) leak in the first storage shape);
  server-side ENFORCEMENT is only testable against a TLS server: `--insecure` disables auth entirely, and `--dev` (auth + default admin/changeit) generates dev certificates and runs TLS-only on 2113 — plaintext-with-auth is NOT a server mode, so the enforced acceptance test rides with the TLS work package.
- [x] TLS wire facts *(v0.3, 2026-12-04 — the enforced-auth acceptance tests are green)*:
  the harness's `kurrentdb-auth` server runs PRODUCTION mode with the committed test PKI (tests/tls/, SAN: node.kurrent.dev + aliases) — `--dev` was rejected because its self-signed cert is CN=localhost/SAN DNS:localhost ONLY, so container-network hostnames could never verify through the normal path;
  the server requires `--trusted-root-certificates-path` pointing at a dir holding ONLY self-signed roots (it loads every file in the dir and rejects non-roots);
  amphp TLS: the `ClientTlsContext` rides `ConnectContext` on the pool's `DefaultConnectionFactory`; ALPN h2 + SNI (peer name = request host) are added by the factory for https — the context is built with an EMPTY peer name so it stays scheme-agnostic;
  grpc-status 16 (UNAUTHENTICATED) is what a wrong/missing password returns over gRPC basic auth — mapped to AccessDeniedException alongside 7 (PERMISSION_DENIED);
  `TlsVerifyCert=false` = `withoutPeerVerification()` (connects without a CA file); default verification is ON.
- [x] Persistent-subscription wire facts *(v0.3, 2026-12-04)*:
  the Read exchange is BIDIRECTIONAL: one initial ReadReq frame upstream, then AckReq/NackReq frames as the consumer acknowledges — the exchange stays open (no half-close) until the subscription ends;
  the SubscriptionConfirmation id is a STRING of the form `<stream>::<group>` and doubles as the ack/nack correlation id (`ReadReq.Ack.id` bytes);
  group creation anchors at the END of the stream by default (the official default — `StreamOptions.end`); `startFrom: 0` replays history;
  settings MUST be sent in FULL: sparse settings arrive as proto3 zeros and the server rejects the create ("ReadBatchSize may not be greater than or equal to BufferSize") — the VO carries the official defaults (liveBufferSize 500, readBatchSize 20, historyBufferSize 500, min/maxCheckpointCount 10/1000, maxSubscriberCount 0, messageTimeout 30s, maxRetryCount 10, RoundRobin);
  `uuid_option` is required on the persistent ReadReq too; `buffer_size` (Options field 3) is the per-consumer outstanding-events buffer (500 = official default);
  protoc generates the nested ConsumerStrategy enums as CLASS CONSTANTS (not native PHP enums) — map by value;
  amphp traps learned here: HttpClientBuilder installs `RetryRequests(2)` BY DEFAULT — disabled (`retry(0)`), gRPC calls are non-idempotent and one-shot streamed bodies break re-dispatch; cancelling a bidirectional exchange whose body writer is still winding down sends a trailing END_STREAM AFTER the RST_STREAM — a protocol violation Kestrel answers with a connection-wide GOAWAY(5) → persistent subscriptions run on a DEDICATED connection each (the shared pool stays clean for unary calls), EOF-then-one-tick-then-cancel in the teardown;
  subscribing to a NONEXISTENT group: the server sends the `exception: persistent-subscription-does-not-exist` trailer (a fourth legacy `exception` value alongside not-leader/stream-deleted/wrong-expected-version) — no dedicated frozen exception type, the catch-all carries it; the failure surfaces at FIRST ITERATION (subscriptions are lazy — the request fires when the consumer starts, not at handle build).
- [x] Cluster-discovery wire facts *(v0.3 gossip, 2026-12-04)*:
  gossip is a UNARY call: `event_store.client.gossip.Gossip/Read` (an Empty request) → `ClusterInfo{repeated MemberInfo members=1}`; MemberInfo carries state (VNodeState enum: Leader=8, Follower=6, read-only=12/13/14), is_alive, and http_end_point{address,port} — the ADVERTISED endpoint (a container node advertises its loopback unless `--advertise-host-to-client-as=<name>` is set; the harness pins the compose hostname);
  the advertised address may be UNREACHABLE from the client's network — the client verifies every ranked candidate with a bounded health check and falls through (seeds are the final fallback candidates);
  protoc's VNodeState arrives as an int enum on the generated MemberInfo;
  the ranking per nodePreference (leader/follower/random/readonlyreplica) excludes dead members and read-only states unless requested (unit-tested with hand-built ClusterInfo — a multi-node cluster is not in the CI harness);
  GRAMMAR LESSON (ordering bug): `grpcAt` built the Request URL from the PRE-discovery authority BEFORE calling ensureServerReady() — the discovery-bound authority must be resolved AFTER readiness; every subsequent session wiring discovery-style flows must resolve the target AFTER the resolution step runs;
  re-entrancy: discovery probes ride the shared grpcAt path — without a `discovering` guard, ensureServerReady → discover → probe → ensureServerReady recurses infinitely (memory explosion);
  credential gate (ADR-0010): the Basic credential flows to SEED authorities always and to gossip-discovered authorities ONLY over TLS — a discovered endpoint is server-controlled data verified by an unauthenticated `/health/live`, so plaintext discovery must never receive the secret (plaintext-with-auth is not a server mode, so nothing legitimate breaks); seed matching is CASE-INSENSITIVE (gossip may re-advertise a seed in different case — a literal match would silently drop the credential on a legitimate seed);
  server-text sanitization (v0.6): `Protobuf::sanitizeServerText` strips C0 controls + DEL and caps length — applied to rich-status stream names, `grpc-message`, the `exception` trailer, info-row strings, discovery `lastOutcome`, and every `ServiceUnavailableException` wrapping amphp's own messages (server bytes can ride them);
  ConsumerTooSlow wired (v0.6): ABORTED (6) + the server's "Consumer too slow" message (the Python mapping's legacy convention, python-client-api-mapping.md:323) → `ConsumerTooSlowException` — gated on status AND message (pinned both ways; never a bare string-sniff);
  retryCount normalization (v0.6): `no_retry_count` → 0 on the persistent path (wire-verified live: first delivery 0, after nack-retry 1) — null on the envelope means exactly "not a persistent delivery"; client requires contracts `^1.4` (reads `ResolvedEvent::retryCount`);
  amphp connector edge: an unresolvable host can STALL the connector permanently after ~11 rapid failed connect attempts (even with retries disabled) — every health/attempt loop must carry a per-attempt TimeoutCancellation (3s cap) and an overall attempt budget; this was a LATENT v0.1 bug (bad hostname = infinite hang).
- [x] $all-persistent + maintenance wire facts *(v0.4 capabilities, 2026-12-05)*:
  the $all group swaps the stream option oneof for `all`: CreateReq.Options.all=5 / UpdateReq.Options.all=5 / DeleteReq.Options.all=3 / ReadReq.Options.all=5 — AllOptions{position=1 | start=2 | end=3, filter=4 | no_filter=5};
  ReplayParkedResp is an EMPTY message (no count — the Go client returns void too); ReplayParkedReq.Options{group_name=1, stream=2 | all=3, stop_at=4 | no_limit=5};
  GetInfoResp's accessor is `getSubscriptionInfo()` (not getSubscription — protoc renames by field name, not message name); ListResp{repeated SubscriptionInfo subscriptions=1}; SubscriptionInfo positions arrive as STRINGS ("C:1712/P:1712");
  DNS-seed boundary: a seed hostname passes through VERBATIM (never replaced by resolved IPs — TLS peer names must match the name, wire-verified SAN-mismatch) and amphp's connector resolves it natively, including multi-record names; the LIMIT: a single DNS seed whose records serve DIFFERENT protocol stacks is unsupported natively (the connector deterministically picks one reachable IP — if that node rejects the transport, every attempt fails; real clusters are protocol-uniform; CI-proven with a mixed alias — no expansion/retry machinery will be added for it — the mixed-alias harness test was removed with this proof);
  `sync()` returns void — every value-returning unary call captures through a by-ref `use (&$result, …)` closure (the idiom all returning methods share);
  `$all`-group filters are CREATE-only: the proto's UpdateReq.AllOptions has NO filter oneof (ReplayParkedReq's stream field is `stream_identifier=2`) — an update with a filter-bearing anchor THROWS (a silent drop would leave the caller believing a data boundary moved);
  GetInfoResp's SubscriptionInfo row is nullable on the wire — an empty GetInfoResp is a typed failure, not a TypeError; info-row strings and nack reasons are capped (256) without splitting UTF-8 sequences (a mid-codepoint cut makes .NET's protobuf parser reject the WHOLE frame);
  hostile gossip rows (path/userinfo smuggle in the advertised address) are SKIPPED, never fatal — one malformed member must not brick discovery when valid rows exist;
  LIVE-SUBSCRIPTION LIVENESS (v0.5 hardening): `CallOptions::inactivityTimeoutSec` threads amphp's own per-stream inactivity watcher into streaming reads (the default stays 0/unbounded — stop() is the terminator); the watcher fires on STREAM silence (no inbound data for N) → TimeoutException → typed DeadlineExceededException; server keepalive PINGs do NOT reset it (amphp's handlePing only ACKs — the watcher resets only on the stream's own frames); a QUIET stream WILL trip it (documented);
  the pre-SETTINGS phase is NOT covered: a peer that dies before completing the HTTP/2 handshake hangs `initialize()` forever — the per-stream watcher does not exist yet and a client-side composite-cancellation watchdog did NOT abort it reliably (probed: initialize holds the settings await against the composite but the watchdog never surfaced); an amphp limitation — the knob covers the exchange after the handshake;
  subscription termination UX (v0.5): `SubscriptionLifecycle.endState()` (ClientStopped/ServerEnded/Failed, first-wins) — implemented on both amphp handles; stop() marks ClientStopped; a server-initiated exchange end surfaces as a typed failure with the matching state (clean EOF => ServerEnded, status-mapped failure => Failed; deleting a subscribed persistent group is the latter, wire-verified);
  client lifecycle (ADR-0011, v1.0, AMENDED by the v1.0.0 gate review): `close()` is terminal and idempotent — closes the transport FIRST (freezes the registry: after closed=true no subscription can register, and the grpcAt guard now refuses EVERY exchange — the original `$client === null` exemption let a straggler pump resurrect the dropped client via ensureServerReady, gate-review Saboteur F1), then stops every LIVE subscription via a `\WeakMap` registry keyed by the handles (WeakMap iteration yields the VALUES — handles are the KEYS; two sweep passes against mid-iteration skip); stop() CANCELS the pumps' tokens, never awaits them — a caller-cancelled token WINS at grpcAt entry (CancelledException thrown before the closed check), and both pumps carry a broad `\Throwable` catch that converts the closed/cancelled state into the clean ClientStopped iterator end (a raw 'the client is closed' throw used to escape through the consumer's foreach — F2); `subscriptionHttpClient()` refuses post-close (no new exchange mints); in-flight unary calls are NOT aborted (amphp keeps the live connection handle — a half-sent append may commit normally, documented in ADR-0011); close() is NOT callable from inside a subscription loop on the same fiber (the loop blocks the only fiber) — delayed-fiber close is the test pattern; the four subscribe entry points guard EAGERLY (single-sourced on `GrpcTransport::assertOpen()`) so post-close subscribe throws at call time;
  fell-behind zero sentinels (gate-review Saboteur F4): the resume helper reads sentinels with array_key_exists, NOT isset — proto3 omits zero scalars, so a LEGIT resume anchor of revision 0 / commit+prepare 0 arrives as present-with-zero; isset() hid it and fell back to last-delivered (duplicates); the parse side uses generated has*()/!==null so present-with-zero reaches the helper;
  connection-name (ADR-0011, v1.0): one fresh UUIDv4 per client (`EventData::newId()`), sent as the `connection-name` header on EVERY grpcAt call (per-client constant, never per-call — Python `ConnectionName` parity); observable via `AmphpKurrentClient::connectionName()` / `GrpcTransport::connectionName()`.
- [ ] Metadata and deadlines: per-call metadata, deadline propagation (`grpc-timeout` header sent; parsing verified incoming). TLS options from `kurrentdb://` DONE (v0.3: Tls/TlsVerifyCert/TlsCaFile).
- [x] Live-subscription liveness *(shipped v0.5 — see the LIVE-SUBSCRIPTION bullet above; the pre-SETTINGS phase remains an amphp limitation)*.
- [x] Subscription termination UX *(shipped v0.5 — `SubscriptionLifecycle.endState()`; see the bullet above)*.
- [x] Keepalive / ping / idle-connection behavior in amphp: HTTP/2-level PING frames observed on connections during the spike via the netdump capture. *(partially verified — no long-idle soak test yet)*
- [x] Confirm the Go client's `protos` package is Apache-2.0 and use it for `protoc` PHP stub generation. *(verified: repo LICENSE is Apache-2.0 © Kurrent, Inc; protos for v1 and the new v2 protocols captured in `spike/protos/`)*
- [x] PHP protobuf runtime: `google/protobuf` composer package chosen by the 2026-11-07 grill session (portable at runtime, optional `ext-protobuf` acceleration).
- [ ] KurrentDB 26.x ships **v2 protocols** (`kurrentdb.protocol.v2.streams.streamsservice`: `appendsession`, `appendrecords`) alongside v1 — decide alignment (v1 vs v2) when freezing the *interface* (grill ADR-0004 uses v1 vocabulary).

---

## 6. Proposed roadmap

**Spike (one weekend):**
1. Run KurrentDB in Docker (`kurrentdb://localhost:2113?tls=false`, insecure mode).
2. Generate PHP stubs with `protoc` from the Go client's `protos` package.
3. Using amphp's HTTP/2 client, hand-build a single RPC: append one event to a stream (gRPC frame prefix + content type).
4. Verify the response — and that `grpc-status` arrives both in headers and trailers (this kills the biggest risk).
5. One single-stream read, then one server-streaming call (the future subscription primitive).

If 1–5 work, the rest is filling in API surface.

**Old FrankenPHP spike (deferred, kept for Implementation B):** Go extension with `connect` / `append_to_stream` / `read_stream`, build via `xcaddy`, test in `frankenphp php-cli` + Caddyfile, add a minimal pull-based subscription.

**Then, in order:**
1. Append + read single stream (forwards/backwards, limits, expected revision)
2. Read `$all` (with filters)
3. Catch-up subscriptions (stream and `$all`)
4. Persistent subscriptions (create/update/delete, ack/nack)
5. Stream management (delete, tombstone, metadata)
6. Projection management, user management, operations
7. Adapters for EventSauce / Ecotone
8. (Optional) pure-PHP implementation behind the same interface

**DECIDED 2026-12-17 (items 1-5 shipped in client v1.0.0; the demo layer
starts):** the FrankenPHP demo becomes a SEPARATE repository
(`kurrentdb-demo-app`, its own session — named in its ADR-0001) — plain FrankenPHP runtime
(PHP 8.5, worker mode) consuming `m4t1t0/kurrentdb-client ^1.0` FROM
PACKAGIST (the end-user signal: no path repos, no monorepo shortcuts).
Scope v1 = an EventSauce application on a KurrentDB `MessageRepository`
adapter (demo repo ADR-0002 — supersedes "client used directly,
EventSauce = possible v2");
custom xcaddy builds stay gated behind the Go-extension variant
(Implementation B — not needed for this demo).

**Reference implementation for API design:** the Python client `kurrentdbclient` (by John Bywater) — dynamic language, well documented, translates to PHP more naturally than Java/.NET.

---

## 7. Useful snippets & notes

### Official homepage examples (append "order-placed" to `orders-42`)

Go:
```go
settings, err := kurrentdb.ParseConnectionString("kurrentdb://localhost:2113?tls=false")
if err != nil { panic(err) }

client, err := kurrentdb.NewClient(settings)
if err != nil { panic(err) }

data, _ := json.Marshal(map[string]any{"orderId": 42, "total": 99.99})

_, err = client.AppendToStream(context.Background(), "orders-42",
  kurrentdb.AppendToStreamOptions{},
  kurrentdb.EventData{
      EventID:     uuid.New(),
      EventType:   "order-placed",
      ContentType: kurrentdb.ContentTypeJson,
      Data:        data,
  },
)
```

Python (note `b'...'` = bytes literal; event data is opaque bytes):
```python
client.append_to_stream(
    stream_name="orders-42",
    events=[NewEvent(type="OrderPlaced", data=json.dumps(payload).encode("utf-8"))],
    current_version=StreamState.NO_STREAM,
)
```

**Lesson for the PHP API:** event payloads are **raw bytes**. In PHP that's just `string`; offer a helper like `EventData::json(string $type, array $payload)` that calls `json_encode` for convenience.

### Sketch of a generator-friendly Go surface (Implementation B — deferred; illustrative, not tested)

```go
// export_php:namespace Kurrent\Native

// export_php:class Client
type Client struct { /* wraps *kurrentdb.Client */ }

// export_php:method Client::connect(string $connectionString): bool
// export_php:method Client::append(string $stream, array $events, ?int $expectedRevision): array
// export_php:method Client::readStream(string $stream, int $fromRevision, int $limit, bool $backwards): array

// export_php:class Subscription
// export_php:method Subscription::next(int $timeoutMs): array   // empty array = timeout
// export_php:method Subscription::close(): void
```
Return values are arrays like `['ok' => true, 'next_revision' => 5]` or `['ok' => false, 'error' => 'wrong_expected_version', 'message' => '...']`; the PHP adapter converts these into value objects and exceptions. Check exact directive syntax and method-parameter limits against the pinned FrankenPHP version.

---

## 8. Key links

- KurrentDB site: https://kurrentdb.kurrent.io/
- Docs: https://docs.kurrent.io
- Quickstart: https://docs.kurrent.io/getting-started/quickstart/
- Clients docs: https://docs.kurrent.io/clients/
- KurrentDB 25.0 release notes (rebrand, license change): https://kurrentdb.kurrent.io/releases/kurrentdb/25-0/
- Go client: https://github.com/kurrent-io/KurrentDB-Client-Go
- FrankenPHP extensions docs: https://frankenphp.dev/docs/extensions/
- franken-zstd-go (reference Go extension): https://pkg.go.dev/github.com/phillarmonic/franken-zstd-go
- friendsofouro HTTP client: https://github.com/FriendsOfOuro/kurrentdb-php-core
- heroyt gRPC client: https://packagist.org/packages/heroyt/eventstoredb
- amphp HTTP/2 client: https://amphp.org/http-client/
- PHP protobuf runtime: https://github.com/protocolbuffers/protobuf/tree/main/php
- Kurrent community / Discord: https://discord.gg/Phn9pmCw3t

---

## 9. Open questions for the grill session

Use this doc as the starting point for the project-refinement session. Nothing below is decided.

1. **Identity:** project/package name (must not collide with `friendsofouro/kurrentdb`), new GitHub org or solo repo?
2. **License:** MIT for our code? NOTICE/attribution obligations coming from the Apache-2.0 protos?
3. **PHP support floor:** ~~8.4 only, or also 8.3?~~ Decided 2026-11-07 (8.4
   only); superseded 2026-11-09 — build for **8.4 and 8.5**, the two supported
   PHP versions (`^8.4 || ^8.5`, CI runs both).
4. **Async model:** amphp/Revolt is async — do we also ship a blocking facade (e.g. Revolt's blocking wait) since most PHP event-sourcing code is synchronous?
5. **v0.1 scope:** stream append + read only, or subscriptions included in the first release?
6. **Adapters:** EventSauce / Ecotone adapters now, or after a stable client?
7. **Packaging:** monorepo, or separate interface/contracts package (reusable by the future FrankenPHP implementation and others)?
8. **Upstream relations:** review `heroyt/eventstoredb` and contact dbellettini (friendsofouro) before announcing — possibly revive his work rather than start fresh?
9. **Testing:** CI matrix against recent KurrentDB versions via Docker; cross-check behavior against the Go/Python clients.
10. **Definition of done for v1.0:** API parity with the Python client? Persistent subscriptions included? Docs + a runnable Docker example?
