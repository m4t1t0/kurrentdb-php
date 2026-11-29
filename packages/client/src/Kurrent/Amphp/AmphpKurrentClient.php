<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Interceptor\RemoveRequestHeader;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use Amp\Http\Client\TimeoutException;
use Kurrent\CallOptions;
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
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use Kurrent\ReadOptions;
use Kurrent\ResolvedEvent;

/**
 * The pure-PHP amphp implementation of {@see KurrentClientInterface}.
 *
 * v0.2 implemented surface: the FULL frozen core — `append`, `readAll`,
 * `reader`, `readAllEvents`, `deleteStream`, `tombstoneStream`,
 * `currentVersion`, `globalCommitPosition`. No
 * {@see UnsupportedOperationException} remains on this implementation.
 *
 * gRPC over cleartext HTTP/2 (prior knowledge) via amphp/http-client 5.x —
 * semantics validated in the spike: no content-length on client-streaming
 * calls, one DATA chunk per frame + half-close, trailers carry the final
 * grpc-status, `requires-leader: true` on appends.
 */
final class AmphpKurrentClient implements KurrentClientInterface
{
    private ?HttpClient $client = null;
    private bool $serverReady = false;

    private ConnectionDetails $connection;

    public function __construct(string $uri)
    {
        $this->connection = ConnectionDetails::parse($uri);
    }

