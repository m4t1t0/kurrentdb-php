<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * Options for catch-up subscriptions (the `CatchupSubscribable` capability).
 *
 * Catch-up subscriptions are always FORWARDS: they stream from the anchor
 * point to the head, then follow live events indefinitely. Construct over
 * the axis in use — `SubscribeOptions::stream($revision, ...)` or
 * `SubscribeOptions::all($position, ...)`. `fromEnd: true` anchors at the
 * end (live events only, no historical replay).
 *
 * No default filter: `$`-prefixed/system events pass through unless
 * `filter` is set (deliberate deviation from the Python client — ADR-0005).
 * For `$all` subscriptions the filter is applied SERVER-side (like `$all`
 * reads); for single-stream subscriptions it is a CLIENT-side belt (the
 * implementation already knows the stream). The server REQUIRES the search
 * window for the `$all` server-side filter — handled by the implementation.
 */
final class SubscribeOptions
{
    private function __construct(
        public readonly null|int $streamRevision,
        public readonly null|Position $allPosition,
        public readonly bool $fromEnd = false,
        public readonly bool $resolveLinks = false,
        public readonly null|ReadFilter $filter = null,
    ) {}

    /**
     * Subscribe to a single stream from an explicit revision, its start, or
     * (fromEnd) its end.
     *
     * The anchor revision is INCLUSIVE (like `globalCommitPosition` — see
     * KurrentClientInterface): resuming from a revision re-delivers the event
     * at that revision. `fromEnd: true` must not be combined with an explicit
     * revision — that is a contradiction, rejected loudly (no silent
     * downgrade of one flag over the other).
     */
    public static function stream(
        null|int $revision = null,
        bool $fromEnd = false,
        bool $resolveLinks = false,
        null|ReadFilter $filter = null,
    ): self {
        ($revision === null || $revision >= 0) || throw new \InvalidArgumentException(
            'stream revision must be a non-negative uint64 (negative revisions are a caller bug — use fromEnd for the end)',
        );
        (!$fromEnd || $revision === null) || throw new \InvalidArgumentException(
            'fromEnd: true conflicts with an explicit revision — pick one anchor',
        );

        return new self($revision, null, $fromEnd, $resolveLinks, $filter);
    }

    /**
     * Subscribe to `$all` from an explicit position, its start, or (fromEnd)
     * the log end.
     *
     * The anchor position is INCLUSIVE (matching `globalCommitPosition`):
     * resuming from a stored checkpoint re-delivers the event AT that commit
     * position — callers that must not re-process it advance by one. Same
     * exclusivity rule: `fromEnd: true` rejects an explicit position.
     */
    public static function all(
        null|Position $position = null,
        bool $fromEnd = false,
        bool $resolveLinks = false,
        null|ReadFilter $filter = null,
    ): self {
        (!$fromEnd || $position === null) || throw new \InvalidArgumentException(
            'fromEnd: true conflicts with an explicit position — pick one anchor',
        );

        return new self(null, $position, $fromEnd, $resolveLinks, $filter);
    }
}
