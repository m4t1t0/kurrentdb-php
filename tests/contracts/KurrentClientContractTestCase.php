<?php

declare(strict_types=1);

namespace KurrentDbTests\Contracts;

use Kurrent\ExpectedStreamState;
use Kurrent\KurrentClientInterface;
use Kurrent\Exception\WrongExpectedVersionException;
use PHPUnit\Framework\TestCase;

/**
 * The implementation-agnostic acceptance suite (acceptance-test-first).
 *
 * Any `KurrentClientInterface` implementation must pass these tests against a
 * real KurrentDB. Subtests that a given implementation version does not yet
 * implement surface UnsupportedOperationException and are reported as
 * `skipped`, never as failure.
 *
 * Written BEFORE `AmphpKurrentClient` existed: the first run of this suite
 * against the (then-missing) implementation is the ATDD red phase; the green
 * phase is `append` + `readAll` passing.
 */
abstract class KurrentClientContractTestCase extends TestCase
{
    abstract protected function createClient(): KurrentClientInterface;

    /** Fresh stream name per test so suites don't depend on server state. */
    protected function newStreamName(): string
    {
        return 'contract-' . \bin2hex(\random_bytes(4));
    }

    public function testAppendWithNoStreamReturnsCommitPosition(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $event = \Kurrent\EventData::json('contract-says-hello', ['orderId' => 7]);

        $commitPosition = $client->append($stream, [$event], ExpectedStreamState::NoStream);

        // NOT "> 0": the very first event of a virgin database may commit at
        // position 0 (review-noted order-dependence in the old assertion)
        self::assertGreaterThanOrEqual(0, $commitPosition);
        self::assertIsInt($commitPosition);
    }

    public function testAppendThenReadAllRoundTripsTheEvent(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $event = \Kurrent\EventData::json('contract-says-hello', ['orderId' => 7]);

        $commitPosition = $client->append($stream, [$event], ExpectedStreamState::NoStream);

        $events = $client->readAll($stream);
        self::assertCount(1, $events);
        $resolved = $events[0];

        self::assertSame($event->eventId, $resolved->eventId);
        self::assertSame($event->type, $resolved->eventType);
        self::assertSame($event->data, $resolved->data);
        self::assertSame($event->metadata, $resolved->metadata);
        self::assertSame($event->contentType, $resolved->contentType);
        self::assertSame($stream, $resolved->streamName);
        // the append-result commit position must EQUAL the read-back position:
        // binds append() to the same wire outcome the reader sees
        self::assertSame($commitPosition, $resolved->position->commitPosition);
        self::assertSame(0, $resolved->revision, 'first event in a fresh stream is at revision 0');
    }

    public function testAppendWithMetadataRoundTrips(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        // review-noted blind spot: metadata must round-trip as opaque bytes —
        // data loss here was invisible while every test used json() defaults
        $event = \Kurrent\EventData::bytes('with-metadata', '{"x":1}', '{"correlation":"c-99"}');

        $commitPosition = $client->append($stream, [$event], ExpectedStreamState::NoStream);

        $events = $client->readAll($stream);
        self::assertCount(1, $events);
        self::assertSame($event->metadata, $events[0]->metadata);
        self::assertSame($event->eventId, $events[0]->eventId);
        // .NET-ticks epoch conversion correctness: an unsanitized conversion
        // decodes to year ~3939 (review-noted) — the year gate catches it
        self::assertNotNull($events[0]->recordedAt);
        self::assertGreaterThanOrEqual(2025, (int) $events[0]->recordedAt->format('Y'));
        self::assertLessThanOrEqual(2100, (int) $events[0]->recordedAt->format('Y'));
    }

    public function testSecondAppendWithNoStreamConflicts(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();

        $client->append($stream, [\Kurrent\EventData::json('first', [])], ExpectedStreamState::NoStream);

        $this->expectException(WrongExpectedVersionException::class);
        $client->append($stream, [\Kurrent\EventData::json('second', [])], ExpectedStreamState::NoStream);
    }

