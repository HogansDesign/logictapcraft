<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

use LogicTapcraft\Exceptions\LogicTapcraftEngineError;
use stdClass;

/**
 * LogicTapcraft's value rules: how the rule contract reads a value as a number, as text, as "nothing", as a
 * date, and when two values are the same. Both ports follow these rules (the JS engine applies them
 * natively), which is how they reach the same verdict on the same rules and data.
 *
 * Values are as JSON decodes them: an object is a stdClass, a list is a PHP list.
 */
final class Values
{
    public const int DAY_MS = 86400000;

    /**
     * Number text, the one grammar both ports read: an optional sign, digits with an optional fraction
     * (or a fraction alone), an optional exponent. Nothing else: no hex, 0b, 0o, Infinity, NaN or inner
     * space. NUMBER_TEXT in the JS engine's engine/values.js.
     */
    private const string NUMBER_TEXT = '/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/D';

    /**
     * Whether text is a number as LogicTapcraft reads one: trimmed as trim() trims it (never Unicode
     * spaces), it is NUMBER_TEXT and finite (1e999 is not). isNumberText() in the JS engine.
     */
    public static function isNumberText(mixed $s): bool
    {
        return is_string($s) && !is_nan(self::numberFromText($s));
    }

    /** Text as a number by NUMBER_TEXT, NAN when it isn't one. */
    private static function numberFromText(string $s): float
    {
        $t = trim($s);
        if (preg_match(self::NUMBER_TEXT, $t) !== 1) {
            return NAN;
        }
        $n = (float) $t;
        return is_finite($n) ? $n : NAN;
    }

