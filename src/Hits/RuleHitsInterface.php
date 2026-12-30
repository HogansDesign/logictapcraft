<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

/**
 * Where a tap's evaluations are recorded: one run per evaluation, one hit per parent rule, each with the time
 * it took (Run: the result itself is never kept). A recorder keeps its runs for the days its owner sets (KEEP_DAYS
 * unless told otherwise) and clears the older ones itself, never on every record: RuleHitRepository purges on every
 * PURGE_EVERY-th run and before each report, at most PURGE_BATCH runs at a time, their hits going with them.
 *
 * Recording never changes a verdict. record() may throw (a database that is down or full); whoever calls it
 * keeps the evaluation's result and logs the failure as a WARNING, "Rule hits could not be recorded; the verdict
 * stands." (EvaluationController does, as the JS engine does in the browser). A PurgeFailedException is no lost run:
 * the run is kept, and the caller logs that the old ones were not cleared.
 *
 * Shipped: RuleHitRepository (MySQL: the schema file's logictapcraft_rule_runs and logictapcraft_rule_hits) and
 * NoRuleHits (records nothing). A recorder of your own may implement it.
 */
interface RuleHitsInterface
{
    /** How many days of history a recorder keeps when it is given no other number. */
    public const int KEEP_DAYS = 90;

    /** A recorder purges when a run's id is a multiple of this: one record in this many pays for the purge. */
    public const int PURGE_EVERY = 100;

    /**
     * The most runs one purge clears: a shortened keep, or hits turned on over an old table, clears its backlog over the next
     * purges, never in one. Ten times the runs recorded between two purges, so the backlog shrinks while no tap waits long.
     */
    public const int PURGE_BATCH = 1000;

    /**
     * Records one run and its hits (Run::hits()). A run sent to the host (any port but php: a page's, or another
     * engine's) names only rules of its own set.
     *
     * @throws \InvalidArgumentException naming the rule, when such a run has a hit naming a rule that is not of the
     *         run's type and area (or no rule at all): nothing is recorded
     * @throws PurgeFailedException when the run was recorded and the purge after it failed
     */
    public function record(Run $run): void;
}
