<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Event_store\Client\PBEmpty;
use Event_store\Client\Streams\AppendReq;
use Event_store\Client\Streams\AppendResp;
use Event_store\Client\Streams\DeleteReq;
use Event_store\Client\Streams\ReadReq;
use Event_store\Client\Streams\ReadResp;
use Event_store\Client\Streams\TombstoneReq;
use Event_store\Client\UUID;
use Event_store\Client\StreamIdentifier;
use Kurrent\Exception\KurrentException;
use Kurrent\Exception\WrongExpectedVersionException;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;

/**
 * Builds the v1 Streams protocol messages via the COMMITTED generated stubs
 * (Event_store\Client\*, protoc-generated from the official Go client's
 * `protos` package — Apache-2.0, ADR-0002) and parses responses back through
 * them. The framing layer (5-byte prefix, length iteration) stays in
 * Protobuf::grpcFrame/grpcFrames — that's the part this client implements
 * itself (ADR-0001).
 *
 * Wire semantics documented where they were verified:
 * - server filters INCLUDE matching events (grpcurl-verified 2026-11-11)
 * - AllOptions.end = field 3, StreamOptions.end = field 4 (asymmetric)
 * - ResolveLinks / stream_not_found contract notes on the interface
 *
 * Field-order note: the generated serializer may emit fields in a different
 * order than the old hand encoder; protobuf accepts any order, so the wire
 * unit tests pin STRUCTURE (field presence), not full-frame bytes.
 *
 * @phpstan-type RecordedEventShape array{
 *   event_id: string, event_type: null|string, content_type: null|string,
 *   created_ticks: null|string, stream_name: string, stream_revision: int,
 *   commit_position: int, prepare_position: int, data: string,
 *   custom_metadata: null|string, metadata: null|array<string, string>,
 *   retry_count?: int}
 * @phpstan-type ReadResponseShape array{
 *   type: 'event'|'confirmation'|'checkpoint'|'stream_not_found'|'caught_up'|'fell_behind'|'unknown',
 *   event?: null|RecordedEventShape, link?: null|RecordedEventShape,
 *   commit_position?: int, prepare_position?: int, subscription_id?: string,
 *   stream_revision?: int, position?: array{commit: int, prepare: int}}
 */
final class StreamsProtocol
{
    /**
     * AppendReq frames: [Options, ProposedMessage×N] as serialized bytes.
     *
     * @param string $stream stream name
     * @param string|array{0:'revision',1:int} $mode expected state
     * @param list<array{uuid:string,data:string,type:string,contentType:string,metadata:null|string}> $events
     *        wire-shaped events
     * @return list<string> framed gRPC messages
     */
    /** @param string|array{0: 'revision', 1: int} $mode
     *  @param list<array{uuid: string, data: string, type: string, contentType: string, metadata: null|string}> $events
     *  @return list<string>
     */
    public static function appendFrames(string $stream, string|array $mode, array $events): array
    {
        $frames = [Protobuf::grpcFrame(self::appendReqOptions($stream, $mode))];
        foreach ($events as $event) {
            $proposed = new AppendReq\ProposedMessage();
            [$bytes] = self::uuidBytesFromString($event['uuid']);
            $proposed->setId(self::structuredUuid($bytes));
            // the wire metadata map carries only `type` + `content-type`;
            // `created` is server-generated (wire fact, handoff §5.9)
            $proposed->setMetadata([
                'type' => $event['type'],
                'content-type' => $event['contentType'],
            ]);
            if ($event['metadata'] !== null) {
                $proposed->setCustomMetadata($event['metadata']); // field 3 — dropping it loses user data (review-noted)
            }
            $proposed->setData($event['data']);

            $appendReq = new AppendReq();
            $appendReq->setProposedMessage($proposed);
            $frames[] = Protobuf::grpcFrame($appendReq->serializeToString());
        }

        return $frames;
    }

