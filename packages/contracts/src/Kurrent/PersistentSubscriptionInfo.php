<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * The server's view of a persistent subscription group (GetInfo/ListResp's
 * `SubscriptionInfo`) — the operational subset a caller needs; the full proto
 * row also carries buffer diagnostics (live/retry/read buffer counts) that
 * stay server-internal here.
 *
 * Positions are the server's STRING form (`last_checkpointed_event_position`
 * etc. — e.g. "C:1712/P:1712" or "-1"); the VO does not re-parse them.
 */
final readonly class PersistentSubscriptionInfo
{
    /**
     * @param null|string $eventSource the stream name, or `$all` for `$all` groups
     * @param string $status e.g. "Running"/"Stopped" — server vocabulary, verbatim
     * @param null|string $lastCheckpointedEventPosition the group's checkpoint
     * @param null|string $startFrom the configured anchor (string form)
     * @param null|string $namedConsumerStrategy the strategy in the server's spelling
     * @param list<array{from:string,username:string,averageItemsPerSecond:int,totalItems:int,availableSlots:int}> $connections
     */
    public function __construct(
        public null|string $eventSource,
        public string $groupName,
        public string $status,
        public null|string $lastCheckpointedEventPosition = null,
        public null|string $lastKnownEventPosition = null,
        public null|bool $resolveLinks = null,
        public null|string $startFrom = null,
        public null|int $messageTimeoutMs = null,
        public null|int $maxRetryCount = null,
        public null|string $namedConsumerStrategy = null,
        public null|int $parkedMessageCount = null,
        public null|int $totalInFlightMessages = null,
        public null|int $averagePerSecond = null,
        public null|int $totalItems = null,
        public array $connections = [],
    ) {}
}
