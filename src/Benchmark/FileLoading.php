<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Benchmark;

use InvalidArgumentException;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\Repositories\JsonFileRuleRepository;

/**
 * What the package's file store and file data sources cost (vendor/bin/logictapcraft-benchmark files), on data
 * built for the run in a folder the caller gives and removes. The sizes are the ones measured while each was
 * tuned: a rule file of 500 rules with 50 revisions each (about 10 MB), a JSON data source of 20,000 records
 * (about 9 MB) and a CSV one of 10,000 rows (about 0.5 MB).
 *
 * A new store or source each call pays the whole decode; one kept pays it once, until the file changes.
 */
final class FileLoading
{
    /** The sizes of the data built: rules in the store, revisions a rule, JSON records, CSV rows. */
    public const array SIZES = ['rules' => 500, 'revisions' => 50, 'records' => 20000, 'rows' => 10000];

    /**
     * @param Timing $slow for a call that reads a whole file
     * @param Timing $fast for a call that reads what is kept
     * @param array{rules: int, revisions: int, records: int, rows: int} $sizes rules a multiple of 10, so the store holds whole sets
     */
    public function __construct(
        private readonly Timing $slow,
        private readonly Timing $fast,
        private readonly array $sizes = self::SIZES,
    ) {
        if ($sizes['rules'] < 10 || $sizes['rules'] % 10 !== 0 || $sizes['revisions'] < 0 || $sizes['records'] < 1 || $sizes['rows'] < 1) {
            throw new InvalidArgumentException('FileLoading: rules a multiple of 10, revisions 0 or more, records and rows 1 or more');
        }
    }

    /**
     * A row for each thing timed, its detail beside it.
     *
     * @param string $work an empty folder the data is built in
     * @return array<string, array{n: int, median_us: float, p95_us: float, per_second: int, detail: string}>
     */
    public function rows(string $work): array
    {
        if (!is_dir($work) || !is_writable($work) || (scandir($work) ?: []) !== ['.', '..']) {
            throw new InvalidArgumentException("FileLoading: {$work} is not an empty, writable folder");
        }
        ['rules' => $count, 'revisions' => $revisions, 'records' => $records, 'rows' => $csvRows] = $this->sizes;
        $mb = static fn(string $file): string => number_format(filesize($file) / 1e6, 1) . ' MB';
        $rows = [];

        // The rule file store: rules in sets of 10, each with its revisions in the history, as that many saves leave it.
        $store = "{$work}/rules.json";
        $seed = new JsonFileRuleRepository($store);
        for ($n = 1; $n <= $count; $n++) {
            $seed->save(['active' => 1, 'type' => 'LTC_BENCHMARK', 'area' => 'A' . intdiv($n - 1, 10), 'sequence' => ($n - 1) % 10 + 1,
                'target' => ['d.n'], 'operator_name' => 'num_>', 'criteria' => '[5]', 'sub_rule' => null, 'on_fail' => 'RESTRICT',
                'on_pass' => 'CONTINUE', 'reaction' => null, 'pass' => 'p', 'fail' => 'f', 'warn' => null, 'description' => null], 'benchmark');
        }
        $file = json_decode((string) file_get_contents($store), true, 512, JSON_THROW_ON_ERROR);
        foreach ($file['rows'] as $row) {
            for ($i = 0; $i < $revisions; $i++) {
                $file['history'][] = ['history_id' => $file['next_history_id']++, 'kind' => 'revision'] + $row;
            }
        }
        file_put_contents($store, json_encode($file, JSON_THROW_ON_ERROR));
        $last = 'A' . (intdiv($count, 10) - 1);
        clearstatcache();

        $rows['file store: a set of 10, a new store each read'] = $this->row($this->slow, static fn(): array => (new JsonFileRuleRepository($store))
            ->tapRules('LTC_BENCHMARK', $last), number_format($count) . " rules, {$revisions} revisions each, {$mb($store)}");
        $kept = new JsonFileRuleRepository($store);
        $rows['file store: a set of 10, one store kept'] = $this->row($this->slow, static fn(): array => $kept->tapRules('LTC_BENCHMARK', $last),
            'what it last read is kept, keyed by the file\'s hash');
        $rows['file store: one save into that file'] = $this->row($this->slow, static function () use ($kept): void {
            $rule = $kept->tapRules('LTC_BENCHMARK', 'A0')[0];
            $rule['pass'] = 'p' . random_int(0, PHP_INT_MAX);
            $kept->save($rule, 'benchmark');
        }, 'a revision written, the file rewritten');

        // A JSON data source, read one record at a time by its key.
        mkdir("{$work}/sources");
        $data = [];
        for ($i = 0; $i < $records; $i++) {
            $data["e{$i}"] = ['name' => "Employee {$i}", 'office' => 'north', 'hired' => '2020-01-01',
                'balance' => ['vacation' => 12.5, 'sick' => 4], 'tags' => ['a', 'b'], 'notes' => str_repeat('x', 300)];
        }
        file_put_contents("{$work}/sources/employee.json", json_encode($data, JSON_THROW_ON_ERROR));
        unset($data);
        $rows['file data source: one record, a new source each fetch'] = $this->row($this->slow, static fn(): array => (new FileDataSource(
            'employee', "{$work}/sources", 'employee.json', recordKey: 'foreign_key'))->fetch(['foreign_key' => 'e0']),
            number_format($records) . " records, {$mb("{$work}/sources/employee.json")}: the whole file decoded");
        $source = new FileDataSource('employee', "{$work}/sources", 'employee.json', recordKey: 'foreign_key');
        $rows['file data source: one record, one source kept'] = $this->row($this->fast, static fn(): array => $source
            ->fetch(['foreign_key' => 'e' . random_int(0, $records - 1)]), 'the decoded file kept by its bytes\' hash');

        // A CSV data source, quoted fields and an accent in each.
        $csv = "id,name,office,total,notes\n";
        for ($i = 0; $i < $csvRows; $i++) {
            $csv .= "e{$i},\"Employee {$i}, café\",north," . ($i * 3) . ",a short note\n";
        }
        file_put_contents("{$work}/sources/staff.csv", $csv);
        $rows['file data source: a ' . number_format($csvRows) . '-row CSV, parsed'] = $this->row($this->slow, static fn(): array => (new FileDataSource(
            'staff', "{$work}/sources", 'staff.csv'))->fetch([]), "{$mb("{$work}/sources/staff.csv")}, the package's own parser");

        return $rows;
    }

    /**
     * @param callable(): mixed $call
     * @return array{n: int, median_us: float, p95_us: float, per_second: int, detail: string}
     */
    private function row(Timing $timing, callable $call, string $detail): array
    {
        return Stats::summary($timing->sample($call)) + ['detail' => $detail];
    }
}
