<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Interceptor\RemoveRequestHeader;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\Request;
use Amp\Http\Client\StreamedContent;
use Amp\Http\Client\TimeoutException;
use Kurrent\CallOptions;
use Kurrent\EventData;
use Kurrent\Exception\AccessDeniedException;
use Kurrent\Exception\DeadlineExceededException;
use Kurrent\Exception\KurrentException;
use Kurrent\Exception\NotLeaderException;
use Kurrent\Exception\ServiceUnavailableException;
use Kurrent\Exception\StreamDeletedException;
use Kurrent\Exception\WrongExpectedVersionException;

/**
 * The gRPC transport for the amphp client (CODING_STANDARDS rule 5: transport
 * split from message shapes and the frozen-method surface). Owns the
 * connection state: HTTP clients (shared pool + the per-subscription
 * disposable pools), the TLS context, gossip cluster discovery, node
 * readiness, and the response handling primitives (body chunks, first
 * frame, trailer verification, the sync() Revolt suspension).
 *
 * Everything here is per-CONNECTION state; the frozen-method surface lives
 * on {@see AmphpKurrentClient}, which delegates exchange primitives here.
 */
final class GrpcTransport
{
    private ?HttpClient $client = null;
    private bool $serverReady = false;

    /** Fresh read of the readiness flag (defeats narrowing across awaits). */
    private function serverReadyNow(): bool
    {
        return $this->serverReady;
    }

    private null|string $authority = null; // resolved by gossip discovery; null = the connection string's first seed
    private bool $discovering = false; // re-entrancy guard: discovery probes grpcAt, which would ensureServerReady() -> discover() -> ...
    /** @var \Amp\Future<void>|null */
    private null|\Amp\Future $discoveryDone = null; // concurrent coroutines await the in-flight discovery instead of racing it
    private bool $closed = false; // ADR-0011: close() is terminal and idempotent — every grpcAt() throws once closed
    private readonly string $connectionName; // ADR-0011: one fresh UUIDv4 per client, sent as `connection-name` on EVERY call (Python parity)

    public function __construct(private readonly ConnectionDetails $connection)
    {
        $this->connectionName = EventData::newId();
    }

