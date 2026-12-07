<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Capability interface: server-managed persistent subscription groups (added
 * post-freeze — implementing it is OPTIONAL for a `KurrentClientInterface`
 * implementation). v0.3 scope: STREAM-based groups; `$all`-based groups
 * (with their own filter axis) are a later addition.
 *
 * A group persists on the server across consumers and restarts: redelivery,
 * competing consumers and checkpoints are the SERVER's job (the catch-up
 * subscription's are the client's).
 */
interface PersistentSubscribable
{
    /**
     * Create a persistent subscription group on a stream. Fails if the group
     * already exists (server answers ALREADY_EXISTS).
     *
     * @param PersistentSubscriptionSettings|null $settings null = the
     *        official-client defaults (the wire requires the FULL settings
     *        set — sparse settings arrive as proto3 zeros and the server
     *        rejects them; see PersistentSubscriptionSettings docblock)
     */
    public function createPersistentSubscription(string $stream, string $group, ?PersistentSubscriptionSettings $settings = null, ?CallOptions $options = null): void;

    /**
     * Update a group's settings (existing in-flight deliveries are not
     * affected). Fails if the group does not exist.
     */
    public function updatePersistentSubscription(string $stream, string $group, PersistentSubscriptionSettings $settings, ?CallOptions $options = null): void;

    /**
     * Delete a group (its parked messages and state go with it).
     */
    public function deletePersistentSubscription(string $stream, string $group, ?CallOptions $options = null): void;

    /**
     * Subscribe this consumer to a group. The returned handle yields the
     * events assigned to this consumer; ack/nack them explicitly.
     *
     * The subscription is LAZY — the request fires on first iteration, so a
     * missing group surfaces THERE (the server answers
     * `persistent-subscription-does-not-exist`; the catch-all carries it).
     *
     * @param CallOptions|null $options per-call knobs — on a live
     *        subscription `timeoutMs` is ignored (no deadline by design),
     *        `inactivityTimeoutSec` is the liveness deadline, and `stop()`
     *        is the terminator
     * @throws Exception\KurrentException on transport failure (from
     *         `getIterator()`)
     */
    public function subscribeToPersistent(string $stream, string $group, ?CallOptions $options = null): PersistentSubscription;
}
