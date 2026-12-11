# KurrentDB PHP Client

The language of the KurrentDB PHP Client project: a pure-PHP gRPC client
for the KurrentDB event-native database.

## Language

### Server & protocol

**KurrentDB**:
The event-native database this project builds a client for; the renamed EventStoreDB (v25.0 was the first release under the new name).
_Avoid_: EventStore (ambiguous with the company), EDB

**EventStoreDB**:
The former name of KurrentDB. Use only when referring to historical versions (≤ 23.10) or identified third-party artifacts.
_Avoid_: using it for current server versions

**Kurrent**:
The company (Event Store Ltd. rebranded). Its official GitHub presence is `kurrent-io`.

**Stream**:
A named, append-only sequence of immutable events (e.g. `orders-42`).

**`$all`**:
The virtual stream containing every event in the database, in global order.
_Avoid_: global stream, all-events stream (in prose links to it, the literal `$all` is unambiguous)

**Event data**:
The opaque byte payload of an event, JSON when the content type is `application/json`. In PHP, `string`; callers may use a JSON helper.
_Avoid_: body, payload object

**Metadata**:
The structured (non-payload) attributes attached to an event.

**Revision**:
The zero-based position of an event within its stream.
_Avoid_: version (reserved for PHP class/vendor versions)

**Commit position / Prepare position**:
Positions within `$all`; used for global ordering and filters.

**Expected state**:
The optimistic-concurrency precondition of an append: `any`, `no_stream`, `stream_exists`, or an exact revision.
_Avoid_: expected version (KurrentDB's Go/Python clients treat revision and state separately), unless quoting their API

### Subscription types

**Catch-up subscription**:
A client-driven subscription that starts from a position and streams events from there to the head, then follows live events.
_Avoid_: volatile subscription

**Persistent subscription**:
A server-managed, competing-consumer group of subscribers created on the server with explicit ack/nack handling.

**Sentinel**:
A control frame the server interleaves in a subscription's `ReadResp.content` oneof: `confirmation` (2), `checkpoint` (3), `caught_up` (8), `fell_behind` (9). Handled by the transport and NOT yielded — callers see only real events.
_Avoid_: "marker event" (it is not an event)

**Checkpoint**:
A sentinel carrying the subscription's resume position (`commit_position`/`prepare_position`) on filtered `$all` subscriptions. Sentinels stay transport-internal (never yielded); a fell-behind re-anchors the read at the last checkpoint and replays the skipped range.
_Avoid_: "latest position" without the inclusive/exclusive qualifier (anchors are INCLUSIVE)

**Client lifecycle** (ADR-0011):
`close()` on the concrete amphp client — terminal and idempotent: stops
every live subscription (each marks ClientStopped) via a WeakMap registry,
then the transport; every later call refuses with 'the client is closed'.
NOT callable from inside a subscription loop on the same fiber — use the
subscription's own `stop()` there.
_Avoid_: promising `close()` on the frozen interface (concrete-class
surface until a second implementation justifies a `Closable` capability)

**Connection name** (ADR-0011):
One fresh UUIDv4 per client (`connectionName()`), sent as the
`connection-name` header on EVERY call — Python `ConnectionName` parity
(server-side profiling); constant for the client's lifetime, never per-call.

**End state**:
Why a subscription iterator ended — `SubscriptionLifecycle.endState()`
(ClientStopped / ServerEnded / Failed, null while running, first-wins).
The post-mortem after a clean stop or a caught failure.
_Avoid_: inferring the reason from exception types alone

**Liveness deadline**:
`CallOptions::inactivityTimeoutSec` — the max seconds without inbound DATA
on a live subscription before the exchange fails typed. Covers the
post-handshake exchange (amphp limit: the pre-SETTINGS handshake is not
watchable); quiet streams WILL trip it (server PINGs don't reset the
watcher).
_Avoid_: calling it a timeout on the subscription (stop() is the only
sanctioned end)

**Fell-behind**:
The sentinel the server sends when a subscription drops back into catchup mode (the client was too slow and events were dropped) — carries its own resume checkpoint (stream revision or `$all` position). The client resumes from it so no events are silently lost.
_Avoid_: "server error" (it is a liveness signal, not a failure)

**Subscription id**:
The server-assigned UUID string a catch-up subscription receives in its `SubscriptionConfirmation`; empty until confirmed. The contract handle's `id()`.
_Avoid_: connection id, correlation id

### v0.3 capability vocabulary

**Gossip discovery**:
The v0.3 cluster bootstrap: each `kurrentdb://` seed's gossip service is
probed (`ClusterInfo`), the alive members are ranked per `nodePreference`,
and the client binds to the first candidate that passes a bounded health
check (advertised addresses can be unreachable — loopback in containers).
_Avoid_: "DNS discovery" (`+discover://` DNS seeds are a later capability)

**Node preference**:
The connection string's `nodePreference` (`leader` default | `follower` |
`random` | `readonlyreplica`) — which cluster members qualify as candidates
and in what order. Read-only states qualify only for `readonlyreplica`.
_Avoid_: reading it as a per-call routing knob (it is a connect-time choice)

