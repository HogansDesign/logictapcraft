<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace SwitchCraft\Demo;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use SwitchCraft\DataSources\DataSourceInterface;
use SwitchCraft\DataSources\FileDataSource;
use SwitchCraft\Exceptions\DataSourceException;
use SwitchCraft\Repositories\FileRuleSource;
use SwitchCraft\Services\DataSourceService;
use SwitchCraft\Services\EvaluationMethod;
use SwitchCraft\Services\SwitchCraftService;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * The demo with no browser: the same Time Off Request rules and data as the page, run by the PHP
 * engine, one request per case in cases.json (bin/switchcraft-demo prints them).
 *
 * It follows the server-side flow a host would: load the data first, through DataSourceService
 * (the signed-in employee's record from page.user, then that office's policy and holidays), then evaluate
 * the rule set and act on the answer. Reactions are the page's; the PHP port has none.
 */
final class HeadlessDemo
{
    /** @var array<string, mixed> the page module's module.json: its form, sources and rule set */
    private readonly array $config;

    /** @var list<array<string, mixed>> the demo rules: the form's active rules, in definition form */
    private readonly array $rules;

    /** @var list<array{label: string, request: array<string, string>}> */
    private readonly array $cases;

    private readonly DataSourceService $dataSources;

    private readonly DateTimeImmutable $today;

    /**
     * @param string $demo the package's public/demo/ folder (its form is the module demo.json names)
     */
    public function __construct(
        string $demo,
        private readonly LoggerInterface $logger,
        ?DateTimeImmutable $now = null,
    ) {
        $config = self::module($demo);
        $type = $config['ruleset']['type'] ?? null;
        $area = $config['ruleset']['area'] ?? null;
        $this->config = $config;
        // The demo runs on files alone: its rule set read through the package's file store, as a host
        // with no database reads its own (the engine skips a switched-off rule).
        $this->rules = (new FileRuleSource(self::rulesFile($demo)))->ruleSet((string) $type, (string) $area);
        $this->cases = self::json("$demo/cases.json")['cases'] ?? [];

        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->today = $now->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);

