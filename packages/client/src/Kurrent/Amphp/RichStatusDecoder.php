<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Amp\Http\Client\Trailers;
use Kurrent\Exception\KurrentException;
use Kurrent\Exception\NotLeaderException;
use Kurrent\Exception\StreamDeletedException;
use Kurrent\Exception\WrongExpectedVersionException;

/**
 * Minimal rich-status decode for the frozen typed exception promises:
 * `grpc-status-details-bin` (a `google.rpc.Status`: code=1, message=2,
 * details=3 repeated `google.protobuf.Any`{type_url=1, value=2}) carrying the
 * server's typed error details.
 *
 * Scope (ADR-0005 phase-2 pull-forward, adversarial gate round 3): exactly
 * the details the frozen contract's `@throws` promises depend on —
 * `StreamRevisionConflictErrorDetails` → WrongExpectedVersionException,
 * `StreamTombstonedErrorDetails`/`StreamDeletedErrorDetails` →
 * StreamDeletedException, `NotLeaderNodeErrorDetails` → NotLeaderException.
 * Everything else returns null and falls through to the status-code map.
 *
 * Detail schema: `protos/kurrentdb/protocols/v2/streams/errors.proto`
 * (package `kurrentdb.protocol.v2.streams.errors`) and
 * `protos/kurrentdb/protocols/v2/errors.proto` (package `kurrent.rpc`) —
 * field numbers cited inline (rule 8).
 */
final class RichStatusDecoder
{
    private const DETAILS_TRAILER = 'grpc-status-details-bin';

    public static function toException(Trailers $trailers, string $context, ?string $headerBin = null, ?string $status = null): ?\Throwable
    {
        // the details-bin may ride the response HEADERS or the trailers
        // (Kestrel merges trailers-only failures into the headers)
        $bin = $trailers->getHeader(self::DETAILS_TRAILER) ?? $headerBin;
        if (!\is_string($bin) || $bin === '') {
            return null;
        }
        $bytes = \base64_decode($bin, true);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        foreach (Protobuf::fields($bytes) as [$field, , $value]) {
            if ($field !== 3) {
                continue; // google.rpc.Status.details (repeated Any)
            }
            $any = Protobuf::fields((string) $value);
            $typeUrl = (string) (Protobuf::field($any, 1) ?? '');
            $payload = (string) (Protobuf::field($any, 2) ?? '');
            // the detail's short name follows the LAST DOT of the type url
            // (packages are dot-separated: type.googleapis.com/kurrentdb.
            // protocol.v2.streams.errors.<Class>)
            $type = $typeUrl === '' ? '' : \substr($typeUrl, (int) \strrpos($typeUrl, '.') + 1);

            $mapped = match ($type) {
                // kurrentdb.protocol.v2.streams.errors (v2/streams/errors.proto)
                'StreamRevisionConflictErrorDetails' => self::wrongExpectedVersion($payload, $context),
                'StreamTombstonedErrorDetails', 'StreamDeletedErrorDetails' => self::streamDeleted($payload, $context),
                // kurrent.rpc (v2/errors.proto) — the redirect classification
                // is STATUS-GATED (5/9 only): parity with the trailer path, so
                // a hostile server can't reclassify arbitrary failures (round-6)
                'NotLeaderNodeErrorDetails' => \in_array($status ?? '', ['5', '9'], true)
                    ? self::notLeader($payload, $context)
                    : null,
                default => null,
            };
            if ($mapped !== null) {
                return $mapped;
            }
        }

        return null;
    }

    /**
     * StreamRevisionConflictErrorDetails: stream=1 (string),
     * expected_revision=2 (sint64), actual_revision=3 (sint64). The sint64
     * revision slots also carry the symbolic sentinels -1/-2/-4
     * (no_stream/any/stream_exists) server-side.
     */
    private static function wrongExpectedVersion(string $payload, string $context): \Throwable
    {
        $fields = Protobuf::fields($payload);
        $expected = self::revision(Protobuf::field($fields, 2));
        $actual = self::revision(Protobuf::field($fields, 3));
        $stream = Protobuf::sanitizeServerText((string) (Protobuf::field($fields, 1) ?? ''), 128); // server bytes, log-spoofing surface (same cap as the trailer path)

        return new WrongExpectedVersionException(
            currentRevision: $actual, // already mapped (int | sentinel string | null)
            expectedRevision: $expected,
            message: \sprintf('%s (the stream "%s" changed: expected %s, actual %s)', $context, $stream, \var_export($expected, true), \var_export($actual, true)),
        );
    }

    /** StreamTombstonedErrorDetails / StreamDeletedErrorDetails: stream=1 (string). */
    private static function streamDeleted(string $payload, string $context): \Throwable
    {
        $stream = Protobuf::sanitizeServerText((string) (Protobuf::field(Protobuf::fields($payload), 1) ?? ''), 128); // server bytes, log-spoofing surface

        return new StreamDeletedException(\sprintf('%s (the stream "%s" is tombstoned/deleted)', $context, $stream));
    }

    /**
     * NotLeaderNodeErrorDetails: current_leader=1 →
     * NodeInfo{host=1 (string), port=2 (int32), node_id=3 (optional string)}.
     */
    private static function notLeader(string $payload, string $context): ?\Throwable
    {
        // redirect-target validation parity with the trailer path (round-5
        // gate: the round-4 "parity" claim never actually landed): host/port
        // are server-controlled data — unvalidated values fall through to the
        // generic mapping instead of being exported as a routable address
        $leader = Protobuf::field(Protobuf::fields($payload), 1);
        $node = Protobuf::fields(\is_string($leader) ? $leader : '');
        $host = (string) (Protobuf::field($node, 1) ?? '');
        $port = (int) (Protobuf::field($node, 2) ?? 0);
        if (!self::safeRedirectHost($host) || $port < 1 || $port > 65535) {
            return null;
        }

        return new NotLeaderException(
            $host,
            $port,
            \sprintf('%s (this node is not the leader; the cluster leader is %s:%d)', $context, $host, $port),
        );
    }

    /**
     * Redirect-target validation WITHOUT regex (round-6: the PCRE class
     * `\x00-\x1f` mis-escaped into an x→NUL range and never compiled —
     * the "validation" silently accepted hostile hosts). Plain char-code
     * checks: no controls, no DEL, no C1, no whitespace, no /, no : (authority
     * smuggling), no @/?/# (userinfo/query/fragment injection into a rebuilt
     * authority), length-capped. Pure predicate: false = fall through to the
     * generic mapping, never export the host.
     */
    public static function safeRedirectHost(string $host): bool
    {
        if ($host === '' || \strlen($host) > 253) {
            return false;
        }
        for ($i = 0; $i < \strlen($host); $i++) {
            $code = \ord($host[$i]);
            if ($code <= 0x20 || $code === 0x7f || ($code >= 0x80 && $code < 0xa0) || $code >= 0xff) {
                return false;
            }
            if (\in_array($host[$i], ['/', '\\', ':', '@', '?', '#'], true)) {
                return false;
            }
        }

        return true;
    }

    /** @return null|int|string int revision, symbolic sentinel string, or null when absent */
    private static function revision(mixed $raw): null|int|string
    {
        if (!\is_int($raw)) {
            return null;
        }
        $value = Protobuf::zigzag($raw);

        return match ($value) {
            -1 => 'no_stream',
            -2 => 'any',
            -4 => 'stream_exists',
            default => $value,
        };
    }
}
