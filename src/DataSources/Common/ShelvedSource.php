<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use LogicTapcraft\DataSources\DataSourceInterface;

/**
 * A data source that answers only from the Shelf: a tap that reads it never waits on its provider. The
 * Refresher keeps its copies fresh, on a timer, through a Feed. Its getCacheTTL() is 0: the Shelf is its
 * cache, and a second one in front would hide a copy's age.
 */
interface ShelvedSource extends DataSourceInterface
{
    /** @return list<string> every key to keep on the Shelf: what the Refresher downloads */
    public function keys(): array;

    /** How its copies are kept fresh. */
    public function tuning(): Tuning;
}
