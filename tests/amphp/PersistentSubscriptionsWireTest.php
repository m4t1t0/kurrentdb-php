<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\PersistentSubscriptionsProtocol;
use Kurrent\ConsumerStrategy;
use Kurrent\NackAction;
use Kurrent\PersistentSubscriptionSettings;
use Kurrent\ReadFilter;
use Kurrent\ReadFilterKind;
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

    public function testAllGroupRequestsCarryAnchorAndFilter(): void
    {
        $hex = \bin2hex(PersistentSubscriptionsProtocol::createAllReq('workers', null, new PersistentSubscriptionSettings()));
        self::assertStringContainsString('1a00', $hex, 'end anchor (AllOptions field 3, empty) is the default');
        self::assertStringContainsString('2a00', $hex, 'no_filter (AllOptions field 5, empty) explicit when unfiltered');

        $startFiltered = \bin2hex(PersistentSubscriptionsProtocol::createAllReq(
            'workers',
            \Kurrent\PersistentAllOptions::fromStart()->withFilter(new ReadFilter(ReadFilterKind::StreamName, ['contract-'], include: true)),
            null,
        ));
        self::assertStringContainsString('1200', $startFiltered, 'start anchor (AllOptions field 2, empty) — 0x12 = field 2 LEN');
        self::assertStringContainsString('2211', $startFiltered, 'filter (AllOptions field 4) present with the server-side filter');
        self::assertStringContainsString('2200', $startFiltered, 'window (FilterOptions field 4, empty) — the server requires a window');
        self::assertStringContainsString('636f6e74726163742d', $startFiltered, 'the prefix list rides the expression');

        $positionHex = \bin2hex(PersistentSubscriptionsProtocol::createAllReq(
            'workers',
            \Kurrent\PersistentAllOptions::fromPosition(new \Kurrent\Position(1000, 990)),
            null,
        ));
        self::assertStringContainsString('2a0a', $positionHex, 'AllOptions (field 5) carries the position anchor');
        self::assertStringContainsString('08e807', $positionHex, 'commit=1000 (Position field 1)');
        self::assertStringContainsString('10de07', $positionHex, 'prepare=990 (Position field 2)');
    }

    public function testManagementRequestsCarryTheirOptions(): void
    {
        $replay = \bin2hex(PersistentSubscriptionsProtocol::replayParkedReq('orders-42', 'workers'));
        self::assertStringContainsString('6f72646572732d3432', $replay, 'stream_identifier (ReplayParkedReq.Options field 2)');
        self::assertStringContainsString('2a00', $replay, 'no_limit (field 5, empty) — replay everything');

        $replayAll = \bin2hex(PersistentSubscriptionsProtocol::replayParkedAllReq('workers'));
        self::assertStringContainsString('1a00', $replayAll, 'all (field 3, empty) on the $all axis');

        $listAll = \bin2hex(PersistentSubscriptionsProtocol::listReq());
        self::assertSame('0a020a00', $listAll, 'list_all_subscriptions (ListReq.Options field 1, empty)');

        $listStream = \bin2hex(PersistentSubscriptionsProtocol::listForStreamReq('orders-42'));
        self::assertStringContainsString('120d', $listStream, 'list_for_stream (ListReq.Options field 2) present');

        $getInfo = \bin2hex(PersistentSubscriptionsProtocol::getInfoAllReq('workers'));
        self::assertStringContainsString('1200', $getInfo, 'all (GetInfoReq.Options field 2, empty) on the $all axis');
    }

    public function testPersistentReadParsesRetryCount(): void
    {
        // ReadEvent.retry_count (field 5, oneof with no_retry_count=6) rides
        // the envelope: poison-pill handling on the consumer side
        $readResp = new \Event_store\Client\Persistent_subscriptions\ReadResp();
        $readEvent = new \Event_store\Client\Persistent_subscriptions\ReadResp\ReadEvent();
        $recorded = new \Event_store\Client\Persistent_subscriptions\ReadResp\ReadEvent\RecordedEvent();
        $recorded->setId((new \Event_store\Client\UUID())->setString('00000000-0000-4000-8000-000000000001'));
        $readEvent->setEvent($recorded);
        $readEvent->setRetryCount(3);
        $readResp->setEvent($readEvent);

        $parsed = PersistentSubscriptionsProtocol::parseReadResponse($readResp->serializeToString());
        self::assertSame('event', $parsed['type']);
        self::assertSame(3, $parsed['event']['retry_count'] ?? null);

        $fresh = new \Event_store\Client\Persistent_subscriptions\ReadResp\ReadEvent();
        $freshRecorded = new \Event_store\Client\Persistent_subscriptions\ReadResp\ReadEvent\RecordedEvent();
        $freshRecorded->setId((new \Event_store\Client\UUID())->setString('00000000-0000-4000-8000-000000000002'));
        $fresh->setEvent($freshRecorded);
        $fresh->setNoRetryCount(new \Event_store\Client\PBEmpty());
        $resp2 = new \Event_store\Client\Persistent_subscriptions\ReadResp();
        $resp2->setEvent($fresh);
        $parsed2 = PersistentSubscriptionsProtocol::parseReadResponse($resp2->serializeToString());
        self::assertSame(0, $parsed2['event']['retry_count'] ?? null, 'no_retry_count normalizes to 0 on the persistent path (never null there)');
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