    /** AppendReq frame 1: Options (the expected_stream_revision oneof). */
    /** @param string|array{0: 'revision', 1: int} $mode */
    public static function appendReqOptions(string $stream, string|array $mode): string
    {
        $options = new AppendReq\Options();
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        if (\is_array($mode)) {
            $options->setRevision($mode[1]); // force-encoded even at 0 (oneof member)
        } else {
            match ($mode) {
                'no_stream' => $options->setNoStream(new PBEmpty()),
                'any' => $options->setAny(new PBEmpty()),
                'stream_exists' => $options->setStreamExists(new PBEmpty()),
                default => throw new KurrentException("unknown expected-state mode \"$mode\""),
            };
        }

        $appendReq = new AppendReq();
        $appendReq->setOptions($options);

        return $appendReq->serializeToString();
    }

    /** DeleteReq (streams.proto: `message DeleteReq { Options options = 1; }`). */
    /** @param string|array{0: 'revision', 1: int} $mode */
    public static function deleteReq(string $stream, string|array $mode): string
    {
        $options = new DeleteReq\Options();
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        if (\is_array($mode)) {
            $options->setRevision($mode[1]);
        } else {
            match ($mode) {
                'no_stream' => $options->setNoStream(new PBEmpty()),
                'any' => $options->setAny(new PBEmpty()),
                'stream_exists' => $options->setStreamExists(new PBEmpty()),
                default => throw new KurrentException("unknown expected-state mode \"$mode\""),
            };
        }

        $deleteReq = new DeleteReq();
        $deleteReq->setOptions($options);

        return $deleteReq->serializeToString();
    }

    /** TombstoneReq (streams.proto: `message TombstoneReq { Options options = 1; }`). */
    /** @param string|array{0: 'revision', 1: int} $mode */
    public static function tombstoneReq(string $stream, string|array $mode): string
    {
        $options = new TombstoneReq\Options();
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        if (\is_array($mode)) {
            $options->setRevision($mode[1]);
        } else {
            match ($mode) {
                'no_stream' => $options->setNoStream(new PBEmpty()),
                'any' => $options->setAny(new PBEmpty()),
                'stream_exists' => $options->setStreamExists(new PBEmpty()),
                default => throw new KurrentException("unknown expected-state mode \"$mode\""),
            };
        }

        $tombstoneReq = new TombstoneReq();
        $tombstoneReq->setOptions($options);

        return $tombstoneReq->serializeToString();
    }

    /**
     * ReadReq for a single stream.
     *
     * Wire shape (cited from the generated descriptor — rule 8 in the stubs):
     * Options{streamOption.stream{streamIdentifier=1 (field-3 bytes name),
     * revisionOption{revision=2|start=3|end=4}}, readDirection=3 (Backwards=1,
     * Forwards omitted), resolveLinks=4, countOption.count=5,
     * filterOption/noFilter, uuidOption{structured}, controlOption omitted}.
     * A filter on single-stream reads applies CLIENT-side (the wire filter
     * axis is a `$all` feature).
     */
    public static function readReq(string $stream, int $count, null|int|string $from = 'start', bool $backwards = false, bool $resolveLinks = false, bool $subscription = false): string
    {
        $streamOption = new ReadReq\Options\StreamOptions();
        $streamOption->setStreamIdentifier(self::streamIdentifier($stream));
        match ($from) {
            null, 'start' => $streamOption->setStart(new PBEmpty()),
            'end' => $streamOption->setEnd(new PBEmpty()),
            default => $streamOption->setRevision($from),
        };

        $options = new ReadReq\Options();
        $options->setStream($streamOption);
        $options->setReadDirection($backwards
            ? ReadReq\Options\ReadDirection::Backwards
            : ReadReq\Options\ReadDirection::Forwards);
        $options->setResolveLinks($resolveLinks);
        self::setCountOption($options, $count, $subscription);
        $options->setNoFilter(new PBEmpty());
        $options->setUuidOption(self::structuredUuidOption());

        $readReq = new ReadReq();
        $readReq->setOptions($options);

        return $readReq->serializeToString();
    }