        $this->dataSources = new DataSourceService($logger);
        foreach (self::sources($demo, "$demo/data", fn(): DateTimeImmutable => $this->today) as $source) {
            $this->dataSources->register($source);
        }
    }

    /**
     * The demo's outside sources, as its page module declares them (module.json's sources of kind
     * loader, in loading order), read from a folder: each a FileDataSource of one file, <name>.json, that
     * holds the source's records by key, answering the one the request's key names (recordKey
     * foreign_key), TTL 0 (the files may be edited by hand), and recurring days as dates
     * (RecurringScheduleSource). The headless demo reads the package's public/demo/data/; a host playing
     * the demo passes its own copy.
     *
     * @param string $demo   the package's public/demo/ folder
     * @param string $folder where the <name>.json files are
     * @param (Closure(): DateTimeImmutable)|null $today "today", for the recurring days (now, in UTC, by default)
     * @return list<DataSourceInterface>
     */
    public static function sources(string $demo, string $folder, ?Closure $today = null): array
    {
        return array_map(
            static fn(array $s): DataSourceInterface => new RecurringScheduleSource(new FileDataSource($s['name'], $folder, "{$s['name']}.json", 0, recordKey: 'foreign_key'), $today),
            self::loadersOf(self::module($demo)),
        );
    }

    /** @return array{type: string, area: string, rules: int, cases: int, today: string} */
    public function about(): array
    {
        return [
            'type' => (string) $this->config['ruleset']['type'],
            'area' => (string) $this->config['ruleset']['area'],
            'rules' => count($this->rules),
            'cases' => count($this->cases),
            'today' => $this->today->format('Y-m-d'),
        ];
    }

    /**
     * Every case, run.
     *
     * @return list<array{label: string, request: array<string, string>, result: array<string, mixed>}>
     */
    public function runAll(): array
    {
        return array_map(fn(array $case): array => $this->run($case['label'] ?? '', $case['request'] ?? [], $case['user'] ?? null), $this->cases);
    }

    /**
     * One request: the form's defaults, overridden by the case, from the signed-in user (page.user, the
     * module's default when none is given); the data loaded; the rule set evaluated. A field whose default
     * names what it avoids (module.json's defaultAvoids, such as holidays.dates) moves past those dates
     * once the data is loaded, as the page module's does, when it holds its default or a +N: a date the
     * case writes out is kept, and next-holiday is a holiday on purpose.
     *
     * @param array<string, string> $given form field => value; start is a date, +N or next-holiday
     * @param string|null           $user  who is signed in: a key of the employee source
     * @return array{label: string, request: array<string, string>, result: array<string, mixed>} the request
     *         as evaluated (dates resolved, plus who: the signed-in employee's name from the HR record)
     */
    public function run(string $label, array $given, ?string $user = null): array
    {
        $user ??= (string) ($this->config['user']['default'] ?? '');
        $request = $this->defaults();
        foreach ($given as $field => $value) {
            $request[$field] = (string) $value;
        }
        $start = $request['start'] ?? '';
        if (preg_match('/^\+(\d+)$/D', $start, $m) === 1) {
            $request['start'] = $this->today->modify("+{$m[1]} days")->format('Y-m-d');
        }

        $data = ['page' => ['title' => (string) ($this->config['title'] ?? ''), 'user' => $user], 'request' => $request];
        // A source that can't be loaded takes out only the rules that read it.
        $unavailable = [];
        $loaded = [];
        foreach ($this->loaders() as $source) {
            $key = self::path($data, (string) $source['key']);
            $criteria = ['foreign_key' => $key === null ? '' : (string) $key];
            try {
                $data[$source['name']] = $this->dataSources->load($source['name'], $criteria);
                $loaded[] = (string) $source['name'];
            } catch (DataSourceException $e) {
                $unavailable[$source['name']] = $e->unavailable($criteria);
            }
        }

        foreach ($this->movable() as $name => $avoids) {
            $avoid = self::path($data, $avoids);
            if (!is_array($avoid) || (isset($given[$name]) && preg_match('/^\+\d+$/D', (string) $given[$name]) !== 1)) {
                continue;
            }
            $request[$name] = self::firstDayOutside($request[$name] ?? '', $avoid);
            $data['request'][$name] = $request[$name];
        }

        $request['who'] = (string) ($data['employee']['name'] ?? $user);
        if ($start === 'next-holiday') {
            $request['start'] = $data['holidays']['dates'][0] ?? '';
            $data['request'] = $request;
        }

        $result = (new SwitchCraftService(new EvaluationMethod($this->logger, $this->today), $this->logger, $this->rules, $data, unavailable: $unavailable,
            where: ['type' => (string) $this->config['ruleset']['type'], 'area' => (string) $this->config['ruleset']['area']], loaded: $loaded))->runEvaluation();

        return ['label' => $label, 'request' => $request, 'result' => $result];
    }

    /**
     * The runs as text, for a terminal.
     *
     * @param list<array{label: string, request: array<string, string>, result: array<string, mixed>}> $runs
     */
    public function render(array $runs): string
    {
        $about = $this->about();
        $out = ["SwitchCraft demo: the {$about['type']} · {$about['area']} rule set ({$about['rules']} rules), today {$about['today']} (UTC)", ''];
        foreach ($runs as $i => $run) {
            $r = $run['request'];
            $out[] = sprintf('%d. %s', $i + 1, $run['label']);
            $out[] = sprintf('   %s · %s · %s from %s', $r['who'] ?? '', $r['type'] ?? '', self::count((int) ($r['days'] ?? 0), 'day'), $r['start'] ?? '');
            $res = $run['result'];
            $warnings = $res['warnings'] ?? [];
            if (isset($res['engine_error']) && ($res['conclusion_by'] ?? null) === 'engine') {
                $out[] = '   → not checked: ' . $res['engine_error']['message'];
            } elseif ($res['success'] ?? false) {
                $out[] = '   → goes through' . ($warnings === [] ? '' : ', with ' . self::count(count($warnings), 'warning'));
            } else {
                $out[] = '   → stopped';
                $out[] = '     STOP  ' . $res['conclusion_notice'];
            }
            foreach ($warnings as $w) {
                $out[] = '     WARN  ' . $w['message'];
            }
            if (isset($res['engine_error']) && ($res['conclusion_by'] ?? null) !== 'engine') {
                foreach ($res['engine_error']['dropped'] as $d) {
                    // A sub-rule is named by its own sequence: 5.1.
                    $out[] = sprintf('     ERROR rule %s (sequence %s): %s', $d['rule']['id'] ?? '?', $d['rule']['sequence'] ?? '?', $d['message']);
                }
            }
            $out[] = '';
        }
        return implode(PHP_EOL, $out);
    }

    /**
     * A recurring holiday schedule ({"recurring": [{"on": "MM-DD", "name"}]}) as the dates from today
     * through the next twelve months, as a calendar endpoint would answer. Mirrors resolveSchedule() in
     * demo.js. Anything else is returned as it is. Each holiday is an object, as the data file holds it.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function resolveSchedule(array $data, DateTimeImmutable $today): array
    {
        if (!isset($data['recurring']) || !is_array($data['recurring'])) {
            return $data;
        }
        $utc = new DateTimeZone('UTC');
        $start = $today->setTimezone($utc)->setTime(0, 0);
        $end = $start->modify('+1 year');
        $year = (int) $start->format('Y');
        $names = [];
        foreach ($data['recurring'] as $holiday) {
            $holiday = (array) $holiday; // an object, as a data file holds it
            [$mm, $dd] = array_map('intval', explode('-', (string) ($holiday['on'] ?? '')) + [1 => 0]);
            foreach ([$year, $year + 1] as $y) {
                if (!checkdate($mm, $dd, $y)) {
                    continue; // 02-29 outside a leap year
                }
                $day = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mm, $dd), $utc);
                if ($day >= $start && $day < $end) {
                    $names[$day->format('Y-m-d')] = (string) ($holiday['name'] ?? '');
                }
            }
        }
        ksort($names);
        unset($data['recurring']);
        return [...$data, 'dates' => array_keys($names), 'names' => $names];
    }

    /**
     * The page module the demo hosts: the module.json of the folder demo.json names, beside the demo
     * under public/modules/. Its ruleset is the set the demo rules (rulesFile()) belong to.
     *
     * @param string $demo the package's public/demo/ folder
     * @return array<string, mixed>
     */
    public static function module(string $demo): array
    {
        $name = basename(self::moduleDir($demo));
        $module = self::json(self::moduleDir($demo) . '/module.json');
        $set = $module['ruleset'] ?? null;
        if (!is_array($set) || !is_string($set['type'] ?? null) || !is_string($set['area'] ?? null)) {
            throw new InvalidArgumentException("modules/$name/module.json: ruleset must hold a type and an area");
        }
        return $module;
    }

    /**
     * The demo rules: the Time Off Request form's rule definitions, in editor form, in its page module's
     * rules.json.
     *
     * @param string $demo the package's public/demo/ folder
     */
    public static function rulesFile(string $demo): string
    {
        return self::moduleDir($demo) . '/rules.json';
    }

    /** The folder of the page module demo.json names, under public/modules/. */
    private static function moduleDir(string $demo): string
    {
        $name = self::json("$demo/demo.json")['module'] ?? null;
        if (!is_string($name) || preg_match('/^[a-z0-9][a-z0-9-]*$/D', $name) !== 1) {
            throw new InvalidArgumentException('demo.json: module must name a folder of public/modules/ (lowercase letters, digits and hyphens), got ' . json_encode($name));
        }
        return dirname($demo) . "/modules/$name";
    }

    /** @return list<array{name: string, key: string}> the outside sources, in loading order */
    private function loaders(): array
    {
        return self::loadersOf($this->config);
    }

    /**
     * @param array<string, mixed> $module a page module's module.json
     * @return list<array{name: string, key: string}>
     */
    private static function loadersOf(array $module): array
    {
        return array_values(array_filter($module['sources'] ?? [], static fn($s): bool => is_array($s) && ($s['kind'] ?? null) === 'loader'));
    }

    /** @return array<string, string> the form's default values, by field name */
    private function defaults(): array
    {
        $values = [];
        foreach ($this->config['fields'] ?? [] as $field) {
            $name = substr((string) ($field['path'] ?? ''), strlen('request.'));
            $values[$name] = isset($field['defaultDaysFromToday'])
                ? $this->today->modify('+' . (int) $field['defaultDaysFromToday'] . ' days')->format('Y-m-d')
                : (string) ($field['default'] ?? '');
        }
        return $values;
    }

    /** @return array<string, string> the fields whose default avoids a list of dates: name => the list's path */
    private function movable(): array
    {
        $movable = [];
        foreach ($this->config['fields'] ?? [] as $field) {
            if (isset($field['defaultAvoids'])) {
                $movable[substr((string) ($field['path'] ?? ''), strlen('request.'))] = (string) $field['defaultAvoids'];
            }
        }
        return $movable;
    }

    /**
     * The first date from $day (YYYY-MM-DD) on that $avoid does not hold, at most a year on. Mirrors
     * firstDayOutside() in the page module.
     *
     * @param array<mixed> $avoid a list of dates
     */
    private static function firstDayOutside(string $day, array $avoid): string
    {
        $taken = array_flip(array_map(static fn($d): string => is_scalar($d) ? (string) $d : '', $avoid));
        $at = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if ($at === false) {
            return $day;
        }
        for ($i = 0; $i <= 366 && isset($taken[$at->format('Y-m-d')]); $i++) {
            $at = $at->modify('+1 day');
        }
        return $at->format('Y-m-d');
    }

    private static function count(int $n, string $noun): string
    {
        return "$n $noun" . ($n === 1 ? '' : 's');
    }

    /** @param array<string, mixed> $data the loaded data, its objects kept as a data file holds them */
    private static function path(array $data, string $path): mixed
    {
        $value = $data;
        foreach (explode('.', $path) as $part) {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value);
            }
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }
        return $value;
    }

    /** @return array<string, mixed> */
    private static function json(string $file): array
    {
        $text = is_file($file) ? file_get_contents($file) : false;
        $data = $text === false ? null : json_decode($text, true);
        if (!is_array($data)) {
            throw new InvalidArgumentException("HeadlessDemo: '$file' is not a readable JSON object.");
        }
        return $data;
    }
}
