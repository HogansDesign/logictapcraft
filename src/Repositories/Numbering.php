<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use LogicTapcraft\Models\Rule;
use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * The numbering a rule store keeps, checked before anything is written: a tap's rules (type, area) runs
 * 1 … n with no gap, at most Rule::MOST_RULES (999) rules, and a rule's sub-rules run 1 … n under it, as every save numbers them (5.1 … 5.9;
 * 5.01 … once there are ten: Rule::subSequence()). A store refuses a write that would break either, in
 * these words, and stores nothing of it. Both shipped stores (RuleRepository, ArrayRuleRepository) ask here.
 */
final class Numbering
{
    /**
     * Where save() may put a rule: a new one at the end of its set ($highest + 1), and one it updates
     * where it already is. Moving a rule is place()'s, which moves the rest with it.
     *
     * @param array<string, mixed>|null $previous the rule as stored before, when save() updates it
     * @throws InvalidArgumentException naming the place it would take and the one it may
     */
    public static function refuseSaveOutOfPlace(?array $previous, string $type, string $area, int $sequence, int $highest): void
    {
        if ($previous === null) {
            self::refuseFullSet($type, $area, $highest);
            if ($sequence !== $highest + 1) {
                throw new InvalidArgumentException("A new rule in $type · $area goes at the end, sequence " . ($highest + 1) . ", not $sequence:"
                    . ' a tap\'s rules run 1 … n with no gap. place() puts a rule anywhere in its set, moving the rest.');
            }
            return;
        }
        if ($previous['type'] !== $type || $previous['area'] !== $area || (int) $previous['sequence'] !== $sequence) {
            throw new InvalidArgumentException("Rule {$previous['id']} is sequence {$previous['sequence']} in {$previous['type']} · {$previous['area']}:"
                . ' save() keeps a rule in its place, so its set runs 1 … n with no gap. place() moves it, and the rest with it.');
        }
    }

    /**
     * A rule joining a set (a new rule, or one moved in from another set) when the set already holds
     * Rule::MOST_RULES rules: a set holds at most that many. $held is how many it holds without the rule.
     *
     * @throws InvalidArgumentException naming the set and the most it may hold
     */
    public static function refuseFullSet(string $type, string $area, int $held): void
    {
        if ($held >= Rule::MOST_RULES) {
            throw new InvalidArgumentException("$type · $area already holds " . Rule::MOST_RULES
                . ' rules, the most a tap may have: a rule can join it only once one leaves.');
        }
    }

    /**
     * A rule's sub-rules, as save() and place() take them (null, a list or one object, of arrays or
     * objects, or their JSON text), numbered 1 … n under the rule at $parent, in any list order.
     *
     * @throws InvalidArgumentException naming the numbers given and the ones a rule's sub-rules take
     */
    public static function refuseSubRuleGaps(mixed $subRules, int $parent): void
    {
        if (is_string($subRules)) {
            try {
                $subRules = trim($subRules) === '' ? null : json_decode($subRules, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return; // Not JSON: refused, as it is, where the column is read (Rule), never guessed here.
            }
        }
        if ($subRules === null || $subRules === []) {
            return;
        }
        $subs = is_array($subRules) && array_is_list($subRules) ? $subRules : [$subRules];
        $given = [];
        foreach ($subs as $sub) {
            $given[] = $sub instanceof stdClass ? ($sub->sequence ?? null) : (is_array($sub) ? ($sub['sequence'] ?? null) : null);
        }
        $count = count($given);
        $want = $count > Rule::MOST_SUB_RULES ? null : array_map(static fn(int $i): int => Rule::place(Rule::subSequence($parent, $i, $count)), range(1, $count));
        $places = array_map(static fn(mixed $v): ?int => Rule::subPlace($v) === null ? null : Rule::place((float) (is_string($v) ? trim($v) : $v)), $given);
        $sorted = $places;
        sort($sorted);
        if ($want !== null && !in_array(null, $places, true) && $sorted === $want) {
            return;
        }
        $shown = implode(', ', array_map(static fn(mixed $v): string => is_string($v) ? $v : (string) json_encode($v), $given));
        $first = Rule::subSequence($parent, 1, $count);
        $second = $count > 1 ? ', ' . Rule::subSequence($parent, 2, $count) : '';
        throw new InvalidArgumentException("The sub-rules under sequence $parent are numbered $shown:"
            . " a rule's sub-rules run $first$second, … with no gap or repeat, its own sequence before the point.");
    }
}
