<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\DataSources\Common\Feed;
use LogicTapcraft\DataSources\Common\Shelf;
use LogicTapcraft\DataSources\Common\ShelvedSource;
use LogicTapcraft\Testing\ShelvedSourceContractTestCase;

/**
 * The data source check for a source that answers from the Shelf, held to OfficeClosureSource. Copy it for a
 * source of your own that reads another organization's service: its feed here answers what was recorded, so no
 * test calls the provider.
 */
final class OfficeClosureSourceContractTest extends ShelvedSourceContractTestCase
{
    protected function shelvedSource(Shelf $shelf): ShelvedSource
    {
        return new OfficeClosureSource($shelf, ['harbor', 'lakeside']);
    }

    protected function feed(): Feed
    {
        return new class implements Feed {
            public function download(string $key, int $timeout): array
            {
                return ['dates' => ['harbor' => ['2026-11-26', '2026-12-25'], 'lakeside' => []][$key]];
            }
        };
    }

    protected function answeredCriteria(): array
    {
        return ['foreign_key' => 'harbor'];
    }

    protected function otherAnsweredCriteria(): array
    {
        return ['foreign_key' => 'lakeside'];
    }

    protected function noRecordCriteria(): array
    {
        return ['foreign_key' => 'ridgeview'];
    }

    protected function refusedCriteria(): array
    {
        return ['foreign_key' => '../harbor'];
    }
}
