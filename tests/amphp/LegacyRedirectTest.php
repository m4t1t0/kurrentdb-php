<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Amp\Http\Client\Response;
use Amp\Http\Client\Trailers;
use Kurrent\Amphp\ConnectionDetails;
use Kurrent\Amphp\GrpcTransport;
use Kurrent\Exception\NotLeaderException;
use PHPUnit\Framework\TestCase;

/**
 * The LEGACY not-leader redirect path (round-6 gate): trailers-only with
 * `leader-endpoint-host`/`leader-endpoint-port` and NO grpc-status-details-bin.
 * This branch had zero runtime coverage — a private-visibility bug in it
 * (safeRedirectHost called cross-class) survived three adversarial rounds
 * because no test ever executed it (caught by the IDE's static inspection).
 */
final class LegacyRedirectTest extends TestCase
{
    /**
     * A minimal stand-in for amphp's Response: assertCompleted reads trailers
     * + headers from exactly these two shapes.
     */
    private function fakeResponse(array $trailers, array $headers = []): object
    {
        return new class($trailers, $headers) {
            public function __construct(
                private readonly array $trailers,
                private readonly array $headers,
            ) {}

            public function getTrailers(): \Amp\Future
            {
                return \Amp\Future::complete(new Trailers($this->trailers));
            }

            public function getHeader(string $name): ?string
            {
                return $this->headers[\strtolower($name)] ?? null;
            }
        };
    }

    public function testLegacyLeaderEndpointTrailersProduceNotLeaderException(): void
    {
        $method = new \ReflectionMethod(GrpcTransport::class, 'assertCompleted');

        $transport = new GrpcTransport(ConnectionDetails::parse('kurrentdb://kurrentdb:2113?Tls=false'));
        $response = $this->fakeResponse([
            'grpc-status' => '5', // NOT_FOUND — the status that carries redirects
            'leader-endpoint-host' => 'leader-node',
            'leader-endpoint-port' => '2113',
        ]);

        try {
            $method->invoke($transport, $response, 'probe');
            self::fail('legacy leader-endpoint trailers must surface the typed NotLeaderException');
        } catch (NotLeaderException $exception) {
            self::assertSame('leader-node', $exception->leaderHost);
            self::assertSame(2113, $exception->leaderPort);
            self::assertStringContainsString('no longer the leader', $exception->getMessage());
        }
    }

    public function testConsumerTooSlowAbortedMapsToTheTypedException(): void
    {
        $method = new \ReflectionMethod(GrpcTransport::class, 'assertCompleted');
        $transport = new GrpcTransport(ConnectionDetails::parse('kurrentdb://kurrentdb:2113?Tls=false'));

        // ABORTED (6) + the server's "Consumer too slow" message (the Python
        // mapping's legacy convention — gated on BOTH, never sniffed alone)
        $response = $this->fakeResponse(['grpc-status' => '6', 'grpc-message' => 'Consumer too slow']);
        try {
            $method->invoke($transport, $response, 'probe');
            self::fail('ABORTED "Consumer too slow" must surface ConsumerTooSlowException');
        } catch (\Kurrent\Exception\ConsumerTooSlowException) {
            $this->addToAssertionCount(1);
        }

        // the same message on a DIFFERENT status (INTERNAL, 13) must not map —
        // the gate is status AND message
        $response = $this->fakeResponse(['grpc-status' => '13', 'grpc-message' => 'Consumer too slow']);
        try {
            $method->invoke($transport, $response, 'probe');
            self::fail('INTERNAL + message must fail typed');
        } catch (\Kurrent\Exception\ConsumerTooSlowException) {
            self::fail('status 13 must not map to ConsumerTooSlowException');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            self::assertStringContainsString('grpc-status=13', $exception->getMessage());
        }

        // a different ABORTED falls through to the catch-all, never misclassified
        $response = $this->fakeResponse(['grpc-status' => '6', 'grpc-message' => 'something else aborted']);
        try {
            $method->invoke($transport, $response, 'probe');
            self::fail('generic ABORTED must fail typed');
        } catch (\Kurrent\Exception\ConsumerTooSlowException) {
            self::fail('generic ABORTED must not be misclassified as consumer-too-slow');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            self::assertStringContainsString('grpc-status=6', $exception->getMessage());
        }
    }

    public function testMalformedRedirectTrailersFallThroughToTheTypedFailure(): void
    {
        $method = new \ReflectionMethod(GrpcTransport::class, 'assertCompleted');

        $transport = new GrpcTransport(ConnectionDetails::parse('kurrentdb://kurrentdb:2113?Tls=false'));

        // a hostile port: the redirect is REFUSED (safeRedirectHost gate) and
        // the failure falls through to the generic status mapping
        $response = $this->fakeResponse([
            'grpc-status' => '5',
            'leader-endpoint-host' => 'leader-node',
            'leader-endpoint-port' => '99999',
        ]);

        try {
            $method->invoke($transport, $response, 'probe');
            self::fail('a malformed redirect must refuse the leader endpoint');
        } catch (NotLeaderException $exception) {
            self::fail('the refused redirect must fall through, not raise NotLeaderException');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            self::assertStringContainsString('grpc-status=5', $exception->getMessage(), 'falls through to the typed status mapping');
        }
    }
}
