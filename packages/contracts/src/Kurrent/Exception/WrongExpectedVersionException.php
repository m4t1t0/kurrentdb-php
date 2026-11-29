<?php

declare(strict_types=1);

namespace Kurrent\Exception;

/**
 * Optimistic-concurrency conflict: the stream's actual state at write time
 * differs from the expected one. Both revision properties carry the server
 * echo: an int when the server reported a concrete revision, `null` for
 * "no stream", or a symbolic string (`any`, `no_stream`, `stream_exists`)
 * when the server echoed a sentinel — the rich-status conflict details
 * carry all three shapes (the int sentinels -1/-2/-4 are mapped by the
 * transport before construction).
 */
final class WrongExpectedVersionException extends KurrentException
{
    public function __construct(
        public readonly null|int|string $currentRevision,
        public readonly null|int|string $expectedRevision,
        string $message = 'The stream has changed since the expected version was read.',
    ) {
        parent::__construct($message);
    }
}
