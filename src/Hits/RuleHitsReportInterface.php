<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

/**
 * What the recorded hits say about a store's rules over the last days: which active rules were never met, which
 * were met hardest, which decided their set most often, which sub-rule fails most under each rule, and which are
 * slowest. The Rule Editor's report reads it (EditorController's POST hits). Each list holds at most MOST_ROWS
 * rules; a rule is named as it stands now (its type, area and sequence), by its id.
 *
 * Shipped: RuleHitRepository (MySQL). A store of your own may implement it.
 */
interface RuleHitsReportInterface
{
    /** The most rules one list of the report names. */
    public const int MOST_ROWS = 100;

    /**
     * The report over the last $days days.
     *
     * @param int $days whole days, 1 to LogicTapcraftConfig::MOST_KEEP_DAYS
     * @return array{
     *     days: int, runs: int, hits: int, recording_since: ?string,
     *     never_met: array{count: int, rules: list<array{rule_id: int, type: string, area: string, sequence: int, description: ?string}>},
     *     met_hardest: list<array{rule_id: int, type: string, area: string, sequence: int, hits: int, passed: int, failed: int, dropped: int}>,
     *     blocking_most: list<array{rule_id: int, type: string, area: string, sequence: int, hits: int, blocked: int}>,
     *     failing_sub_rules: list<array{rule_id: int, type: string, area: string, sequence: int, passed: int, sub_rule: float, sub_outcome: string, count: int, sub_failures: int}>,
     *     slowest: list<array{rule_id: int, type: string, area: string, sequence: int, hits: int, avg_us: int, max_us: int}>
     * } runs and hits in the window; recording_since the oldest run kept (null when none is), so a reader knows how
     *   far back "never met" can see; never_met the active rules with no hit in the window (count all of them, rules
     *   the first MOST_ROWS by type, area and sequence); met_hardest by hits; blocking_most by blocked (only those that
     *   decided at least once); failing_sub_rules one per rule, its sub-rule that most often did not pass, by count
     *   (passed: the times its parent passed, so its sub-rules ran; sub_failures: every sub-rule's that did not pass);
     *   slowest by avg_us. Ties by type, area and sequence
     * @throws \InvalidArgumentException when $days is out of range
     */
    public function report(int $days): array;
}
