<?php

declare(strict_types=1);

/**
 * KurrentDB PHP client quickstart (v1.0 DoD: the runnable Docker demo).
 *
 * Run it from the repo root:
 *
 *   docker compose up -d          # kurrentdb + the php runner
 *   docker compose exec php php examples/quickstart.php
 *   # or: make quickstart
 *
 * Against Packagist instead of this repo:
 *   composer require m4t1t0/kurrentdb-client
 *   (then point $uri at your own server, e.g. kurrentdb://localhost:2113?Tls=false)
 *
 * The demo exercises the four things every consumer does: append with an
 * expected state, read back, a live catch-up subscription, and the explicit
 * close() lifecycle (ADR-0011). Every call is BLOCKING — that is the
 * shipped API surface; there is no separate facade to wrap it in.
 * (Packagist users copying this file: point the require at YOUR
 * vendor/autoload.php.)
 */

use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\EventData;
use Kurrent\ExpectedStreamState;
use Kurrent\ResolvedEvent;

require __DIR__ . '/../vendor/autoload.php';

use function Amp\async;
use function Amp\delay;

$uri = \getenv('KURRENTDB_URI') ?: 'kurrentdb://kurrentdb:2113?Tls=false'; // set KURRENTDB_URI for other targets
$client = new AmphpKurrentClient($uri);

// a fresh stream per run, so the demo is repeatable without wiping the server
$stream = 'quickstart-' . \bin2hex(\random_bytes(4));
echo "Stream: {$stream}\n\n";

// ── 1. Append: each event carries a type, JSON payload, and an expected state
//    (WrongExpectedVersionException is the optimistic-concurrency guard)
$commit = $client->append($stream, [
    EventData::json('order-placed', ['orderId' => 42, 'total' => 129.0]),
    EventData::json('order-paid', ['orderId' => 42, 'method' => 'card']),
], ExpectedStreamState::NoStream);

\printf("Appended 2 events — commit position %s (append returns WHERE the write landed, not a revision)\n", \number_format($commit));

// the optimistic-concurrency loop: probe, then append against the exact
// revision — a concurrent writer makes this throw WrongExpectedVersionException
$version = $client->currentVersion($stream);
$client->append($stream, [
    EventData::json('order-shipped', ['orderId' => 42, 'carrier' => 'post']),
], $version); // an int = "expected exact revision" (revisions are 0-indexed)
echo 'Appended 1 more against exact revision ', $version instanceof ExpectedStreamState ? $version->name : $version, "\n\n";

// ── 2. Read back: the latest version, then the whole stream oldest→newest
$current = $client->currentVersion($stream);
\printf("currentVersion: %s\n", $current instanceof ExpectedStreamState ? $current->name : $current);
foreach ($client->readAll($stream) as $event) {
    \printf("  #%d %s %s\n", $event->revision, $event->eventType, \json_encode($event->data)); // server bytes printed safely (no console spoofing)
}
echo "\n";

// ── 3. Subscribe: catch-up replays the history, then waits for LIVE events.
//    The loop below BLOCKS this fiber, so the two demo fibers (append one
//    more event at 0.5s; close the client at 2s) run alongside it.
//    PRODUCTION note: a close-from-a-timer-fiber is a demo trick — in
//    plain blocking PHP the sanctioned way out of a loop is the
//    subscription's own stop(); close() belongs outside the loop.
$live = async(function () use ($client, $stream): void {
    delay(0.5);
    $client->append($stream, [EventData::json('order-delivered', ['orderId' => 42])], ExpectedStreamState::Any);
});
$shutdown = async(function () use ($client): void {
    delay(2.0);
    $client->close(); // ADR-0011: stops every live subscription, then the transport
});

echo "Subscribing (historical replay, then live, ~2s)…\n";
$subscription = $client->subscribeToStream($stream);
foreach ($subscription as $event) {
    \printf("  #%d %s\n", $event->revision, $event->eventType);
}
$shutdown->await();

// ── 4. Post-mortem: close() marked the handle ClientStopped (ADR-0009),
//    and every further call on the client now refuses — 'the client is closed'
// endState() is capability surface (instanceof check — the frozen return
// type cannot carry it); ?? swallows the null-state read
$endState = $subscription instanceof \Kurrent\SubscriptionLifecycle ? $subscription->endState() : null;
\printf(
    "Iterator ended: %s | client closed: %s\n",
    $endState->name ?? 'unknown',
    $client->isClosed() ? 'yes' : 'no',
);

try {
    $client->append($stream, [EventData::json('too-late', [])], ExpectedStreamState::Any);
} catch (\Kurrent\Exception\KurrentException $e) {
    \printf("Post-close call refuses as designed: \"%s\"\n", $e->getMessage());
}
