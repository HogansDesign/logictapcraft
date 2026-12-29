<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Services\Values;
use Closure;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use RuntimeException;
use stdClass;

/**
 * The logictapcraft tables over PDO (MySQL 8.4): the shipped RuleRepositoryInterface. The host passes its
 * own connection. For another store, implement RuleRepositoryInterface yourself.
 *
 * Reads join the operator catalog with a LEFT JOIN, so a rule whose operator row is missing still shows
 * (with operator_name null) instead of silently disappearing. Every row is read by fromRow() and
 * written by toRow(), pure functions with no database, so every conversion is unit-tested:
 *
 * | Column                 | MySQL                | Read as                                   |
 * |------------------------|----------------------|-------------------------------------------|
 * | id, active            | int, tinyint         | int (a driver may hand back "12": read as 12) |
 * | sequence              | smallint unsigned    | int (a driver may hand back "3", or "3.000" from a DECIMAL column: read as 3) |
 * | target                 | varchar of JSON text | a list of paths                           |
 * | criteria               | varchar, or NULL     | the text as stored, or null: never decoded here |
 * | sub_rule, reaction     | JSON, or NULL        | a list of objects ({} stays an object), or null |
 * | the rest               | text, or NULL        | as stored                                 |
 *
 * Nothing is repaired or guessed. A column that isn't what its type says (text that is not JSON, a
 * JSON scalar where a list belongs, a non-numeric id) throws, naming the rule and the column, so a
 * broken row is never shown or saved with its sub-rules or reactions quietly lost. tapRules() alone hands
 * such a row on as stored: the engine refuses it, that rule alone, and names it.
 *
 * A write that numbers a set (save(), place(), delete()) first locks every tap's rules it touches, in one
 * order (lockSets()), and reads what it numbers with locking reads (FOR UPDATE), which see what is
 * committed whatever snapshot its transaction holds: two connections writing into one set take turns,
 * and the second numbers the set as the first left it, never from an older picture of it.
 *
 * Each rule's history (RuleHistoryInterface) is kept by the schema file's triggers in
 * logictapcraft_rule_history. A write sets @logictapcraft_change once for its whole call, so every step of it
 * (a rule parked past its set's end, the rest shifted and stamped) folds into one entry per rule, and calls
 * logictapcraft_history_settle() as it ends, which drops an entry the call left unchanged and trims each rule to
 * its origin and its last 50 revisions.
 *
 * As a practice store (StudentRulesInterface), forStudent() is this store with every statement held to that student's
 * rows (the student_email column) and every rule added given it. The store itself never names the column, so a rules
 * database built before it had one needs no change.
 */
final class RuleRepository implements StudentRulesInterface, RuleHistoryInterface
{
    /** The student whose rules this is (forStudent()); null for the whole store, which never names the student_email column. */
    private ?string $student = null;

    /** The change this connection is making, while a write runs (asOneChange()). */
    private ?string $change = null;

    private const array COLUMNS = ['active', 'type', 'area', 'sequence', 'target', 'operator_id', 'criteria',
        'sub_rule', 'on_fail', 'on_pass', 'reaction', 'pass', 'fail', 'warn', 'description', 'tags', 'updated_by'];

