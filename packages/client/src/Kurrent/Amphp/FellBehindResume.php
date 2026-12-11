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
    public function __construct(
        public null|int $streamRevision,
        public null|Position $position,
    ) {}

    /** The `$all` factory's positional anchor ([commit, prepare]) or null. */
    public function allPositionPair(): null|array
    {
        return $this->position === null
            ? null
            : [$this->position->commitPosition, $this->position->preparePosition];
    }
}
