<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Config;

use Closure;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\ConfiguredAccessControl;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\Editor\ReservedSets;
use LogicTapcraft\Hits\RuleHitRepository;
use LogicTapcraft\Hits\RuleHitsInterface;
use LogicTapcraft\Hits\RuleHitsReportInterface;
use LogicTapcraft\Logging\DebugGate;
use LogicTapcraft\Repositories\JsonFilePracticeDataRepository;
use LogicTapcraft\Repositories\JsonFileRuleRepository;
use LogicTapcraft\Repositories\PracticeDataRepository;
use LogicTapcraft\Repositories\PracticeDataRepositoryInterface;
use LogicTapcraft\Repositories\RuleRepository;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Repositories\TapRulesCache;
use LogicTapcraft\Repositories\RuleSourceInterface;
use LogicTapcraft\Repositories\StudentRulesInterface;
use LogicTapcraft\Services\DataSourceService;
use InvalidArgumentException;
use PDO;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * What a LogicTapcraftConfig names, built: the one place that chooses storage. Each is built once, the first
 * time it is asked for, so a request that never reads a rule never opens a connection.
 *
 * The package opens no connection of its own: the host passes its connector in, and Services hands it
 * the config's settings. A config that names MySQL without the connector is refused when the rules are
 * first asked for.
 *
 *   $services = new Services(LogicTapcraftConfig::fromArray(require __DIR__ . '/logictapcraft.config.php'),
 *       pdo: fn(array $s): PDO => new PDO($s['dsn'], $s['user'], $s['password']));
 *   $rules = $services->rules();                         // JsonFileRuleRepository, or RuleRepository on MySQL
 *   $data = $services->dataSources($logger, $cache);     // a DataSourceService on the host's PSR-16 cache
 *   $data->register(new FileDataSource('person', $services->dataSourceFolder(), 'person.json', recordKey: 'foreign_key'));
 *   $access = $services->access(fn(): string => $currentUser->email);   // the starter access control (the config's access)
 *   $reserved = $services->reserved();                    // the reserved sets, for EditorController and RuleApiController
 *   $sets = $services->tapRules($cache, $logger);         // where evaluations read Tap Rules: the rule cache, or the store
 *   $deploy = $services->ruleCache($cache, $logger);      // the rule cache (null when off), for EditorController's Deploy
 *   $hits = $services->phpHits();                         // where the PHP engine records its runs (null when off), for EvaluationController
 *
 * Which data sources there are, and what caches their answers, is the host's integration: Services
 * gives it the folder, and the service on the cache it passes (one request's MemoryCache when none).
 */
final class Services
{
    private ?RuleRepositoryInterface $rules = null;

    private ?StudentRulesInterface $practice = null;

    private ?PracticeDataRepositoryInterface $practiceData = null;

    /** @var array<string, RuleHitsInterface> each store's hit recorder, built the first time it is asked for */
    private array $hitStores = [];

    /**
     * @param (Closure(array<string, mixed>): PDO)|null $pdo the host's: connects to a store's MySQL, given its settings (dsn, user, password)
     */
    public function __construct(
        private readonly LogicTapcraftConfig $config,
        private readonly ?Closure $pdo = null,
    ) {
    }

    public function config(): LogicTapcraftConfig
    {
        return $this->config;
    }

    /** The rule store the config names. */
    public function rules(): RuleRepositoryInterface
    {
        return $this->rules ??= $this->store('rules', $this->config->rules);
    }

    /**
     * The Practice Lane's rule store, kept apart from the rules: the Tap Rules a rule author imports and
     * practises on, each student's kept apart (forStudent()). Refused when the config names no practice store.
     */
    public function practice(): StudentRulesInterface
    {
        return $this->practice ??= $this->store('practice', $this->practiceSettings());
    }

    /**
     * The Practice Lane's data source, beside its rules: in MySQL, the logictapcraft_practice_data table of
     * the practice store's database; in files, logictapcraft-practice.data.json beside its rule file
     * (JsonFilePracticeDataRepository::besideRules()). Refused when the config names no practice store.
     */
    public function practiceData(): PracticeDataRepositoryInterface
    {
        $settings = $this->practiceSettings();
        return $this->practiceData ??= match ($settings['store']) {
            'files' => new JsonFilePracticeDataRepository(JsonFilePracticeDataRepository::besideRules($settings['file'])),
            'mysql' => new PracticeDataRepository(self::connected('practice', 'pdo', $this->pdo, $settings, PDO::class)),
        };
    }

    /** @return array<string, mixed> the practice store's settings; refused when the config names none */
    private function practiceSettings(): array
    {
        if ($this->config->practice === null) {
            throw new InvalidArgumentException('LogicTapcraft config names no practice store: add a practice key, shaped as rules, to use the Practice Lane');
        }
        return $this->config->practice;
    }

    /** @param array<string, mixed> $settings */
    private function store(string $key, array $settings): StudentRulesInterface
    {
        return match ($settings['store']) {
            'files' => new JsonFileRuleRepository($settings['file']),
            'mysql' => new RuleRepository(self::connected($key, 'pdo', $this->pdo, $settings, PDO::class)),
        };
    }

    /**
     * Where the rules store's runs are recorded (RuleHitRepository, in its database, on the connection your
     * connector answers for that store; kept the config's hits.keepDays), whichever engine decided them: hand it to HitsController
     * for the JS engine's runs. null when the config has no hits.
     */
    public function ruleHits(): ?RuleHitsInterface
    {
        if ($this->config->hits === null) {
            return null;
        }
        return $this->hitStores['rules'] ??= new RuleHitRepository(self::connected('rules', 'pdo', $this->pdo, $this->config->rules, PDO::class), keepDays: $this->config->hits['keepDays']);
    }

    /** Where the PHP engine records its runs on the rules store: ruleHits() when the config's hits.php is on, else null. */
    public function phpHits(): ?RuleHitsInterface
    {
        return $this->config->hits !== null && $this->config->hits['php'] ? $this->ruleHits() : null;
    }

    /**
     * Where the Practice Lane's runs are recorded (RuleHitRepository, in the practice store's database, on the
     * connection your connector answers for it): when the config's hits.practice is on, else null.
     */
    public function practiceHits(): ?RuleHitsInterface
    {
        if ($this->config->hits === null || !$this->config->hits['practice']) {
            return null;
        }
        return $this->hitStores['practice'] ??= new RuleHitRepository(self::connected('practice', 'pdo', $this->pdo, $this->practiceSettings(), PDO::class), keepDays: $this->config->hits['keepDays']);
    }

    /** The rules store's rule hits, for the Rule Editor's report (EditorController's hitsReport): null when the config has no hits. */
    public function ruleHitsReport(): ?RuleHitsReportInterface
    {
        $hits = $this->ruleHits();
        return $hits instanceof RuleHitsReportInterface ? $hits : null;
    }

    /** The Practice Lane's rule hits, for its report: null unless the config's hits.practice is on. */
    public function practiceHitsReport(): ?RuleHitsReportInterface
    {
        $hits = $this->practiceHits();
        return $hits instanceof RuleHitsReportInterface ? $hits : null;
    }

    /**
     * The rule cache in front of the rule store, on the host's PSR-16 cache (shared by every server that
     * evaluates), when the config's ruleCache switches it on; null when off or left out. Hand it to
     * EditorController (its Deploy and Re-Deploy) and use it, or tapRules(), where evaluations read Tap Rules.
     */
    public function ruleCache(CacheInterface $cache, LoggerInterface $logger): ?TapRulesCache
    {
        $settings = $this->config->ruleCache;
        if ($settings === null || !$settings['enabled']) {
            return null;
        }
        return new TapRulesCache($this->rules(), $cache, $settings['ttl'], $this->logger($logger));
    }

    /**
     * Where evaluations read Tap Rules (EvaluationController, TapRulesController): the rule cache when the
     * config switches it on, else the rule store itself.
     */
    public function tapRules(CacheInterface $cache, LoggerInterface $logger): RuleSourceInterface
    {
        return $this->ruleCache($cache, $logger) ?? $this->rules();
    }

    /**
     * A DataSourceService with no sources yet (the host registers its own), on the host's PSR-16 cache,
     * or on one that lasts for this request.
     */
    public function dataSources(LoggerInterface $logger, ?CacheInterface $cache = null): DataSourceService
    {
        return new DataSourceService($this->logger($logger), $cache ?? new MemoryCache());
    }

    /**
     * The host's logger behind the config's debug (Logging\DebugGate): what to hand every controller and
     * the engine. Off, no DEBUG line and no detail (a foreign exception's message, a cache key) reaches
     * the host's logger; on, every line does. A logger already behind the gate is returned as it is.
     */
    public function logger(LoggerInterface $logger): LoggerInterface
    {
        return $logger instanceof DebugGate ? $logger : new DebugGate($logger, $this->config->debug);
    }

    /**
     * The starter access control, hard-coded from the config's `access` key: who is acting is what $who
     * answers for this request (the host's signed-in user). STARTER CODE: a host replaces it with its own
     * AccessControlInterface over its own ACL.
     *
     * @param Closure(): string $who
     * @throws InvalidArgumentException when the config names no access
     */
    public function access(Closure $who): AccessControlInterface
    {
        return ConfiguredAccessControl::fromConfig($this->config, $who);
    }

    /**
     * The reserved sets the config names (its `reserved` key), or the shipped prefix, LTC_, closed to authors:
     * what to hand EditorController and RuleApiController.
     */
    public function reserved(): ReservedSets
    {
        $settings = $this->config->reserved;
        return $settings === null ? new ReservedSets() : new ReservedSets($settings['prefix'], $settings['editable']);
    }

    /**
     * What the host's connector answers for a store; refused when there is no connector, or when it
     * answers something else.
     *
     * @param array<string, mixed> $settings
     */
    private static function connected(string $key, string $name, ?Closure $connector, array $settings, string $class): object
    {
        if ($connector === null) {
            throw new InvalidArgumentException("LogicTapcraft config $key.store is {$settings['store']}: pass Services the host's $name connector (the package opens no connection of its own)");
        }
        $connection = $connector($settings);
        if (!$connection instanceof $class) {
            throw new InvalidArgumentException("The host's $name connector answered " . get_debug_type($connection) . ", not a $class");
        }
        return $connection;
    }

    /** The data-source folder, as it is on disk; refused when it isn't a folder. */
    public function dataSourceFolder(): string
    {
        $folder = realpath($this->config->dataSources['folder']);
        if ($folder === false || !is_dir($folder)) {
            throw new InvalidArgumentException('LogicTapcraft config dataSources.folder is not a folder: ' . $this->config->dataSources['folder']);
        }
        return $folder;
    }
}
