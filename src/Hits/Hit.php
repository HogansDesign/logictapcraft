<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Hits;

/**
 * One parent rule in one run, as Run::hits() computes it from the run's result: the logictapcraft_rule_hits row.
 */
final readonly class Hit
{
    /**
     * @param int $ruleId the parent rule's id
     * @param int $sequence the parent's place in its set
     * @param 'PASS'|'FAIL'|'DROPPED' $outcome the parent's own: DROPPED is out of the set, named in engine_error
     * @param bool $blocked whether this rule, or one of its sub-rules, decided the set (the result's conclusion_by)
     * @param float|null $subRule the first of its sub-rules, in sequence order, that did not pass (5.3); null when
     *        every one passed or none ran
     * @param 'FAIL'|'DROPPED'|null $subOutcome what that sub-rule did; null with $subRule
     * @param int $elapsedUs the parent and its sub-rules, in whole microseconds
     */
    public function __construct(
        public int $ruleId,
        public int $sequence,
        public string $outcome,
        public bool $blocked,
        public ?float $subRule,
        public ?string $subOutcome,
        public int $elapsedUs,
    ) {
    }

    /** @return array{rule_id: int, sequence: int, outcome: string, blocked: bool, sub_rule: ?float, sub_outcome: ?string, elapsed_us: int} */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId, 'sequence' => $this->sequence, 'outcome' => $this->outcome, 'blocked' => $this->blocked,
            'sub_rule' => $this->subRule, 'sub_outcome' => $this->subOutcome, 'elapsed_us' => $this->elapsedUs,
        ];
    }
}
