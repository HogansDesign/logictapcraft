<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use Closure;
use Psr\SimpleCache\CacheInterface;

/**
 * Leaves a provider alone once it keeps failing. After breakAfter failures in a row it opens, and nothing is
 * downloaded for breakFor seconds; then one try is let through, and a success closes it, a failure opens it
 * again. Counted per source and key, in the host's cache, so every server shares the count.
 */
final class Breaker
{
    /** How long a count is remembered with no further failure, at least: a day. */
    private const int REMEMBER = 86400;

    /** @param (Closure(): int)|null $now seconds since the epoch (for tests) */
    public function __construct(private readonly CacheInterface $cache, private readonly ?Closure $now = null)
    {
    }

    public function isOpen(string $source, string $key): bool
    {
        return $this->now() < $this->state($source, $key)['until'];
    }

    public function succeeded(string $source, string $key): void
    {
        $this->cache->delete(Shelf::cacheKey('breaker', $source, $key));
    }

    public function failed(string $source, string $key, Tuning $tuning): void
    {
        $failures = $this->state($source, $key)['failures'] + 1;
        $until = $failures >= $tuning->breakAfter ? $this->now() + $tuning->breakFor : 0;
        $this->cache->set(Shelf::cacheKey('breaker', $source, $key), ['failures' => $failures, 'until' => $until],
            max(self::REMEMBER, 2 * $tuning->breakFor));
    }

    /** @return array{failures: int, until: int} */
    private function state(string $source, string $key): array
    {
        $kept = $this->cache->get(Shelf::cacheKey('breaker', $source, $key));
        return is_array($kept) && is_int($kept['failures'] ?? null) && is_int($kept['until'] ?? null)
            ? ['failures' => $kept['failures'], 'until' => $kept['until']]
            : ['failures' => 0, 'until' => 0];
    }

    private function now(): int
    {
        return $this->now !== null ? ($this->now)() : time();
    }
}
