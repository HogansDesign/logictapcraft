<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource\Example;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The unit test: does the source answer what your rules expect? The contract test cannot know that; you do. */
final class OrderSourceTest extends TestCase
{
    #[Test]
    public function anOrderIsAnsweredWithTheValuesRulesRead(): void
    {
        $order = (new OrderSource(__DIR__ . '/fixtures'))->fetch(['foreign_key' => '1001']);

        self::assertSame(['number' => 1001, 'status' => 'PAID', 'total' => 180.5], $order);
    }
}
