<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Event_store\Client\PBEmpty;
use Event_store\Client\Persistent_subscriptions\CreateReq;
use Event_store\Client\Persistent_subscriptions\GetInfoReq;
use Event_store\Client\Persistent_subscriptions\GetInfoResp;
use Event_store\Client\Persistent_subscriptions\ListReq;
use Event_store\Client\Persistent_subscriptions\ListResp;
use Event_store\Client\Persistent_subscriptions\DeleteReq;
use Event_store\Client\Persistent_subscriptions\ReadReq;
use Event_store\Client\Persistent_subscriptions\ReplayParkedReq;
use Event_store\Client\Persistent_subscriptions\SubscriptionInfo;
use Event_store\Client\Persistent_subscriptions\UpdateReq;
use Event_store\Client\Persistent_subscriptions\ReadResp;
use Event_store\Client\StreamIdentifier;
use Event_store\Client\UUID;
use Kurrent\ConsumerStrategy;
use Kurrent\PersistentAllOptions;
use Kurrent\PersistentSubscriptionInfo;
use Kurrent\Exception\KurrentException;
use Kurrent\NackAction;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use Kurrent\PersistentSubscriptionSettings;

/**
 * Wire builders for the persistent-subscriptions service
 * (`event_store.client.persistent_subscriptions.Persistentsubscriptions`,
 * protos v1/persistent.proto) — same shape/parse discipline as
 * {@see StreamsProtocol}, distinct message types (the persistent ReadResp
 * carries only event=1 / subscription_confirmation=2 — no read sentinels:
 * the GROUP owns redelivery/checkpoints, not the exchange).
 *
 * The bidirectional Read exchange: ONE initial ReadReq frame upstream, then
 * AckReq/NackReq frames as the consumer acknowledges — the exchange stays
 * open (no half-close) until the subscription ends.
 *
     * @phpstan-import-type RecordedEventShape from \Kurrent\Amphp\StreamsProtocol
     * @phpstan-type PersistentReadResponseShape array{
     *   type: 'confirmation'|'event'|'unknown',
     *   event?: null|RecordedEventShape, link?: null|RecordedEventShape,
     *   subscription_id?: string, retry_count?: int}
     */
    final class PersistentSubscriptionsProtocol
{
    /** gRPC method path: `/event_store.client.persistent_subscriptions.Persistentsubscriptions/<Method>`. */
    public static function path(string $method): string
    {
        return \sprintf('/event_store.client.persistent_subscriptions.Persistentsubscriptions/%s', $method);
    }

    /** CreateReq: options{stream=4, group_name=2, settings=3}. */
    public static function createReq(string $stream, string $group, ?PersistentSubscriptionSettings $settings): string
    {
        $req = new CreateReq();
        self::managementOptions($req, $stream, $group, $settings, CreateReq\Settings::class, CreateReq\ConsumerStrategy::class);

        return $req->serializeToString();
    }

    /** UpdateReq: options{stream=4, group_name=2, settings=3} — settings REQUIRED. */
    public static function updateReq(string $stream, string $group, PersistentSubscriptionSettings $settings): string
    {
        $req = new UpdateReq();
        self::managementOptions($req, $stream, $group, $settings, UpdateReq\Settings::class, UpdateReq\ConsumerStrategy::class);

        return $req->serializeToString();
    }

