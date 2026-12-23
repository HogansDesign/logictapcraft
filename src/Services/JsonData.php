<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

use stdClass;

/**
 * What a data source must be: JSON. null, true and false, a finite number, text that is valid
 * Unicode, a list, or an object (an array with keys, or a plain stdClass) of these, nested at most
 * MAX_DEPTH levels. Anything else (an object of a class, a resource, NAN or INF, text that is not
 * UTF-8, a key that starts with NUL) is refused, naming where it is, so both engines read the same data the same way. Mirrors
 * jsonProblem() in the JS engine's engine/values.js: the same checks, the same messages.
 */
final class JsonData
{
    /** How deep a source may nest lists and objects; the source itself is level 1. */
    public const int MAX_DEPTH = 100;

    /**
     * The first thing in $value that JSON cannot carry, as "<path> is ...", or null when it is all JSON.
     *
     * @param string $path where $value sits, written as a rule names it ("request.items.0")
     */
    public static function problem(mixed $value, string $path, int $depth = 1): ?string
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return null;
        }
        if (is_float($value)) {
            return is_finite($value) ? null : "$path is " . (is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity')) . ', not a finite number';
        }
        if (is_string($value)) {
            return preg_match('//u', $value) === 1 ? null : "$path is text that is not valid Unicode";
        }
        if (is_array($value) || ($value instanceof stdClass)) {
            if ($depth > self::MAX_DEPTH) {
                return "$path is nested deeper than " . self::MAX_DEPTH . ' levels';
            }
            foreach ((array) $value as $key => $item) {
                if (is_string($key) && preg_match('//u', $key) !== 1) {
                    return "$path has a key that is not valid Unicode";
                }
                if (is_string($key) && str_starts_with($key, "\0")) {
                    return "$path has a key that starts with NUL";   // JSON allows it; PHP has no such property name
                }
                $problem = self::problem($item, "$path.$key", $depth + 1);
                if ($problem !== null) {
                    return $problem;
                }
            }
            return null;
        }
        return "$path is " . (is_object($value) ? 'an object of class ' . $value::class : 'a ' . get_debug_type($value)) . ', not a JSON value';
    }
}
