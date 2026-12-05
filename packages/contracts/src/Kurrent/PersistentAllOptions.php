<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * The `$all` anchor for a persistent subscription group (the
 * `PersistentSubscribableToAll` capability) — CreateReq.AllOptions:
 * position=1 | start=2 | end=3, plus the optional server-side FilterOptions.
 *
 * The default anchor is the END of the `$all` log (new events only, matching
 * the official clients); `fromPosition` is INCLUSIVE (resuming from a stored
 * checkpoint re-delivers the event AT that position — see
 * `globalCommitPosition`). Anchor combinations are UNREPRESENTABLE: the
 * constructor is private and each named constructor picks exactly one anchor.
 */
final readonly class PersistentAllOptions
{
    private function __construct(
        public null|Position $position,
        public bool $fromEnd,
        public null|ReadFilter $filter,
    ) {}

    /** Anchor at the current end of the `$all` log (the default). */
    public static function fromEnd(): self
    {
        return new self(null, true, null);
    }

    /** Anchor at the log start (position 0). */
    public static function fromStart(): self
    {
        return new self(null, false, null);
    }

    /**
     * Anchor at an explicit commit/prepare position (INCLUSIVE).
     *
     * @param Position $position `$all` position to (re)start from
     */
    public static function fromPosition(Position $position): self
    {
        return new self($position, false, null);
    }

    /** Attach a server-side filter to the group (same axis as `$all` reads). */
    public function withFilter(ReadFilter $filter): self
    {
        return new self($this->position, $this->fromEnd, $filter);
    }
}
