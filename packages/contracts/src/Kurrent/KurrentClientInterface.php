<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * The frozen, implementation-agnostic contract for a KurrentDB client.
 *
 * Vocabulary follows KurrentDB itself (expected state, stream revisions as
 * plain ints, `$all` positions as a commit/prepare pair, opaque byte payloads,
 * lazy reads). Implementations exist per transport; the amphp implementation
 * may ship a subset of the surface and throw
 * {@see Exception\UnsupportedOperationException} for the rest (documented in
 * the release notes).
 *
 * Nothing here covers subscriptions or stream-metadata management: those live
 * on separate capability interfaces added after this freeze.
 */
interface KurrentClientInterface
{
    /**
     * Append events atomically (all-or-none).
     *
     * @param string $stream stream name
     * @param iterable<EventData> $events events in append order (same call retries
     *        are idempotent: event ids are client-assigned and deduplicated by the server)
     * @param int|ExpectedStreamState $expected optimistic-concurrency precondition
     * @param CallOptions|null $options per-call knobs (timeout, liveness deadline)
     * @return int the `$all` **commit position** of the last appended event —
     *         poll downstream processors until they reach it
     * @throws Exception\WrongExpectedVersionException mismatch of expected state
     * @throws Exception\KurrentException on any other failure
     */
    public function append(string $stream, iterable $events, int|ExpectedStreamState $expected, ?CallOptions $options = null): int;

    /**
     * Eager read of one stream (materialized; aggregate-reload idiom).
     *
     * @param string $stream stream name
     * @param ReadOptions|null $readOptions `ReadOptions::stream($revision, ...)`:
     *        null revision = start of stream (forwards) / **stream end**
     *        (backwards, a null position reads the latest, not the
     *        beginning); `limit = null` = unbounded. NOTE: eager reads
     *        materialize every matching event — bound production logs via
     *        `limit`.
     *        No default filter: `$`-prefixed/system events pass through
     *        unless `readOptions->filter` is set (deliberate deviation
     *        from the Python client — see ADR-0005). Single-stream reads
     *        apply the filter CLIENT-side (the wire filter axis is a
     *        `$all` feature).
     * @param CallOptions|null $options per-call knobs (timeout, liveness deadline)
     * @return list<ResolvedEvent> in read direction order
     * @throws Exception\KurrentException
     */
    public function readAll(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): array;

    /**
     * Lazy (server-streaming) read of one stream.
     *
     * The generator yields {@see ResolvedEvent}s one at a time as they arrive
     * and can be cancelled mid-iteration (destroy it or return early). After
     * complete draining, iteration ends normally and grpc-status has been
     * verified.
     *
     * When `resolveLinks` is set, projected events arrive as a PAIRED
     * envelope: `$eventId`/`$data` describe the resolved target, and the
     * `$>` link event rides on `->link` (its own id is the persistent-
     * subscription ack target).
     *
     * @param string $stream stream name
     * @param ReadOptions|null $readOptions `ReadOptions::stream($revision, ...)`:
     *        null revision = start of stream (forwards) / stream end
     *        (backwards — `readAll()` documents the full anchor rules)
     * @param CallOptions|null $options per-call knobs (timeout, liveness deadline)
     * @return \Generator<int, ResolvedEvent, mixed, void>
     * @throws Exception\KurrentException
     */
    public function reader(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): \Generator;

    /**
     * Lazy (server-streaming) read of `$all`, optionally filtered.
     *
     * Pairing semantics per {@see reader()}.
     *
     * @param ReadOptions|null $readOptions `ReadOptions::all($position, ...)`:
     *        null position = start of the log (forwards) / log end (backwards)
     * @param CallOptions|null $options per-call knobs (timeout, liveness deadline)
     * @return \Generator<int, ResolvedEvent, mixed, void>
     */
    public function readAllEvents(?ReadOptions $readOptions = null, ?CallOptions $options = null): \Generator;

    /**
     * Delete a stream: sets its truncate-before so reads report "not found"
     * (the stream continues at the same revision when written again).
     *
     * **Trap (documented deliberately):** after a delete, `currentVersion()`
     * — which probes EVENTS — reports `NoStream` even though the revision
     * pointer persists server-side. The aggregate-reload idiom
     * `append($s, $e, currentVersion($s))` will therefore fail with
     * WrongExpectedVersionException on any deleted stream; pin the expected
     * revision explicitly (or use `Any`).
     *
     * @throws Exception\WrongExpectedVersionException mismatch of expected state
     * @throws Exception\StreamDeletedException tombstoned stream
     */
    public function deleteStream(string $stream, int|ExpectedStreamState $expected, ?CallOptions $options = null): void;

    /**
     * Tombstone a stream permanently: writes a `$streamDeleted` event; the
     * stream cannot be recreated or written again.
     *
     * @throws Exception\WrongExpectedVersionException
     * @throws Exception\StreamDeletedException already tombstoned
     */
    public function tombstoneStream(string $stream, int|ExpectedStreamState $expected, ?CallOptions $options = null): void;

    /**
     * The optimistic-concurrency precondition of the stream's next append:
     * the zero-based revision of its last event, or
     * {@see ExpectedStreamState::NoStream} when the stream does not exist —
     * **including streams whose events were all removed by deleteStream**
     * (this method probes events; the server-side revision pointer is only
     * observable via appends — see the trap note on {@see deleteStream}).
     *
     * @return int|ExpectedStreamState
     */
    public function currentVersion(string $stream, ?CallOptions $options = null): int|ExpectedStreamState;

    /**
     * The current `$all` commit position (checkpoint bootstrap for
     * subscriptions).
     *
     * **Inclusive**: this is the last event's own commit position — resuming
     * a subscription FROM it re-delivers that event. Return value 0 on an
     * empty log is indistinguishable from a genuine commit position 0 (the
     * log's first event); disambiguate with `readAllEvents` when it matters.
     */
    public function globalCommitPosition(?CallOptions $options = null): int;
}
