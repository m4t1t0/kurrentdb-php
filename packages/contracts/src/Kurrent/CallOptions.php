<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Per-call knobs, carried as the nullable final parameter of every frozen
 * interface method.
 *
 * Transport today: `timeoutMs` (the `grpc-timeout` deadline) and
 * `inactivityTimeoutSec` (liveness for STREAMING calls — subscriptions).
 * Authentication is deliberately **not** here. It is connection-level in the
 * amphp stack (no per-call gRPC credentials exist there). Future per-call
 * metadata headers will be added here as new readonly fields.
 */
final class CallOptions
{
    /**
     * @param int|null $timeoutMs per-call deadline in milliseconds
     *        (null = the caller-level/connection default is used)
     * @param float|null $inactivityTimeoutSec STREAMING CALLS ONLY (live
     *        subscriptions): the max seconds without ANY inbound data
     *        (event frames) before the exchange fails with the typed
     *        DeadlineExceededException — dead-peer detection for a peer
     *        that died without FIN (NAT drop, node freeze). null = the
     *        default (unbounded — a live subscription never times out on
     *        its own; stop() is the terminator). CAVEAT: a QUIET stream
     *        delivers no events and WILL trip this — server keepalive
     *        PINGs do NOT reset it (wire-verified: amphp resets its
     *        watcher only on the stream's own frames).
     */
    public function __construct(
        public readonly null|int $timeoutMs = null,
        public readonly null|float $inactivityTimeoutSec = null,
    ) {}

    public static function timeout(int $milliseconds): self
    {
        return new self($milliseconds);
    }
}
