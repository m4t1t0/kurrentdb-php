<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Kurrent\Position;

/**
 * The fell-behind resume anchor for one axis (internal transport value):
 * exactly one side is set — `streamRevision` for single-stream
 * subscriptions, `position` for `$all`. Null fields are the axis
 * discriminator, not absent data.
 */
final readonly class FellBehindResume
{
    /**
     * @throws \InvalidArgumentException when both sides are set (the axis
     *         would be ambiguous) or neither is (that state is expressed by
     *         NOT having a FellBehindResume at all — null keeps the previous
     *         anchor)
     */
    public function __construct(
        public null|int $streamRevision,
        public null|Position $position,
    ) {
        ($streamRevision === null) !== ($position === null) || throw new \InvalidArgumentException(
            'FellBehindResume requires exactly one axis anchor (streamRevision XOR position)',
        );
    }

    /** @return array{0: int, 1: int}|null The `$all` factory's positional anchor ([commit, prepare]) or null. */
    public function allPositionPair(): null|array
    {
        return $this->position === null
            ? null
            : [$this->position->commitPosition, $this->position->preparePosition];
    }
}
