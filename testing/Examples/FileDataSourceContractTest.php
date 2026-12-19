<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\Testing\DataSourceContractTestCase;

/**
 * The data source check held to the package's own FileDataSource: an office's leave policy, one JSON
 * file per office in data/. A FileDataSource trusts every caller, so it extends the data source check
 * alone (OfficeScopedSourceContractTest shows a source that checks its caller). Copy it for a source of
 * your own: build your source in source(), and name the requests it answers and refuses.
 */
final class FileDataSourceContractTest extends DataSourceContractTestCase
{
    protected function source(): DataSourceInterface
    {
        return new FileDataSource('policy', __DIR__ . '/data', 'policy-{office}.json');
    }

    protected function answeredCriteria(): array
    {
        return ['office' => 'harbor'];
    }

    protected function otherAnsweredCriteria(): array
    {
        return ['office' => 'lakeside'];
    }

    protected function noRecordCriteria(): array
    {
        return ['office' => 'ridgeview'];
    }

    protected function refusedCriteria(): array
    {
        return ['office' => '../harbor'];
    }
}
