<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource\Example;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;

/**
 * A data source to copy: an order by its number, read from a folder of files. Rules read it as "order.total" and
 * "order.status". In yours, record() asks your own system: a database, a service, a spreadsheet.
 */
final class OrderSource implements DataSourceInterface
{
    public function __construct(private readonly string $folder)
    {
    }

    public function getName(): string
    {
        return 'order';
    }

    public function validate(array $criteria): array
    {
        return preg_match('/^\d{1,9}$/D', (string) ($criteria['foreign_key'] ?? '')) === 1 ? [] : ['Name an order by its number.'];
    }

    public function fetch(array $criteria = []): array
    {
        $record = $this->record((string) $criteria['foreign_key']);
        if ($record === null) {
            throw DataSourceException::noRecord($this->getName(), 'There is no order with that number.');
        }
        // Only what your rules read, each value with the type they expect.
        return ['number' => $record['number'], 'status' => $record['status'], 'total' => $record['total']];
    }

    public function getCacheKey(array $criteria): string
    {
        return 'order-' . $criteria['foreign_key'];
    }

    public function getCacheTTL(): int
    {
        return 60;
    }

    /** @return array<string, mixed>|null */
    private function record(string $number): ?array
    {
        $file = "{$this->folder}/order-{$number}.json";
        return is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : null;
    }
}
