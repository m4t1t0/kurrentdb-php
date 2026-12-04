<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

/**
 * The upstream half of the persistent-subscription Read exchange: the request
 * body stream yields the initial ReadReq frame, then Ack/Nack frames as the
 * consumer acknowledges, and EOFs when the subscription ends (which is what
 * half-closes the exchange). The server streams events down the response
 * WHILE this side stays open.
 *
 * Suspends `read()` between acks (Revolt suspension — the exchange must stay
 * open, not end early) and wakes on the next push.
 */
final class AckOutbound implements \IteratorAggregate, \Amp\ByteStream\ReadableStream
{
    /** @var list<string> */
    private array $buffer = [];

    /** @var list<\Amp\DeferredFuture> readers waiting for the next frame */
    private array $readers = [];

    private bool $closed = false;

    public function __construct(private readonly string $firstFrame)
    {
        $this->buffer[] = $firstFrame;
    }

    /** Queue one gRPC-framed Ack/Nack and wake a suspended read(). */
    public function push(string $frame): void
    {
        $this->closed || $this->buffer[] = $frame;
        $this->drain();
    }

    public function read(?\Amp\Cancellation $cancellation = null): ?string
    {
        if ($this->buffer !== []) {
            return \array_shift($this->buffer);
        }
        if ($this->closed) {
            return null; // EOF: half-close the exchange
        }

        $deferred = new \Amp\DeferredFuture();
        $this->readers[] = $deferred;
        try {
            $deferred->getFuture()->await($cancellation);
        } catch (\Amp\CancelledException $error) {
            // the exchange is being torn down: EOF cleanly instead of aborting
            // mid-body-write (a mid-write abort poisons the pooled connection —
            // amphp then re-dispatches the NEXT request and its one-shot body
            // throws "already been streamed")
            if ($this->closed) {
                return null;
            }
            throw $error;
        }

        return $this->buffer === [] ? null : \array_shift($this->buffer);
    }

    public function close(): void
    {
        $this->closed = true;
        $this->drain();
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Traversable compliance (amphp streams are iterable); read-driven. */
    public function getIterator(): \Traversable
    {
        while (null !== $chunk = $this->read()) {
            yield $chunk;
        }
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function onClose(\Closure $onClose): void
    {
        // the pump's finally drives termination directly; no close callbacks
        // to track (the amphp body layer calls close() itself at EOF anyway)
    }

    private function drain(): void
    {
        while ($this->readers !== []) {
            $reader = \array_shift($this->readers);
            $reader->complete();
        }
    }
}