    /** The per-client `connection-name` (server profiling parity; constant for this transport's lifetime). */
    public function connectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * Terminal, idempotent shutdown (ADR-0011): every further exchange
     * refuses. Dropping the shared HttpClient releases the pool's
     * connections. In-flight UNARY calls are not aborted (amphp keeps the
     * live connection handle) — a half-sent append may still commit and
     * return normally (ADR-0011 note).
     */
    public function close(): void
    {
        $this->closed = true;
        $this->client = null;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** The ONE closed-transport failure (message single-sourced; ADR-0011). */
    public function assertOpen(): void
    {
        $this->closed && throw new KurrentException('the client is closed');
    }

    /**
     * A FRESH HttpClient per persistent subscription: the subscription's
     * teardown RSTs a stream whose body writer may still be winding down —
     * Kestrel answers that with a connection-wide GOAWAY, so the exchange
     * must live on an EXPENDABLE connection (one per subscription; the
     * shared pool stays clean for unary calls).
     */
    public function subscriptionHttpClient(): HttpClient
    {
        $this->assertOpen(); // ADR-0011: a closed transport mints no new exchanges
        return $this->buildHttpClient(new DefaultConnectionFactory(
            connectContext: (new \Amp\Socket\ConnectContext())->withTlsContext($this->tlsContext()),
        ));
    }



    /**
     * Sends one gRPC request framed by $frames; returns the Response object
     * (headers only; body may still be streaming).
     *
     * `$outbound` (set only for persistent subscriptions) replaces the fixed
     * frames with a live body stream — ack/nack frames flow upstream while
     * events stream down, and the exchange half-closes when that stream EOFs.
     *
     * Two modes: unary-ish calls carry a `grpc-timeout` deadline from
     * `$options` (CallOptions::timeoutMs) and kill the exchange on the
     * transport timeouts; `streaming: true` (live subscriptions) omits the
     * deadline AND disables the transfer/inactivity timeouts — the
     * subscription holds the connection indefinitely, so `timeoutMs` is
     * deliberately ignored and `$cancellation` (stop()) is the terminator.
     */
    /** @param list<string> $frames */
    public function grpc(string $path, array $frames, ?CallOptions $options, ?\Amp\Cancellation $cancellation = null, bool $requiresLeader = false, bool $streaming = false, ?\Amp\ByteStream\ReadableStream $outbound = null, ?HttpClient $client = null): \Amp\Http\Client\Response
    {
        return $this->grpcAt(null, $path, $frames, $options, $cancellation, $requiresLeader, $streaming, $outbound, $client);
    }


    /**
     * gRPC against the bound node — or an EXPLICIT authority (gossip probes
     * target each seed directly; the resolved authority does not exist yet
     * during discovery). The authority resolves AFTER ensureServerReady():
     * discovery binds it, and reading it beforehand would race the binding.
     */
    /** @param list<string> $frames */
    private function grpcAt(null|string $authorityOverride, string $path, array $frames, ?CallOptions $options, ?\Amp\Cancellation $cancellation = null, bool $requiresLeader = false, bool $streaming = false, ?\Amp\ByteStream\ReadableStream $outbound = null, ?HttpClient $client = null): \Amp\Http\Client\Response
    {
        // ADR-0011 (as amended by the v1.0.0 gate review): closed is
        // terminal for EVERY exchange — shared-pool unary, streaming,
        // discovery probes, AND subscription exchanges: the old $client
        // exemption let a straggler pump re-enter here after close() and
        // resurrect the dropped client via ensureServerReady
        // (gate-review-noted). Pump re-entries self-check their
        // DeferredCancellation FIRST (they hold it — tokens expose no
        // isCancelled), so an already-stopped pump takes its clean
        // ClientStopped arm instead of this throw.
        $this->assertOpen();
        $timeoutMs = $options->timeoutMs ?? 30_000; // ?? swallows the null-$options read
        // readiness FIRST — discovery binds the authority, and the Request
        // below must carry the BOUND node, not the pre-discovery seed
        $this->ensureServerReady();
        $authority = $authorityOverride ?? $this->authority();
        $request = new Request(
            ($this->connection->tls ? 'https://' : 'http://') . $authority . $path,
            'POST',
        );
        $request->setProtocolVersions(['2']);
        $request->setHeader('content-type', 'application/grpc');
        $request->setHeader('te', 'trailers');
        if (!$streaming) {
            $request->setHeader('grpc-timeout', ($timeoutMs * 1000) . 'u'); // a live subscription must not carry a server-side deadline
        }
        $request->setHeader('user-agent', 'kurrentdb-amphp-client/0.6');
        $request->setHeader('connection-name', $this->connectionName); // ADR-0011: per-client UUIDv4, every call
        // v0.3 auth: `authorization: Basic <base64(user:pass)>` from the URI's
        // userinfo (ConnectionDetails guards the secret; null = anonymous) —
        // gated per authority (ADR-0010): a gossip-discovered endpoint gets
        // the credential only over TLS, never in plaintext
        if ($this->connection->shouldSendCredentialsTo($authority)
            && ($authorization = $this->connection->authorizationHeader()) !== null) {
            $request->setHeader('authorization', $authorization);
        }
        if ($requiresLeader) {
            $request->setHeader('requires-leader', 'true');
        }
        // the bidirectional exchanges (persistent subscriptions) stream acks
        // upstream on the SAME exchange: $outbound REPLACES the fixed frames
        $request->setBody(StreamedContent::fromStream($outbound ?? new ContentStream($frames)));
        if ($streaming) {
            // a live subscription holds the connection indefinitely: the
            // transport timeouts must not kill it (stop() is the terminator)
            // — EXCEPT the liveness knob: inactivityTimeoutSec is the
            // caller's dead-peer deadline (no inbound DATA for that long =>
            // typed failure; amphp's per-stream watcher fires on stream
            // silence — the pre-SETTINGS handshake phase is NOT covered:
            // a peer that dies before SETTINGS still hangs, amphp limit)
            $request->setTransferTimeout(0);
            $request->setInactivityTimeout($options->inactivityTimeoutSec ?? 0); // ?? swallows the null-$options read
        } else {
            $request->setTransferTimeout(\max(1, (int) \ceil($timeoutMs / 1000))); // ceil keeps sub-second deadlines alive
            $request->setInactivityTimeout(20);
        }
        $request->setBodySizeLimit(0); // unlimited — server-streamed bodies may exceed 10 MiB

        // a CancelledException (stop()) propagates to the pump's clean-end catch
        try {
            return ($client ?? $this->httpClient())->request($request, $cancellation);
        } catch (TimeoutException $error) {
            throw new DeadlineExceededException($error->getMessage(), previous: $error);
        } catch (\Amp\Http\Client\HttpException $error) {
            throw new ServiceUnavailableException(Protobuf::sanitizeServerText($error->getMessage()), previous: $error);
        }
    }


    private function httpClient(): HttpClient
    {
        return $this->client ??= $this->buildHttpClient(new DefaultConnectionFactory(
            connectContext: (new \Amp\Socket\ConnectContext())->withTlsContext($this->tlsContext()),
        ));
    }


    /**
     * One builder for every HttpClient — retries DISABLED (gRPC calls are
     * non-idempotent: a retried append could double-apply, and one-shot
     * streamed bodies break amphp's default RetryRequests re-dispatch), the
     * gRPC-unfriendly headers stripped, and the TLS context installed on the
     * pool's connection factory. The pool decides connection sharing (the
     * shared pool for unary calls; a fresh pool per persistent subscription —
     * its teardown RST/GOAWAY must not poison other calls).
     */
    private function buildHttpClient(DefaultConnectionFactory $connectionFactory): HttpClient
    {
        return (new HttpClientBuilder())
            ->retry(0)
            ->intercept(new RemoveRequestHeader('accept'))
            ->intercept(new RemoveRequestHeader('accept-encoding'))
            ->usingPool(new UnlimitedConnectionPool($connectionFactory))
            ->build();
    }


    /**
     * The TLS context for `Tls=true` connections: certificate verification
     * by default (SNI = the target host — the amphp connection factory adds
     * it when the context carries no peer name), an optional pinned CA
     * bundle (`TlsCaFile`), and `TlsVerifyCert=false` as the loud opt-out
     * for untrusted dev servers. Peer name is left EMPTY here so the
     * factory fills it from the request host — the context is shared by
     * http and https exchanges alike (the factory only applies it to https).
     */
    private function tlsContext(): \Amp\Socket\ClientTlsContext
    {
        $context = new \Amp\Socket\ClientTlsContext('');
        if (!$this->connection->tls) {
            return $context; // the factory applies TLS contexts to https exchanges only
        }

        return match (true) {
            !$this->connection->verifyCert => $context->withoutPeerVerification(),
            $this->connection->caFile !== null => $context->withCaFile($this->connection->caFile),
            default => $context,
        };
    }


    /**
     * Gossip cluster discovery (v0.3): query each seed's gossip service for
     * the cluster members, rank them per the connection string's
     * nodePreference, and bind to the best candidate. A seed that is
     * unreachable (or answers with an error) falls through to the next; if
     * EVERY gossip query fails, the seeds themselves are the fallback
     * candidates (official-client behavior — a single-node setup answers
     * gossip with itself).
     */
    private function discover(): void
    {
        $candidates = [];
        $lastOutcome = '';
        foreach ($this->seedAuthorities() as $seedAuthority) {
            try {
                // a FRESH connection per gossip probe: a poisoned/unreachable
                // seed must not contaminate the shared pool
                // 5s per probe: an unreachable seed must not stall discovery
                $response = $this->grpcAt($seedAuthority, GossipProtocol::path(), [GossipProtocol::readFrame()], null, new \Amp\TimeoutCancellation(5.0), client: $this->buildHttpClient(new DefaultConnectionFactory(
                    connectContext: (new \Amp\Socket\ConnectContext())->withTlsContext($this->tlsContext()),
                )));
                foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                    $candidates = [...$candidates, ...GossipProtocol::parseClusterInfo($frame)];
                }
                $this->assertCompleted($response, 'cluster gossip');
            } catch (KurrentException $error) {
                $lastOutcome = Protobuf::sanitizeServerText($error->getMessage());
                continue; // this seed is not serving gossip — try the next
            } catch (\Throwable $error) {
                $lastOutcome = \get_class($error) . ': ' . Protobuf::sanitizeServerText($error->getMessage(), 128);
                continue;
            }
        }

        // gossip answered: verify the ranked candidates down the list — a
        // member's ADVERTISED address may be unreachable (loopback in a
        // container topology, NAT'd hostnames), so binding to an unverified
        // candidate would fail later with a confusing error
        foreach (GossipProtocol::rank($candidates, $this->connection->nodePreference) as $candidate) {
            if ($this->healthy($candidate)) {
                $this->authority = $candidate;
                return;
            }
        }

        // gossip unreachable or no member verified: the seeds themselves are
        // the fallback candidates (official-client behavior)
        foreach ($this->seedAuthorities() as $seedAuthority) {
            if ($this->healthy($seedAuthority)) {
                $this->authority = $seedAuthority;
                return;
            }
        }

        throw new ServiceUnavailableException(\sprintf('cluster discovery failed: no reachable candidate (last gossip outcome: %s)', $lastOutcome === '' ? 'none' : $lastOutcome));
    }


