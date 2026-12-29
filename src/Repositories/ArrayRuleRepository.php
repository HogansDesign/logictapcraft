<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * A RuleRepositoryInterface over rules held in a PHP array, id => rule in editor form, with the same
 * placement rules RuleRepository keeps in MySQL: a (type, area, sequence) used once (the store's unique
 * key, refused one row at a time as MySQL would), place() and delete() numbering a set 1 … n, a moved
 * rule's sub-rules renamed with it (5.1 under 5 is 6.1 under 6).
 *
 * Every call runs as one unit: open() first (a store reads its rules), then the work, then persist()
 * when the call writes and nothing threw, then close(). A store that reads its rules in open() is left as
 * it was by a call that throws, as MySQL's transaction leaves it: a failed place() keeps nothing. A call
 * made inside another (place() saving its rule) joins the outer unit.
 *
 * Each rule's history (RuleHistoryInterface) is kept as MySQL's triggers keep it: as a call that writes ends,
 * every rule it added gets its origin, every rule it changed (who and when aside) one revision, the rule as
 * the call left it, and every rule it deleted loses its history; each is trimmed to its origin and its last
 * MOST_REVISIONS revisions.
 *
 * As a practice store (StudentRulesInterface) it keeps whose each rule is beside the rules ($students). A call made for
 * one student (within()) sets every other rule aside while it runs, so all of the above holds of that student's
 * rules alone, and puts them back before anything is kept.
 *
 * JsonFileRuleRepository keeps the rules in a file; a subclass of your own may keep them in memory.
 */
abstract class ArrayRuleRepository implements StudentRulesInterface, RuleHistoryInterface
{
    /** @var array<int, array<string, mixed>> id => the rule, in editor form */
    protected array $rules = [];

    /** @var array<int, list<array{id: int, kind: 'origin'|'revision', rule: array<string, mixed>}>> rule id => its history, oldest first */
    protected array $history = [];

    /** @var array<int, string> rule id => the student whose rule it is, in a practice store; a rule of no student has no entry */
    protected array $students = [];

    /** The student the call is for (within()); null for every rule. */
    private ?string $student = null;

    /** @var array<int, array<string, mixed>> the rules set aside while a call for one student runs */
    private array $aside = [];

    /** The id the next history entry is given. */
    protected int $nextHistoryId = 1;

    /**
     * Whether the call open() reads for needs the history: one that writes, or history(). A store may leave
     * $history unread when it is false (every other read answers from the rules alone).
     */
    protected bool $readsHistory = true;

    /** What a history entry compares: the rule, who changed it and when aside. */
    private const array NOT_THE_RULE = ['id' => 0, 'updated_by' => 0, 'updated_at' => 0, 'created_at' => 0];

    private int $depth = 0;

    /** Reads the rules into $this->rules; $writes when the call will change them. */
    protected function open(bool $writes): void
    {
    }

    /** Keeps $this->rules, after a call that changed them. */
    protected function persist(): void
    {
    }

    /** Ends the call, whether it succeeded or not. */
    protected function close(): void
    {
    }

    /** Whether the store knows the operator by that name. */
    abstract protected function knowsOperator(string $name): bool;

    /** The id for a rule saved without one. */
    abstract protected function newId(): int;

    /**
     * The rule as the store keeps it, once saved by $updatedBy under $id: what find() returns for it.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    protected function stored(array $rule, int $id, string $updatedBy): array
    {
        $kept = ['id' => $id] + $rule;
        // A rule saved without tags has none, as the MySQL store's column default reads it.
        $kept['tags'] = array_key_exists('tags', $rule) ? $rule['tags'] : [];
        $kept['updated_by'] = $updatedBy;
        return $kept;
    }

    /**
     * A rule another call moved, as kept: who moved it.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    protected function touched(array $rule, string $updatedBy): array
    {
        $rule['updated_by'] = $updatedBy;
        return $rule;
    }

    /**
     * Runs $work as one unit of the store.
     *
     * @template T
     * @param callable(): T $work
     * @param bool $history whether a call that only reads reads the history (history())
     * @return T
     */
    protected function unit(bool $writes, callable $work, bool $history = false): mixed
    {
        if ($this->depth > 0) {
            return $work();
        }
        $this->depth++;
        try {
            $this->readsHistory = $writes || $history;
            $this->open($writes);
            // All at once, or none: a write refused part-way leaves the rules as they were.
            $before = $this->rules;
            if ($this->student !== null) {
                $this->aside = array_filter($before, fn(int $id): bool => ($this->students[$id] ?? null) !== $this->student, ARRAY_FILTER_USE_KEY);
                $this->rules = array_diff_key($before, $this->aside);
            }
            try {
                $result = $work();
            } catch (\Throwable $e) {
                $this->rules = $before;
                throw $e;
            } finally {
                $aside = $this->aside;
                $this->aside = [];
            }
            if ($this->student !== null) {
                $this->students += array_fill_keys(array_keys(array_diff_key($this->rules, $before)), $this->student);
                $this->rules += $aside;
            }
            if ($writes) {
                $this->students = array_intersect_key($this->students, $this->rules);
                $this->keepHistory($before);
                $this->persist();
            }
            return $result;
        } finally {
            $this->close();
            $this->depth--;
        }
    }