    /**
     * ReadReq for `$all` — AllOptions{position=1/start=2/end=3} (asymmetric
     * with StreamOptions.end=4, cited in the generated descriptor).
     *
     * @param string|array{0:int,1:int}|null $from 'start'|'end'|Position pair
     */
    public static function readAllReq(string|array|null $from = 'start', int $count = 100, bool $backwards = false, null|ReadFilter $filter = null, bool $resolveLinks = false, bool $subscription = false): string
    {
        $allOption = new ReadReq\Options\AllOptions();
        match (true) {
            $from === null || $from === 'start' => $allOption->setStart(new PBEmpty()),
            $from === 'end' => $allOption->setEnd(new PBEmpty()),
            default => $allOption->setPosition((new ReadReq\Options\Position())
                ->setCommitPosition($from[0])
                ->setPreparePosition($from[1])),
        };

        $options = new ReadReq\Options();
        $options->setAll($allOption);
        $options->setReadDirection($backwards
            ? ReadReq\Options\ReadDirection::Backwards
            : ReadReq\Options\ReadDirection::Forwards);
        $options->setResolveLinks($resolveLinks);
        self::setCountOption($options, $count, $subscription);
        if ($filter === null) {
            $options->setNoFilter(new PBEmpty());
        } else {
            $options->setFilter(self::filterOptions($filter));
        }
        $options->setUuidOption(self::structuredUuidOption());

        $readReq = new ReadReq();
        $readReq->setOptions($options);

        return $readReq->serializeToString();
    }

    /**
     * ReadReq.Options.FilterOptions (field 7): oneof filter
     * {streamIdentifier=1 | eventType=2} (Expression{regex=1, prefix=2}),
     * oneof window {max=3 | count=4}, checkpointIntervalMultiplier=5.
     *
     * Wire semantics (grpcurl-verified 2026-11-11): a server-side filter
     * INCLUDES the matching events. The contract's exclude direction is
     * therefore expressed as a negative-lookahead regex (drop everything not
     * matching = keep only non-matches); the include direction maps 1:1 to
     * the prefix list.
     */
    private static function filterOptions(ReadFilter $filter): ReadReq\Options\FilterOptions
    {
        $expression = new ReadReq\Options\FilterOptions\Expression();
        self::applyExpression($expression, $filter);

        $filterOptions = new ReadReq\Options\FilterOptions();
        match ($filter->kind) {
            ReadFilterKind::StreamName => $filterOptions->setStreamIdentifier($expression),
            ReadFilterKind::EventTypePrefix => $filterOptions->setEventType($expression),
        };
        $filterOptions->setCount(new PBEmpty()); // window: unbounded search (shared by filtered reads AND filtered $all subscriptions — the server requires a window)
        $filterOptions->setCheckpointIntervalMultiplier(1); // governs checkpoint cadence on filtered subscriptions only; irrelevant for reads (min value 1)

        return $filterOptions;
    }

    /**
     * Parse AppendResp (google.rpc-style oneof): Success (current revision +
     * position) | WrongExpectedVersion (20.6.0 spellings + current ones).
     *
     * @return array{result:null|'success'|'wrong_expected_version',current_revision:null|int|'no_stream',position:null|array{commit:null|int,prepare:null|int},current:null|int|'no_stream',expected:null|int|string}
     */
    public static function parseAppendResponse(string $msg): array
    {
        $resp = new AppendResp();
        try {
            $resp->mergeFromString($msg);
        } catch (\Exception $error) {
            // server bytes, untyped by contract (same wrap as parseReadResponse)
            throw new KurrentException('malformed AppendResp frame', 0, $error);
        }

        $out = ['result' => null, 'current_revision' => null, 'position' => null, 'current' => null, 'expected' => null];
        $success = $resp->getSuccess();
        $wrong = $resp->getWrongExpectedVersion();
        if ($success !== null) {
            $out['result'] = 'success';
            // oneof accessors return the SET FIELD NAME (string), not an enum
            $out['current_revision'] = $success->getCurrentRevisionOption() === 'no_stream'
                ? 'no_stream'
                : (int) $success->getCurrentRevision();
            if ($success->getPositionOption() === 'position') {
                $position = $success->getPosition();
                $out['position'] = ['commit' => (int) ($position?->getCommitPosition() ?? 0), 'prepare' => (int) ($position?->getPreparePosition() ?? 0)];
            }
        } elseif ($wrong !== null) {
            $out['result'] = 'wrong_expected_version';
            // 6-11 = post-20.6.0 spellings; 1-5 = older ones
            // 20.6.0 spellings take precedence (oneof accessors = field names)
            $out['current'] = match ($wrong->getCurrentRevisionOption2060()) {
                'current_revision_20_6_0' => (int) $wrong->getCurrentRevision2060(),
                'no_stream_20_6_0' => 'no_stream',
                default => match ($wrong->getCurrentRevisionOption()) {
                    'current_revision' => (int) $wrong->getCurrentRevision(),
                    'current_no_stream' => 'no_stream',
                    default => null,
                },
            };
            $out['expected'] = match ($wrong->getExpectedRevisionOption2060()) {
                'expected_revision_20_6_0' => $wrong->getExpectedRevision2060(),
                'any_20_6_0' => 'any',
                'stream_exists_20_6_0' => 'stream_exists',
                'no_stream_20_6_0' => 'no_stream',
                default => match ($wrong->getExpectedRevisionOption()) {
                    'expected_revision' => $wrong->getExpectedRevision(),
                    'expected_any' => 'any',
                    'expected_stream_exists' => 'stream_exists',
                    'expected_no_stream' => 'no_stream',
                    default => null,
                },
            };
        }

        return $out;
    }

