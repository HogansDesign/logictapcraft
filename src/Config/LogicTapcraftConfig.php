<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Config;

use Closure;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use InvalidArgumentException;

/**
 * The PHP side's configuration for one environment, checked: where the rules are kept and where the
 * data-source files are, which parts of the backend are on, where it caches and where it logs (the last four are read by
 * the starter code in backend/, never by the engine). The counterpart of logictapcraft.config.js. A host
 * keeps one copy per environment, out of git, started from templates/logictapcraft.config.php.dist, and reads
 * it itself (the package includes nothing):
 *
 *   $config = LogicTapcraftConfig::fromArray(require __DIR__ . '/logictapcraft.config.php');
 *
 * | Key           | Holds                                                                  |
 * |---------------|------------------------------------------------------------------------|
 * | `rules`       | `['store' => 'files', 'file' => …]`, or `['store' => 'mysql', 'dsn' => 'mysql:…', 'user' => …, 'password' => …]` |
 * | `dataSources` | `['folder' => …]`: where the data-source files are                     |
 * | `debug`       | required, `true` or `false`: whether this environment may show detail (a foreign exception's own message, what a rule read); `false` for anything public |
 * | `practice`    | optional: the Practice Lane's rule store, the same shape as `rules`; left out, no lane |
 * | `access`      | optional: the starter access control's levels, users and sections; see below |
 * | `reserved`    | optional: `['prefix' => 'LTC_', 'editable' => false]`, both settings. A rule whose type or area starts the prefix is in one of LogicTapcraft's own sets, closed to the Rule Editor and the rule API unless `editable`. Left out: `LTC_`, closed |
 * | `ruleCache`   | optional: `['enabled' => true, 'ttl' => 86400]`, both settings. On, every tap's rules are read from the host's PSR-16 cache first (Repositories\TapRulesCache), kept `ttl` seconds, and the Rule Editor's Deploy and Re-Deploy forget it; a save never does. Left out, off |
 * | `hits`        | optional: `['keepDays' => 90, 'php' => true, 'practice' => true]`, all three settings. Each evaluation recorded, a run and a hit per parent rule, in the rules store's database (Hits\RuleHitRepository); a run is kept `keepDays` days (1 to 3650), the older ones purged by the recorder itself; the result is never kept. `php`: the PHP engine records its evaluations; `practice`: the Practice Lane records too, in its own store's database. MySQL only: refused when `rules`, or with `practice` on the practice store, is files. Left out, nothing is recorded |
 * | `editor`      | optional: `true` or `false`, whether the backend serves the Rule Editor. Left out, `true` |
 * | `sources`     | optional: the Tapcraft Sources the backend serves, which ask other services over the internet: each by its name with its settings, `['rates' => [], 'recalls' => ['cars' => […]]]`. Their package checks both, never this one. `false`, or left out: none |
 * | `cache`       | optional: `['store' => 'files', 'folder' => …]`, or `['store' => 'redis', 'host' => …, 'port' => 6379, 'database' => 0, 'password' => …]`: where the backend caches (Backend\Stores::cache()). Left out, the host gives its own PSR-16 cache |
 * | `log`         | optional: `['folder' => …]`: where the backend's file log writes (Backend\LogService::fromConfig()). Left out, the host gives its own PSR-3 logger |
 *
 * `access` is STARTER CODE, hard-coded only to show where a host's own ACL plugs in
 * (Access\ConfiguredAccessControl, through Services::access()):
 *
 *   'access' => [
 *       'levels'   => ['DEMO', 'PRACTICE', 'ADMIN'],            // lowest first; each includes those before it
 *       'users'    => ['admin@logictapcraft.pkg' => 'ADMIN', …],     // each user's one level; any text names a user
 *       'sections' => ['demo' => 'DEMO', 'practice' => 'PRACTICE', 'rules' => 'ADMIN'],
 *   ]
 *
 * Nothing is defaulted and nothing is repaired: an unknown key, a store that isn't one, a setting
 * missing or of the wrong kind, or a store whose PHP extension isn't loaded (pdo_mysql) is refused,
 * naming it.
 */