    /**
     * Every seed as a probe target, in connection-string order. DNS-name
     * seeds are NOT replaced by their resolved IPs: amphp's connector
     * resolves and connects natively (multi-record names included), and TLS
     * peer names must match the HOSTNAME the user wrote — a resolved IP
     * would fail verification against any certificate issued for the name
     * (wire-verified: the SAN-mismatch that killed the expansion attempt).
     *
     * @return list<string> `host:port` authorities
     */
    private function seedAuthorities(): array
    {
        $authorities = [];
        foreach ($this->connection->seeds as ['host' => $host, 'port' => $port]) {
            $authorities[] = ConnectionDetails::formatAuthority($host, $port);
        }

        return $authorities;
    }


    /**
     * ONE bounded health check against an explicit authority (3s cap — a
     * connect attempt can hang inside amphp's connector after repeated
     * failures, so nothing here is allowed to wait unbounded).
     */
    private function healthy(string $authority): bool
    {
        try {
            $response = $this->httpClient()->request(new Request(
                ($this->connection->tls ? 'https://' : 'http://') . $authority . '/health/live',
            ), new \Amp\TimeoutCancellation(3.0));
            $response->getBody()->buffer(limit: 64 * 1024);

            return \in_array($response->getStatus(), [200, 204], true);
        } catch (\Throwable) {
            return false; // unreachable — the caller falls through
        }
    }