    /**
     * Parse ReadResp. The content oneof (ReadResp, streams.proto:95-105):
     * event=1 (with the `$>` link at event.link=2 when resolve_links is set),
     * subscription_confirmation=2 (carries subscription_id), checkpoint=3,
     * stream_not_found=4, caught_up=8, fell_behind=9 (the last two carry
     * their own resume checkpoint: stream_revision=2 / position=3 inside
     * their messages — the resume anchors the pump re-anchors from).
     *
     * @return ReadResponseShape
     */
    public static function parseReadResponse(string $msg, bool $withLink = false): array
    {
        $resp = new ReadResp();
        try {
            $resp->mergeFromString($msg);
        } catch (\Exception $error) {
            // server bytes, untyped by contract — a hostile/broken frame must
            // not escape as a vendor GPBDecodeException (frozen @throws)
            throw new KurrentException('malformed ReadResp frame', 0, $error);
        }

        if ($resp->getStreamNotFound() !== null) {
            return ['type' => 'stream_not_found'];
        }

        // subscription lifecycle sentinels (sent when count_option on the
        // ReadReq.Options was SubscriptionOptions): confirmation (field 2)
        // carries the server-assigned subscription id; caught-up/fell-behind
        // (fields 8/9) mark the historical→live transition; checkpoints
        // (field 3) are the \$all-filter resume positions
        if (($confirmation = $resp->getConfirmation()) !== null) {
            return ['type' => 'confirmation', 'subscription_id' => $confirmation->getSubscriptionId()];
        }
        if (($checkpoint = $resp->getCheckpoint()) !== null) {
            return ['type' => 'checkpoint', 'commit_position' => (int) $checkpoint->getCommitPosition(), 'prepare_position' => (int) $checkpoint->getPreparePosition()];
        }
        // caught_up/fell_behind carry their own resume checkpoints (streams
        // proto: stream_revision=2 for stream subscriptions, position=3 for
        // \$all) — optional fields, omitted when unpopulated
        if (($caughtUp = $resp->getCaughtUp()) !== null) {
            $resume = ['type' => 'caught_up'];
            $caughtUp->hasStreamRevision() && $resume['stream_revision'] = (int) $caughtUp->getStreamRevision();
            ($position = $caughtUp->getPosition()) !== null && $resume['position'] = ['commit' => (int) $position->getCommitPosition(), 'prepare' => (int) $position->getPreparePosition()];
            return $resume;
        }
        if (($fellBehind = $resp->getFellBehind()) !== null) {
            $resume = ['type' => 'fell_behind'];
            $fellBehind->hasStreamRevision() && $resume['stream_revision'] = (int) $fellBehind->getStreamRevision();
            ($position = $fellBehind->getPosition()) !== null && $resume['position'] = ['commit' => (int) $position->getCommitPosition(), 'prepare' => (int) $position->getPreparePosition()];
            return $resume;
        }

        $readEvent = $resp->getEvent();
        if ($readEvent === null) {
            return ['type' => 'unknown'];
        }

        $parsed = ['type' => 'event', 'event' => self::parseRecordedEvent($readEvent->getEvent())];
        $parsed['commit_position'] = (int) $readEvent->getCommitPosition(); // uint64 unset = 0, never null; normalized at the boundary
        if ($withLink && $readEvent->getLink() !== null) {
            $parsed['link'] = self::parseRecordedEvent($readEvent->getLink()); // the `$>` link's own envelope
        }

        return $parsed;
    }

