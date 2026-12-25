<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Repositories\RuleRepository;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * The rule store check for a store the Rule Editor writes to: every check of RuleStoreContractTestCase,
 * written through save() as the editor saves, and ten more: a tap's rules come in sequence
 * order, none switched off; an update changes the rule in place, writing no second row and leaving every other field as it was; a delete closes up its set all at
 * once, its sub-rules renamed with each rule moved; a delete asks its check once, of the rule as the store
 * holds it, and a check that throws refuses it, thrown on as it came, writing nothing; save() refuses, writing nothing, a rule that
 * would leave a gap (a new rule past the end of its set, a rule moved by save(), sub-rules 1.1, 1.3);
 * a set holding Rule::MOST_RULES (999) rules refuses another, writing nothing; find() answers each rule
 * by its id, and null for none; counts() and highestSequence() count the store and find each set's end, a
 * switched-off rule counted, an empty store and an unknown set 0; sequenceTaken() knows a place used, a free one,
 * and a rule's own; and
 * place() moves a rule with the editor's makeRoom, sends one to the end when its place is taken or past
 * the end, and refuses sub-rules with a gap moving nothing. A refusal is an InvalidArgumentException,
 * what the Rule Editor answers 422 for: anything else a store throws is an error, never a refusal. Extend it in place of
 * RuleStoreContractTestCase for a RuleRepositoryInterface store; a store rules are only read from (a
 * RuleSourceInterface your own loader fills) extends RuleStoreContractTestCase alone.
 *
 *     final class RuleRepositoryTest extends RuleRepositoryContractTestCase
 *     {
 *         protected function store(): RuleRepositoryInterface
 *         {
 *             return new MyRuleRepository($this->freshTestConnection());
 *         }
 *     }
 */
abstract class RuleRepositoryContractTestCase extends RuleStoreContractTestCase
{
    /** Your store, empty, built as your host builds it for a test. Called once per check. */
    abstract protected function store(): RuleRepositoryInterface;

    #[Test]
    final public function aTapsRulesComeInOrderNoneSwitchedOff(): void
    {
        $written = self::rules()['rules'];
        $store = $this->store();
        $this->write($store, $written);
        $active = array_values(array_map(self::sequence(...), array_filter($written, static fn(array $row): bool => (int) $row['active'] === 1)));

        self::assertSame($active, array_map(self::sequence(...), $store->tapRules(self::TYPE, self::AREA)),
            'tapRules() answers the switched-on rules of the set, in sequence order, and no other.');
    }

    #[Test]
    final public function anUpdateChangesTheRuleInPlace(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $first = self::bySequence(self::everyRow($store), 'read back')[1];
        $changed = "Now: O'Hogan's \"quote\", a back\\slash, café, 🎉\nand a second line";

        $store->save(['fail' => $changed] + $first, $this->author());
        $read = self::bySequence(self::everyRow($store), 'read back after the update');

        self::assertSame(count(self::rules()['rules']), count($read), 'An update writes no second row.');
        $updated = self::readBack($read[1], 'Rule 1, updated');
        self::assertSame($changed, $updated->fail, 'The rule reads back with its new text, exactly.');
        self::assertSame(self::canonical(self::view(self::readBack(['fail' => $changed] + $first, 'Rule 1, as updated'))), self::canonical(self::view($updated)),
            'An update leaves every other field of the rule as it was.');
    }

