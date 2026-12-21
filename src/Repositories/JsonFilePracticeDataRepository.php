<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\Services\Values;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * The Practice Lane's data sources as one JSON file, for a host with no database: the rows the
 * logictapcraft_practice_data table would hold, one per student, each with the ids of the rules it owns
 * (what the table's rules point at with practice_data_id; a file has no foreign key, so deleting the file
 * deletes no rule). Every write for a student keeps only the ids the rule store still holds, so a rule
 * deleted since is dropped from the list at the student's next save or attachRule().
 *
 *   {"about": "…", "rows": [{"id": 1, "student_email": "…", "data": {"order": {"total": 420}}, "rules": [3],
 *     "updated_by": "…", "updated_at": "2026-11-25 20:00:00", "created_at": "2026-11-25 20:00:00"}]}
 *
 * The file's folder must exist; the file is created by the first save. Every call takes a lock on a file
 * beside it (<file>.lock), shared to read and exclusive to write, and a save replaces the file whole (a
 * new file, renamed over the old), as JsonFileRuleRepository does. A file that is not a data source store
 * is refused, naming it.
 */
final class JsonFilePracticeDataRepository implements PracticeDataRepositoryInterface
{
    private const string ABOUT = 'The Practice Lane\'s data sources, as the logictapcraft_practice_data table holds them, one per student, and the rules each owns. Written by JsonFilePracticeDataRepository; change it through the Practice Lane, not by hand.';

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param RuleRepositoryInterface $rules the practice store's rules: attachRule() takes only a rule it holds
     * @param (Closure(): DateTimeImmutable)|null $clock "now", for updated_at and created_at (for tests)
     */
    public function __construct(private readonly string $file, private readonly RuleRepositoryInterface $rules, ?Closure $clock = null)
    {
        if ($file === '' || !is_dir(dirname($file))) {
            throw new InvalidArgumentException("The practice data source's folder does not exist: " . dirname($file));
        }
        if (is_dir($file)) {
            throw new InvalidArgumentException("The practice data source is a folder, not a file: $file");
        }
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Where a files practice store keeps it: beside its rule file, logictapcraft-practice.json → logictapcraft-practice.data.json. */
    public static function besideRules(string $ruleFile): string
    {
        return preg_replace('/\.json$/D', '', $ruleFile) . '.data.json';
    }

    public function find(string $student): ?array
    {
        self::requireStudent($student);
        return $this->locked(false, function (array $rows) use ($student): ?array {
            $at = self::at($rows, $student);
            return $at === null ? null : self::shown($rows[$at]);
        });
    }

    public function save(stdClass $data, string $student): array
    {
        self::requireStudent($student);
        $problem = PracticeData::problem($data);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        return $this->locked(true, function (array $rows) use ($data, $student): array {
            $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $at = self::at($rows, $student);
            if ($at === null) {
                $id = $rows === [] ? 1 : max(array_column($rows, 'id')) + 1;
                $rows[] = ['id' => $id, 'student_email' => $student, 'data' => $data, 'rules' => [], 'updated_by' => $student, 'updated_at' => $now, 'created_at' => $now];
                $at = array_key_last($rows);
            } else {
                $rows[$at] = ['data' => $data, 'updated_by' => $student, 'updated_at' => $now, 'rules' => $this->held($rows[$at]['rules'])] + $rows[$at];
            }
            $this->write($rows);
            return self::shown($rows[$at]);
        });
    }

    public function attachRule(string $student, int $ruleId): void
    {
        self::requireStudent($student);
        if ($this->rules->find($ruleId) === null) {
            throw new InvalidArgumentException(PracticeData::noSuchRule($ruleId));
        }
        $this->locked(true, function (array $rows) use ($student, $ruleId): void {
            $at = self::at($rows, $student) ?? throw new RuntimeException('No data source is saved: save one before a rule is attached to it');
            // One data source owns a rule: attaching it here takes it from any other, as the table's one column does.
            foreach ($rows as $i => $row) {
                if ($i !== $at && in_array($ruleId, $row['rules'], true)) {
                    $rows[$i]['rules'] = array_values(array_diff($row['rules'], [$ruleId]));
                }
            }
            $rows[$at]['rules'] = $this->held(array_values(array_unique([...$rows[$at]['rules'], $ruleId])));
            $this->write($rows);
        });
    }

    /**
     * The ids the rule store still holds, in order: a rule deleted since it was attached is dropped. The store
     * is read once, whatever the list's length: a file store reads its whole file on every call, so asking it
     * rule by rule would read the file once per rule the data source owns.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function held(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $stored = array_flip(array_map('intval', array_column($this->rules->all(), 'id')));
        return array_values(array_filter($ids, static fn(int $id): bool => isset($stored[$id])));
    }

    /**
     * The index of the student's row, or null when they have none.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function at(array $rows, string $student): ?int
    {
        foreach ($rows as $i => $row) {
            if ($row['student_email'] === $student) {
                return $i;
            }
        }
        return null;
    }

    private static function requireStudent(string $student): void
    {
        $problem = PracticeData::studentProblem($student);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
    }

    /**
     * Runs $then on the rows as the file holds them ([] when there is none), under the lock.
     *
     * @template T
     * @param Closure(list<array<string, mixed>>): T $then
     * @return T
     */
    private function locked(bool $writes, Closure $then): mixed
    {
        $lock = FileLock::take($this->file . '.lock', $writes, 'The practice data source');
        try {
            return $then($this->read());
        } finally {
            FileLock::release($lock);
        }
    }

    /** @return list<array<string, mixed>> */
    private function read(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $text = file_get_contents($this->file);
        try {
            $store = json_decode((string) $text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("The practice data source is not JSON: {$this->file} ({$e->getMessage()})", 0, $e);
        }
        $rows = $store instanceof stdClass ? ($store->rows ?? null) : null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new RuntimeException("{$this->file} is not a practice data source store: expected {\"rows\": [...]}");
        }
        $read = [];
        $seen = [];
        foreach ($rows as $i => $row) {
            $where = "{$this->file}: row " . ($i + 1);
            if (!$row instanceof stdClass) {
                throw new RuntimeException("$where is not an object");
            }
            if (!is_int($row->id ?? null) || $row->id < 1 || isset($seen['id'][$row->id])) {
                throw new RuntimeException("$where has no id of its own");
            }
            $problem = PracticeData::problem($row->data ?? null);
            if ($problem !== null) {
                throw new RuntimeException("$where: $problem");
            }
            $rules = $row->rules ?? null;
            if (!is_array($rules) || array_filter($rules, static fn($id) => !is_int($id) || $id < 1) !== []) {
                throw new RuntimeException("$where: rules is not a list of rule ids");
            }
            foreach (['student_email', 'updated_by', 'updated_at', 'created_at'] as $column) {
                if (!is_string($row->$column ?? null)) {
                    throw new RuntimeException("$where: $column is not text");
                }
            }
            $problem = PracticeData::studentProblem($row->student_email);
            if ($problem !== null) {
                throw new RuntimeException("$where: $problem");
            }
            if (isset($seen['student'][$row->student_email])) {
                throw new RuntimeException("$where: its student has a data source already");
            }
            $seen['id'][$row->id] = true;
            $seen['student'][$row->student_email] = true;
            $read[] = ['id' => $row->id, 'student_email' => $row->student_email, 'data' => $row->data, 'rules' => $rules,
                'updated_by' => $row->updated_by, 'updated_at' => $row->updated_at, 'created_at' => $row->created_at];
        }
        return $read;
    }

    /** @param list<array<string, mixed>> $rows */
    private function write(array $rows): void
    {
        $text = Values::json(['about' => self::ABOUT, 'rows' => $rows],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
        $temp = $this->file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temp, $text) !== strlen($text) || !rename($temp, $this->file)) {
            @unlink($temp);
            throw new RuntimeException("The practice data source could not be written: {$this->file}");
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}
     */
    private static function shown(array $row): array
    {
        return ['id' => $row['id'], 'student_email' => $row['student_email'], 'data' => $row['data'], 'updated_by' => $row['updated_by'], 'updated_at' => $row['updated_at'], 'created_at' => $row['created_at']];
    }
}
