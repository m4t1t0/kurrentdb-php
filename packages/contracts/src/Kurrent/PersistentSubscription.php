<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * A live persistent subscription handle: the server-side group manages
 * redelivery, competing consumers and checkpoints; this handle delivers the
 * events assigned to THIS consumer and acknowledges them.
 *
 * The contract is EXPLICIT ack/nack (unlike catch-up subscriptions, where
 * delivery is fire-and-forget): an unacked event stays unacked and will be
 * redelivered by the group after the message timeout — possibly to another
 * consumer. `{@see ack()}` the events you processed; `{@see nack()}` the
 * ones you could not.
 *
 * Iterating yields the events the group assigns to this consumer and does
 * NOT end on its own; terminate it with {@see stop()}.
 */
/** @extends \IteratorAggregate<int, \Kurrent\ResolvedEvent> */
interface PersistentSubscription extends \IteratorAggregate
{
    /**
     * The server-assigned subscription correlation id (used internally for
     * acks/nacks). Empty until the server confirms the subscription.
     */
    public function id(): string;

    /**
     * SINGLE-USE: a second `getIterator()` throws \LogicException
     * (re-iterating would re-enter the group as a second consumer).
     *
     * @return \Generator<int, ResolvedEvent, mixed, void> the frozen shape: values only (foreach never sends; TReturn is void because stop() ends the loop, not a return value)
     * @throws Exception\KurrentException on transport failure
     * @throws \LogicException on a second iteration
     */
    public function getIterator(): \Generator;

    /**
     * Acknowledge an event as processed (the group's checkpoint moves past
     * it). Acked events are never redelivered.
     */
    public function ack(ResolvedEvent $event): void;

    /**
     * Negatively acknowledge an event: the group redelivers it per
     * `$action` (Park / Retry / Skip / Stop). The `$reason` is informational
     * (server-side logs / subscription info).
     */
    public function nack(ResolvedEvent $event, NackAction $action, string $reason = ''): void;

    /**
     * Terminate this consumer's subscription: the pending read is cancelled,
     * the iterator finishes cleanly, and the transport closes. Idempotent.
     */
    public function stop(): void;
}
