<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use LogicTapcraft\Exceptions\DataSourceException;
use RuntimeException;
use Throwable;

/**
 * What every source that answers from the Shelf does alike, written once: its Tuning from five constants of your class, a
 * cache key that is what it was asked, no cache of its own in front of the Shelf, and one read of its copies that says how
 * old the oldest is. Extend it and write what is yours: getName(), keys(), validate(), shelf(), and fetch(), which hands
 * fromShelf() what each part of the answer reads and how a copy becomes that part.
 *
 *     public function fetch(array $criteria = []): array
 *     {
 *         $parts = [];
 *         foreach (explode(',', (string) ($criteria['foreign_key'] ?? '')) as $key) {
 *             $parts[$key] = [$key];   // each part of the answer, by its key: the Shelf keys it reads
 *         }
 *         return $this->fromShelf($this->shelf, $parts, static fn(array $copies): array => $copies[0]);
 *     }
 *
 * A source written on ShelvedSource alone, without it, works as before.
 */
abstract class ShelvedSourceBase implements ShelvedSource
{
    /** Yours to change, in seconds (BREAK_AFTER is a count): fresh for FRESH_FOR, kept KEEP_FOR; see Tuning. */
    public const int FRESH_FOR = 600;
    public const int KEEP_FOR = 7200;
    public const int TIMEOUT = 10;
    public const int BREAK_AFTER = 3;
    public const int BREAK_FOR = 600;

    /**
     * The Shelf it reads its copies from: a refresh puts them there (the sources' refresh command and a host that refreshes
     * read it here), so the two can never be wired to different caches.
     */
    abstract public function shelf(): Shelf;

    public function tuning(): Tuning
    {
        return new Tuning(static::FRESH_FOR, static::KEEP_FOR, static::TIMEOUT, static::BREAK_AFTER, static::BREAK_FOR);
    }

    /** What it was asked: the same request is the same key. */
    public function getCacheKey(array $criteria): string
    {
        return (string) json_encode($criteria['foreign_key'] ?? null);
    }

    /** 0: the Shelf is its cache, and a second one in front would hide a copy's age. */
    public function getCacheTTL(): int
    {
        return 0;
    }

    /**
     * The answer, read off the Shelf: each part by its key, as $each makes it from the copies of the Shelf keys it reads,
     * beside updated_at (the oldest copy's time, UTC) and is_stale (true when any copy is past FRESH_FOR). A copy that can't
     * be read, or that is not kept (never refreshed, or past KEEP_FOR), fails the whole answer, fetch_failed: never a part
     * left out.
     *
     * @param array<string, list<string>> $parts each part of the answer, by its key: the Shelf keys it reads, one or more
     * @param callable(list<array<string, mixed>>, string): mixed $each a part made from its copies' data, in the order of its keys, and its key
     * @return array<string, mixed>
     * @throws DataSourceException fetch_failed, for a copy that can't be read or is not kept
     */
    protected function fromShelf(Shelf $shelf, array $parts, callable $each): array
    {
        $oldest = null;
        $stale = false;
        $answer = [];
        foreach ($parts as $key => $shelfKeys) {
            $copies = [];
            foreach ($shelfKeys as $shelfKey) {
                try {
                    $copy = $shelf->get($this->getName(), $shelfKey, $this->tuning());
                } catch (Throwable $e) {
                    throw DataSourceException::fetchFailed($this->getName(), $e);
                }
                if ($copy === null) {
                    throw DataSourceException::fetchFailed($this->getName(), new RuntimeException("Nothing is kept for $shelfKey yet: has the refresh run?"));
                }
                $oldest = min($oldest ?? $copy['at'], $copy['at']);
                $stale = $stale || $copy['is_stale'];
                $copies[] = $copy['data'];
            }
            $answer[$key] = $each($copies, (string) $key);
        }
        return ['updated_at' => $oldest === null ? null : gmdate('Y-m-d H:i:s', $oldest), 'is_stale' => $stale] + $answer;
    }
}
