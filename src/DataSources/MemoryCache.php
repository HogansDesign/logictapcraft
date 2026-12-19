<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources;

use DateInterval;
use DateTimeImmutable;
use LogicTapcraft\Exceptions\CacheKeyException;
use Psr\SimpleCache\CacheInterface;

/**
 * A PSR-16 cache that lives for one PHP request: DataSourceService's default, and enough for a single
 * evaluation. A host that keeps answers between requests passes its own PSR-16 cache instead.
 *
 * A key is 1 to 64 of A-Z, a-z, 0-9, _ and . (what PSR-16 requires every cache to accept); any other is
 * refused with a CacheKeyException. A TTL of null keeps a value for the request; 0 or less deletes it.
 * A value is kept as a copy (serialized), as a cache outside the request keeps it: changing an object
 * after set() or after get() never changes what is kept. One that can't be serialized is not kept: set()
 * answers false.
 */
final class MemoryCache implements CacheInterface
{
    /** @var array<string, array{string, ?float}> key => [the value serialized, expires at, or null for never] */
    private array $entries = [];

    /** @param (callable(): float)|null $clock seconds since the epoch (for tests); defaults to microtime */
    public function __construct(private readonly mixed $clock = null)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        CacheKeyException::legal($key);
        if (!isset($this->entries[$key])) {
            return $default;
        }
        [$kept, $expires] = $this->entries[$key];
        if ($expires !== null && $this->now() >= $expires) {
            unset($this->entries[$key]);
            return $default;
        }
        return unserialize($kept);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        CacheKeyException::legal($key);
        $seconds = self::seconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            unset($this->entries[$key]);
            return true;
        }
        try {
            $kept = serialize($value);
        } catch (\Throwable) {
            // A closure, say: PHP refuses to serialize it, and PSR-16 answers false for a value not kept.
            return false;
        }
        $this->entries[$key] = [$kept, $seconds === null ? null : $this->now() + $seconds];
        return true;
    }

    public function delete(string $key): bool
    {
        CacheKeyException::legal($key);
        unset($this->entries[$key]);
        return true;
    }

    public function clear(): bool
    {
        $this->entries = [];
        return true;
    }

    /** @return array<string, mixed> */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = $this->get(CacheKeyException::legal($key), $default);
        }
        return $out;
    }

    /** Every key is checked before anything is written; false when a value could not be kept (PSR-16). */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $given = [];
        foreach ($values as $key => $value) {
            $given[] = [CacheKeyException::legal((string) $key), $value];
        }
        $all = true;
        foreach ($given as [$key, $value]) {
            $all = $this->set($key, $value, $ttl) && $all;
        }
        return $all;
    }

    /** Every key is checked before anything is deleted. */
    public function deleteMultiple(iterable $keys): bool
    {
        $given = [];
        foreach ($keys as $key) {
            $given[] = CacheKeyException::legal($key);
        }
        foreach ($given as $key) {
            unset($this->entries[$key]);
        }
        return true;
    }

    public function has(string $key): bool
    {
        CacheKeyException::legal($key);
        return isset($this->entries[$key]) && ($this->entries[$key][1] === null || $this->now() < $this->entries[$key][1]);
    }

    private function now(): float
    {
        return $this->clock !== null ? (float) ($this->clock)() : microtime(true);
    }

    private static function seconds(null|int|DateInterval $ttl): ?int
    {
        if ($ttl instanceof DateInterval) {
            $start = new DateTimeImmutable('@0');
            return $start->add($ttl)->getTimestamp() - $start->getTimestamp();
        }
        return $ttl;
    }
}
