<?php

namespace App\Support;

/**
 * Reading single fields out of a message a remote agent sent. The JSON is whatever the far end
 * put there - an agent with a bug, or someone holding an agent's token - so a field the protocol
 * calls a string can arrive as a list, far longer than its column or with a NUL byte in it, and
 * a counter can be text or too big for an integer column.
 *
 * Nothing here throws. A value that isn't what it should be reads as null, and the caller
 * carries on as if the field had been left out, which the protocol always allows
 * (agent/COMPATIBILITY.md).
 */
final class AgentInput
{
    /** The largest value a Postgres `integer` column holds. */
    public const INT_MAX = 2147483647;

    /**
     * A text field: the string without NUL bytes, cut to $max characters. Null when it isn't a
     * string at all (or isn't valid UTF-8, which Postgres refuses).
     */
    public static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return mb_substr(str_replace("\0", '', $value), 0, $max);
    }

    /**
     * A whole-number field within $min..$max: a JSON number or a numeric string. Null for
     * anything else, and for a number outside the range.
     */
    public static function int(mixed $value, int $min = 0, int $max = self::INT_MAX): ?int
    {
        if (is_string($value) ? ! is_numeric($value) : (! is_int($value) && ! is_float($value))) {
            return null;
        }
        // Range first: a float past PHP's own integer range has no defined (int) value.
        if (! ($value >= $min && $value <= $max)) {
            return null;
        }

        return (int) $value;
    }
}
