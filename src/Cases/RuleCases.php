<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Cases;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\LogicTapcraftService;
use LogicTapcraft\Services\Values;
use JsonException;
use Psr\Log\NullLogger;
use stdClass;

/**
 * Your rules, tested from their files: a rules folder read as Tap Rules with their cases, each case run
 * on its whole set and held to what it expects and to its full result, recorded once. vendor/bin/logictapcraft-cases
 * runs it (RuleCasesCommand); public/testing/ruleCases.js runs the same files through the JS engine.
 *
 *     rules/
 *     ├── APPROVED-01-max-amount/rule_definition.json           one folder per rule, as you deliver it
 *     ├── cases/STATUS/APPROVED.json                          the set's cases
 *     └── results/STATUS/APPROVED.json                        every case's full result, recorded
 *
 * A set is every rule folder of one (type, area), in sequence order, each switched on: the set as it
 * will run once every rule in it is live. A cases file is {"today": "YYYY-MM-DD", "cases": [...]}, each
 * case {name, rule?, scenario?, today?, data_sources, unavailable?, expect, page?}: expect is the verdict
 * (success, conclusion_by), passed per rule evaluated, the reason of each rule that dropped out, and the
 * reactions triggered as "<seq> <on_condition> <action> [<scope>] [<ids>]" (a script's ids left out).
 * A results file holds each case's whole result, written by record mode (LOGICTAPCRAFT_CASES_RECORD=1) and
 * reviewed as code: a change to any rule, message or reaction shows in its diff.
 */
final class RuleCases
{
    /** The environment variable that switches record mode on: LOGICTAPCRAFT_CASES_RECORD=1. */
    public const string RECORD = 'LOGICTAPCRAFT_CASES_RECORD';

    /** The keys a case may hold, in order; name, data_sources and expect are required. */
    public const array CASE_KEYS = ['name', 'rule', 'scenario', 'today', 'data_sources', 'unavailable', 'expect', 'page'];

    /** What a case's expect holds, in this order. */
    public const array EXPECT_KEYS = ['success', 'conclusion_by', 'passed', 'dropped', 'reactions'];

    private const string CASES = 'cases';
    private const string RESULTS = 'results';
    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRETTY_PRINT;

    /**
     * Each set, by its name ("TYPE · AREA"): its rules in sequence order (switched on), the folder of
     * each, and its cases (null when its cases file is missing or refused).
     *
     * @var array<string, array{type: string, area: string, rules: list<array<string, mixed>>, folders: list<string>, today: string, cases: list<array<string, mixed>>|null}>
     */
    private array $sets = [];

    /** @var list<string> */
    private array $problems = [];

    private function __construct(private readonly string $folder)
    {
    }

    /** Reads a rules folder: its rule folders, its cases/ and its results/. */
    public static function fromFolder(string $folder): self
    {
        $cases = new self(rtrim($folder, '/'));
        if (!is_dir($cases->folder)) {
            $cases->problems[] = "{$folder}: no such folder";
            return $cases;
        }
        $cases->readRules();
        $cases->readCases();
        ksort($cases->sets);
        return $cases;
    }

    /** @return list<string> every way the folder breaks the layout, one line each; none when it holds */
    public function problems(): array
    {
        return $this->problems;
    }

    /** @return list<string> every set's name, "TYPE · AREA", sorted */
    public function sets(): array
    {
        return array_keys($this->sets);
    }

    /** @return list<array<string, mixed>> the set's rules in sequence order, each switched on (none when there is no such set) */
    public function rules(string $set): array
    {
        return $this->sets[$set]['rules'] ?? [];
    }

    /** @return list<array<string, mixed>> the set's cases, as its cases file holds them (none when it has none) */
    public function cases(string $set): array
    {
        return $this->sets[$set]['cases'] ?? [];
    }

