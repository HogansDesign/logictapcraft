<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource\Example;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Testing\DataSource\DataSourceContractTestCase;

/** The contract test: can Tapcraft read this source? Fill in the five methods; the checks come with the class it extends. */
final class OrderSourceContractTest extends DataSourceContractTestCase
{
    protected function source(): DataSourceInterface
    {
        return new OrderSource(__DIR__ . '/fixtures');
    }

    protected function answeredCriteria(): array
    {
        return ['foreign_key' => '1001'];
    }

    protected function otherAnsweredCriteria(): array
    {
        return ['foreign_key' => '1002'];
    }

    protected function noRecordCriteria(): array
    {
        return ['foreign_key' => '9999'];
    }

    protected function refusedCriteria(): array
    {
        return ['foreign_key' => '../1001'];
    }
}