    /**
     * A value as a number, NAN when it isn't one. A finite number is itself; text is a number only by
     * isNumberText() (" 12 " is 12; "0x1A", "Infinity", "" and "12" with a no-break space are not); a
     * list of exactly one value reads as that value ([5] and ["5"] are 5). Nothing else is a number:
     * null, a boolean, an object, an empty or longer list. toNumber() in the JS engine.
     */
    public static function number(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return is_finite((float) $v) ? (float) $v : NAN;
        }
        if (is_string($v)) {
            return self::numberFromText($v);
        }
        if (is_array($v)) {
            return count($v) === 1 && array_is_list($v) ? self::number($v[0]) : NAN;
        }
        return NAN;
    }

    /** The smallest number, either side of 0, that is written as text: 0.000001. TEXT_NUMBER_MIN in the JS engine. */
    public const float TEXT_NUMBER_MIN = 0.000001;

    /** The largest whole number JavaScript holds exactly: 2^53 − 1. */
    public const int TEXT_NUMBER_MAX = 9007199254740991;

    /**
     * Whether a number is written as text the same in both ports, with no exponent: 0, or 0.000001 to
     * 9007199254740991 (2^53 − 1), either sign. Outside that, JavaScript writes 1e-7 and 1e+21 and rounds
     * whole numbers, so str_* and the sets refuse to compare it. isTextSafeNumber() in the JS engine.
     */
    public static function isTextSafeNumber(mixed $n): bool
    {
        if (!is_int($n) && !is_float($n)) {
            return false;
        }
        $abs = abs((float) $n);
        return is_finite($abs) && ($abs === 0.0 || ($abs >= self::TEXT_NUMBER_MIN && $abs <= self::TEXT_NUMBER_MAX));
    }

    /** Whether a value is, or a list holds at any depth, a number that is not isTextSafeNumber(). */
    public static function holdsNumberOutOfTextRange(mixed $v): bool
    {
        foreach (self::flatList($v) as $x) {
            if ((is_int($x) || is_float($x)) && !self::isTextSafeNumber($x)) {
                return true;
            }
        }
        return false;
    }

    /**
     * $v as JSON, as json_encode() writes it with $flags, its numbers always in their shortest form (0.1 is
     * 0.1), whatever the host's serialize_precision: with 17, json_encode() writes 0.1 as
     * 0.10000000000000001, the same number in other words, which would change what a store keeps. The
     * host's setting is put back. Every store writes through it.
     */
    public static function json(mixed $v, int $flags): string|false
    {
        $was = ini_get('serialize_precision');
        if ($was === '-1') {
            return json_encode($v, $flags);
        }
        ini_set('serialize_precision', '-1');
        try {
            return json_encode($v, $flags);
        } finally {
            ini_set('serialize_precision', (string) $was);
        }
    }

    /**
     * A value as text: true is "true", 5.0 is "5", a list joins with commas. A number is written only when
     * isTextSafeNumber(): one outside is refused before any comparison writes it, so reaching one here is
     * an engine error, never a 1e+21. toText() in the JS engine.
     *
     * @throws LogicTapcraftEngineError on a number outside isTextSafeNumber()
     */
    public static function string(mixed $v): string
    {
        if ((is_int($v) || (is_float($v) && is_finite($v))) && !self::isTextSafeNumber($v)) {
            throw new LogicTapcraftEngineError('a number outside 0.000001 to 9007199254740991, either side of 0, is never written as text');
        }
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            if (is_nan($v)) {
                return 'NaN';
            }
            if (is_infinite($v)) {
                return $v > 0 ? 'Infinity' : '-Infinity';
            }
            if ($v == floor($v)) {
                return number_format($v, 0, '.', '');
            }
            return self::shortestDecimal($v);
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_array($v)) {
            // [1, [2, 3]] joins to "1,2,3"; null elements join as "".
            return implode(',', array_map(static fn($x) => $x === null ? '' : self::string($x), $v));
        }
        return '[object Object]';
    }

    /**
     * A non-whole float inside isTextSafeNumber() as JavaScript's String() writes it: the fewest digits
     * that read back as the same number (19.99 is "19.99", 0.1 + 0.2 is "0.30000000000000004"), in
     * plain decimal notation. %H (%G that never follows the locale: under de_DE %G writes "19,99") writes
     * an exponent only below 0.0001, which is written out in full (0.000015 is "0.000015"), %F as
     * locale-free. Worked out here, so no PHP setting (precision, serialize_precision, the locale) can
     * change it.
     */
    private static function shortestDecimal(float $v): string
    {
        for ($p = 1; $p <= 17; $p++) {
            $g = sprintf("%.{$p}H", $v);
            if ((float) $g === $v) {
                break;
            }
        }
        if (!str_contains($g, 'E')) {
            return $g;
        }
        [$mantissa, $exponent] = explode('E', $g);
        $fraction = strlen(explode('.', $mantissa)[1] ?? '');
        $decimals = max(0, $fraction - (int) $exponent);
        $fixed = sprintf("%.{$decimals}F", $v);
        return str_contains($fixed, '.') ? rtrim(rtrim($fixed, '0'), '.') : $fixed;
    }

    /** The engine's one definition of "nothing": null, or the empty string (a missing path reads as ""). */
    public static function isNothing(mixed $v): bool
    {
        return $v === null || $v === '';
    }

    /**
     * What a {{ }} reference must not resolve to: nothing, blank text, or a list holding only those, at
     * any depth ([], [null], [""], [[" "]]). A list with one value in it is not blank. isBlank() in the
     * JS engine.
     */
    public static function blank(mixed $v): bool
    {
        if (is_array($v)) {
            foreach (self::flatList($v) as $x) {
                if (!self::blank($x)) {
                    return false;
                }
            }
            return true;
        }
        return self::isNothing($v) || (is_string($v) && trim($v) === '');
    }

    /**
     * A criteria entry that reads data: "{{ source.field }}", the whole entry, spaces inside the braces
     * optional: ASCII whitespace only (space, tab, a line break, a form feed), as the JS port reads it.
     * Any other space (a no-break space, U+3000, U+FEFF) is part of the path, which Rule then refuses.
     * Returns the path it names, or null when the entry is anything else (a number, or text the author
     * typed, dots and all). Whether the path is well formed is Rule's to check.
     */
    public static function reference(mixed $entry): ?string
    {
        // \x0B, the vertical tab alone, as JavaScript's \v: PCRE's \v is every vertical space, and
        // without the u modifier the byte 0x85 too, the last byte of a letter such as Å (C3 85).
        return is_string($entry) && preg_match('/^\{\{[ \t\n\x0B\f\r]*([^{}]*?)[ \t\n\x0B\f\r]*\}\}$/D', $entry, $m) === 1 ? $m[1] : null;
    }

    /** The first element of a list, or the value itself. */
    public static function firstScalar(mixed $v): mixed
    {
        return is_array($v) ? ($v[0] ?? null) : $v;
    }

    /**
     * What a field holds, as a rule's target and a sub-rule's depends both read it: a list of exactly one
     * value, at any depth, is that value ([true] and [[true]] are true). Any other list is left as it
     * is. oneValue() in the JS engine.
     */
    public static function oneValue(mixed $v): mixed
    {
        while (is_array($v) && count($v) === 1 && array_is_list($v)) {
            $v = $v[0];
        }
        return $v;
    }

    /**
     * Whether a value holds several values, where one is read: a list that, once a list of one is read as
     * its value (oneValue()), is still a list and is not blank. severalValues() in the JS engine.
     */
    public static function severalValues(mixed $v): bool
    {
        $one = self::oneValue($v);
        return is_array($one) && !self::blank($one);
    }

    /**
     * Whether a value is a boolean as is_true and is_false read one: true, false, 1, 0, "true", "false",
     * "1" or "0", and nothing else ("yes", "TRUE", " true", "1.0", 2). isBooleanValue() in the JS engine.
     */
    public static function isBooleanValue(mixed $v): bool
    {
        return is_bool($v) || ((is_int($v) || is_float($v)) && ($v == 1 || $v == 0)) || in_array($v, ['true', 'false', '1', '0'], true);
    }

    /** A value as a flat list: nothing is [], a scalar is [v], a list is flattened all the way down. */
    public static function flatList(mixed $v): array
    {
        if ($v === null) {
            return [];
        }
        if (!is_array($v)) {
            return [$v];
        }
        $out = [];
        array_walk_recursive($v, static function ($x) use (&$out) {
            $out[] = $x;
        });
        return $out;
    }

    /**
     * Set membership. A set is not type-safe: each member and the value sought are read as text
     * (string()), so 3, 3.0 and "3" all match, as a form's "3" must. Nothing (blank(): null, "", blank
     * text, a list of only those) is never a member, and never found: a blank among the items of a list
     * read from the data matches no value. includes() in the JS engine.
     */
    public static function includes(array $set, mixed $item): bool
    {
        if (self::blank($item)) {
            return false;
        }
        $sought = self::string($item);
        foreach ($set as $x) {
            if (!self::blank($x) && self::string($x) === $sought) {
                return true;
            }
        }
        return false;
    }

    /**
     * A value as a moment, in epoch milliseconds, or null when it isn't one. Read: a date (2026-11-15) or
     * a date-time with no zone (2026-11-15 20:00:00, or a T for the space), years 1000 to 9999. It is
     * computed as UTC and never converted: what time it stands for is the data source's to decide. A
     * date is read only if writing it back gives the same text, so 2026-02-30 and 24:00:00 are refused,
     * never rolled over. Anything else (a zone, fractions, 11/15/2026, a number) is not a date.
     * dateEpoch() in the JS engine.
     *
     * @throws LogicTapcraftEngineError on a 32-bit PHP, which can't hold a moment past 2038
     */
    public static function dateEpoch(mixed $v): ?int
    {
        self::requireSixtyFourBit(PHP_INT_SIZE);
        if (!is_string($v) || preg_match('/^[1-9]\d{3}-\d{2}-\d{2}([T ]\d{2}:\d{2}:\d{2})?$/D', $v) !== 1) {
            return null;
        }
        $text = str_replace('T', ' ', $v);
        [$y, $mo, $d, $h, $mi, $s] = array_map('intval', preg_split('/[- :]/', $text)) + [0, 0, 0, 0, 0, 0];
        $epoch = gmmktime($h, $mi, $s, $mo, $d, $y);
        return str_starts_with(gmdate('Y-m-d H:i:s', $epoch), $text) ? $epoch * 1000 : null;
    }

    /** @throws LogicTapcraftEngineError when PHP's integers are narrower than 64 bits */
    public static function requireSixtyFourBit(int $intSize): void
    {
        if ($intSize < 8) {
            throw new LogicTapcraftEngineError("LogicTapcraft reads dates only on a 64-bit PHP (this one's integers are $intSize bytes).");
        }
    }

    /** Today's calendar date (UTC) at UTC midnight, in epoch milliseconds. */
    public static function todayEpoch(\DateTimeImmutable $now): float
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        return (float) gmmktime(0, 0, 0, (int) $utc->format('n'), (int) $utc->format('j'), (int) $utc->format('Y')) * 1000;
    }

    /** The day of the month of an epoch-milliseconds moment, read as UTC. */
    public static function utcDayOfMonth(int $ms): int
    {
        return (int) gmdate('j', intdiv($ms, 1000));
    }

    /**
     * Lists stay lists; an associative array (a definition's object) becomes a stdClass, as JSON decodes it.
     * Written through json(), so no number loses a digit to the host's serialize_precision.
     */
    public static function normalize(mixed $v): mixed
    {
        if (is_array($v) || $v instanceof stdClass) {
            return json_decode((string) self::json($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), false, 512, JSON_THROW_ON_ERROR);
        }
        return $v;
    }
}