**Authority**:
The `host:port` (IPv6 re-bracketed) a gRPC request targets — gossip-discovered
and health-verified, or the first seed when discovery is off. Resolved AFTER
readiness so discovery can bind it. Credentials flow to seeds always and to
discovered authorities only over TLS (ADR-0010).
_Avoid_: "endpoint URL" (the scheme lives separately in the client)

**Client-side belt**:
The client's re-application of a filter on delivered events — the PRIMARY
filter for single-stream reads/subscriptions (the server filters nothing),
but deliberately OFF for server-side-filtered `$all` reads/subscriptions
(the server filtered on the LINK envelope; re-filtering resolved events
could drop delivered ones).
_Avoid_: applying it "for safety" where the server already filtered

**Seed**:
A connection-string target used to bootstrap discovery (comma-separated);
the first seed is the fallback authority when gossip is unavailable.
_Avoid_: "the node" (a seed is a starting point, not necessarily the bound node)

**CatchupSubscribable**:
The post-freeze capability interface (ADR-0004): `subscribeToStream` + `subscribeToAll`, returning a `CatchupSubscription`. Implementations MAY implement it; contract tests skip implementations that don't.
_Avoid_: adding these methods to the frozen `KurrentClientInterface`

**CatchupSubscription**:
The live handle: an `IteratorAggregate` yielding `ResolvedEvent`s (historical replay, then live) that never ends on its own — `stop()` is the terminator. Single-use: a second `getIterator()` throws (re-iterating would silently double-deliver every event).

**TLS posture**:
`Tls=true` is verified-by-default TLS (SNI = target host); `TlsVerifyCert=false` is the explicit opt-out for untrusted dev servers (no CA file allowed alongside); `TlsCaFile` pins a CA bundle for private PKIs (must exist at parse — fail fast). The harness's auth server uses the committed test PKI (tests/tls/).
_Avoid_: "insecure mode" for TlsVerifyCert=false (it disables VERIFICATION only, not TLS)

