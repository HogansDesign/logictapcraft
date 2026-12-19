<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Repositories;

/**
 * Where an evaluation reads a tap's rules from: the one thing the engine asks of a store. A store an editor
 * writes is a RuleRepositoryInterface (MySQL's RuleRepository, JsonFileRuleRepository); a read-only one,
 * such as FileRuleSource over the rule files the demo runs on, is this alone.
 */
interface RuleSourceInterface
{
    /**
     * One tap's rules: the rows of (type, area), matched exactly, as stored. Both engines order a set by
     * sequence and skip a switched-off rule themselves, so a source may answer either in any order.
     *
     * @return list<array<string, mixed>>
     */
    public function tapRules(string $type, string $area): array;
}