    public function testExactRevisionAppendSequences(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();

        $client->append($stream, [\Kurrent\EventData::json('a', [])], ExpectedStreamState::NoStream);
        $client->append($stream, [\Kurrent\EventData::json('b', [])], 0);

        $events = $client->readAll($stream);
        self::assertCount(2, $events);
        self::assertSame('a', $events[0]->eventType);
        self::assertSame('b', $events[1]->eventType);
    }

    public function testRevisionsDecodeGaplessAcrossAppends(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();

        // revision 0 arrives by omission (proto3), 1 and 2 arrive at field 3:
        // this test triggered a wire bug where only revision 0 decoded
        $client->append($stream, [
            \Kurrent\EventData::json('r0', []),
            \Kurrent\EventData::json('r1', []),
            \Kurrent\EventData::json('r2', []),
        ], ExpectedStreamState::NoStream);

        $events = $client->readAll($stream);
        self::assertSame([0, 1, 2], \array_map(static fn ($e) => $e->revision, $events));
    }

    public function testReaderBackwardsFromRevisionReadsDownward(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [
            \Kurrent\EventData::json('r0', []),
            \Kurrent\EventData::json('r1', []),
            \Kurrent\EventData::json('r2', []),
        ], ExpectedStreamState::NoStream);

        // vexing asymmetry review-caught: backwards WITH an explicit revision
        // must read downward from it, not silently from the stream head
        $types = [];
        foreach ($client->reader($stream, \Kurrent\ReadOptions::stream(2, backwards: true)) as $resolved) {
            $types[] = $resolved->eventType;
        }

