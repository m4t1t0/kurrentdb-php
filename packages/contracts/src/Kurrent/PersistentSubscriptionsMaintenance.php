<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Capability interface: INSPECT and MAINTAIN persistent subscription groups
 * (added post-freeze — optional). Covers both axes: stream groups and `$all`
 * groups (the `$all` group's lifecycle lives on {@see PersistentSubscribableToAll}).
 */
interface PersistentSubscriptionsMaintenance
{
    /**
     * Replay a stream group's parked messages (all of them — `no_limit`).
     */
    public function replayParked(string $stream, string $group, ?CallOptions $options = null): void;

    /**
     * The server's view of a stream group (settings, checkpoint, parked count,
     * in-flight messages, connected consumers).
     */
    public function getPersistentSubscriptionInfo(string $stream, string $group, ?CallOptions $options = null): PersistentSubscriptionInfo;

    /**
     * The server's view of an `$all` group.
     */
    public function getPersistentSubscriptionInfoToAll(string $group, ?CallOptions $options = null): PersistentSubscriptionInfo;

    /**
     * Every persistent subscription group in the database.
     *
     * @return list<PersistentSubscriptionInfo>
     */
    public function listPersistentSubscriptions(?CallOptions $options = null): array;

    /**
     * Every group on one stream.
     *
     * @return list<PersistentSubscriptionInfo>
     */
    public function listPersistentSubscriptionsForStream(string $stream, ?CallOptions $options = null): array;
}
