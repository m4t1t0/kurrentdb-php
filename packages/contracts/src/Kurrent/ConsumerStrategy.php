<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Which consumer a persistent subscription group assigns an event to — the
 * wire `ConsumerStrategy` enum (persistent.proto CreateReq.Settings).
 */
enum ConsumerStrategy: int
{
    case DispatchToSingle = 0;
    case RoundRobin = 1;
    case Pinned = 2;
}
