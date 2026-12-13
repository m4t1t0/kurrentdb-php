<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\DeferredCancellation;
use Kurrent\CatchupSubscription;
use Kurrent\ResolvedEvent;
use Kurrent\SubscriptionEndState;
use Kurrent\SubscriptionLifecycle;

/**
 * The amphp catch-up subscription handle: drives a long-lived server-streamed
 * read whose count_option is SubscriptionOptions — the server confirms the
 * subscription, replays history, then pushes live events indefinitely.
 *
 * Lifecycle: `stop()` cancels the deferred cancellation — the pending body
 * read throws `CancelledException`, the pump ends cleanly, and the transport
 * closes in `finally` (which also cancels the token explicitly). Abandoning
 * the iterator without `stop()` closes the transport too — the handle's
 * destructor cancels the token. The handle is single-use: a second
 * `getIterator()` throws rather than silently re-subscribing.
 */
final class AmphpCatchupSubscription implements CatchupSubscription, SubscriptionLifecycle
{
    private ?string $id = null;

    private null|SubscriptionEndState $endState = null;

    /** @var \Closure(): \Generator<int, ResolvedEvent, mixed, void>|null */
    private ?\Closure $pump = null;

    public function __construct(
        private readonly DeferredCancellation $cancellation,
    ) {}

    /**
     * @internal called once by the client when the subscription is assembled
     * @param \Closure(): \Generator<int, ResolvedEvent, mixed, void> $pump
     *        lazily-invoked generator factory; runs on first iteration.
     *        Separate from construction because the pump closes over this
     *        handle (to receive the confirmation id).
     */
    public function setPump(\Closure $pump): void
    {
        $this->pump ??= $pump;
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

    /** @var \Generator<int, ResolvedEvent, mixed, void>|null — latched: ONE iterator per subscription */
    private ?\Generator $iterator = null;

    public function getIterator(): \Generator
    {
        // LATCHED on purpose: re-iterating would open a SECOND server-side
        // subscription (double delivery of every event, one transport per
        // iteration) — consume the subscription once; if you need replay,
        // subscribe again with an explicit anchor.
        $this->iterator === null || throw new \LogicException(
            'subscription already consumed — subscribe again for replay (a second iteration would silently double-deliver)',
        );
        $pump = $this->pump ?? throw new \LogicException('subscription pump not attached');

        return $this->iterator = $pump();
    }

    public function stop(): void
    {
        $this->endState ??= SubscriptionEndState::ClientStopped;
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
        // abandonment (no stop()): cancel so the transport closes even when
        // the pump is suspended mid-read and its `finally` will not run soon
        $this->cancellation->cancel();
    }
}
