<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\Position;
use PHPUnit\Framework\TestCase;

/**
 * Regression pin for the fell-behind axis mix-up (full-project review C1):
 * the resume fallback used to prefer the `$all` position on BOTH axes,
 * feeding an array into the stream factory's `?int` parameter (TypeError).
 * The selection is axis-gated now; sentinel fields are honored only on
 * their own axis.
 */
final class FellBehindResumeTest extends TestCase
{
    /** @return array{0:null|int,1:null|array{0:int,1:int}} */
    private function resume(array $parsed, ?int $lastRevision, ?Position $lastPosition, bool $allAxis): array
    {
        $method = new \ReflectionMethod(AmphpKurrentClient::class, 'fellBehindResume');
        $method->setAccessible(true);

        return $method->invoke(null, $parsed, $lastRevision, $lastPosition, $allAxis);
    }

    public function testStreamFallbackNeverYieldsAnAllPosition(): void
    {
        // the C1 shape: stream pump, last event known, sentinel carries no
        // stream_revision — must resume from the REVISION, never the position
        [$stream, $all] = $this->resume(['type' => 'fell_behind'], 41, new Position(1000, 990), false);

        self::assertSame(41, $stream);
        self::assertNull($all);
    }

    public function testAllFallbackNeverYieldsAStreamRevision(): void
    {
        [$stream, $all] = $this->resume(['type' => 'fell_behind'], 41, new Position(1000, 990), true);

        self::assertNull($stream);
        self::assertSame([1000, 990], $all);
    }

    public function testSentinelAnchorsWinOnTheirAxis(): void
    {
        [$stream, $all] = $this->resume(['type' => 'fell_behind', 'stream_revision' => 42], 41, new Position(1, 1), false);
        self::assertSame([42, null], [$stream, $all]);

        [$stream, $all] = $this->resume(
            ['type' => 'fell_behind', 'position' => ['commit' => 5, 'prepare' => 4]],
            41,
            new Position(1, 1),
            true,
        );
        self::assertSame([null, [5, 4]], [$stream, $all]);
    }

    public function testMismatchedSentinelFieldsAreIgnored(): void
    {
        // a stream_revision on the $all axis must not reach the $all factory
        [$stream, $all] = $this->resume(['type' => 'fell_behind', 'stream_revision' => 42], null, new Position(7, 6), true);
        self::assertNull($stream);
        self::assertSame([7, 6], $all);

        // a position on the stream axis must not reach the stream factory
        [$stream, $all] = $this->resume(
            ['type' => 'fell_behind', 'position' => ['commit' => 5, 'prepare' => 4]],
            9,
            new Position(7, 6),
            false,
        );
        self::assertSame(9, $stream);
        self::assertNull($all);
    }

    public function testNoAnchorAnywhereYieldsNullPair(): void
    {
        self::assertSame([null, null], $this->resume(['type' => 'fell_behind'], null, null, false));
        self::assertSame([null, null], $this->resume(['type' => 'fell_behind'], null, null, true));
    }
}