    /** The bound node's authority — gossip-discovered, or the first seed. */
    private function authority(): string
    {
        return $this->authority ?? $this->connection->httpAuthority();
    }


    private function ensureServerReady(): void
    {
        if ($this->serverReady) {
            return;
        }
        if ($this->discovering) {
            // a discovery probe rides grpcAt — it targets the SEEDS directly
            // and must trigger neither readiness (the resolved authority does
            // not exist yet) nor a re-entrant discover() (infinite recursion)
            return;
        }
        if ($this->discoveryDone !== null) {
            // a CONCURRENT call raced the in-flight discovery: await it —
            // proceeding now would target the pre-discovery (first-seed)
            // authority, which may be a non-leader node
            try {
                $this->discoveryDone->await();
            } catch (\Throwable) {
                // discovery failed: fall through to the health loop, which
                // reports the failure with its own message
            }
        }
        // serverReadyNow() re-reads the flag: the awaited discovery sets it
        // from its own fiber — the top-of-function narrowing is stale here
        if ($this->connection->needsDiscovery() && $this->discoveryDone === null && !$this->serverReadyNow()) {
            $this->discovering = true;
            $this->discoveryDone = \Amp\async(fn () => $this->discover())->finally(function () {
                $this->discovering = false;
            });
            try {
                $this->discoveryDone->await();
            } finally {
                $this->discoveryDone = null;
            }
        }
        $attempts = 0;
        $startedAt = \Amp\now();
        while (true) {
            $lastOutcome = 'connection failure';
            try {
                // per-attempt cancellation: a hung connect (an unresolvable
                // host can stall amphp's connector permanently around the
                // 12th failed attempt) must not deadlock the readiness loop
                // — the cancellation bounds it and the attempt budget ends
                // the loop with a loud failure
                $remaining = \max(1.0, 35.0 - (\Amp\now() - $startedAt) / 1000);
                // 3s per attempt cap: a hang must not eat the whole window
                $response = $this->httpClient()->request(new Request(
                    ($this->connection->tls ? 'https://' : 'http://') . $this->authority() . '/health/live',
                ), new \Amp\TimeoutCancellation(\min(3.0, $remaining)));
                $response->getBody()->buffer(limit: 64 * 1024); // bounded: an unauthenticated cleartext endpoint must not buffer unbounded
                $lastOutcome = 'HTTP ' . $response->getStatus();
                // a 503 during startup is a "not yet", not a "ready" — only
                // healthy statuses may cache the readiness flag (review-noted
                // permanent-failure vector)
                if (\in_array($response->getStatus(), [200, 204], true)) {
                    $this->serverReady = true;
                    break;
                }
            } catch (\Throwable) {
                // connection failure: keep retrying until the attempt budget
            }
            if ($attempts++ >= 30) {
                throw new ServiceUnavailableException(\sprintf('KurrentDB did not become healthy after %d attempts (last outcome: %s)', $attempts + 1, $lastOutcome));
            }
            \Amp\delay(1);
        }
    }