    /**
     * One case's result: its set, run through the PHP engine on the case's data at its today (noon UTC),
     * the sources it names unavailable, $handlers handed each triggered call.
     *
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $handlers
     * @return array<string, mixed>
     */
    public function result(string $set, string $name, array $handlers = []): array
    {
        return $this->decision($set, $name, $handlers)();
    }

    /**
     * One case's decision, ready to make: each call builds the engine over the set and the case's data and
     * evaluates, as result() does. vendor/bin/logictapcraft-benchmark times it.
     *
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $handlers
     * @return Closure(): array<string, mixed>
     */
    public function decision(string $set, string $name, array $handlers = []): Closure
    {
        $theSet = $this->sets[$set];
        $case = $this->find($set, $name);
        $today = (string) ($case['today'] ?? $theSet['today']);
        $now = new DateTimeImmutable(preg_match('/^\d{4}-\d{2}-\d{2}$/D', $today) === 1 ? "{$today}T12:00:00Z" : $today, new DateTimeZone('UTC'));
        $unavailable = array_map(static fn(string $reason): array => ['reason' => $reason], (array) ($case['unavailable'] ?? []));
        $sources = (array) $case['data_sources'];
        $logger = new NullLogger();
        return static fn(): array => (new LogicTapcraftService(new EvaluationMethod($logger, $now), $logger, $theSet['rules'], $sources,
            $handlers, $unavailable, ['type' => $theSet['type'], 'area' => $theSet['area']]))->runEvaluation();
    }

    /**
     * What a result shows of what a case's expect states: the verdict, passed per rule evaluated, the
     * reason of each rule dropped, and each reaction triggered as one line.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function expectOf(array $result): array
    {
        return [
            'success' => $result['success'],
            'conclusion_by' => $result['conclusion_by'],
            'passed' => array_map(static fn(array $e): bool => $e['passed'], $result['evaluations']),
            'dropped' => array_map(static fn(array $d): string => $d['reason'], $result['engine_error']['dropped'] ?? []),
            'reactions' => array_map(self::reactionLine(...), $result['reactions']),
        ];
    }

    /**
     * A triggered reaction as one line: "<seq> <on_condition> <action> [<scope>] [<ids>]", a script's ids
     * (its code) left out.
     *
     * @param array<string, mixed> $reaction
     */
    public static function reactionLine(array $reaction): string
    {
        return implode(' ', array_filter([
            Values::string($reaction['sequence']), $reaction['on_condition'], $reaction['action'], $reaction['scope'] ?? null,
            $reaction['action'] === 'script' ? null : implode(',', $reaction['ids']),
        ], static fn(?string $part): bool => $part !== null));
    }

    /** @return array<string, mixed> the case's expect */
    public function expect(string $set, string $name): array
    {
        return $this->find($set, $name)['expect'];
    }

    /**
     * The set's results file as record mode writes it, from these results (case name => result or null):
     * each case's name and whole result, the call receipts lifted out beside it (one per reaction, null
     * for one with none; left out when no reaction has any). Two spaces a level, as the JS
     * check writes JSON.
     *
     * @param array<string, array<string, mixed>|null> $results
     */
    public function resultsFile(string $set, array $results): string
    {
        $entries = [];
        foreach ($this->cases($set) as $case) {
            $entries[] = self::entry($case['name'], $results[$case['name']]);
        }
        return self::encode(['set' => $set, 'cases' => $entries]) . "\n";
    }

    /** The set's results file's path. */
    public function resultsPath(string $set): string
    {
        ['type' => $type, 'area' => $area] = $this->sets[$set];
        return "{$this->folder}/" . self::RESULTS . "/{$type}/{$area}.json";
    }

