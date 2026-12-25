<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\Run;
use LogicTapcraft\Hits\RuleHitsReportInterface;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\LogicTapcraftService;

/**
 * The rule hits check, for a recorder of your own (RuleHitsInterface) and the report it answers
 * (RuleHitsReportInterface), over the rules of your store: real evaluations of a small set, recorded as the engine
 * records them, then read back through the report. Each run counts; each parent rule's hit says whether it passed,
 * failed, dropped out or decided the set, and the sub-rule that missed; an active rule no evaluation reached is never met and an
 * inactive one is not listed; a page's run (the browser engine's, port js) of its own set's rules is recorded as the
 * server's is, and one naming a rule outside its own set is refused, nothing of it recorded; a run older
 * than the days your recorder keeps (90 here) is gone by the next report, a younger one kept; a deleted rule takes its
 * hits. The shipped MySQL RuleHitRepository passes it.
 *
 *     final class RuleHitsTest extends RuleHitsContractTestCase
 *     {
 *         protected function store(): RuleRepositoryInterface
 *         {
 *             return new MyRuleRepository($this->freshTestConnection());
 *         }
 *
 *         protected function hits(): RuleHitsInterface&RuleHitsReportInterface
 *         {
 *             return new MyRuleHits($this->testConnection());
 *         }
 *
 *         protected function age(int $days): void   // your runs and hits, $days days older
 *         {
 *             $this->testConnection()->exec("UPDATE my_runs SET ran_at = ran_at - INTERVAL $days DAY");
 *         }
 *     }
 */
abstract class RuleHitsContractTestCase extends TestCase
{
    /** Your rule store, empty, built as your host builds it for a test. Called first, once per check. */
    abstract protected function store(): RuleRepositoryInterface;

    /** Your recorder over that store's rules, holding no run and keeping 90 days. Called after store(), once per check. */
    abstract protected function hits(): RuleHitsInterface&RuleHitsReportInterface;

    /** Makes every run recorded so far, and its hits, $days days older. */
    abstract protected function age(int $days): void;

    /** Who the rules are written as (updated_by): any text your store takes. */
    protected function author(): string
    {
        return 'logictapcraft-kit';
    }

    /** @var array{0: RuleRepositoryInterface, 1: RuleHitsInterface&RuleHitsReportInterface, 2: array<int, int>} the store, the recorder, each rule's id by its sequence */
    private array $made;

    /** @var list<string> what the engine logged at WARNING or above while recording */
    private array $loud = [];

    /** The set every check evaluates (HITS_CHECK · ORDER, rules 1 and 2), one active rule elsewhere and one switched off. */
    private function made(): array
    {
        $store = $this->store();
        $hits = $this->hits();
        $one = $store->save(['active' => 1, 'sequence' => 1, 'target' => ['order.total'], 'operator_name' => 'exists', 'criteria' => null,
            'sub_rule' => [['active' => 1, 'sequence' => 1.1, 'depends' => ['order.total'], 'operator_name' => 'num_<=', 'criteria' => [500],
                'on_fail' => 'WARN', 'on_pass' => 'CONTINUE', 'fail' => 'Over 500.', 'warn' => 'Over 500.', 'pass' => 'Within 500.']],
            'on_fail' => 'RESTRICT', 'fail' => 'There is no total.', 'pass' => 'There is a total.'] + self::rule(), $this->author());
        $two = $store->save(['active' => 1, 'sequence' => 2, 'target' => ['order.coupon'], 'operator_name' => 'exists', 'criteria' => null,
            'on_fail' => 'LOG', 'fail' => "No coupon: O'Hogan's café.", 'pass' => 'A coupon.'] + self::rule(), $this->author());
        $store->save(['active' => 1, 'area' => 'NEVER_ASKED'] + self::rule(), $this->author());
        $store->save(['active' => 0, 'area' => 'SWITCHED_OFF'] + self::rule(), $this->author());
        return $this->made = [$store, $hits, [1 => (int) $one['id'], 2 => (int) $two['id']]];
    }

