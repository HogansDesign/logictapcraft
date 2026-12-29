<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

/**
 * A practice store: a rule store that keeps each student's rules apart (the Practice Lane's). forStudent() is the
 * store as one student has it, and every call on it reads, numbers, changes and deletes that student's rules alone:
 * two students may each hold rule 1 of the same type and area, and another student's rule is one the store does not
 * hold (find() answers null, a delete null, an update is refused). A rule added through it is that student's for good.
 * Whose a rule is, is never part of the rule: no read shows it.
 *
 * The store itself, not narrowed, reads every student's rules; the Practice Lane never asks it for any.
 * A store of your own keeps what is said here.
 */
interface StudentRulesInterface extends RuleRepositoryInterface
{
    /**
     * The store as one student has it: any text but blank (PracticeData::studentProblem()).
     *
     * @throws \InvalidArgumentException when $student is not one a store can keep
     */
    public function forStudent(string $student): StudentRulesInterface;

    /**
     * Deletes every rule of one student, switched on or off, with its history: all at once. No other student's
     * rule changes.
     *
     * @return int how many were deleted; 0 when they had none
     */
    public function clearStudent(string $student): int;
}
