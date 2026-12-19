<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use LogicTapcraft\Repositories\PracticeData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** LogicTapcraft\Repositories\PracticeData: what a Practice Lane data source holds, and how it is written. */
final class PracticeDataTest extends PracticeTestCase
{
    private static function decoded(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function anObjectOfRecordsIsADataSource(): void
    {
        foreach (['{}', '{"order":{"total":420}}', '{"order":{}}', '{"order":{"address":{"zip":"02134"}},"customer":{"limit":1000,"vip":true,"note":null}}',
            '{"o":{"name":"O\'Hogan \"Q\" \\\\ café 🙂\nline"}}'] as $json) {
            self::assertNull(PracticeData::problem(self::decoded($json)), $json);
        }
    }

    #[Test]
    public function anythingElseIsRefusedSayingWhy(): void
    {
        $record = 'A data source is a JSON object of records, one per source: {"order": {"total": 420}}.';
        foreach (['[]', '[{"order":{}}]', '"x"', '5', 'null', 'true'] as $json) {
            self::assertSame($record, PracticeData::problem(self::decoded($json)), $json);
        }
        self::assertSame($record, PracticeData::problem(['order' => ['total' => 420]]), 'an array is not the decoded object');
        foreach (['{"order":420}' => 'Source order is not a record: a record is an object of fields, {"total": 420}.',
            '{"order":[1]}' => 'Source order is not a record: a record is an object of fields, {"total": 420}.',
            '{"order":null}' => 'Source order is not a record: a record is an object of fields, {"total": 420}.',
            '{"":{}}' => 'A source is named, with no spaces at either end: "".',
            '{" order":{}}' => 'A source is named, with no spaces at either end: " order".',
            '{"   ":{}}' => 'A source is named, with no spaces at either end: "   ".'] as $json => $why) {
            self::assertSame($why, PracticeData::problem(self::decoded($json)), $json);
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function students(): iterable
    {
        yield 'any text' => ["O'Hogan \"Q\" café 🙂", null];
        yield '255 characters, accented, 510 bytes' => [str_repeat('é', 255), null];
        yield '255 emoji, 1020 bytes' => [str_repeat('🙂', 255), null];
        yield '256 characters' => [str_repeat('a', 256), 'A data source belongs to a student: the student is 256 characters, at most 255.'];
        yield 'blank' => [" \t\n", 'A data source belongs to a student: the student is blank.'];
        yield 'not UTF-8' => ["sam\xFF", 'A data source belongs to a student: the student is not UTF-8 text.'];
    }

    /** A student is any UTF-8 text but blank, of at most 255 characters: what student_email holds, so no store is handed one it cannot keep. */
    #[Test]
    #[DataProvider('students')]
    public function aStudentIsTextAStoreCanKeep(string $student, ?string $problem): void
    {
        self::assertSame($problem, PracticeData::studentProblem($student));
    }

    #[Test]
    public function aDataSourceLargerThan64KibIsRefused(): void
    {
        $fits = self::decoded('{"o":{"t":"' . str_repeat('a', PracticeData::MAX_BYTES - strlen('{"o":{"t":""}}')) . '"}}');
        self::assertNull(PracticeData::problem($fits), 'exactly the limit');
        $over = self::decoded('{"o":{"t":"' . str_repeat('a', PracticeData::MAX_BYTES - strlen('{"o":{"t":""}}') + 1) . '"}}');
        self::assertSame('The data source is larger than 65535 bytes as JSON.', PracticeData::problem($over));
    }

    #[Test]
    public function itIsWrittenWithItsObjectsAndNumbersAsTheyAre(): void
    {
        self::assertSame('{"o":{"e":{},"l":[],"f":5.0,"n":5,"t":"O\'Hogan \\"Q\\" café/🙂"}}',
            PracticeData::text(self::decoded('{"o":{"e":{},"l":[],"f":5.0,"n":5,"t":"O\'Hogan \"Q\" café/🙂"}}')));
    }
}
