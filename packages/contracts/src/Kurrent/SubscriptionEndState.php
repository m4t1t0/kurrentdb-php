<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * WHY a subscription iterator ended — observable through the
 * `SubscriptionLifecycle` capability AFTER the foreach completes or the
 * thrown error is caught.
 */
enum SubscriptionEndState: string
{
    /** The caller terminated it (stop() — the only sanctioned clean end). */
    case ClientStopped = 'client-stopped';

    /** The SERVER ended the exchange itself (a contract violation by the
     * wire semantics — the iterator must never end on its own — surfaced
     * as a typed failure alongside this state). */
    case ServerEnded = 'server-ended';

    /** A transport/protocol failure killed the exchange (the typed
     * exception carries the detail; this state is the post-mortem mark). */
    case Failed = 'failed';
}
