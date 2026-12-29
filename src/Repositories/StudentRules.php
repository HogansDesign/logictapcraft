<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use Closure;

/**
 * One student's rules in an ArrayRuleRepository (its forStudent()): each call is the store's own, run on that
 * student's rules alone (ArrayRuleRepository::within()), so the one store stays the only copy.
 */
final class StudentRules implements StudentRulesInterface, RuleHistoryInterface
{
    /** @param string $student one the store has checked (ArrayRuleRepository::forStudent()) */
    public function __construct(private readonly ArrayRuleRepository $store, private readonly string $student)
    {
    }

    public function forStudent(string $student): StudentRulesInterface
    {
        return $this->store->forStudent($student);
    }

    public function clearStudent(string $student): int
    {
        return $this->store->clearStudent($student);
    }

    public function all(): array
    {
        return $this->store->within($this->student, fn(): array => $this->store->all());
    }

    public function tapRules(string $type, string $area): array
    {
        return $this->store->within($this->student, fn(): array => $this->store->tapRules($type, $area));
    }

    public function find(int $id): ?array
    {
        return $this->store->within($this->student, fn(): ?array => $this->store->find($id));
    }

    public function history(int $ruleId): array
    {
        return $this->store->within($this->student, fn(): array => $this->store->history($ruleId));
    }

    public function save(array $rule, string $updatedBy): array
    {
        return $this->store->within($this->student, fn(): array => $this->store->save($rule, $updatedBy));
    }

    public function delete(int $id, string $updatedBy, ?Closure $refuse = null): ?array
    {
        return $this->store->within($this->student, fn(): ?array => $this->store->delete($id, $updatedBy, $refuse));
    }

    public function counts(): array
    {
        return $this->store->within($this->student, fn(): array => $this->store->counts());
    }

    public function highestSequence(string $type, string $area): int
    {
        return $this->store->within($this->student, fn(): int => $this->store->highestSequence($type, $area));
    }

    public function sequenceTaken(string $type, string $area, int $sequence, ?int $exceptId = null): bool
    {
        return $this->store->within($this->student, fn(): bool => $this->store->sequenceTaken($type, $area, $sequence, $exceptId));
    }

    public function place(array $rule, string $updatedBy, bool $makeRoom): array
    {
        return $this->store->within($this->student, fn(): array => $this->store->place($rule, $updatedBy, $makeRoom));
    }

    public function operators(): array
    {
        return $this->store->operators();
    }
}
