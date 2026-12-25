<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources;

/**
 * A Tapcraft Source: an official, public data source, ready to tap now, with its worked Tap Rules. Opt-in: a source
 * that does not implement it is never offered as one, and a host that registers none offers none.
 *
 * The Practice Lane lists every registered source that implements it (DataSourceService::tapcraftSources()). A pick
 * asks the source for sampleKey() as a tap would, then imports its worked rules as copies, with its answer and sample()
 * as the author's data: the rules read the source, and beside it what a form or a host hands them, made here from the
 * answer. What it asks for, how fresh it stays, its cache and its rules are each the adopter's to change.
 */
interface TapcraftSourceInterface extends DataSourceInterface
{
    /** Who publishes it, as an author picks one: "NHTSA". */
    public function provider(): string;

    /** Its worked rules: a rules folder (each rule a folder, with cases and results), as the rule-cases check reads one. */
    public function workedRules(): string;

    /**
     * What to ask it for, to make a sample: a request it accepts (foreign_key), one key or several.
     *
     * @throws \LogicTapcraft\Exceptions\DataSourceException when it can't say just now (it reads the key from a file of yours, say)
     */
    public function sampleKey(): string;

    /**
     * Beside its answer, the other data its rules read, made from that answer: { trip: {...}, recall: {...} }.
     *
     * @param array<mixed> $answer what fetch() answered for sampleKey()
     * @return array<string, array<mixed>> each further data source by name
     */
    public function sample(array $answer): array;
}
