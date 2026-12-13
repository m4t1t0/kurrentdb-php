<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Kurrent\Exception\KurrentException;

/**
 * A parsed `kurrentdb://` connection (value object, CODING_STANDARDS §4).
 *
 * Grammar: `kurrentdb://[user:pass@]host1[:port][,host2[:port]…][?query]` —
 * one or more SEED targets, port default 2113, `Tls` selects the transport
 * scheme (v0.3: TLS works on the same VO). Multiple seeds enable GOSSIP
 * cluster discovery (v0.3): the client queries each reachable seed for the
 * cluster members and binds to the best candidate per `nodePreference`
 * (`leader` default / `follower` / `random` / `readonlyreplica`).
 *
 * Trust posture (review-noted, pass 2): the URI can carry credentials, so
 * error messages built here **never echo the URI or any redacted variant of
 * it** — a malformed URI is reported positionally only. v0.3 auth CONSUMES
 * the credentials. The storage shape is the one rendering-CANNOT-see: the
 * secret exists only as a captured variable inside a private \Closure (the
 * closure that builds the header value) — `print_r`, `var_export` and
 * `(array)` casts render a private property but show closures as opaque
 * `Closure` objects with no captured values; `var_dump` is intercepted by
 * `__debugInfo` (redacted); `json_encode` skips private properties; and
 * `serialize`/unserialization are REJECTED outright (rule 12: no stub that
 * lies). The redaction test pins every one of these renderings.
 */
