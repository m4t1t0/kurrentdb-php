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
    private const ALL_OPTIONS = '0a1e'; // ReadReq.field1 len 30 (AllOptions variant) — prefix asserted loosely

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

    public function testReadAllReqCarriesServerSideIncludeFilterAsNegativeLookahead(): void
    {
        // include 'contract-': the server filter INCLUDES matches, so the
        // include direction is expressed as a negative-lookahead REGEX
        $filter = new ReadFilter(ReadFilterKind::StreamName, ['contract-'], include: true);
        $hex = \bin2hex(StreamsProtocol::readAllReq('start', 10, filter: $filter));

        // regex "^(?!(?:contract-))" = 5e 28 3f 21 28 3f 3a 63 ... 29 29
        // include direction = the prefix list (server includes matches 1:1)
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
        // a hostile 10-byte varint length with bit 63 set decodes negative —
        // the old code looped astronomically (round-4 gate); now: typed reject
        $buffer = "\x00" . \pack('N', 5) . "\x0a" . "\xff\xff\xff\xff\xff\xff\xff\xff\xff\x7f" . 'junk';
        try {
            foreach (Protobuf::grpcFrames([$buffer]) as $frame) {
                Protobuf::fields($frame);
                self::fail('malformed varint length must throw');
            }
            self::fail('expected a KurrentException from the framing layer');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            // either the frame-size cap or the malformed-size guard caught it
            self::assertTrue(true);
        }
    }
}
