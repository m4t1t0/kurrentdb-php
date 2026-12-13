<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\DeferredCancellation;
use Amp\Http\Client\TimeoutException;
use Kurrent\CallOptions;
use Kurrent\CatchupSubscription;
use Kurrent\CatchupSubscribable;
use Kurrent\EventData;
use Kurrent\ExpectedStreamState;
use Kurrent\Exception\DeadlineExceededException;
use Kurrent\Exception\KurrentException;
use Kurrent\Exception\ServiceUnavailableException;
use Kurrent\KurrentClientInterface;
use Kurrent\Position;
use Kurrent\PersistentAllOptions;
use Kurrent\PersistentSubscribable;
use Kurrent\PersistentSubscribableToAll;
use Kurrent\PersistentSubscriptionInfo;
use Kurrent\PersistentSubscriptionsMaintenance;
use Kurrent\PersistentSubscription;
use Kurrent\SubscriptionEndState;
use Kurrent\SubscriptionLifecycle;
use Kurrent\PersistentSubscriptionSettings;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use Kurrent\SubscribeOptions;
use Kurrent\ReadOptions;
use Kurrent\ResolvedEvent;

/**
 * The pure-PHP amphp implementation of {@see KurrentClientInterface}.
 *
 * v0.3 implemented surface: the FULL frozen core — `append`, `readAll`,
 * `reader`, `readAllEvents`, `deleteStream`, `tombstoneStream`,
 * `currentVersion`, `globalCommitPosition` — plus the v0.3 capabilities
 * {@see CatchupSubscribable} (catch-up subscriptions) and
 * {@see PersistentSubscribable} (persistent subscription groups) — and the
 * v0.4 capabilities {@see PersistentSubscribableToAll} ($all groups) and
 * {@see PersistentSubscriptionsMaintenance} (inspection/replay). No
 * {@see UnsupportedOperationException} remains on this implementation.
 *
 * gRPC over cleartext HTTP/2 (prior knowledge) via amphp/http-client 5.x —
 * semantics validated in the spike: no content-length on client-streaming
 * calls, one DATA chunk per frame + half-close, trailers carry the final
 * grpc-status, `requires-leader: true` on appends.
 *
 * The exchange primitives (HTTP clients, TLS context, gossip discovery,
 * readiness, response handling, sync()) live on {@see GrpcTransport} —
 * CODING_STANDARDS rule 5's transport split; this class is the frozen-method
 * surface + the subscription pumps.
 */
/**
 * @phpstan-import-type RecordedEventShape from \Kurrent\Amphp\StreamsProtocol
 * @phpstan-import-type ReadResponseShape from \Kurrent\Amphp\StreamsProtocol
 */
final class AmphpKurrentClient implements KurrentClientInterface, CatchupSubscribable, PersistentSubscribable, PersistentSubscribableToAll, PersistentSubscriptionsMaintenance
{
    private GrpcTransport $transport;

    /**
     * Live subscriptions created by THIS client (ADR-0011), keyed by handle
     * so the registry never pins a subscription the caller dropped —
     * abandoned pumps still get stopped by close(), which is exactly the
     * deterministic-shutdown point.
     */
    /** @var \WeakMap<AmphpCatchupSubscription|AmphpPersistentSubscription, true> */
    private \WeakMap $liveSubscriptions;

