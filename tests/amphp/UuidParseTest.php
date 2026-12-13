<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Event_store\Client\UUID;
use Event_store\Client\UUID\Structured;
use Kurrent\Amphp\StreamsProtocol;
use Kurrent\Exception\KurrentException;
use PHPUnit\Framework\TestCase;

/**
 * Wire-level pins for the structured-UUID parser. The MSB-set cases are the
 * point: a v4 UUID's most-significant uint64 has bit 63 SET ~half the time,
 * so the 64-bit value arrives as a NEGATIVE int64 (PHP has no unsigned ints)
 * and the halving must survive the sign (arithmetic >> + mask), the way the
 * wire decoder delivers it — protoc's SETTER saturates strings, so these
 * tests decode raw wire bytes (mergeFromString), never set values.
 */
final class UuidParseTest extends TestCase
{
    /** Precomputed base-128 LE varints (computed once, not in-test math). */
    private const VARINT_ABCDEF0123456789 = "\x89\xcf\x95\x9a\x92\xe0\xfb\xe6\xab\x01";
    private const VARINT_0BCDEF0123456789 = "\x89\xcf\x95\x9a\x92\xe0\xfb\xe6\x0b";
    private const VARINT_ALL_ONES = "\xff\xff\xff\xff\xff\xff\xff\xff\xff\x01";

    private static function uuidFromWire(string $mostVarint, string $leastVarint): string
    {
        $structured = new Structured();
        $structured->mergeFromString("\x08" . $mostVarint . "\x10" . $leastVarint);
        $uuid = new UUID();
        $uuid->setStructured($structured);

        return StreamsProtocol::parseUuid($uuid);
    }

    public function testStructuredUuidWithMsbSetSurvivesTheRoundTrip(): void
    {
        // 0xABCDEF0123456789: bit 63 set → decoded as a NEGATIVE int64 — the
        // halving must still yield the UNSIGNED high/low 32-bit halves
        self::assertSame(
            'abcdef01-2345-6789-0000-000000000000',
            $this->uuidFromWire(self::VARINT_ABCDEF0123456789, "\x00"),
        );
    }

    public function testStructuredUuidWithMsbClearSurvivesTheRoundTrip(): void
    {
        self::assertSame(
            '0bcdef01-2345-6789-0000-000000000000',
            $this->uuidFromWire(self::VARINT_0BCDEF0123456789, "\x00"),
        );
    }

    public function testBothHalvesSetToOnesDecodeToAllFs(): void
    {
        self::assertSame(
            'ffffffff-ffff-ffff-ffff-ffffffffffff',
            $this->uuidFromWire(self::VARINT_ALL_ONES, self::VARINT_ALL_ONES),
        );
    }

    public function testEmptyStringUuidIsABrokenFrame(): void
    {
        // a UUID with NEITHER oneof form carries an empty string — never a
        // valid event id (the is_string-always-true hole PHPStan closed)
        $uuid = new UUID();

        $this->expectException(KurrentException::class);
        $this->expectExceptionMessage('neither structured');
        StreamsProtocol::parseUuid($uuid);
    }
}
