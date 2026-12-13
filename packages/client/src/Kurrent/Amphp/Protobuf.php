<?php

declare(strict_types=1);

namespace Kurrent\Amphp;

use Kurrent\Exception\KurrentException;

/**
 * Protobuf wire encoding for the KurrentDB gRPC protocol — varint plus
 * length-delimited (everything the Streams API uses). Battle-tested in the
 * spike; the committed-stubs workflow will replace its usage, not its logic.
 */
final class Protobuf
{
    public const int VARINT = 0;
    public const int I64 = 1;
    public const int LEN = 2;
    public const int I32 = 5;

    public static function tag(int $field, int $wire): string
    {
        return self::varint(($field << 3) | $wire);
    }

    public static function varint(int $value): string
    {
        if ($value < 0) {
            throw new \InvalidArgumentException('negative varint: use int64Bytes() for signed 64-bit fields');
        }
        $out = '';
        do {
            $byte = $value & 0x7f;
            $value >>= 7;
            $out .= \pack('C', $byte | ($value !== 0 ? 0x80 : 0)); // pack('C') === chr() for 0..255, without the version-dependent range stubs
        } while ($value !== 0);

        return $out;
    }

    public static function msg(int $field, string $bytes): string
    {
        return self::tag($field, self::LEN) . self::varint(\strlen($bytes)) . $bytes;
    }

    public static function bytes(int $field, string $bytes): string
    {
        return self::msg($field, $bytes);
    }

    /**
     * Varint field; pass $force to serialize oneof members even when zero.
     */
    public static function num(int $field, int $value, bool $force = false): string
    {
        if ($value === 0 && !$force) {
            return '';
        }

        return self::tag($field, self::VARINT) . self::varint($value);
    }

    /**
     * Signed 64-bit varint encoded directly from 8 raw big-endian bytes
     * (PHP ints cannot shift past 2^32 safely): 7-bit groups LSB-first,
     * 10 bytes, the 10th carrying only value bit 63.
     */
    public static function int64Bytes(int $field, string $eightBytes): string
    {
        if (\strlen($eightBytes) !== 8) {
            throw new \InvalidArgumentException('int64 field needs exactly 8 bytes');
        }
        $bits = '';
        for ($i = 7; $i >= 0; $i--) {
            $bits .= \strrev(\sprintf('%08b', \ord($eightBytes[$i])));
        }
        $out = '';
        for ($i = 0; $i <= 9; $i++) {
            $chunk = \bindec(\strrev(\str_pad(\substr($bits, $i * 7, 7), 7, '0')));
            $out .= \pack('C', $chunk | ($i === 9 ? 0x00 : 0x80));
        }

        return self::tag($field, self::VARINT) . $out;
    }

    /**
     * Decode a zigzag-encoded sint64 value (proto sint* fields store the
     * two's-complement-swapped varint). Server conflict details carry
     * revisions as sint64.
     */
    public static function zigzag(int $raw): int
    {
        return ($raw >> 1) ^ -($raw & 1);
    }

    public static function readVarint(string $buf, int &$pos): int
    {
        $result = 0;
        $shift = 0;
        $len = \strlen($buf);
        while (true) {
            if ($pos >= $len) {
                throw new KurrentException('truncated varint');
            }
            $byte = \ord($buf[$pos++]);
            $result |= ($byte & 0x7f) << $shift;
            if (($byte & 0x80) === 0) {
                return $result;
            }
            $shift += 7;
            if ($shift >= 70) {
                throw new KurrentException('varint too long');
            }
        }
    }

