<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Demo;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\Repositories\FileRuleSource;
use LogicTapcraft\Services\DataSourceService;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\LogicTapcraftService;
use Psr\Log\LoggerInterface;

/**
 * Acme Solar with no browser: what happens when a lender is picked for a solar loan application, run by the PHP engine,
 * once per case in the page module's cases.json (bin/logictapcraft-demo prints them).
 *
 * It follows the server-side flow a host would: load the data first, through DataSourceService (the application, the
 * lender picked, the battery bank on the application, the person signed in), then evaluate the Tap Rules and act on the answer. It reads
 * files alone: the rules through FileRuleSource, the data through FileDataSource.
 */
final class SolarDemo
{
    /** The page module's folder, in the package's public/ folder. */
    public const string MODULE = 'demo/solar-application';

    /** @var array<string, mixed> the module's module.json: its tap, its page and its sources */
    private readonly array $module;

    /** @var list<array<string, mixed>> the Tap Rules, in sequence order */
    private readonly array $rules;

    private readonly DataSourceService $dataSources;

    private readonly DateTimeImmutable $today;

    /**
     * @param string $public the package's public/ folder
     * @param list<array<string, mixed>>|null $rules the Tap Rules as another store serves them (the module's own by default)
     */
    public function __construct(
        private readonly string $public,
        private readonly LoggerInterface $logger,
        ?DateTimeImmutable $now = null,
        ?array $rules = null,
    ) {
        $this->module = self::module($public);
        ['type' => $type, 'area' => $area] = $this->module['tap'];
        $this->rules = $rules ?? (new FileRuleSource("$public/" . self::MODULE . '/rules.json'))->tapRules($type, $area);
        $utc = new DateTimeZone('UTC');
        $this->today = ($now ?? new DateTimeImmutable('now', $utc))->setTimezone($utc)->setTime(0, 0);
        $this->dataSources = new DataSourceService($logger);
        foreach (self::sources($public, "$public/demo/data") as $source) {
            $this->dataSources->register($source);
        }
    }

    /**
     * The page module's module.json: its tap, its page and its sources.
     *
     * @param string $public the package's public/ folder
     * @return array<string, mixed>
     */
    public static function module(string $public): array
    {
        return self::json("$public/" . self::MODULE . '/module.json');
    }

    /**
     * The demo's data sources, as its page module declares them, in loading order, read from a folder: each a FileDataSource
     * of one file, <name>.json, that holds the source's records by key and answers the one a request names. Nothing is
     * cached (TTL 0), so a file edited by hand is read at once. A host playing the demo passes its own copy of the files.
     *
     * @param string $public the package's public/ folder
     * @param string $folder where the <name>.json files are
     * @return list<DataSourceInterface>
     */
    public static function sources(string $public, string $folder): array
    {
        return array_map(
            static fn(array $source): DataSourceInterface => new FileDataSource($source['name'], $folder, "{$source['name']}.json", 0, recordKey: 'foreign_key'),
            self::module($public)['sources'],
        );
    }

    /** @return array{type: string, area: string, rules: int, cases: int, today: string} */
    public function about(): array
    {
        return [...$this->module['tap'], 'rules' => count($this->rules), 'cases' => count($this->cases()), 'today' => $this->today->format('Y-m-d')];
    }

    /** @return list<array<string, mixed>> cases.json's cases: label, lender, user, changes and expect */
    public function cases(): array
    {
        return self::json("$this->public/" . self::MODULE . '/cases.json')['cases'];
    }

    /**
     * Every case, run.
     *
     * @return list<array{label: string, data: array<string, mixed>, result: array<string, mixed>}>
     */
    public function runAll(): array
    {
        return array_map(fn(array $case): array => ['label' => $case['label'], ...$this->run($case['lender'], $case['changes'] ?? [], $case['user'] ?? null)], $this->cases());
    }