final class LogicTapcraftConfig
{
    private const array KEYS = ['rules', 'dataSources', 'debug', 'practice', 'access', 'reserved', 'ruleCache', 'hits', 'editor', 'sources', 'cache', 'log'];

    /** The most days a record may keep: ten years. */
    public const int MOST_KEEP_DAYS = 3650;

    /** @var array<string, array<string, string>> store => the settings it takes (and their kind) */
    private const array RULE_STORES = [
        'files' => ['file' => 'path'],
        'mysql' => ['dsn' => 'dsn', 'user' => 'text', 'password' => 'secret'],
    ];

    /** @var array<string, array<string, string>> where the backend caches => the settings it takes (and their kind) */
    private const array CACHE_STORES = [
        'files' => ['folder' => 'path'],
        'redis' => ['host' => 'text', 'port' => 'port', 'database' => 'index', 'password' => 'secret'],
    ];

    /** The PHP extension each store needs. */
    private const array EXTENSIONS = ['mysql' => 'pdo_mysql'];

    /**
     * @param array<string, mixed> $rules
     * @param array<string, mixed> $dataSources
     * @param bool $debug whether detail may decorate the log lines and answers (the config's debug)
     * @param array<string, mixed>|null $practice the Practice Lane's rule store; null when the config names none
     * @param array{levels: list<string>, users: array<string, string>, sections: array<string, string>}|null $access
     *        the starter access control's settings; null when the config names none
     * @param array{prefix: string, editable: bool}|null $reserved the reserved sets; null when the config names
     *        none (Services::reserved() then gives the shipped prefix, closed)
     * @param array{enabled: bool, ttl: int}|null $ruleCache the rule cache; null when the config names none (off)
     * @param array{keepDays: int, php: bool, practice: bool}|null $hits the rule hits; null when the config names none (off)
     * @param bool $editor whether the backend serves the Rule Editor
     * @param false|array<string, array<array-key, mixed>> $sources the Tapcraft Sources the backend serves, each by its name with its settings, as given; false for none
     * @param array<string, mixed>|null $cache where the backend caches; null when the config names none
     * @param array{folder: string}|null $log where the backend's file log writes; null when the config names none
     */
    private function __construct(
        public readonly array $rules,
        public readonly array $dataSources,
        public readonly bool $debug,
        public readonly ?array $practice = null,
        public readonly ?array $access = null,
        public readonly ?array $reserved = null,
        public readonly ?array $ruleCache = null,
        public readonly ?array $hits = null,
        public readonly bool $editor = true,
        public readonly false|array $sources = false,
        public readonly ?array $cache = null,
        public readonly ?array $log = null,
    ) {
    }

    /**
     * @param mixed                          $config    what the host's config file returns
     * @param (Closure(string): bool)|null   $loaded    whether a PHP extension is loaded (for tests)
     */
    public static function fromArray(mixed $config, ?Closure $loaded = null): self
    {
        $loaded ??= static fn(string $extension): bool => extension_loaded($extension);
        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config: ' . self::show($config) . ' (an array, such as the one templates/logictapcraft.config.php.dist returns)');
        }
        $unknown = array_diff(array_keys($config), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown LogicTapcraft config key: ' . implode(', ', array_map(self::show(...), $unknown)) . ' (the keys are ' . implode(', ', self::KEYS) . ')');
        }
        foreach (['rules', 'dataSources', 'debug'] as $key) {
            if (!array_key_exists($key, $config)) {
                throw new InvalidArgumentException("LogicTapcraft config is missing $key");
            }
        }

        $rules = self::store('rules', $config['rules'], self::RULE_STORES, $loaded);
        $dataSources = self::settings('dataSources', $config['dataSources'], ['folder' => 'path']);
        $debug = self::debugSetting($config);
        $practice = array_key_exists('practice', $config) ? self::store('practice', $config['practice'], self::RULE_STORES, $loaded) : null;
        if ($practice !== null && self::sameStore($rules, $practice)) {
            // The Practice Lane empties its store (Reset, a student's first save): never the rules'.
            throw new InvalidArgumentException('Invalid LogicTapcraft config practice: it is the rules store (the practice store is emptied on Reset and by its first save; give it its own file or database)');
        }

