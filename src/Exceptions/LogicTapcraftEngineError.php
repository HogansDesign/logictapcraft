<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Exceptions;

use RuntimeException;

/**
 * The engine could not reach a verdict for a rule or a sub-rule: an unsupported operator, a target
 * that isn't a list. Distinct from a rule that evaluated and failed. The rule (or sub-rule) drops out
 * of the set and the reason is reported in engine_error; the rest of the set still applies.
 */
final class LogicTapcraftEngineError extends RuntimeException implements LogicTapcraftException
{
    /**
     * @param string $reason the code engine_error's entry carries (unsupported_operator,
     *        source_unavailable, …; evaluation_failed when nothing more is known)
     * @param array<string, mixed> $context what the entry's context holds
     */
    public function __construct(string $message, public readonly string $reason = 'evaluation_failed', public readonly array $context = [])
    {
        parent::__construct($message);
    }

    /**
     * A field, or a {{ }} reference, that holds an object (or a list with one in it) where a value is
     * judged: field_not_a_value. notAValue() in the JS engine's engine/errors.js writes it the same.
     *
     * @param list<string> $fields
     */
    public static function notAValue(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" holds an object, not a value. Point the rule at a field inside it.',
            'field_not_a_value', ['fields' => $fields]);
    }

    /**
     * A regex pattern read from a {{ }} reference that is outside the regex syntax both ports share,
     * or that the shared guard refuses (Rule refuses a typed one): field_not_a_pattern, naming the
     * reference. notAPattern() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function notAPattern(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" is not a pattern in the regex syntax both engines share.',
            'field_not_a_pattern', ['fields' => $fields]);
    }

    /**
     * A range, [lower, upper], whose lower limit is above its upper once its {{ }} references are
     * read: order is important, and no range is ever swapped. range_reversed, naming the references. A
     * typed range never gets here: Rule refuses it. rangeReversed() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function rangeReversed(array $fields): self
    {
        return new self('This check cannot run because ' . ($fields !== [] ? '"' . implode(', ', $fields) . '"' : 'its range') . ' puts the lower limit above the upper. Send the range as [lower, upper].',
            'range_reversed', ['fields' => $fields]);
    }

    /**
     * A field that is_true or is_false reads and that is not a boolean (Values::isBooleanValue()):
     * field_not_a_boolean, never failed as if it were judged. notABoolean() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function notABoolean(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" is not true or false. Send true, false, 1, 0, "true" or "false".',
            'field_not_a_boolean', ['fields' => $fields]);
    }

    /**
     * A field, or a {{ }} reference, that an operator reads as one value and that holds several (a list
     * of more than one, once a list of one is read as its value): field_several_values, never judged on
     * its first. severalValues() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function severalValues(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" holds several values, not one. Point the rule at one of them, or send one value.',
            'field_several_values', ['fields' => $fields]);
    }

    /**
     * A {{ }} reference in a set's criteria that holds one value, not a list (text, a number, a boolean):
     * no set was provided, field_not_a_set. One that holds nothing is blank_reference. notASet() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function notASet(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" is not a list. Send it as a list, even of one value.',
            'field_not_a_set', ['fields' => $fields]);
    }

    /**
     * A field, or a {{ }} reference, that a number operator reads and that is not a number
     * (Values::number() is NAN): field_not_a_number. notANumber() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function notANumber(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" is not a number. Write it as 1200 or -19.99.',
            'field_not_a_number', ['fields' => $fields]);
    }

    /**
     * A field, or a {{ }} reference, that str_* or a set would write as text and that holds a number
     * outside Values::isTextSafeNumber(): field_number_out_of_range. numberOutOfRange() in the JS engine
     * writes it the same.
     *
     * @param list<string> $fields
     */
    public static function numberOutOfRange(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" is a number too large or too small to compare as text. Send it as text.',
            'field_number_out_of_range', ['fields' => $fields]);
    }

    /**
     * A field that a date operator reads and that is not a date (Values::dateEpoch() is null):
     * field_not_a_date. notADate() in the JS engine writes it the same.
     *
     * @param list<string> $fields
     */
    public static function notADate(array $fields): self
    {
        return new self('This check cannot run because "' . implode(', ', $fields) . '" is not a date. Write it as 2026-11-15 or 2026-11-15 20:00:00.',
            'field_not_a_date', ['fields' => $fields]);
    }
}