    /** @param \Amp\Http\Client\Response $response */
    public function bodyChunks(object $response, ?\Amp\Cancellation $cancellation = null): \Generator
    {
        $body = $response->getBody();
        while (null !== $chunk = $body->read($cancellation)) {
            yield $chunk;
        }
    }


    /** Drain a unary response body, close it, and verify the trailers. */
    /** @param \Amp\Http\Client\Response $response */
    public function discardBody(object $response, string $context): void
    {
        try {
            foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $frame) {
                // DeleteResp/TombstoneResp position data is contract-void; the
                // frame's presence plus the trailers are the outcome here
            }
        } finally {
            $response->getBody()->close();
        }
        $this->assertCompleted($response, $context);
    }


    /** @param \Amp\Http\Client\Response $response */
    public function firstFrame(object $response, string $context): string
    {
        $frame = null;
        try {
            // consume the FULL body (unary responses are tiny): breaking out
            // and closing early orphans the trailers future, and the typed
            // trailer mappings in assertCompleted would never fire (round-3
            // review-noted close-then-await ordering bug)
            foreach (Protobuf::grpcFrames(self::bodyChunks($response)) as $current) {
                $frame ??= $current;
            }
        } finally {
            // append responses are unary: leave no half-open stream behind
            $response->getBody()->close();
        }
        if ($frame === null) {
            // throws the mapped exception when the exchange failed at all;
            // status 0 without a body is its own (rarer) transport failure
            $this->assertCompleted($response, $context);
            throw new KurrentException("$context completed without a gRPC frame");
        }

        return $frame;
    }


    /**
     * Verify a completed gRPC exchange: grpc-status 0 passes; failure throws
     * the mapped typed exception. Maps leader-endpoint trailers per the Go
     * client (NOT_FOUND + leader-endpoint-* = not-leader redirect; the
     * rich-status detail decode for tombstone/maximum-subscriptions etc. is
     * the later phase-2 addition — and *no* message string-sniffing).
     */
    /** @param \Amp\Http\Client\Response $response */
    public function assertCompleted(object $response, string $context): void
    {
        // gRPC metadata may arrive in the response HEADERS *or* the trailers —
        // Kestrel merges trailers-only failure responses into the headers
        // (wire-verified: exception/stream-name/grpc-status all rode the
        // headers while getTrailers() was empty). Read every field from both.
        $trailers = $response->getTrailers()->await();
        $field = static fn (string $name): ?string => $trailers->getHeader($name) ?? $response->getHeader($name);
        $status = $field('grpc-status') ?? '?';
        $message = $field('grpc-message');
        if ($status === '0') {
            return;
        }

        // rich-status decode first: typed details outrank the trailer strings
        // (grpc-status-details-bin is the server's canonical error channel —
        // read from both header sets; the decoder validates its own redirect
        // payloads AND is status-gated to 5/9 — same bar as the legacy
        // trailer path below)
        $rich = RichStatusDecoder::toException($trailers, $context, $response->getHeader('grpc-status-details-bin'), $status);
        if ($rich !== null) {
            throw $rich;
        }

        // legacy trailer conventions (this server path carries no details-bin):
        // `leader-endpoint-*` = not-leader redirect, `exception: stream-deleted`
        // = deleted stream. Both are gated to the statuses that legitimately
        // carry them so a hostile server can't reclassify arbitrary failures
        // (review-noted forge vector); the redirect host is validated.
        $leaderHost = $field('leader-endpoint-host');
        $leaderPort = $field('leader-endpoint-port');
        $statusCarriesRedirect = \in_array($status, ['5', '9'], true); // NOT_FOUND / FAILED_PRECONDITION
        if ($statusCarriesRedirect
            && \is_string($leaderHost) && RichStatusDecoder::safeRedirectHost($leaderHost)
            && \is_string($leaderPort) && \ctype_digit($leaderPort)) {
            $port = (int) $leaderPort;
            if ($port >= 1 && $port <= 65535) {
                throw new NotLeaderException(
                    $leaderHost,
                    $port,
                    \sprintf('%s (this node is no longer the leader; redirect to %s:%d)', $context, $leaderHost, $port),
                );
            }
        }

        if ($statusCarriesRedirect && \is_string($exceptionTrailer = $field('exception'))) {
            // the server's `exception` trailer convention (mirrors the Go
            // client's handleError): stream-deleted → StreamDeletedException,
            // wrong-expected-version → the frozen WrongExpectedVersionException
            // (with the stream name from its own trailer when present)
            $trailerStreamName = $field('stream-name') ?? '';
            $exceptionTrailer === 'stream-deleted'
                && throw new StreamDeletedException(\sprintf('%s (the stream was deleted)', $context));
            $exceptionTrailer === 'wrong-expected-version'
                && throw new WrongExpectedVersionException(
                    null,
                    null,
                    \sprintf('%s (the stream "%s" changed: unexpected expected state)', $context, Protobuf::sanitizeServerText($trailerStreamName, 128)),
                );

            throw new KurrentException(\sprintf('%s (unknown exception trailer "%s")', $context, Protobuf::sanitizeServerText($exceptionTrailer, 64)));
        }

        // ABORTED "Consumer too slow" (the Python mapping's legacy convention —
        // python-client-api-mapping.md:323): the gRPC status gates it, the
        // server's own message confirms it (never UNKNOWN-string-sniffing)
        if ($status === '6' && $message !== null && \stripos($message, 'Consumer too slow') !== false) {
            throw new \Kurrent\Exception\ConsumerTooSlowException(
                \sprintf('%s (grpc-status=6: %s)', $context, Protobuf::sanitizeServerText($message)),
            );
        }

        $typed = match ($status) {
            '4' => DeadlineExceededException::class,
            '7', '16' => AccessDeniedException::class, // 16 = UNAUTHENTICATED (bad/missing credentials) — same caller treatment as PERMISSION_DENIED
            '14' => ServiceUnavailableException::class,
            default => null,
        };

        // server-controlled text is capped: grpc-message is log-spoofing surface
        $detail = $message !== null && $message !== '' ? ': ' . Protobuf::sanitizeServerText($message) : '';
        throw new ($typed ?? KurrentException::class)(\sprintf('%s (grpc-status=%s%s)', $context, $status, $detail));
    }


    /**
     * Runs $work on a Revolt coroutine synchronously (the spike pattern,
     * formalized): opens one suspension, resumes on completion, surfaces
     * failure. Values must be captured by reference from the closure.
     */
    public function sync(\Closure $work): void
    {
        $failure = null;
        $future = \Amp\async(function () use ($work, &$failure): void {
            try {
                $work();
            } catch (\Throwable $error) {
                $failure = $error;
            }
        });
        $suspension = \Revolt\EventLoop::getSuspension();
        $future->finally(static fn () => $suspension->resume());
        $suspension->suspend();

        if ($failure) {
            throw $failure;
        }
    }
}
