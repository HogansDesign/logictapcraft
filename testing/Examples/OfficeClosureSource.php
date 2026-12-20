<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\DataSources\Common\Shelf;
use LogicTapcraft\DataSources\Common\ShelvedSource;
use LogicTapcraft\DataSources\Common\Tuning;
use LogicTapcraft\Exceptions\DataSourceException;
use RuntimeException;
use Throwable;

/**
 * Which days each office is closed, as another organization publishes them, for the rules to read:
 *
 *     load('closure', 'harbor')
 *     closure   { updated_at: "2026-11-15 12:00:00", is_stale: false, dates: ["2026-11-26", "2026-12-25"] }
 *
 *     target    request.start   not_in_set   {{ closure.dates }}
 *
 * It answers only from the Shelf, which the Refresher fills through a Feed. The values sit in one known structure,
 * whatever the provider's looks like: an office with no closures has an empty list, never a missing one.
 */
final class OfficeClosureSource implements ShelvedSource
{
    public const string NAME = 'closure';

    /** A copy is fresh for an hour and kept for a day. Past five failures the provider rests for ten minutes. */
    public const int FRESH_FOR = 3600;
    public const int KEEP_FOR = 86400;
    public const int TIMEOUT = 10;
    public const int BREAK_AFTER = 5;
    public const int BREAK_FOR = 600;

    /** @param list<string> $offices the offices to keep: the only ones downloaded and answered */
    public function __construct(
        private readonly Shelf $shelf,
        private readonly array $offices,
        private readonly Tuning $tuning = new Tuning(self::FRESH_FOR, self::KEEP_FOR, self::TIMEOUT, self::BREAK_AFTER, self::BREAK_FOR),
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function keys(): array
    {
        return $this->offices;
    }

    public function tuning(): Tuning
    {
        return $this->tuning;
    }

    public function validate(array $criteria): array
    {
        $office = $criteria['foreign_key'] ?? null;
        return is_string($office) && preg_match('/^[a-z]+$/D', $office) === 1 ? [] : ['"foreign_key" must be an office\'s plain name.'];
    }

    public function fetch(array $criteria = []): array
    {
        $office = $criteria['foreign_key'] ?? null;
        if (!in_array($office, $this->offices, true)) {
            throw DataSourceException::noRecord(self::NAME, 'this office is not one it keeps.');
        }
        try {
            $copy = $this->shelf->get(self::NAME, $office, $this->tuning);
        } catch (Throwable $e) {
            throw DataSourceException::fetchFailed(self::NAME, $e);
        }
        if ($copy === null) {
            throw DataSourceException::fetchFailed(self::NAME, new RuntimeException("No copy for $office: has the refresh run?"));
        }
        return ['updated_at' => gmdate('Y-m-d H:i:s', $copy['at']), 'is_stale' => $copy['is_stale']] + $copy['data'];
    }

    public function getCacheKey(array $criteria): string
    {
        return (string) json_encode($criteria['foreign_key'] ?? null);
    }

    public function getCacheTTL(): int
    {
        return 0;
    }
}
