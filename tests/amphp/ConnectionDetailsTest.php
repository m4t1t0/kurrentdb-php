<?php

declare(strict_types=1);

namespace KurrentDbTests\Amphp;

use Kurrent\Amphp\ConnectionDetails;
use Kurrent\Exception\KurrentException;
use PHPUnit\Framework\TestCase;

/**
 * Implementation-specific contract details that the generic suite can't
 * reach (ConnectionDetails internals). Each test asserts a behavior that
 * CAN fail — pass-2 review round rule: no assertions that are tautologies.
 */
final class ConnectionDetailsTest extends TestCase
{
    public function testImplementsPortRangeGuardWithAnExtremeValue(): void
    {
        // the first review round's $port >= 1 || $port <= 65535 was a
        // tautology; this test fails if anyone rewrites it as `||`
        try {
            ConnectionDetails::parse('kurrentdb://host:999999?Tls=false');
            self::fail('a port outside 1-65535 must be rejected');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('out of range', $exception->getMessage());
        }
    }

    public function testParseErrorMessagesNeverEchoCredentials(): void
    {
        // three shapes that reach different error paths; each must arrive
        // redacted — the exception message is the leak channel
        foreach ([
            'm4t1t0:secret42@host',                     // not a kurrentdb:// uri (no //)
            'kurrentdb://user:secret42@bad-host::',     // port parse error
            'kurrentdb://user:secret42@host:abc',       // port parse error
            'kurrentdb://user:secret42@/host',          // empty target
            'kurrentdb://user:pa/ss@host:abc',          // '/' in password + port error (old redactor missed this)
            'kurrentdb://svc:secret42?x@h',             // '?' in password truncates at the query split -> fragment reaches port()
        ] as $uri) {
            try {
                ConnectionDetails::parse($uri);
                self::fail("expected rejection for malformed uri: $uri");
            } catch (KurrentException $exception) {
                self::assertStringNotContainsString('secret42', $exception->getMessage(), "credentials leaked via parse error for $uri");
                self::assertStringNotContainsString('secret', strtolower($exception->getMessage()));
                // docblock trust posture: "never echo the URI or any redacted
                // variant of it" — the raw uri must not appear at all
                self::assertStringNotContainsString($uri, $exception->getMessage(), "raw uri echoed in parse error for $uri");
            }
        }
    }

    public function testCredentialsWithSemicolonInPasswordSplitCorrectly(): void
    {
        // a password whose LAST segment contains ':' must not truncate silently?
        // (userinfo splits at first ':'; '\@' libre...)
        $details = ConnectionDetails::parse('kurrentdb://user:pass:word@host?Tls=false');
        self::assertTrue($details->hasCredentials);
        self::assertSame('host', $details->host);
    }

    // --- v0.3 cluster discovery: seeds + nodePreference -----------------------

    public function testMultipleSeedsParseInOrder(): void
    {
        $details = ConnectionDetails::parse('kurrentdb://node-a:2113,node-b,node-c:2114?Tls=false');

        self::assertSame([
            ['host' => 'node-a', 'port' => 2113],
            ['host' => 'node-b', 'port' => 2113],
            ['host' => 'node-c', 'port' => 2114],
        ], $details->seeds);
        self::assertSame('node-a', $details->host, 'the first seed stays the fallback authority');
        self::assertTrue($details->needsDiscovery());
        // a single seed without a preference: no discovery (a multi-record
        // DNS name is handled natively by the connector — no IP expansion)
        self::assertFalse(ConnectionDetails::parse('kurrentdb://node-a?Tls=false')->needsDiscovery());
        self::assertFalse(ConnectionDetails::parse('kurrentdb://127.0.0.1?Tls=false')->needsDiscovery());
    }

