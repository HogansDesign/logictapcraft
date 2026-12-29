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
 * The rule store as one JSON file, for a host with no database: the rows the logictapcraft_rule table would hold,
 * in the same stored form, written and read by RuleRepository::toRow() and fromRow(), so a rule reads
 * the same from this file as from MySQL. The operator catalog is database/operators.json (the schema
 * file's catalog, row for row).
 *
 *   {"about": "…", "next_id": 8, "rows": [{"id": 1, "active": 1, "type": "FORM_LOAD", …, "operator_id": 11,
 *     "criteria": "[\"Solar Application\"]", "sub_rule": "[{…}]", …, "updated_at": "2026-11-22 18:00:00"}],
 *    "next_history_id": 12, "history": [{"history_id": 1, "kind": "origin", "id": 1, "active": 0, …}]}
 *
 * history holds each rule's history (RuleHistoryInterface, kept by ArrayRuleRepository): each entry a row in
 * the same stored form, the rule's id under id, the entry's own under history_id. A store written before it
 * had history reads as none: its rules' histories start with their next save.
 *
 * In a practice store a row also holds student_email, whose rule it is (StudentRulesInterface), as the table's column
 * does; a row without one is no student's.
 *
 * The file's folder must exist; the file is created by the first write. Every call takes a lock on a
 * file beside it (<file>.lock), shared to read and exclusive to write, reads the file whole (its history only
 * for a call that writes, or history(): every other read answers from the rules alone), and a call
 * that writes replaces it whole (a new file, renamed over the old one), so a reader never sees half a
 * write and a call that throws writes nothing. A file that is not a rule store, or a row that is not
 * what its column says, is refused, naming it: nothing is repaired.
 *
 * Decoding the file is most of a call's cost, so the store keeps what it last read or wrote, keyed by the
 * hash of the file's bytes (xxh128): a call still reads the file under its lock, and decodes it only when
 * its bytes are not those kept, because another store, process or hand changed it. Many saves in a row
 * (filling a set) decode the file once. What a call hands out is its own copy: a caller that changes a rule
 * it was given changes nothing kept.
 */
final class JsonFileRuleRepository extends ArrayRuleRepository
{
    private const string ABOUT = 'A LogicTapcraft rule store: one row per rule, as the logictapcraft_rule table holds it. Written by JsonFileRuleRepository; change it through the repository (Rule Manager), not by hand.';

    /** @var array<string, array{id: int, name: string, type: string, description: ?string}> name => operator */
    private readonly array $operators;

    /** @var array<int, string> operator id => name */
    private readonly array $operatorNames;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $clock;

    private int $nextId = 1;

    /** @var resource|null the lock, while a call runs */
    private $lock = null;

    /**
     * What the file held when this store last read or wrote it, keyed by the hash of its bytes: the rules
     * as open() reads them, and the history, null when that read left it unread; and, once it wrote, each
     * rule's and history entry's row as written (rule id, history id => [the rule as kept, its row]), for the
     * next write to reuse for what it leaves unchanged.
     *
     * @var array{hash: string, rules: array<int, array<string, mixed>>, students: array<int, string>, nextId: int, history: ?array<int, list<array{id: int, kind: 'origin'|'revision', rule: array<string, mixed>}>>, nextHistoryId: int, rows: array<int, array{0: array<string, mixed>, 1: array<string, mixed>}>, historyRows: array<int, array{0: array<string, mixed>, 1: array<string, mixed>}>}|null
     */
    private ?array $kept = null;

    /**
     * @param string                          $file      the store; its folder must exist
     * @param string|null                     $catalog   the operator catalog (default: the package's database/operators.json)
     * @param (Closure(): DateTimeImmutable)|null $clock "now", for updated_at and created_at (for tests)
     */
    public function __construct(
        private readonly string $file,
        ?string $catalog = null,
        ?Closure $clock = null,
    ) {
        if ($file === '' || !is_dir(dirname($file))) {
            throw new InvalidArgumentException("The rule store's folder does not exist: " . dirname($file));
        }
        if (is_dir($file)) {
            throw new InvalidArgumentException("The rule store is a folder, not a file: $file");
        }
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));

        $catalog ??= __DIR__ . '/../../database/operators.json';
        $operators = [];
        $names = [];
        $list = self::decode($catalog, 'operator catalog')['operators'] ?? null;
        if (!is_array($list) || $list === [] || !array_is_list($list)) {
            throw new RuntimeException("The operator catalog holds no operators: $catalog");
        }
        foreach ($list as $op) {
            if (!is_array($op) || !is_int($op['id'] ?? null) || !is_string($op['name'] ?? null) || !is_string($op['type'] ?? null)) {
                throw new RuntimeException("The operator catalog $catalog has an operator without an id, a name and a type");
            }
            $operators[$op['name']] = ['id' => $op['id'], 'name' => $op['name'], 'type' => $op['type'], 'description' => $op['description'] ?? null];
            $names[$op['id']] = $op['name'];
        }
        $this->operators = $operators;
        $this->operatorNames = $names;
    }

    public function operators(): array
    {
        $list = array_map(static fn(array $op): array => ['name' => $op['name'], 'type' => $op['type'], 'description' => $op['description']], array_values($this->operators));
        usort($list, fn(array $a, array $b): int => $this->operators[$a['name']]['id'] <=> $this->operators[$b['name']]['id']);
        return $list;
    }

    protected function knowsOperator(string $name): bool
    {
        return isset($this->operators[$name]);
    }

    protected function newId(): int
    {
        return $this->nextId++;
    }

    /** As MySQL keeps it: written by toRow(), read back by fromRow(), with when it was made and changed. */
    protected function stored(array $rule, int $id, string $updatedBy): array
    {
        $now = $this->now();
        $row = ['id' => $id] + RuleRepository::toRow($rule, $this->operators[$rule['operator_name']]['id'], $updatedBy)
            + ['updated_at' => $now, 'created_at' => $this->rules[$id]['created_at'] ?? $now];
        return $this->read($row);
    }

    protected function touched(array $rule, string $updatedBy): array
    {
        $rule['updated_by'] = $updatedBy;
        $rule['updated_at'] = $this->now();
        return $rule;
    }

    protected function open(bool $writes): void
    {
        $this->lock = FileLock::take($this->file . '.lock', $writes, 'The rule store');
        $this->rules = [];
        $this->students = [];
        $this->nextId = 1;
        $this->history = [];
        $this->nextHistoryId = 1;
        if (!is_file($this->file)) {
            return;
        }
        $text = self::text($this->file, 'rule store');
        $hash = hash('xxh128', $text);
        if ($this->kept !== null && $this->kept['hash'] === $hash && ($this->kept['history'] !== null || !$this->readsHistory)) {
            $this->rules = self::detached($this->kept['rules']);
            $this->students = $this->kept['students'];
            $this->nextId = $this->kept['nextId'];
            $this->history = $this->readsHistory ? self::detached($this->kept['history'] ?? []) : [];
            $this->nextHistoryId = $this->kept['nextHistoryId'];
            return;
        }
        $store = self::decodeText($text, $this->file, 'rule store');
        $rows = $store['rows'] ?? null;
        $next = $store['next_id'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || !is_int($next) || $next < 1) {
            throw new RuntimeException("{$this->file} is not a rule store: expected {\"next_id\": a whole number, \"rows\": [...]}");
        }
        foreach ($rows as $i => $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || $row['id'] < 1) {
                throw new RuntimeException("{$this->file} row $i has no id");
            }
            if (isset($this->rules[$row['id']])) {
                throw new RuntimeException("{$this->file} holds rule {$row['id']} twice");
            }
            if ($row['id'] >= $next) {
                throw new RuntimeException("{$this->file} holds rule {$row['id']}, which next_id ($next) has not given out yet");
            }
            $this->rules[$row['id']] = $this->read($row);
            if (array_key_exists('student_email', $row)) {
                $problem = is_string($row['student_email']) ? PracticeData::studentProblem($row['student_email']) : 'student_email is not text';
                if ($problem !== null) {
                    throw new RuntimeException("{$this->file} rule {$row['id']}: $problem");
                }
                $this->students[$row['id']] = $row['student_email'];
            }
        }
        $this->nextId = $next;
        if ($this->readsHistory) {
            $this->readHistory($store);
        }
        $this->kept = ['hash' => $hash, 'rules' => $this->rules, 'students' => $this->students, 'nextId' => $this->nextId,
            'history' => $this->readsHistory ? $this->history : null, 'nextHistoryId' => $this->nextHistoryId, 'rows' => [], 'historyRows' => []];
        $this->rules = self::detached($this->rules);
        $this->history = self::detached($this->history);
    }

    /**
     * A value with every object in it copied (a rule's sub-rules are objects, as an editor body keeps {}), so
     * what a call hands out, and a caller changes, is never what the store keeps. Arrays are copied by PHP.
     */
    private static function detached(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = clone $value;
            foreach (get_object_vars($value) as $key => $inner) {
                if (is_array($inner) || is_object($inner)) {
                    $value->$key = self::detached($inner);
                }
            }
        } elseif (is_array($value)) {
            foreach ($value as $key => $inner) {
                if (is_array($inner) || is_object($inner)) {
                    $value[$key] = self::detached($inner);
                }
            }
        }
        return $value;
    }

    /** @param array<string, mixed> $store the file, decoded */
    private function readHistory(array $store): void
    {
        if (!array_key_exists('history', $store)) {
            return;
        }
        $entries = $store['history'];
        $next = $store['next_history_id'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || !is_int($next) || $next < 1) {
            throw new RuntimeException("{$this->file} has a history that is not one: expected {\"next_history_id\": a whole number, \"history\": [...]}");
        }
        foreach ($entries as $i => $entry) {
            $at = "{$this->file} history entry $i";
            if (!is_array($entry) || !is_int($entry['history_id'] ?? null) || $entry['history_id'] < 1 || $entry['history_id'] >= $next) {
                throw new RuntimeException("$at has no history_id below next_history_id ($next)");
            }
            if (!in_array($entry['kind'] ?? null, ['origin', 'revision'], true)) {
                throw new RuntimeException("$at is of no kind: " . json_encode($entry['kind'] ?? null) . ' (origin or revision)');
            }
            if (!is_int($entry['id'] ?? null) || !isset($this->rules[$entry['id']])) {
                throw new RuntimeException("$at is of rule " . json_encode($entry['id'] ?? null) . ', which the store does not hold');
            }
            $historyId = $entry['history_id'];
            $kind = $entry['kind'];
            unset($entry['history_id'], $entry['kind']);
            $this->history[$entry['id']][] = ['id' => $historyId, 'kind' => $kind, 'rule' => $this->read($entry)];
        }
        $this->nextHistoryId = $next;
    }

    protected function persist(): void
    {
        ksort($this->rules);
        // What the next call reads: each rule as open() reads its row back, so a call answers alike whether it
        // decodes the file or uses what is kept. A rule this call left as it was keeps the row last written.
        $wrote = $this->kept['rows'] ?? [];
        $rows = [];
        $keptRules = [];
        $keptRows = [];
        foreach ($this->rules as $id => $rule) {
            [$keptRules[$id], $row] = $keptRows[$id] = $this->kept($rule, $wrote[$id] ?? null);
            $rows[] = $row + (isset($this->students[$id]) ? ['student_email' => $this->students[$id]] : []);
        }
        $wroteHistory = $this->kept['historyRows'] ?? [];
        $entries = [];
        foreach ($this->history as $id => $ofRule) {
            foreach ($ofRule as $entry) {
                $entries[$entry['id']] = $entry;
            }
        }
        ksort($entries);
        $history = [];
        $keptHistory = [];
        $keptHistoryRows = [];
        foreach ($entries as $historyId => $entry) {
            [$rule, $row] = $keptHistoryRows[$historyId] = $this->kept($entry['rule'], $wroteHistory[$historyId] ?? null);
            $history[] = ['history_id' => $historyId, 'kind' => $entry['kind']] + $row;
            $keptHistory[$rule['id']][] = ['id' => $historyId, 'kind' => $entry['kind'], 'rule' => $rule];
        }
        $nextId = max($this->nextId, $this->highestId() + 1);
        $text = Values::json(['about' => self::ABOUT, 'next_id' => $nextId, 'rows' => $rows,
            'next_history_id' => $this->nextHistoryId, 'history' => $history],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
        $temp = $this->file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temp, $text) !== strlen($text) || !rename($temp, $this->file)) {
            @unlink($temp);
            throw new RuntimeException("The rule store could not be written: {$this->file}");
        }
        $this->kept = ['hash' => hash('xxh128', $text), 'rules' => $keptRules, 'students' => $this->students, 'nextId' => $nextId,
            'history' => $keptHistory, 'nextHistoryId' => $this->nextHistoryId, 'rows' => $keptRows, 'historyRows' => $keptHistoryRows];
    }

    /**
     * A rule as the next call reads it, and its row: the row last written when the rule is that very one,
     * else written now and read back. The same rule by value, every type kept (1 is not 1.0, [] is not {}): a rule
     * holding objects (sub-rules, reactions) holds clones of the ones kept, which === compares by identity.
     *
     * @param array<string, mixed>                                   $rule
     * @param array{0: array<string, mixed>, 1: array<string, mixed>}|null $wrote the rule as kept, and its row
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function kept(array $rule, ?array $wrote): array
    {
        $flags = JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        if ($wrote !== null && ($wrote[0] === $rule || json_encode($wrote[0], $flags) === json_encode($rule, $flags))) {
            return $wrote;
        }
        $row = $this->row($rule);
        return [$this->read($row), $row];
    }

    /**
     * A rule in its stored form, as the file keeps it.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function row(array $rule): array
    {
        $id = $rule['id'];
        $operator = $this->operators[$rule['operator_name'] ?? ''] ?? throw new RuntimeException("Rule $id names an operator the catalog does not hold: " . json_encode($rule['operator_name'] ?? null));
        return ['id' => $id] + RuleRepository::toRow($rule, $operator['id'], (string) $rule['updated_by'])
            + ['updated_at' => $rule['updated_at'], 'created_at' => $rule['created_at']];
    }

    protected function close(): void
    {
        if ($this->lock !== null) {
            FileLock::release($this->lock);
            $this->lock = null;
        }
    }

    /**
     * A row as kept, its operator named from the catalog by its id (a missing one reads as null, as
     * MySQL's LEFT JOIN does), read by RuleRepository::fromRow().
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function read(array $row): array
    {
        $operatorId = $row['operator_id'] ?? null;
        unset($row['operator_id']);
        return RuleRepository::fromRow($row + ['operator_name' => is_int($operatorId) ? ($this->operatorNames[$operatorId] ?? null) : null]);
    }

    private function now(): string
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array<string, mixed> */
    private static function decode(string $file, string $what): array
    {
        return self::decodeText(self::text($file, $what), $file, $what);
    }

    private static function text(string $file, string $what): string
    {
        $text = is_file($file) ? file_get_contents($file) : false;
        if ($text === false) {
            throw new RuntimeException("The $what could not be read: $file");
        }
        return $text;
    }

    /** @return array<string, mixed> */
    private static function decodeText(string $text, string $file, string $what): array
    {
        try {
            $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("The $what is not JSON: $file ({$e->getMessage()})", 0, $e);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException("The $what is not a JSON object: $file");
        }
        return $data;
    }
}
