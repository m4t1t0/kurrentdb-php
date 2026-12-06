<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Interceptor\RemoveRequestHeader;
use Amp\DeferredCancellation;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use Amp\Http\Client\TimeoutException;
use Kurrent\CallOptions;
use Kurrent\CatchupSubscription;
use Kurrent\CatchupSubscribable;
use Kurrent\EventData;
use Kurrent\ExpectedStreamState;
use Kurrent\Exception\AccessDeniedException;
use Kurrent\Exception\DeadlineExceededException;
use Kurrent\Exception\KurrentException;
use Kurrent\Exception\NotLeaderException;
use Kurrent\Exception\ServiceUnavailableException;
use Kurrent\Exception\StreamDeletedException;
use Kurrent\Exception\UnsupportedOperationException;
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
 */
final class AmphpKurrentClient implements KurrentClientInterface, CatchupSubscribable, PersistentSubscribable, \Kurrent\PersistentSubscribableToAll, \Kurrent\PersistentSubscriptionsMaintenance
{
    private ?HttpClient $client = null;
    private bool $serverReady = false;
    private null|string $authority = null; // resolved by gossip discovery; null = the connection string's first seed
    private bool $discovering = false; // re-entrancy guard: discovery probes grpcAt, which would ensureServerReady() -> discover() -> ...
    private null|\Amp\Future $discoveryDone = null; // concurrent coroutines await the in-flight discovery instead of racing it

    private ConnectionDetails $connection;

    public function __construct(#[\SensitiveParameter] string $uri)
    {
        $this->connection = ConnectionDetails::parse($uri);
    }

    public function append(string $stream, iterable $events, int|ExpectedStreamState $expected, ?CallOptions $options = null): int
    {
        $wireEvents = [];
        $eventCount = 0;
        foreach ($events as $event) {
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
        $this->sync(function () use (&$commitPosition, $stream, $frames, $options): void {
            $context = \sprintf('append to "%s"', $stream);
            $response = $this->grpc(self::path('Streams', 'Append'), $frames, $options, requiresLeader: true);
            $parsed = StreamsProtocol::parseAppendResponse($this->firstFrame($response, $context));

            if ($parsed['result'] === 'wrong_expected_version') {
                throw StreamsProtocol::wrongExpectedVersion(
                    $parsed['current'] ?? null,
                    $parsed['expected'] ?? null,
                    $stream,
                );
            }
            $this->assertCompleted($response, $context);

            $parsed['position']['commit'] ?? throw new KurrentException('AppendResp.Success carried no position');
            \is_int($commit = $parsed['position']['commit']) || throw new KurrentException('AppendResp position commit missing');
            $commitPosition = $commit;
        });

        \is_int($commitPosition) || throw new KurrentException('append finished without a commit position');

        return $commitPosition;
    }

    public function readAll(string $stream, ?ReadOptions $readOptions = null, ?CallOptions $options = null): array
    {
        $resolved = [];
        foreach ($this->reader($stream, $readOptions ?? ReadOptions::stream(), $options) as $event) {
            \assert($event instanceof ResolvedEvent);
            $resolved[] = $event;
        }

        return $resolved;
    }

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

        return yield from $this->streamFrames($response, $readOptions->filter);
    }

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
        return yield from $this->streamFrames($response, $readOptions->filter, $readOptions->filter === null);
    }

