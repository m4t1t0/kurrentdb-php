<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\Protobuf;
use Kurrent\Amphp\StreamsProtocol;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
use PHPUnit\Framework\TestCase;

/**
 * Wire-level pins for the round-4 gate: these tests CAN fail — they pin the
 * exact FilterOptions/resolve_links bytes on the wire, proving the
 * "server-side" wiring is real (round-4 New Hire: the contract filter tests
 * passed with the encoding deleted, because the client-side belt re-filtered).
 */
final class StreamsProtocolWireTest extends TestCase
{
    public function testReadAllReqCarriesServerSideExcludeFilter(): void
    {
        // exclude '$' on the StreamName axis: FilterOptions (field 7) =
        // streamIdentifier Expression{prefix "$"} + window{count} + multiplier 1
        $filter = new ReadFilter(ReadFilterKind::StreamName, ['$'], include: false);
        $hex = \bin2hex(StreamsProtocol::readAllReq('start', 10, filter: $filter));

        // wire-verified inversion: the server filter INCLUDES matches, so the
        // exclude direction rides a NEGATIVE-LOOKAHEAD REGEX over the prefixes
        self::assertStringContainsString('3a13', $hex, 'FilterOptions (field 7) must be present');
        self::assertStringContainsString('0a0d0a0b', $hex, 'Expression{regex} must ride the streamIdentifier member');
        self::assertStringContainsString('5e283f21', $hex, 'the negative-lookahead regex ^(?!...) must be encoded');
        self::assertStringContainsString('2200', $hex, 'window{count} is REQUIRED by the server');
        self::assertStringContainsString('2801', $hex, 'checkpoint multiplier 1');
        self::assertStringNotContainsString('4200', $hex, 'no_filter must be ABSENT when a filter is set');
    }

    public function testReadAllReqCarriesServerSideIncludeFilterAsPrefixList(): void
    {
        // include 'contract-': the server filter INCLUDES matches — the
        // include direction maps 1:1 to the prefix list (no regex needed)
        $filter = new ReadFilter(ReadFilterKind::StreamName, ['contract-'], include: true);
        $hex = \bin2hex(StreamsProtocol::readAllReq('start', 10, filter: $filter));

        self::assertStringContainsString('3a11', $hex, 'FilterOptions (field 7) must be present');
        self::assertStringContainsString('0a0b1209', $hex, 'Expression{prefix "contract-"} must ride the streamIdentifier member');
        self::assertStringContainsString('636f6e74726163742d', $hex, 'the prefix bytes must be encoded verbatim');
    }

    public function testReadAllReqCarriesResolveLinks(): void
    {
        // round-4 gate: resolveLinks was silently dropped on $all reads (a
        // 5th argument past the 4-param signature) — this pin fails if it
        // regresses
        $hex = \bin2hex(StreamsProtocol::readAllReq('start', 10, resolveLinks: true));
        self::assertStringContainsString('2001', $hex, 'resolve_links (Options field 4) = true must be encoded');

        $hexOff = \bin2hex(StreamsProtocol::readAllReq('start', 10));
        self::assertStringNotContainsString('2001', $hexOff, 'resolve_links=false stays omitted (proto3 zero scalar)');
    }

    public function testMalformedVarintLengthIsRejectedNotLooped(): void
    {
        // a hostile 10-byte varint LENGTH with bit 63 set decodes negative —
        // the unguarded code looped astronomically (round-4 gate). The field
        // is COMPLETE (tag 0x0a + the 10-byte varint): the malformed-size
        // guard in fields() is what must fire — round-6 proved the earlier
        // version died on truncated-varint first and assertTrue(true) passed
        // either way (an unfalsifiable test)
        $malformedField = "\x0a" . "\xff\xff\xff\xff\xff\xff\xff\xff\xff\x7f" . 'payload';
        try {
            Protobuf::fields($malformedField);
            self::fail('a negative length varint must throw');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            self::assertStringContainsString('malformed length-delimited field size', $exception->getMessage());
        }
    }

    public function testReadReqCarriesResolveLinksToo(): void
    {
        // round-5 pin: only readAllReq was pinned; single-stream reads must
        // encode resolve_links (field 4) just the same
        $hex = \bin2hex(StreamsProtocol::readReq('orders-42', 10, resolveLinks: true));
        self::assertStringContainsString('2001', $hex, 'resolve_links (Options field 4) = true must be encoded on single-stream reads');

        $hexOff = \bin2hex(StreamsProtocol::readReq('orders-42', 10));
        self::assertStringNotContainsString('2001', $hexOff, 'resolve_links=false stays omitted');
    }
}
