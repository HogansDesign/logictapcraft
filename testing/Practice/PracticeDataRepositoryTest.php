<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use LogicTapcraft\Repositories\PracticeDataRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

/**
 * LogicTapcraft\Repositories\PracticeDataRepository: the logictapcraft_practice_data row read from PDO and written
 * back, with no database. MySQL's own part, the foreign key that deletes a data source's rules with it
 * (the schema file's ON DELETE CASCADE), needs a database: test it against yours.
 */
final class PracticeDataRepositoryTest extends PracticeTestCase
{
    /** @return array<string, mixed> a stored row, written by the testing user */
    private static function row(): array
    {
        return ['id' => 1, 'student_email' => self::user(), 'data' => '{"order":{"total":420,"tags":{}}}', 'updated_by' => self::user(), 'updated_at' => '2026-11-25 20:00:00', 'created_at' => '2026-11-25 19:00:00'];
    }

    #[Test]
    public function aRowReadsWithItsObjectsKept(): void
    {
        $read = PracticeDataRepository::fromRow(self::row());

        self::assertSame(1, $read['id']);
        self::assertSame(420, $read['data']->order->total);
        self::assertIdentical(new stdClass(), $read['data']->order->tags, '{} stays an object');
        self::assertSame(['id', 'student_email', 'data', 'updated_by', 'updated_at', 'created_at'], array_keys($read));
        self::assertSame([self::user(), self::user(), '2026-11-25 20:00:00', '2026-11-25 19:00:00'], [$read['student_email'], $read['updated_by'], $read['updated_at'], $read['created_at']]);
        self::assertIdentical(PracticeDataRepository::fromRow(self::row()), PracticeDataRepository::fromRow(['id' => '1'] + self::row()),
            'an id the driver hands back as digit text reads the same');
    }

    #[Test]
    public function aBrokenRowIsRefusedNamingIt(): void
    {
        self::assertSame('A practice data source row has no id: "x"', self::refusal(fn() => PracticeDataRepository::fromRow(['id' => 'x'] + self::row())));
        self::assertSame('A practice data source row has no id: 0', self::refusal(fn() => PracticeDataRepository::fromRow(['id' => 0] + self::row())));
        self::assertStringStartsWith('Practice data source 1: its data is not JSON', (string) self::refusal(fn() => PracticeDataRepository::fromRow(['data' => '{'] + self::row())));
        self::assertSame('Practice data source 1: Source order is not a record: a record is an object of fields, {"total": 420}.',
            self::refusal(fn() => PracticeDataRepository::fromRow(['data' => '{"order":5}'] + self::row())));
        self::assertSame('Practice data source 1: updated_by is not text', self::refusal(fn() => PracticeDataRepository::fromRow(['updated_by' => null] + self::row())));
        self::assertSame('Practice data source 1: student_email is not text', self::refusal(fn() => PracticeDataRepository::fromRow(['student_email' => null] + self::row())));
        self::assertSame('Practice data source 1: A data source belongs to a student: the student is blank.', self::refusal(fn() => PracticeDataRepository::fromRow(['student_email' => " \t"] + self::row())));
    }

    #[Test]
    public function aTableNameMustBeOne(): void
    {
        self::assertSame('Invalid table name: x`; DROP', self::refusal(fn() => new PracticeDataRepository($this->pdo(), 'x`; DROP')));
        self::assertSame('Invalid table name: g g', self::refusal(fn() => new PracticeDataRepository($this->pdo(), 'logictapcraft_practice_data', 'g g')));
    }

    #[Test]
    public function findReadsTheStudentsOwnRowOrNothing(): void
    {
        $written = [];
        self::assertNull((new PracticeDataRepository($this->pdo([], [], $written)))->find(self::user()));
        self::assertSame([['SELECT id, student_email, data, updated_by, updated_at, created_at FROM `logictapcraft_practice_data` WHERE student_email = :student', ['student' => self::user()]]], $written,
            'the student\'s row alone, by a bound parameter');
        self::assertSame(1, (new PracticeDataRepository($this->pdo([self::row()])))->find(self::user())['id']);
    }