    public function deleteStream(string $stream, int|ExpectedStreamState $expected, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($stream, $expected, $options): void {
            $context = \sprintf('delete "%s"', $stream);
            $response = $this->grpc(self::path('Streams', 'Delete'), [
                Protobuf::grpcFrame(StreamsProtocol::deleteReq($stream, self::appendMode($expected))),
            ], $options, requiresLeader: true);
            $this->discardBody($response, $context);
        });
    }

    public function tombstoneStream(string $stream, int|ExpectedStreamState $expected, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($stream, $expected, $options): void {
            $context = \sprintf('tombstone "%s"', $stream);
            $response = $this->grpc(self::path('Streams', 'Tombstone'), [
                Protobuf::grpcFrame(StreamsProtocol::tombstoneReq($stream, self::appendMode($expected))),
            ], $options, requiresLeader: true);
            $this->discardBody($response, $context);
        });
    }

    public function currentVersion(string $stream, ?CallOptions $options = null): int|ExpectedStreamState
    {
        $result = null;
        $this->sync(function () use (&$result, $stream, $options): void {
            // backwards read of 1 from the end: the stream's last event (its
            // stream_revision is the current revision) or stream_not_found
            // (→ NoStream).
        $response = $this->grpc(self::path('Streams', 'Read'), [
            Protobuf::grpcFrame(StreamsProtocol::readReq($stream, 1, 'end', backwards: true)),
        ], $options);
            $outcome = null;
            $found = false;
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $parsed = StreamsProtocol::parseReadResponse($frame);
                    if (($parsed['type'] ?? null) === 'event') {
                        $outcome = $parsed['event']['stream_revision'] ?? 0;
                        $found = true;
                    } elseif (($parsed['type'] ?? null) === 'stream_not_found') {
                        $outcome = ExpectedStreamState::NoStream;
                        $found = true;
                    }
                }
            } finally {
                $response->getBody()->close(); // no half-open streams on abandon or error
            }
            $this->assertCompleted($response, \sprintf('read "%s"', $stream));
            $found || throw new KurrentException('Read gave no outcome for stream ' . $stream);

            $result = $outcome;
        });

        $result !== null || throw new KurrentException('currentVersion finished without an outcome');

        return $result;
    }

    public function globalCommitPosition(?CallOptions $options = null): int
    {
        $result = null;
        $this->sync(function () use (&$result, $options): void {
            $response = $this->grpc(self::path('Streams', 'Read'), [
                Protobuf::grpcFrame(StreamsProtocol::readAllReq('end', 1, backwards: true)),
            ], $options);
            $outcome = null;
            $found = false;
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $parsed = StreamsProtocol::parseReadResponse($frame);
                    if (($parsed['type'] ?? null) === 'event') {
                        // the `$all` tail's commit position (ReadResp.ReadEvent
                        // field 3; RecordedEvent field 5 echoes it)
                        $outcome = (int) ($parsed['commit_position'] ?? $parsed['event']['commit_position'] ?? 0);
                        $found = true;
                    }
                }
            } finally {
                $response->getBody()->close();
            }
            $this->assertCompleted($response, 'read `$all` tail');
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

    private function startRead(\Closure $frameFactory, ?CallOptions $options): object
    {
        $result = null;
        $this->sync(function () use (&$result, $frameFactory, $options): void {
            $result = $this->grpc(self::path('Streams', 'Read'), [$frameFactory()], $options);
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
    private function streamFrames(object $response, ?ReadFilter $filter = null): \Generator
    {
        try {
            // ONE framer (Protobuf::grpcFrames — the 17 MiB cap lives there
            // and ONLY there; the round-4 hoist left this path with a
            // duplicated inline loop and no cap — round-5 gate CRITICAL).
            // Each resumption drives transport reads through a fresh Revolt
            // suspension: lazy + cancellable.
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $payload) {
                    $parsed = StreamsProtocol::parseReadResponse($payload, withLink: true);
                    if (($parsed['type'] ?? null) === 'stream_not_found') {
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
                    if ($resolvedEvent !== null && self::passesFilter($resolvedEvent, $filter)) {
                        yield $resolvedEvent;
                    }
                }
            } catch (TimeoutException $error) {
                throw new DeadlineExceededException($error->getMessage(), previous: $error);
            } catch (\Amp\Http\Client\HttpException $error) {
                throw new ServiceUnavailableException($error->getMessage(), previous: $error);
            }
            $this->assertCompleted($response, 'read');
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

    private function resolvedEvent(array $event, null|array $linkEvent = null): ResolvedEvent
    {
        $created = $event['created_ticks'] ?? null;

        return new ResolvedEvent(
            eventId: (string) $event['event_id'],
            eventType: (string) ($event['event_type'] ?? ''),
            data: (string) $event['data'],
            metadata: $event['custom_metadata'] ?? null, // raw user metadata bytes (custom_metadata field)
            streamName: (string) $event['stream_name'],
            revision: (int) ($event['stream_revision'] ?? 0), // proto3 omits zero
            position: new Position(
                (int) ($event['commit_position'] ?? 0),
                (int) ($event['prepare_position'] ?? 0),
            ),
            recordedAt: self::createdDate($created),
            contentType: $event['content_type'] ?? EventData::CONTENT_TYPE_OCTET_STREAM,
            link: $linkEvent === null ? null : $this->resolvedEvent($linkEvent), // the $> link's OWN envelope (its id is the ack target)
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
        $this->sync(function () use ($stream, $group, $settings, $options): void {
            $context = \sprintf('create persistent subscription "%s/%s"', $stream, $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('Create'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::createReq($stream, $group, $settings ?? PersistentSubscriptionSettings::default())),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function updatePersistentSubscription(string $stream, string $group, PersistentSubscriptionSettings $settings, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($stream, $group, $settings, $options): void {
            $context = \sprintf('update persistent subscription "%s/%s"', $stream, $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('Update'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::updateReq($stream, $group, $settings)),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function deletePersistentSubscription(string $stream, string $group, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($stream, $group, $options): void {
            $context = \sprintf('delete persistent subscription "%s/%s"', $stream, $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('Delete'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::deleteReq($stream, $group)),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    // --- persistent $all groups + maintenance (v0.4 capabilities) ------------

    public function createPersistentSubscriptionToAll(string $group, ?PersistentAllOptions $anchor = null, ?PersistentSubscriptionSettings $settings = null, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($group, $anchor, $settings, $options): void {
            $context = \sprintf('create persistent subscription "$all/%s"', $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('Create'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::createAllReq($group, $anchor, $settings ?? PersistentSubscriptionSettings::default())),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function updatePersistentSubscriptionToAll(string $group, ?PersistentAllOptions $anchor, PersistentSubscriptionSettings $settings, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($group, $anchor, $settings, $options): void {
            $context = \sprintf('update persistent subscription "$all/%s"', $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('Update'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::updateAllReq($group, $anchor, $settings)),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function deletePersistentSubscriptionToAll(string $group, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($group, $options): void {
            $context = \sprintf('delete persistent subscription "$all/%s"', $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('Delete'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::deleteAllReq($group)),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function subscribeToPersistentToAll(string $group, ?CallOptions $options = null): PersistentSubscription
    {
        return $this->buildPersistentSubscription(
            Protobuf::grpcFrame(PersistentSubscriptionsProtocol::readAllReq($group)),
            'read persistent `$all` subscription',
            $options,
        );
    }

    public function replayParkedToAll(string $group, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($group, $options): void {
            $context = \sprintf('replay parked messages "$all/%s"', $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('ReplayParked'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::replayParkedAllReq($group)),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function replayParked(string $stream, string $group, ?CallOptions $options = null): void
    {
        $this->sync(function () use ($stream, $group, $options): void {
            $context = \sprintf('replay parked messages "%s/%s"', $stream, $group);
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('ReplayParked'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::replayParkedReq($stream, $group)),
            ], $options);
            $this->discardBody($response, $context);
        });
    }

    public function getPersistentSubscriptionInfo(string $stream, string $group, ?CallOptions $options = null): PersistentSubscriptionInfo
    {
        $info = null;
        $this->sync(function () use (&$info, $stream, $group, $options): void {
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('GetInfo'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::getInfoReq($stream, $group)),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $info = PersistentSubscriptionsProtocol::parseGetInfoResponse($frame);
                }
                $this->assertCompleted($response, \sprintf('persistent subscription info "%s/%s"', $stream, $group));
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
        $this->sync(function () use (&$info, $group, $options): void {
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('GetInfo'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::getInfoAllReq($group)),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $info = PersistentSubscriptionsProtocol::parseGetInfoResponse($frame);
                }
                $this->assertCompleted($response, \sprintf('persistent subscription info "$all/%s"', $group));
            } finally {
                $response->getBody()->close();
            }
        });

        return $info ?? throw new KurrentException('persistent subscription info returned no data');
    }

    public function listPersistentSubscriptions(?CallOptions $options = null): array
    {
        $rows = null;
        $this->sync(function () use (&$rows, $options): void {
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('List'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::listReq()),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $rows = PersistentSubscriptionsProtocol::parseListResponse($frame);
                }
                $this->assertCompleted($response, 'list persistent subscriptions');
            } finally {
                $response->getBody()->close();
            }
        });

        return $rows ?? [];
    }

    public function listPersistentSubscriptionsForStream(string $stream, ?CallOptions $options = null): array
    {
        $rows = null;
        $this->sync(function () use (&$rows, $stream, $options): void {
            $response = $this->grpc(PersistentSubscriptionsProtocol::path('List'), [
                Protobuf::grpcFrame(PersistentSubscriptionsProtocol::listForStreamReq($stream)),
            ], $options);
            try {
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $rows = PersistentSubscriptionsProtocol::parseListResponse($frame);
                }
                $this->assertCompleted($response, \sprintf('list persistent subscriptions "%s"', $stream));
            } finally {
                $response->getBody()->close();
            }
        });

        return $rows ?? [];
    }

    /**
     * A FRESH HttpClient per persistent subscription: the subscription's
     * teardown RSTs a stream whose body writer may still be winding down —
     * Kestrel answers that with a connection-wide GOAWAY, so the exchange
     * must live on an EXPENDABLE connection (one per subscription; the
     * shared pool stays clean for unary calls).
     */
    private function subscriptionHttpClient(): HttpClient
    {
        return $this->buildHttpClient(new DefaultConnectionFactory(
            connectContext: (new \Amp\Socket\ConnectContext())->withTlsContext($this->tlsContext()),
        ));
    }

    public function subscribeToPersistent(string $stream, string $group, ?CallOptions $options = null): PersistentSubscription
    {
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

        $pump = function () use ($readContext, $options, $subscription, $token, $cancellation, $outbound): \Generator {
            $response = null;
            try {
                $response = $this->grpc(PersistentSubscriptionsProtocol::path('Read'), [], $options, $token, streaming: true, outbound: $outbound, client: $this->subscriptionHttpClient());
                foreach (Protobuf::grpcFrames(self::bodyChunks($response, $token)) as $payload) {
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
                    match ($parsed['type'] ?? 'unknown') {
                        'confirmation' => $subscription->setId((string) $parsed['subscription_id']),
                        'unknown' => null,
                        default => throw new KurrentException('unexpected persistent ReadResp content type'),
                    };
                }
                // any typed failure from the status mapping marks Failed
                // (first-wins); a SUCCESSFUL assert means the server ended it
                try {
                    $this->assertCompleted($response, $readContext);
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
            } catch (TimeoutException $error) {
                $subscription->markEnded(SubscriptionEndState::Failed);
                throw new DeadlineExceededException($error->getMessage(), previous: $error);
            } catch (\Amp\Http\Client\HttpException $error) {
                $subscription->markEnded(SubscriptionEndState::Failed);
                throw new ServiceUnavailableException($error->getMessage(), previous: $error);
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
            fn (null|int $resume): string => StreamsProtocol::readReq(
                $stream,
                0, // count is unused in subscription mode (count_option carries SubscriptionOptions)
                $resume ?? $from, // a fell-behind resume RE-anchors at the checkpoint revision (null = original anchor)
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
            fn (null|array $resume): string => StreamsProtocol::readAllReq(
                $resume ?? $from, // a fell-behind resume RE-anchors at the checkpoint position
                0, // count is unused in subscription mode
                backwards: false, // catch-up subscriptions are forwards-only
                filter: $subscribeOptions->filter,
                resolveLinks: $subscribeOptions->resolveLinks,
                subscription: true,
            ),
            $subscribeOptions->filter,
            $options,
            clientSideBelt: false,
        );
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
    private function buildSubscription(\Closure $requestFactory, null|ReadFilter $filter, ?CallOptions $options, bool $clientSideBelt): CatchupSubscription
    {
        $cancellation = new DeferredCancellation();
        $token = $cancellation->getCancellation();
        $subscription = new AmphpCatchupSubscription($cancellation);

        $pump = function () use ($requestFactory, $filter, $options, $subscription, $token, $cancellation, $clientSideBelt): \Generator {
            // fell-behind resume state: null = the initial anchor; after a
            // fell-behind the read RE-ANCHORS at the checkpoint (sentinel-
            // carried, or the last delivered event). The re-anchor budget
            // bounds a hostile server that keeps a subscription falling
            // behind (an unbounded re-request loop would be a client DoS).
            $resumeStream = null;
            $resumeAll = null;
            $reanchors = 0;
            $lastStreamRevision = null;
            $lastPosition = null;

            while (true) { // one iteration per exchange — a fell-behind starts the next
                $response = null;
                try {
                    // per-axis resume: the $all factory takes [commit, prepare],
                    // the stream factory takes a revision (null = original anchor)
                    $frame = Protobuf::grpcFrame($resumeAll === null
                        ? $requestFactory($resumeStream)
                        : $requestFactory($resumeAll));
                    $response = $this->grpc(self::path('Streams', 'Read'), [$frame], $options, $token, streaming: true);
                    foreach (Protobuf::grpcFrames(self::bodyChunks($response, $token)) as $payload) {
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
                        match ($parsed['type'] ?? 'unknown') {
                            'confirmation' => $subscription->setId((string) $parsed['subscription_id']),
                            'checkpoint' => $lastPosition = new Position((int) $parsed['commit_position'], (int) $parsed['prepare_position']),
                            'caught_up' => null,
                            'fell_behind' => null, // handled after the loop (the sentinel's resume anchors flow through $lastPosition/$lastStreamRevision)
                            'stream_not_found' => throw new KurrentException('subscription target stream not found'),
                            'unknown' => null,
                            default => throw new KurrentException('unexpected ReadResp content type'),
                        };

                        // a fell-behind sentinel carries the RESUME checkpoint —
                        // prefer it, fall back to the last delivered event; the
                        // re-anchor budget turns a hostile endless fell-behind
                        // loop into a typed failure instead of a client DoS
                        if (($parsed['type'] ?? null) === 'fell_behind') {
                            if (isset($parsed['stream_revision'])) {
                                $resumeStream = (int) $parsed['stream_revision'];
                                $resumeAll = null;
                            } elseif (isset($parsed['position'])) {
                                $resumeAll = [(int) $parsed['position']['commit'], (int) $parsed['position']['prepare']];
                                $resumeStream = null;
                            } elseif ($lastPosition !== null) {
                                $resumeAll = [$lastPosition->commitPosition, $lastPosition->preparePosition];
                                $resumeStream = null;
                            } elseif ($lastStreamRevision !== null) {
                                $resumeStream = $lastStreamRevision;
                                $resumeAll = null;
                            }
                            // no anchor at all: keep streaming from where the
                            // server re-synced itself (the sentinel means the
                            // server is already catching up)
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
                        $this->assertCompleted($response, 'read subscription');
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
                    return;
                } catch (TimeoutException $error) {
                    // the liveness deadline (inactivityTimeoutSec) trips
                    // amphp's own per-stream watcher — the typed deadline
                    // failure is the knob's contract
                    $subscription->markEnded(SubscriptionEndState::Failed);
                    throw new DeadlineExceededException($error->getMessage(), previous: $error);
                } catch (\Amp\Http\Client\HttpException $error) {
                    $subscription->markEnded(SubscriptionEndState::Failed);
                    throw new ServiceUnavailableException($error->getMessage(), previous: $error);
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


    /**
     * Sends one gRPC request framed by $frames; returns the Response object
     * (headers only; body may still be streaming).
     *
     * `$outbound` (set only for persistent subscriptions) replaces the fixed
     * frames with a live body stream — ack/nack frames flow upstream while
     * events stream down, and the exchange half-closes when that stream EOFs.
     *
     * Two modes: unary-ish calls carry a `grpc-timeout` deadline from
     * `$options` (CallOptions::timeoutMs) and kill the exchange on the
     * transport timeouts; `streaming: true` (live subscriptions) omits the
     * deadline AND disables the transfer/inactivity timeouts — the
     * subscription holds the connection indefinitely, so `timeoutMs` is
     * deliberately ignored and `$cancellation` (stop()) is the terminator.
     */
    private function grpc(string $path, array $frames, ?CallOptions $options, ?\Amp\Cancellation $cancellation = null, bool $requiresLeader = false, bool $streaming = false, ?\Amp\ByteStream\ReadableStream $outbound = null, ?HttpClient $client = null): object
    {
        return $this->grpcAt(null, $path, $frames, $options, $cancellation, $requiresLeader, $streaming, $outbound, $client);
    }

    /**
     * gRPC against the bound node — or an EXPLICIT authority (gossip probes
     * target each seed directly; the resolved authority does not exist yet
     * during discovery). The authority resolves AFTER ensureServerReady():
     * discovery binds it, and reading it beforehand would race the binding.
     */
    private function grpcAt(null|string $authorityOverride, string $path, array $frames, ?CallOptions $options, ?\Amp\Cancellation $cancellation = null, bool $requiresLeader = false, bool $streaming = false, ?\Amp\ByteStream\ReadableStream $outbound = null, ?HttpClient $client = null): object
    {
        $timeoutMs = $options?->timeoutMs ?? 30_000;
        // readiness FIRST — discovery binds the authority, and the Request
        // below must carry the BOUND node, not the pre-discovery seed
        $this->ensureServerReady();
        $authority = $authorityOverride ?? $this->authority();
        $request = new Request(
            ($this->connection->tls ? 'https://' : 'http://') . $authority . $path,
            'POST',
        );
        $request->setProtocolVersions(['2']);
        $request->setHeader('content-type', 'application/grpc');
        $request->setHeader('te', 'trailers');
        if (!$streaming) {
            $request->setHeader('grpc-timeout', ($timeoutMs * 1000) . 'u'); // a live subscription must not carry a server-side deadline
        }
        $request->setHeader('user-agent', 'kurrentdb-amphp-client/0.3');
        // v0.3 auth: `authorization: Basic <base64(user:pass)>` from the URI's
        // userinfo (ConnectionDetails guards the secret; null = anonymous)
        if (($authorization = $this->connection->authorizationHeader()) !== null) {
            $request->setHeader('authorization', $authorization);
        }
        if ($requiresLeader) {
            $request->setHeader('requires-leader', 'true');
        }
        // the bidirectional exchanges (persistent subscriptions) stream acks
        // upstream on the SAME exchange: $outbound REPLACES the fixed frames
        $request->setBody(StreamedContent::fromStream($outbound ?? new ContentStream($frames)));
        if ($streaming) {
            // a live subscription holds the connection indefinitely: the
            // transport timeouts must not kill it (stop() is the terminator)
            // — EXCEPT the liveness knob: inactivityTimeoutSec is the
            // caller's dead-peer deadline (no inbound DATA for that long =>
            // typed failure; amphp's per-stream watcher fires on stream
            // silence — the pre-SETTINGS handshake phase is NOT covered:
            // a peer that dies before SETTINGS still hangs, amphp limit)
            $request->setTransferTimeout(0);
            $request->setInactivityTimeout($options?->inactivityTimeoutSec ?? 0);
        } else {
            $request->setTransferTimeout(\max(1, (int) \ceil($timeoutMs / 1000))); // ceil keeps sub-second deadlines alive
            $request->setInactivityTimeout(20);
        }
        $request->setBodySizeLimit(0); // unlimited — server-streamed bodies may exceed 10 MiB

        // a CancelledException (stop()) propagates to the pump's clean-end catch
        try {
            return ($client ?? $this->httpClient())->request($request, $cancellation);
        } catch (TimeoutException $error) {
            throw new DeadlineExceededException($error->getMessage(), previous: $error);
        } catch (\Amp\Http\Client\HttpException $error) {
            throw new ServiceUnavailableException($error->getMessage(), previous: $error);
        }
    }

    private function httpClient(): HttpClient
    {
        return $this->client ??= $this->buildHttpClient(new DefaultConnectionFactory(
            connectContext: (new \Amp\Socket\ConnectContext())->withTlsContext($this->tlsContext()),
        ));
    }

    /**
     * One builder for every HttpClient — retries DISABLED (gRPC calls are
     * non-idempotent: a retried append could double-apply, and one-shot
     * streamed bodies break amphp's default RetryRequests re-dispatch), the
     * gRPC-unfriendly headers stripped, and the TLS context installed on the
     * pool's connection factory. The pool decides connection sharing (the
     * shared pool for unary calls; a fresh pool per persistent subscription —
     * its teardown RST/GOAWAY must not poison other calls).
     */
    private function buildHttpClient(DefaultConnectionFactory $connectionFactory): HttpClient
    {
        return (new HttpClientBuilder())
            ->retry(0)
            ->intercept(new RemoveRequestHeader('accept'))
            ->intercept(new RemoveRequestHeader('accept-encoding'))
            ->usingPool(new UnlimitedConnectionPool($connectionFactory))
            ->build();
    }

    /**
     * The TLS context for `Tls=true` connections: certificate verification
     * by default (SNI = the target host — the amphp connection factory adds
     * it when the context carries no peer name), an optional pinned CA
     * bundle (`TlsCaFile`), and `TlsVerifyCert=false` as the loud opt-out
     * for untrusted dev servers. Peer name is left EMPTY here so the
     * factory fills it from the request host — the context is shared by
     * http and https exchanges alike (the factory only applies it to https).
     */
    private function tlsContext(): \Amp\Socket\ClientTlsContext
    {
        $context = new \Amp\Socket\ClientTlsContext('');
        if (!$this->connection->tls) {
            return $context; // the factory applies TLS contexts to https exchanges only
        }

        return match (true) {
            !$this->connection->verifyCert => $context->withoutPeerVerification(),
            $this->connection->caFile !== null => $context->withCaFile($this->connection->caFile),
            default => $context,
        };
    }

    /**
     * Gossip cluster discovery (v0.3): query each seed's gossip service for
     * the cluster members, rank them per the connection string's
     * nodePreference, and bind to the best candidate. A seed that is
     * unreachable (or answers with an error) falls through to the next; if
     * EVERY gossip query fails, the seeds themselves are the fallback
     * candidates (official-client behavior — a single-node setup answers
     * gossip with itself).
     */
    private function discover(): void
    {
        $candidates = [];
        $lastOutcome = '';
        foreach ($this->seedAuthorities() as $seedAuthority) {
            try {
                // a FRESH connection per gossip probe: a poisoned/unreachable
                // seed must not contaminate the shared pool
                // 5s per probe: an unreachable seed must not stall discovery
                $response = $this->grpcAt($seedAuthority, GossipProtocol::path(), [GossipProtocol::readFrame()], null, new \Amp\TimeoutCancellation(5.0), client: $this->buildHttpClient(new DefaultConnectionFactory(
                    connectContext: (new \Amp\Socket\ConnectContext())->withTlsContext($this->tlsContext()),
                )));
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $candidates = [...$candidates, ...GossipProtocol::parseClusterInfo($frame)];
                }
                $this->assertCompleted($response, 'cluster gossip');
            } catch (KurrentException $error) {
                $lastOutcome = $error->getMessage();
                continue; // this seed is not serving gossip — try the next
            } catch (\Throwable $error) {
                $lastOutcome = \get_class($error) . ': ' . \substr($error->getMessage(), 0, 128);
                continue;
            }
        }

        // gossip answered: verify the ranked candidates down the list — a
        // member's ADVERTISED address may be unreachable (loopback in a
        // container topology, NAT'd hostnames), so binding to an unverified
        // candidate would fail later with a confusing error
        foreach (GossipProtocol::rank($candidates, $this->connection->nodePreference) as $candidate) {
            if ($this->healthy($candidate)) {
                $this->authority = $candidate;
                return;
            }
        }

        // gossip unreachable or no member verified: the seeds themselves are
        // the fallback candidates (official-client behavior)
        foreach ($this->seedAuthorities() as $seedAuthority) {
            if ($this->healthy($seedAuthority)) {
                $this->authority = $seedAuthority;
                return;
            }
        }

        throw new ServiceUnavailableException(\sprintf('cluster discovery failed: no reachable candidate (last gossip outcome: %s)', $lastOutcome === '' ? 'none' : $lastOutcome));
    }

    /**
     * Every seed as a probe target, in connection-string order. DNS-name
     * seeds are NOT replaced by their resolved IPs: amphp's connector
     * resolves and connects natively (multi-record names included), and TLS
     * peer names must match the HOSTNAME the user wrote — a resolved IP
     * would fail verification against any certificate issued for the name
     * (wire-verified: the SAN-mismatch that killed the expansion attempt).
     *
     * @return list<string> `host:port` authorities
     */
    private function seedAuthorities(): array
    {
        $authorities = [];
        foreach ($this->connection->seeds as ['host' => $host, 'port' => $port]) {
            $authorities[] = \strpbrk($host, ':') !== false
                ? '[' . \trim($host, '[]') . ']' . ':' . $port
                : $host . ':' . $port;
        }

        return $authorities;
    }

    /**
     * ONE bounded health check against an explicit authority (3s cap — a
     * connect attempt can hang inside amphp's connector after repeated
     * failures, so nothing here is allowed to wait unbounded).
     */
    private function healthy(string $authority): bool
    {
        try {
            $response = $this->httpClient()->request(new Request(
                ($this->connection->tls ? 'https://' : 'http://') . $authority . '/health/live',
            ), new \Amp\TimeoutCancellation(3.0));
            $response->getBody()->buffer(limit: 64 * 1024);

            return \in_array($response->getStatus(), [200, 204], true);
        } catch (\Throwable) {
            return false; // unreachable — the caller falls through
        }
    }

    /** The bound node's authority — gossip-discovered, or the first seed. */
    private function authority(): string
    {
        return $this->authority ?? $this->connection->httpAuthority();
    }

    private function ensureServerReady(): void
    {
        if ($this->serverReady) {
            return;
        }
        if ($this->discovering) {
            // a discovery probe rides grpcAt — it targets the SEEDS directly
            // and must trigger neither readiness (the resolved authority does
            // not exist yet) nor a re-entrant discover() (infinite recursion)
            return;
        }
        if ($this->discoveryDone !== null) {
            // a CONCURRENT call raced the in-flight discovery: await it —
            // proceeding now would target the pre-discovery (first-seed)
            // authority, which may be a non-leader node
            try {
                $this->discoveryDone->await();
            } catch (\Throwable) {
                // discovery failed: fall through to the health loop, which
                // reports the failure with its own message
            }
        }
        if ($this->connection->needsDiscovery() && $this->discoveryDone === null && !$this->serverReady) {
            $this->discovering = true;
            $this->discoveryDone = \Amp\async(fn () => $this->discover())->finally(function () {
                $this->discovering = false;
            });
            try {
                $this->discoveryDone->await();
            } finally {
                $this->discoveryDone = null;
            }
        }
        $attempts = 0;
        $startedAt = \Amp\now();
        while (true) {
            $lastOutcome = 'connection failure';
            try {
                // per-attempt cancellation: a hung connect (an unresolvable
                // host can stall amphp's connector permanently around the
                // 12th failed attempt) must not deadlock the readiness loop
                // — the cancellation bounds it and the attempt budget ends
                // the loop with a loud failure
                $remaining = \max(1.0, 35.0 - (\Amp\now() - $startedAt) / 1000);
                // 3s per attempt cap: a hang must not eat the whole window
                $response = $this->httpClient()->request(new Request(
                    ($this->connection->tls ? 'https://' : 'http://') . $this->authority() . '/health/live',
                ), new \Amp\TimeoutCancellation(\min(3.0, $remaining)));
                $response->getBody()->buffer(limit: 64 * 1024); // bounded: an unauthenticated cleartext endpoint must not buffer unbounded
                $lastOutcome = 'HTTP ' . $response->getStatus();
                // a 503 during startup is a "not yet", not a "ready" — only
                // healthy statuses may cache the readiness flag (review-noted
                // permanent-failure vector)
                if (\in_array($response->getStatus(), [200, 204], true)) {
                    $this->serverReady = true;
                    break;
                }
            } catch (\Throwable) {
                // connection failure: keep retrying until the attempt budget
            }
            if ($attempts++ >= 30) {
                throw new ServiceUnavailableException(\sprintf('KurrentDB did not become healthy after %d attempts (last outcome: %s)', $attempts + 1, $lastOutcome));
            }
            \Amp\delay(1);
        }
    }

    private function bodyChunks(object $response, ?\Amp\Cancellation $cancellation = null): \Generator
    {
        $body = $response->getBody();
        while (null !== $chunk = $body->read($cancellation)) {
            yield $chunk;
        }
    }

    /** Drain a unary response body, close it, and verify the trailers. */
    private function discardBody(object $response, string $context): void
    {
        try {
            foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                // DeleteResp/TombstoneResp position data is contract-void; the
                // frame's presence plus the trailers are the outcome here
            }
        } finally {
            $response->getBody()->close();
        }
        $this->assertCompleted($response, $context);
    }

    private function firstFrame(object $response, string $context): string
    {
        $frame = null;
        try {
            // consume the FULL body (unary responses are tiny): breaking out
            // and closing early orphans the trailers future, and the typed
            // trailer mappings in assertCompleted would never fire (round-3
            // review-noted close-then-await ordering bug)
            foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $current) {
                $frame ??= $current;
            }
        } finally {
            // append responses are unary: leave no half-open stream behind
            $response->getBody()->close();
        }
        if ($frame === null) {
            // throws the mapped exception when the exchange failed at all;
            // status 0 without a body is its own (rarer) transport failure
            $this->assertCompleted($response, $context);
            throw new KurrentException("$context completed without a gRPC frame");
        }

        return $frame;
    }

    /**
     * Verify a completed gRPC exchange: grpc-status 0 passes; failure throws
     * the mapped typed exception. Maps leader-endpoint trailers per the Go
     * client (NOT_FOUND + leader-endpoint-* = not-leader redirect; the
     * rich-status detail decode for tombstone/maximum-subscriptions etc. is
     * the later phase-2 addition — and *no* message string-sniffing).
     */
    private function assertCompleted(object $response, string $context): void
    {
        // gRPC metadata may arrive in the response HEADERS *or* the trailers —
        // Kestrel merges trailers-only failure responses into the headers
        // (wire-verified: exception/stream-name/grpc-status all rode the
        // headers while getTrailers() was empty). Read every field from both.
        $trailers = $response->getTrailers()->await();
        $field = static fn (string $name): ?string => $trailers->getHeader($name) ?? $response->getHeader($name);
        $status = $field('grpc-status') ?? '?';
        $message = $field('grpc-message');
        if ($status === '0') {
            return;
        }

        // rich-status decode first: typed details outrank the trailer strings
        // (grpc-status-details-bin is the server's canonical error channel —
        // read from both header sets; the decoder validates its own redirect
        // payloads AND is status-gated to 5/9 — same bar as the legacy
        // trailer path below)
        $rich = RichStatusDecoder::toException($trailers, $context, $response->getHeader('grpc-status-details-bin'), $status);
        if ($rich !== null) {
            throw $rich;
        }

        // legacy trailer conventions (this server path carries no details-bin):
        // `leader-endpoint-*` = not-leader redirect, `exception: stream-deleted`
        // = deleted stream. Both are gated to the statuses that legitimately
        // carry them so a hostile server can't reclassify arbitrary failures
        // (review-noted forge vector); the redirect host is validated.
        $leaderHost = $field('leader-endpoint-host');
        $leaderPort = $field('leader-endpoint-port');
        $statusCarriesRedirect = \in_array($status, ['5', '9'], true); // NOT_FOUND / FAILED_PRECONDITION
        if ($statusCarriesRedirect
            && \is_string($leaderHost) && RichStatusDecoder::safeRedirectHost($leaderHost)
            && \is_string($leaderPort) && \ctype_digit($leaderPort)) {
            $port = (int) $leaderPort;
            if ($port >= 1 && $port <= 65535) {
                throw new NotLeaderException(
                    $leaderHost,
                    $port,
                    \sprintf('%s (this node is no longer the leader; redirect to %s:%d)', $context, $leaderHost, $port),
                );
            }
        }

        if ($statusCarriesRedirect && \is_string($exceptionTrailer = $field('exception'))) {
            // the server's `exception` trailer convention (mirrors the Go
            // client's handleError): stream-deleted → StreamDeletedException,
            // wrong-expected-version → the frozen WrongExpectedVersionException
            // (with the stream name from its own trailer when present)
            $trailerStreamName = $field('stream-name') ?? '';
            $exceptionTrailer === 'stream-deleted'
                && throw new StreamDeletedException(\sprintf('%s (the stream was deleted)', $context));
            $exceptionTrailer === 'wrong-expected-version'
                && throw new WrongExpectedVersionException(
                    null,
                    null,
                    \sprintf('%s (the stream "%s" changed: unexpected expected state)', $context, \substr($trailerStreamName, 0, 128)),
                );

            throw new KurrentException(\sprintf('%s (unknown exception trailer "%s")', $context, \substr($exceptionTrailer, 0, 64)));
        }

        $typed = match ($status) {
            '4' => DeadlineExceededException::class,
            '7', '16' => AccessDeniedException::class, // 16 = UNAUTHENTICATED (bad/missing credentials) — same caller treatment as PERMISSION_DENIED
            '14' => ServiceUnavailableException::class,
            default => null,
        };

        // server-controlled text is capped: grpc-message is log-spoofing surface
        $detail = $message !== null && $message !== '' ? ': ' . \substr($message, 0, 256) : '';
        throw new ($typed ?? KurrentException::class)(\sprintf('%s (grpc-status=%s%s)', $context, $status, $detail));
    }

    /**
     * Runs $work on a Revolt coroutine synchronously (the spike pattern,
     * formalized): opens one suspension, resumes on completion, surfaces
     * failure. Values must be captured by reference from the closure.
     */
    private function sync(\Closure $work): void
    {
        $failure = null;
        $future = \Amp\async(function () use ($work, &$failure): void {
            try {
                $work();
            } catch (\Throwable $error) {
                $failure = $error;
            }
        });
        $suspension = \Revolt\EventLoop::getSuspension();
        $future->finally(static fn () => $suspension->resume());
        $suspension->suspend();

        if ($failure) {
            throw $failure;
        }
    }
}
