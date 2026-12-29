<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use stdClass;

/**
 * Storage for the Practice Lane's data sources: the data a student's rules are run on, as the engine
 * reads it (one record per source, {"order": {"total": 420}}), kept beside the practice store's rules.
 * Each data source belongs to one student (student_email, the user acting), who has at most one, beside
 * their rules (StudentRulesInterface): neither is kept or deleted by the other.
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

    /** Deletes the student's data source. Whether they had one. */
    public function delete(string $student): bool;
}
