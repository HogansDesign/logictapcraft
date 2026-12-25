<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Repositories\RuleHistoryInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rule history check, for a store that keeps each rule's history (RuleHistoryInterface): one entry per
 * save, the rule as the save left it. A new rule's history is its origin alone; an edit adds one revision,
 * and the newest entry is the rule as it stands; a save that changes nothing (who and when aside) adds
 * nothing; a move adds one revision to the rule moved and one to each rule it shifted, never one per step;
 * a delete takes the rule's history with it and adds one revision to each rule it closed up; after
 * RuleHistoryInterface::MOST_REVISIONS edits more, the origin stays and the last MOST_REVISIONS revisions
 * are kept; a rule the store does not hold has none. Both shipped stores pass it. Extend it for a store of
 * your own that keeps history, beside RuleRepositoryContractTestCase.
 *
 *     final class RuleHistoryTest extends RuleHistoryContractTestCase
 *     {
 *         protected function store(): RuleRepositoryInterface&RuleHistoryInterface
 *         {
 *             return new MyRuleRepository($this->freshTestConnection());
 *         }
 *     }
 */
abstract class RuleHistoryContractTestCase extends TestCase
{
    /** Your store, empty, built as your host builds it for a test. Called once per check. */
    abstract protected function store(): RuleRepositoryInterface&RuleHistoryInterface;

    /** Who the rules are written as (updated_by): any text your store takes. */
    protected function author(): string
    {
        return 'logictapcraft-kit';
    }

    #[Test]
    final public function aNewRulesHistoryIsItsOriginAlone(): void
    {
        $store = $this->store();
        $saved = $store->save(self::rule(1, 'first'), $this->author());

        $history = $store->history((int) $saved['id']);

        self::assertSame(['origin'], array_column($history, 'kind'), 'One entry, the origin.');
        self::assertSame(self::theRule($saved), self::theRule($history[0]['rule']), 'The origin is the rule as saved.');
    }

    #[Test]
    final public function anEditAddsOneRevisionTheRuleAsItNowStands(): void
    {
        $store = $this->store();
        $saved = $store->save(self::rule(1, 'first'), $this->author());

        $edited = $store->place(['fail' => "Second: O'Hogan's café, 🎉"] + $saved, $this->author(), true)['rule'];
        $history = $store->history((int) $saved['id']);

        self::assertSame(['origin', 'revision'], array_column($history, 'kind'), 'One revision for one edit, whatever steps the store took.');
        self::assertSame(self::theRule($saved), self::theRule($history[0]['rule']), 'The origin is untouched.');
        self::assertSame(self::theRule($edited), self::theRule($history[1]['rule']), 'The newest entry is the rule as it stands.');
        self::assertLessThan($history[1]['id'], $history[0]['id'], 'Entries are numbered in the order they were written.');
    }

    #[Test]
    final public function aSaveThatChangesNothingAddsNothing(): void
    {
        $store = $this->store();
        $saved = $store->save(self::rule(1, 'first'), $this->author());

        $store->place($saved, 'someone-else', true);

        self::assertSame(['origin'], array_column($store->history((int) $saved['id']), 'kind'), 'The same rule saved again, by another, is no revision.');
    }

    #[Test]
    final public function aNumberRewrittenAsAnotherTypeIsARevision(): void
    {
        $store = $this->store();
        $rule = self::rule(1, 'first');
        $saved = $store->save($rule, $this->author());

        $rule['sub_rule'][0]['criteria'] = [500.0];
        $store->place(['id' => $saved['id']] + $rule, $this->author(), true);

        self::assertSame(['origin', 'revision'], array_column($store->history((int) $saved['id']), 'kind'), '500 made 500.0 is a change: every type is kept.');
    }

