<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\Amphp\FellBehindResume;
use Kurrent\Position;
use PHPUnit\Framework\TestCase;

/**
 * Regression pin for the fell-behind axis mix-up (full-project review C1):
 * the resume fallback used to prefer the `$all` position on BOTH axes,
 * feeding an array into the stream factory's `?int` parameter (TypeError).
 * The selection is axis-gated now; sentinel fields are honored only on
 * their own axis. Returns a named {@see FellBehindResume} shape (null =
 * keep the previous anchor).
 */
final class FellBehindResumeTest extends TestCase
{
    private function resume(array $parsed, ?int $lastRevision, ?Position $lastPosition, bool $allAxis): null|FellBehindResume
    {
        $method = new \ReflectionMethod(AmphpKurrentClient::class, 'fellBehindResume');

        return $method->invoke(null, $parsed, $lastRevision, $lastPosition, $allAxis);
    }

    public function testStreamFallbackNeverYieldsAnAllPosition(): void
    {
        // the C1 shape: stream pump, last event known, sentinel carries no
        // stream_revision — must resume from the REVISION, never the position
        $resume = $this->resume(['type' => 'fell_behind'], 41, new Position(1000, 990), false);

        self::assertNotNull($resume);
        self::assertSame(41, $resume->streamRevision);
        self::assertNull($resume->position);
    }

    public function testAllFallbackNeverYieldsAStreamRevision(): void
    {
        $resume = $this->resume(['type' => 'fell_behind'], 41, new Position(1000, 990), true);

        self::assertNotNull($resume);
        self::assertNull($resume->streamRevision);
        self::assertSame(1000, $resume->position?->commitPosition);
        self::assertSame(990, $resume->position?->preparePosition);
    }

    public function testSentinelAnchorsWinOnTheirAxis(): void
    {
        $stream = $this->resume(['type' => 'fell_behind', 'stream_revision' => 42], 41, new Position(1, 1), false);
        self::assertSame(42, $stream?->streamRevision);

        $all = $this->resume(
            ['type' => 'fell_behind', 'position' => ['commit' => 5, 'prepare' => 4]],
            41,
            new Position(1, 1),
            true,
        );
        self::assertSame(5, $all?->position?->commitPosition);
        self::assertSame(4, $all?->position?->preparePosition);
    }

    public function testMismatchedSentinelFieldsAreIgnored(): void
    {
        // a stream_revision on the $all axis must not reach the $all factory
        $all = $this->resume(['type' => 'fell_behind', 'stream_revision' => 42], null, new Position(7, 6), true);
        self::assertNull($all?->streamRevision);
        self::assertSame(7, $all?->position?->commitPosition);

        // a position on the stream axis must not reach the stream factory
        $stream = $this->resume(
            ['type' => 'fell_behind', 'position' => ['commit' => 5, 'prepare' => 4]],
            9,
            new Position(7, 6),
            false,
        );
        self::assertSame(9, $stream?->streamRevision);
        self::assertNull($stream?->position);
    }

    public function testNoAnchorAnywhereYieldsNull(): void
    {
        self::assertNull($this->resume(['type' => 'fell_behind'], null, null, false));
        self::assertNull($this->resume(['type' => 'fell_behind'], null, null, true));
    }

    public function testZeroSentinelsAreHonoredNotHidden(): void
    {
        // proto3 omits zero scalars, but the parse uses generated has*() —
        // present-with-zero reaches the helper and MUST re-anchor (a silent
        // fallback to last-delivered would re-deliver duplicates)
        $zero = $this->resume(['type' => 'fell_behind', 'stream_revision' => 0], 41, new Position(1000, 990), false);
        self::assertNotNull($zero);
        self::assertSame(0, $zero->streamRevision, 'a sentinel revision of 0 wins over the last-delivered fallback');

        $all = $this->resume(['type' => 'fell_behind', 'position' => ['commit' => 0, 'prepare' => 0]], null, new Position(1000, 990), true);
        self::assertNotNull($all);
        self::assertSame(0, $all->position?->commitPosition);
        self::assertSame(0, $all->position?->preparePosition);
    }

    public function testBothAxesSetIsUnconstructible(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FellBehindResume(41, new Position(1, 1)); // ambiguous axis
    }

    public function testNeitherAxisSetIsUnconstructible(): void
    {
        // that state is expressed by NOT having the VO (null = keep the
        // previous anchor) — the constructor must refuse it too
        $this->expectException(\InvalidArgumentException::class);
        new FellBehindResume(null, null);
    }
}