    public function forStudent(string $student): StudentRulesInterface
    {
        PracticeData::requireStudent($student);
        return new StudentRules($this, $student);
    }

    public function clearStudent(string $student): int
    {
        PracticeData::requireStudent($student);
        return $this->within($student, fn(): int => $this->unit(true, function (): int {
            $held = count($this->rules);
            $this->rules = [];
            return $held;
        }));
    }

    /**
     * Runs $work, calls of this store, on one student's rules alone (StudentRules).
     *
     * @internal
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function within(string $student, callable $work): mixed
    {
        $outer = $this->student;
        $this->student = $student;
        try {
            return $work();
        } finally {
            $this->student = $outer;
        }
    }

    public function all(): array
    {
        return $this->unit(false, function (): array {
            $rules = array_values($this->rules);
            usort($rules, static fn(array $a, array $b): int => RuleRepository::inSetOrder((string) $a['type'], (string) $a['area'], (int) $a['sequence'], (string) $b['type'], (string) $b['area'], (int) $b['sequence'])
                ?: ($a['id'] ?? 0) <=> ($b['id'] ?? 0));
            return $rules;
        });
    }

    public function tapRules(string $type, string $area): array
    {
        return $this->unit(false, function () use ($type, $area): array {
            $set = array_values(array_filter($this->rules, static fn(array $r): bool =>
                $r['type'] === $type && $r['area'] === $area && (int) $r['active'] === 1));
            usort($set, static fn(array $a, array $b): int => $a['sequence'] <=> $b['sequence']);
            return $set;
        });
    }

    public function counts(): array
    {
        return $this->unit(false, fn(): array => ['rules' => count($this->rules),
            'active' => count(array_filter($this->rules, static fn(array $r): bool => (int) $r['active'] === 1))]);
    }

    public function highestSequence(string $type, string $area): int
    {
        return $this->unit(false, fn(): int => $this->highest($type, $area));
    }

    public function find(int $id): ?array
    {
        return $this->unit(false, fn(): ?array => $this->rules[$id] ?? null);
    }

    public function history(int $ruleId): array
    {
        return $this->unit(false, fn(): array => isset($this->rules[$ruleId]) ? ($this->history[$ruleId] ?? []) : [], true);
    }

    /**
     * The history of one call that wrote: each rule added, its origin; each rule changed, a revision; each rule
     * deleted, its history gone; each trimmed to its origin and its last MOST_REVISIONS revisions.
     *
     * @param array<int, array<string, mixed>> $before the rules as the call found them
     */
    private function keepHistory(array $before): void
    {
        foreach (array_diff_key($this->history, $this->rules) as $id => $gone) {
            unset($this->history[$id]);
        }
        foreach ($this->rules as $id => $rule) {
            $was = $before[$id] ?? null;
            if ($was !== null && self::sameRule($was, $rule)) {
                continue;
            }
            $this->history[$id] ??= [];
            $this->history[$id][] = ['id' => $this->nextHistoryId++, 'kind' => $was === null ? 'origin' : 'revision', 'rule' => $rule];
            $origin = array_values(array_filter($this->history[$id], static fn(array $e): bool => $e['kind'] === 'origin'));
            $revisions = array_values(array_filter($this->history[$id], static fn(array $e): bool => $e['kind'] === 'revision'));
            $this->history[$id] = [...$origin, ...array_slice($revisions, -self::MOST_REVISIONS)];
        }
    }

    public function save(array $rule, string $updatedBy): array
    {
        return $this->unit(true, function () use ($rule, $updatedBy): array {
            $id = (int) ($rule['id'] ?? 0);
            $previous = $id > 0 ? ($this->rules[$id] ?? null) : null;
            if ($id === 0 || $previous !== null) {
                Numbering::refuseSaveOutOfPlace($previous, (string) $rule['type'], (string) $rule['area'], (int) $rule['sequence'], $this->highest((string) $rule['type'], (string) $rule['area']));
            }
            return $this->write($rule, $updatedBy);
        });
    }

