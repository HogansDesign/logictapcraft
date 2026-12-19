<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

/** Records nothing: hits switched off. */
final class NoRuleHits implements RuleHitsInterface
{
    public function record(Run $run): void
    {
    }
}
