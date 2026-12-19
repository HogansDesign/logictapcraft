<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

use Closure;

/**
 * Storage for rules and the operator catalog, as the Rule Editor uses it.
 *
 * Rules cross this boundary in EDITOR form: target and sub_rule/reaction as decoded arrays, criteria as
 * the stored text, the operator by name. An implementation converts to and from the stored row.
 *
 * A refusal (save() or place() asked for what would leave a gap, a full set, sub-rules out of order) is an
 * InvalidArgumentException, thrown before anything is written: the Rule Editor answers it 422. Anything
 * else thrown is a failure (the editor tries a save once more, then answers 500).
 *
 * @phpstan-type EditorRule array{
 *   id?: int, active: int, type: string, area: string, sequence: int, target: list<string>,
 *   operator_name: string, criteria: ?string, sub_rule: ?list<array<string, mixed>>,
 *   on_fail: string, on_pass: string, reaction: ?list<array<string, mixed>>,
 *   pass: ?string, fail: ?string, warn: ?string, description: ?string,
 *   updated_by?: string, updated_at?: string, created_at?: string
 * }
 */
interface RuleRepositoryInterface extends RuleSourceInterface
{
    /** @return list<array<string, mixed>> every rule, ordered by type, area, sequence */
    public function all(): array;

    /**
     * One tap's rules: the ACTIVE rules for (type, area), in sequence order (RuleSourceInterface, narrowed:
     * a store that keeps both answers only the switched-on ones).
     *
     * @return list<array<string, mixed>>
     */
    public function tapRules(string $type, string $area): array;

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;

    /**
     * Inserts the rule (no id, or id 0) at the end of its set, or updates it (its id) in its place.
     * Returns the saved rule. Refused before anything is written (Numbering) when that would leave a
     * gap: a new rule at any sequence but the end of its set, an update that moves its rule (place()
     * moves one), or sub-rules not numbered 1 … n under it.
     *
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    public function save(array $rule, string $updatedBy): array;

    /**
     * Deletes the rule and numbers its set 1 … n again, all at once: every rule after it moves down,
     * recording $updatedBy and the time, its sub-rules renamed with it; the rules before it are untouched. Null when there is no such rule.
     *
     * $refuse, when given, is asked once, with the rule as the store holds it, in the same unit as the delete and
     * once nothing else can change the rule (MySQL: after its set is locked and the row read FOR UPDATE): a throw
     * from it refuses the delete, nothing written, and is thrown on as it came. So the caller's checks (the Rule
     * Editor's: switched off, not in a reserved set) hold of the rule deleted, never of a read another author's save
     * may have changed since. It is not asked when there is no such rule.
     *
     * @param (Closure(array<string, mixed>): void)|null $refuse
     * @return list<array{id: int, type: string, area: string, from: int, to: int}>|null every rule moved
     */
    public function delete(int $id, string $updatedBy, ?Closure $refuse = null): ?array;

    /**
     * How many rules the store holds, and how many of them are switched on: what a health check reports,
     * counted by the store rather than by reading every rule.
     *
     * @return array{rules: int, active: int}
     */
    public function counts(): array;

    /** The highest sequence in (type, area), switched-off rules counted: the end of the set. 0 when the set has no rule. */
    public function highestSequence(string $type, string $area): int;

    /** True when another rule already uses (type, area, sequence). */
    public function sequenceTaken(string $type, string $area, int $sequence, ?int $exceptId = null): bool;

    /**
     * Saves the rule into its (type, area), keeping the set numbered 1 … n with no gap: the rule is lifted
     * out of the place it held, its old set and its new one close up, then it is placed. Kept where it
     * was when its place did not change; with $makeRoom (the editor's move) at the place typed, counted
     * in the closed-up set, the rest from there moving one place later; without it at the place typed if
     * that is the end, or else at the end ('taken'). A place past the end is the end ('past_end'). Every
     * rule whose place changed records $updatedBy and the time (a rule put back where it was, as by a save
     * in place, records nothing), and its sub-rules are renamed with it, as the rule's
     * own are (Rule::underParent()). All at once: either every move and the save are stored, or none is.
     * Its sub-rules must be numbered 1 … n under it: refused before anything is written otherwise.
     *
     * @param array<string, mixed> $rule in editor form, as save() takes it
     * @return array{rule: array<string, mixed>, shifted: list<array{id: int, type: string, area: string, from: int, to: int}>, placed: ?string}
     *         the saved rule; every other rule whose sequence changed; why its sequence is not the one
     *         typed ('taken', 'past_end') or null
     * @throws WriteConflictException when another write reached the set at the same moment and nothing was stored:
     *         the editor places the rule once more, among the rules as they now are. A store that writes under a lock
     *         of its own (a file) never throws it; any other failure is never retried
     */
    public function place(array $rule, string $updatedBy, bool $makeRoom): array;

    /** @return list<array{name: string, type: string, description: ?string}> the operator catalog */
    public function operators(): array;
}
