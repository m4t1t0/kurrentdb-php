<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Settings for a persistent subscription group (the `PersistentSubscribable`
 * capability). The defaults mirror the official clients' defaults (the
 * server validates the ARRIVED settings message — unset int32 fields arrive
 * as proto3 zeros and fail validation, so "sparse" settings cannot ride the
 * wire; knobs the VO does not expose are sent at their official defaults:
 * liveBufferSize 500, readBatchSize 20, historyBufferSize 500,
 * minCheckpointCount 10, maxCheckpointCount 1000, maxSubscriberCount 0
 * (unbounded), extraStatistics false).
 *
 * The `$all`-group variant (CreateReq.Options.all, with its own filter axis)
 * is deliberately out of v0.3 scope: stream-based groups only.
 */
final class PersistentSubscriptionSettings
{
    /**
     * @param bool $resolveLinks resolve `$>` links to their target events
     * @param null|int $startFrom the stream revision the group starts from
     *        (0 = the beginning); null = the official default — the END of
     *        the stream (new events only)
     * @param int $messageTimeoutMs how long a delivered event stays unacked
     *        before redelivery
     * @param int $maxRetryCount redelivery attempts before parking
     * @param ConsumerStrategy $namedConsumerStrategy which consumer gets
     *        which event
     */
    public function __construct(
        public readonly bool $resolveLinks = false,
        public readonly null|int $startFrom = null,
        public readonly int $messageTimeoutMs = 30_000,
        public readonly int $maxRetryCount = 10,
        public readonly ConsumerStrategy $namedConsumerStrategy = ConsumerStrategy::RoundRobin,
    ) {}

    public static function default(): self
    {
        return new self();
    }
}