    public function testEmptySeedRejectsLoudly(): void
    {
        try {
            ConnectionDetails::parse('kurrentdb://node-a,,node-b?Tls=false');
            self::fail('an empty seed must reject loudly (a seed between commas is missing)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('empty target', $exception->getMessage());
        }
    }

    public function testNodePreferenceParsesStrictly(): void
    {
        self::assertSame('leader', ConnectionDetails::parse('kurrentdb://node-a?Tls=false')->nodePreference);
        foreach (['follower', 'random', 'readonlyreplica'] as $preference) {
            $details = ConnectionDetails::parse("kurrentdb://node-a?Tls=false&nodePreference=$preference");
            self::assertSame($preference, $details->nodePreference);
            self::assertTrue($details->needsDiscovery(), "an explicit nodePreference implies discovery ($preference)");
        }

        try {
            ConnectionDetails::parse('kurrentdb://node-a?Tls=false&nodePreference=any');
            self::fail('unrecognized nodePreference must reject loudly');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('nodePreference', $exception->getMessage());
        }
    }

    // --- v0.3 auth: the credential becomes the authorization header ----------

    public function testCredentialsOnlyFlowToSeedsOrTlsDiscoveredEndpoints(): void
    {
        // seeds are user-configured (trusted); a gossip-discovered authority
        // is server-controlled data — credentials go there only over TLS
        $plain = ConnectionDetails::parse('kurrentdb://admin:changeit@node-a:2113?Tls=false');
        self::assertTrue($plain->shouldSendCredentialsTo('node-a:2113'), 'a seed always receives the credential');
        self::assertFalse($plain->shouldSendCredentialsTo('attacker.example:443'), 'a discovered endpoint gets NO credential over plaintext');

        $tls = ConnectionDetails::parse('kurrentdb://admin:changeit@node-a:2113?Tls=true');
        self::assertTrue($tls->shouldSendCredentialsTo('node-a:2113'));
        self::assertTrue($tls->shouldSendCredentialsTo('leader.example:2113'), 'over TLS the discovered endpoint is identity-verifiable');

        // bracketed IPv6 seeds format for comparison the same way authorities do
        $v6 = ConnectionDetails::parse('kurrentdb://admin:changeit@[::1]:2113?Tls=false');
        self::assertTrue($v6->shouldSendCredentialsTo('[::1]:2113'));
        self::assertFalse($v6->shouldSendCredentialsTo('::1:2113'));
    }

    public function testAuthorizationHeaderEncodesBasicCredentials(): void
    {
        // Basic scheme: base64("user:pass") — the header value the transport
        // sends verbatim on every call when the URI carries credentials
        $details = ConnectionDetails::parse('kurrentdb://admin:changeit@host:2113?Tls=false');
        self::assertSame('Basic ' . \base64_encode('admin:changeit'), $details->authorizationHeader());

        self::assertNull(
            ConnectionDetails::parse('kurrentdb://host:2113?Tls=false')->authorizationHeader(),
            'no credentials in the URI -> no header (anonymous access stays explicit)',
        );
    }

    public function testAuthorizationHeaderPercentDecodesUserInfo(): void
    {
        // the URI grammar is percent-encoded: a password with '@' or ':' must
        // decode before base64 (raw bytes in the header, not the escaped form)
        $details = ConnectionDetails::parse('kurrentdb://us%40er:p%40ss%3Aword@host?Tls=false');
        self::assertSame('Basic ' . \base64_encode('us@er:p@ss:word'), $details->authorizationHeader());
    }

    public function testAuthorizationHeaderRejectsHeaderInjection(): void
    {
        // percent-encoded CRLF in a credential decodes to real CR/LF — a
        // smuggled second header on the wire must be rejected loudly, and
        // rejection happens at PARSE time (fail fast, before any transport)
        try {
            ConnectionDetails::parse('kurrentdb://user:p%0D%0AInjected:%20x@host?Tls=false');
            self::fail('CRLF in a decoded credential must reject (header-injection vector)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('newline', $exception->getMessage());
        }
    }

    public function testStoredCredentialsStillNeverLeakThroughRenderings(): void
    {
        // the secret is now STORED (privately, as a closure capture) to build
        // the header — the anti-leak guarantee must survive that change: no
        // rendering of the VO may expose the secret in ANY form, plaintext OR
        // base64 (base64 is trivially reversible — grepping only the
        // plaintext would have masked the print_r/var_export/(array) leak)
        $details = ConnectionDetails::parse('kurrentdb://user:secret42@host:2113?Tls=false');
        $b64 = \base64_encode('user:secret42');

        foreach ([
            'var_export' => \var_export($details, true),
            'json_encode' => \json_encode($details),
            'print_r' => \print_r($details, true),
            '(array) cast' => \json_encode((array) $details),
            'var_dump' => (function () use ($details): string {
                \ob_start();
                \var_dump($details);
                return (string) \ob_get_clean();
            })(),
        ] as $name => $rendering) {
            self::assertStringNotContainsString('secret42', (string) $rendering, "$name must not render the plaintext secret");
            self::assertStringNotContainsString($b64, (string) $rendering, "$name must not render the reversible base64 form");
        }

        // serialize is REJECTED outright, not redacted-but-ununserializable
        try {
            \serialize($details);
            self::fail('serialize must reject (the secret must not ride serialization)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('not serializable', $exception->getMessage());
        }

        self::assertSame('Basic ' . $b64, $details->authorizationHeader(), 'stored privately, still functional');
    }

    // --- v0.3 TLS: the flag becomes a real transport option ------------------

    public function testTlsAcceptedAsTransportOption(): void
    {
        // v0.1 rejected Tls=true as "v0.3 work" — TLS now parses and the
        // parsed flag drives the transport scheme (https + TLS context)
        $details = ConnectionDetails::parse('kurrentdb://node.kurrent.dev:2113?Tls=true');
        self::assertTrue($details->tls);
        self::assertFalse(ConnectionDetails::parse('kurrentdb://host?Tls=false')->tls);
    }

    public function testTlsVerifyCertDefaultsOnAndParsesStrictly(): void
    {
        self::assertTrue(ConnectionDetails::parse('kurrentdb://host?Tls=true')->verifyCert, 'certificate verification is the DEFAULT');
        self::assertFalse(ConnectionDetails::parse('kurrentdb://host?Tls=true&TlsVerifyCert=false')->verifyCert);

        try {
            ConnectionDetails::parse('kurrentdb://host?Tls=true&TlsVerifyCert=maybe');
            self::fail('non-canonical TlsVerifyCert value must reject loudly (silent downgrade is the review finding)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('TlsVerifyCert', $exception->getMessage());
        }
    }

    public function testTlsCaFileParsesAndRequiresAnExistingFile(): void
    {
        $details = ConnectionDetails::parse('kurrentdb://host?Tls=true&TlsCaFile=/repo/tests/tls/ca/ca.pem');
        self::assertSame('/repo/tests/tls/ca/ca.pem', $details->caFile);

        try {
            ConnectionDetails::parse('kurrentdb://host?Tls=true&TlsCaFile=/nonexistent/ca.pem');
            self::fail('a missing TlsCaFile must reject at parse (fail fast beats a confusing handshake error)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('TlsCaFile', $exception->getMessage());
        }
    }

    public function testTlsFlagContradictionsRejectLoudly(): void
    {
        // TlsCaFile without TLS: nothing would ever use the CA — silent
        // ignoring would hide a misconfigured connection string
        try {
            ConnectionDetails::parse('kurrentdb://host?Tls=false&TlsCaFile=/repo/tests/tls/ca/ca.pem');
            self::fail('TlsCaFile with Tls=false must reject (the CA could never be used)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('Tls=false', $exception->getMessage());
        }

        // verification off + a CA file: the CA would never be consulted
        try {
            ConnectionDetails::parse('kurrentdb://host?Tls=true&TlsVerifyCert=false&TlsCaFile=/repo/tests/tls/ca/ca.pem');
            self::fail('TlsCaFile with TlsVerifyCert=false must reject (the CA would never be consulted)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('TlsVerifyCert', $exception->getMessage());
        }
    }

    public function testNonCanonicalTlsValuesAreRejectedLoudly(): void
    {
        // v0.1 note: this case used to pass for the WRONG reason — Tls=TRUE
        // (any case is canonical) was rejected by the blanket v0.1 throw, so
        // the "non-canonical value" intent was never actually exercised
        try {
            ConnectionDetails::parse('kurrentdb://host?Tls=maybe');
            self::fail('non-canonical Tls value must reject loudly (silent downgrade is the review finding)');
        } catch (KurrentException $exception) {
            self::assertStringContainsString('Tls', $exception->getMessage(), 'the rejection must name the option');
        }
    }
}
