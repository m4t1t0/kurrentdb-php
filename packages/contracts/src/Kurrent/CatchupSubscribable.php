<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Capability interface: live catch-up subscriptions (added post-freeze —
 * ADR-0004's subscription additions; implementing it is OPTIONAL for a
 * `KurrentClientInterface` implementation).
 *
 * Catch-up subscriptions replay from the anchor point to the head, then
 * follow live events indefinitely (the iterator never ends on its own —
 * terminate with {@see CatchupSubscription::stop()}).
 */
interface CatchupSubscribable
{
    /**
     * Subscribe to a single stream.
     *
     * @param SubscribeOptions|null $subscribeOptions `SubscribeOptions::stream($revision, ...)`:
     *        null revision = start of stream; `fromEnd` anchors at the end
     * @param CallOptions|null $options per-call knobs — on a live
     *        subscription `timeoutMs` is ignored (no deadline by design),
     *        `inactivityTimeoutSec` is the liveness deadline (dead-peer
     *        detection), and `stop()` is the terminator
     */
    public function subscribeToStream(string $stream, ?SubscribeOptions $subscribeOptions = null, ?CallOptions $options = null): CatchupSubscription;

    /**
     * Subscribe to `$all`, optionally filtered (the server-side filter axis).
     *
     * @param SubscribeOptions|null $subscribeOptions `SubscribeOptions::all($position, ...)`:
     *        null position = start of the log
     * @param CallOptions|null $options per-call knobs — on a live
     *        subscription `timeoutMs` is ignored (no deadline by design),
     *        `inactivityTimeoutSec` is the liveness deadline (dead-peer
     *        detection), and `stop()` is the terminator
     */
    public function subscribeToAll(?SubscribeOptions $subscribeOptions = null, ?CallOptions $options = null): CatchupSubscription;
}
