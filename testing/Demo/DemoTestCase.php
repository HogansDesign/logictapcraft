<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Demo;

use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\Testing\Support\TestHelpers;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * What the demo's tests share: the demo's own clock (2026-11-15, noon UTC, the day its files are written
 * for), a logger, and the shipped tests' helpers (TestHelpers: a scratch folder, the refusal a piece of code
 * throws). The demo's tests ship with the package as worked tests
 * of its headless demo, its file server and its data source: run them with the package's
 * testing/phpunit.xml.dist, and start your own tests from them. They need PHP and PHPUnit only.
 */
abstract class DemoTestCase extends TestCase
{
    use TestHelpers;

    /** The demo's today: its holidays, policies and default request are written for it. */
    public const string NOW = '2026-11-15T12:00:00Z';

    /** The package's public/ folder: the demo, its page module and its data. */
    protected const string PUBLIC_DIR = __DIR__ . '/../../public';

    protected DateTimeImmutable $now;

    protected LoggerInterface $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new DateTimeImmutable(self::NOW, new DateTimeZone('UTC'));
        $this->logger = new NullLogger();
    }

    protected function tearDown(): void
    {
        $this->removeScratch();
        parent::tearDown();
    }

    /**
     * A result's engine_error as text: one "Rule <id> (sequence <n>): <message>" per rule that dropped
     * out, joined by " | " (the whole run's message when none did), or null when there is none.
     *
     * @param array<string, mixed> $result
     */
    protected static function droppedText(array $result): ?string
    {
        $error = $result['engine_error'] ?? null;
        if ($error === null) {
            return null;
        }
        $error = json_decode((string) json_encode($error), true);
        if ($error['dropped'] === []) {
            return $error['message'];
        }
        return implode(' | ', array_map(static fn(array $d): string => sprintf('Rule %s (sequence %s): %s',
            $d['rule']['id'] ?? '?', $d['rule']['sequence'] ?? '?', $d['message']), $error['dropped']));
    }
}