    /**
     * A lender picked: the data loaded, the changes made to it, the Tap Rules evaluated.
     *
     * @param array<string, mixed> $changes a data path => its value; {"days_ago": 45} is that date, counted from today
     * @param string|null $user who is signed in, by their key in the staff directory; the module's own when null
     * @return array{data: array<string, mixed>, result: array<string, mixed>}
     */
    public function run(string $lender, array $changes = [], ?string $user = null): array
    {
        $data = ['page' => [...$this->module['page'], 'lender' => $lender, ...($user === null ? [] : ['user' => $user])]];
        foreach ($this->module['sources'] as ['name' => $name, 'key' => $key]) {
            $record = $this->dataSources->load($name, ['foreign_key' => (string) self::path($data, $key)]);
            // As arrays all the way down, so a change can be made at its path.
            $data[$name] = json_decode(json_encode($record, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
            foreach ($changes as $path => $value) {
                if (str_starts_with($path, "$name.")) {
                    $this->change($data, $path, $value);
                }
            }
        }
        $result = (new LogicTapcraftService(new EvaluationMethod($this->logger, $this->today), $this->logger, $this->rules, $data,
            where: $this->module['tap'], loaded: array_column($this->module['sources'], 'name')))->runEvaluation();
        return ['data' => $data, 'result' => $result];
    }

    /**
     * What a result shows of what a case expects: whether it goes through, what decided it, and every rule and sub-rule
     * that stops it or warns, by sequence.
     *
     * @param array<string, mixed> $result
     * @return array{success: bool, conclusion_by: int|float|string|null, stops: list<int|float>, warns: list<int|float>}
     */
    public static function outcomeOf(array $result): array
    {
        return [
            'success' => $result['success'],
            'conclusion_by' => $result['conclusion_by'],
            'stops' => array_column(self::failed($result, 'RESTRICT'), 'sequence'),
            'warns' => array_column(self::failed($result, 'WARN'), 'sequence'),
        ];
    }

    /**
     * The runs as text, for a terminal: each with everything to fix, not only the first.
     *
     * @param list<array{label: string, data: array<string, mixed>, result: array<string, mixed>}> $runs
     */
    public function render(array $runs): string
    {
        $about = $this->about();
        $out = ["Logic Tapcraft demo: the {$about['type']} · {$about['area']} Tap Rules ({$about['rules']} rules), today {$about['today']} (UTC)", ''];
        foreach ($runs as $i => ['label' => $label, 'data' => $data, 'result' => $result]) {
            $stops = self::failed($result, 'RESTRICT');
            $warnings = self::failed($result, 'WARN');
            $out[] = sprintf('%d. %s', $i + 1, $label);
            $out[] = "   {$data['application']['borrower']['name']} · {$data['lender']['name']} · {$data['battery']['name']} · picked by {$data['person']['name']}";
            $out[] = $stops === []
                ? '   → goes through' . ($warnings === [] ? '' : ', with ' . self::count(count($warnings), 'warning'))
                : '   → stopped, with ' . self::count(count($stops), 'thing') . ' to fix';
            foreach ($stops as $rule) {
                $out[] = '     STOP  ' . self::plain($rule['fail'], $data);
            }
            foreach ($warnings as $rule) {
                $out[] = '     WARN  ' . self::plain($rule['warn'], $data);
            }
            foreach ($result['engine_error']['dropped'] ?? [] as $dropped) {
                $out[] = "     NOT CHECKED  rule {$dropped['rule']['sequence']}: {$dropped['message']}";
            }
            $out[] = '';
        }
        return implode(PHP_EOL, $out);
    }

    /**
     * @param array<string, mixed> $result
     * @return list<array<string, mixed>> each evaluation, and sub-rule's, that failed with this on_fail, in order
     */
    private static function failed(array $result, string $onFail): array
    {
        $all = [];
        foreach ($result['evaluations'] as $evaluation) {
            array_push($all, $evaluation, ...($evaluation['sub_rule'] ?? []));
        }
        return array_values(array_filter($all, static fn(array $e): bool => $e['passed'] === false && $e['on_fail'] === $onFail));
    }

    /**
     * A message as a terminal shows it: its words without its HTML, and each {{ path }} the value the rules read there, on
     * one line and 80 characters at most; "(not given)" when it is missing, blank, or not text or a number. The page's
     * evaluation-message.js shows the same words.
     *
     * @param array<string, mixed> $data
     */
    private static function plain(string $message, array $data): string
    {
        $words = html_entity_decode(strip_tags((string) preg_replace('~<(script|style)\b.*?</\1>~is', '', $message)), ENT_QUOTES | ENT_HTML5);
        return (string) preg_replace_callback('~\{\{\s*([\w.-]+)\s*\}\}~', static function (array $m) use ($data): string {
            $value = self::path($data, $m[1]);
            $said = is_string($value) || is_int($value) || is_float($value) ? trim((string) preg_replace('~\s+~u', ' ', (string) $value)) : '';
            return $said === '' ? '(not given)' : (string) preg_replace('~^(.{79}).{2,}$~Dus', '$1…', $said);
        }, $words);
    }

    private static function count(int $n, string $noun): string
    {
        return "$n $noun" . ($n === 1 ? '' : 's');
    }

    /** @param array<string, mixed> $data */
    private function change(array &$data, string $path, mixed $value): void
    {
        $at = &$data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($at) || !array_key_exists($part, $at)) {
                throw new InvalidArgumentException("SolarDemo: a case changes $path, which the data does not hold.");
            }
            $at = &$at[$part];
        }
        $daysAgo = is_array($value) ? ($value['days_ago'] ?? null) : null;
        $at = is_int($daysAgo) ? $this->today->modify(sprintf('%+d days', -$daysAgo))->format('Y-m-d') : $value;
    }

    /** @param array<string, mixed> $data */
    private static function path(array $data, string $path): mixed
    {
        return array_reduce(explode('.', $path), static fn(mixed $at, string $part): mixed => is_array($at) ? ($at[$part] ?? null) : null, $data);
    }

    /** @return array<string, mixed> */
    private static function json(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data)) {
            throw new InvalidArgumentException("SolarDemo: '$file' is not a readable JSON object.");
        }
        return $data;
    }
}
