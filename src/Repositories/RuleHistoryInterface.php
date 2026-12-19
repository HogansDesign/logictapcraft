<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

/**
 * A rule store that keeps each rule's history: one entry per save, the rule as that save left it. The first
 * entry is the rule's origin (as first saved), kept as long as the rule; after it, its last MOST_REVISIONS
 * revisions; the newest entry is the rule as it stands. A save that leaves a rule as it was (who and when
 * aside) adds nothing, and one that moves other rules adds an entry for each rule it moved. Deleting a rule
 * deletes its history.
 *
 * The shipped stores keep it: RuleRepository through the schema file's triggers, JsonFileRuleRepository in its
 * file. A store of your own may implement it too; RuleHistoryContractTestCase in the adopter kit holds it to this.
 */
interface RuleHistoryInterface
{
    /** How many revisions a rule keeps after its origin. */
    public const int MOST_REVISIONS = 50;

    /**
     * A rule's history, oldest first: its origin, then its revisions. [] for a rule the store does not hold.
     *
     * @return list<array{id: int, kind: 'origin'|'revision', rule: array<string, mixed>}> each entry's id (the
     *         store's own), its kind, and the rule as find() would have returned it then
     */
    public function history(int $ruleId): array;
}