    /** RecordedEvent → the read-side shape the client maps onto ResolvedEvent. */
    /** @return null|RecordedEventShape */
    private static function parseRecordedEvent(?ReadResp\ReadEvent\RecordedEvent $recorded): ?array
    {
        if ($recorded === null) {
            return null;
        }
        $metadata = [];
        /** @var \Google\Protobuf\Internal\MapField<string, string> $metadataMap */
        $metadataMap = $recorded->getMetadata();
        foreach ($metadataMap as $key => $value) {
            $metadata[$key] = $value;
        }

        return [
            'event_id' => self::parseUuid($recorded->getId()),
            'event_type' => $metadata['type'] ?? null,
            'content_type' => $metadata['content-type'] ?? null,
            'created_ticks' => $metadata['created'] ?? null,
            'stream_name' => $recorded->getStreamIdentifier()?->getStreamName() ?? '',
            'stream_revision' => (int) $recorded->getStreamRevision(),
            'commit_position' => (int) $recorded->getCommitPosition(),
            'prepare_position' => (int) $recorded->getPreparePosition(),
            'data' => $recorded->getData(),
            'custom_metadata' => $recorded->getCustomMetadata() ?: null,
            'metadata' => $metadata === [] ? null : $metadata,
        ];
    }

    /** shared.UUID oneof: structured=1 (Structured{most=1,least=2}) | string=2. */
    public static function parseUuid(?UUID $id): string
    {
        // a null id is a broken frame, not a TypeError (typed contract) —
        // ?UUID keeps the parameter typed while the missing-field shape stays
        // expressible on the wire
        $id !== null || throw new KurrentException('event id missing on the wire');
        $structured = $id->getStructured();
        if ($structured !== null) {
            $most = self::uint64Halves($structured->getMostSignificantBits());
            $least = self::uint64Halves($structured->getLeastSignificantBits());
            $bytes = \pack('N', $most[0]) . \pack('N', $most[1]) . \pack('N', $least[0]) . \pack('N', $least[1]);

            return \vsprintf('%s%s-%s-%s-%s-%s%s%s', \str_split(\bin2hex($bytes), 4));
        }
        // protoc 33.5 generates getString() (no underscore — the PHP-safe
        // rename only applies to message/class names, not methods); proto3
        // unset = '' — an empty string is a UUID with NEITHER form, a broken
        // frame (never a valid event id)
        $string = $id->getString();
        $string !== '' || throw new KurrentException('UUID with neither structured (1) nor string (2) form');

        return $string;
    }

    /** event_store.client.StreamIdentifier { bytes stream_name = 3 } — field 3! */
    private static function streamIdentifier(string $stream): StreamIdentifier
    {
        $identifier = new StreamIdentifier();
        $identifier->setStreamName($stream);

        return $identifier;
    }

    /** shared.UUID{structured} from 16 raw bytes (mirrors the Go client's id form). */
    private static function structuredUuid(string $bytes): UUID
    {
        $structured = new UUID\Structured();
        $structured->setMostSignificantBits(self::int64FromBytes(\substr($bytes, 0, 8)));
        $structured->setLeastSignificantBits(self::int64FromBytes(\substr($bytes, 8, 8)));

        $uuid = new UUID();
        $uuid->setStructured($structured);

        return $uuid;
    }

    /**
     * count_option oneof (ReadReq.Options field 5|6): reads carry a
     * force-encoded `count`; subscriptions carry SubscriptionOptions{}
     * instead (the server then streams confirmation + history + live events).
     */
    private static function setCountOption(ReadReq\Options $options, int $count, bool $subscription): void
    {
        if ($subscription) {
            $options->setSubscription(new ReadReq\Options\SubscriptionOptions());
        } else {
            $options->setCount($count);
        }
    }

