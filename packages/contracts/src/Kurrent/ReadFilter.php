<?php

declare(strict_types=1);

namespace Kurrent;

/**
 * A server-side `$all` read/subscription filter — one axis, one direction.
 *
 * The wire filter is a gRPC oneof (stream-name XOR event-type); carrying both
 * kinds in one VO with an explicit direction beats the reference client's two
 * booleans + two sequences because it makes the invalid combinations
 * unrepresentable.
 *
 * Wire semantics (verified): a server-side `$all` filter INCLUDES matching
 * events — so `include: true` maps to the prefix list and `include: false`
 * to a negative-lookahead regex over the prefixes. Match axis (kind) picks
 * the wire expression: stream names or event types.
 *
 * **No default filter exists in this contract**: reads stay explicit and
 * `$`-stream/system events pass through unless filtered by the caller.
 */
final class ReadFilter
{
    /**
     * @param ReadFilterKind $kind filter axis
     * @param list<string> $strings match expression(s) per kind
     * @param bool $include true = only matching events; false = exclude matches
     */
    public function __construct(
        public readonly ReadFilterKind $kind,
        public readonly array $strings,
        public readonly bool $include = false,
    ) {
        // adversarial-round edge cases: an empty list or an empty string
        // silently matches (include) or excludes EVERYTHING — invalid input,
        // loud rejection (CODING_STANDARDS rule 4)
        \count($strings) > 0 || throw new \InvalidArgumentException('ReadFilter requires at least one expression string');
        foreach ($strings as $string) {
            \is_string($string) && $string !== '' || throw new \InvalidArgumentException('ReadFilter expressions must be non-empty strings');
        }
    }
}