    /**
     * Decode a message into a list of [field, wire, value] tuples.
     *
     * @return list<array{0: int, 1: int, 2: string|int}> value: varint fields
     *         arrive as int, every byte-carrying field (LEN/I64/I32) as string
     */
    public static function fields(string $buf): array
    {
        $pos = 0;
        $fields = [];
        $len = \strlen($buf);
        $maxFieldSize = 17 * 1024 * 1024;
        while ($pos < $len) {
            $key = self::readVarint($buf, $pos);
            $field = $key >> 3;
            $wire = $key & 7;
            switch ($wire) {
                case self::VARINT:
                    $fields[] = [$field, $wire, self::readVarint($buf, $pos)];
                    break;
                case self::LEN:
                    $size = self::readVarint($buf, $pos);
                    // a hostile 10-byte varint can yield a negative int64
                    // (bit 63 set) — without this guard `$pos += $size` runs
                    // away astronomically inside the loop (review-noted hang)
                    $size >= 0 && $size <= $maxFieldSize || throw new KurrentException(\sprintf('malformed length-delimited field size %d', $size));
                    if ($pos + $size > $len) {
                        throw new KurrentException('truncated length-delimited field');
                    }
                    $fields[] = [$field, $wire, \substr($buf, $pos, $size)];
                    $pos += $size;
                    break;
                case self::I64:
                    $pos + 8 <= $len || throw new KurrentException('truncated fixed64 field');
                    $fields[] = [$field, $wire, \substr($buf, $pos, 8)];
                    $pos += 8;
                    break;
                case self::I32:
                    $pos + 4 <= $len || throw new KurrentException('truncated fixed32 field');
                    $fields[] = [$field, $wire, \substr($buf, $pos, 4)];
                    $pos += 4;
                    break;
                default:
                    throw new KurrentException("unsupported wire type $wire");
            }
        }

        return $fields;
    }

    /** @param list<array{0: int, 1: int, 2: string|int}> $fields */
    public static function field(array $fields, int $field): string|int|null
    {
        foreach ($fields as [$f, , $v]) {
            if ($f === $field) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Server-controlled text bound for exception messages / logs: strip C0
     * controls + DEL (bytes < 0x20 and 0x7F — newline/carriage-return/ANSI
     * escape forgery, log injection) and cap the length. Byte-based: safe
     * for UTF-8 content (multibyte sequences are all >= 0x80).
     */
    public static function sanitizeServerText(string $value, int $cap = 256): string
    {
        $stripped = \preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? $value;

        return \substr($stripped, 0, $cap);
    }

    /** gRPC message framing: compression flag byte (0) + big-endian uint32 length. */
    public static function grpcFrame(string $message): string
    {
        return "\x00" . \pack('N', \strlen($message)) . $message;
    }

    /** Incrementally yields complete gRPC frames from body chunks. */
    /** @param iterable<string> $chunks
     * @return \Generator<int, string>
     */
    public static function grpcFrames(iterable $chunks): \Generator
    {
        // 17 MiB = the KurrentDB Go client's maxInboundMessageLength
        // (KurrentDB-Client-Go impl.go): a hostile server may declare up to
        // 4 GiB and drip bytes into our buffer — reject before accumulating.
        // Enforced HERE so every consuming path (streamFrames, firstFrame,
        // discardBody, currentVersion, globalCommitPosition) is covered.
        $maxFrame = 17 * 1024 * 1024;
        $buffer = '';
        foreach ($chunks as $chunk) {
            $buffer .= $chunk;
            while (\strlen($buffer) >= 5) {
                $framed = \unpack('N', \substr($buffer, 1, 4));
                \is_array($framed) && \is_int($framed[1] ?? null) || throw new KurrentException('malformed gRPC frame header');
                $len = $framed[1];
                $len <= $maxFrame || throw new KurrentException(\sprintf('server sent an oversized gRPC frame (declared %d bytes, cap %d)', $len, $maxFrame));
                if (\strlen($buffer) < 5 + $len) {
                    break; // wait for the next chunk
                }
                // the compression flag byte must be 0 — we never advertise
                // grpc-encoding, so a non-zero flag is a protocol violation
                // (feeding "compressed" bytes to the parser would crash it)
                $buffer[0] === "\x00" || throw new KurrentException('server sent a compressed gRPC frame (we never negotiated grpc-encoding)');
                yield \substr($buffer, 5, $len);
                $buffer = \substr($buffer, 5 + $len);
            }
        }
        if ($buffer !== '') {
            throw new KurrentException('truncated gRPC frame (first 64 bytes): ' . \substr(\bin2hex($buffer), 0, 128));
        }
    }
}
