<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Capability interface: post-mortem visibility into WHY a subscription
 * iterator ended (implemented by the amphp subscription handles; check with
 * `instanceof` — the frozen return types of the subscribe methods cannot
 * carry it directly).
 *
 * `endState()` is null while the iterator is still running (or before the
 * first iteration); after the iterator completes it is always set — a clean
 * `foreach` fall-through can only follow {@see CatchupSubscription::stop()}
 * or {@see PersistentSubscription::stop()}.
 */
interface SubscriptionLifecycle
{
    /**
     * Why the iterator ended, or null while it is still running / not started.
     */
    public function endState(): null|SubscriptionEndState;
}
