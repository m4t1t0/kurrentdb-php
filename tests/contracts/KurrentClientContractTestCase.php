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

        // include = only matching events: expressed on the wire as a
        // negative-lookahead regex (the server filter always excludes)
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
}
