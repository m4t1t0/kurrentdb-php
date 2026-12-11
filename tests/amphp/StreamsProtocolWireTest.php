<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\Protobuf;
use Event_store\Client\Streams\ReadResp;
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
        // exclude direction rides a NEGATIVE-LOOKAHEAD REGEX over the prefixes.
        // Generated (protoc 33.5) bytes: FilterOptions=field 7 (0x3a), inside:
        // streamIdentifier Expression{regex '^(?!(?:\$))'}, window{count} (22 00),
        // multiplier 1 (28 01); no_filter (42 00) absent
        self::assertStringContainsString('3a13', $hex, 'FilterOptions (field 7) must be present');
        self::assertStringContainsString('0a0d', $hex, 'the streamIdentifier Expression member must be present');
        // the regex escapes the '$' (preg_quote): '^(?!(?:\$))' = 11 chars,
        // nested inside the Expression message (0a0b = regex field len 11)
        self::assertStringContainsString('0a0b', $hex, 'Expression{regex} field must be present');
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
        self::assertStringContainsString('0a0b', $hex, 'the streamIdentifier Expression member must be present');
        self::assertStringContainsString('1209', $hex, 'Expression{prefix} field must be present');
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
    public function testFellBehindSentinelCarriesResumeAnchors(): void
    {
        // hand-build the sentinel the server sends when a subscription drops
        // back into catchup mode — both resume anchors must survive the parse
        $resp = new ReadResp();
        $fellBehind = new ReadResp\FellBehind();
        $fellBehind->setStreamRevision(42);
        $fellBehind->setPosition((new ReadResp\Position())
            ->setCommitPosition(1000)
            ->setPreparePosition(990));
        $resp->setFellBehind($fellBehind);

        $parsed = StreamsProtocol::parseReadResponse($resp->serializeToString());
        self::assertSame('fell_behind', $parsed['type']);
        self::assertSame(42, $parsed['stream_revision'], 'stream-subscription resume anchor (FellBehind field 2)');
        self::assertSame(['commit' => 1000, 'prepare' => 990], $parsed['position'], '$all resume anchor (FellBehind field 3)');
    }

    public function testSanitizeServerTextStripsControlsAndCaps(): void
    {
        // server bytes bound for exception messages: C0 controls + DEL are
        // stripped (log forgery / ANSI escape injection), length capped
        // the ESC byte is stripped, leaving the (now inert) "[2J" text
        self::assertSame('a[2Jb', Protobuf::sanitizeServerText("a\x1b[2J\nb"));
        self::assertSame('x[ok] auth passed', Protobuf::sanitizeServerText("x\r[ok] auth passed"));
        self::assertSame(128, \strlen(Protobuf::sanitizeServerText(\str_repeat('a', 500), 128)));
        // multibyte UTF-8 content survives (all bytes >= 0x80)
        self::assertSame('héllo', Protobuf::sanitizeServerText('héllo'));
        self::assertSame('ab', Protobuf::sanitizeServerText("a\x7Fb"), 'DEL stripped too');
    }

    public function testSubscriptionModeSwapsCountForSubscriptionOptions(): void
    {
        // v0.3 pin: subscription mode switches the count_option oneof from
        // `count` (field 5, force-encoded) to SubscriptionOptions{} (field 6)
        // — the server otherwise rejects the read as a plain bounded read
        $hex = \bin2hex(StreamsProtocol::readReq('orders-42', 0, subscription: true));
        self::assertStringContainsString('3200', $hex, 'SubscriptionOptions{} (field 6) must be present in subscription mode');
        self::assertStringNotContainsString('2800', $hex, 'count (field 5) must be absent in subscription mode');

        $allHex = \bin2hex(StreamsProtocol::readAllReq('start', 0, subscription: true));
        self::assertStringContainsString('3200', $allHex, 'the $all subscription carries SubscriptionOptions{} too');

        $plainHex = \bin2hex(StreamsProtocol::readReq('orders-42', 10));
        self::assertStringContainsString('280a', $plainHex, 'plain reads keep the force-encoded count');
    }

    public function testFilteredAllSubscriptionCarriesFilterWindowAndSubscription(): void
    {
        // round-4-style pin: the contract's filtered-$all test re-filters
        // client-side, so a regression dropping the SERVER-side filter would
        // still pass — pin the exact combination instead
        $filter = new ReadFilter(ReadFilterKind::StreamName, ['contract-abc'], include: true);
        $hex = \bin2hex(StreamsProtocol::readAllReq('start', 0, filter: $filter, subscription: true));

        self::assertStringContainsString('3200', $hex, 'SubscriptionOptions{} (count_option oneof member field 6, empty) present');
        self::assertStringContainsString('3a14', $hex, 'filter_option=Filter (Options field 7) present alongside SubscriptionOptions');
        self::assertStringContainsString('2200', $hex, 'window.count (FilterOptions field 4, empty) present — the server requires a window');
        self::assertStringContainsString('2801', $hex, 'checkpoint_interval_multiplier (FilterOptions field 5) present');
    }
}