    /** The set's results file as recorded, or null when there is none. */
    public function recorded(string $set): ?string
    {
        $path = $this->resultsPath($set);
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /**
     * The cases whose whole result is not the one recorded, by name: each recorded entry and the one
     * reached, as the results file writes them. A case with no recorded entry is named with null.
     *
     * @param array<string, array<string, mixed>|null> $results
     * @return array<string, array{recorded: ?string, reached: string}>
     */
    public function changed(string $set, array $results): array
    {
        $recorded = [];
        try {
            $file = json_decode((string) $this->recorded($set), true, 512, JSON_THROW_ON_ERROR);
            foreach ((array) ($file['cases'] ?? []) as $entry) {
                $recorded[(string) ($entry['name'] ?? '')] = self::encode($entry);
            }
        } catch (JsonException) {
            // An unreadable record holds no entry: every case is named as changed.
        }
        $changed = [];
        foreach ($this->cases($set) as $case) {
            $reached = self::encode(json_decode(self::encode(self::entry($case['name'], $results[$case['name']])), true, 512, JSON_THROW_ON_ERROR));
            if (($recorded[$case['name']] ?? null) !== $reached) {
                $changed[$case['name']] = ['recorded' => $recorded[$case['name']] ?? null, 'reached' => $reached];
            }
        }
        return $changed;
    }

    /** The three checks, by name, in the order they run: the PHPUnit case's tests, the JS check's report. */
    public const array CHECKS = ['theRulesFolderHoldsEachSetAndItsCases', 'everyCaseReachesItsExpect', 'everyCaseReachesItsRecordedResult'];

    /** What a check that runs cases says when the folder breaks its layout. */
    public const string BROKEN = 'The rules folder breaks its layout: theRulesFolderHoldsEachSetAndItsCases says how';

    /**
     * Every case's result, by set and then by case name, $handlers handed each triggered call.
     *
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $handlers
     * @return array<string, array<string, array<string, mixed>|null>>
     */
    public function results(array $handlers = []): array
    {
        $results = [];
        foreach ($this->sets() as $set) {
            foreach ($this->cases($set) as $case) {
                $results[$set][$case['name']] = $this->result($set, $case['name'], $handlers);
            }
        }
        return $results;
    }

    /** @return array{check: string, status: string, message: string} the folder holds each set and its cases, and nothing else */
    public function layoutCheck(): array
    {
        return self::check(self::CHECKS[0], $this->problems === [] ? '' : "The rules folder breaks its layout:\n" . implode("\n", $this->problems));
    }

    /**
     * @param array<string, array<string, array<string, mixed>|null>> $results results()
     * @return array{check: string, status: string, message: string} every case reaches its expect
     */
    public function expectCheck(array $results): array
    {
        if ($this->problems !== []) {
            return self::check(self::CHECKS[1], self::BROKEN);
        }
        $missed = [];
        foreach ($this->sets() as $set) {
            foreach ($this->cases($set) as $case) {
                $reached = self::expectOf($results[$set][$case['name']]);
                if ($reached !== $case['expect']) {
                    $missed[] = "{$set} › {$case['name']}:\n  expected " . self::shown($case['expect']) . "\n  reached  " . self::shown($reached);
                }
            }
        }
        return self::check(self::CHECKS[1], $missed === [] ? '' : count($missed) . " case(s) did not reach their expect:\n" . implode("\n", $missed));
    }

    /**
     * Every case's whole result is the one recorded, to the byte. With $record, writes each set's results
     * file instead (record mode), naming each in $recorded; it still fails on a broken folder,
     * and on a file it could not write.
     *
     * @param array<string, array<string, array<string, mixed>|null>> $results results()
     * @param list<string> $recorded the results files written, filled in record mode
     * @return array{check: string, status: string, message: string}
     */
    public function recordCheck(array $results, bool $record = false, array &$recorded = []): array
    {
        if ($this->problems !== []) {
            return self::check(self::CHECKS[2], self::BROKEN);
        }
        $changed = [];
        $unwritten = [];
        foreach ($this->sets() as $set) {
            $file = $this->resultsFile($set, $results[$set] ?? []);
            if ($record) {
                if ($this->record($set, $file)) {
                    $recorded[] = $this->resultsPath($set);
                } else {
                    $unwritten[] = "{$set}: " . $this->resultsPath($set);
                }
                continue;
            }
            if ($this->recorded($set) === null) {
                $changed[] = "{$set}: nothing recorded at " . $this->resultsPath($set) . ': run once with ' . self::RECORD . '=1 and review what it writes';
                continue;
            }
            $differs = $this->changed($set, $results[$set] ?? []);
            foreach ($differs as $name => ['recorded' => $was, 'reached' => $reached]) {
                $changed[] = "{$set} › {$name}: " . ($was === null ? "nothing recorded\n" : "recorded\n{$was}\n  reached\n") . $reached;
            }
            if ($differs === [] && $this->recorded($set) !== $file) {
                $changed[] = "{$set}: " . $this->resultsPath($set) . ' holds its cases in another order, or more: record it again';
            }
        }
        if ($unwritten !== []) {
            return self::check(self::CHECKS[2], "Results files that could not be written (is the folder read-only?):\n" . implode("\n", $unwritten));
        }
        return self::check(self::CHECKS[2], $changed === [] ? '' : 'Results that are not the ones recorded (a change on purpose: record again with '
            . self::RECORD . "=1 and review the diff):\n" . implode("\n", $changed));
    }

    /**
     * Every check, as the JS check reports them: {ok, checks: [{check, status, message}], recorded}. With
     * $record, each set's results file is written (recorded: their paths); every expect is still checked.
     *
     * @param array<string, callable(array<string, mixed>, array<string, mixed>): void> $handlers
     * @return array{ok: bool, checks: list<array{check: string, status: string, message: string}>, recorded: list<string>}
     */
    public function report(array $handlers = [], bool $record = false): array
    {
        $results = $this->problems === [] ? $this->results($handlers) : [];
        $recorded = [];
        $checks = [$this->layoutCheck(), $this->expectCheck($results), $this->recordCheck($results, $record, $recorded)];
        return ['ok' => array_filter($checks, static fn(array $c): bool => $c['status'] !== 'pass') === [], 'checks' => $checks, 'recorded' => $recorded];
    }

    /**
     * The report as lines to print, as the JS check's formatReport() prints them: each check, then the verdict.
     *
     * @param array{ok: bool, checks: list<array{check: string, status: string, message: string}>} $report
     */
    public static function formatReport(array $report): string
    {
        $failed = count(array_filter($report['checks'], static fn(array $c): bool => $c['status'] === 'fail'));
        $total = count($report['checks']);
        $lines = array_map(static fn(array $c): string => ($c['status'] === 'pass' ? '✔' : '✘') . " {$c['check']}"
            . ($c['message'] === '' ? '' : ": {$c['message']}"), $report['checks']);
        $lines[] = $report['ok'] ? "RULE CASES OK ({$total} of {$total} passed)" : "RULE CASES FAILED: {$failed} of {$total} checks";
        return implode("\n", $lines);
    }

    /** @return array{check: string, status: string, message: string} a check: passed when it has nothing to say */
    private static function check(string $name, string $message): array
    {
        return ['check' => $name, 'status' => $message === '' ? 'pass' : 'fail', 'message' => $message];
    }

    private static function shown(mixed $value): string
    {
        return (string) Values::json($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Whether record mode is on: LOGICTAPCRAFT_CASES_RECORD=1. It writes the record; it never skips a check. */
    public static function recording(): bool
    {
        return getenv(self::RECORD) === '1';
    }

    /** Writes the set's results file (record mode): false when it could not be written. */
    public function record(string $set, string $file): bool
    {
        $path = $this->resultsPath($set);
        // Silenced: a disk that refuses is answered false, and recordCheck() names the file.
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0777, true)) {
            return false;
        }
        return @file_put_contents($path, $file) === strlen($file);
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private static function entry(string $name, array $result): array
    {
        $handled = [];
        foreach ($result['reactions'] as $i => $reaction) {
            $handled[] = $reaction['handled'] ?? null;
            unset($result['reactions'][$i]['handled']);
        }
        return array_filter($handled, static fn(mixed $h): bool => $h !== null) === []
            ? ['name' => $name, 'result' => $result]
            : ['name' => $name, 'result' => $result, 'handled' => $handled];
    }

    /**
     * JSON with two spaces a level: a string's line break is \n, so every line starts with indentation alone.
     * Its numbers in their shortest form whatever the host's serialize_precision (Values::json()): 5.1 is 5.1.
     */
    private static function encode(mixed $value): string
    {
        return (string) preg_replace_callback('/^( +)/m', static fn(array $m): string => substr($m[1], strlen($m[1]) / 2), (string) Values::json($value, self::JSON));
    }

    /** @return array<string, mixed> */
    private function find(string $set, string $name): array
    {
        foreach ($this->cases($set) as $case) {
            if ($case['name'] === $name) {
                return $case;
            }
        }
        throw new \InvalidArgumentException("{$set} has no case named " . json_encode($name, JSON_UNESCAPED_UNICODE));
    }

    /** Every rule folder: a folder beside cases/ and results/ holding a rule_definition.json. */
    private function readRules(): void
    {
        $sequences = [];
        $folders = array_values(array_filter((array) scandir($this->folder), fn(string $f): bool => $f[0] !== '.'
            && !in_array($f, [self::CASES, self::RESULTS], true) && is_dir("{$this->folder}/{$f}")));
        foreach ($folders as $folder) {
            $file = "{$this->folder}/{$folder}/rule_definition.json";
            if (!is_file($file)) {
                $this->problems[] = "{$folder}/: no rule_definition.json (a rules folder holds rule folders, cases/ and results/)";
                continue;
            }
            try {
                // Objects kept, as FileRuleSource reads a rule and JSON.parse does: {} is never an empty list.
                $rule = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                $this->problems[] = "{$folder}/rule_definition.json: not JSON ({$e->getMessage()})";
                continue;
            }
            $rule = $rule instanceof \stdClass ? get_object_vars($rule) : [];
            $type = $rule['type'] ?? null;
            $area = $rule['area'] ?? null;
            $sequence = $rule['sequence'] ?? null;
            if (!self::isName($type) || !self::isName($area) || !is_int($sequence) || $sequence < 1) {
                $this->problems[] = "{$folder}/rule_definition.json: names no type, area and sequence (text, text, a whole number from 1)";
                continue;
            }
            $set = "{$type} · {$area}";
            if (isset($sequences[$set][$sequence])) {
                $this->problems[] = "{$set}: {$sequences[$set][$sequence]}/ and {$folder}/ both hold sequence {$sequence}";
                continue;
            }
            $sequences[$set][$sequence] = $folder;
            $this->sets[$set] ??= ['type' => $type, 'area' => $area, 'rules' => [], 'folders' => [], 'today' => '', 'cases' => null];
            $rule['active'] = 1;   // the set as it will run once every rule in it is live
            $this->sets[$set]['rules'][$sequence] = $rule;
            $this->sets[$set]['folders'][$sequence] = $folder;
        }
        foreach ($this->sets as $set => $theSet) {
            ksort($theSet['rules']);
            ksort($theSet['folders']);
            $this->sets[$set]['rules'] = array_values($theSet['rules']);
            $this->sets[$set]['folders'] = array_values($theSet['folders']);
        }
    }

    /** Every cases file, cases/<TYPE>/<AREA>.json, against the sets: one each, no more. */
    private function readCases(): void
    {
        $files = glob("{$this->folder}/" . self::CASES . '/*/*.json') ?: [];
        $seen = [];
        foreach ($files as $path) {
            $type = basename(dirname($path));
            $area = basename($path, '.json');
            $set = "{$type} · {$area}";
            $rel = self::CASES . "/{$type}/{$area}.json";
            $seen[$set] = true;
            if (!isset($this->sets[$set])) {
                $this->problems[] = "{$rel}: no rule folder is {$set}";
                continue;
            }
            $this->readCasesFile($set, $rel, (string) file_get_contents($path));
        }
        foreach (array_keys($this->sets) as $set) {
            if (!isset($seen[$set])) {
                ['type' => $type, 'area' => $area] = $this->sets[$set];
                $this->problems[] = "{$set}: no cases file, " . self::CASES . "/{$type}/{$area}.json";
            }
        }
    }

    private function readCasesFile(string $set, string $rel, string $json): void
    {
        try {
            $file = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            // The data again, decoded as objects: {} stays an object, as the engine reads it in the browser.
            $asObjects = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->problems[] = "{$rel}: not JSON ({$e->getMessage()})";
            return;
        }
        if (!is_array($file) || array_keys($file) !== ['today', 'cases'] || !self::isToday($file['today'])
            || !is_array($file['cases']) || $file['cases'] === [] || !array_is_list($file['cases'])) {
            $this->problems[] = "{$rel}: is {\"today\": \"YYYY-MM-DD\", \"cases\": [one case or more]}";
            return;
        }
        $cases = [];
        $names = [];
        $before = count($this->problems);
        foreach ($file['cases'] as $i => $case) {
            $where = "{$rel} case " . ($i + 1);
            if (!is_array($case) || array_is_list($case)) {
                $this->problems[] = "{$where}: is an object";
                continue;
            }
            $unknown = array_diff(array_keys($case), self::CASE_KEYS);
            if ($unknown !== []) {
                $this->problems[] = "{$where}: holds " . implode(', ', $unknown) . ' (a case takes ' . implode(', ', self::CASE_KEYS) . ')';
            }
            $name = $case['name'] ?? null;
            if (!is_string($name) || trim($name) === '') {
                $this->problems[] = "{$where}: has no name";
                continue;
            }
            $where = "{$rel} " . json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (isset($names[$name])) {
                $this->problems[] = "{$where}: two cases share the name";
            }
            $names[$name] = true;
            if (!($asObjects->cases[$i]->data_sources ?? null) instanceof stdClass) {
                $this->problems[] = "{$where}: data_sources is an object, each source => its data";
            }
            if (array_key_exists('unavailable', $case) && (!is_array($case['unavailable']) || array_is_list($case['unavailable'])
                || array_filter($case['unavailable'], 'is_string') !== $case['unavailable'])) {
                $this->problems[] = "{$where}: unavailable is an object, each source => the reason it could not be loaded";
            }
            if (array_key_exists('today', $case) && !self::isToday($case['today'])) {
                $this->problems[] = "{$where}: today is YYYY-MM-DD or an ISO instant";
            }
            if (array_key_exists('rule', $case) && !in_array($case['rule'], $this->sets[$set]['folders'], true)) {
                $this->problems[] = "{$where}: rule names no rule folder of {$set}";
            }
            if (array_key_exists('scenario', $case) && (!array_key_exists('rule', $case) || !is_int($case['scenario']) || $case['scenario'] < 1)) {
                $this->problems[] = "{$where}: scenario is a whole number from 1, beside the rule it is a scenario of";
            }
            if (!is_array($case['expect'] ?? null) || array_keys($case['expect']) !== self::EXPECT_KEYS) {
                $this->problems[] = "{$where}: expect holds " . implode(', ', self::EXPECT_KEYS) . ', in that order';
            }
            $case['data_sources'] = (array) ($asObjects->cases[$i]->data_sources ?? []);
            $cases[] = $case;
        }
        if (count($this->problems) === $before) {
            $this->sets[$set]['today'] = $file['today'];
            $this->sets[$set]['cases'] = $cases;
        }
    }

    private static function isName(mixed $value): bool
    {
        return is_string($value) && $value !== '' && trim($value) === $value && !str_contains($value, '/');
    }

    private static function isToday(mixed $value): bool
    {
        return is_string($value) && (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/D', $value) === 1);
    }
}