    public function append(string $stream, iterable $events, int|ExpectedStreamState $expected, ?CallOptions $options = null): int
    {
        $frames = [Protobuf::grpcFrame(StreamsProtocol::appendReqOptions($stream, self::appendMode($expected)))];
        $eventCount = 0;
        foreach ($events as $event) {
            $event instanceof EventData || throw new \InvalidArgumentException('append expects EventData items');
            $frames[] = Protobuf::grpcFrame(StreamsProtocol::appendReqMessage(
                $event->eventId,
                $event->data,
                $event->type,
                $event->contentType,
                $event->metadata,
            ));
            $eventCount++;
        }
        if ($eventCount === 0) {
            throw new \InvalidArgumentException('append requires at least one event (the wire shape has no zero-event call)');
        }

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

        return yield from $this->streamFrames($response, $readOptions->filter);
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
            $buffer = '';
            $done = false;
            while (!$done) {
                $chunk = null;
                $this->sync(function () use (&$chunk, &$done, $response): void {
                    try {
                        $chunk = $response->getBody()->read();
                        $done = $chunk === null;
                    } catch (TimeoutException $error) {
                        throw new DeadlineExceededException($error->getMessage(), previous: $error);
                    } catch (\Amp\Http\Client\HttpException $error) {
                        throw new ServiceUnavailableException($error->getMessage(), previous: $error);
                    }
                    // anything else (incl. Revolt parse/runtime errors) surfaces
                    // unchanged: those are code bugs, not transport outcomes
                });
                if ($chunk === null) {
                    continue;
                }

                $buffer .= $chunk;
                while (\strlen($buffer) >= 5) {
                    $len = \unpack('N', \substr($buffer, 1, 4))[1];
                    // 17 MiB = the gRPC default max receive message size
                    // (grpc-go): a hostile server may declare up to 4 GiB and
                    // drip bytes into our buffer — reject before accumulating
                    $len <= 17 * 1024 * 1024 || throw new KurrentException(\sprintf('server sent an oversized gRPC frame (declared %d bytes)', $len));
                    if (\strlen($buffer) < 5 + $len) {
                        break; // wait for the next chunk
                    }
                    $payload = \substr($buffer, 5, $len);
                    $buffer = \substr($buffer, 5 + $len);

                    $parsed = StreamsProtocol::parseReadResponse($payload, withLink: true);
                    if (($parsed['type'] ?? null) === 'stream_not_found') {
                        // deleted/truncated-before streams read as EMPTY (the
                        // contract's truncate-before semantics; StreamNotFound
                        // is deliberately outside the frozen typed set) — the
                        // remaining frames are drained and trailers verified,
                        // yielding nothing
                        continue;
                    }
                    $resolvedEvent = $parsed['type'] === 'event'
                        ? $this->resolvedEvent($parsed['event'], $parsed['link'] ?? null)
                        : null;
                    if ($resolvedEvent !== null && self::passesFilter($resolvedEvent, $filter)) {
                        yield $resolvedEvent;
                    }
                }
            }

            $buffer === '' || throw new KurrentException('stream ended with a truncated gRPC frame (first 64 bytes): ' . \substr(\bin2hex($buffer), 0, 128));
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
        \strlen($created) > 19 || $created <= '9223372036854775807' || throw new KurrentException('server sent an out-of-range "created" timestamp');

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

    // --- transport ----------------------------------------------------------

    /**
     * Sends one gRPC request framed by $frames; returns the Response object
     * (headers only; body may still be streaming).
     */
    private function grpc(string $path, array $frames, ?CallOptions $options, bool $requiresLeader = false): object
    {
        $timeoutMs = $options?->timeoutMs ?? 30_000;
        $request = new Request(
            ($this->connection->tls ? 'https://' : 'http://') . $this->connection->httpAuthority() . $path,
            'POST',
        );
        $request->setProtocolVersions(['2']);
        $request->setHeader('content-type', 'application/grpc');
        $request->setHeader('te', 'trailers');
        $request->setHeader('grpc-timeout', ($timeoutMs * 1000) . 'u');
        $request->setHeader('user-agent', 'kurrentdb-amphp-client/0.1');
        if ($requiresLeader) {
            $request->setHeader('requires-leader', 'true');
        }
        $request->setBody(StreamedContent::fromStream(new ContentStream($frames)));
        $request->setTransferTimeout(\max(1, (int) \ceil($timeoutMs / 1000))); // ceil keeps sub-second deadlines alive
        $request->setInactivityTimeout(20);
        $request->setBodySizeLimit(0); // unlimited — server-streamed bodies may exceed 10 MiB

        $this->ensureServerReady();

        try {
            return $this->httpClient()->request($request);
        } catch (TimeoutException $error) {
            throw new DeadlineExceededException($error->getMessage(), previous: $error);
        } catch (\Amp\Http\Client\HttpException $error) {
            throw new ServiceUnavailableException($error->getMessage(), previous: $error);
        }
    }

    private function httpClient(): HttpClient
    {
        $this->client ??= (new HttpClientBuilder())
            ->intercept(new RemoveRequestHeader('accept'))
            ->intercept(new RemoveRequestHeader('accept-encoding'))
            ->build();

        return $this->client;
    }

    private function ensureServerReady(): void
    {
        if ($this->serverReady) {
            return;
        }
        $attempts = 0;
        while (true) {
            $lastOutcome = 'connection failure';
            try {
                $response = $this->httpClient()->request(new Request(
                    ($this->connection->tls ? 'https://' : 'http://') . $this->connection->httpAuthority() . '/health/live',
                ));
                $response->getBody()->buffer();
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

    private function bodyChunks(object $response): \Generator
    {
        $body = $response->getBody();
        while (null !== $chunk = $body->read()) {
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
        // the decoder reads the details-bin from both header sets)
        $rich = RichStatusDecoder::toException($trailers, $context, $response->getHeader('grpc-status-details-bin'));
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
            && \is_string($leaderHost) && $leaderHost !== '' && \strlen($leaderHost) <= 253
            && \preg_match('#[\s/\\\x00-\x1f]#', $leaderHost) !== 1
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
            $exceptionTrailer === 'stream-deleted' || throw new KurrentException(\sprintf('%s (unknown exception trailer "%s")', $context, \substr($exceptionTrailer, 0, 64)));
            throw new StreamDeletedException(\sprintf('%s (the stream was deleted)', $context));
        }

        $typed = match ($status) {
            '4' => DeadlineExceededException::class,
            '7' => AccessDeniedException::class,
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
