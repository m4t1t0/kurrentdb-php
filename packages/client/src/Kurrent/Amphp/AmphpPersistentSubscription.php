<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\DeferredCancellation;
use Kurrent\NackAction;
use Kurrent\PersistentSubscription;
use Kurrent\ResolvedEvent;
use Kurrent\SubscriptionEndState;
use Kurrent\SubscriptionLifecycle;

/**
 * The amphp persistent-subscription handle: drives the bidirectional Read
 * exchange (events down, acks/nacks up). Ack/nack frames are queued onto the
 * exchange's outbound stream — they ride the SAME HTTP/2 stream as the read.
 *
 * Lifecycle: `stop()` cancels the deferred cancellation — the pending body
 * read throws `CancelledException`, the pump ends cleanly, and the outbound
 * stream EOFs (half-close) in `finally`. Abandoning the iterator closes the
 * transport too (destructor cancels). Single-use: a second `getIterator()`
 * throws rather than silently re-subscribing.
 */
final class AmphpPersistentSubscription implements PersistentSubscription, SubscriptionLifecycle
{
    private ?string $id = null;

    private null|SubscriptionEndState $endState = null;

    /** @var \Closure(): \Generator<int, ResolvedEvent, mixed, void>|null */
    private ?\Closure $pump = null;

    /** @var \Generator<int, ResolvedEvent, mixed, void>|null — latched: ONE iterator per subscription */
    private ?\Generator $iterator = null;

    private ?AckOutbound $outbound = null;

    public function __construct(
        private readonly DeferredCancellation $cancellation,
    ) {}

    /** @internal called once by the client when the subscription is assembled */
    /** @param \Closure(): \Generator<int, ResolvedEvent, mixed, void> $pump */
    public function setPump(\Closure $pump, AckOutbound $outbound): void
    {
        $this->pump ??= $pump;
        $this->outbound ??= $outbound;
    }

    public function id(): string
    {
        return $this->id ?? '';
    }

    /** @internal called by the pump when the server confirms the subscription */
    public function setId(string $id): void
    {
        $this->id ??= $id;
    }

    public function getIterator(): \Generator
    {
        // LATCHED on purpose: re-iterating would re-enter the group as a
        // SECOND consumer — consume the subscription once.
        $this->iterator === null || throw new \LogicException(
            'subscription already consumed — subscribe again for a new consumer of the group',
        );
        $pump = $this->pump ?? throw new \LogicException('subscription pump not attached');

        return $this->iterator = $pump();
    }

    public function ack(ResolvedEvent $event): void
    {
        ($this->outbound ?? throw new \LogicException('outbound stream not attached (setPump never ran)'))->push(Protobuf::grpcFrame(PersistentSubscriptionsProtocol::ackReq($this->correlationId(), $this->deliveryId($event))));
    }

    public function nack(ResolvedEvent $event, NackAction $action, string $reason = ''): void
    {
        ($this->outbound ?? throw new \LogicException('outbound stream not attached (setPump never ran)'))->push(Protobuf::grpcFrame(PersistentSubscriptionsProtocol::nackReq($this->correlationId(), $this->deliveryId($event), $action, $reason)));
    }

    /**
     * The id the GROUP tracks for this delivery: a resolved `$>` delivery
     * tracks the LINK's id — acking the resolved target's id would match
     * nothing and the event would redeliver forever (checkpoints stall).
     */
    private function deliveryId(ResolvedEvent $event): string
    {
        return $event->link->eventId ?? $event->eventId; // ?? swallows the null-link read
    }

    public function stop(): void
    {
        // EOF the request side FIRST: the body writer wakes and half-closes
        // the exchange cleanly — cancelling the token first would abort the
        // write mid-stream and poison the pooled connection
        $this->endState ??= SubscriptionEndState::ClientStopped;
        ($this->outbound ?? throw new \LogicException('outbound stream not attached (setPump never ran)'))->close();
        $this->cancellation->cancel();
    }

    public function endState(): null|SubscriptionEndState
    {
        return $this->endState;
    }

    /** @internal called by the pump when the exchange ends outside a stop() */
    public function markEnded(SubscriptionEndState $state): void
    {
        $this->endState ??= $state;
    }

    public function __destruct()
    {
        // abandonment (no stop()): close then cancel, same ordering
        $this->outbound?->close();
        $this->cancellation->cancel();
    }

    private function correlationId(): string
    {
        return $this->id ?? throw new \LogicException('ack/nack before the server confirmed the subscription (an event arrived without a confirmation frame)');
    }
}
