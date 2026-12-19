<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Cases\RuleCases;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The rule cases check: holds your rules to the cases you wrote for them, end to end, in your own
 * PHPUnit suite and CI. Extend it once, naming your rules folder (RuleCases says what it holds):
 *
 *     final class RulesTest extends RuleCasesTestCase
 *     {
 *         protected function rulesFolder(): string
 *         {
 *             return __DIR__ . '/../../rules';
 *         }
 *     }
 *
 * What it checks: the folder holds its Tap Rules and a cases file for each, and nothing else; every case
 * reaches its expect on its whole set; and every case's whole result is the one recorded in results/,
 * to the byte. Record them with LOGICTAPCRAFT_CASES_RECORD=1 (the first time, and whenever a rule changes on
 * purpose), then review the diff as you review code: record mode writes, and still checks every expect.
 * Every check runs: a missing cases file or record fails, naming what to add.
 *
 * A call reaction reaches only the handlers handlers() gives: none, by default, so each call's receipt
 * is 501 and your real handlers never run in a test. Give fakes to record what a rule asked for.
 */
abstract class RuleCasesTestCase extends TestCase
{
    private ?RuleCases $cases = null;

    /** Your rules folder: your rule folders, cases/ and results/ beside them. */
    abstract protected function rulesFolder(): string;

    /**
     * The call handlers a case's calls are handed, by name, as you give them to the engine: fakes, never
     * your real ones. None by default.
     *
     * @return array<string, callable(array<string, mixed>, array<string, mixed>): void>
     */
    protected function handlers(): array
    {
        return [];
    }

    #[Test]
    final public function theRulesFolderHoldsEachSetAndItsCases(): void
    {
        $check = $this->rules()->layoutCheck();
        self::assertSame('pass', $check['status'], $check['message']);
    }

    #[Test]
    final public function everyCaseReachesItsExpect(): void
    {
        $rules = $this->ready();
        $check = $rules->expectCheck($rules->results($this->handlers()));
        self::assertSame('pass', $check['status'], $check['message']);
    }

    #[Test]
    final public function everyCaseReachesItsRecordedResult(): void
    {
        $rules = $this->ready();
        $check = $rules->recordCheck($rules->results($this->handlers()), RuleCases::recording());
        self::assertSame('pass', $check['status'], $check['message']);
    }

    private function rules(): RuleCases
    {
        return $this->cases ??= RuleCases::fromFolder($this->rulesFolder());
    }

    /** The rules, once the folder holds its layout: a broken one fails here too, naming the check that says why. */
    private function ready(): RuleCases
    {
        if ($this->rules()->problems() !== []) {
            self::fail(RuleCases::BROKEN);
        }
        return $this->rules();
    }
}
