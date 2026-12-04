<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\PersistentSubscriptionsProtocol;
use Kurrent\ConsumerStrategy;
use Kurrent\NackAction;
use Kurrent\PersistentSubscriptionSettings;
use PHPUnit\Framework\TestCase;

/**
 * Wire-level pins for the persistent-subscriptions builders — same discipline
 * as StreamsProtocolWireTest: the contract tests re-filter/re-exercise at the
 * behavior level, so a regression that drops the server-side encoding could
 * still pass; these pin the exact bytes instead.
 */
final class PersistentSubscriptionsWireTest extends TestCase
{
    public function testCreateReqCarriesGroupStreamAndFullSettings(): void
    {
        $hex = \bin2hex(PersistentSubscriptionsProtocol::createReq('orders-42', 'workers', new PersistentSubscriptionSettings(
            startFrom: 0,
            messageTimeoutMs: 300,
            maxRetryCount: 3,
            namedConsumerStrategy: ConsumerStrategy::Pinned,
        )));

        // Settings{...} must be the FULL set — sparse settings arrive as
        // proto3 zeros and the server rejects the create (handoff §5.9).
        // NOTE: false bools are proto3-omitted (resolve_links/extra_statistics
        // ride as ABSENCE of their true encodings)
        self::assertStringNotContainsString('0801', $hex, 'resolve_links=false stays omitted (proto3 zero)');
        self::assertStringNotContainsString('1801', $hex, 'extra_statistics=false stays omitted (proto3 zero)');
        self::assertStringContainsString('2803', $hex, 'max_retry_count=3 (Settings field 5)');
        self::assertStringContainsString('380a', $hex, 'min_checkpoint_count=10 (Settings field 7) rides the official default');
        self::assertStringContainsString('40e807', $hex, 'max_checkpoint_count=1000 (Settings field 8) rides the official default');
        self::assertStringContainsString('50f403', $hex, 'live_buffer_size=500 (Settings field 10) rides the official default');
        self::assertStringContainsString('5814', $hex, 'read_batch_size=20 (Settings field 11) rides the official default');
        self::assertStringContainsString('60f403', $hex, 'history_buffer_size=500 (Settings field 12) rides the official default');
        self::assertStringContainsString('6802', $hex, 'named_consumer_strategy=Pinned (Settings field 13, enum value 2)');
        self::assertStringContainsString('70ac02', $hex, 'message_timeout_ms=300 (Settings field 14, ms oneof member)');
        self::assertStringContainsString('7800', $hex, 'checkpoint_after_ms=0 (Settings field 15) present');

        $pinned = \bin2hex(PersistentSubscriptionsProtocol::createReq('orders-42', 'workers', new PersistentSubscriptionSettings()));
        self::assertStringContainsString('2200', $pinned, 'end=empty (StreamOptions field 4) is the default anchor');
        self::assertStringContainsString('6801', $pinned, 'named_consumer_strategy=RoundRobin (Settings field 13, enum value 1)');
        self::assertStringContainsString('70b0ea01', $pinned, 'message_timeout_ms=30000 (Settings field 14) rides the official default');
    }

    public function testUpdateReqRequiresSettingsAndSharesTheShape(): void
    {
        $hex = \bin2hex(PersistentSubscriptionsProtocol::updateReq('orders-42', 'workers', new PersistentSubscriptionSettings(maxRetryCount: 5)));
        self::assertStringContainsString('2805', $hex, 'max_retry_count=5 (Settings field 5) rides the update');
    }

    public function testDeleteReqCarriesStreamAndGroupOnly(): void
    {
        $hex = \bin2hex(PersistentSubscriptionsProtocol::deleteReq('orders-42', 'workers'));
        self::assertStringContainsString('776f726b657273', $hex, 'group_name (Options field 2) present');
        self::assertStringNotContainsString('1a0c', $hex, 'no Settings message on delete (Options fields: stream=1, group=2)');
    }

    public function testReadReqCarriesBufferSizeAndUuidOption(): void
    {
        $hex = \bin2hex(PersistentSubscriptionsProtocol::readReq('orders-42', 'workers'));

        self::assertStringContainsString('18f403', $hex, 'buffer_size=500 (Options field 3, the official default)');
        self::assertStringContainsString('22020a00', $hex, 'uuid_option structured (Options field 4 — REQUIRED by 26.x servers, §5.9)');
    }

    public function testAckAndNackCarryCorrelationIdAndEventId(): void
    {
        $ackHex = \bin2hex(PersistentSubscriptionsProtocol::ackReq('sub-id-1', 'e8998d58-9a55-4a0f-a5aa-c2d7c45a5df5'));
        self::assertStringContainsString('7375622d69642d31', $ackHex, 'ack id (Ack field 1) = the confirmation correlation id as bytes');
        self::assertStringContainsString('1224', $ackHex, 'event UUID echoed as the string form (shared.UUID string=2, 36-byte payload)');

        $nackHex = \bin2hex(PersistentSubscriptionsProtocol::nackReq('sub-id-1', 'e8998d58-9a55-4a0f-a5aa-c2d7c45a5df5', NackAction::Retry, 'not ready'));
        self::assertStringContainsString('1802', $nackHex, 'action=Retry (Nack field 3, enum value 2)');
        self::assertStringContainsString('6e6f74207265616479', $nackHex, 'reason (Nack field 4)');
    }
}