        $access = array_key_exists('access', $config) ? self::accessSettings($config['access']) : null;

        $reserved = array_key_exists('reserved', $config) ? self::reservedSettings($config['reserved']) : null;

        $ruleCache = array_key_exists('ruleCache', $config) ? self::ruleCacheSettings($config['ruleCache']) : null;

        $hits = array_key_exists('hits', $config) ? self::hitsSettings($config['hits'], $rules, $practice) : null;

        $editor = self::switchSetting('editor', $config, true);
        $sources = self::sourcesSetting($config);

        $cache = array_key_exists('cache', $config) ? self::store('cache', $config['cache'], self::CACHE_STORES, $loaded) : null;

        return new self($rules, $dataSources, $debug, $practice, $access, $reserved, $ruleCache, $hits, $editor, $sources, $cache, self::logSetting($config));
    }

    /**
     * A part of the backend, on or off: the config's key, or $leftOut when it has none.
     *
     * @param array<string, mixed> $config
     */
    private static function switchSetting(string $key, array $config, bool $leftOut): bool
    {
        $given = array_key_exists($key, $config) ? $config[$key] : $leftOut;
        if (!is_bool($given)) {
            throw new InvalidArgumentException("Invalid LogicTapcraft config $key: " . self::show($given) . ' (true or false)');
        }
        return $given;
    }

    /**
     * The config's sources key: false, or each source by its name with its settings. Which there are and what each takes is
     * the sources package's to check: it is another package, and may not be installed.
     *
     * @param array<string, mixed> $config
     * @return false|array<string, array<array-key, mixed>>
     */
    private static function sourcesSetting(array $config): false|array
    {
        $given = array_key_exists('sources', $config) ? $config['sources'] : false;
        if ($given === false) {
            return false;
        }
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config sources: ' . self::show($given) . " (false, or each source by its name with its settings, such as ['rates' => []])");
        }
        foreach ($given as $name => $settings) {
            if (!is_array($settings)) {
                throw new InvalidArgumentException("Invalid LogicTapcraft config sources.$name: " . self::show($settings) . ' (an array of its settings, [] for none)');
            }
        }
        return $given;
    }

    /**
     * The config's log key alone, checked as fromArray() checks it, or null when there is none: for a log built
     * before the rest of the config is read, so that it can say what is wrong with it (Backend\LogService::fromConfig()).
     *
     * @return array{folder: string}|null
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function logSetting(mixed $config): ?array
    {
        return is_array($config) && array_key_exists('log', $config) ? self::settings('log', $config['log'], ['folder' => 'path']) : null;
    }

    /**
     * The config's debug key alone, checked as fromArray() checks it: for a host part that reads the switch
     * without the rest of the config (a logger built before the stores, a site without their secrets).
     *
     * @throws InvalidArgumentException when the config is not an array, or debug is missing or not true or false
     */
    public static function debugSetting(mixed $config): bool
    {
        if (!is_array($config) || !array_key_exists('debug', $config)) {
            throw new InvalidArgumentException('LogicTapcraft config is missing debug');
        }
        if (!is_bool($config['debug'])) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config debug: ' . self::show($config['debug']) . ' (true or false)');
        }
        return $config['debug'];
    }

    /**
     * The config's access key alone, checked as fromArray() checks it: for a page that gates by the same
     * settings without the rest of the config (the stores and their secrets).
     *
     * @return array{levels: list<string>, users: array<string, string>, sections: array<string, string>}
     * @throws InvalidArgumentException naming what is wrong
     */
    public static function accessSettings(mixed $given): array
    {
        $keys = ['levels', 'users', 'sections'];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config access: ' . self::show($given) . ' (an array of ' . implode(', ', $keys) . ')');
        }
        $unknown = array_diff(array_keys($given), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown LogicTapcraft config key in access: ' . implode(', ', array_map(self::show(...), $unknown)) . ' (it takes ' . implode(', ', $keys) . ')');
        }
        foreach (['levels', 'users', 'sections'] as $key) {
            if (!array_key_exists($key, $given)) {
                throw new InvalidArgumentException("LogicTapcraft config access is missing $key");
            }
        }
        $levels = $given['levels'];
        if (!is_array($levels) || $levels === [] || !array_is_list($levels) || array_filter($levels, self::isText(...)) !== $levels
            || count(array_unique($levels)) !== count($levels)) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config access.levels: ' . self::show($levels) . ' (a list of names, lowest first, none twice)');
        }
        $named = static function (string $key) use ($given, $levels): array {
            $map = $given[$key];
            if (!is_array($map) || ($map !== [] && array_is_list($map))) {
                throw new InvalidArgumentException("Invalid LogicTapcraft config access.$key: " . self::show($map) . ' (names, each => a level)');
            }
            foreach ($map as $name => $level) {
                if (!self::isText((string) $name)) {
                    throw new InvalidArgumentException("Invalid LogicTapcraft config access.$key name: " . self::show($name) . ' (text)');
                }
                if (!is_string($level) || !in_array($level, $levels, true)) {
                    throw new InvalidArgumentException("Invalid LogicTapcraft config access.$key." . $name . ': ' . self::show($level) . ' (one of ' . implode(', ', $levels) . ')');
                }
            }
            return array_combine(array_map('strval', array_keys($map)), array_values($map));
        };
        return ['levels' => $levels, 'users' => $named('users'), 'sections' => $named('sections')];
    }

    /**
     * The config's reserved key: the prefix (text with no spaces) and whether authors may edit the reserved
     * sets (true or false), both given.
     *
     * @return array{prefix: string, editable: bool}
     * @throws InvalidArgumentException naming what is wrong
     */
    private static function reservedSettings(mixed $given): array
    {
        $keys = ['prefix', 'editable'];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config reserved: ' . self::show($given) . ' (an array of ' . implode(', ', $keys) . ')');
        }
        $unknown = array_diff(array_keys($given), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown LogicTapcraft config key in reserved: ' . implode(', ', array_map(self::show(...), $unknown)) . ' (it takes ' . implode(', ', $keys) . ')');
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $given)) {
                throw new InvalidArgumentException("LogicTapcraft config reserved is missing $key");
            }
        }
        if (!is_string($given['prefix']) || preg_match('/^\S+$/Du', $given['prefix']) !== 1) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config reserved.prefix: ' . self::show($given['prefix']) . ' (text with no spaces, such as LTC_)');
        }
        if (!is_bool($given['editable'])) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config reserved.editable: ' . self::show($given['editable']) . ' (true or false)');
        }
        return ['prefix' => $given['prefix'], 'editable' => $given['editable']];
    }

    /**
     * The config's ruleCache key: whether Tap Rules are read from the host's cache first (true or false) and
     * how long one is kept there (ttl: whole seconds, 1 or more), both given.
     *
     * @return array{enabled: bool, ttl: int}
     * @throws InvalidArgumentException naming what is wrong
     */
    private static function ruleCacheSettings(mixed $given): array
    {
        $keys = ['enabled', 'ttl'];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config ruleCache: ' . self::show($given) . ' (an array of ' . implode(', ', $keys) . ')');
        }
        $unknown = array_diff(array_keys($given), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown LogicTapcraft config key in ruleCache: ' . implode(', ', array_map(self::show(...), $unknown)) . ' (it takes ' . implode(', ', $keys) . ')');
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $given)) {
                throw new InvalidArgumentException("LogicTapcraft config ruleCache is missing $key");
            }
        }
        if (!is_bool($given['enabled'])) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config ruleCache.enabled: ' . self::show($given['enabled']) . ' (true or false)');
        }
        if (!is_int($given['ttl']) || $given['ttl'] < 1) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config ruleCache.ttl: ' . self::show($given['ttl']) . ' (whole seconds, 1 or more: how long a tap\'s rules are kept before they are read from the store again)');
        }
        return ['enabled' => $given['enabled'], 'ttl' => $given['ttl']];
    }

    /**
     * The config's hits key: how many days a run is kept (keepDays: whole days, 1 to MOST_KEEP_DAYS), whether the
     * PHP engine records (php) and whether the Practice Lane does (practice), all three given. The hits live in a
     * store's MySQL database, beside its rules: refused when the rules store is files, and practice on is refused
     * unless the practice store is MySQL.
     *
     * @param array<string, mixed> $rules the rules store, as read
     * @param array<string, mixed>|null $practice the practice store, as read; null when the config names none
     * @return array{keepDays: int, php: bool, practice: bool}
     * @throws InvalidArgumentException naming what is wrong
     */
    private static function hitsSettings(mixed $given, array $rules, ?array $practice): array
    {
        $keys = ['keepDays', 'php', 'practice'];
        if (!is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config hits: ' . self::show($given) . ' (an array of ' . implode(', ', $keys) . ')');
        }
        $unknown = array_diff(array_keys($given), $keys);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown LogicTapcraft config key in hits: ' . implode(', ', array_map(self::show(...), $unknown)) . ' (it takes ' . implode(', ', $keys) . ')');
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $given)) {
                throw new InvalidArgumentException("LogicTapcraft config hits is missing $key");
            }
        }
        if (!is_int($given['keepDays']) || $given['keepDays'] < 1 || $given['keepDays'] > self::MOST_KEEP_DAYS) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config hits.keepDays: ' . self::show($given['keepDays']) . ' (whole days, 1 to ' . self::MOST_KEEP_DAYS . ': a run is kept this long)');
        }
        foreach (['php', 'practice'] as $key) {
            if (!is_bool($given[$key])) {
                throw new InvalidArgumentException("Invalid LogicTapcraft config hits.$key: " . self::show($given[$key]) . ' (true or false)');
            }
        }
        if ($rules['store'] !== 'mysql') {
            throw new InvalidArgumentException('Invalid LogicTapcraft config hits: the rules store is files (hits are kept in MySQL, beside the rules: leave hits out, or keep the rules in MySQL)');
        }
        if ($given['practice'] && ($practice === null || $practice['store'] !== 'mysql')) {
            throw new InvalidArgumentException('Invalid LogicTapcraft config hits.practice: true, but ' . ($practice === null ? 'the config names no practice store' : 'the practice store is files')
                . ' (the Practice Lane\'s hits are kept in its own MySQL database: set practice to false, or keep the practice store in MySQL)');
        }
        return ['keepDays' => $given['keepDays'], 'php' => $given['php'], 'practice' => $given['practice']];
    }

    /** Text that names something: not blank, no surrounding space, no NUL. */
    private static function isText(mixed $v): bool
    {
        return is_string($v) && $v !== '' && trim($v) === $v && !str_contains($v, "\0");
    }

    /**
     * Where each store lives, in words, for a page that shows it ("Rules: MySQL"). A password is never
     * shown. practice is null when the config names no Practice Lane store.
     *
     * @return array{rules: string, dataSources: string, practice: ?string}
     */
    public function describe(): array
    {
        return [
            'rules' => self::where($this->rules),
            'dataSources' => "files in {$this->dataSources['folder']}",
            'practice' => $this->practice === null ? null : self::where($this->practice),
        ];
    }

    /** @param array<string, mixed> $store */
    private static function where(array $store): string
    {
        return $store['store'] === 'files' ? "files: {$store['file']}" : "MySQL: {$store['dsn']}";
    }

    /**
     * @param array<string, array<string, string>> $stores
     * @return array<string, mixed>
     */
    private static function store(string $key, mixed $given, array $stores, Closure $loaded): array
    {
        if (!is_array($given)) {
            throw new InvalidArgumentException("Invalid LogicTapcraft config $key: " . self::show($given) . " (['store' => " . implode(' | ', array_map(static fn($s) => "'$s'", array_keys($stores))) . ', …])');
        }
        $store = $given['store'] ?? null;
        if (!is_string($store) || !isset($stores[$store])) {
            throw new InvalidArgumentException("Invalid LogicTapcraft config $key.store: " . self::show($store) . ' (one of ' . implode(', ', array_keys($stores)) . ')');
        }
        $extension = self::EXTENSIONS[$store] ?? null;
        if ($extension !== null && !$loaded($extension)) {
            throw new InvalidArgumentException("LogicTapcraft config $key.store is $store, but PHP's $extension extension is not loaded");
        }
        $settings = $given;
        unset($settings['store']);
        return ['store' => $store] + self::settings($key, $settings, $stores[$store]);
    }

    /**
     * Exactly the settings named, each of its kind.
     *
     * @param array<string, string> $kinds
     * @return array<string, mixed>
     */
    private static function settings(string $key, mixed $given, array $kinds): array
    {
        if (!is_array($given)) {
            throw new InvalidArgumentException("Invalid LogicTapcraft config $key: " . self::show($given) . ' (an array of ' . implode(', ', array_keys($kinds)) . ')');
        }
        $unknown = array_diff(array_keys($given), array_keys($kinds));
        if ($unknown !== []) {
            throw new InvalidArgumentException("Unknown LogicTapcraft config key in $key: " . implode(', ', array_map(self::show(...), $unknown)) . ' (it takes ' . implode(', ', array_keys($kinds)) . ')');
        }
        $out = [];
        foreach ($kinds as $name => $kind) {
            if (!array_key_exists($name, $given)) {
                throw new InvalidArgumentException("LogicTapcraft config $key is missing $name");
            }
            $v = $given[$name];
            $ok = match ($kind) {
                'path', 'text' => is_string($v) && trim($v) !== '' && !str_contains($v, "\0"),
                'dsn' => is_string($v) && str_starts_with($v, 'mysql:') && strlen($v) > strlen('mysql:'),
                'secret' => is_string($v),
                'port' => is_int($v) && $v >= 1 && $v <= 65535,
                'index' => is_int($v) && $v >= 0,
            };
            if (!$ok) {
                $want = match ($kind) {
                    'path' => 'a path', 'text' => 'text', 'dsn' => "a PDO DSN that starts 'mysql:'", 'secret' => 'text (it may be empty)',
                    'port' => 'a whole number, 1 to 65535', 'index' => 'a whole number, 0 or more',
                };
                // A secret's value is never written into a message.
                throw new InvalidArgumentException("Invalid LogicTapcraft config $key.$name: " . ($kind === 'secret' ? 'a ' . get_debug_type($v) : self::show($v)) . " ($want)");
            }
            $out[$name] = $v;
        }
        return $out;
    }

    /**
     * Whether two rule stores are one: the same file, read as a path (`.` and `..` resolved, repeated
     * slashes one, its folder's symlinks followed when it exists), or the practice store's data file
     * beside it (JsonFilePracticeDataRepository::besideRules()); or the same MySQL database, read from the
     * DSN (host in any case, port 3306 when not given, unix_socket, dbname), its other settings aside. A
     * host's other names (localhost and 127.0.0.1) are not caught.
     *
     * @param array<string, string> $rules
     * @param array<string, string> $practice
     */
    private static function sameStore(array $rules, array $practice): bool
    {
        if ($rules['store'] !== $practice['store']) {
            return false;
        }
        if ($rules['store'] === 'files') {
            $file = self::path($rules['file']);
            return $file === self::path($practice['file']) || $file === self::path(JsonFilePracticeDataRepository::besideRules($practice['file']));
        }
        return self::database($rules['dsn']) === self::database($practice['dsn']);
    }

    /** A path as one text: absolute against the working folder, `.` and `..` resolved, its folder's symlinks followed. */
    private static function path(string $path): string
    {
        if (!str_starts_with($path, '/')) {
            $path = (getcwd() ?: '') . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $file = array_pop($parts) ?? '';
        $folder = '/' . implode('/', $parts);
        $real = realpath($folder);
        return rtrim($real === false ? $folder : $real, '/') . '/' . $file;
    }

    /** @return array{host: string, port: string, unix_socket: string, dbname: string} the database a MySQL DSN names */
    private static function database(string $dsn): array
    {
        $named = [];
        foreach (explode(';', substr($dsn, strlen('mysql:'))) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $named[strtolower(trim($key))] = trim($value);
        }
        return [
            'host' => strtolower($named['host'] ?? ''),
            'port' => ($named['port'] ?? '') === '' ? '3306' : $named['port'],
            'unix_socket' => $named['unix_socket'] ?? '',
            'dbname' => $named['dbname'] ?? '',
        ];
    }

    private static function show(mixed $v): string
    {
        // Compared with false, never read as true or false: 0 encodes as "0", which ?: would drop.
        $json = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? get_debug_type($v) : $json;
    }
}
