<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\AmphpKurrentClient;
use Kurrent\EventData;
use Kurrent\Exception\AccessDeniedException;
use Kurrent\Exception\KurrentException;
use Kurrent\ExpectedStreamState;
use PHPUnit\Framework\TestCase;

/**
 * TLS + enforced-auth acceptance tests (v0.3, ride the `kurrentdb-auth`
 * compose service: production mode, OUR test PKI, internal auth enforced).
 *
 * This is the test the v0.1 deferrals pointed at: the authorization header
 * is only OBSERVABLE against a server that enforces it (plaintext-with-auth
 * is not a server mode — ADR-0006), and TLS hostname verification runs the
 * normal path (the alias `node.kurrent.dev` is in the node cert's SAN).
 */
final class TlsAuthTest extends TestCase
{
    private const CA = '/repo/tests/tls/ca/ca.pem';
    private const AUTH_SERVER = 'kurrentdb://admin:changeit@node.kurrent.dev:2113?Tls=true&TlsCaFile=' . self::CA;

    private function newStreamName(): string
    {
        return 'tls-auth-' . \bin2hex(\random_bytes(8));
    }

    public function testAppendAndReadOverTlsWithPinnedCa(): void
    {
        $client = new AmphpKurrentClient(self::AUTH_SERVER);
        $stream = $this->newStreamName();

        // append returns the COMMIT POSITION (Python-client semantics — rule 16:
        // assert "> grows", never absolute positions)
        $commit = $client->append($stream, [
            EventData::json('tls-works', ['verified' => true]),
        ], ExpectedStreamState::NoStream);

        self::assertGreaterThan(0, $commit);
        self::assertSame(0, $client->currentVersion($stream), 'the event is readable back over the TLS transport (revisions are 0-indexed)');
    }

    public function testWrongCredentialsOverTlsAreAccessDenied(): void
    {
        $client = new AmphpKurrentClient('kurrentdb://admin:WRONG@node.kurrent.dev:2113?Tls=true&TlsCaFile=' . self::CA);

        try {
            $client->append('tls-auth-denied', [EventData::json('x', [])], ExpectedStreamState::Any);
            self::fail('wrong credentials must surface as the typed AccessDeniedException');
        } catch (AccessDeniedException $exception) {
            self::assertStringNotContainsString('WRONG', $exception->getMessage(), 'credentials must never echo into errors');
        }
    }

    public function testMissingCredentialsOverTlsAreAccessDenied(): void
    {
        $client = new AmphpKurrentClient('kurrentdb://node.kurrent.dev:2113?Tls=true&TlsCaFile=' . self::CA);

        try {
            $client->append('tls-auth-denied', [EventData::json('x', [])], ExpectedStreamState::Any);
            self::fail('anonymous access must be DENIED on the auth-enforcing server');
        } catch (AccessDeniedException $exception) {
            self::addToAssertionCount(1);
        }
    }

    public function testTlsVerifyCertDisabledConnectsWithoutCa(): void
    {
        // TlsVerifyCert=false is the escape hatch for untrusted dev servers:
        // it must connect WITHOUT a CA file and still authenticate
        $client = new AmphpKurrentClient('kurrentdb://admin:changeit@node.kurrent.dev:2113?Tls=true&TlsVerifyCert=false');
        $stream = $this->newStreamName();

        $commit = $client->append($stream, [EventData::json('unverified', [])], ExpectedStreamState::NoStream);
        self::assertGreaterThan(0, $commit);
    }

    public function testClusterDiscoveryGossipPicksTheHealthySeed(): void
    {
        // two seeds: a BOGUS host (unreachable — gossip fails, falls through)
        // and the real one (answers gossip with itself as Leader). Discovery
        // must bind to the real node and the client must work end-to-end.
        $client = new AmphpKurrentClient('kurrentdb://bogus-cluster-host,kurrentdb:2113?Tls=false');
        $stream = 'discovery-' . \bin2hex(\random_bytes(4));

        $commit = $client->append($stream, [\Kurrent\EventData::json('discovered', [])], ExpectedStreamState::NoStream);
        self::assertGreaterThan(0, $commit);
        self::assertSame(0, $client->currentVersion($stream), 'reads bind to the gossip-discovered node');
    }

    public function testDnsSeedExpandsToAllRecordsAndBindsTheHealthyNode(): void
    {
        // `discovery-test` resolves to BOTH compose nodes' IPs (compose
        // aliases); the TLS-only node rejects the plaintext gossip probe, so
        // discovery must expand the DNS seed, probe both, and bind the
        // healthy one — the classic single-hostname multi-node bootstrap
        $client = new AmphpKurrentClient('kurrentdb://discovery-test:2113?Tls=false');
        $stream = 'discovery-' . \bin2hex(\random_bytes(4));

        $commit = $client->append($stream, [\Kurrent\EventData::json('dns-expanded', [])], ExpectedStreamState::NoStream);
        self::assertGreaterThan(0, $commit);
        self::assertSame(0, $client->currentVersion($stream), 'reads bind to the gossip-verified node behind the DNS name');
    }

    public function testNodePreferenceLeaderOnASingleNodeWorks(): void
    {
        // nodePreference=leader implies gossip discovery even on one seed —
        // the single harness node answers gossip with itself (Leader, alive)
        $client = new AmphpKurrentClient('kurrentdb://kurrentdb:2113?Tls=false&nodePreference=leader');
        $stream = 'discovery-' . \bin2hex(\random_bytes(4));

        $commit = $client->append($stream, [\Kurrent\EventData::json('preferred', [])], ExpectedStreamState::NoStream);
        self::assertGreaterThan(0, $commit);
    }

    public function testAllUnreachableSeedsFailLoudly(): void
    {
        $client = new AmphpKurrentClient('kurrentdb://bogus-one,bogus-two:2113?Tls=false');

        try {
            $client->currentVersion('discovery-probe');
            self::fail('discovery with zero reachable seeds must fail loudly');
        } catch (\Kurrent\Exception\ServiceUnavailableException $exception) {
            self::assertStringContainsString('discovery failed', $exception->getMessage());
        }
    }

    public function testTlsAgainstPlaintextServerFailsLoudly(): void
    {
        // the INSECURE server speaks plaintext HTTP/2 with no TLS handshake:
        // a Tls=true client must fail with a typed transport error quickly,
        // not hang or silently mis-frame
        $client = new AmphpKurrentClient('kurrentdb://kurrentdb:2113?Tls=true&TlsVerifyCert=false');

        try {
            $client->currentVersion('tls-plaintext-probe');
            self::fail('a TLS handshake against a plaintext server must fail loudly');
        } catch (KurrentException $exception) {
            self::addToAssertionCount(1);
        }
    }
}
