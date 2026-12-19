<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Repositories\WriteConflictException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The write conflict check, for a rule store that can meet another write at the same moment (a database many
 * servers write to): the Rule Editor saves a rule once more only after WriteConflictException, so the store throws
 * it for a conflict, and only for one. A write that meets a conflict, a new rule or a move, is thrown as
 * WriteConflictException and stores nothing, and the same write tried again is stored; a write whose answer was lost
 * (stored, though the store cannot know it) is never thrown as one, so it is never saved twice. A store that writes
 * under a lock of its own (the shipped file stores) meets no conflict and needs no such check. Extend it beside
 * RuleRepositoryContractTestCase, and make each failure as your database reports it:
 *
 *     final class RuleWriteConflictTest extends RuleWriteConflictContractTestCase
 *     {
 *         protected function store(): RuleRepositoryInterface
 *         {
 *             return new MyRuleRepository($this->connection = $this->freshTestConnection());
 *         }
 *
 *         protected function conflictOnNextWrite(RuleRepositoryInterface $store): void
 *         {
 *             $this->connection->failNextWrite(new PDOException('Deadlock found …'));   // your connection's test seam
 *         }
 *
 *         protected function loseTheNextAnswer(RuleRepositoryInterface $store): void
 *         {
 *             $this->connection->failNextCommitAfterStoring(new PDOException('MySQL server has gone away'));
 *         }
 *     }
 */
abstract class RuleWriteConflictContractTestCase extends TestCase
{
    /** Your store, empty, built as your host builds it for a test. Called once per check. */
    abstract protected function store(): RuleRepositoryInterface;

    /**
     * Makes $store's next write meet another write at the same moment, as your database reports it (MySQL: a
     * duplicate place, a deadlock, a lock wait run out), from its first statement on.
     */
    abstract protected function conflictOnNextWrite(RuleRepositoryInterface $store): void;

    /** Makes $store's next write reach your database and be stored, its answer then lost (the connection dropped as it committed). */
    abstract protected function loseTheNextAnswer(RuleRepositoryInterface $store): void;

    /** Who the rules are written as (updated_by): any text your store takes. */
    protected function author(): string
    {
        return 'logictapcraft-kit';
    }

    #[Test]
    final public function aNewRuleThatMeetsAConflictIsThrownAsOneAndStoresNothing(): void
    {
        $store = $this->store();
        $store->save(self::rule(1, 'first'), $this->author());
        $this->conflictOnNextWrite($store);

        $thrown = self::thrownBy(fn() => $store->place(self::rule(2, 'second'), $this->author(), false));

        self::assertInstanceOf(WriteConflictException::class, $thrown, 'A conflict is thrown as WriteConflictException: the editor tries it once more only then.');
        self::assertSame(['first@1'], self::set($store), 'Nothing of the write is stored.');
        $store->place(self::rule(2, 'second'), $this->author(), false);
        self::assertSame(['first@1', 'second@2'], self::set($store), 'Tried again, it is stored.');
    }

    #[Test]
    final public function aMoveThatMeetsAConflictMovesNothing(): void
    {
        $store = $this->store();
        foreach (['first', 'second', 'third'] as $i => $fail) {
            $store->save(self::rule($i + 1, $fail), $this->author());
        }
        $third = self::held($store, 'third');
        $this->conflictOnNextWrite($store);

        $thrown = self::thrownBy(fn() => $store->place(['sequence' => 1] + $third, $this->author(), true));

        self::assertInstanceOf(WriteConflictException::class, $thrown, 'A move that meets a conflict is thrown as WriteConflictException.');
        self::assertSame(['first@1', 'second@2', 'third@3'], self::set($store), 'None of its moves is stored.');
        $store->place(['sequence' => 1] + $third, $this->author(), true);
        self::assertSame(['third@1', 'first@2', 'second@3'], self::set($store), 'Tried again, it is moved.');
    }

    #[Test]
    final public function aLostAnswerIsNeverThrownAsAConflict(): void
    {
        $store = $this->store();
        $store->save(self::rule(1, 'first'), $this->author());
        $this->loseTheNextAnswer($store);

        $thrown = self::thrownBy(fn() => $store->place(self::rule(2, 'second'), $this->author(), false));

        self::assertNotNull($thrown, 'loseTheNextAnswer() made the write fail.');
        self::assertNotInstanceOf(WriteConflictException::class, $thrown, 'A write that may be stored is never a conflict: the editor would save it twice.');
    }

    /**
     * A rule of the check's one set, ready for save().
     *
     * @return array<string, mixed>
     */
    private static function rule(int $sequence, string $fail): array
    {
        return [
            'active' => 1, 'type' => 'CONFLICT_CHECK', 'area' => 'ONE_SET', 'sequence' => $sequence,
            'target' => ['order.total'], 'operator_name' => 'exists', 'criteria' => null, 'sub_rule' => null,
            'on_fail' => 'LOG', 'on_pass' => 'CONTINUE', 'reaction' => null,
            'pass' => 'There is a total.', 'fail' => $fail, 'warn' => null, 'description' => 'A rule the write conflict check writes.',
        ];
    }

    /** @return list<string> the check's set as "fail@sequence", in sequence order */
    private static function set(RuleRepositoryInterface $store): array
    {
        $rules = array_values(array_filter($store->all(), static fn(array $r): bool => $r['type'] === 'CONFLICT_CHECK' && $r['area'] === 'ONE_SET'));
        usort($rules, static fn(array $a, array $b): int => (int) $a['sequence'] <=> (int) $b['sequence']);
        return array_map(static fn(array $r): string => $r['fail'] . '@' . (int) $r['sequence'], $rules);
    }

    /** @return array<string, mixed> the rule of the check's set whose fail is $fail, as the store holds it */
    private static function held(RuleRepositoryInterface $store, string $fail): array
    {
        foreach ($store->all() as $rule) {
            if ($rule['type'] === 'CONFLICT_CHECK' && $rule['fail'] === $fail) {
                return $rule;
            }
        }
        self::fail("The store does not hold the rule it saved ($fail).");
    }

    /** What the code threw, or null: asserted outside any catch. */
    private static function thrownBy(callable $code): ?Throwable
    {
        try {
            $code();
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }
}