    /** A rule of the check's, its parts given by the caller. */
    private static function rule(): array
    {
        return ['active' => 1, 'type' => 'HITS_CHECK', 'area' => 'ORDER', 'sequence' => 1, 'target' => ['order.total'], 'operator_name' => 'exists',
            'criteria' => null, 'sub_rule' => null, 'on_fail' => 'LOG', 'on_pass' => 'CONTINUE', 'reaction' => null,
            'pass' => 'There.', 'fail' => 'Missing.', 'warn' => null, 'description' => 'A rule the rule hits check writes.'];
    }

    /**
     * One evaluation of HITS_CHECK · ORDER on $order, timed by the engine and recorded through your recorder, as
     * EvaluationController records it; with $port js, as a page's run comes to HitsController. The engine logs each rule
     * and sub-rule that drops out, $drops of them here, and nothing else goes wrong.
     */
    private function evaluate(array $order, string $port = 'php', int $drops = 0): void
    {
        [$store, $hits] = $this->made;
        $logger = new class ($this->loud) extends AbstractLogger {
            /** @param list<string> $loud */
            public function __construct(private array &$loud)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (in_array($level, ['warning', 'error', 'critical', 'alert', 'emergency'], true)) {
                    $this->loud[] = "$level: $message " . (isset($context['exception']) ? $context['exception']->getMessage() : '');
                }
            }
        };
        $engine = new LogicTapcraftService(new EvaluationMethod($logger), $logger, $store->tapRules('HITS_CHECK', 'ORDER'), ['order' => $order],
            where: ['type' => 'HITS_CHECK', 'area' => 'ORDER'], timed: true);
        $result = $engine->runEvaluation();
        $hits->record(new Run('HITS_CHECK', 'ORDER', $port, $result, 1, $engine->ruleElapsedUs()));
        $dropped = array_filter($this->loud, static fn(string $line): bool => str_contains($line, 'could not be evaluated and was SKIPPED'));
        self::assertSame([], array_values(array_diff_key($this->loud, $dropped)), 'The run was evaluated: nothing went wrong.');
        self::assertCount($drops, $dropped, 'Each rule and sub-rule that drops out is logged by the engine, once.');
    }

    /** A view's rows of the check's set, each as [rule id, then the fields named]. */
    private static function rows(array $view, array $fields): array
    {
        return array_map(static fn(array $r): array => [$r['rule_id'], ...array_map(static fn(string $f): mixed => $r[$f], $fields)],
            array_values(array_filter($view, static fn(array $r): bool => $r['type'] === 'HITS_CHECK' && $r['area'] === 'ORDER')));
    }

    #[Test]
    final public function eachRunAndEachRulesHitIsWhatTheReportSays(): void
    {
        [, $hits, $ids] = $this->made();
        $this->evaluate(['total' => 900]);   // 1 passes, its sub-rule 1.1 fails; 2 fails
        $this->evaluate([]);                 // 1 fails and decides the set; 2 fails

        $report = $hits->report(7);

        self::assertSame([7, 2, 4], [$report['days'], $report['runs'], $report['hits']], 'Two runs, a hit for each parent rule of each.');
        self::assertIsString($report['recording_since'], 'The oldest run kept, so a reader knows how far back the report sees.');
        $since = strtotime($report['recording_since']);
        self::assertTrue($since !== false && abs($since - time()) < 2 * 86400,
            'recording_since is the time of the oldest run kept, these two just recorded (your server\'s time zone allowed for): ' . $report['recording_since']);
        self::assertSame([[$ids[1], 2, 1, 1, 0], [$ids[2], 2, 0, 2, 0]], self::rows($report['met_hardest'], ['hits', 'passed', 'failed', 'dropped']),
            'Met hardest: each rule\'s hits, passed, failed and dropped, a tie by its place.');
        self::assertSame([[$ids[1], 1, 2]], self::rows($report['blocking_most'], ['blocked', 'hits']), 'Only rule 1 decided its set, once.');
        self::assertSame([[$ids[1], 1.1, 'FAIL', 1, 1, 1]], self::rows($report['failing_sub_rules'], ['sub_rule', 'sub_outcome', 'count', 'passed', 'sub_failures']),
            'Under rule 1, sub-rule 1.1 missed once, in the one run its rule passed.');
        $slowest = array_column(self::rows($report['slowest'], ['avg_us']), 0);
        sort($slowest);
        $both = [$ids[1], $ids[2]];
        sort($both);
        self::assertSame($both, $slowest, 'Slowest: both rules, each with its time.');
        foreach ($report['slowest'] as $row) {
            self::assertTrue(is_int($row['avg_us']) && is_int($row['max_us']) && $row['avg_us'] >= 0 && $row['max_us'] >= $row['avg_us'], 'A time is whole microseconds, the slowest at least the average.');
        }
    }

    #[Test]
    final public function aRuleOrASubRuleThatDropsOutIsCountedAsDroppedNeverAsFailed(): void
    {
        [$store, $hits, $ids] = $this->made();
        // The order has no weight: rule 3 reads it and drops out; rule 4 passes, and its sub-rule 4.1, which reads it, drops out.
        $three = $store->save(['sequence' => 3, 'target' => ['order.weight'], 'operator_name' => 'num_<=', 'criteria' => [50]] + self::rule(), $this->author());
        $four = $store->save(['sequence' => 4, 'sub_rule' => [['active' => 1, 'sequence' => 4.1, 'depends' => ['order.weight'], 'operator_name' => 'num_<=',
            'criteria' => [50], 'on_fail' => 'WARN', 'on_pass' => 'CONTINUE', 'fail' => 'Over 50.', 'warn' => 'Over 50.', 'pass' => 'Within 50.']]] + self::rule(), $this->author());
        $this->evaluate(['total' => 10, 'coupon' => 'C'], drops: 2);

        $report = $hits->report(7);

        self::assertSame([1, 4], [$report['runs'], $report['hits']], 'A rule that dropped out was met: it has its hit.');
        self::assertSame([[$ids[1], 1, 1, 0, 0], [$ids[2], 1, 1, 0, 0], [(int) $three['id'], 1, 0, 0, 1], [(int) $four['id'], 1, 1, 0, 0]],
            self::rows($report['met_hardest'], ['hits', 'passed', 'failed', 'dropped']), 'Rule 3 dropped out: neither passed nor failed.');
        self::assertSame([], self::rows($report['blocking_most'], ['blocked']), 'A rule that dropped out decides nothing.');
        self::assertSame([[(int) $four['id'], 4.1, 'DROPPED', 1, 1, 1]], self::rows($report['failing_sub_rules'], ['sub_rule', 'sub_outcome', 'count', 'passed', 'sub_failures']),
            'Under rule 4, sub-rule 4.1 dropped out, said as DROPPED.');
    }

    #[Test]
    final public function withNoRunNothingIsCountedAndNoRecordingIsSaid(): void
    {
        [, $hits] = $this->made();

        $report = $hits->report(7);

        self::assertSame([0, 0, null], [$report['runs'], $report['hits'], $report['recording_since']], 'No run kept: nothing counted, and no time recording began.');
        self::assertSame(3, $report['never_met']['count'], 'Every active rule is never met.');
    }

    #[Test]
    final public function aPagesRunOfItsOwnSetsRulesIsRecorded(): void
    {
        [, $hits, $ids] = $this->made();
        $refused = null;
        try {
            $this->evaluate(['total' => 900], 'js');   // the browser engine's run, as the shipped transport sends it
        } catch (\InvalidArgumentException $e) {
            $refused = $e->getMessage();
        }
        self::assertNull($refused, 'A page\'s run naming only its own set\'s rules is never refused.');

        $report = $hits->report(7);

        self::assertSame([1, 2], [$report['runs'], $report['hits']], 'A page\'s run of its own set is recorded, every hit with it.');
        self::assertSame([[$ids[1], 1, 1, 0, 0], [$ids[2], 1, 0, 1, 0]], self::rows($report['met_hardest'], ['hits', 'passed', 'failed', 'dropped']),
            'Each rule\'s hit, as the server\'s run would be.');
    }

    #[Test]
    final public function anActiveRuleNoRunReachedIsNeverMetAndASwitchedOffOneIsNotListed(): void
    {
        [, $hits] = $this->made();
        $this->evaluate(['total' => 10, 'coupon' => 'C']);

        $never = $hits->report(7)['never_met'];

        self::assertSame(1, $never['count'], 'The active rule in the set no one asked for.');
        self::assertSame([['HITS_CHECK', 'NEVER_ASKED', 1, 'A rule the rule hits check writes.']],
            array_map(static fn(array $r): array => [$r['type'], $r['area'], $r['sequence'], $r['description']], $never['rules']));
    }

    #[Test]
    final public function aRunOlderThanTheDaysYourRecorderKeepsIsGoneByTheNextReport(): void
    {
        [, $hits] = $this->made();
        $this->evaluate(['total' => 10]);
        $this->age(91);
        $this->evaluate(['total' => 10]);
        self::assertSame(1, $hits->report(3650)['runs'], 'A run 91 days old is gone from a recorder that keeps 90 days.');

        $this->age(30);
        $this->evaluate(['total' => 10]);
        self::assertSame([2, 4], [$hits->report(3650)['runs'], $hits->report(3650)['hits']], 'A run 30 days old is kept, its hits with it.');
        self::assertSame([1, 2], [$hits->report(7)['runs'], $hits->report(31)['runs']], 'The report reads its window alone.');
    }

    #[Test]
    final public function aRunNamingARuleOutsideItsSetIsRefusedAndNothingOfItRecorded(): void
    {
        [$store, $hits, $ids] = $this->made();
        $elsewhere = (int) $store->tapRules('HITS_CHECK', 'NEVER_ASKED')[0]['id'];
        $run = new Run('HITS_CHECK', 'ORDER', 'js', ['success' => true, 'conclusion_by' => null, 'evaluations' => [
            ['id' => $ids[1], 'sequence' => 1, 'passed' => true, 'sub_rule' => []],
            ['id' => $elsewhere, 'sequence' => 2, 'passed' => true, 'sub_rule' => []],
        ]], 1, [1 => 1, 2 => 1]);

        $refused = null;
        try {
            $hits->record($run);
        } catch (\InvalidArgumentException $e) {
            $refused = $e;
        }
        self::assertInstanceOf(\InvalidArgumentException::class, $refused, 'A page can say what it decided, never which rules it decided with.');
        self::assertSame([0, 0], [$hits->report(7)['runs'], $hits->report(7)['hits']], 'Nothing of the run is recorded.');
    }

    #[Test]
    final public function aDeletedRuleTakesItsHitsWithIt(): void
    {
        [$store, $hits, $ids] = $this->made();
        $this->evaluate(['total' => 10]);
        $store->delete($ids[2], $this->author());

        $report = $hits->report(7);

        self::assertSame([[$ids[1], 1]], self::rows($report['met_hardest'], ['hits']), 'Rule 2\'s hits are gone with it.');
        self::assertSame(1, $report['runs'], 'Its run stays: a run is its whole set\'s.');
    }

    #[Test]
    final public function daysOutOfRangeAreRefused(): void
    {
        [, $hits] = $this->made();
        foreach ([0, 3651] as $days) {
            $refused = null;
            try {
                $hits->report($days);
            } catch (\InvalidArgumentException $e) {
                $refused = $e;
            }
            self::assertInstanceOf(\InvalidArgumentException::class, $refused, "A report of $days days is refused.");
        }
    }
}
