<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources\Common;

use InvalidArgumentException;

/** How a shelved source is kept fresh, in seconds. Each source states its own as constants; the host overrides any. */
final readonly class Tuning
{
    /**
     * @param int $freshFor a copy younger than this is fresh
     * @param int $keepFor past fresh, a copy is still answered, marked stale, until this age; then it is gone
     * @param int $timeout the longest each request of a download may take, in seconds
     * @param int $breakAfter failures in a row before the provider is left alone
     * @param int $breakFor how long it is left alone
     */
    public function __construct(
        public int $freshFor,
        public int $keepFor,
        public int $timeout,
        public int $breakAfter,
        public int $breakFor,
    ) {
        foreach (get_object_vars($this) as $name => $value) {
            if ($value < 1) {
                throw new InvalidArgumentException("Invalid tuning: $name is $value, and must be 1 or more.");
            }
        }
        if ($keepFor < $freshFor) {
            throw new InvalidArgumentException("Invalid tuning: keepFor ($keepFor) is less than freshFor ($freshFor).");
        }
    }
}
