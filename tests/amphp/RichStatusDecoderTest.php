<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Amp\Http\Client\Trailers;
use Kurrent\Amphp\Protobuf;
use Kurrent\Amphp\RichStatusDecoder;
use Kurrent\Exception\NotLeaderException;
use Kurrent\Exception\StreamDeletedException;
use Kurrent\Exception\WrongExpectedVersionException;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the minimal rich-status decode (adversarial round-3 gate):
 * each frozen `@throws` promise is exercised against a hand-built
 * `google.rpc.Status` payload — these tests CAN fail, unlike message-sniffs.
 */
final class RichStatusDecoderTest extends TestCase
{
    /** google.rpc.Status{details=3 repeated Any{type_url=1, value=2}} */
    private static function statusWithDetail(string $typeUrl, string $detailPayload): Trailers
    {
        $any = Protobuf::msg(1, $typeUrl) . Protobuf::msg(2, $detailPayload);
        $status = Protobuf::msg(3, $any);

        return new Trailers(['grpc-status-details-bin' => \base64_encode($status)]);
    }

    public function testStreamRevisionConflictMapsToWrongExpectedVersion(): void
    {
        // StreamRevisionConflictErrorDetails{stream=1, expected_revision=2 sint64, actual_revision=3 sint64}
        // revisions as sint64 zigzag: expected=2 → zigzag 4; actual=1 → zigzag 2
        $detail = Protobuf::bytes(1, 'orders-42')
            . Protobuf::num(2, 4, force: true)
            . Protobuf::num(3, 2, force: true);
        $trailers = self::statusWithDetail(
            'type.googleapis.com/kurrentdb.protocol.v2.streams.errors.StreamRevisionConflictErrorDetails',
            $detail,
        );

        $exception = RichStatusDecoder::toException($trailers, 'delete "orders-42"');

        self::assertInstanceOf(WrongExpectedVersionException::class, $exception);
        self::assertSame(1, $exception->currentRevision);
        self::assertSame(2, $exception->expectedRevision);
        self::assertStringContainsString('orders-42', $exception->getMessage());
    }

    public function testRevisionSentinelsSurfaceAsSymbolicStrings(): void
    {
        // expected = -2 (any) → zigzag 3; actual = -1 (no_stream) → zigzag 1
        $detail = Protobuf::bytes(1, 'orders-42')
            . Protobuf::num(2, 3, force: true)
            . Protobuf::num(3, 1, force: true);
        $trailers = self::statusWithDetail(
            'type.googleapis.com/kurrentdb.protocol.v2.streams.errors.StreamRevisionConflictErrorDetails',
            $detail,
        );

        $exception = RichStatusDecoder::toException($trailers, 'x');

        self::assertInstanceOf(WrongExpectedVersionException::class, $exception);
        self::assertSame('any', $exception->expectedRevision);
        self::assertSame('no_stream', $exception->currentRevision);
    }

    public function testTombstonedMapsToStreamDeleted(): void
    {
        // StreamTombstonedErrorDetails{stream=1}
        $trailers = self::statusWithDetail(
            'type.googleapis.com/kurrentdb.protocol.v2.streams.errors.StreamTombstonedErrorDetails',
            Protobuf::bytes(1, 'orders-42'),
        );

        $exception = RichStatusDecoder::toException($trailers, 'append to "orders-42"');

        self::assertInstanceOf(StreamDeletedException::class, $exception);
        self::assertStringContainsString('orders-42', $exception->getMessage());
    }

    public function testNotLeaderMapsToNotLeaderExceptionWithRedirect(): void
    {
        // NotLeaderNodeErrorDetails{current_leader=1 NodeInfo{host=1, port=2, node_id=3}}
        $nodeInfo = Protobuf::bytes(1, 'node-2.internal') . Protobuf::num(2, 2113, force: true);
        $trailers = self::statusWithDetail(
            'type.googleapis.com/kurrent.rpc.errors.NotLeaderNodeErrorDetails',
            Protobuf::msg(1, $nodeInfo),
        );

        $exception = RichStatusDecoder::toException($trailers, 'append to "orders-42"', null, '5');

        self::assertInstanceOf(NotLeaderException::class, $exception);
        self::assertSame('node-2.internal', $exception->leaderHost);
        self::assertSame(2113, $exception->leaderPort);
    }

    public function testInvalidRedirectHostsFallThrough(): void
    {
        // round-6 gate: the redirect validation is plain char-code checks —
        // these payloads must NOT export a NotLeaderException (fall through
        // to the generic mapping); mutation-verified: making safeRedirectHost
        // unconditional fails this test
        foreach ([
            '',                    // empty host
            \str_repeat('a', 300), // over-long
            'a b',                 // whitespace
            "evil\x01example",     // control char
            'user@evil.example',   // userinfo smuggling
        ] as $host) {
            $nodeInfo = Protobuf::bytes(1, $host) . Protobuf::num(2, 2113, force: true);
            $trailers = self::statusWithDetail(
                'type.googleapis.com/kurrent.rpc.errors.NotLeaderNodeErrorDetails',
                Protobuf::msg(1, $nodeInfo),
            );
            self::assertNull(RichStatusDecoder::toException($trailers, 'x', null, '9'), "host $host must not export a redirect");
        }
    }

    public function testNotLeaderMappingIsStatusGated(): void
    {
        // parity with the trailer path: the redirect classification fires on
        // 5/9 only — any other status with the same detail falls through
        $nodeInfo = Protobuf::bytes(1, 'node-2.internal') . Protobuf::num(2, 2113, force: true);
        $trailers = self::statusWithDetail(
            'type.googleapis.com/kurrent.rpc.errors.NotLeaderNodeErrorDetails',
            Protobuf::msg(1, $nodeInfo),
        );
        self::assertNull(RichStatusDecoder::toException($trailers, 'x', null, '13'));
        self::assertNull(RichStatusDecoder::toException($trailers, 'x', null, '2'));
        self::assertNull(RichStatusDecoder::toException($trailers, 'x', null, null));
        self::assertInstanceOf(NotLeaderException::class, RichStatusDecoder::toException($trailers, 'x', null, '5'));
    }

    public function testUnknownOrMissingDetailsFallThrough(): void
    {
        self::assertNull(RichStatusDecoder::toException(new Trailers([]), 'x'));
        self::assertNull(RichStatusDecoder::toException(
            self::statusWithDetail('type.googleapis.com/kurrent.rpc.errors.SomeFutureDetail', ''),
            'x',
        ));
        self::assertNull(RichStatusDecoder::toException(
            new Trailers(['grpc-status-details-bin' => '!!!not-base64!!!']),
            'x',
        ));
    }
}