    /** The most rules stamp() records in one statement. */
    private const int STAMP_BATCH = 500;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $ruleTable = 'logictapcraft_rule',
        private readonly string $operatorTable = 'logictapcraft_operator',
        private readonly string $historyTable = 'logictapcraft_rule_history',
    ) {
        foreach ([$ruleTable, $operatorTable, $historyTable] as $name) {
            if (!preg_match('/^[A-Za-z0-9_]+$/D', $name)) {
                throw new InvalidArgumentException("Invalid table name: $name");
            }
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function forStudent(string $student): StudentRulesInterface
    {
        PracticeData::requireStudent($student);
        $theirs = clone $this;
        $theirs->student = $student;
        return $theirs;
    }

    public function clearStudent(string $student): int
    {
        PracticeData::requireStudent($student);
        return $this->inOneTransaction(function () use ($student): int {
            $clear = $this->pdo->prepare("DELETE FROM `{$this->ruleTable}` WHERE student_email = :student_email");
            $clear->execute(['student_email' => $student]);
            return $clear->rowCount();
        });
    }

    /** The condition that holds a statement to the student's rows, led by $lead; '' for the whole store. $of is the table's alias and dot. */
    private function mine(string $of = '', string $lead = ' AND'): string
    {
        return $this->student === null ? '' : "$lead {$of}student_email = :student_email";
    }

    /** @return array<string, string> what mine() binds, and the column an added rule is given; [] for the whole store */
    private function whose(): array
    {
        return $this->student === null ? [] : ['student_email' => $this->student];
    }

    public function all(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.*, o.name AS operator_name FROM `{$this->ruleTable}` g
             LEFT JOIN `{$this->operatorTable}` o ON o.id = g.operator_id{$this->mine('g.', ' WHERE')}
             ORDER BY g.type, g.area, g.sequence, g.id"
        );
        $stmt->execute($this->whose());

        return array_map(self::fromRow(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function tapRules(string $type, string $area): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.*, o.name AS operator_name FROM `{$this->ruleTable}` g
             LEFT JOIN `{$this->operatorTable}` o ON o.id = g.operator_id
             WHERE g.type = :type AND g.area = :area{$this->mine('g.')} AND g.active = 1
             ORDER BY g.sequence, g.id"
        );
        $stmt->execute(['type' => $type, 'area' => $area] + $this->whose());

        return array_map(self::forEngine(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * A row for an evaluation: as fromRow() reads it, or, one it refuses, as stored. Rule, in either port, refuses such a row
     * too, in its own words, so it drops out alone, named in engine_error, and the rest of its tap's rules still apply.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function forEngine(array $row): array
    {
        try {
            return self::fromRow($row);
        } catch (RuntimeException) {
            return $row;
        }
    }

    public function find(int $id): ?array
    {
        return $this->findRule($id, '');
    }

    public function history(int $ruleId): array
    {
        if ($this->student !== null && $this->find($ruleId) === null) {
            return [];   // another student's rule is one this store does not hold
        }
        $stmt = $this->pdo->prepare(
            "SELECT h.*, o.name AS operator_name FROM `{$this->historyTable}` h
             LEFT JOIN `{$this->operatorTable}` o ON o.id = h.operator_id
             WHERE h.rule_id = :id ORDER BY h.id"
        );
        $stmt->execute(['id' => $ruleId]);
        return array_map(static function (array $row): array {
            $entry = ['id' => self::int($row, 'id', (string) $row['rule_id']), 'kind' => (string) $row['kind']];
            $row['id'] = $row['rule_id'];
            return $entry + ['rule' => self::fromRow($row)];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** The rule as committed, its row locked until the transaction ends: what a write numbers by. */
    private function current(int $id): ?array
    {
        return $this->findRule($id, ' FOR UPDATE OF g');
    }

    private function findRule(int $id, string $lock): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.*, o.name AS operator_name FROM `{$this->ruleTable}` g
             LEFT JOIN `{$this->operatorTable}` o ON o.id = g.operator_id
             WHERE g.id = :id{$this->mine('g.')}$lock"
        );
        $stmt->execute(['id' => $id] + $this->whose());
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::fromRow($row);
    }

    public function save(array $rule, string $updatedBy): array
    {
        return $this->inOneTransaction(function () use ($rule, $updatedBy): array {
            $id = (int) ($rule['id'] ?? 0);
            $this->lockSets([[(string) $rule['type'], (string) $rule['area']]]);
            $previous = $id > 0 ? $this->current($id) : null;
            if ($id === 0 || $previous !== null) {
                Numbering::refuseSaveOutOfPlace($previous, (string) $rule['type'], (string) $rule['area'], (int) $rule['sequence'], $this->highest((string) $rule['type'], (string) $rule['area']));
            }
            return $this->write($rule, $updatedBy);
        });
    }

    /** The rule written as given, place() having put it where it goes: its sub-rules numbered, refused before any row is written. */
    private function write(array $rule, string $updatedBy): array
    {
        Numbering::refuseSubRuleGaps($rule['sub_rule'] ?? null, (int) $rule['sequence']);
        $operatorId = $this->operatorId((string) $rule['operator_name']);
        $values = self::toRow($rule, $operatorId, $updatedBy);

        $id = (int) ($rule['id'] ?? 0);
        if ($id > 0) {
            $set = implode(', ', array_map(static fn(string $c): string => "`$c` = :$c", self::COLUMNS));
            $stmt = $this->pdo->prepare("UPDATE `{$this->ruleTable}` SET $set, `updated_at` = CURRENT_TIMESTAMP WHERE id = :id{$this->mine()}");
            $stmt->execute($values + ['id' => $id] + $this->whose());
            if ($stmt->rowCount() === 0 && $this->current($id) === null) {
                throw new RuntimeException("Rule $id does not exist");
            }
        } else {
            $values += $this->whose();
            $columns = implode(', ', array_map(static fn(string $c): string => "`$c`", array_keys($values)));
            $params = implode(', ', array_map(static fn(string $c): string => ":$c", array_keys($values)));
            $this->pdo->prepare("INSERT INTO `{$this->ruleTable}` ($columns) VALUES ($params)")->execute($values);
            $id = (int) $this->pdo->lastInsertId();
        }

        return $this->current($id) ?? throw new RuntimeException("Rule $id was not saved");
    }

    public function delete(int $id, string $updatedBy, ?Closure $refuse = null): ?array
    {
        return $this->inOneTransaction(function () use ($id, $updatedBy, $refuse): ?array {
            $seen = $this->find($id);
            if ($seen !== null) {
                $this->lockSets([[(string) $seen['type'], (string) $seen['area']]]);
            }
            $rule = $this->current($id);
            if ($rule === null) {
                return null;
            }
            // Moved to another set since it was seen: that set locked too.
            $this->lockSets([[(string) $rule['type'], (string) $rule['area']]]);
            // Asked of the row as committed and now held (FOR UPDATE): a throw rolls the transaction back.
            if ($refuse !== null) {
                $refuse($rule);
            }
            $set = [[(string) $rule['type'], (string) $rule['area']]];
            $before = $this->sequences($set);
            $this->pdo->prepare("DELETE FROM `{$this->ruleTable}` WHERE id = :id")->execute(['id' => $id]);
            $this->closeUpWithout((string) $rule['type'], (string) $rule['area'], 0);
            return $this->stamp(self::moves($before, $this->sequences($set), $id), $updatedBy);
        });
    }

    public function sequenceTaken(string $type, string $area, int $sequence, ?int $exceptId = null): bool
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} AND sequence = :sequence AND id <> :except"
        );
        $stmt->execute(['type' => $type, 'area' => $area, 'sequence' => $sequence, 'except' => $exceptId ?? 0] + $this->whose());

        return (int) $stmt->fetchColumn() > 0;
    }

    public function place(array $rule, string $updatedBy, bool $makeRoom): array
    {
        $type = (string) $rule['type'];
        $area = (string) $rule['area'];
        $id = (int) ($rule['id'] ?? 0);

        return $this->inOneTransaction(function () use ($rule, $updatedBy, $makeRoom, $type, $area, $id): array {
            // The sets it touches, locked before anything is read: its own, and the one it leaves (as seen,
            // then as committed, should another connection have moved it meanwhile).
            $seen = $id > 0 ? $this->find($id) : null;
            $this->lockSets($seen === null ? [[$type, $area]] : [[$type, $area], [(string) $seen['type'], (string) $seen['area']]]);
            $previous = $id > 0 ? $this->current($id) : null;
            $sets = [[$type, $area]];
            if ($previous !== null && ($previous['type'] !== $type || $previous['area'] !== $area)) {
                $sets[] = [(string) $previous['type'], (string) $previous['area']];
                $this->lockSets($sets);
            }
            $before = $this->sequences($sets);
            $typed = (int) $rule['sequence'];
            if ($previous === null || count($sets) > 1) {
                Numbering::refuseFullSet($type, $area, $this->highest($type, $area));
            }
            $samePlace = $previous !== null && $previous['type'] === $type && $previous['area'] === $area && (int) $previous['sequence'] === $typed;
            if ($samePlace && max(array_column($before, 2)) === count($before)) {
                // Saved where it stands in a set numbered 1 … n: no rule moves, so its row alone is written.
                return ['rule' => $this->write(self::renamed($rule, $typed), $updatedBy), 'shifted' => [], 'placed' => null];
            }
            // Kept in its place: its rank among the rest as they stand (1, 3, 7: the rule at 3 is second).
            $rank = $samePlace ? $this->rankOf($type, $area, $id, $typed) : null;
            if ($previous !== null) {
                // Lifted out past the end of its set, itself included, so the rest can close up through its place.
                $park = $this->highest((string) $previous['type'], (string) $previous['area']) + 1;
                $this->pdo->prepare("UPDATE `{$this->ruleTable}` SET sequence = :park WHERE id = :id")->execute(['park' => $park, 'id' => $id]);
                if (count($sets) > 1) {
                    $this->closeUpWithout((string) $previous['type'], (string) $previous['area'], $id);
                }
            }
            $others = $this->closeUpWithout($type, $area, $id);
            [$to, $placed] = self::where($typed, $others, $makeRoom, $rank);
            $rule = self::renamed($rule, $to);
            $this->shift($type, $area, $to, +1, $id);
            $saved = $this->write($rule, $updatedBy);

            return ['rule' => $saved, 'shifted' => $this->stamp(self::moves($before, $this->sequences($sets), (int) $saved['id']), $updatedBy), 'placed' => $placed];
        });
    }

    /**
     * The order rules list in, as MySQL's ORDER BY type, area, sequence reads them: type and area byte by
     * byte (utf8mb4_0900_bin), never as numbers, so "10" comes before "9" and "1e1" is not "10" (PHP's <=>
     * compares number-like text as numbers); then the sequence. Both stores order by it.
     */
    public static function inSetOrder(string $typeA, string $areaA, int $sequenceA, string $typeB, string $areaB, int $sequenceB): int
    {
        return strcmp($typeA, $typeB) <=> 0 ?: (strcmp($areaA, $areaB) <=> 0 ?: $sequenceA <=> $sequenceB);
    }

    /**
     * Where place() puts a rule typed at $typed among $others rules (closed up to 1 … $others): kept at
     * $rank when it did not move; else, made room for, at the place typed; else at the end when the place
     * is taken. Past the end is the end. Returns [the sequence, why it is not the one typed: 'taken',
     * 'past_end' or null]. The in-memory test repository places by it too.
     *
     * @return array{int, ?string}
     */
    public static function where(int $typed, int $others, bool $makeRoom, ?int $rank): array
    {
        $end = $others + 1;
        return match (true) {
            $rank !== null => [$rank, null],
            $typed > $end => [$end, 'past_end'],
            $makeRoom || $typed === $end => [$typed, null],
            default => [$end, 'taken'],
        };
    }

    /**
     * The rule at sequence $to, its sub-rules renamed with it (5.1 under rule 7 is 7.1). Its sub-rules
     * may be arrays or objects (an editor body keeps {} as an object). The rule given is never changed: a
     * sub-rule object is cloned before it is renamed, since the caller may hold the same object elsewhere (an
     * in-memory store's copy kept for rollback, or its history).
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    public static function renamed(array $rule, int $to): array
    {
        $rule['sequence'] = $to;
        foreach (is_array($rule['sub_rule'] ?? null) ? $rule['sub_rule'] : [] as $i => $sub) {
            if ($sub instanceof stdClass && (is_int($sub->sequence ?? null) || is_float($sub->sequence ?? null))) {
                $rule['sub_rule'][$i] = $renamed = clone $sub;
                $renamed->sequence = Rule::underParent($sub->sequence, $to);
            } elseif (is_array($sub) && (is_int($sub['sequence'] ?? null) || is_float($sub['sequence'] ?? null))) {
                $rule['sub_rule'][$i]['sequence'] = Rule::underParent($sub['sequence'], $to);
            }
        }
        return $rule;
    }

    public function counts(): array
    {
        $rules = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->ruleTable}`{$this->mine('', ' WHERE')}");
        $rules->execute($this->whose());
        $active = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->ruleTable}` WHERE active = 1{$this->mine()}");
        $active->execute($this->whose());
        return ['rules' => (int) $rules->fetchColumn(), 'active' => (int) $active->fetchColumn()];
    }

    public function highestSequence(string $type, string $area): int
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(MAX(sequence), 0) FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()}");
        $stmt->execute(['type' => $type, 'area' => $area] + $this->whose());
        return (int) $stmt->fetchColumn();
    }

    /** The highest sequence in (type, area), every rule counted, read with a lock inside a write; 0 when there is none. */
    private function highest(string $type, string $area): int
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(MAX(sequence), 0) FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} FOR UPDATE");
        $stmt->execute(['type' => $type, 'area' => $area] + $this->whose());
        return (int) $stmt->fetchColumn();
    }

    /** The place of the rule at $sequence among the rest of (type, area): 1 + how many come before it. */
    private function rankOf(string $type, string $area, int $id, int $sequence): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} AND id <> :id AND sequence < :sequence FOR UPDATE");
        $stmt->execute(['type' => $type, 'area' => $area, 'id' => $id, 'sequence' => $sequence] + $this->whose());
        return (int) $stmt->fetchColumn() + 1;
    }

    /**
     * Numbers (type, area) 1 … n in its order, $exceptId left out, every rule moved recording who moved it
     * and when, its sub-rules renamed with it. In ascending order, each row only ever moving down, so no
     * two rows share a sequence on the way. Returns n.
     */
    private function closeUpWithout(string $type, string $area, int $exceptId): int
    {
        $select = $this->pdo->prepare("SELECT id, sequence, sub_rule FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} AND id <> :except ORDER BY sequence ASC FOR UPDATE");
        $select->execute(['type' => $type, 'area' => $area, 'except' => $exceptId] + $this->whose());
        $update = $this->pdo->prepare("UPDATE `{$this->ruleTable}` SET sequence = :to, sub_rule = :sub_rule WHERE id = :id");
        $n = 0;
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $n++;
            if ((int) $row['sequence'] !== $n) {
                $update->execute(['to' => $n, 'sub_rule' => self::subRulesUnder($row['sub_rule'], $n), 'id' => (int) $row['id']]);
            }
        }
        return $n;
    }

    /**
     * Moves every rule in (type, area) but $exceptId by one: up from $at on (+1), or down after $at
     * (-1), each recording who moved it and when, its sub-rules renamed with it (5.1 under 5 is 6.1
     * under 6). One row at a time, in the order that never puts two rows on one sequence on the way,
     * which the unique key refuses.
     */
    private function shift(string $type, string $area, int $at, int $by, int $exceptId): void
    {
        $select = $this->pdo->prepare($by > 0
            ? "SELECT id, sequence, sub_rule FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} AND sequence >= :at AND id <> :except ORDER BY sequence DESC FOR UPDATE"
            : "SELECT id, sequence, sub_rule FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} AND sequence > :at AND id <> :except ORDER BY sequence ASC FOR UPDATE");
        $select->execute(['type' => $type, 'area' => $area, 'at' => $at, 'except' => $exceptId] + $this->whose());
        $update = $this->pdo->prepare("UPDATE `{$this->ruleTable}` SET sequence = :to, sub_rule = :sub_rule WHERE id = :id");
        foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $to = (int) $row['sequence'] + $by;
            $update->execute(['to' => $to, 'sub_rule' => self::subRulesUnder($row['sub_rule'], $to), 'id' => (int) $row['id']]);
        }
    }

    /**
     * Records who moved each rule and when, for the rules whose place a call changed, and those alone:
     * a rule lifted out of its set and put back where it was (a save in place) was not moved. Returns
     * the moves as given. One statement for every STAMP_BATCH rules, never one per rule: a rule saved at the
     * top of a long set moves every rule below it.
     *
     * @param list<array{id: int, type: string, area: string, from: int, to: int}> $moves
     * @return list<array{id: int, type: string, area: string, from: int, to: int}>
     */
    private function stamp(array $moves, string $updatedBy): array
    {
        foreach (array_chunk(array_column($moves, 'id'), self::STAMP_BATCH) as $ids) {
            $params = ['by' => $updatedBy];
            foreach ($ids as $i => $id) {
                $params["id$i"] = $id;
            }
            $in = implode(', ', array_map(static fn(int $i): string => ":id$i", array_keys($ids)));
            $this->pdo->prepare("UPDATE `{$this->ruleTable}` SET `updated_by` = :by, `updated_at` = CURRENT_TIMESTAMP WHERE id IN ($in)")
                ->execute($params);
        }
        return $moves;
    }

    /**
     * Locks every rule of each set given, and (under REPEATABLE READ) the gaps between them, so no other
     * connection numbers, moves into or adds to the set until this transaction ends. The sets in one order,
     * type then area as the set order reads them, so two writes that lock the same sets wait, never deadlock.
     *
     * @param list<array{string, string}> $sets
     */
    private function lockSets(array $sets): void
    {
        usort($sets, static fn(array $a, array $b): int => self::inSetOrder($a[0], $a[1], 0, $b[0], $b[1], 0));
        $lock = $this->pdo->prepare("SELECT id FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} ORDER BY sequence FOR UPDATE");
        foreach (array_unique(array_map(static fn(array $s): string => json_encode($s, JSON_THROW_ON_ERROR), $sets)) as $set) {
            [$type, $area] = json_decode($set, true, 2, JSON_THROW_ON_ERROR);
            $lock->execute(['type' => $type, 'area' => $area] + $this->whose());
            $lock->fetchAll();
        }
    }

    /**
     * id => [type, area, sequence] for every rule in the sets given.
     *
     * @param list<array{string, string}> $sets
     * @return array<int, array{string, string, int}>
     */
    private function sequences(array $sets): array
    {
        $out = [];
        $stmt = $this->pdo->prepare("SELECT id, type, area, sequence FROM `{$this->ruleTable}` WHERE type = :type AND area = :area{$this->mine()} FOR UPDATE");
        foreach ($sets as [$type, $area]) {
            $stmt->execute(['type' => $type, 'area' => $area] + $this->whose());
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $out[(int) $row['id']] = [(string) $row['type'], (string) $row['area'], (int) $row['sequence']];
            }
        }
        return $out;
    }

    /**
     * Each rule but $exceptId whose sequence changed, in its new order.
     *
     * @param array<int, array{string, string, int}> $before
     * @param array<int, array{string, string, int}> $after
     * @return list<array{id: int, type: string, area: string, from: int, to: int}>
     */
    private static function moves(array $before, array $after, int $exceptId): array
    {
        $moves = [];
        foreach ($after as $id => [$type, $area, $to]) {
            if ($id !== $exceptId && isset($before[$id]) && $before[$id][2] !== $to) {
                $moves[] = ['id' => $id, 'type' => $type, 'area' => $area, 'from' => $before[$id][2], 'to' => $to];
            }
        }
        usort($moves, static fn(array $a, array $b): int => self::inSetOrder($a['type'], $a['area'], $a['to'], $b['type'], $b['area'], $b['to']));
        return $moves;
    }

    /**
     * MySQL's errors that mean another write reached the same rows at the same moment: a duplicate key (1062:
     * two writes took one place), a deadlock (1213) and a lock wait run out (1205). Each is raised by a statement,
     * and the transaction is rolled back, so nothing of the write is stored.
     */
    private const array CONFLICTS = [1062, 1213, 1205];

    /**
     * Runs $work in one transaction, or in the caller's when one is open already, as one change to the
     * history (asOneChange()). A conflict raised by $work in a transaction of its own is rolled back and thrown
     * as a WriteConflictException: nothing was stored, so the caller may try again. Anything else, a commit that
     * fails among it (its outcome unknown: the server may have stored it), is thrown as it came.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function inOneTransaction(callable $work): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $this->asOneChange($work);
        }
        $this->pdo->beginTransaction();
        try {
            $result = $this->asOneChange($work);
        } catch (\Throwable $e) {
            $this->abandon();
            if ($e instanceof PDOException && in_array((int) ($e->errorInfo[1] ?? 0), self::CONFLICTS, true)) {
                throw new WriteConflictException('Another write reached these Tap Rules at the same moment; nothing was stored.', 0, $e);
            }
            throw $e;
        }
        try {
            $this->pdo->commit();
        } catch (\Throwable $e) {
            // Its outcome unknown; whatever is still open is closed, and the commit's own error is what is thrown.
            $this->abandon();
            throw $e;
        }
        return $result;
    }

    /**
     * Rolls back what is still open, so the error that ended the work is the one thrown, never the rollback's. A deadlock
     * leaves nothing open: MySQL has rolled the whole transaction back itself, and PDO says so from the next statement on.
     */
    private function abandon(): void
    {
        if ($this->pdo->inTransaction()) {
            try {
                $this->pdo->rollBack();
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Runs $work as one change to the history: @logictapcraft_change set for its every statement, so the
     * triggers keep one entry per rule it touches, then logictapcraft_history_settle() for it. A call made inside
     * another joins the outer change. The variable is cleared after, so SQL run later on the same connection
     * is never taken for part of it.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function asOneChange(callable $work): mixed
    {
        if ($this->change !== null) {
            return $work();
        }
        $this->change = bin2hex(random_bytes(16));
        try {
            $this->pdo->prepare('SET @logictapcraft_change = :change')->execute(['change' => $this->change]);
            $result = $work();
            $this->pdo->prepare('CALL logictapcraft_history_settle(:change)')->execute(['change' => $this->change]);
            return $result;
        } finally {
            $this->change = null;
            $this->pdo->exec('SET @logictapcraft_change = NULL');
        }
    }

    public function operators(): array
    {
        return $this->pdo->query("SELECT name, type, description FROM `{$this->operatorTable}` ORDER BY id")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function operatorId(string $name): int
    {
        $stmt = $this->pdo->prepare("SELECT id FROM `{$this->operatorTable}` WHERE name = :name");
        $stmt->execute(['name' => $name]);
        $id = $stmt->fetchColumn();
        if ($id === false) {
            throw new InvalidArgumentException("Unknown operator: $name");
        }

        return (int) $id;
    }

    /**
     * A row as PDO returns it, with operator_name joined in, to the rule in editor form.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function fromRow(array $row): array
    {
        $id = self::int($row, 'id', '?');
        $target = self::json($row, 'target', $id);
        if (!is_array($target) || !array_is_list($target)) {
            throw self::broken($id, 'target', 'is not a JSON array');
        }

        return [
            'id' => $id,
            'active' => self::int($row, 'active', $id),
            'type' => $row['type'],
            'area' => $row['area'],
            'sequence' => self::sequence($row, $id),
            'target' => $target,
            'operator_name' => $row['operator_name'] ?? null,
            'criteria' => $row['criteria'] ?? null,
            'sub_rule' => self::list($row, 'sub_rule', $id),
            'on_fail' => $row['on_fail'],
            'on_pass' => $row['on_pass'],
            'reaction' => self::list($row, 'reaction', $id),
            'pass' => $row['pass'] ?? null,
            'fail' => $row['fail'] ?? null,
            'warn' => $row['warn'] ?? null,
            'description' => $row['description'] ?? null,
            'tags' => self::tags($row, $id),
            'updated_by' => $row['updated_by'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * A rule in editor form to the column values to write. Its target is a list of paths, written as
     * it is (anything else is refused, never made a list). The parent's criteria column is text: a
     * list or an object is written as its JSON (and read back as the same value), a number as its JSON
     * text ("5"); a boolean is refused, because "true" would come back as text, not true.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    public static function toRow(array $rule, int $operatorId, string $updatedBy): array
    {
        $active = $rule['active'] ?? null;
        $active = match (true) {
            $active === true, $active === 1, $active === '1' => 1,
            $active === false, $active === 0, $active === '0' => 0,
            default => throw new RuntimeException('Column active must be 1 or 0, given ' . self::show($active)),
        };
        $sequence = $rule['sequence'] ?? null;
        if (!is_int($sequence) && !(is_string($sequence) && preg_match('/^[0-9]+(\.0{1,3})?$/D', $sequence) === 1)) {
            throw new RuntimeException('Column sequence must be a whole number, given ' . self::show($sequence));
        }
        // Written as given, never made a list: text, an object or a lone path would be stored as something else.
        $target = $rule['target'] ?? null;
        if (!is_array($target) || !array_is_list($target) || $target === [] || array_filter($target, 'is_string') !== $target) {
            throw new RuntimeException('Column target must be a non-empty list of data paths, given ' . self::show($target));
        }
        // Left out, a rule has none; given, a list of text, written as it is (Rule::tagsProblem() holds each tag).
        $tags = array_key_exists('tags', $rule) ? $rule['tags'] : [];
        if (!is_array($tags) || !array_is_list($tags) || array_filter($tags, 'is_string') !== $tags) {
            throw new RuntimeException('Column tags must be a list of text, [] for none, given ' . self::show($tags));
        }
        $criteria = $rule['criteria'] ?? null;
        $criteria = match (true) {
            $criteria === null, $criteria === '' => null,
            is_string($criteria) => $criteria,
            is_bool($criteria) => throw new RuntimeException('Column criteria is text: write a boolean as the operator expects it, not ' . self::show($criteria)),
            default => self::encode($criteria),
        };

        return [
            'active' => $active,
            'type' => $rule['type'],
            'area' => $rule['area'],
            'sequence' => (int) $sequence,
            'target' => self::encode($target),
            'operator_id' => $operatorId,
            'criteria' => $criteria,
            'sub_rule' => self::jsonOrNull($rule['sub_rule'] ?? null),
            'on_fail' => $rule['on_fail'],
            'on_pass' => $rule['on_pass'],
            'reaction' => self::jsonOrNull($rule['reaction'] ?? null),
            'pass' => $rule['pass'] ?? null,
            'fail' => $rule['fail'] ?? null,
            'warn' => $rule['warn'] ?? null,
            'description' => ($rule['description'] ?? '') === '' ? null : $rule['description'],
            'tags' => self::encode($tags),
            'updated_by' => $updatedBy,
        ];
    }

    /** An int column: an int, or the digit text some drivers return. */
    private static function int(array $row, string $column, int|string $id): int
    {
        $v = $row[$column] ?? null;
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^-?[0-9]+$/D', $v) === 1) {
            return (int) $v;
        }
        throw self::broken($id, $column, 'is not a whole number: ' . self::show($v));
    }

    /** The sequence column, DECIMAL(6,3) holding a whole number: an int, or the text a driver returns ("3.000"). */
    private static function sequence(array $row, int|string $id): int
    {
        $v = $row['sequence'] ?? null;
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && preg_match('/^[0-9]+(\.0{1,3})?$/D', $v) === 1) {
            return (int) $v;
        }
        throw self::broken($id, 'sequence', 'is not a whole number: ' . self::show($v));
    }

    /**
     * The sub_rule column with each sub-rule renamed under its rule's new sequence: 5.1 under rule 7 is
     * 7.1 (Rule::underParent()). Objects stay objects ({} stays {}); a sub-rule without a number for its
     * sequence is left as it is, for Rule to refuse when the row is read.
     */
    private static function subRulesUnder(?string $json, int $parent): ?string
    {
        if ($json === null) {
            return null;
        }
        $subs = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        foreach (is_array($subs) ? $subs : [$subs] as $sub) {
            if ($sub instanceof stdClass && (is_int($sub->sequence ?? null) || is_float($sub->sequence ?? null))) {
                $sub->sequence = Rule::underParent($sub->sequence, $parent);
            }
        }
        return self::encode($subs);
    }

    /** A JSON column decoded as it is: objects as objects ({} stays {}), lists as lists; null as null. */
    private static function json(array $row, string $column, int|string $id): mixed
    {
        $text = $row[$column] ?? null;
        if ($text === null) {
            return null;
        }
        if (!is_string($text)) {
            throw self::broken($id, $column, 'is not JSON text: ' . self::show($text));
        }
        try {
            return json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::broken($id, $column, 'is not valid JSON: ' . self::show($text));
        }
    }

    /**
     * sub_rule or reaction: a list of objects, a single object (read as a list of one), or null. A JSON
     * scalar or a list holding anything but objects is broken.
     *
     * @return list<stdClass>|null
     */
    private static function list(array $row, string $column, int|string $id): ?array
    {
        $decoded = self::json($row, $column, $id);
        if ($decoded === null) {
            return null;
        }
        $list = $decoded instanceof stdClass ? [$decoded] : $decoded;
        if (!is_array($list) || !array_is_list($list)) {
            throw self::broken($id, $column, 'is not a JSON object or array: ' . self::show($row[$column]));
        }
        foreach ($list as $item) {
            if (!$item instanceof stdClass) {
                throw self::broken($id, $column, 'holds an item that is not an object: ' . self::show($item));
            }
        }
        return $list;
    }

    /** The tags column: a JSON array, [] for none; a row without the column has none. Each tag is Rule's to hold. */
    private static function tags(array $row, int|string $id): array
    {
        if (!array_key_exists('tags', $row)) {
            return [];
        }
        $tags = self::json($row, 'tags', $id);
        if (!is_array($tags) || !array_is_list($tags)) {
            throw self::broken($id, 'tags', 'is not a JSON array: ' . self::show($row['tags']));
        }
        return $tags;
    }

    private static function jsonOrNull(mixed $value): ?string
    {
        return $value === null || $value === [] ? null : self::encode($value);
    }

    /** How a JSON column is written: RuleValidator measures criteria by it, so what passes the check fits the column. */
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    private static function encode(mixed $value): string
    {
        return Values::json($value, JSON_THROW_ON_ERROR | self::JSON);
    }

    private static function broken(int|string $id, string $column, string $why): RuntimeException
    {
        return new RuntimeException("Rule $id: column $column $why");
    }

    private static function show(mixed $v): string
    {
        $json = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? get_debug_type($v) : (strlen($json) > 120 ? substr($json, 0, 117) . '...' : $json);
    }
}
