<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Capability interface: `$all`-based persistent subscription groups (added
 * post-freeze on TOP of {@see PersistentSubscribable} — implementing it is
 * OPTIONAL even for implementations that carry the stream-based capability).
 *
 * An `$all` group has the same lifecycle as a stream group, anchored on the
 * global log with an optional SERVER-side filter axis (the same
 * `ReadFilter`/`FilterOptions` shape `$all` reads use).
 */
interface PersistentSubscribableToAll extends PersistentSubscribable
{
    /**
     * Create an `$all` subscription group. Fails if the group already exists
     * (server answers ALREADY_EXISTS).
     *
     * @param PersistentAllOptions|null $anchor null = fromEnd (new events
     *        only); a filter attaches here — CREATE-only (the update wire
     *        form has no filter field)
     * @param PersistentSubscriptionSettings|null $settings null = the
     *        official-client defaults (see PersistentSubscriptionSettings)
     */
    public function createPersistentSubscriptionToAll(string $group, ?PersistentAllOptions $anchor = null, ?PersistentSubscriptionSettings $settings = null, ?CallOptions $options = null): void;

    /**
     * Update an `$all` group's anchor and settings (in-flight deliveries are
     * not affected). The ANCHOR's filter must be null — the update wire form
     * has no filter field (a filter is fixed at create; changing it = delete
     * + re-create). Fails if the group does not exist.
     */
    public function updatePersistentSubscriptionToAll(string $group, ?PersistentAllOptions $anchor, PersistentSubscriptionSettings $settings, ?CallOptions $options = null): void;

    /**
     * Delete an `$all` group (its parked messages and state go with it).
     */
    public function deletePersistentSubscriptionToAll(string $group, ?CallOptions $options = null): void;

    /**
     * Subscribe this consumer to an `$all` group.
     *
     * The subscription is LAZY — the request fires on first iteration, so a
     * missing group surfaces THERE (the catch-all carries the server's
     * `persistent-subscription-does-not-exist` trailer).
     *
     * @param CallOptions|null $options per-call knobs — on a live
     *        subscription `timeoutMs` is ignored (no deadline by design),
     *        `inactivityTimeoutSec` is the liveness deadline, and `stop()`
     *        is the terminator
     */
    public function subscribeToPersistentToAll(string $group, ?CallOptions $options = null): PersistentSubscription;

    /**
     * Replay an `$all` group's parked messages (all of them — `no_limit`).
     */
    public function replayParkedToAll(string $group, ?CallOptions $options = null): void;
}