    /**
     * A save is one statement on the student's UNIQUE key, never a find and then an INSERT: a first save
     * inserts, a later one (or a second first save at the same moment) replaces the data; then it is read back.
     */
    #[Test]
    public function aSaveIsOneUpsertOnTheStudentsKeyThenReadBack(): void
    {
        $data = json_decode('{"order":{"total":5.0,"name":"O\'Hogan"}}', false);
        $written = [];

        $saved = (new PracticeDataRepository($this->pdo([self::row()], [], $written)))->save($data, self::user());

        self::assertSame([
            ["INSERT INTO `logictapcraft_practice_data` (student_email, data, updated_by) VALUES (:student, :data, :by) AS saved
             ON DUPLICATE KEY UPDATE data = saved.data, updated_by = saved.updated_by, updated_at = CURRENT_TIMESTAMP",
                ['student' => self::user(), 'data' => '{"order":{"total":5.0,"name":"O\'Hogan"}}', 'by' => self::user()]],
            ['SELECT id, student_email, data, updated_by, updated_at, created_at FROM `logictapcraft_practice_data` WHERE student_email = :student', ['student' => self::user()]],
        ], $written);
        self::assertSame(1, $saved['id']);
    }

    #[Test]
    public function aSaveOfWhatIsNotADataSourceIsRefusedAndWritesNothing(): void
    {
        $written = [];
        self::assertSame('Source order is not a record: a record is an object of fields, {"total": 420}.',
            self::refusal(fn() => (new PracticeDataRepository($this->pdo([], [], $written)))->save(json_decode('{"order":1}', false), self::user())));
        self::assertSame([], $written);
    }

    #[Test]
    public function aBlankStudentIsRefusedAndNothingAsked(): void
    {
        $written = [];
        $store = new PracticeDataRepository($this->pdo([], [], $written));
        foreach ([fn() => $store->find(''), fn() => $store->save(new stdClass(), ' '), fn() => $store->attachRule("\n", 3)] as $call) {
            self::assertSame('A data source belongs to a student: the student is blank.', self::refusal($call));
        }
        self::assertSame([], $written);
    }

    #[Test]
    public function attachRuleTiesTheRuleToTheStudentsDataSource(): void
    {
        $written = [];
        (new PracticeDataRepository($this->pdo([['id' => 7] + self::row()], [['id' => 3]], $written)))->attachRule(self::user(), 3);
        self::assertSame(['SELECT id FROM `logictapcraft_rule` WHERE id = :rule', ['rule' => 3]], $written[1], 'the rule asked for first');
        self::assertSame(['UPDATE `logictapcraft_rule` SET practice_data_id = :data WHERE id = :rule', ['data' => 7, 'rule' => 3]], $written[2],
            'one column: a rule another student\'s data source owned is theirs no longer');

        $written = [];
        self::assertSame('Rule 4 is not in the practice store: only a rule the store holds is attached to a data source.',
            self::refusal(fn() => (new PracticeDataRepository($this->pdo([['id' => 7] + self::row()], [], $written)))->attachRule(self::user(), 4)),
            'a rule the store does not hold: never a quiet no-op');
        self::assertSame([], array_values(array_filter($written, static fn(array $w): bool => str_starts_with($w[0], 'UPDATE'))), 'and nothing written');
        self::assertSame('No data source is saved: save one before a rule is attached to it',
            self::refusal(fn() => (new PracticeDataRepository($this->pdo([])))->attachRule(self::user(), 3)));
    }

    /**
     * A PDO whose prepared statements record [sql, params] in $written, and whose SELECTs answer $first and
     * then $then (the rows of the student's row read).
     *
     * @param list<array<string, mixed>> $first
     * @param list<array<string, mixed>> $then
     * @param list<array{string, array<string, mixed>}> $written
     */
    private function pdo(array $first = [], array $then = [], array &$written = []): PDO
    {
        $pdo = $this->createStub(PDO::class);
        $pdo->method('setAttribute')->willReturn(true);
        $answers = [$first, $then];
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$written, &$answers): PDOStatement {
            $rows = str_starts_with($sql, 'SELECT') ? (array_shift($answers) ?? []) : [];
            $stmt = $this->createStub(PDOStatement::class);
            $stmt->method('execute')->willReturnCallback(function (?array $params = null) use (&$written, $sql): bool {
                $written[] = [$sql, $params];
                return true;
            });
            $stmt->method('fetch')->willReturn($rows[0] ?? false);
            $stmt->method('fetchColumn')->willReturn(isset($rows[0]) ? reset($rows[0]) : false);
            return $stmt;
        });
        return $pdo;
    }
}