    #[Test]
    final public function aDeleteClosesUpItsSetAllAtOnce(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $rows = self::bySequence(self::everyRow($store), 'read back');
        $count = count($rows);
        $withSubRules = self::readBack($rows[7], 'Rule 7');

        $moved = $store->delete((int) $rows[2]['id'], $this->author());
        $after = self::bySequence(self::everyRow($store), 'read back after the delete');

        self::assertSame(range(1, $count - 1), array_keys($after), 'A delete closes up its set: it runs 1 … n with no gap.');
        self::assertSame(array_map(static fn(int $s): int => (int) $rows[$s]['id'], [1, ...range(3, $count)]), array_map(static fn(array $r): int => (int) $r['id'], array_values($after)),
            'Every rule after it moves down one place, in its order.');
        self::assertSame(array_map(static fn(int $s): array => [(int) $rows[$s]['id'], $s, $s - 1], range(3, $count)),
            array_map(static fn(array $m): array => [(int) $m['id'], (int) $m['from'], (int) $m['to']], $moved ?? []), 'delete() answers every rule it moved, from and to.');
        self::assertSame([6.1, 6.2], array_map(static fn(object $s): float => (float) $s->sequence, self::readBack($after[6], 'Rule 7, now 6')->subRule ?? []),
            'A rule moved takes its sub-rules with it: 7.1 is 6.1.');
        self::assertSame(2, count($withSubRules->subRule ?? []), 'Rule 7 had its two sub-rules before the delete.');
        self::assertNull($store->delete((int) $rows[2]['id'], $this->author()), 'A rule that is not there is no delete: null.');
    }

    #[Test]
    final public function aDeleteAsksItsCheckOfTheRuleAsStoredAndARefusalWritesNothing(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $rows = self::bySequence(self::everyRow($store), 'read back');
        $id = (int) $rows[2]['id'];
        $kept = static fn(): array => array_map(static fn(array $r): array => [(int) $r['id'], (int) $r['sequence'], self::canonical($r['sub_rule'] ?? null)], self::everyRow($store));
        $before = $kept();

        $asked = [];
        $refusal = new RuntimeException('Switched on since it was read: not deleted.');
        $check = static function (array $rule) use (&$asked, $refusal): void {
            $asked[] = $rule;
            throw $refusal;
        };
        $thrown = self::thrownBy(fn() => $store->delete($id, $this->author(), $check));
        self::assertSame([$id], array_map(static fn(array $r): int => (int) $r['id'], $asked), 'delete() asks its check once, with the rule it is about to delete.');
        self::assertSame([(int) $rows[2]['active'], self::TYPE], [(int) $asked[0]['active'], $asked[0]['type']], 'The check is shown the rule as the store holds it, switched on or off.');
        self::assertSame($refusal, $thrown, 'What the check throws, delete() throws as it came: the caller\'s refusal, never wrapped.');
        self::assertSame($before, $kept(), 'A delete its check refuses writes nothing: the rule kept, its set as it was.');

        $asked = [];
        $moved = $store->delete($id, $this->author(), static function (array $rule) use (&$asked): void {
            $asked[] = (int) $rule['id'];
        });
        self::assertSame([$id], $asked, 'A check that returns lets the delete go on.');
        self::assertNull($store->find($id), 'The rule its check let through is deleted.');
        self::assertCount(count($rows) - 2, $moved ?? [], 'And its set closes up, every rule after it moved.');
        $asked = [];
        self::assertNull($store->delete($id, $this->author(), static function (array $rule) use (&$asked): void {
            $asked[] = (int) ($rule['id'] ?? 0);
        }), 'A rule that is not there is no delete: null.');
        self::assertSame([], $asked, 'Its check is not asked: there is no rule to check.');
    }

    #[Test]
    final public function aSaveThatWouldLeaveAGapIsRefusedWritingNothing(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $rows = self::bySequence(self::everyRow($store), 'read back');
        $count = count($rows);
        $sub = static fn(float $sequence): array => ['active' => 1, 'sequence' => $sequence, 'depends' => ['request.days'], 'operator_name' => 'exists',
            'criteria' => null, 'on_fail' => 'WARN', 'on_pass' => 'CONTINUE', 'fail' => 'f', 'pass' => 'p', 'warn' => 'w'];
        $refused = [
            'a new rule past the end of its set' => ['id' => 0, 'sequence' => $count + 2] + $rows[1],
            'a rule moved by save() (place() moves one)' => ['sequence' => $count] + $rows[1],
            'sub-rules with a gap, 1.1 and 1.3' => ['sub_rule' => [$sub(1.1), $sub(1.3)]] + $rows[1],
        ];
        $kept = static fn(): array => array_map(static fn(array $r): array => [(int) $r['id'], self::canonical($r['sub_rule'] ?? null)], self::bySequence(self::everyRow($store), 'read back'));
        $before = $kept();
        foreach ($refused as $what => $rule) {
            self::assertInstanceOf(InvalidArgumentException::class, self::refused(fn() => $store->save($rule, $this->author())),
                "save() refuses $what with an InvalidArgumentException: a set, and a rule's sub-rules, run 1 … n with no gap.");
            self::assertSame($before, $kept(), "Refusing $what, the store writes nothing of it.");
        }
    }