    /** The rule written as given, place() having put it where it goes: its operator known, its sub-rules numbered. */
    private function write(array $rule, string $updatedBy): array
    {
        return $this->unit(true, function () use ($rule, $updatedBy): array {
            Numbering::refuseSubRuleGaps($rule['sub_rule'] ?? null, (int) $rule['sequence']);
            $operator = $rule['operator_name'] ?? null;
            if (!is_string($operator) || !$this->knowsOperator($operator)) {
                throw new InvalidArgumentException('Unknown operator: ' . (is_string($operator) ? $operator : json_encode($operator)));
            }
            $id = (int) ($rule['id'] ?? 0);
            if ($id > 0 && !isset($this->rules[$id])) {
                throw new RuntimeException("Rule $id does not exist");
            }
            $id = $id > 0 ? $id : $this->newId();
            $this->refuseTaken((string) $rule['type'], (string) $rule['area'], (int) $rule['sequence'], $id);
            $this->rules[$id] = $this->stored($rule, $id, $updatedBy);

            return $this->rules[$id];
        });
    }

    public function delete(int $id, string $updatedBy, ?Closure $refuse = null): ?array
    {
        return $this->unit(true, function () use ($id, $updatedBy, $refuse): ?array {
            $rule = $this->rules[$id] ?? null;
            if ($rule === null) {
                return null;
            }
            // Asked under the unit's lock, of the rule as it is now: a throw leaves the rules as they were.
            if ($refuse !== null) {
                $refuse($rule);
            }
            $before = $this->sequences();
            unset($this->rules[$id]);
            $this->closeUpWithout((string) $rule['type'], (string) $rule['area'], 0);
            return $this->stamp($this->moves($before, $id), $updatedBy);
        });
    }

    /**
     * Whether two versions of a rule are the same rule, who changed it and when aside: compared by value as JSON,
     * every type kept (1 is not "1", 1.0 is not 1), so a sub-rule read back as a new object is the same sub-rule.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function sameRule(array $a, array $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $flags = JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        return json_encode(array_diff_key($a, self::NOT_THE_RULE), $flags) === json_encode(array_diff_key($b, self::NOT_THE_RULE), $flags);
    }

    public function sequenceTaken(string $type, string $area, int $sequence, ?int $exceptId = null): bool
    {
        return $this->unit(false, function () use ($type, $area, $sequence, $exceptId): bool {
            foreach ($this->rules as $id => $r) {
                if ($id !== $exceptId && $r['type'] === $type && $r['area'] === $area && (int) $r['sequence'] === $sequence) {
                    return true;
                }
            }
            return false;
        });
    }

    public function place(array $rule, string $updatedBy, bool $makeRoom): array
    {
        return $this->unit(true, function () use ($rule, $updatedBy, $makeRoom): array {
            $before = $this->sequences();
            $id = (int) ($rule['id'] ?? 0);
            $previous = $id > 0 ? ($this->rules[$id] ?? null) : null;
            $typed = (int) $rule['sequence'];
            $sameSet = $previous !== null && $previous['type'] === $rule['type'] && $previous['area'] === $rule['area'];
            if (!$sameSet) {
                Numbering::refuseFullSet((string) $rule['type'], (string) $rule['area'], $this->highest((string) $rule['type'], (string) $rule['area']));
            }
            // As RuleRepository::place(): kept in its place by its rank among the rest as they stand.
            $rank = $sameSet && (int) $previous['sequence'] === $typed
                ? 1 + count(array_filter($this->rules, static fn(array $r, int $k): bool => $k !== $id && $r['type'] === $rule['type'] && $r['area'] === $rule['area'] && (int) $r['sequence'] < $typed, ARRAY_FILTER_USE_BOTH))
                : null;
            if ($previous !== null) {
                $park = $this->highest((string) $previous['type'], (string) $previous['area']) + 1;
                $this->refuseTaken((string) $previous['type'], (string) $previous['area'], $park, $id);
                $this->rules[$id]['sequence'] = $park;
                if (!$sameSet) {
                    $this->closeUpWithout((string) $previous['type'], (string) $previous['area'], $id);
                }
            }
            $others = $this->closeUpWithout((string) $rule['type'], (string) $rule['area'], $id);
            [$to, $placed] = RuleRepository::where($typed, $others, $makeRoom, $rank);
            $rule = RuleRepository::renamed($rule, $to);
            $this->shift((string) $rule['type'], (string) $rule['area'], $to, +1, $id);
            $saved = $this->write($rule, $updatedBy);

            return ['rule' => $saved, 'shifted' => $this->stamp($this->moves($before, (int) $saved['id']), $updatedBy), 'placed' => $placed];
        });
    }

    /** The highest id in the store, every student's rules counted; 0 when there is none. */
    protected function highestId(): int
    {
        return max([0, ...array_keys($this->rules), ...array_keys($this->aside)]);
    }

