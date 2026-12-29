<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource\Support;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * A PSR-3 logger for tests: keeps every record in memory, so a test can assert on what was logged
 * (messages('error'), messages('warning'), …). No I/O.
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
    }

    /** @return list<string> the messages logged at one PSR-3 level */
    public function messages(string $level): array
    {
        return array_values(array_map(
            static fn(array $r): string => $r['message'],
            array_filter($this->records, static fn(array $r): bool => $r['level'] === $level)
        ));
    }
}
