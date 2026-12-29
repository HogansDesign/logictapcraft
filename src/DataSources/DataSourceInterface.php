<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources;

use LogicTapcraft\Exceptions\DataSourceException;

/**
 * One data source: a system of truth outside LogicTapcraft (a staff directory's endpoint, a spreadsheet someone
 * drops in a folder, an appraiser's service) that rules read through dotted paths ("lender.max_amount").
 *
 * A host implements this once per source and registers it with DataSourceService, which asks it to
 * validate every request, caches the answer and hands it to the engine (and to the JS engine's
 * DataLoader, through the host's backend). The source is responsible for what it answers: it
 * establishes trust in validate() and turns its system's answer into JSON in fetch(), with whatever
 * helpers it needs; it either answers the data or throws DataSourceException saying why not.
 */
interface DataSourceInterface
{
    /**
     * The source's name: the first part of every path that reads it ("lender" in "lender.max_amount"). A
     * letter first, a letter or a digit last, and only letters, digits, _ and - between
     * (DataSourceService::NAME): "lender", "user_authorization", "lender-settings". register() refuses any other.
     */
    public function getName(): string;

    /**
     * The data for one request, once validate() has accepted it, as JSON: null, booleans, finite numbers, UTF-8 text, lists and objects
     * (arrays with keys, or stdClass), at most JsonData::MAX_DEPTH levels deep. Converting what the
     * system behind the source answers (a database row, an API response, a CSV) is this method's job;
     * DataSourceService::load() refuses anything else, failing at the first value that isn't JSON.
     *
     * The only exception it may throw is DataSourceException, from the factory for its case: noRecord
     * (nothing for this request), invalidDataFormat (an answer that can't be made JSON) or fetchFailed
     * (the system behind it failed). Anything else breaks this contract: load() refuses it as
     * fetch_failed and logs the breach.
     *
     * @param array<string, mixed> $criteria which record to fetch, e.g. ['foreign_key' => 'copperleaf']
     * @return array<mixed>
     * @throws DataSourceException
     */
    public function fetch(array $criteria = []): array;

    /**
     * The cache key for a request. It must include every input that changes the answer. Like every
     * method here, it may throw only DataSourceException: anything else breaks this contract, and
     * load() refuses it as fetch_failed and logs the breach.
     *
     * @param array<string, mixed> $criteria
     * @throws DataSourceException
     */
    public function getCacheKey(array $criteria): string;

    /**
     * How long an answer may be reused, in seconds. 0 means never cache it. It may throw only
     * DataSourceException, as getCacheKey().
     *
     * @throws DataSourceException
     */
    public function getCacheTTL(): int;

    /**
     * Whether to answer this request. The source owns its trust: DataSourceService::load() calls this
     * on EVERY request, before its cache and before fetch(), so a check made here (may this caller have
     * this record?) is never skipped for an answer cached for someone else. Return what is wrong with
     * the request as plain sentences (an empty list means it is valid: refused as invalid_criteria
     * otherwise), or throw DataSourceException::notAuthorized when the source does not trust it. A host
     * gives the source what it needs for that (the current user, a tenant) when it builds it.
     *
     * @param array<string, mixed> $criteria
     * @return list<string>
     * @throws DataSourceException notAuthorized, or another factory for its case
     */
    public function validate(array $criteria): array;
}
