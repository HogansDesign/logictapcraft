<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Support;

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Repositories\ArrayRuleRepository;

/**
 * An in-memory RuleRepositoryInterface for tests: no database, no file. The placement rules are
 * ArrayRuleRepository's, the ones JsonFileRuleRepository keeps; the rules are open to a test as
 * $rules. Seeded with the full operator catalog's names.
 */
class InMemoryRuleRepository extends ArrayRuleRepository
{
    /** Every operator the engine reads: Rule's own list, never a copy that could fall behind it. */
    public const array OPERATORS = Rule::OPERATOR_ENUM;

    /** @var array<int, array<string, mixed>> id => the rule, in editor form */
    public array $rules = [];

    protected function knowsOperator(string $name): bool
    {
        return in_array($name, self::OPERATORS, true);
    }

    /** The next id after the highest in use, so a test may also write rows into $rules straight. */
    protected function newId(): int
    {
        return $this->highestId() + 1;
    }

    public function operators(): array
    {
        return array_map(static fn(string $n): array => ['name' => $n, 'type' => 'STRING', 'description' => null], self::OPERATORS);
    }
}
