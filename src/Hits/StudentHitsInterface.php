<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

/**
 * A practice store's rule hits that can be narrowed to one student's rules: the Practice Lane asks forStudent(), so a
 * student's report names their rules alone, and a page's run may name no other student's. A recorder that does not
 * implement it is used as it is, its report every student's.
 *
 * Shipped: RuleHitRepository (MySQL).
 */
interface StudentHitsInterface extends RuleHitsInterface
{
    /** The recorder, and its report when it has one, on one student's rules. */
    public function forStudent(string $student): RuleHitsInterface;
}
