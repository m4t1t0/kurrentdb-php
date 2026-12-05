<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Amp\Http\Client\Response;
use Amp\Http\Client\Trailers;
use Kurrent\Amphp\AmphpKurrentClient;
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
        $method = new \ReflectionMethod(AmphpKurrentClient::class, 'assertCompleted');
        $method->setAccessible(true);

        $client = new AmphpKurrentClient('kurrentdb://kurrentdb:2113?Tls=false');
        $response = $this->fakeResponse([
            'grpc-status' => '5', // NOT_FOUND — the status that carries redirects
            'leader-endpoint-host' => 'leader-node',
            'leader-endpoint-port' => '2113',
        ]);

        try {
            $method->invoke($client, $response, 'probe');
            self::fail('legacy leader-endpoint trailers must surface the typed NotLeaderException');
        } catch (NotLeaderException $exception) {
            self::assertSame('leader-node', $exception->leaderHost);
            self::assertSame(2113, $exception->leaderPort);
            self::assertStringContainsString('no longer the leader', $exception->getMessage());
        }
    }

    public function testMalformedRedirectTrailersFallThroughToTheTypedFailure(): void
    {
        $method = new \ReflectionMethod(AmphpKurrentClient::class, 'assertCompleted');
        $method->setAccessible(true);

        $client = new AmphpKurrentClient('kurrentdb://kurrentdb:2113?Tls=false');

        // a hostile port: the redirect is REFUSED (safeRedirectHost gate) and
        // the failure falls through to the generic status mapping
        $response = $this->fakeResponse([
            'grpc-status' => '5',
            'leader-endpoint-host' => 'leader-node',
            'leader-endpoint-port' => '99999',
        ]);

        try {
            $method->invoke($client, $response, 'probe');
            self::fail('a malformed redirect must refuse the leader endpoint');
        } catch (NotLeaderException $exception) {
            self::fail('the refused redirect must fall through, not raise NotLeaderException');
        } catch (\Kurrent\Exception\KurrentException $exception) {
            self::assertStringContainsString('grpc-status=5', $exception->getMessage(), 'falls through to the typed status mapping');
        }
    }
}
