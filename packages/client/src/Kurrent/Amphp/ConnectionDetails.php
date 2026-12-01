<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Kurrent\Exception\KurrentException;

/**
 * A parsed `kurrentdb://` connection (value object, CODING_STANDARDS §4).
 *
 * Grammar: `kurrentdb://[user:pass@]host[:port][?query]` — one target, port
 * default 2113, `Tls=false` required in v0.1 (insecure; TLS is v0.3 work on
 * the same VO). Cluster discovery (comma-separated targets,
 * `+discover://`) arrives with the v0.3 gossip work.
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
    private function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly bool $tls,
        public readonly bool $hasCredentials,
        private readonly null|\Closure $authorization,
    ) {}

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
            'tls' => $this->tls,
            'hasCredentials' => $this->hasCredentials,
            'authorization' => $this->authorization !== null ? 'Basic [redacted]' : null,
        ];
    }

    public function __serialize(): array
    {
        throw new KurrentException('ConnectionDetails is not serializable (the authorization secret must not ride serialization)');
    }

    public function __unserialize(array $data): void
    {
        throw new KurrentException('ConnectionDetails is not serializable (the authorization secret must not ride serialization)');
    }

    /** Authority for http:// URLs (re-brackets IPv6 literals). */
    public function httpAuthority(): string
    {
        return \strpbrk($this->host, ':') !== false
            ? '[' . \trim($this->host, '[]') . ']' . ':' . $this->port
            : $this->host . ':' . $this->port;
    }

    public static function parse(#[\SensitiveParameter] string $uri): self
    {
        if (!\str_starts_with($uri, 'kurrentdb://')) {
            throw new KurrentException(\sprintf('Only kurrentdb:// uris are supported in v0.1 (got a %d-character string)', \strlen($uri)));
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
        if ($targetPart === '' || \count($targets) !== 1) {
            throw new KurrentException(\sprintf('v0.1 supports exactly one non-empty target (supported: %d chars of target text; no cluster discovery)', \strlen($targetPart)));
        }
        $target = $targets[0];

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
        $tls = true;
        foreach ($query as $key => $value) {
            if (\strcasecmp((string) $key, 'Tls') === 0) {
                $tls = self::tlsFlag($value);
            }
        }
        $tls && throw new KurrentException('TLS is v0.3 work; use ?Tls=false in v0.1 (insecure testing)');
        // v0.1: TlsVerifyCert / TlsCaFile / KeepAlive* / NodePreference etc.
        // are parsed-and-ignored — their behavior is v0.3+ (documented; the
        // loud-rejection option is tracked with the TLS work)

        return new self(
            host: $host,
            port: $port,
            tls: false, // enforced above; the field keeps the shape TLS work will fill
            hasCredentials: $hasCredentials,
            authorization: $authorization,
        );
    }

    private static function port(string $raw): int
    {
        if (!\ctype_digit($raw)) {
            throw new KurrentException(\sprintf('connection port must be numeric, got "%s"', $raw));
        }
        $port = (int) $raw;
        $port >= 1 && $port <= 65535 || throw new KurrentException(\sprintf('connection port out of range 1-65535: %d', $port));

        return $port;
    }

    /** Strict: only true/false (any case) and their numeric shorthand pass; anything else is loud. */
    private static function tlsFlag(mixed $raw): bool
    {
        $value = \is_string($raw) ? \strtolower($raw) : '';
        \in_array($value, ['true', '1', 'false', '0'], true)
            || throw new KurrentException(\sprintf('unrecognized Tls value (use true/false)'));

        return $value === 'true' || $value === '1';
    }
}