    /** DeleteReq: options{stream_identifier=1, group_name=2}. */
    public static function deleteReq(string $stream, string $group): string
    {
        $options = new DeleteReq\Options();
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        $options->setGroupName($group);

        $req = new DeleteReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /**
     * ReadReq: options{stream_identifier=1, group_name=2, buffer_size=3,
     * uuid_option=4} — uuid_option REQUIRED by current servers (§5.9); the
     * buffer size is the official clients' default (500 pending events per
     * consumer).
     */
    public static function readReq(string $stream, string $group): string
    {
        $options = new ReadReq\Options();
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        $options->setGroupName($group);
        $options->setBufferSize(500);
        $options->setUuidOption((new ReadReq\Options\UUIDOption())->setStructured(new PBEmpty()));

        $req = new ReadReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** AckReq: id=1 (the confirmation's correlation id as bytes), ids=2 (event UUIDs). */
    public static function ackReq(string $subscriptionId, string $eventId): string
    {
        $ack = new ReadReq\Ack();
        $ack->setId($subscriptionId);
        $ack->getIds()[] = self::uuidFromString($eventId);

        $req = new ReadReq();
        $req->setAck($ack);

        return $req->serializeToString();
    }

    /** NackReq: id=1, ids=2, action=3 (Park/Retry/Skip/Stop), reason=4. */
    public static function nackReq(string $subscriptionId, string $eventId, NackAction $action, string $reason): string
    {
        $nack = new ReadReq\Nack();
        $nack->setId($subscriptionId);
        $nack->getIds()[] = self::uuidFromString($eventId);
        $nack->setAction($action->value);
        // the proto string is unbounded; the cap is OURS (same 256-byte
        // discipline as the trailer-path grpc-message cap — server bytes in
        // this direction are caller-supplied, so it is anti-abuse hygiene)
        // 256-byte cap that does not split a UTF-8 sequence (an invalid
        // trailing byte makes .NET's protobuf parser reject the WHOLE frame)
        $capped = \substr($reason, 0, 256);
        while ($capped !== '' && !\mb_check_encoding($capped, 'UTF-8')) {
            $capped = \substr($capped, 0, -1);
        }
        $nack->setReason($capped);

        $req = new ReadReq();
        $req->setNack($nack);

        return $req->serializeToString();
    }

    /**
     * Parse the persistent ReadResp (content oneof: event=1,
     * subscription_confirmation=2 — the confirmation id is the ack/nack
     * correlation id). Event arrays match StreamsProtocol's shape so the
     * client's shared resolvedEvent() helper applies.
     */
    /** @return PersistentReadResponseShape */
    public static function parseReadResponse(string $msg): array
    {
        $resp = new ReadResp();
        try {
            $resp->mergeFromString($msg);
        } catch (\Exception $error) {
            throw new KurrentException('malformed persistent ReadResp frame', 0, $error);
        }

        if (($confirmation = $resp->getSubscriptionConfirmation()) !== null) {
            return ['type' => 'confirmation', 'subscription_id' => $confirmation->getSubscriptionId()];
        }

        $readEvent = $resp->getEvent();
        if ($readEvent === null) {
            return ['type' => 'unknown'];
        }

        $parsed = ['type' => 'event', 'event' => self::parseRecordedEvent($readEvent->getEvent())];
        // retry_count (ReadEvent field 5, oneof with no_retry_count=6): how
        // many times the group already delivered this event — poison-pill
        // handling on the consumer side. Normalized here to an int on the
        // persistent path (no_retry_count = never retried = 0; wire-verified
        // live: first delivery 0, after a nack-retry 1) so null on the
        // envelope means exactly "not a persistent delivery".
        // retry_count rides the SAME event array (an optional shape member) —
        // a spread here would erase the RecordedEventShape for static analysis
        if (\is_array($parsed['event'])) {
            $parsed['event']['retry_count'] = $readEvent->hasRetryCount() ? $readEvent->getRetryCount() : 0;
        }
        // the $> link's OWN envelope: when the group delivers a resolved link,
        // the ACK/NACK correlation id is the LINK's id (the event the group
        // tracks) — the handle must ack the link, not the resolved target
        if ($readEvent->getLink() !== null) {
            $parsed['link'] = self::parseRecordedEvent($readEvent->getLink());
        }

        return $parsed;
    }

    /**
     * The persistent RecordedEvent is a DIFFERENT generated class than the
     * streams one, but every accessor matches — parsed with the same field
     * citations (event_store.client.RecordedEvent shared shape: id=1
     * UUID{structured=1|string=2}, stream_identifier=2{name=3}, revision=3,
     * prepare=4, commit=5, metadata map=6, custom=7, data=8).
     *
     * @return null|RecordedEventShape
     */
    private static function parseRecordedEvent(?\Event_store\Client\Persistent_subscriptions\ReadResp\ReadEvent\RecordedEvent $recorded): ?array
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
            'event_id' => StreamsProtocol::parseUuid($recorded->getId()),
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

    /** event UUID string -> shared.UUID{string=2} (the server echoes either form on ack). */
    private static function uuidFromString(string $uuid): UUID
    {
        return (new UUID())->setString($uuid);
    }

    /** event_store.client.StreamIdentifier { bytes stream_name = 3 } — field 3. */
    private static function streamIdentifier(string $stream): StreamIdentifier
    {
        $identifier = new StreamIdentifier();
        $identifier->setStreamName($stream);

        return $identifier;
    }

    /**
     * Create/Update share the options{stream=4, group_name=2, settings=3} shape.
     * The generated Options/StreamOptions classes are built DYNAMICALLY from
     * $req::class (one implementation for both req types — the accessors are
     * identical, protoc-generated) — every member access below is marked for
     * phpstan because the constructed class name is only known at runtime.
     */
    private static function managementOptions(\Event_store\Client\Persistent_subscriptions\CreateReq|\Event_store\Client\Persistent_subscriptions\UpdateReq $req, string $stream, string $group, ?PersistentSubscriptionSettings $settings, string $settingsClass, string $strategyClass): void
    {
        /** @var \Event_store\Client\Persistent_subscriptions\CreateReq\Options|\Event_store\Client\Persistent_subscriptions\UpdateReq\Options $options */
        $options = new ($req::class . '\Options');
        /** @var \Event_store\Client\Persistent_subscriptions\CreateReq\StreamOptions|\Event_store\Client\Persistent_subscriptions\UpdateReq\StreamOptions $streamOptions */
        $streamOptions = new ($req::class . '\StreamOptions');

        // start-from anchor (StreamOptions.revision_option: revision=2 |
        // start=3 | end=4): null = the official default — END of the stream
        // (new events only); an explicit revision is INCLUSIVE-pinned by the
        // group at create/update time (0 = the beginning)
        if ($settings?->startFrom !== null) {
            ($settings->startFrom >= 0) || throw new KurrentException('startFrom must be a non-negative stream revision');
            $streamOptions->setRevision($settings->startFrom);
        } else {
            $streamOptions->setEnd(new PBEmpty());
        }
        $streamOptions->setStreamIdentifier(self::streamIdentifier($stream));

        $options->setStream($streamOptions);
        $options->setGroupName($group);
        if ($settings !== null) {
            $options->setSettings(self::settings($settings, $settingsClass, $strategyClass));
        }

        $req->setOptions($options);
    }

    /**
     * Settings{resolve_links=1, extra_statistics=3, max_retry_count=5,
     * min_checkpoint_count=7, max_checkpoint_count=8, max_subscriber_count=9,
     * live_buffer_size=10, read_batch_size=11, history_buffer_size=12,
     * named_consumer_strategy=13 (deprecated-but-universal enum; the string
     * consumer_strategy=16 is for custom strategies), message_timeout oneof
     * (ticks=4 | ms=14), checkpoint_after oneof (ticks=6 | ms=15)}.
     *
     * The FULL set is always sent: unset int32 fields arrive as proto3 zeros
     * and the server validates them (create failed with "ReadBatchSize may
     * not be greater than or equal to BufferSize" when fields were sparse).
     * Unexposed knobs ride their OFFICIAL defaults (Node client table):
     * liveBufferSize 500, readBatchSize 20, historyBufferSize 500,
     * minCheckpointCount 10, maxCheckpointCount 1000, maxSubscriberCount 0
     * (unbounded), extraStatistics false, checkpointAfterMs 0.
     */
    private static function settings(PersistentSubscriptionSettings $settings, string $settingsClass, string $strategyClass): \Event_store\Client\Persistent_subscriptions\CreateReq\Settings|\Event_store\Client\Persistent_subscriptions\UpdateReq\Settings
    {
        /** @var CreateReq\Settings|UpdateReq\Settings $s */
        $s = new $settingsClass();
        $s->setResolveLinks($settings->resolveLinks);
        $s->setExtraStatistics(false);
        $s->setLiveBufferSize(500);
        $s->setReadBatchSize(20);
        $s->setHistoryBufferSize(500);
        $s->setMinCheckpointCount(10);
        $s->setMaxCheckpointCount(1000);
        $s->setMaxSubscriberCount(0);
        $s->setMaxRetryCount($settings->maxRetryCount);
        $s->setMessageTimeoutMs($settings->messageTimeoutMs);
        $s->setCheckpointAfterMs(0);
        // the enum is per-message nested (CreateReq.ConsumerStrategy vs
        // UpdateReq.ConsumerStrategy) and protoc generates CLASS CONSTANTS,
        // not native PHP enums — map by value explicitly
        $strategy = constant("$strategyClass::" . $settings->namedConsumerStrategy->name);
        \is_int($strategy) || throw new KurrentException('the consumer strategy class constant is not an int');
        $s->setNamedConsumerStrategy($strategy);

        return $s;
    }

    // --- $all groups (PersistentSubscribableToAll) ---------------------------

    /** CreateReq for an $all group: options{all=5, group_name=2, settings=3}. */
    public static function createAllReq(string $group, ?PersistentAllOptions $anchor, ?PersistentSubscriptionSettings $settings): string
    {
        $req = new CreateReq();
        self::managementAllOptions($req, $group, $anchor, $settings, CreateReq\Settings::class, CreateReq\ConsumerStrategy::class);

        return $req->serializeToString();
    }

    /**
     * UpdateReq for an $all group: options{all=5, group_name=2, settings=3} —
     * settings REQUIRED. A filter-bearing anchor THROWS: the proto's
     * UpdateReq.AllOptions has no filter oneof — an $all group's filter is
     * fixed at create (changing it = delete + re-create), and a silent drop
     * would leave the caller believing a data boundary moved.
     */
    public static function updateAllReq(string $group, ?PersistentAllOptions $anchor, PersistentSubscriptionSettings $settings): string
    {
        $anchor?->filter !== null && throw new KurrentException(
            'an $all group\'s filter is fixed at create — the update wire form has no filter field (change it via delete + re-create)',
        );

        $req = new UpdateReq();
        self::managementAllOptions($req, $group, $anchor, $settings, UpdateReq\Settings::class, UpdateReq\ConsumerStrategy::class);

        return $req->serializeToString();
    }

    /** DeleteReq for an $all group: options{all=3, group_name=2}. */
    public static function deleteAllReq(string $group): string
    {
        $options = new DeleteReq\Options();
        $options->setAll(new PBEmpty());
        $options->setGroupName($group);

        $req = new DeleteReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** ReadReq for an $all group: options{all=5, group_name=2, buffer_size=3, uuid_option=4}. */
    public static function readAllReq(string $group): string
    {
        $options = new ReadReq\Options();
        $options->setAll(new PBEmpty());
        $options->setGroupName($group);
        $options->setBufferSize(500);
        $options->setUuidOption((new ReadReq\Options\UUIDOption())->setStructured(new PBEmpty()));

        $req = new ReadReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** ReplayParkedReq for an $all group: options{group_name=1, all=3, no_limit=5}. */
    public static function replayParkedAllReq(string $group): string
    {
        $options = new ReplayParkedReq\Options();
        $options->setGroupName($group);
        $options->setAll(new PBEmpty());
        $options->setNoLimit(new PBEmpty());

        $req = new ReplayParkedReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** ReplayParkedReq for a stream group: options{group_name=1, stream_identifier=2, no_limit=5}. */
    public static function replayParkedReq(string $stream, string $group): string
    {
        $options = new ReplayParkedReq\Options();
        $options->setGroupName($group);
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        $options->setNoLimit(new PBEmpty());

        $req = new ReplayParkedReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** GetInfoReq for a stream group: options{stream_identifier=1, group_name=3}. */
    public static function getInfoReq(string $stream, string $group): string
    {
        $options = new GetInfoReq\Options();
        $options->setStreamIdentifier(self::streamIdentifier($stream));
        $options->setGroupName($group);

        $req = new GetInfoReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** GetInfoReq for an $all group: options{all=2, group_name=3}. */
    public static function getInfoAllReq(string $group): string
    {
        $options = new GetInfoReq\Options();
        $options->setAll(new PBEmpty());
        $options->setGroupName($group);

        $req = new GetInfoReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** ListReq: every group (list_all_subscriptions=1). */
    public static function listReq(): string
    {
        $options = new ListReq\Options();
        $options->setListAllSubscriptions(new PBEmpty());

        $req = new ListReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /** ListReq: every group on one stream (list_for_stream=2, stream=1). */
    public static function listForStreamReq(string $stream): string
    {
        $streamOption = new ListReq\StreamOption();
        $streamOption->setStream(self::streamIdentifier($stream));

        $options = new ListReq\Options();
        $options->setListForStream($streamOption);

        $req = new ListReq();
        $req->setOptions($options);

        return $req->serializeToString();
    }

    /**
     * Parse ListResp{repeated SubscriptionInfo subscriptions=1} into the
     * contract VO rows.
     *
     * @return list<PersistentSubscriptionInfo>
     */
    public static function parseListResponse(string $msg): array
    {
        $resp = new ListResp();
        try {
            $resp->mergeFromString($msg);
        } catch (\Exception $error) {
            throw new KurrentException('malformed persistent ListResp frame', 0, $error);
        }

        $rows = [];
        foreach ($resp->getSubscriptions() as $info) {
            $rows[] = self::parseSubscriptionInfo($info);
        }

        return $rows;
    }

    /** GetInfoResp{SubscriptionInfo subscription=1} -> contract VO. */
    public static function parseGetInfoResponse(string $msg): PersistentSubscriptionInfo
    {
        $resp = new GetInfoResp();
        try {
            $resp->mergeFromString($msg);
        } catch (\Exception $error) {
            throw new KurrentException('malformed persistent GetInfoResp frame', 0, $error);
        }

        $row = $resp->getSubscriptionInfo() ?? throw new KurrentException('persistent GetInfoResp carries no SubscriptionInfo');

        return self::parseSubscriptionInfo($row);
    }

    /**
     * SubscriptionInfo -> PersistentSubscriptionInfo (the operational subset;
     * the proto row\'s buffer diagnostics stay server-internal).
     */
    private static function parseSubscriptionInfo(SubscriptionInfo $info): PersistentSubscriptionInfo
    {
        $connections = [];
        foreach ($info->getConnections() as $connection) {
            $connections[] = [
                'from' => self::capped($connection->getFrom()),
                'username' => self::capped($connection->getUsername()),
                'averageItemsPerSecond' => (int) $connection->getAverageItemsPerSecond(),
                'totalItems' => (int) $connection->getTotalItems(),
                'availableSlots' => $connection->getAvailableSlots(),
            ];
        }

        $source = $info->getEventSource();

        return new PersistentSubscriptionInfo(
            eventSource: self::capped($source) ?: null,
            groupName: self::capped($info->getGroupName()),
            status: self::capped($info->getStatus()),
            lastCheckpointedEventPosition: self::capped($info->getLastCheckpointedEventPosition()) ?: null,
            lastKnownEventPosition: self::capped($info->getLastKnownEventPosition()) ?: null,
            resolveLinks: $info->getResolveLinkTos(),
            startFrom: self::capped($info->getStartFrom()) ?: null,
            messageTimeoutMs: $info->getMessageTimeoutMilliseconds(),
            maxRetryCount: $info->getMaxRetryCount(),
            namedConsumerStrategy: self::capped($info->getNamedConsumerStrategy()) ?: null,
            parkedMessageCount: (int) $info->getParkedMessageCount(),
            totalInFlightMessages: $info->getTotalInFlightMessages(),
            averagePerSecond: $info->getAveragePerSecond(),
            totalItems: (int) $info->getTotalItems(),
            connections: $connections,
        );
    }

    /**
     * Server-controlled strings reaching userland (log-injection surface in
     * multi-tenant clusters — another tenant's group name could forge log
     * lines): same 256-byte discipline as the trailer path.
     */
    private static function capped(string $value): string
    {
        return Protobuf::sanitizeServerText($value);
    }

    /**
     * The $all management options share the create/update shape:
     * options{all=5 (CreateReq) | 5 (UpdateReq), group_name=2, settings=3},
     * with AllOptions{position=1|start=2|end=3, filter=4|no_filter=5}.
     */
    private static function managementAllOptions(\Event_store\Client\Persistent_subscriptions\CreateReq|\Event_store\Client\Persistent_subscriptions\UpdateReq $req, string $group, ?PersistentAllOptions $anchor, ?PersistentSubscriptionSettings $settings, string $settingsClass, string $strategyClass): void
    {
        /** @var \Event_store\Client\Persistent_subscriptions\CreateReq\Options|\Event_store\Client\Persistent_subscriptions\UpdateReq\Options $options */
        $options = new ($req::class . '\\Options');
        /** @var \Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions|\Event_store\Client\Persistent_subscriptions\UpdateReq\AllOptions $allOptions */
        $allOptions = new ($req::class . '\\AllOptions');

        // anchor: explicit position (INCLUSIVE) | start | end (default)
        $anchorPosition = $anchor?->position;
        if ($anchorPosition !== null) {
            /** @var \Event_store\Client\Persistent_subscriptions\CreateReq\Position|\Event_store\Client\Persistent_subscriptions\UpdateReq\Position $position */
            $position = new ($req::class . '\\Position');
            $position->setCommitPosition($anchorPosition->commitPosition);
            $position->setPreparePosition($anchorPosition->preparePosition);
            $allOptions->setPosition($position);
        } elseif ($anchor !== null && !$anchor->fromEnd) {
            $allOptions->setStart(new PBEmpty());
        } else {
            $allOptions->setEnd(new PBEmpty());
        }

        // the server-side filter axis — CREATE-only: the proto's
        // UpdateReq.AllOptions has NO filter oneof (an $all group's filter is
        // fixed at create; changing it means delete + re-create)
        if ($req instanceof CreateReq) {
            /** @var \Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions $allOptions */
            if ($anchor?->filter !== null) {
                $allOptions->setFilter(self::allFilterOptions($anchor->filter));
            } else {
                $allOptions->setNoFilter(new PBEmpty());
            }
        }

        $options->setAll($allOptions);
        $options->setGroupName($group);
        if ($settings !== null) {
            $options->setSettings(self::settings($settings, $settingsClass, $strategyClass));
        }

        $req->setOptions($options);
    }

    /**
     * CreateReq.AllOptions.FilterOptions{filter oneof: stream_identifier=1 |
     * event_type=2, window oneof: max=3 | count=4, checkpoint_interval_multiplier=5}
     * — the same wire rules as the streams-read filter: the server REQUIRES a
     * window, the multiplier governs checkpoint cadence.
     */
    /** @return \Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions\FilterOptions */
    private static function allFilterOptions(ReadFilter $filter): \Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions\FilterOptions
    {
        $expression = new \Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions\FilterOptions\Expression();
        StreamsProtocol::applyExpression($expression, $filter); // same include/exclude shape

        $filterOptions = new \Event_store\Client\Persistent_subscriptions\CreateReq\AllOptions\FilterOptions();
        match ($filter->kind) {
            ReadFilterKind::StreamName => $filterOptions->setStreamIdentifier($expression),
            ReadFilterKind::EventTypePrefix => $filterOptions->setEventType($expression),
        };
        $filterOptions->setCount(new PBEmpty()); // window: unbounded search (server-required)
        $filterOptions->setCheckpointIntervalMultiplier(1); // checkpoint cadence on filtered groups

        return $filterOptions;
    }
}
