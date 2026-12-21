<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use stdClass;

/**
 * Storage for the Practice Lane's data sources: the data a student's rules are run on, as the engine
 * reads it (one record per source, {"order": {"total": 420}}), kept beside the practice store's rules.
 * Each data source belongs to one student (student_email, the user acting), who has at most one. A data
 * source owns the rules attached to it (attachRule()): deleting it deletes them; deleting a rule keeps it.
 *
 * Its data crosses this boundary decoded with objects kept (stdClass), so an empty record {} stays {}.
 * A student is any text but blank (PracticeData::studentProblem()), never checked for a form.
 *
 * @phpstan-type PracticeData array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}
 */
interface PracticeDataRepositoryInterface
{
    /** @return array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}|null the student's data source, or null when they have none */
    public function find(string $student): ?array;

    /**
     * Saves the student's data: creates their data source when they have none, else replaces its data.
     * The student is who saves it (updated_by). Returns it. The data must pass PracticeData::problem()
     * (the caller checks; the store refuses what fails).
     *
     * @return array{id: int, student_email: string, data: stdClass, updated_by: string, updated_at: string, created_at: string}
     */
    public function save(stdClass $data, string $student): array;

    /**
     * Attaches a practice rule to the student's data source: deleted with it. A rule has one data source:
     * one attached to another student's is taken from theirs (the practice store's rules are shared; the
     * last to attach one owns it). Refused when the student has none, and when the practice store holds no
     * rule $ruleId (PracticeData::noSuchRule()): never a quiet no-op.
     */
    public function attachRule(string $student, int $ruleId): void;
}
