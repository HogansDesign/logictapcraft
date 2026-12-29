<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Backend;

use DateInterval;
use DateTimeImmutable;
use LogicTapcraft\Exceptions\CacheKeyException;
use Predis\ClientInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * A PSR-16 cache in Redis, over a Predis client of yours (composer require predis/predis), for what Tapcraft keeps in a
 * host's cache: the data sources' answers (DataSourceService), the rule cache's sets (TapRulesCache) and the Practice
 * Lane's sandboxes. Kept as JSON, for the TTL given in seconds (a DateInterval as its seconds); a TTL of null keeps a
 * value until it is deleted, 0 or less deletes it. An entry that is not JSON is a miss, as a damaged one is in FileCache.
 * A key is what PSR-16 requires every cache to accept (1 to 64 of A-Z, a-z, 0-9, _ and .); any other is refused. clear()
 * answers false and empties nothing: your Redis may hold more than Tapcraft's keys. deleteMatching() deletes by a prefix.
 *
 * Starter code: use it as it is, or copy it and make it yours.
 */
final class RedisCache implements CacheInterface
{
    /** @param ClientInterface $redis your connection: new Predis\Client(['host' => …]). Predis connects at the first command, never here */
    public function __construct(private readonly ClientInterface $redis)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        CacheKeyException::legal($key);
        $raw = $this->redis->get($key);
        if (!is_string($raw) || !json_validate($raw)) {
            return $default;
        }
        // Objects kept, as the answer was before it was kept: {} stays an object, and only the top level
        // (a source's answer is an array) is made an array again.
        $value = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        return $value instanceof \stdClass ? get_object_vars($value) : $value;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        CacheKeyException::legal($key);
        $seconds = $ttl instanceof DateInterval
            ? (new DateTimeImmutable('@0'))->add($ttl)->getTimestamp()
            : $ttl;
        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $status = $seconds === null ? $this->redis->set($key, $json) : $this->redis->setex($key, $seconds, $json);
        return (string) $status === 'OK';
    }

    public function delete(string $key): bool
    {
        CacheKeyException::legal($key);
        $this->redis->del($key);
        return true;
    }

    public function clear(): bool
    {
        return false;
    }

    /** Deletes every data-source answer kept (the keys DataSourceService::cacheKey() writes) and answers how many. */
    public function clearDataSources(): int
    {
        return $this->deleteMatching(self::DATA_SOURCE_PREFIX);
    }

    /**
     * Deletes every key that starts with $prefix, found by SCAN (never KEYS: it would block Redis),
     * and answers how many were deleted.
     */
    public function deleteMatching(string $prefix): int
    {
        $pattern = addcslashes($prefix, '*?[]\\') . '*';
        $deleted = 0;
        $cursor = '0';
        do {
            [$cursor, $keys] = $this->redis->scan($cursor, ['MATCH' => $pattern, 'COUNT' => 500]);
            if ($keys !== []) {
                $deleted += (int) $this->redis->del($keys);
            }
        } while ((string) $cursor !== '0');
        return $deleted;
    }

    /** The prefix of every key DataSourceService::cacheKey() writes. */
    public const string DATA_SOURCE_PREFIX = 'logictapcraft_source_';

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
        $ok = true;
        foreach ($given as [$key, $value]) {
            $ok = $this->set($key, $value, $ttl) && $ok;
        }
        return $ok;
    }

    /** Every key is checked before anything is deleted. */
    public function deleteMultiple(iterable $keys): bool
    {
        $given = [];
        foreach ($keys as $key) {
            $given[] = CacheKeyException::legal($key);
        }
        foreach ($given as $key) {
            $this->delete($key);
        }
        return true;
    }

    public function has(string $key): bool
    {
        CacheKeyException::legal($key);
        $raw = $this->redis->get($key);
        return is_string($raw) && json_validate($raw);
    }
}
