<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Benchmark;

use Closure;
use InvalidArgumentException;

/**
 * How long one call takes, sampled (vendor/bin/logictapcraft-benchmark): the call is made a
 * few times to warm up, then again and again, each call timed on its own, until both the time and the count
 * asked for are reached, or the count's ceiling is. The samples are what Stats::summary() reads.
 *
 * The clock is hrtime(true), nanoseconds, unless one is given (a test's, which advances as it is told).
 */
final class Timing
{
    /** @var Closure(): int */
    private Closure $clock;

    /**
     * @param float $minMs keep sampling until this much time has been spent in the calls
     * @param int $minRuns and at least this many calls
     * @param int $maxRuns never more than this many (a fast call stops here, before $minMs)
     * @param int $warm untimed calls first
     * @param (Closure(): int)|null $clock nanoseconds, rising
     */
    public function __construct(
        private readonly float $minMs = 100.0,
        private readonly int $minRuns = 30,
        private readonly int $maxRuns = 2000,
        private readonly int $warm = 10,
        ?Closure $clock = null,
    ) {
        if ($minMs < 0 || $minRuns < 1 || $maxRuns < $minRuns || $warm < 0) {
            throw new InvalidArgumentException("Timing: minMs >= 0, 1 <= minRuns <= maxRuns and warm >= 0; got {$minMs}, {$minRuns}, {$maxRuns}, {$warm}");
        }
        $this->clock = $clock ?? static fn(): int => hrtime(true);
    }

    /**
     * Each timed call's nanoseconds, in the order made.
     *
     * @param callable(): mixed $call
     * @return list<int>
     */
    public function sample(callable $call): array
    {
        for ($i = 0; $i < $this->warm; $i++) {
            $call();
        }
        $samples = [];
        $spent = 0;
        $budget = (int) round($this->minMs * 1e6);
        while (count($samples) < $this->maxRuns && (count($samples) < $this->minRuns || $spent < $budget)) {
            $start = ($this->clock)();
            $call();
            $took = ($this->clock)() - $start;
            $samples[] = $took;
            $spent += $took;
        }
        return $samples;
    }
}
