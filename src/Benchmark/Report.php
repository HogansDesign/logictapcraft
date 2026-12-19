<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Benchmark;

/**
 * The benchmark's report, in Markdown (vendor/bin/logictapcraft-benchmark): the machine and the method first,
 * since a number without them means nothing, then a table for each part that ran. A row is a label and
 * Stats::summary()'s numbers, with what it measured beside them.
 */
final class Report
{
    /** @param array<string, string> $machine label => value, in the order given */
    public static function header(array $machine): string
    {
        $lines = ["# LogicTapcraft benchmark", '', '| | |', '|---|---|'];
        foreach ($machine as $label => $value) {
            $lines[] = "| {$label} | " . self::cell($value) . ' |';
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * One port's rows: each its median and p95 in µs, and what it measured beside them.
     *
     * @param array<string, array{n: int, median_us: float, p95_us: float, per_second: int, detail?: string}> $rows
     */
    public static function table(string $title, string $note, array $rows): string
    {
        $lines = ["## {$title}", '', $note, '', '| What | Median µs | p95 µs | Runs | Detail |', '|---|--:|--:|--:|---|'];
        foreach ($rows as $label => $row) {
            $lines[] = "| {$label} | " . self::us($row['median_us']) . ' | ' . self::us($row['p95_us']) . " | {$row['n']} | "
                . self::cell($row['detail'] ?? '') . ' |';
        }
        return implode("\n", $lines) . "\n";
    }

    /** Microseconds as a person reads them: two decimals below 10, one below 1000, none above. */
    public static function us(float $us): string
    {
        return match (true) {
            $us < 10 => number_format($us, 2),
            $us < 1000 => number_format($us, 1),
            default => number_format($us, 0),
        };
    }

    /** Text made safe for one cell of a Markdown table: a pipe escaped, a line break a space. */
    public static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\|', ' '], $text);
    }
}
