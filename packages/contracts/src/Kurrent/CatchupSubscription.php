<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * A live catch-up subscription handle.
 *
 * Iterating yields {@see ResolvedEvent}s from the anchor point to the head,
 * then follows live events indefinitely — the iterator does NOT end on its
 * own; terminate it with {@see stop()} (or abandon it, which closes the
 * transport on destruction).
 *
 * The server confirms the subscription before the first event: `id()` returns
 * the server-assigned subscription id (empty string until confirmed).
 *
 * The log marker sentinels the server interleaves (caught-up/fell-behind,
 * and checkpoints on filtered `$all` subscriptions) are handled by the
 * transport and NOT yielded — callers see only real events. A fell-behind
 * (the server dropped events while the client was too slow) transparently
 * RE-ANCHORS the read at the last checkpoint and replays the skipped range,
 * so no events are silently lost.
 */
/** @extends \IteratorAggregate<int, \Kurrent\ResolvedEvent> */
interface CatchupSubscription extends \IteratorAggregate
{
    /**
     * The server-assigned subscription id (RFC 4122 UUID string). Empty until
     * the server confirms the subscription (before the first event arrives).
     */
    public function id(): string;

    /**
     * SINGLE-USE: a second `getIterator()` throws \LogicException
     * (re-iterating would silently double-deliver every event).
     *
     * @return \Generator<int, ResolvedEvent, mixed, void> the frozen shape: values only (foreach never sends; TReturn is void because stop() ends the loop, not a return value)
     * @throws Exception\KurrentException on transport failure
     * @throws \LogicException on a second iteration
     */
    public function getIterator(): \Generator;

    /**
     * Terminate the subscription: the pending read is cancelled, the iterator
     * finishes cleanly, and the transport closes. Idempotent.
     */
    public function stop(): void;
}
