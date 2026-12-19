<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\Testing\CallerTrustContractTestCase;

/**
 * The data source check for a source that checks its caller, held to OfficeScopedSource over the
 * package's own FileDataSource: built for a caller who may see every office the requests name, and, for
 * the untrusted caller, for one who may see lakeside only. Copy it for a source of your own that checks
 * its caller: build it in source() for a caller it trusts, and in untrustedSource() for one it does not.
 */
final class OfficeScopedSourceContractTest extends CallerTrustContractTestCase
{
    private static function policies(): FileDataSource
    {
        return new FileDataSource('policy', __DIR__ . '/data', 'policy-{office}.json');
    }

    protected function source(): DataSourceInterface
    {
        return new OfficeScopedSource(self::policies(), ['harbor', 'lakeside', 'ridgeview']);
    }

    protected function untrustedSource(): DataSourceInterface
    {
        return new OfficeScopedSource(self::policies(), ['lakeside']);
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
