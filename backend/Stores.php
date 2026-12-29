<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Backend;

use Closure;
use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Config\Services;
use LogicTapcraft\DataSources\FileCache;
use PDO;
use Predis\Client;
use Predis\ClientInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * What your logictapcraft.config.php names, opened: MySQL connected when a rule is first read, the cache in Redis or in files,
 * and a files store's folder made when it is missing. $services is the package's Services over these connections: the rule
 * store, the Practice Lane's store, the rule hits, the access control.
 *
 * Starter code: use it as it is, or copy it and make it yours.
 */
final class Stores
{
    /** What is cached, each part kept apart: the rule cache's sets, the data sources' answers, the Practice Lane's sandboxes, the Tapcraft Sources' copies. */
    public const array CACHES = ['rules', 'answers', 'sandbox', 'sources'];

    public readonly Services $services;

    /** @var array<string, PDO> each MySQL connection opened, by its DSN: the rules' and the practice store's */
    private array $pdo = [];

    /** The Redis the config's cache names, built once. */
    private ?RedisCache $redisCache = null;

    /**
     * @param (Closure(array<string, mixed>): PDO)|null $connect opens MySQL from a store's settings (default: a PDO that throws)
     * @param (Closure(array<string, mixed>): ClientInterface)|null $redis builds the Predis client from the config's cache settings:
     *        yours for TLS, a cluster or a timeout (default: a client on its host, port, database and password)
     */
    public function __construct(LogicTapcraftConfig $config, ?Closure $connect = null, private readonly ?Closure $redis = null)
    {
        $connect ??= self::connect(...);
        $this->services = new Services($config, pdo: fn(array $s): PDO => $this->pdo[$s['dsn']] ??= $connect($s));
    }

    /** The connection already open for a store's settings (its dsn), or null when nothing has asked for one yet. */
    public function connection(array $settings): ?PDO
    {
        return $this->pdo[$settings['dsn']] ?? null;
    }

    /** Whether the cache is files: the config's cache says so or, when it names none, the rules are in files. */
    public function cachesInFiles(): bool
    {
        $config = $this->services->config();
        return ($config->cache ?? $config->rules)['store'] === 'files';
    }

    /**
     * Where one part (CACHES) is cached, as the config's cache says: in Redis, or as files in a folder of the part's own,
     * made when it is missing (cacheFolder()). A config that names no cache caches in files when its rules are files, and
     * otherwise in $yours, any PSR-16 cache you already run; with neither, it is refused.
     */
    public function cache(string $part, ?CacheInterface $yours = null): CacheInterface
    {
        if (!in_array($part, self::CACHES, true)) {
            throw new RuntimeException("The cache has no part $part: " . implode(', ', self::CACHES));
        }
        if ($this->cachesInFiles()) {
            $folder = $this->cacheFolder($part);
            self::makeFolder($folder, 'The file cache');
            return new FileCache($folder);
        }
        if ($this->services->config()->cache === null) {
            return $yours ?? throw new RuntimeException('LogicTapcraft config names no cache: add a cache key (files or redis), or give Stores::cache() a PSR-16 cache of yours');
        }
        return $this->redis();
    }

    /** The Redis the config's cache names; building it reaches nothing, the first command connects. Refused when the cache is not Redis. */
    public function redis(): RedisCache
    {
        $settings = $this->services->config()->cache;
        if ($settings === null || $settings['store'] !== 'redis') {
            throw new RuntimeException('LogicTapcraft config cache.store is not redis: there is no Redis to open');
        }
        return $this->redisCache ??= new RedisCache(($this->redis ?? self::client(...))($settings));
    }

    /** A part's folder when the cache is files: <part>/ in the config's cache.folder or, when it names none, in cache/ beside its dataSources.folder. */
    public function cacheFolder(string $part): string
    {
        $config = $this->services->config();
        return ($config->cache['folder'] ?? dirname($config->dataSources['folder']) . '/cache') . "/$part";
    }

    /** Each files store's folder, made when it is missing. */
    public function makeFolders(): void
    {
        $config = $this->services->config();
        foreach ([$config->rules, $config->practice] as $settings) {
            if (($settings['store'] ?? null) === 'files') {
                self::makeFolder(dirname($settings['file']), "The files store's folder");
            }
        }
    }

    /**
     * The config's dataSources.folder, made when it is missing, for the data sources of yours that read a file there. One that can't be
     * made is left: Services::dataSourceFolder() refuses it, naming it, to a source that asks for it, and no other source needs it.
     */
    public function makeDataSourceFolder(): void
    {
        $folder = $this->services->config()->dataSources['folder'];
        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }
    }

    /** @param string $what the folder, as a refusal says it */
    private static function makeFolder(string $folder, string $what): void
    {
        if (file_exists($folder) && !is_dir($folder)) {
            throw new RuntimeException("$what is a file: $folder");
        }
        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException("$what could not be made: $folder");
        }
    }

    /** @param array<string, mixed> $settings the cache's host, port, database and password */
    private static function client(array $settings): ClientInterface
    {
        if (!class_exists(Client::class)) {
            throw new RuntimeException('LogicTapcraft config cache.store is redis, but Predis is not installed: composer require predis/predis');
        }
        return new Client(['host' => $settings['host'], 'port' => $settings['port'], 'database' => $settings['database']]
            + ($settings['password'] === '' ? [] : ['password' => $settings['password']]));
    }

    /** @param array<string, mixed> $settings a store's dsn, user and password */
    private static function connect(array $settings): PDO
    {
        return new PDO($settings['dsn'], $settings['user'], $settings['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }
}