    public function __construct(#[\SensitiveParameter] string $uri)
    {
        $this->transport = new GrpcTransport(ConnectionDetails::parse($uri));
        $this->liveSubscriptions = new \WeakMap();
    }

    /**
     * Terminal, idempotent shutdown (ADR-0011): closes the transport
     * FIRST (every further exchange refuses — this also freezes the
     * registry: no subscription can register after this point), then
     * stops every live subscription this client created (each marks
     * ClientStopped, ADR-0009). NOT callable from inside a subscription's
     * consumption loop on the same fiber — from inside a loop use the
     * subscription's own stop(); a delayed fiber/task may close while
     * other fibers consume.
     *
     * stop() CANCELS the pumps' tokens, it does not await them: pumps
     * unwind on their next suspension against the dropped client and end
     * cleanly (their catch arms convert the closed/cancelled state into
     * ClientStopped + iterator end). In-flight unary calls may still
     * complete normally (transport note).
     */
    public function close(): void
    {
        if ($this->transport->isClosed()) {
            return;
        }
        $this->transport->close(); // freezes the registry (guards reject all new exchanges)
        // WeakMap iteration yields the VALUES; the handles are the KEYS.
        // Two passes: iteration can skip entries a concurrent register
        // added mid-loop, and stop() is idempotent, so pass 2 is free.
        foreach ([$this->liveSubscriptions, $this->liveSubscriptions] as $pass) {
            foreach ($pass as $handle => $unused) {
                $handle->stop(); // both concrete handle classes own stop()
            }
        }
        $this->liveSubscriptions = new \WeakMap();
    }

    /** True once {@see close()} ran (Python `is_closed` parity). */
    public function isClosed(): bool
    {
        return $this->transport->isClosed();
    }

    /**
     * The per-client `connection-name` (ADR-0011): one fresh UUIDv4 for
     * this client's lifetime, sent as a header on every call (Python
     * `ConnectionName` parity — server-side profiling).
     */
    public function connectionName(): string
    {
        return $this->transport->connectionName();
    }

    public function append(string $stream, iterable $events, int|ExpectedStreamState $expected, ?CallOptions $options = null): int
    {
        $wireEvents = [];
        $eventCount = 0;
        foreach ($events as $mixedEvent) {
            /** @var mixed $mixedEvent the frozen docblock promises EventData, but the guard is the runtime contract — callers pass arbitrary values */
            $event = $mixedEvent;
            $event instanceof EventData || throw new \InvalidArgumentException('append expects EventData items');
            $wireEvents[] = [
                'uuid' => $event->eventId,
                'data' => $event->data,
                'type' => $event->type,
                'contentType' => $event->contentType,
                'metadata' => $event->metadata,
            ];
            $eventCount++;
        }
        if ($eventCount === 0) {
            throw new \InvalidArgumentException('append requires at least one event (the wire shape has no zero-event call)');
        }

        $frames = StreamsProtocol::appendFrames($stream, self::appendMode($expected), $wireEvents);

        $commitPosition = null;
        $this->transport->sync(function () use (&$commitPosition, $stream, $frames, $options): void {
            $context = \sprintf('append to "%s"', $stream);
            $response = $this->transport->grpc(self::path('Streams', 'Append'), $frames, $options, requiresLeader: true);
            $parsed = StreamsProtocol::parseAppendResponse($this->transport->firstFrame($response, $context));

            if ($parsed['result'] === 'wrong_expected_version') {
                throw StreamsProtocol::wrongExpectedVersion(
                    $parsed['current'] ?? null,
                    $parsed['expected'] ?? null,
                    $stream,
                );
            }
            $this->transport->assertCompleted($response, $context);

            $commitPosition = $parsed['position']['commit'] ?? throw new KurrentException('AppendResp.Success carried no position');
        });

        \is_int($commitPosition) || throw new KurrentException('append finished without a commit position');

        return $commitPosition;
    }

    public function readAll(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): array
    {
        $resolved = [];
        foreach ($this->reader($stream, $readOptions ?? ReadOptions::stream(), $options) as $event) {
            $resolved[] = $event; // the reader() Generator is typed ResolvedEvent
        }

        return $resolved;
    }

    /** @return \Generator<int, ResolvedEvent, mixed, void> */
    public function reader(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): \Generator
    {
        $readOptions ??= ReadOptions::stream();
        // backwards + no revision anchors at the stream end; backwards WITH a
        // revision reads from that revision (review-caught asymmetric drop).
        // This method is a generator: nothing runs until first iteration.
        $response = $this->startRead(
            fn (): string => Protobuf::grpcFrame(StreamsProtocol::readReq(
                $stream,
                self::effectiveLimit($readOptions),
                $readOptions->backwards
                    ? ($readOptions->streamRevision === null ? 'end' : $readOptions->streamRevision)
                    : ($readOptions->streamRevision ?? 'start'),
                backwards: $readOptions->backwards,
                resolveLinks: $readOptions->resolveLinks,
            )),
            $options,
        );

        yield from $this->streamFrames($response, $readOptions->filter);
    }

    /** @return \Generator<int, ResolvedEvent, mixed, void> */
    public function readAllEvents(?ReadOptions $readOptions = null, ?CallOptions $options = null): \Generator
    {
        $readOptions ??= ReadOptions::all();
        $allPosition = $readOptions->allPosition;
        $response = $this->startRead(
            fn (): string => Protobuf::grpcFrame(StreamsProtocol::readAllReq(
                $allPosition === null
                    ? ($readOptions->backwards ? 'end' : 'start')
                    : [$allPosition->commitPosition, $allPosition->preparePosition],
                self::effectiveLimit($readOptions),
                $readOptions->backwards,
                $readOptions->filter, // SERVER-side filter — events no longer ship unfiltered
                $readOptions->resolveLinks,
            )),
            $options,
        );

        // server-side filters are applied to the LINK envelope by the server;
        // the client-side belt would double-filter resolved events — belt off
        // whenever the server filtered
        yield from $this->streamFrames($response, $readOptions->filter, belt: $readOptions->filter === null);
    }

    public function deleteStream(string $stream, int|ExpectedStreamState $expected, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($stream, $expected, $options): void {
            $context = \sprintf('delete "%s"', $stream);
            $response = $this->transport->grpc(self::path('Streams', 'Delete'), [
                Protobuf::grpcFrame(StreamsProtocol::deleteReq($stream, self::appendMode($expected))),
            ], $options, requiresLeader: true);
            $this->transport->discardBody($response, $context);
        });
    }

