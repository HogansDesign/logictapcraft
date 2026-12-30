<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

use InvalidArgumentException;
use LogicTapcraft\Models\Rule;

/**
 * One evaluation as the engine finished it, as it is recorded: the Tap Rules, the engine that decided, the verdict,
 * the sequence that decided it, the time it took, and one Hit per parent rule. The result itself is read once, here,
 * and never kept: a run holds no data, no message and no engine_error, only what the rules did. The times are never
 * part of the result: a result is the same every time its rules and data are, a time never is.
 *
 * The hits are computed from the result alone, the one place a result becomes hits; every engine's results are
 * alike, so their hits are too. A result the engine could not evaluate at all (conclusion_by "engine") is no run:
 * no engine records one.
 */
final readonly class Run
{
    /**
     * What an engine may call itself: php and js are ours; one built to the engine contract names itself (python, go), and
     * the tables' port column holds exactly this.
     */
    public const string PORT = '/^[a-z][a-z0-9_-]{0,19}$/D';

    /** The most microseconds a time may hold: the columns' int unsigned (about 71 minutes). */
    public const int MOST_US = 4294967295;

    /** The result's verdict. */
    public bool $success;

    /** The sequence that decided the set (5, or a sub-rule's 5.3); null when it passed. */
    public int|float|null $conclusionBy;

    /** @var list<Hit> one per parent rule, in sequence order */
    private array $hits;

    /**
     * @param string $type the tap's type
     * @param string $area the tap's area
     * @param string $port the engine that decided: php, js, or the name an engine of the host's own goes by (PORT)
     * @param array<mixed> $result the evaluation's result, as returned (decoded as arrays: an object is read as nothing)
     * @param int $elapsedUs the whole evaluation, in whole microseconds (its data sources' loading included when the caller timed it)
     * @param array<int, int> $ruleElapsedUs each parent rule's sequence => its time with its sub-rules, in whole microseconds
     * @throws InvalidArgumentException naming what is wrong
     */
    public function __construct(
        public string $type,
        public string $area,
        public string $port,
        array $result,
        public int $elapsedUs,
        array $ruleElapsedUs,
    ) {
        foreach (['type' => [$type, 64], 'area' => [$area, 128]] as $name => [$value, $most]) {
            if (trim($value) === '' || (int) preg_match_all('/./su', $value) > $most) {
                throw new InvalidArgumentException("Invalid run $name: " . self::show($value) . " (text, 1 to $most characters)");
            }
        }
        if (preg_match(self::PORT, $port) !== 1) {
            throw new InvalidArgumentException('Invalid run port: ' . self::show($port) . ' (a lower-case letter, then lower-case letters, digits, _ or -, at most 20 characters)');
        }
        if (!is_bool($result['success'] ?? null) || !is_array($result['evaluations'] ?? null) || !array_is_list($result['evaluations'])) {
            throw new InvalidArgumentException('Invalid run result: it is not an evaluation\'s result (no success true or false, or no list of evaluations)');
        }
        if (($result['conclusion_by'] ?? null) === 'engine') {
            throw new InvalidArgumentException('Invalid run result: the engine could not evaluate the set (conclusion_by "engine"), and such a run is never recorded');
        }
        if (!self::isTime($elapsedUs)) {
            throw new InvalidArgumentException('Invalid run elapsed_us: ' . self::show($elapsedUs) . ' (whole microseconds, 0 to ' . self::MOST_US . ')');
        }
        foreach ($ruleElapsedUs as $sequence => $us) {
            if (!is_int($sequence) || $sequence < 1 || $sequence > Rule::MOST_RULES || !self::isTime($us)) {
                throw new InvalidArgumentException('Invalid run rule_elapsed_us: ' . self::show([$sequence => $us])
                    . ' (each parent rule\'s sequence, 1 to ' . Rule::MOST_RULES . ', => whole microseconds, 0 to ' . self::MOST_US . ')');
            }
        }
        $by = $result['conclusion_by'] ?? null;
        $this->success = $result['success'];
        $this->conclusionBy = is_int($by) || is_float($by) ? $by : null;
        $this->hits = self::read($result, $this->conclusionBy, $ruleElapsedUs);
    }

    /** The sequence that decided the set (5, or a sub-rule's 5.3); null when it passed. */
    public function conclusionBy(): int|float|null
    {
        return $this->conclusionBy;
    }

    /**
     * One hit per parent rule, in sequence order: each evaluated parent (PASS or FAIL) and each dropped one
     * (DROPPED), with the first of its sub-rules that failed or dropped out, whether it decided the set, and its
     * time. A row whose id or sequence could not be read (or whose sequence is no place, 0) names no rule, and has
     * no hit; nor has an entry that is not an object.
     *
     * @return list<Hit>
     */
    public function hits(): array
    {
        return $this->hits;
    }

    /**
     * The hits a result makes, computed once, by the constructor.
     *
     * @param array<mixed> $result
     * @param array<int, int> $ruleElapsedUs
     * @return list<Hit>
     * @throws InvalidArgumentException when the result names a parent rule that has no time
     */
    private static function read(array $result, int|float|null $by, array $ruleElapsedUs): array
    {
        /** @var array<int, array{id: int, outcome: string, subs: array<int, array{float, string}>}> $parents sequence => what it did */
        $parents = [];
        foreach ($result['evaluations'] as $evaluation) {
            if (!is_array($evaluation)) {
                continue;
            }
            $sequence = $evaluation['sequence'] ?? null;
            $id = $evaluation['id'] ?? null;
            if (!is_int($sequence) || $sequence < 1 || !is_int($id)) {
                continue;
            }
            $subs = [];
            foreach (self::listed($evaluation['sub_rule'] ?? null) as $sub) {
                if (($sub['passed'] ?? null) === false && ($sub['inactive'] ?? false) !== true && self::isSubSequence($sub['sequence'] ?? null)) {
                    $subs[Rule::place($sub['sequence'])] = [(float) $sub['sequence'], 'FAIL'];
                }
            }
            $parents[$sequence] = ['id' => $id, 'outcome' => ($evaluation['passed'] ?? null) === true ? 'PASS' : 'FAIL', 'subs' => $subs];
        }
        $error = $result['engine_error'] ?? null;
        foreach (self::listed(is_array($error) ? ($error['dropped'] ?? null) : null) as $entry) {
            $rule = is_array($entry['rule'] ?? null) ? $entry['rule'] : [];
            $sequence = $rule['sequence'] ?? null;
            $id = $rule['id'] ?? null;
            if (is_int($sequence) && $sequence >= 1 && is_int($id)) {
                $parents[$sequence] ??= ['id' => $id, 'outcome' => 'DROPPED', 'subs' => []];
            } elseif (self::isSubSequence($sequence)) {
                $parent = intdiv(Rule::place($sequence), 1000);
                if (isset($parents[$parent])) {
                    $parents[$parent]['subs'][Rule::place($sequence)] = [(float) $sequence, 'DROPPED'];
                }
            }
        }
        ksort($parents);

        $decided = $by === null ? null : intdiv(Rule::place($by), 1000);
        $hits = [];
        foreach ($parents as $sequence => $parent) {
            if (!array_key_exists($sequence, $ruleElapsedUs)) {
                throw new InvalidArgumentException("Invalid run: rule $sequence is in the result, but rule_elapsed_us gives it no time");
            }
            ksort($parent['subs']);
            $first = $parent['subs'] === [] ? null : $parent['subs'][array_key_first($parent['subs'])];
            $hits[] = new Hit($parent['id'], $sequence, $parent['outcome'], $decided === $sequence, $first[0] ?? null, $first[1] ?? null,
                $ruleElapsedUs[$sequence]);
        }
        return $hits;
    }

    /**
     * The objects in a list, each as an array: anything else (an entry that is not an object, a value that is not a
     * list) is nothing.
     *
     * @return list<array<mixed>>
     */
    private static function listed(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /** A sub-rule's sequence as a result carries it: a number with a fractional part (5.1). */
    private static function isSubSequence(mixed $v): bool
    {
        return is_float($v) && $v > 0 && $v < Rule::MOST_RULES + 1 && Rule::place($v) % 1000 !== 0;
    }

    private static function isTime(mixed $us): bool
    {
        return is_int($us) && $us >= 0 && $us <= self::MOST_US;
    }

    private static function show(mixed $v): string
    {
        $json = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? get_debug_type($v) : $json;
    }
}
