<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Benchmark;

use InvalidArgumentException;

/**
 * What a set of timings says (vendor/bin/logictapcraft-benchmark): how many, the median and the 95th
 * percentile in microseconds, and the calls a second the median allows. The median, not the mean: one call
 * caught by the garbage collector or the scheduler would drag a mean, and a benchmark run by hand on a laptop
 * has many such calls. Percentiles are nearest-rank: always a time that was measured.
 */
final class Stats
{
    /**
     * @param list<int|float> $nanoseconds
     * @return array{n: int, median_us: float, p95_us: float, per_second: int}
     */
    public static function summary(array $nanoseconds): array
    {
        if ($nanoseconds === []) {
            throw new InvalidArgumentException('Stats: no timings to summarise');
        }
        sort($nanoseconds);
        $median = self::rank($nanoseconds, 50) / 1e3;
        return [
            'n' => count($nanoseconds),
            'median_us' => round($median, 2),
            'p95_us' => round(self::rank($nanoseconds, 95) / 1e3, 2),
            'per_second' => $median > 0 ? (int) round(1e6 / $median) : 0,
        ];
    }

    /**
     * The nearest-rank percentile of sorted values: the smallest value at or above $percent of them.
     *
     * @param non-empty-list<int|float> $sorted
     */
    public static function rank(array $sorted, int $percent): int|float
    {
        if ($percent < 1 || $percent > 100) {
            throw new InvalidArgumentException("Stats: a percentile is 1 to 100, got {$percent}");
        }
        return $sorted[(int) ceil($percent / 100 * count($sorted)) - 1];
    }
}