    #[Test]
    final public function aFullSetRefusesAnotherRuleWritingNothing(): void
    {
        $store = $this->store();
        $template = ['id' => 0, 'type' => self::TYPE, 'area' => 'FULL_SET', 'sub_rule' => null, 'reaction' => null]
            + RuleRepository::fromRow(['id' => 0] + self::rules()['rules'][0]);
        foreach (range(1, Rule::MOST_RULES) as $sequence) {
            $store->save(['sequence' => $sequence, 'fail' => "rule $sequence"] + $template, $this->author());
        }
        $count = static fn(): int => count(array_filter($store->all(), static fn(array $r): bool => $r['type'] === self::TYPE && $r['area'] === 'FULL_SET'));
        self::assertSame(Rule::MOST_RULES, $count(), 'A set takes ' . Rule::MOST_RULES . ' rules.');

        self::assertInstanceOf(InvalidArgumentException::class, self::refused(fn() => $store->save(['sequence' => Rule::MOST_RULES + 1] + $template, $this->author())),
            'save() refuses a new rule in a set that holds ' . Rule::MOST_RULES . ' rules, the most a set may have, with an InvalidArgumentException.');
        self::assertSame(Rule::MOST_RULES, $count(), 'Refusing it, the store writes nothing of it.');
    }

    #[Test]
    final public function aRuleIsFoundByItsId(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $rows = self::everyRow($store);

        foreach ($rows as $row) {
            $found = $store->find((int) $row['id']);
            self::assertNotNull($found, "find({$row['id']}) finds the rule all() lists.");
            self::assertSame(self::canonical(self::view(self::readBack($row, "Rule {$row['id']}"))), self::canonical(self::view(self::readBack($found, "Rule {$row['id']}, found"))),
                "find({$row['id']}) answers that very rule.");
        }
        $none = max(array_map(static fn(array $r): int => (int) $r['id'], $store->all())) + 1000;
        self::assertNull($store->find($none), 'find() of an id no rule has is null.');
    }

    #[Test]
    final public function theStoreCountsItsRulesAndKnowsEachSetsEnd(): void
    {
        $store = $this->store();
        self::assertSame(['rules' => 0, 'active' => 0], $store->counts(), 'counts() of an empty store: ["rules" => 0, "active" => 0], ints, in that order.');
        self::assertSame(0, $store->highestSequence(self::TYPE, self::AREA), 'highestSequence() of a set with no rule is 0.');

        $rows = self::rules()['rules'];
        $this->write($store, $rows);
        $on = count(array_filter($rows, static fn(array $r): bool => (int) $r['active'] === 1));
        self::assertSame(['rules' => count($rows), 'active' => $on], $store->counts(), 'counts(): every rule, and the switched-on ones.');
        self::assertSame(max(array_map(static fn(array $r): int => (int) $r['sequence'], $rows)), $store->highestSequence(self::TYPE, self::AREA),
            'highestSequence(): the end of the set, its switched-off last rule counted.');
        self::assertSame(0, $store->highestSequence(self::TYPE, self::AREA . '_OTHER'), 'highestSequence(): another area has its own end.');
    }