    public function tombstoneStream(string $stream, int|ExpectedStreamState $expected, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($stream, $expected, $options): void {
            $context = \sprintf('tombstone "%s"', $stream);
            $response = $this->transport->grpc(self::path('Streams', 'Tombstone'), [
                Protobuf::grpcFrame(StreamsProtocol::tombstoneReq($stream, self::appendMode($expected))),
            ], $options, requiresLeader: true);
            $this->transport->discardBody($response, $context);
        });
    }

    public function currentVersion(string $stream, ?CallOptions $options = null): int|ExpectedStreamState
    {
        $result = null;
        $this->transport->sync(function () use (&$result, $stream, $options): void {
            // backwards read of 1 from the end: the stream's last event (its
            // stream_revision is the current revision) or stream_not_found
            // (→ NoStream).
        $response = $this->transport->grpc(self::path('Streams', 'Read'), [
            Protobuf::grpcFrame(StreamsProtocol::readReq($stream, 1, 'end', backwards: true)),
        ], $options);
            $outcome = null;
            $found = false;
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $frame) {
                    $parsed = StreamsProtocol::parseReadResponse($frame);
                    if ($parsed['type'] === 'event') {
                        $outcome = $parsed['event']['stream_revision'] ?? 0;
                        $found = true;
                    } elseif ($parsed['type'] === 'stream_not_found') {
                        $outcome = ExpectedStreamState::NoStream;
                        $found = true;
                    }
                }
            } finally {
                $response->getBody()->close(); // no half-open streams on abandon or error
            }
            $this->transport->assertCompleted($response, \sprintf('read "%s"', $stream));
            $found || throw new KurrentException('Read gave no outcome for stream ' . $stream);

            $result = $outcome;
        });

        $result !== null || throw new KurrentException('currentVersion finished without an outcome');

        return $result;
    }

    public function globalCommitPosition(?CallOptions $options = null): int
    {
        $result = null;
        $this->transport->sync(function () use (&$result, $options): void {
            $response = $this->transport->grpc(self::path('Streams', 'Read'), [
                Protobuf::grpcFrame(StreamsProtocol::readAllReq('end', 1, backwards: true)),
            ], $options);
            $outcome = null;
            $found = false;
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $frame) {
                    $parsed = StreamsProtocol::parseReadResponse($frame);
                    if ($parsed['type'] === 'event') {
                        // the `$all` tail's commit position (ReadResp.ReadEvent
                        // field 3; RecordedEvent field 5 echoes it)
                        $outcome = (int) ($parsed['commit_position'] ?? $parsed['event']['commit_position'] ?? 0);
                        $found = true;
                    }
                }
            } finally {
                $response->getBody()->close();
            }
            $this->transport->assertCompleted($response, 'read `$all` tail');
            // an empty log has no commit positions: the next append starts at 0
            $result = $found ? $outcome : 0;
        });

        \is_int($result) || throw new KurrentException('globalCommitPosition finished without an outcome');

        return $result;
    }

    // --- read plumbing ------------------------------------------------------

    /**
     * Frozen contract: `limit = null` means unbounded — encoded on the wire
     * as the maximum uint64 count (the same "all events" convention the Go
     * client uses for its `sys.maxsize` equivalent). Any non-positive
     * explicit value is invalid input.
     */
    private static function effectiveLimit(ReadOptions $readOptions): int
    {
        return $readOptions->limit === null
            ? 0x7fffffffffffffff
            : ($readOptions->limit > 0 ? $readOptions->limit : throw new \InvalidArgumentException('limit must be positive or null (unbounded)'));
    }

    /** @param \Closure(): string $frameFactory */
    private function startRead(\Closure $frameFactory, ?CallOptions $options): \Amp\Http\Client\Response
    {
        $result = null;
        $this->transport->sync(function () use (&$result, $frameFactory, $options): void {
            $result = $this->transport->grpc(self::path('Streams', 'Read'), [$frameFactory()], $options);
        });

        \is_object($result) || throw new KurrentException('read started without a response');

        return $result;
    }

    /**
     * Consume-driven Generator: each resumption drives transport reads
     * through a fresh Revolt suspension (lazy + cancellable — nothing runs
     * until iteration). Ends by verifying the trailers' grpc-status.
     *
     * Abandonment safety: `finally` closes the response body even when the
     * consumer breaks/returns early or throws — otherwise the open HTTP/2
     * stream leaks its flow-control window (review-noted CRITICAL).
     * Mid-stream transport failures are mapped into the typed contract
     * exceptions; reader() itself never leaves a half-open transport object.
     */
    /**
     * @param bool $belt apply the filter CLIENT-side too (reader(): there is
     *        no server-side filter on single-stream reads); readAllEvents()
     *        passes belt OFF whenever it sent a SERVER-side filter — the
     *        server filtered the link envelope, and re-filtering the resolved
     *        event (streamName = the target's) would drop events the server
     *        deliberately delivered. PHP silently ignores extra positional
     *        args, which is how the original bug hid from runtime tests.
     */
    /** @param \Amp\Http\Client\Response $response
     * @return \Generator<int, ResolvedEvent, mixed, void> */
    private function streamFrames(object $response, ?ReadFilter $filter = null, bool $belt = true): \Generator
    {
        try {
            // ONE framer (Protobuf::grpcFrames — the 17 MiB cap lives there
            // and ONLY there; the round-4 hoist left this path with a
            // duplicated inline loop and no cap — round-5 gate CRITICAL).
            // Each resumption drives transport reads through a fresh Revolt
            // suspension: lazy + cancellable.
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $payload) {
                    $parsed = StreamsProtocol::parseReadResponse($payload, withLink: true);
                    if ($parsed['type'] === 'stream_not_found') {
                        // deleted/truncated-before streams read as EMPTY (the
                        // contract's truncate-before semantics; StreamNotFound
                        // is deliberately outside the frozen typed set) — the
                        // remaining frames are drained and trailers verified,
                        // yielding nothing
                        continue;
                    }
                    $resolvedEvent = ($parsed['type'] === 'event' && isset($parsed['event']))
                        ? $this->resolvedEvent($parsed['event'], $parsed['link'] ?? null) // link-only frames (unresolvable targets) are skipped
                        : null;
                    if ($resolvedEvent !== null && (!$belt || self::passesFilter($resolvedEvent, $filter))) {
                        yield $resolvedEvent;
                    }
                }
            } catch (TimeoutException $error) {
                throw new DeadlineExceededException($error->getMessage(), previous: $error);
            } catch (\Amp\Http\Client\HttpException $error) {
                throw new ServiceUnavailableException(Protobuf::sanitizeServerText($error->getMessage()), previous: $error);
            }
            $this->transport->assertCompleted($response, 'read');
        } finally {
            $response->getBody()->close();
        }
    }

    private static function passesFilter(ResolvedEvent $event, ?ReadFilter $filter): bool
    {
        if ($filter === null) {
            return true; // no hidden default filters — `$` events included
        }
        $matches = false;
        foreach ($filter->strings as $needle) {
            $hit = match ($filter->kind) {
                ReadFilterKind::StreamName => \str_starts_with($event->streamName, $needle),
                ReadFilterKind::EventTypePrefix => \str_starts_with($event->eventType, $needle),
            };
            if ($hit) {
                $matches = true;
                break;
            }
        }

        return $filter->include ? $matches : !$matches;
    }

    /**
     * @param RecordedEventShape $event
     * @param null|RecordedEventShape $linkEvent
     */
    private function resolvedEvent(array $event, null|array $linkEvent = null): ResolvedEvent
    {
        $created = $event['created_ticks'] ?? null;

        return new ResolvedEvent(
            eventId: (string) $event['event_id'],
            eventType: (string) ($event['event_type'] ?? ''),
            data: (string) $event['data'],
            metadata: $event['custom_metadata'] ?? null, // raw user metadata bytes (custom_metadata field)
            streamName: (string) $event['stream_name'],
            revision: (int) $event['stream_revision'], // proto3 unset = 0 (getters never null)
            position: new Position(
                (int) $event['commit_position'],
                (int) $event['prepare_position'],
            ),
            recordedAt: self::createdDate($created),
            contentType: $event['content_type'] ?? EventData::CONTENT_TYPE_OCTET_STREAM,
            link: $linkEvent === null ? null : $this->resolvedEvent($linkEvent), // the $> link's OWN envelope (its id is the ack target)
            retryCount: $event['retry_count'] ?? null,
        );
    }

    /**
     * Server `created` metadata: 100ns ticks **since the Unix epoch**
     * (wire-verified 2026-11-10; createdFromProto in the Go client does
     * time.Unix(0, ticks*100) — the "0001-epoch" reading was a review-finding
     * misread). The saturation guard stays: an overlong digit string would
     * squeeze (int) silently, so out-of-range values are typed rejections.
     */
    private static function createdDate(mixed $created): null|\DateTimeImmutable
    {
        if (!\is_string($created) || !\ctype_digit($created)) {
            return null;
        }
        // in-range = at most 19 digits AND lexicographically <= int64 max;
        // overlong strings are the exact case this guard exists for (they
        // must throw, not slip through the || chain)
        (\strlen($created) <= 19 && $created <= '9223372036854775807') || throw new KurrentException('server sent an out-of-range "created" timestamp');

        $totalNanos = (int) $created;

        return new \DateTimeImmutable(\sprintf('@%d.%06d', \intdiv($totalNanos, 10_000_000), \intdiv($totalNanos % 10_000_000, 10)));
    }

    // --- append / currentVersion plumbing ----------------------------------

    private static function path(string $service, string $method): string
    {
        return \sprintf('/event_store.client.streams.%s/%s', $service, $method);
    }

    /** @return string|array{0: 'revision', 1: int} */
    private static function appendMode(int|ExpectedStreamState $expected): string|array
    {
        if ($expected instanceof ExpectedStreamState) {
            return match ($expected) {
                ExpectedStreamState::Any => 'any',
                ExpectedStreamState::NoStream => 'no_stream',
                ExpectedStreamState::StreamExists => 'stream_exists',
            };
        }

        return ['revision', $expected];
    }

    // --- subscriptions (v0.3 capability) ------------------------------------

    public function createPersistentSubscription(string $stream, string $group, ?PersistentSubscriptionSettings $settings = null, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($stream, $group, $settings, $options): void {
            $context = \sprintf('create persistent subscription "%s/%s"', $stream, $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Create'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::createReq($stream, $group, $settings ?? PersistentSubscriptionSettings::default())),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function updatePersistentSubscription(string $stream, string $group, PersistentSubscriptionSettings $settings, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($stream, $group, $settings, $options): void {
            $context = \sprintf('update persistent subscription "%s/%s"', $stream, $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Update'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::updateReq($stream, $group, $settings)),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function deletePersistentSubscription(string $stream, string $group, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($stream, $group, $options): void {
            $context = \sprintf('delete persistent subscription "%s/%s"', $stream, $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Delete'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::deleteReq($stream, $group)),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    // --- persistent $all groups + maintenance (v0.4 capabilities) ------------

    public function createPersistentSubscriptionToAll(string $group, ?PersistentAllOptions $anchor = null, ?PersistentSubscriptionSettings $settings = null, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($group, $anchor, $settings, $options): void {
            $context = \sprintf('create persistent subscription "$all/%s"', $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Create'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::createAllReq($group, $anchor, $settings ?? PersistentSubscriptionSettings::default())),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function updatePersistentSubscriptionToAll(string $group, ?PersistentAllOptions $anchor, PersistentSubscriptionSettings $settings, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($group, $anchor, $settings, $options): void {
            $context = \sprintf('update persistent subscription "$all/%s"', $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Update'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::updateAllReq($group, $anchor, $settings)),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function deletePersistentSubscriptionToAll(string $group, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($group, $options): void {
            $context = \sprintf('delete persistent subscription "$all/%s"', $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Delete'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::deleteAllReq($group)),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function subscribeToPersistentToAll(string $group, ?CallOptions $options = null): PersistentSubscription
    {
        $this->transport->assertOpen(); // ADR-0011: fail at call time, not lazily on first iteration
        return $this->buildPersistentSubscription(
            Protobuf::grpcFrame(PersistentSubscriptionsProtocol::readAllReq($group)),
            'read persistent `$all` subscription',
            $options,
        );
    }

    public function replayParkedToAll(string $group, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($group, $options): void {
            $context = \sprintf('replay parked messages "$all/%s"', $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('ReplayParked'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::replayParkedAllReq($group)),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function replayParked(string $stream, string $group, ?CallOptions $options = null): void
    {
        $this->transport->sync(function () use ($stream, $group, $options): void {
            $context = \sprintf('replay parked messages "%s/%s"', $stream, $group);
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('ReplayParked'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::replayParkedReq($stream, $group)),
            ], $options);
            $this->transport->discardBody($response, $context);
        });
    }

    public function getPersistentSubscriptionInfo(string $stream, string $group, ?CallOptions $options = null): PersistentSubscriptionInfo
    {
        $info = null;
        $this->transport->sync(function () use (&$info, $stream, $group, $options): void {
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('GetInfo'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::getInfoReq($stream, $group)),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $frame) {
                    $info = PersistentSubscriptionsProtocol::parseGetInfoResponse($frame);
                }
                $this->transport->assertCompleted($response, \sprintf('persistent subscription info "%s/%s"', $stream, $group));
            } finally {
                // close on EVERY path — an error leak wedges the shared pool's
                // stream budget (review-noted)
                $response->getBody()->close();
            }
        });

        return $info ?? throw new KurrentException('persistent subscription info returned no data');
    }

    public function getPersistentSubscriptionInfoToAll(string $group, ?CallOptions $options = null): PersistentSubscriptionInfo
    {
        $info = null;
        $this->transport->sync(function () use (&$info, $group, $options): void {
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('GetInfo'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::getInfoAllReq($group)),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $frame) {
                    $info = PersistentSubscriptionsProtocol::parseGetInfoResponse($frame);
                }
                $this->transport->assertCompleted($response, \sprintf('persistent subscription info "$all/%s"', $group));
            } finally {
                $response->getBody()->close();
            }
        });

        return $info ?? throw new KurrentException('persistent subscription info returned no data');
    }

    public function listPersistentSubscriptions(?CallOptions $options = null): array
    {
        $rows = null;
        $this->transport->sync(function () use (&$rows, $options): void {
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('List'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::listReq()),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $frame) {
                    $rows = PersistentSubscriptionsProtocol::parseListResponse($frame);
                }
                $this->transport->assertCompleted($response, 'list persistent subscriptions');
            } finally {
                $response->getBody()->close();
            }
        });

        return $rows ?? [];
    }

    public function listPersistentSubscriptionsForStream(string $stream, ?CallOptions $options = null): array
    {
        $rows = null;
        $this->transport->sync(function () use (&$rows, $stream, $options): void {
            $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('List'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::listForStreamReq($stream)),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response)) as $frame) {
                    $rows = PersistentSubscriptionsProtocol::parseListResponse($frame);
                }
                $this->transport->assertCompleted($response, \sprintf('list persistent subscriptions "%s"', $stream));
            } finally {
                $response->getBody()->close();
            }
        });

        return $rows ?? [];
    }

    public function subscribeToPersistent(string $stream, string $group, ?CallOptions $options = null): PersistentSubscription
    {
        $this->transport->assertOpen(); // ADR-0011: fail at call time, not lazily on first iteration
        return $this->buildPersistentSubscription(
            Protobuf::grpcFrame(PersistentSubscriptionsProtocol::readReq($stream, $group)), // every request frame carries the 5-byte prefix
            'read persistent subscription',
            $options,
        );
    }

    /**
     * The ONE persistent-subscription assembly (stream + `$all` groups share
     * it): a dedicated connection, the bidirectional Read exchange, and the
     * teardown that EOFs the outbound before the RST.
     */
    private function buildPersistentSubscription(string $readReqFrame, string $readContext, ?CallOptions $options): PersistentSubscription
    {
        $cancellation = new DeferredCancellation();
        $token = $cancellation->getCancellation();
        $outbound = new AckOutbound($readReqFrame);
        $subscription = new AmphpPersistentSubscription($cancellation);
        $this->liveSubscriptions[$subscription] = true; // ADR-0011 registry

        $pump = function () use ($readContext, $options, $subscription, $token, $cancellation, $outbound): \Generator {
            $response = null;
            try {
                // token wins over the closed flag: an already-stopped pump
                // ends through its sanctioned CancelledException arm below
                $cancellation->isCancelled() && throw new \Amp\CancelledException();
                $response = $this->transport->grpc(PersistentSubscriptionsProtocol::path('Read'), [], $options, $token, streaming: true, outbound: $outbound, client: $this->transport->subscriptionHttpClient());
                foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response, $token)) as $payload) {
                    $parsed = PersistentSubscriptionsProtocol::parseReadResponse($payload);
                    $event = ($parsed['type'] === 'event' && isset($parsed['event']))
                        ? $this->resolvedEvent($parsed['event'], $parsed['link'] ?? null) // the link envelope rides for correct acks
                        : null;
                    if ($event !== null) {
                        yield $event;
                        continue;
                    }

                    // control frames, dispatched explicitly — the persistent
                    // ReadResp has no read sentinels (the GROUP owns
                    // redelivery/checkpoints); unknown content is tolerated
                    // for forward compatibility with newer servers
                    match ($parsed['type']) {
                        'confirmation' => $subscription->setId((string) ($parsed['subscription_id'] ?? '')),
                        'unknown' => null,
                        default => throw new KurrentException('unexpected persistent ReadResp content type'),
                    };
                }
                // any typed failure from the status mapping marks Failed
                // (first-wins); a SUCCESSFUL assert means the server ended it
                try {
                    $this->transport->assertCompleted($response, $readContext);
                } catch (\Kurrent\Exception\KurrentException $error) {
                    $subscription->markEnded(SubscriptionEndState::Failed);
                    throw $error;
                }
                $subscription->markEnded(SubscriptionEndState::ServerEnded);
                throw new KurrentException('persistent subscription ended unexpectedly (the server closed the read stream)');
            } catch (\Amp\CancelledException $error) {
                // stop() is the ONLY sanctioned terminator; a cancellation
                // from any other source is a transport failure, not a clean end
                if (!$cancellation->isCancelled()) {
                    $subscription->markEnded(SubscriptionEndState::Failed);
                    throw new ServiceUnavailableException('persistent subscription read was cancelled unexpectedly', previous: $error);
                }
                $subscription->markEnded(SubscriptionEndState::ClientStopped);
            } catch (TimeoutException $error) {
                $subscription->markEnded(SubscriptionEndState::Failed);
                throw new DeadlineExceededException($error->getMessage(), previous: $error);
            } catch (\Amp\Http\Client\HttpException $error) {
                $subscription->markEnded(SubscriptionEndState::Failed);
                throw new ServiceUnavailableException(Protobuf::sanitizeServerText($error->getMessage()), previous: $error);
            } catch (\Throwable $error) {
                // client close() during a pump suspension (straggler
                // re-entry) surfaces as any of several throws — the
                // sanctioned outcome is always the clean ClientStopped
                // iterator end (ADR-0011), never a raw throw at the consumer
                if ($cancellation->isCancelled() || $this->transport->isClosed()) {
                    $subscription->markEnded(SubscriptionEndState::ClientStopped);
                    return;
                }
                throw $error;
            } finally {
                if ($response !== null) {
                    $response->getBody()->close();
                }
                // EOF the outbound (half-close), then let the body writer
                // finish BEFORE the RST: cancelling in the same tick leaves
                // the writer's trailing END_STREAM arriving after the RST —
                // a protocol violation the server answers with a GOAWAY
                $outbound->close();
                \Amp\delay(0); // one event-loop tick for the writer's EOF
                $cancellation->cancel();
            }
        };

        $subscription->setPump($pump, $outbound);

        return $subscription;
    }


    public function subscribeToStream(string $stream, ?SubscribeOptions $subscribeOptions = null, ?CallOptions $options = null): CatchupSubscription
    {
        $this->transport->assertOpen(); // ADR-0011: fail at call time, not lazily on first iteration
        $subscribeOptions ??= SubscribeOptions::stream();
        // axis guard: subscribeToStream ignores allPosition BY DESIGN, so an
        // options object built for `subscribeToAll` silently replaying the
        // stream from its start (instead of the caller's $all checkpoint)
        // must be a loud caller bug, not silent data duplication
        ($subscribeOptions->allPosition === null) || throw new \InvalidArgumentException(
            'SubscribeOptions::all() given to subscribeToStream — use SubscribeOptions::stream() for single-stream subscriptions',
        );
        $from = $subscribeOptions->fromEnd
            ? 'end'
            : ($subscribeOptions->streamRevision ?? 'start');

        return $this->buildSubscription(
            fn (null|int|array $resume): string => StreamsProtocol::readReq(
                $stream,
                0, // count is unused in subscription mode (count_option carries SubscriptionOptions)
                $resume === null ? $from : (\is_int($resume) ? $resume : throw new \LogicException('stream subscriptions never resume from a position')), // a fell-behind resume RE-anchors at the checkpoint revision (null = original anchor)
                backwards: false, // catch-up subscriptions are forwards-only
                resolveLinks: $subscribeOptions->resolveLinks,
                subscription: true,
            ),
            $subscribeOptions->filter,
            $options,
            clientSideBelt: true,
        );
    }

    public function subscribeToAll(?SubscribeOptions $subscribeOptions = null, ?CallOptions $options = null): CatchupSubscription
    {
        $this->transport->assertOpen(); // ADR-0011: fail at call time, not lazily on first iteration
        $subscribeOptions ??= SubscribeOptions::all();
        // axis guard: subscribeToAll ignores streamRevision BY DESIGN — a
        // stream-subscription options object here would replay the ENTIRE log
        // from its start instead of the caller's stored revision
        ($subscribeOptions->streamRevision === null) || throw new \InvalidArgumentException(
            'SubscribeOptions::stream() given to subscribeToAll — use SubscribeOptions::all() for `$all` subscriptions',
        );
        $allPosition = $subscribeOptions->allPosition;
        $from = $subscribeOptions->fromEnd
            ? 'end'
            : ($allPosition === null ? 'start' : [$allPosition->commitPosition, $allPosition->preparePosition]);

        return $this->buildSubscription(
            fn (null|int|array $resume): string => StreamsProtocol::readAllReq(
                $resume === null ? $from : (\is_array($resume) ? [\is_int($resume[0] ?? null) ? $resume[0] : 0, \is_int($resume[1] ?? null) ? $resume[1] : 0] : throw new \LogicException('$all subscriptions never resume from a revision')), // a fell-behind resume RE-anchors at the checkpoint position
                0, // count is unused in subscription mode
                backwards: false, // catch-up subscriptions are forwards-only
                filter: $subscribeOptions->filter,
                resolveLinks: $subscribeOptions->resolveLinks,
                subscription: true,
            ),
            $subscribeOptions->filter,
            $options,
            clientSideBelt: false,
            allAxis: true,
        );
    }

    /**
     * The fell-behind resume anchors for one sentinel frame.
     *
     * Priority: the sentinel's OWN checkpoint fields (axis-gated —
     * stream_revision is honored only on the stream axis, position only on
     * `$all`; a mismatched field is ignored, never forwarded to the wrong
     * factory type), then the last delivered event on the SAME axis.
     * Both values null = no anchor: the caller keeps its previous resume
     * anchor (initially the subscription's original anchor).
     *
     * @return FellBehindResume|null null = keep the previous resume anchor
     */
    /** @param ReadResponseShape $parsed */
    private static function fellBehindResume(array $parsed, ?int $lastStreamRevision, ?Position $lastPosition, bool $allAxis): null|FellBehindResume
    {
        // presence, not truthiness: proto3 omits zero scalars, so a LEGIT
        // anchor of revision 0 / position 0 arrives as present-with-zero —
        // isset() would hide it and fall back to last-delivered (duplicates)
        if (!$allAxis && \array_key_exists('stream_revision', $parsed)) {
            return new FellBehindResume((int) $parsed['stream_revision'], null);
        }
        if ($allAxis && \array_key_exists('position', $parsed)) {
            return new FellBehindResume(null, new Position((int) $parsed['position']['commit'], (int) $parsed['position']['prepare']));
        }
        if ($allAxis && $lastPosition !== null) {
            return new FellBehindResume(null, $lastPosition);
        }
        if (!$allAxis && $lastStreamRevision !== null) {
            return new FellBehindResume($lastStreamRevision, null);
        }

        return null;
    }

    /**
     * Assembles the subscription: the request fires on first iteration
     * (generator semantics — building the handle starts nothing). The server
     * confirms with a SubscriptionConfirmation (its id lands on the handle),
     * replays history, then pushes live events indefinitely. Sentinel frames
     * (caught-up/fell-behind/checkpoints) are transport-handled and not
     * yielded. `stop()` cancels the pending read — the generator finishes
     * cleanly and the transport closes in `finally`.
     */
    /** @param \Closure(null|int|array<mixed>): string $requestFactory
     *        null = the subscription's ORIGINAL anchor (no resume); each axis
     *        narrows the parameter itself (stream: int, $all: [commit, prepare])
     */
    private function buildSubscription(\Closure $requestFactory, null|ReadFilter $filter, ?CallOptions $options, bool $clientSideBelt, bool $allAxis = false): CatchupSubscription
    {
        $cancellation = new DeferredCancellation();
        $token = $cancellation->getCancellation();
        $subscription = new AmphpCatchupSubscription($cancellation);
        $this->liveSubscriptions[$subscription] = true; // ADR-0011 registry

        $pump = function () use ($requestFactory, $filter, $options, $subscription, $token, $cancellation, $clientSideBelt, $allAxis): \Generator {
            // fell-behind resume state: null = the initial anchor; after a
            // fell-behind the read RE-ANCHORS at the checkpoint (sentinel-
            // carried, or the last delivered event). The re-anchor budget
            // bounds a hostile server that keeps a subscription falling
            // behind (an unbounded re-request loop would be a client DoS).
            $resume = null; // null = the subscription's original anchor
            $reanchors = 0;
            $lastStreamRevision = null;
            $lastPosition = null;

            while (true) { // one iteration per exchange — a fell-behind starts the next
                $response = null;
                try {
                    // per-axis resume: the $all factory takes [commit, prepare],
                    // the stream factory takes a revision (null = original anchor)
                    $frame = Protobuf::grpcFrame($allAxis
                        ? $requestFactory($resume?->allPositionPair())
                        : $requestFactory($resume?->streamRevision));
                    // token wins over the closed flag: an already-stopped pump
                // (close() swept it) ends through its CancelledException arm
                $cancellation->isCancelled() && throw new \Amp\CancelledException();
                $response = $this->transport->grpc(self::path('Streams', 'Read'), [$frame], $options, $token, streaming: true);
                    foreach (Protobuf::grpcFrames($this->transport->bodyChunks($response, $token)) as $payload) {
                        $parsed = StreamsProtocol::parseReadResponse($payload, withLink: true);
                        $event = ($parsed['type'] === 'event' && isset($parsed['event']))
                            ? $this->resolvedEvent($parsed['event'], $parsed['link'] ?? null)
                            : null;
                        // the belt applies ONLY where it is the primary filter —
                        // on server-side-filtered $all subscriptions re-filtering
                        // resolved links (streamName = the TARGET's) could drop
                        // events the server deliberately delivered
                        if ($event !== null && (!$clientSideBelt || self::passesFilter($event, $filter))) {
                            yield $event;
                            $lastStreamRevision = $event->revision;
                            $lastPosition = $event->position;
                            continue;
                        }

                        // control frames, dispatched explicitly — sentinels are
                        // transport-handled; known-but-unexpected content is a
                        // typed failure; truly unknown content is tolerated for
                        // forward compatibility with newer server content oneofs
                        match ($parsed['type']) {
                            'confirmation' => $subscription->setId((string) ($parsed['subscription_id'] ?? '')),
                            'checkpoint' => $lastPosition = new Position((int) ($parsed['commit_position'] ?? 0), (int) ($parsed['prepare_position'] ?? 0)),
                            'caught_up' => null,
                            // the fell_behind arm has no side effect HERE —
                            // the resume anchors are picked up by the
                            // dedicated block right after this match (the
                            // sentinel's own fields first, the last-delivered
                            // position as fallback)
                            'fell_behind' => null,
                            'stream_not_found' => throw new KurrentException('subscription target stream not found'),
                            'unknown' => null,
                            default => throw new KurrentException('unexpected ReadResp content type'),
                        };

                        // a fell-behind sentinel carries the RESUME checkpoint —
                        // prefer it, fall back to the last delivered event; the
                        // re-anchor budget turns a hostile endless fell-behind
                        // loop into a typed failure instead of a client DoS
                        if ($parsed['type'] === 'fell_behind') {
                            $resume = self::fellBehindResume($parsed, $lastStreamRevision, $lastPosition, $allAxis) ?? $resume;
                            // no new anchor: keep the previous resume anchor
                            // (initially the subscription's original anchor)
                            $reanchors >= 10 && throw new KurrentException(
                                'subscription fell behind too many times (10 re-anchors) — the server cannot keep up',
                            );
                            $reanchors++;
                            \Amp\delay(0.1); // back off before the re-anchor exchange
                            continue 2; // abandon this exchange — the while restarts the read
                        }
                    }

                    // any typed failure from the status mapping marks Failed
                    // (first-wins); a SUCCESSFUL assert (grpc-status 0) means
                    // the server ended the exchange itself
                    try {
                        $this->transport->assertCompleted($response, 'read subscription');
                    } catch (\Kurrent\Exception\KurrentException $error) {
                        $subscription->markEnded(SubscriptionEndState::Failed);
                        throw $error;
                    }
                    // Reaching this line means the server ENDED the stream itself
                    // (grpc-status 0 + body EOF) — the contract says the iterator
                    // never ends on its own, so this is a failure, not a finish
                    $subscription->markEnded(SubscriptionEndState::ServerEnded);
                    throw new KurrentException('subscription ended unexpectedly (the server closed the read stream)');
                } catch (\Amp\CancelledException $error) {
                    // stop() is the ONLY sanctioned terminator; a cancellation
                    // from any other source is a transport failure, not a clean end
                    if (!$cancellation->isCancelled()) {
                        $subscription->markEnded(SubscriptionEndState::Failed);
                        throw new ServiceUnavailableException('subscription read was cancelled unexpectedly', previous: $error);
                    }
                    // abandonment (the handle's destructor cancelled the same
                    // token) ends the same way stop() does — mark it so the
                    // lifecycle promise ("always set after completion") holds
                    $subscription->markEnded(SubscriptionEndState::ClientStopped);
                    return;
                } catch (TimeoutException $error) {
                    // the liveness deadline (inactivityTimeoutSec) trips
                    // amphp's own per-stream watcher — the typed deadline
                    // failure is the knob's contract
                    $subscription->markEnded(SubscriptionEndState::Failed);
                    throw new DeadlineExceededException($error->getMessage(), previous: $error);
                } catch (\Amp\Http\Client\HttpException $error) {
                    $subscription->markEnded(SubscriptionEndState::Failed);
                    throw new ServiceUnavailableException(Protobuf::sanitizeServerText($error->getMessage()), previous: $error);
                } catch (\Throwable $error) {
                    // client close() during a pump suspension (re-anchor
                    // delay, straggler re-entry) surfaces as any of several
                    // throws — the sanctioned outcome is always the clean
                    // ClientStopped iterator end (ADR-0011), never a raw
                    // throw at the consumer
                    if ($cancellation->isCancelled() || $this->transport->isClosed()) {
                        $subscription->markEnded(SubscriptionEndState::ClientStopped);
                        return;
                    }
                    throw $error;
                } finally {
                    if ($response !== null) {
                        $response->getBody()->close();
                    }
                }
            }
        };

        $subscription->setPump($pump);

        return $subscription;
    }
}