final class ConnectionDetails
{
    /** @param list<array{host:string,port:int}> $seeds the connection-string seeds, in order */
    private function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly array $seeds,
        public readonly string $nodePreference,
        public readonly bool $tls,
        public readonly bool $verifyCert,
        public readonly null|string $caFile,
        public readonly bool $hasCredentials,
        /** @var null|\Closure(): string builds the `authorization:` header value (the secret never lands in a property) */
        private readonly null|\Closure $authorization,
    ) {}

    /**
     * May the Basic credential be sent to this authority? Seeds are
     * user-configured (trusted by definition). A GOSSIP-DISCOVERED authority
     * is server-controlled data: credentials go there only over TLS — the
     * mode where the endpoint's identity is verifiable (and the only mode
     * an auth-enforcing server speaks; plaintext-with-auth is not a server
     * mode). ADR-0010.
     */
    public function shouldSendCredentialsTo(string $authority): bool
    {
        // case-insensitive: gossip may re-advertise a seed in different case
        // or bracket style; a literal match would silently drop the
        // credential on a legitimate seed (review-noted edge)
        $needle = \strtolower($authority);
        foreach ($this->seeds as $seed) {
            if (\strtolower(self::formatAuthority($seed['host'], $seed['port'])) === $needle) {
                return true;
            }
        }

        return $this->tls;
    }

    public static function formatAuthority(string $host, int $port): string
    {
        return \strpbrk($host, ':') !== false
            ? '[' . \trim($host, '[]') . ']' . ':' . $port
            : $host . ':' . $port;
    }

    /**
     * Gossip discovery is needed for more than one seed or an explicit node
     * preference. A single DNS-name seed needs none: amphp's connector
     * resolves it (multi-record names included) and TLS peer names must
     * match the hostname anyway.
     */
    public function needsDiscovery(): bool
    {
        return \count($this->seeds) > 1 || $this->nodePreference !== 'leader';
    }

    /**
     * The `authorization: <value>` header value for every gRPC call, or null
     * when the URI carries no credentials (anonymous access — explicit, not
     * a default downgrade). Value: `Basic <base64(user:pass)>`, built from
     * the PERCENT-DECODED userinfo (the header carries raw bytes, not the
     * escaped form). The credential itself lives ONLY as a variable captured
     * by this closure — see the class docblock for why that is the one shape
     * renderings cannot expose.
     */
    public function authorizationHeader(): null|string
    {
        return $this->authorization === null ? null : ($this->authorization)();
    }

    /** Rendering guard: var_dump shows the redacted shape, never the closure. */
    public function __debugInfo(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'seeds' => $this->seeds,
            'nodePreference' => $this->nodePreference,
            'tls' => $this->tls,
            'verifyCert' => $this->verifyCert,
            'caFile' => $this->caFile,
            'hasCredentials' => $this->hasCredentials,
            'authorization' => $this->authorization !== null ? 'Basic [redacted]' : null,
        ];
    }

    public function __serialize(): array
    {
        throw new KurrentException('ConnectionDetails is not serializable (the authorization secret must not ride serialization)');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new KurrentException('ConnectionDetails is not serializable (the authorization secret must not ride serialization)');
    }

    /** Authority for http:// URLs (re-brackets IPv6 literals). */
    public function httpAuthority(): string
    {
        return self::formatAuthority($this->host, $this->port);
    }

    public static function parse(#[\SensitiveParameter] string $uri): self
    {
        if (!\str_starts_with($uri, 'kurrentdb://')) {
            throw new KurrentException(\sprintf('Only kurrentdb:// uris are supported (got a %d-character string)', \strlen($uri)));
        }
        $rest = \substr($uri, \strlen('kurrentdb://'));
        $queryPos = \strpos($rest, '?');
        $targetPart = $queryPos === false ? $rest : \substr($rest, 0, $queryPos);
        $queryStr = $queryPos === false ? '' : \substr($rest, $queryPos + 1);

        // userinfo is everything before the LAST '@' (a password may itself
        // contain '@' only percent-encoded, but being liberal here prevents
        // silent credential drops). v0.3: the credential builds the Basic
        // auth header — stored ONLY in the guarded private property below.
        $atPos = \strrpos($targetPart, '@');
        $hasCredentials = false;
        $authorization = null;
        if ($atPos !== false && $atPos > 0) {
            $hasCredentials = true;
            $userinfo = \substr($targetPart, 0, $atPos);
            $targetPart = \substr($targetPart, $atPos + 1);

            // RFC 3986: password starts at the FIRST ':' (the password may
            // itself contain ':'); both parts are percent-decoded because
            // the header carries the raw credential bytes
            $separator = \strpos($userinfo, ':');
            $user = \rawurldecode($separator === false ? $userinfo : \substr($userinfo, 0, $separator));
            $pass = \rawurldecode($separator === false ? '' : \substr($userinfo, $separator + 1));

            // a CRLF in a decoded credential would smuggle a second header
            // onto the wire (header-injection vector) — reject loudly
            if (\strpbrk($user, "\r\n") !== false || \strpbrk($pass, "\r\n") !== false) {
                throw new KurrentException('decoded userinfo contains a newline (header-injection guard)');
            }

            // the credential is captured by a CLOSURE, not stored as a value:
            // every object rendering (print_r, var_export, (array) cast, ...)
            // sees an opaque Closure, never the bytes
            $scheme = 'Basic ';
            $authorization = static fn (): string => $scheme . \base64_encode($user . ':' . $pass);
        }

        \parse_str($queryStr, $query);
        $targets = \explode(',', $targetPart);
        if ($targetPart === '' || \in_array('', $targets, true)) {
            throw new KurrentException(\sprintf('connection string has an empty target (a seed between commas is missing; %d chars of target text)', \strlen($targetPart)));
        }

        $seeds = [];
        foreach ($targets as $target) {
            if (\str_starts_with($target, '[')) { // IPv6 literal: [::1]:2113
                $hostEnd = \strpos($target, ']') ?: throw new KurrentException('malformed IPv6 target (missing close bracket)');
                $host = \trim(\substr($target, 1, $hostEnd - 1), '[]');
                $socketStr = \substr($target, $hostEnd + 1);
                $port = \str_starts_with($socketStr, ':') ? self::port((string) \substr($socketStr, 1)) : 2113;
            } elseif (\str_contains($target, ':')) {
                [$host, $portStr] = \explode(':', $target, 2);
                $port = self::port($portStr);
            } else {
                $host = $target;
                $port = 2113;
            }

            \trim($host) !== '' || throw new KurrentException('connection target has an empty host (missing host between // and :port?)');
            \str_contains($host, '/') && throw new KurrentException(
                \sprintf('malformed connection target: the host segment (a %d-character string) contains a path separator', \strlen($host)),
            );
            $seeds[] = ['host' => $host, 'port' => $port];
        }

        // nodePreference: leader (default) | follower | random | readonlyreplica
        $nodePreference = 'leader';
        foreach ($query as $key => $value) {
            if (\strcasecmp((string) $key, 'nodePreference') === 0) {
                // parse_str yields scalars OR arrays (NodePreference[]=x) — a
                // non-scalar is not a node preference value, not a crash
                $raw = \is_scalar($value) ? (string) $value : '';
                $candidate = \strtolower($raw);
                \in_array($candidate, ['leader', 'follower', 'random', 'readonlyreplica'], true) || throw new KurrentException(
                    \sprintf('unrecognized nodePreference value (a %d-character string; use leader|follower|random|readonlyreplica)', \strlen($raw)),
                );
                $nodePreference = $candidate;
            }
        }
        $tls = true;
        $verifyCert = true; // verification is the DEFAULT; TlsVerifyCert=false is the explicit opt-out
        $caFile = null;
        foreach ($query as $key => $value) {
            if (\strcasecmp((string) $key, 'Tls') === 0) {
                $tls = self::tlsFlag($value, 'Tls');
            } elseif (\strcasecmp((string) $key, 'TlsVerifyCert') === 0) {
                $verifyCert = self::tlsFlag($value, 'TlsVerifyCert');
            } elseif (\strcasecmp((string) $key, 'TlsCaFile') === 0) {
                $caFile = self::caFile(\is_scalar($value) ? (string) $value : '');
            }
            // KeepAlive* / cluster discovery via DNS (+discover://) etc. stay
            // parsed-and-ignored (documented deferrals; NodePreference IS parsed
            // — it drives gossip discovery)
        }

        // fail-loud contradictions: a CA that would never be consulted, or a
        // CA on a plaintext transport, hides a misconfigured connection string
        if (!$tls && $caFile !== null) {
            throw new KurrentException('TlsCaFile with Tls=false is contradictory (a plaintext transport never consults a CA)');
        }
        if (!$verifyCert && $caFile !== null) {
            throw new KurrentException('TlsCaFile with TlsVerifyCert=false is contradictory (verification off never consults a CA)');
        }

        return new self(
            host: $seeds[0]['host'],
            port: $seeds[0]['port'],
            seeds: $seeds,
            nodePreference: $nodePreference,
            tls: $tls,
            verifyCert: $verifyCert,
            caFile: $caFile,
            hasCredentials: $hasCredentials,
            authorization: $authorization,
        );
    }

    private static function port(string $raw): int
    {
        if (!\ctype_digit($raw)) {
            // positional only, NEVER the raw value: a '?' in an unencoded
            // password truncates the target at the query split, so $raw can
            // BE a credential fragment (review-verified leak)
            throw new KurrentException(\sprintf('connection port must be numeric (got a %d-character string)', \strlen($raw)));
        }
        $port = (int) $raw;
        $port >= 1 && $port <= 65535 || throw new KurrentException(\sprintf('connection port out of range 1-65535: %d', $port));

        return $port;
    }

    /**
     * The CA bundle path must exist AND be readable at parse time — failing
     * fast here beats a TLS handshake error deep inside the transport.
     */
    private static function caFile(string $raw): string
    {
        \is_file($raw) && \is_readable($raw) || throw new KurrentException(
            \sprintf('TlsCaFile "%s" does not exist or is not readable (paths are container-relative: the harness mounts the test PKI at /repo/tests/tls/)', \substr($raw, 0, 256)),
        );

        return $raw;
    }

    /** Strict: only true/false (any case) and their numeric shorthand pass; anything else is loud. */
    private static function tlsFlag(mixed $raw, string $option): bool
    {
        $value = \is_string($raw) ? \strtolower($raw) : '';
        \in_array($value, ['true', '1', 'false', '0'], true)
            || throw new KurrentException(\sprintf('unrecognized %s value (use true/false)', $option));

        return $value === 'true' || $value === '1';
    }
}