    #[Test]
    final public function aTakenPlaceIsKnown(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $rows = self::bySequence(self::everyRow($store), 'read back');
        $count = count($rows);

        self::assertTrue($store->sequenceTaken(self::TYPE, self::AREA, 1), 'sequenceTaken(): 1 is taken.');
        self::assertTrue($store->sequenceTaken(self::TYPE, self::AREA, $count), "sequenceTaken(): {$count}, the last, is taken.");
        self::assertFalse($store->sequenceTaken(self::TYPE, self::AREA, $count + 1), 'sequenceTaken(): the place after the last is free.');
        self::assertFalse($store->sequenceTaken(self::TYPE, self::AREA, 1, (int) $rows[1]['id']), 'sequenceTaken(): a rule does not take its own place from itself.');
        self::assertFalse($store->sequenceTaken(self::TYPE, self::AREA . '_OTHER', 1), 'sequenceTaken(): another area has its own places.');
    }

    #[Test]
    final public function placeMovesARuleAndItsSetStaysWhole(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);
        $rows = self::bySequence(self::everyRow($store), 'read back');
        $count = count($rows);
        $ids = static fn(): array => array_map(static fn(array $r): int => (int) $r['id'], array_values(self::bySequence(self::everyRow($store), 'read back after place()')));
        $id = static fn(int $sequence): int => (int) $rows[$sequence]['id'];

        $moved = $store->place(['sequence' => 3] + $rows[1], $this->author(), true);
        self::assertSame([3, null], [(int) $moved['rule']['sequence'], $moved['placed']], 'place() with makeRoom puts the rule where it was typed.');
        self::assertSame([$id(2), $id(3), $id(1), ...array_map($id, range(4, $count))], $ids(), 'The rules it passed move up one place; the set runs 1 … n with no gap.');
        self::assertSame([[$id(2), 2, 1], [$id(3), 3, 2]], array_map(static fn(array $m): array => [(int) $m['id'], (int) $m['from'], (int) $m['to']], $moved['shifted']),
            'place() answers every other rule it moved, from and to.');

        $taken = $store->place(['sequence' => 1] + $store->find($id(4)), $this->author(), false);
        self::assertSame([$count, 'taken'], [(int) $taken['rule']['sequence'], $taken['placed']], 'Without makeRoom, a place already taken sends the rule to the end.');
        $past = $store->place(['sequence' => $count + 5] + $store->find($id(5)), $this->author(), false);
        self::assertSame([$count, 'past_end'], [(int) $past['rule']['sequence'], $past['placed']], 'A place past the end is the end.');

        $sub = static fn(float $sequence): array => ['active' => 1, 'sequence' => $sequence, 'depends' => ['request.days'], 'operator_name' => 'exists',
            'criteria' => null, 'on_fail' => 'WARN', 'on_pass' => 'CONTINUE', 'fail' => 'f', 'pass' => 'p', 'warn' => 'w'];
        $before = $ids();
        self::assertInstanceOf(InvalidArgumentException::class, self::refused(fn() => $store->place(['sequence' => 1, 'sub_rule' => [$sub(2.1), $sub(2.3)]] + $store->find($id(6)), $this->author(), true)),
            'place() refuses sub-rules with a gap with an InvalidArgumentException.');
        self::assertSame($before, $ids(), 'Refusing it, place() moves nothing: all at once, or none.');
    }

    /**
     * The refusal $call throws: an InvalidArgumentException, what the Rule Editor answers 422 for, or null
     * when it throws nothing. Anything else it throws is not a refusal, so it is thrown on, never caught here.
     */
    /** What $call throws as a RuntimeException (a delete's check refusing), or null when it throws nothing. */
    private static function thrownBy(callable $call): ?RuntimeException
    {
        try {
            $call();
        } catch (RuntimeException $e) {
            return $e;
        }
        return null;
    }

    private static function refused(callable $call): ?InvalidArgumentException
    {
        try {
            $call();
        } catch (InvalidArgumentException $e) {
            return $e;
        }
        return null;
    }
}
