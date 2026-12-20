<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use Closure;
use Psr\SimpleCache\CacheInterface;
use stdClass;

/**
 * The dated copies of what feeds answered, in the host's own PSR-16 cache. The Refresher writes them; a source
 * reads them. Each is kept for the source's keepFor, and read as fresh, stale or gone by its age.
 *
 * The cache must outlive a request and be shared by the refresh command and the app: FileCache on one
 * machine, or your own (Redis, say). MemoryCache is neither. A cache that fails throws its own exception. A copy is kept as text (serialize(), read back allowing
 * stdClass alone), so it reads the same from a cache that writes JSON, where a nested list of keys returns as an object.
 */
final class Shelf
{
    /** @param (Closure(): int)|null $now seconds since the epoch (for tests) */
    public function __construct(private readonly CacheInterface $cache, private readonly ?Closure $now = null)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @return bool false when the cache did not keep it
     */
    public function put(string $source, string $key, array $data, Tuning $tuning): bool
    {
        return $this->cache->set(self::cacheKey('shelf', $source, $key), serialize(['at' => $this->now(), 'data' => $data]), $tuning->keepFor);
    }

    /** @return array{at: int, is_stale: bool, data: array<string, mixed>}|null null when there is none, or it is past keepFor */
    public function get(string $source, string $key, Tuning $tuning): ?array
    {
        $text = $this->cache->get(self::cacheKey('shelf', $source, $key));
        $kept = is_string($text) ? @unserialize($text, ['allowed_classes' => [stdClass::class]]) : null;
        if (!is_array($kept) || !is_int($kept['at'] ?? null) || !is_array($kept['data'] ?? null)) {
            return null;
        }
        $age = $this->now() - $kept['at'];
        return $age >= $tuning->keepFor ? null : ['at' => $kept['at'], 'is_stale' => $age >= $tuning->freshFor, 'data' => $kept['data']];
    }

    /**
     * Takes a copy off the Shelf: the source is fetch_failed for that key until the next refresh.
     *
     * @return bool false when the cache did not delete it
     */
    public function forget(string $source, string $key): bool
    {
        return $this->cache->delete(self::cacheKey('shelf', $source, $key));
    }

    private function now(): int
    {
        return $this->now !== null ? ($this->now)() : time();
    }

    /** A key every PSR-16 cache accepts, and never one of DataSourceService's, so clearing those leaves the Shelf. */
    public static function cacheKey(string $what, string $source, string $key): string
    {
        return "logictapcraft_{$what}_" . sha1(json_encode([$source, $key], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
