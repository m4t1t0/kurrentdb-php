<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * What a persistent subscription should do with a redelivered (nacked) event —
 * the wire `ReadReq.Nack.Action` enum (persistent.proto; Unknown=0 is not
 * exposed — nacking without a decision is not a decision).
 */
enum NackAction: int
{
    /** Park the event (retry much later / never in this subscription pass). */
    case Park = 1;

    /** Redeliver the event (respecting the group's message timeout). */
    case Retry = 2;

    /** Skip the event: acked-for-progress purposes without processing. */
    case Skip = 3;

    /** End the subscription for this consumer. */
    case Stop = 4;
}
