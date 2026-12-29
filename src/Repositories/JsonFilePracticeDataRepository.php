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
 * logictapcraft_practice_data table would hold, one per student.
 *
 *   {"about": "…", "rows": [{"id": 1, "student_email": "…", "data": {"order": {"total": 420}},
 *     "updated_by": "…", "updated_at": "2026-11-25 20:00:00", "created_at": "2026-11-25 20:00:00"}]}
 *
 * The file's folder must exist; the file is created by the first save. Every call takes a lock on a file
 * beside it (<file>.lock), shared to read and exclusive to write, and a save replaces the file whole (a
 * new file, renamed over the old), as JsonFileRuleRepository does. A file that is not a data source store
 * is refused, naming it.
 */
final class JsonFilePracticeDataRepository implements PracticeDataRepositoryInterface
{
    private const string ABOUT = 'The Practice Lane\'s data sources, as the logictapcraft_practice_data table holds them, one per student. Written by JsonFilePracticeDataRepository; change it through the Practice Lane, not by hand.';

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    /**
     * @param (Closure(): DateTimeImmutable)|null $clock "now", for updated_at and created_at (for tests)
     */
    public function __construct(private readonly string $file, ?Closure $clock = null)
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
        PracticeData::requireStudent($student);
        return $this->locked(false, function (array $rows) use ($student): ?array {
            $at = self::at($rows, $student);
            return $at === null ? null : self::shown($rows[$at]);
        });
    }

    public function save(stdClass $data, string $student): array
    {
        PracticeData::requireStudent($student);
        $problem = PracticeData::problem($data);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem);
        }
        return $this->locked(true, function (array $rows) use ($data, $student): array {
            $now = ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $at = self::at($rows, $student);
            if ($at === null) {
                $id = $rows === [] ? 1 : max(array_column($rows, 'id')) + 1;
                $rows[] = ['id' => $id, 'student_email' => $student, 'data' => $data, 'updated_by' => $student, 'updated_at' => $now, 'created_at' => $now];
                $at = array_key_last($rows);
            } else {
                $rows[$at] = ['data' => $data, 'updated_by' => $student, 'updated_at' => $now] + $rows[$at];
            }
            $this->write($rows);
            return self::shown($rows[$at]);
        });
    }

    public function delete(string $student): bool
    {
        PracticeData::requireStudent($student);
        return $this->locked(true, function (array $rows) use ($student): bool {
            $at = self::at($rows, $student);
            if ($at === null) {
                return false;
            }
            unset($rows[$at]);
            $this->write(array_values($rows));
            return true;
        });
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
            $read[] = ['id' => $row->id, 'student_email' => $row->student_email, 'data' => $row->data,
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
