<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources;

use DateInterval;
use DateTimeImmutable;
use LogicTapcraft\Exceptions\CacheKeyException;

/**
 * What MemoryCache and FileCache do alike: PSR-16's many-key forms, each over the cache's own get(), set() and
 * delete(), and a TTL read as seconds.
 *
 * @internal
 */
trait ManyKeys
{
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
        $all = true;
        foreach ($given as $key) {
            $all = $this->delete($key) && $all;
        }
        return $all;
    }

    /** A PSR-16 TTL in seconds, an interval counted from the epoch; null keeps a value with no end. */
    private static function seconds(null|int|DateInterval $ttl): ?int
    {
        if ($ttl instanceof DateInterval) {
            $start = new DateTimeImmutable('@0');
            return $start->add($ttl)->getTimestamp() - $start->getTimestamp();
        }
        return $ttl;
    }
}