    /**
     * The filter EXPRESSION shape shared by every FilterOptions (streams
     * reads AND persistent $all groups — same include/exclude semantics):
     * the server filter INCLUDES matching events (wire-verified), so the
     * include direction maps 1:1 to the prefix list and the exclude direction
     * is a negative-lookahead regex over the prefixes.
     */
    /**
     * @param \Event_store\Client\Streams\ReadReq\Options\FilterOptions\Expression|\Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions\FilterOptions\Expression $expression
     *        both generated Expression classes carry the same two accessors
     *        (repeated prefix + regex) — one include/exclude mapping serves both
     */
    public static function applyExpression(\Event_store\Client\Streams\ReadReq\Options\FilterOptions\Expression|\Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions\FilterOptions\Expression $expression, ReadFilter $filter): void
    {
        if ($filter->include) {
            foreach ($filter->strings as $prefix) {
                $expression->getPrefix()[] = $prefix;
            }
        } else {
            $alternatives = \implode('|', \array_map(static fn (string $prefix): string => \preg_quote($prefix, '/'), $filter->strings));
            $expression->setRegex('^(?!(?:' . $alternatives . '))');
        }
    }

    private static function structuredUuidOption(): ReadReq\Options\UUIDOption
    {
        $uuidOption = new ReadReq\Options\UUIDOption();
        $uuidOption->setStructured(new PBEmpty()); // uuidOption is REQUIRED by current servers (26.x)

        return $uuidOption;
    }

    /** int64 wire value from 8 big-endian bytes (PHP int is 64-bit; wraps to signed). */
    private static function int64FromBytes(string $eightBytes): int
    {
        $high = self::uint32FromBytes(\substr($eightBytes, 0, 4));
        $low = self::uint32FromBytes(\substr($eightBytes, 4, 4));

        return ($high << 32) | $low;
    }

    /**
     * A uint64 as the protoc stubs deliver it — int when it fits in PHP's
     * signed 64-bit, DECIMAL STRING when it does not — as the two unsigned
     * 32-bit halves [high, low]. Digit-wise accumulation keeps every
     * intermediate below 2^63 (the MSB-set case is COMMON for v4 UUIDs: the
     * old `$bits >> 32` on the string form saturated and corrupted the high
     * half silently).
     *
     * @return array{0: int, 1: int}
     */
    private static function uint64Halves(int|string $bits): array
    {
        if (\is_int($bits)) {
            return [$bits >> 32, $bits & 0xFFFFFFFF];
        }
        $high = 0;
        $low = 0;
        foreach (\str_split($bits) as $digit) {
            $low = $low * 10 + (int) $digit;
            $high = $high * 10 + ($low >> 32); // $low's bits above 32 carry up
            $low &= 0xFFFFFFFF;
        }

        return [$high, $low];
    }

    private static function uint32FromBytes(string $fourBytes): int
    {
        $parts = \unpack('N', $fourBytes);
        \is_array($parts) && \is_int($parts[1] ?? null) || throw new KurrentException('malformed uint32 wire bytes');
        return $parts[1];
    }

    /** @return array{0:string,1:string} [16 raw bytes, canonical hyphenated string] */
    public static function uuidBytesFromString(string $uuid): array
    {
        $hex = \str_replace('-', '', $uuid);
        if (\strlen($hex) !== 32 || !\ctype_xdigit($hex)) {
            throw new KurrentException(\sprintf('"%s" is not an RFC 4122 UUID string', $uuid));
        }

        $bytes = \hex2bin($hex);
        \is_string($bytes) || throw new KurrentException(\sprintf('"%s" hex does not decode (odd length?)', $uuid));

        return [$bytes, $uuid];
    }

    /** Turn the parsed append result into the typed contract exception. */
    public static function wrongExpectedVersion(mixed $current, mixed $expected, string $stream): WrongExpectedVersionException
    {
        return new WrongExpectedVersionException(
            currentRevision: \is_int($current) ? $current : null,
            expectedRevision: \is_int($expected) ? $expected : (\is_string($expected) ? $expected : null),
            message: \sprintf(
                'The stream "%s" changed during append (current=%s, expected=%s).',
                $stream,
                \var_export($current, true),
                \var_export($expected, true),
            ),
        );
    }
}
