<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use InvalidArgumentException;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Services\Values;
use stdClass;

/**
 * What a Practice Lane data source holds, checked the same by every store and by the routes that take
 * one: an object of records, one per source, each record an object ({"order": {"total": 420}}), each
 * source named (text, not blank, no surrounding spaces), and at most MAX_BYTES as JSON.
 */
final class PracticeData
{
    /** The most a data source may hold, as JSON: 64 KiB, the size of a TEXT column. */
    public const int MAX_BYTES = 65535;

    /** What is wrong with $data, in words, or null when it is a data source. */
    public static function problem(mixed $data): ?string
    {
        if (!$data instanceof stdClass) {
            return 'A data source is a JSON object of records, one per source: {"order": {"total": 420}}.';
        }
        foreach (get_object_vars($data) as $source => $record) {
            $source = (string) $source;
            if (trim($source) === '' || trim($source) !== $source) {
                return 'A source is named, with no spaces at either end: ' . json_encode($source, JSON_UNESCAPED_UNICODE) . '.';
            }
            if (!$record instanceof stdClass) {
                return "Source $source is not a record: a record is an object of fields, {\"total\": 420}.";
            }
        }
        $text = Values::json($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($text === false) {
            return 'The data source can\'t be written as JSON.';
        }
        if (strlen($text) > self::MAX_BYTES) {
            return 'The data source is larger than ' . self::MAX_BYTES . ' bytes as JSON.';
        }
        return null;
    }

    /** The most characters a student may be: the student_email column's width, the most a user may have. */
    public const int MOST_STUDENT_CHARACTERS = Gate::USER_MAX;

    /**
     * What is wrong with $student as a data source's student, in words, or null: any UTF-8 text but blank,
     * of at most MOST_STUDENT_CHARACTERS characters, so no store is handed one it cannot keep.
     */
    public static function studentProblem(string $student): ?string
    {
        $characters = preg_match_all('/./su', $student);
        return match (true) {
            $characters === false => 'A data source belongs to a student: the student is not UTF-8 text.',
            trim($student) === '' => 'A data source belongs to a student: the student is blank.',
            $characters > self::MOST_STUDENT_CHARACTERS => "A data source belongs to a student: the student is $characters characters, at most " . self::MOST_STUDENT_CHARACTERS . '.',
            default => null,
        };
    }

    /** @throws InvalidArgumentException in studentProblem()'s words, when $student is not one a store can keep */
    public static function requireStudent(string $student): void
    {
        $problem = self::studentProblem($student);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    /** The data as stored: JSON text, its objects kept, numbers as written (5.0 stays 5.0). */
    public static function text(stdClass $data): string
    {
        return Values::json($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
