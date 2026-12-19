<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Benchmark;

use Closure;
use Psr\Log\NullLogger;
use RuntimeException;
use LogicTapcraft\Cases\RuleCases;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\LogicTapcraftService;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * How long the PHP engine takes to decide, the rules and the data already in hand, no I/O
 * (vendor/bin/logictapcraft-benchmark decide). One decision is what a request makes: the engine built over the
 * rows and the data, then the evaluation.
 *
 * Two kinds of row, each a label and Stats::summary()'s numbers with its count of cases:
 *
 *   - a rules folder's cases (the layout vendor/bin/logictapcraft-cases reads): each case timed for its own
 *     minimum, a set's row across its cases, each case by its own median, so a fast case (which fits more
 *     calls in its time) never outweighs a slow one; and a row across every case;
 *   - sets of 1 to 999 copies of one gate-and-limit rule (scale-rule.json beside this class), every copy
 *     passing so every copy runs in full: what a set's size alone costs, each row across its calls.
 *
 * A decision that throws, or answers no result, stops the run: it would time nothing true.
 */
final class Deciding
{
    /** The rule copied into sets, its data and the sizes: scale-rule.json, beside this class. */
    public const string SCALE_RULE = __DIR__ . '/scale-rule.json';

    /**
     * @param list<int>|null $sizes the set sizes to time; null for scale-rule.json's (1, 10, 100, 999: the most a set holds)
     */
    public function __construct(private readonly Timing $timing, private readonly ?array $sizes = null)
    {
    }

    /**
     * A row for each set of the folder's cases, then one across every case.
     *
     * @return array<string, array{cases: int, n: int, median_us: float, p95_us: float, per_second: int}>
     */
    public function ruleCases(RuleCases $rules): array
    {
        $rows = [];
        $all = [];
        foreach ($rules->sets() as $set) {
            $medians = [];
            foreach ($rules->cases($set) as $case) {
                $samples = $this->sample($rules->decision($set, (string) $case['name']), "{$set} › {$case['name']}");
                sort($samples);
                $medians[] = Stats::rank($samples, 50);
            }
            if ($medians === []) {
                continue;
            }
            $rows[$set] = ['cases' => count($medians)] + Stats::summary($medians);
            array_push($all, ...$medians);
        }
        if ($all === []) {
            throw new RuntimeException('Deciding: the rules folder has no case to time');
        }
        $rows['every case'] = ['cases' => count($all)] + Stats::summary($all);
        return $rows;
    }

    /**
     * A row for each size: a set of that many copies of the scale rule, timed across its calls.
     *
     * @return array<string, array{cases: int, n: int, median_us: float, p95_us: float, per_second: int}>
     */
    public function scaleSets(): array
    {
        $scale = json_decode((string) file_get_contents(self::SCALE_RULE), true, 512, JSON_THROW_ON_ERROR);
        // The data decoded as objects, as a case's data is: {} stays an object, a list a list.
        $sources = get_object_vars(json_decode((string) json_encode($scale['data_sources'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR));
        $now = new DateTimeImmutable("{$scale['today']}T12:00:00Z", new DateTimeZone('UTC'));
        $logger = new NullLogger();
        $rows = [];
        foreach ($this->sizes ?? $scale['sizes'] as $size) {
            $rules = [];
            for ($i = 1; $i <= $size; $i++) {
                $rule = ['id' => $i, 'sequence' => $i] + $scale['rule'];
                $rule['sub_rule'][0]['sequence'] = $i + 0.1;
                $rules[] = $rule;
            }
            $decide = static fn(): array => (new LogicTapcraftService(new EvaluationMethod($logger, $now), $logger, $rules, $sources))->runEvaluation();
            $label = "a set of {$size} rule" . ($size === 1 ? '' : 's');
            $rows[$label] = ['cases' => 1] + Stats::summary($this->sample($decide, $label));
        }
        return $rows;
    }

    /**
     * The decision made once untimed, to be sure it answers, then sampled.
     *
     * @param Closure(): array<string, mixed> $decide
     * @return list<int>
     */
    private function sample(Closure $decide, string $what): array
    {
        try {
            $result = $decide();
        } catch (Throwable $e) {
            throw new RuntimeException("Deciding: {$what} threw: {$e->getMessage()}", 0, $e);
        }
        if (!isset($result['success'])) {
            throw new RuntimeException("Deciding: {$what} answered no result");
        }
        return $this->timing->sample($decide);
    }
}
