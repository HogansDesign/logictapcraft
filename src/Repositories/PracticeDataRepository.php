<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use InvalidArgumentException;
use JsonException;
use PDO;
use RuntimeException;
use stdClass;

/**
 * The Practice Lane's data source over PDO (MySQL 8.4): the logictapcraft_practice_data table the schema
 * file builds, in the practice store's database, beside its logictapcraft_rule table. A rule it owns points at
 * it (logictapcraft_rule.practice_data_id, ON DELETE CASCADE): MySQL deletes the rules with it. Each row is one
 * student's (student_email, unique): a student finds, saves and owns through their own row alone.
 *
 * Every row is read by fromRow(), a pure function, unit-tested with no database. A row that isn't what
 * its columns say is refused, naming it: nothing is repaired.
 */
final class PracticeDataRepository implements PracticeDataRepositoryInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $dataTable = 'logictapcraft_practice_data',
        private readonly string $ruleTable = 'logictapcraft_rule',
    ) {
        foreach ([$dataTable, $ruleTable] as $name) {
            if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
                throw new InvalidArgumentException("Invalid table name: $name");
            }
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function find(string $student): ?array
    {
        self::requireStudent($student);
        $stmt = $this->pdo->prepare("SELECT id, student_email, data, updated_by, updated_at, created_at FROM `{$this->dataTable}` WHERE student_email = :student");
        $stmt->execute(['student' => $student]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? self::fromRow($row) : null;
    }

    public function save(stdClass $data, string $student): array
    {
        self::requireStudent($student);
        $problem = PracticeData::problem($data);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        // One statement, on the student's UNIQUE key: two first saves at once make one row, the later one's
        // data kept, never a duplicate-key failure.
        $this->pdo->prepare(
            "INSERT INTO `{$this->dataTable}` (student_email, data, updated_by) VALUES (:student, :data, :by) AS saved
             ON DUPLICATE KEY UPDATE data = saved.data, updated_by = saved.updated_by, updated_at = CURRENT_TIMESTAMP"
        )->execute(['student' => $student, 'data' => PracticeData::text($data), 'by' => $student]);
        return $this->find($student) ?? throw new RuntimeException('The data source was saved, then could not be read back');
    }

    public function attachRule(string $student, int $ruleId): void
    {
        $held = $this->find($student) ?? throw new RuntimeException('No data source is saved: save one before a rule is attached to it');
        $rule = $this->pdo->prepare("SELECT id FROM `{$this->ruleTable}` WHERE id = :rule");
        $rule->execute(['rule' => $ruleId]);
        if ($rule->fetchColumn() === false) {
            throw new InvalidArgumentException(PracticeData::noSuchRule($ruleId));
        }
        $this->pdo->prepare("UPDATE `{$this->ruleTable}` SET practice_data_id = :data WHERE id = :rule")
            ->execute(['data' => $held['id'], 'rule' => $ruleId]);
    }

    private static function requireStudent(string $student): void
    {
        $problem = PracticeData::studentProblem($student);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    /**
     * A row as PDO hands it over (data as JSON text; ids as ints or digit text, by driver), read.
     *
     * @param array<string, mixed> $row
     * @return array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}
     */
    public static function fromRow(array $row): array
    {
        $id = $row['id'] ?? null;
        if (is_string($id) && preg_match('/^[1-9][0-9]*$/D', $id) === 1) {
            $id = (int) $id;
        }
        if (!is_int($id) || $id < 1) {
            throw new RuntimeException('A practice data source row has no id: ' . json_encode($row['id'] ?? null));
        }
        try {
            $data = json_decode((string) ($row['data'] ?? ''), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("Practice data source $id: its data is not JSON ({$e->getMessage()})", 0, $e);
        }
        $problem = PracticeData::problem($data);
        if ($problem !== null) {
            throw new RuntimeException("Practice data source $id: $problem");
        }
        foreach (['student_email', 'updated_by', 'updated_at', 'created_at'] as $column) {
            if (!is_string($row[$column] ?? null)) {
                throw new RuntimeException("Practice data source $id: $column is not text");
            }
        }
        $problem = PracticeData::studentProblem($row['student_email']);
        if ($problem !== null) {
            throw new RuntimeException("Practice data source $id: $problem");
        }
        return ['id' => $id, 'student_email' => $row['student_email'], 'data' => $data, 'updated_by' => $row['updated_by'], 'updated_at' => $row['updated_at'], 'created_at' => $row['created_at']];
    }
}