    private function highest(string $type, string $area): int
    {
        $mine = array_filter($this->rules, static fn(array $r): bool => $r['type'] === $type && $r['area'] === $area);
        return (int) max([0, ...array_map(static fn(array $r): int => (int) $r['sequence'], $mine)]);
    }

    /** As RuleRepository: (type, area) numbered 1 … n in its order, $exceptId left out, one row at a time. */
    private function closeUpWithout(string $type, string $area, int $exceptId): int
    {
        $ids = array_keys(array_filter($this->rules, static fn(array $r, int $k): bool => $k !== $exceptId && $r['type'] === $type && $r['area'] === $area, ARRAY_FILTER_USE_BOTH));
        usort($ids, fn(int $a, int $b): int => (int) $this->rules[$a]['sequence'] <=> (int) $this->rules[$b]['sequence']);
        foreach ($ids as $n => $k) {
            if ((int) $this->rules[$k]['sequence'] !== $n + 1) {
                $this->refuseTaken($type, $area, $n + 1, $k);
                $this->rules[$k] = RuleRepository::renamed($this->rules[$k], $n + 1);
            }
        }
        return count($ids);
    }

    /** As RuleRepository's UPDATE … ORDER BY: one row at a time, each refused if it lands on a taken sequence. */
    private function shift(string $type, string $area, int $at, int $by, int $exceptId): void
    {
        $ids = array_keys(array_filter($this->rules, static function (array $r, int $id) use ($type, $area, $at, $by, $exceptId): bool {
            $s = (int) $r['sequence'];
            return $id !== $exceptId && $r['type'] === $type && $r['area'] === $area && ($by > 0 ? $s >= $at : $s > $at);
        }, ARRAY_FILTER_USE_BOTH));
        usort($ids, fn(int $a, int $b): int => $by * ((int) $this->rules[$b]['sequence'] <=> (int) $this->rules[$a]['sequence']));
        foreach ($ids as $id) {
            $to = (int) $this->rules[$id]['sequence'] + $by;
            $this->refuseTaken($type, $area, $to, $id);
            // Its sub-rules renamed with it: 5.1 under 5 is 6.1 under 6.
            $this->rules[$id] = RuleRepository::renamed($this->rules[$id], $to);
        }
    }

    /**
     * As RuleRepository: who moved each rule whose place the call changed, and when, and those alone.
     *
     * @param list<array{id: int, type: string, area: string, from: int, to: int}> $moves
     * @return list<array{id: int, type: string, area: string, from: int, to: int}>
     */
    private function stamp(array $moves, string $updatedBy): array
    {
        foreach ($moves as $move) {
            $this->rules[$move['id']] = $this->touched($this->rules[$move['id']], $updatedBy);
        }
        return $moves;
    }

    /** The store's unique key on (type, area, sequence). */
    private function refuseTaken(string $type, string $area, int $sequence, int $id): void
    {
        if ($this->sequenceTaken($type, $area, $sequence, $id)) {
            throw new RuntimeException("Duplicate entry '$type-$area-$sequence' for key type_area_sequence");
        }
    }

    /** @return array<int, int> */
    private function sequences(): array
    {
        return array_map(static fn(array $r): int => (int) $r['sequence'], $this->rules);
    }

    /**
     * @param array<int, int> $before
     * @return list<array{id: int, type: string, area: string, from: int, to: int}>
     */
    private function moves(array $before, int $exceptId): array
    {
        $moves = [];
        foreach ($this->rules as $id => $r) {
            if ($id !== $exceptId && isset($before[$id]) && $before[$id] !== (int) $r['sequence']) {
                $moves[] = ['id' => $id, 'type' => $r['type'], 'area' => $r['area'], 'from' => $before[$id], 'to' => (int) $r['sequence']];
            }
        }
        usort($moves, static fn(array $a, array $b): int => RuleRepository::inSetOrder($a['type'], $a['area'], $a['to'], $b['type'], $b['area'], $b['to']));
        return $moves;
    }
}