        self::assertSame(['r2', 'r1', 'r0'], $types);
    }

    public function testReadAllEventsBackwardsYieldsLogOrderReversed(): void
    {
        $client = $this->createClient();
        $streamA = $this->newStreamName();
        $streamB = $this->newStreamName();

        // two appends: A@ea first, B@eb second — global log order
        $client->append($streamA, [\Kurrent\EventData::json('ea', [])], ExpectedStreamState::NoStream);
        $client->append($streamB, [\Kurrent\EventData::json('eb', [])], ExpectedStreamState::NoStream);

        $types = [];
        // start + backwards anchors at the log end (the documented semantics
        // of a null position under backwards direction)
        foreach ($client->readAllEvents(\Kurrent\ReadOptions::all(backwards: true)) as $resolved) {
            if ($resolved->streamName === $streamA || $resolved->streamName === $streamB) {
                $types[] = $resolved->eventType;
            }
        }

        self::assertSame(['eb', 'ea'], $types);
    }

    public function testCurrentVersionReportsTheLastRevision(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client2 = $this->createClient();

        // a SECOND client instance proves currentVersion reads shared server
        // state, not anything cached on the first connection
        self::assertSame(\Kurrent\ExpectedStreamState::NoStream, $client2->currentVersion($stream));

        $client->append($stream, [
            \Kurrent\EventData::json('v0', []),
            \Kurrent\EventData::json('v1', []),
        ], ExpectedStreamState::NoStream);

        self::assertSame(1, $client->currentVersion($stream));
    }

    public function testReaderYieldsEventsLazily(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();

        $client->append($stream, [\Kurrent\EventData::json('m1', []), \Kurrent\EventData::json('m2', [])], ExpectedStreamState::NoStream);

        $types = [];
        foreach ($client->reader($stream) as $resolved) {
            $types[] = $resolved->eventType;
        }

        self::assertSame(['m1', 'm2'], $types);
    }

    public function testReadAllEventsYieldsAcrossStreams(): void
    {
        $client = $this->createClient();
        $streamA = $this->newStreamName();
        $streamB = $this->newStreamName();

        $client->append($streamA, [\Kurrent\EventData::json('ea', [])], ExpectedStreamState::NoStream);
        $client->append($streamB, [\Kurrent\EventData::json('eb', [])], ExpectedStreamState::NoStream);

        $types = [];
        foreach ($client->readAllEvents(\Kurrent\ReadOptions::all()) as $resolved) {
            \assert(\is_object($resolved) && $resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName === $streamA || $resolved->streamName === $streamB) {
                $types[] = \sprintf('%s@%s', $resolved->eventType, $resolved->streamName);
            }
        }

        self::assertSame(["ea@$streamA", "eb@$streamB"], $types, '`$all` read order is log order');
    }

    public function testReadAllEventsServerSideFilterExcludesSystemStreams(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [\Kurrent\EventData::json('visible', [])], ExpectedStreamState::NoStream);

        // server-side exclusion (ReadReq FilterOptions, prefix axis): NO
        // `$`-prefixed stream may reach the envelope
        $filter = new \Kurrent\ReadFilter(\Kurrent\ReadFilterKind::StreamName, ['$'], include: false);
        $seen = [];
        foreach ($client->readAllEvents(\Kurrent\ReadOptions::all(filter: $filter)) as $resolved) {
            $seen[] = $resolved->streamName;
        }

        self::assertNotEmpty($seen, 'the user stream must survive the exclude filter');
        foreach ($seen as $name) {
            self::assertStringStartsNotWith('$', $name, "system stream $name leaked through the server-side filter");
        }
    }

    public function testReadAllEventsServerSideFilterIncludesByPrefix(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [\Kurrent\EventData::json('mine', [])], ExpectedStreamState::NoStream);

        // include = only matching events: on the wire this is the prefix
        // list (the server filter INCLUDES matches — wire-verified); the
        // EXCLUDE direction is the negative-lookahead regex
        $filter = new \Kurrent\ReadFilter(\Kurrent\ReadFilterKind::StreamName, [$stream], include: true);
        $seen = [];
        foreach ($client->readAllEvents(\Kurrent\ReadOptions::all(filter: $filter)) as $resolved) {
            $seen[] = \sprintf('%s@%s', $resolved->eventType, $resolved->streamName);
        }

        self::assertSame(["mine@$stream"], $seen, 'the include filter must pass ONLY the matching stream');
    }

    public function testGlobalCommitPositionMatchesTheLastAppend(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $commitPosition = $client->append($stream, [\Kurrent\EventData::json('g1', [])], ExpectedStreamState::NoStream);

        try {
            $tail = $client->globalCommitPosition();
        } catch (\Kurrent\Exception\UnsupportedOperationException $exception) {
            self::markTestSkipped('this implementation does not implement globalCommitPosition yet');
        }

        // behavior assertion, not a tautology: the log tail is exactly where
        // the last append landed (no concurrent writers in the suite)
        self::assertSame($commitPosition, $tail);
    }

    public function testDeleteStreamHidesEventsButKeepsRevisionContinuity(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [\Kurrent\EventData::json('d1', []), \Kurrent\EventData::json('d2', [])], ExpectedStreamState::NoStream);

        try {
            $client->deleteStream($stream, ExpectedStreamState::StreamExists);
        } catch (\Kurrent\Exception\UnsupportedOperationException $exception) {
            self::markTestSkipped('this implementation does not implement deleteStream yet');
        }

        // truncate-before semantics: reads report not-found (empty), and
        // currentVersion — which probes EVENTS — also reads NoStream. The
        // revision pointer is remembered by the SERVER though: the next
        // append pins to it via expected revision.
        self::assertSame([], $client->readAll($stream));
        self::assertSame(ExpectedStreamState::NoStream, $client->currentVersion($stream));
        $client->append($stream, [\Kurrent\EventData::json('after', [])], 1);
        self::assertSame(['after'], \array_map(static fn ($e) => $e->eventType, $client->readAll($stream)));
        self::assertSame(2, $client->currentVersion($stream));
    }

    public function testTombstoneStreamBlocksAllFurtherAppends(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [\Kurrent\EventData::json('t1', [])], ExpectedStreamState::NoStream);

        try {
            $client->tombstoneStream($stream, ExpectedStreamState::StreamExists);
        } catch (\Kurrent\Exception\UnsupportedOperationException $exception) {
            self::markTestSkipped('this implementation does not implement tombstoneStream yet');
        }

        // the minimal rich-status decode (round-3 gate) promotes tombstoned
        // appends to the FROZEN typed exception — StreamTombstonedErrorDetails
        // rides in grpc-status-details-bin
        $this->expectException(\Kurrent\Exception\StreamDeletedException::class);
        $client->append($stream, [\Kurrent\EventData::json('post', [])], \Kurrent\ExpectedStreamState::Any);
    }

    // --- subscriptions (v0.3 capability interfaces) --------------------------

    public function testCatchupSubscriptionStreamsHistoricalThenLive(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [
            \Kurrent\EventData::json('s1', []),
            \Kurrent\EventData::json('s2', []),
        ], ExpectedStreamState::NoStream);

        if (!$client instanceof \Kurrent\CatchupSubscribable) {
            self::markTestSkipped('this implementation does not implement the catch-up-subscription capability yet');
        }
        $sub = $client->subscribeToStream($stream);

        // a SECOND client appends a live event while the subscription runs —
        // the delayed appender fiber runs on the Revolt loop while the
        // subscription read is suspended
        $appender = \Amp\async(function () use ($stream): void {
            \Amp\delay(0.5);
            $this->createClient()->append($stream, [\Kurrent\EventData::json('s3', [])], 1);
        });

        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            self::assertNull($resolved->retryCount, 'retryCount is null off the persistent path');
            if (\count($types) >= 3) {
                $sub->stop();
                break;
            }
        }
        $appender->await();

        self::assertSame(['s1', 's2', 's3'], $types, 'historical replay + live push, in order');
        self::assertNotSame('', $sub->id(), 'the server confirms the subscription with an id');
    }

    public function testCatchupSubscriptionStopsCleanly(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [
            \Kurrent\EventData::json('p1', []),
            \Kurrent\EventData::json('p2', []),
        ], ExpectedStreamState::NoStream);

        if (!$client instanceof \Kurrent\CatchupSubscribable) {
            self::markTestSkipped('this implementation does not implement the catch-up-subscription capability yet');
        }
        $sub = $client->subscribeToStream($stream);

        // stop() inside the loop: the pending read is cancelled, the iterator
        // finishes cleanly, and the historical events collected so far hold
        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            if (\count($types) >= 2) {
                $sub->stop();
            }
        }

        self::assertSame(['p1', 'p2'], $types);
    }

    public function testSubscribeToAllYieldsHistoricalAndLiveAcrossStreams(): void
    {
        $client = $this->createClient();
        $streamA = $this->newStreamName();
        $streamB = $this->newStreamName();
        $client->append($streamA, [\Kurrent\EventData::json('a1', [])], ExpectedStreamState::NoStream);
        $client->append($streamB, [\Kurrent\EventData::json('b1', [])], ExpectedStreamState::NoStream);

        if (!$client instanceof \Kurrent\CatchupSubscribable) {
            self::markTestSkipped('this implementation does not implement the catch-up-subscription capability yet');
        }

        // server-side filter: ONLY our two streams (include direction)
        $sub = $client->subscribeToAll(\Kurrent\SubscribeOptions::all(
            filter: new \Kurrent\ReadFilter(\Kurrent\ReadFilterKind::StreamName, [$streamA, $streamB], include: true),
        ));

        $appender = \Amp\async(function () use ($streamA): void {
            \Amp\delay(0.5);
            $this->createClient()->append($streamA, [\Kurrent\EventData::json('a2', [])], 0);
        });

        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName === $streamA || $resolved->streamName === $streamB) {
                $types[] = $resolved->eventType;
                if (\count($types) >= 3) {
                    $sub->stop();
                    break;
                }
            }
        }
        $appender->await();

        self::assertSame(['a1', 'b1', 'a2'], $types, 'historical log order + live push through the server-side filter');
    }

    public function testCatchupSubscriptionIsSingleUse(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        $client->append($stream, [\Kurrent\EventData::json('only', [])], ExpectedStreamState::NoStream);

        if (!$client instanceof \Kurrent\CatchupSubscribable) {
            self::markTestSkipped('this implementation does not implement the catch-up-subscription capability yet');
        }

        $sub = $client->subscribeToStream($stream);
        $seen = 0;
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $seen++;
            $sub->stop();
            break;
        }
        self::assertSame(1, $seen);

        // re-iterating the handle must FAIL loudly, not silently open a second
        // server-side subscription that double-delivers every event
        $this->expectException(\LogicException::class);
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
        }
    }

    public function testCatchupSubscriptionFromEndYieldsOnlyLive(): void
    {
        $client = $this->createClient();
        $stream = $this->newStreamName();
        // historical events committed BEFORE the subscription must NOT appear
        $client->append($stream, [\Kurrent\EventData::json('past', [])], ExpectedStreamState::NoStream);

        if (!$client instanceof \Kurrent\CatchupSubscribable) {
            self::markTestSkipped('this implementation does not implement the catch-up-subscription capability yet');
        }

        $sub = $client->subscribeToStream($stream, \Kurrent\SubscribeOptions::stream(fromEnd: true));

        $appender = \Amp\async(function () use ($stream): void {
            \Amp\delay(0.5);
            $this->createClient()->append($stream, [\Kurrent\EventData::json('live', [])], 0);
        });

        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            $sub->stop();
            break;
        }
        $appender->await();

        self::assertSame(['live'], $types, 'fromEnd skips the historical event, yields only the live one');
    }

    // --- persistent subscriptions (v0.3 capability interfaces) ---------------

    public function testPersistentGroupLifecycleCreateDeleteRecreate(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));

        $client->createPersistentSubscription($stream, $group);
        $client->deletePersistentSubscription($stream, $group);

        // recreate after delete: the state (including parked messages) is gone
        $client->createPersistentSubscription($stream, $group, \Kurrent\PersistentSubscriptionSettings::default());
        $client->deletePersistentSubscription($stream, $group);
        $this->addToAssertionCount(1);
    }

    public function testCreateExistingGroupFailsLoudly(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->createPersistentSubscription($stream, $group);

        try {
            $client->createPersistentSubscription($stream, $group);
            self::fail('creating an existing group must fail loudly (ALREADY_EXISTS)');
        } catch (\Kurrent\Exception\KurrentException) {
            $this->addToAssertionCount(1);
        } finally {
            $client->deletePersistentSubscription($stream, $group);
        }
    }

    public function testPersistentSubscriptionDeliversThenAcks(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [
            \Kurrent\EventData::json('p1', []),
            \Kurrent\EventData::json('p2', []),
        ], ExpectedStreamState::NoStream);
        // startFrom 0 = replay the historical events (default anchor = END)
        $client->createPersistentSubscription($stream, $group, new \Kurrent\PersistentSubscriptionSettings(startFrom: 0));

        $sub = $client->subscribeToPersistent($stream, $group);
        $appender = \Amp\async(function () use ($stream): void {
            \Amp\delay(0.5);
            $this->createClient()->append($stream, [\Kurrent\EventData::json('p3', [])], 1);
        });

        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            $sub->ack($resolved);
            if (\count($types) >= 3) {
                $sub->stop();
                break;
            }
        }
        $appender->await();

        self::assertSame(['p1', 'p2', 'p3'], $types, 'group assignment order, historical + live');
        self::assertNotSame('', $sub->id(), 'the server confirms the subscription with a correlation id');
        $client->deletePersistentSubscription($stream, $group);
    }

    public function testPersistentSubscriptionNackRetriesRedelivers(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('r1', [])], ExpectedStreamState::NoStream);
        // short message timeout: the nacked event comes back fast
        $client->createPersistentSubscription($stream, $group, new \Kurrent\PersistentSubscriptionSettings(startFrom: 0, messageTimeoutMs: 300, maxRetryCount: 3));

        $sub = $client->subscribeToPersistent($stream, $group);
        $deliveries = 0;
        $retryCounts = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $deliveries++;
            $retryCounts[] = $resolved->retryCount;
            if ($deliveries === 1) {
                $sub->nack($resolved, \Kurrent\NackAction::Retry, 'not ready yet');
                continue;
            }
            $sub->ack($resolved);
            $sub->stop();
            break;
        }

        self::assertSame(2, $deliveries, 'a nacked (Retry) event is redelivered');
        self::assertSame([0, 1], $retryCounts, 'retryCount: 0 on first delivery, increments per redelivery (wire-verified)');
        $client->deletePersistentSubscription($stream, $group);
    }

    public function testDefaultGroupAnchorSkipsHistoricalEvents(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('before', [])], ExpectedStreamState::NoStream);
        // default settings: the group anchors at the END of the stream (the
        // official default) — the pre-create event must NOT be delivered
        $client->createPersistentSubscription($stream, $group);

        $sub = $client->subscribeToPersistent($stream, $group);
        $appender = \Amp\async(function () use ($stream): void {
            \Amp\delay(0.5);
            $this->createClient()->append($stream, [\Kurrent\EventData::json('after', [])], 0);
        });

        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            $sub->ack($resolved);
            $sub->stop();
            break;
        }
        $appender->await();

        self::assertSame(['after'], $types, 'default anchor = END of stream: only NEW events are delivered');
        $client->deletePersistentSubscription($stream, $group);
    }

    public function testSubscribeToNonexistentGroupFailsLoudly(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        // the subscription is LAZY (the request fires on first iteration) —
        // the NOT_FOUND surfaces when the consumer starts, not at handle build
        $sub = $client->subscribeToPersistent($this->newStreamName(), 'group-' . \bin2hex(\random_bytes(4)));

        try {
            foreach ($sub as $resolved) {
                \assert($resolved instanceof \Kurrent\ResolvedEvent);
                self::fail('subscribing to a nonexistent group must fail loudly (server answers NOT_FOUND)');
            }
            self::fail('the iterator must end with the NOT_FOUND failure');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            // wire fact (§5.9): the server's exception trailer here is
            // `persistent-subscription-does-not-exist` — the catch-all
            // carries it; no dedicated frozen exception type exists
            self::assertStringContainsString('persistent-subscription-does-not-exist', $exception->getMessage());
        }
    }

    public function testPersistentSubscriptionStopsCleanly(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('s1', [])], ExpectedStreamState::NoStream);
        $client->createPersistentSubscription($stream, $group, new \Kurrent\PersistentSubscriptionSettings(startFrom: 0));

        $sub = $client->subscribeToPersistent($stream, $group);
        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            $sub->ack($resolved);
            $sub->stop();
        }

        self::assertSame(['s1'], $types, 'stop() inside the loop ends the iteration cleanly');
        $client->deletePersistentSubscription($stream, $group);
    }

    // --- persistent $all groups + maintenance (v0.4 capability interfaces) ---

    public function testPersistentAllGroupLifecycleWithServerSideFilter(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribableToAll) {
            self::markTestSkipped('this implementation does not implement the $all persistent-subscription capability yet');
        }

        $group = 'group-' . \bin2hex(\random_bytes(4));
        // anchor at START with the server-side filter scoped to our streams:
        // the group only ever sees events whose stream matches the prefix
        $client->createPersistentSubscriptionToAll($group, \Kurrent\PersistentAllOptions::fromStart()->withFilter(
            new \Kurrent\ReadFilter(\Kurrent\ReadFilterKind::StreamName, [$this->newStreamName()], include: true),
        ));
        $client->deletePersistentSubscriptionToAll($group);
        $client->createPersistentSubscriptionToAll($group);
        $client->deletePersistentSubscriptionToAll($group);
        $this->addToAssertionCount(1);
    }

    public function testPersistentAllGroupDeliversFilteredEventsAndAcks(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribableToAll) {
            self::markTestSkipped('this implementation does not implement the $all persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('a1', [])], ExpectedStreamState::NoStream);
        $client->createPersistentSubscriptionToAll($group, \Kurrent\PersistentAllOptions::fromStart()->withFilter(
            new \Kurrent\ReadFilter(\Kurrent\ReadFilterKind::StreamName, [$stream], include: true),
        ));

        $sub = $client->subscribeToPersistentToAll($group);
        $appender = \Amp\async(function () use ($stream): void {
            \Amp\delay(0.5);
            $this->createClient()->append($stream, [\Kurrent\EventData::json('a2', [])], 0);
        });

        $types = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $types[] = $resolved->eventType;
            $sub->ack($resolved);
            if (\count($types) >= 2) {
                $sub->stop();
                break;
            }
        }
        $appender->await();

        self::assertSame(['a1', 'a2'], $types, 'the $all group\'s server-side filter scoped delivery, historical + live');
        $client->deletePersistentSubscriptionToAll($group);
    }

    public function testPersistentSubscriptionMaintenanceRoundtrip(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscriptionsMaintenance) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription maintenance capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('m1', [])], ExpectedStreamState::NoStream);
        $client->createPersistentSubscription($stream, $group);

        $info = $client->getPersistentSubscriptionInfo($stream, $group);
        self::assertSame($group, $info->groupName);
        self::assertSame($stream, $info->eventSource);
        self::assertSame('m1', self::readBack($client, $stream));

        // list: our group is in the database-wide list AND the stream-scoped list
        $all = $client->listPersistentSubscriptions();
        \assert($all !== []);
        $groups = \array_map(static fn (\Kurrent\PersistentSubscriptionInfo $info): string => $info->groupName, $all);
        \assert($groups !== []);
        self::assertContains($group, $groups, 'the database-wide list contains the group');
        $forStream = $client->listPersistentSubscriptionsForStream($stream);
        self::assertCount(1, $forStream, 'the stream-scoped list has exactly our group');
        self::assertSame($group, $forStream[0]->groupName);

        // replay parked (nothing parked on a fresh group — a no-op that must succeed)
        $client->replayParked($stream, $group);
        $client->deletePersistentSubscription($stream, $group);
    }

    public function testPersistentAllMaintenanceAndExcludeFilter(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribableToAll || !$client instanceof \Kurrent\PersistentSubscriptionsMaintenance) {
            self::markTestSkipped('this implementation does not implement the $all persistent capabilities yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('in1', [])], ExpectedStreamState::NoStream);

        // EXCLUDE direction on the persistent axis: everything EXCEPT our
        // stream (the negative-lookahead regex encoding) — nothing about our
        // stream should ever be delivered
        $client->createPersistentSubscriptionToAll($group, \Kurrent\PersistentAllOptions::fromStart()->withFilter(
            new \Kurrent\ReadFilter(\Kurrent\ReadFilterKind::StreamName, [$stream], include: false),
        ));

        $sub = $client->subscribeToPersistentToAll($group);
        $appender = \Amp\async(function () use ($stream): void {
            \Amp\delay(0.5);
            $this->createClient()->append($stream, [\Kurrent\EventData::json('in2', [])], 0);
        });
        // bounded consumption: the exclude filter means OUR stream's events
        // never arrive — a loop waiting for one would hang forever (the
        // correct assertion is "collect for a window, our stream never appears")
        $canceller = \Amp\async(function () use ($sub): void {
            \Amp\delay(2.0);
            $sub->stop();
        });

        $excludedSeen = [];
        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName === $stream) {
                $excludedSeen[] = $resolved->eventType;
            }
        }
        $canceller->await();
        $appender->await();

        self::assertSame([], $excludedSeen, 'the exclude direction keeps our stream out of the $all group entirely');

        // maintenance across the $all axis
        $info = $client->getPersistentSubscriptionInfoToAll($group);
        self::assertSame($group, $info->groupName);
        self::assertSame('$all', $info->eventSource, 'the $all group\'s event source is the literal "$all"');

        $groups = \array_map(static fn (\Kurrent\PersistentSubscriptionInfo $info): string => $info->groupName, $client->listPersistentSubscriptions());
        self::assertContains($group, $groups, 'the $all group appears in the database-wide list');

        // an $all group\'s parked messages replay as a no-op on a fresh group
        $client->replayParkedToAll($group);

        $client->deletePersistentSubscriptionToAll($group);
    }

    public function testCreateAllTwiceFailsLoudlyAndCoveredUpdateRuns(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribableToAll) {
            self::markTestSkipped('this implementation does not implement the $all persistent-subscription capability yet');
        }

        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->createPersistentSubscriptionToAll($group);

        try {
            $client->createPersistentSubscriptionToAll($group);
            self::fail('creating an existing $all group must fail loudly (ALREADY_EXISTS)');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            $this->addToAssertionCount(1);
        }

        // the update path (anchor change + settings) — exercised end-to-end
        $client->updatePersistentSubscriptionToAll($group, \Kurrent\PersistentAllOptions::fromEnd(), new \Kurrent\PersistentSubscriptionSettings(messageTimeoutMs: 5_000));
        $client->deletePersistentSubscriptionToAll($group);
    }

    public function testSubscriptionEndStatesAreObservable(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\CatchupSubscribable) {
            self::markTestSkipped('this implementation does not implement the catch-up-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $client->append($stream, [\Kurrent\EventData::json('e1', [])], ExpectedStreamState::NoStream);

        $sub = $client->subscribeToStream($stream);
        if (!$sub instanceof \Kurrent\SubscriptionLifecycle) {
            self::markTestSkipped('this implementation\'s handles do not expose the lifecycle capability yet');
        }

        self::assertNull($sub->endState(), 'no end state while the iterator has not finished');

        foreach ($sub as $resolved) {
            \assert($resolved instanceof \Kurrent\ResolvedEvent);
            if ($resolved->streamName !== $stream) {
                continue;
            }
            $sub->stop();
        }

        self::assertSame(\Kurrent\SubscriptionEndState::ClientStopped, $sub->endState(), 'stop() is the client-stopped end');
    }

    public function testPersistentSubscriptionServerEndSurfacesAsFailure(): void
    {
        $client = $this->createClient();
        if (!$client instanceof \Kurrent\PersistentSubscribable) {
            self::markTestSkipped('this implementation does not implement the persistent-subscription capability yet');
        }

        $stream = $this->newStreamName();
        $group = 'group-' . \bin2hex(\random_bytes(4));
        $client->append($stream, [\Kurrent\EventData::json('s1', [])], ExpectedStreamState::NoStream);
        $client->createPersistentSubscription($stream, $group, new \Kurrent\PersistentSubscriptionSettings(startFrom: 0));

        $sub = $client->subscribeToPersistent($stream, $group);
        if (!$sub instanceof \Kurrent\SubscriptionLifecycle) {
            self::markTestSkipped('this implementation\'s handles do not expose the lifecycle capability yet');
        }

        // deleting the subscribed group makes the SERVER end the exchange —
        // the iterator must fail with a typed exception and mark Failed
        $appender = \Amp\async(function () use ($client, $stream, $group): void {
            \Amp\delay(0.4);
            $client->deletePersistentSubscription($stream, $group);
        });

        $failed = null;
        try {
            foreach ($sub as $resolved) {
                \assert($resolved instanceof \Kurrent\ResolvedEvent);
                $sub->ack($resolved);
            }
        } catch (\Kurrent\Exception\KurrentException $exception) {
            $failed = $exception;
        }
        $appender->await();

        self::assertNotNull($failed, 'the server ending the exchange is a failure, not a clean end');
        self::assertSame(\Kurrent\SubscriptionEndState::Failed, $sub->endState(), 'the post-mortem marks the failure');
    }

    private static function readBack(\Kurrent\KurrentClientInterface $client, string $stream): string
    {
        $events = $client->readAll($stream);
        \assert($events !== []);
        \assert($events[0] instanceof \Kurrent\ResolvedEvent);

        return $events[0]->eventType;
    }
}