    #[Test]
    final public function aMoveAddsOneRevisionToEachRuleItMoves(): void
    {
        $store = $this->store();
        $ids = [];
        foreach (range(1, 4) as $n) {
            $ids[$n] = (int) $store->save(self::rule($n, "rule $n"), $this->author())['id'];
        }

        $last = $store->find($ids[4]) ?? self::fail('Rule 4 reads back.');
        $store->place(['sequence' => 2] + $last, $this->author(), true);

        self::assertSame(['origin'], array_column($store->history($ids[1]), 'kind'), 'A rule the move left where it was has no revision.');
        foreach ([2, 3, 4] as $n) {
            $history = $store->history($ids[$n]);
            self::assertSame(['origin', 'revision'], array_column($history, 'kind'), "Rule $n moved: one revision.");
            self::assertSame(self::theRule($store->find($ids[$n]) ?? []), self::theRule($history[array_key_last($history)]['rule']), "Rule $n's newest entry is where it now stands.");
            self::assertSame($n === 4 ? 2.1 : $n + 1.1, (float) self::sub($history[array_key_last($history)]['rule'])['sequence'], "Rule $n's sub-rule moved with it (rule 4 to 2, rules 2 and 3 one place on).");
        }
        $moved = $store->history($ids[4]);
        self::assertSame(2, $moved[array_key_last($moved)]['rule']['sequence'], 'The rule moved is recorded at its new place, never parked.');
    }

    #[Test]
    final public function aDeleteTakesTheRulesHistoryWithIt(): void
    {
        $store = $this->store();
        $first = (int) $store->save(self::rule(1, 'first'), $this->author())['id'];
        $second = (int) $store->save(self::rule(2, 'second'), $this->author())['id'];

        $store->delete($first, $this->author());

        self::assertSame([], $store->history($first), 'A deleted rule has no history.');
        $closedUp = $store->history($second);
        self::assertSame(['origin', 'revision'], array_column($closedUp, 'kind'), 'The rule it closed up: one revision.');
        self::assertSame(1, $closedUp[1]['rule']['sequence'], 'Recorded at its new place.');
    }

    #[Test]
    final public function aRuleKeepsItsOriginAndItsLastRevisions(): void
    {
        $store = $this->store();
        $rule = $store->save(self::rule(1, 'edit 0'), $this->author());
        $edits = RuleHistoryInterface::MOST_REVISIONS + 10;

        foreach (range(1, $edits) as $n) {
            $rule = $store->place(['fail' => "edit $n"] + $rule, $this->author(), true)['rule'];
        }
        $history = $store->history((int) $rule['id']);

        self::assertCount(1 + RuleHistoryInterface::MOST_REVISIONS, $history, 'Its origin and its last revisions.');
        self::assertSame('origin', $history[0]['kind']);
        self::assertSame('edit 0', $history[0]['rule']['fail'], 'The origin is never trimmed.');
        self::assertSame(array_map(static fn(int $n): string => "edit $n", range($edits - RuleHistoryInterface::MOST_REVISIONS + 1, $edits)),
            array_column(array_column(array_slice($history, 1), 'rule'), 'fail'), 'The revisions kept are the newest, oldest first.');
    }

    #[Test]
    final public function aRuleTheStoreDoesNotHoldHasNoHistory(): void
    {
        self::assertSame([], $this->store()->history(999999));
    }

    /**
     * A rule's one sub-rule, as an array whether the store reads it back as an array or an object.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private static function sub(array $rule): array
    {
        return (array) ($rule['sub_rule'][0] ?? []);
    }

    /**
     * A rule of the check's one set, ready for save(), with one sub-rule.
     *
     * @return array<string, mixed>
     */
    private static function rule(int $sequence, string $fail): array
    {
        return [
            'active' => 0, 'type' => 'HISTORY_CHECK', 'area' => 'ONE_SET', 'sequence' => $sequence,
            'target' => ['order.total'], 'operator_name' => 'exists', 'criteria' => null,
            'sub_rule' => [['active' => 1, 'sequence' => $sequence + 0.1, 'depends' => ['order.total'], 'operator_name' => 'num_<=',
                'criteria' => [500], 'on_fail' => 'WARN', 'on_pass' => 'CONTINUE', 'fail' => 'Over 500.', 'warn' => 'Over 500.', 'pass' => 'Within 500.']],
            'on_fail' => 'LOG', 'on_pass' => 'CONTINUE', 'reaction' => null,
            'pass' => 'There is a total.', 'fail' => $fail, 'warn' => null, 'description' => 'A rule the history check writes.',
        ];
    }

    /**
     * A rule as a history entry compares it: who changed it and when aside, as JSON, so a sub-rule read back as an
     * object compares by its value, every type kept (1 is not "1", 1.0 is not 1).
     *
     * @param array<string, mixed> $rule
     */
    private static function theRule(array $rule): string
    {
        return (string) json_encode(array_diff_key($rule, ['updated_by' => 0, 'updated_at' => 0, 'created_at' => 0]),
            JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