**PersistentSubscribable**:
The post-freeze capability interface for server-managed groups:
create/update/delete a group on a stream, and `subscribeToPersistent` for a
consumer. v0.3 is STREAM-based groups only (`$all` groups are a later
addition).
_Avoid_: calling the group a "subscription" (the subscription is the
consumer's connection to the group)

**Persistent group**:
A server-managed competing-consumer group: it owns checkpoints, redelivery
and consumer distribution. Created with settings that MUST ride in full
(sparse settings arrive as proto3 zeros and the server rejects them);
default anchor is the END of the stream.
_Avoid_: "checkpoint file" (state is server-internal)

**Ack / Nack**:
The consumer's explicit delivery decision on a persistent subscription —
frames flowing UPSTREAM on the read exchange. `ack` moves the group past the
event; `nack` redelivers per `NackAction` (Park / Retry / Skip / Stop). An
unacked event comes back after the group's message timeout.
_Avoid_: treating delivery as acknowledged (at-least-once delivery: an
unacked event IS redelivered)

**$all persistent group**:
A persistent group anchored on the GLOBAL log (position/start/end — the
anchor is INCLUSIVE) with an optional server-side filter axis. Lives on
`PersistentSubscribableToAll` (the stream-based `PersistentSubscribable`
stays unchanged).
_Avoid_: "stream group with an empty stream name" (it is its own axis)

**Parked message**:
An event the group gave up on (max retries reached, or nacked Park); it
stays server-side until replayed (`replayParked`/`replayParkedToAll` — the
maintenance capability).

**SubscribeOptions**:
The catch-up anchor value object: `SubscribeOptions::stream($revision, ...)` / `::all($position, ...)`, `fromEnd` (live-only), `resolveLinks`, `filter`. THE WIRE NAME COLLIDES: the proto's `ReadReq.Options.SubscriptionOptions` is a DIFFERENT thing (the count_option oneof member that switches the read into subscription mode).
_Avoid_: "SubscriptionOptions" for the contract VO; "subscribe options" ambiguity between the two

### Client API (decided 2026-11-07 grill session)

**Truncate-before delete**:
deleteStream's server semantics: the stream's events become unread (reads report not-found) while the revision pointer persists — the next append continues from the pre-delete revision. Contrast with tombstone, which ends the stream permanently.
_Avoid_: "the stream is gone" (it isn't)

**Tombstone**:
A permanent, unrecoverable stream end marked by a `$streamDeleted` event; appends to it surface StreamDeletedException.
_Avoid_: delete (different semantics)

**Global commit position**:
The `$all` log tail's commit position — **inclusive** (the last event's own position); resuming FROM it re-delivers that event (anchors are inclusive — see the Checkpoint entry).
_Avoid_: "latest position" without the inclusive/exclusive qualifier

**Server-side filter**:
A `$all`-read `FilterOptions` expression that **INCLUDES the matching events** (wire-verified) — the contract's exclude direction is expressed as a negative-lookahead regex.
_Avoid_: assuming "filter = exclude" (that's the Python client's default layer)

**`$>`-pairing**:
On a resolveLinks read, one envelope carries the resolved target (eventId/data) plus the `$>` link event's own envelope on `->link` — the link's id is the persistent-subscription ack target.
_Avoid_: "link event" without saying which half

**ExpectedStreamState**:
The append precondition enum: `any`, `no_stream`, `stream_exists`, or an exact revision. Same three shared constant values prooph uses for the same server.
_Avoid_: expected version, expectedVersion

**Position**:
The global `$all` position value object carrying commit position and prepare position as a pair.
_Avoid_: logPosition, global position (in prose)

**EventData**:
The write-side value object: event ID, event type, opaque data bytes, optional metadata bytes. Schema-free by design; a `json()` named constructor covers the convenient case.
_Avoid_: Event, message

**ResolvedEvent**:
The read-side event envelope: identity, type, data, metadata, stream, revision, position, created timestamp, and whether it was a link resolution.

**Capability interface**:
An optional, additional interface a client may implement (subscriptions, stream management). Added after the core freeze; the frozen core never changes to accommodate one.
_Avoid_: module, extension interface

**Contract test suite**:
The implementation-agnostic acceptance suite defined against `KurrentClientInterface` (`tests/contracts/`), parameterized so every client implementation must pass the same tests unchanged.
_Avoid_: dummy project, unit tests (for integration acceptance runs)

**CallOptions**:
The readonly per-call value object (timeout today, future per-call metadata) carried as the nullable last parameter of every frozen interface method. Auth never rides on it — that is connection-level.
_Avoid_: per-call credentials, method kwargs

**KurrentException**:
The catch-all base exception for gRPC outcomes not covered by the frozen typed subset; mirrors the Python reference's `UnknownError` fallback.
_Avoid_: RuntimeException (general PHP one)

### Project artifacts (decided 2026-11-07 grill session)

**KurrentClientInterface**:
The shared async PHP interface both implementations implement; lives in the contracts package.

**Contracts package**:
Composer package `<gh-handle>/kurrentdb-contracts` — interface, value objects, typed exceptions only, no implementation.

**Client package**:
Composer package `<gh-handle>/kurrentdb-client` — the amphp implementation, depends on the contracts package.

**AmphpKurrentClient**:
Implementation A: pure-PHP gRPC client on amphp's async HTTP/2 client with protoc-generated stubs. This is where the gRPC wire protocol is implemented (the learning).

**FrankenPhpKurrentClient**:
Implementation B (deferred): a FrankenPHP Go extension wrapping the official Go client, behind the same interface — a raw-speed variant.
