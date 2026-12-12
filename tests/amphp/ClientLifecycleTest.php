<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use function Amp\async;
use function Amp\delay;
use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\EventData;
use Kurrent\Exception\KurrentException;
use Kurrent\ExpectedStreamState;
use Kurrent\PersistentSubscriptionSettings;
use Kurrent\SubscriptionEndState;
use PHPUnit\Framework\TestCase;

/**
 * Client lifecycle (ADR-0011): close() stops every live subscription
 * (each marks ClientStopped, ADR-0009), then the transport — and every
 * further call refuses with 'the client is closed'. connection-name is a
 * per-client-constant UUIDv4 (Python `ConnectionName` parity).
 *
 * close() is concrete-class surface (not on the frozen interface), so
 * these are client-specific tests, not contract-suite members.
 */
final class ClientLifecycleTest extends TestCase
{
    private const URI = 'kurrentdb://kurrentdb:2113?Tls=false';

    public function testConnectionNameIsPerClientConstantUuidV4(): void
    {
        $first = new AmphpKurrentClient(self::URI);
        $second = new AmphpKurrentClient(self::URI);

        $name = $first->connectionName();
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $name,
            'connection-name is a fresh UUIDv4 per client',
        );
        self::assertSame($name, $first->connectionName(), 'constant for the client lifetime (never per-call)');
        self::assertNotSame($name, $second->connectionName(), 'unique per client');
    }

    public function testCloseStopsCatchupSubscriptionAndRefusesFurtherCalls(): void
    {
        $client = new AmphpKurrentClient(self::URI);
        $stream = 'lifecycle-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [EventData::json('a', [])], ExpectedStreamState::NoStream);

        // delayed fiber: the consuming loop below blocks this fiber, so the
        // close must come from another one (documented caller contract)
        $closer = async(function () use ($client): void {
            delay(0.3);
            $client->close();
        });

        $sub = $client->subscribeToStream($stream);
        $seen = 0;
        foreach ($sub as $resolved) {
            $seen++;
        }
        $closer->await();

        self::assertSame(1, $seen, 'the historical event was delivered before close');
        self::assertInstanceOf(\Kurrent\SubscriptionLifecycle::class, $sub);
        self::assertSame(SubscriptionEndState::ClientStopped, $sub->endState(), 'close() marks the handles ClientStopped (first-wins over any later failure)');
        self::assertTrue($client->isClosed());

        // every frozen call refuses at call time (grpcAt guard)
        try {
            $client->append($stream, [EventData::json('b', [])], ExpectedStreamState::Any);
            self::fail('post-close append must throw');
        } catch (KurrentException $exception) {
            self::assertSame('the client is closed', $exception->getMessage());
        }

        // and the subscribe entry points fail EAGERLY, not lazily on first iteration
        try {
            $client->subscribeToStream($stream);
            self::fail('post-close subscribe must throw at call time');
        } catch (KurrentException $exception) {
            self::assertSame('the client is closed', $exception->getMessage());
        }

        try {
            $client->subscribeToPersistent($stream, 'no-such-group');
            self::fail('post-close persistent subscribe must throw at call time');
        } catch (KurrentException $exception) {
            self::assertSame('the client is closed', $exception->getMessage());
        }

        // the other two entry points carry the same eager guard
        try {
            $client->subscribeToAll();
            self::fail('post-close subscribeToAll must throw at call time');
        } catch (KurrentException $exception) {
            self::assertSame('the client is closed', $exception->getMessage());
        }

        try {
            $client->subscribeToPersistentToAll('no-such-group');
            self::fail('post-close subscribeToPersistentToAll must throw at call time');
        } catch (KurrentException $exception) {
            self::assertSame('the client is closed', $exception->getMessage());
        }
    }

    public function testCloseStopsPersistentSubscription(): void
    {
        $client = new AmphpKurrentClient(self::URI);
        $stream = 'lifecycle-p-' . \bin2hex(\random_bytes(4));
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [EventData::json('a', [])], ExpectedStreamState::NoStream);
        $client->createPersistentSubscription($stream, $group, new PersistentSubscriptionSettings(startFrom: 0));

        $closer = async(function () use ($client): void {
            delay(0.3);
            $client->close();
        });

        $sub = $client->subscribeToPersistent($stream, $group);
        $seen = 0;
        foreach ($sub as $resolved) {
            $seen++;
        }
        $closer->await();

        self::assertSame(1, $seen);
        self::assertInstanceOf(\Kurrent\SubscriptionLifecycle::class, $sub);
        self::assertSame(SubscriptionEndState::ClientStopped, $sub->endState());
        self::assertTrue($client->isClosed());
    }

    public function testCloseIsIdempotent(): void
    {
        $client = new AmphpKurrentClient(self::URI);
        $client->close();
        $client->close(); // no-op, no error
        self::assertTrue($client->isClosed());
    }
}
