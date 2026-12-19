<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Examples;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;

/**
 * A source that trusts its caller with some offices only, over another source that answers for them all:
 * built for each request with the offices the acting user may see, as your host knows them. validate()
 * is where a source establishes trust, and DataSourceService::load() runs it on every request, before
 * the cache, so an office the caller may not see is refused as not_authorized, cached or not. The rest
 * is the inner source's.
 */
final class OfficeScopedSource implements DataSourceInterface
{
    /** @param list<string> $offices the offices this caller may see */
    public function __construct(private readonly DataSourceInterface $inner, private readonly array $offices)
    {
    }

    public function getName(): string
    {
        return $this->inner->getName();
    }

    public function validate(array $criteria): array
    {
        $errors = $this->inner->validate($criteria);
        if ($errors === [] && !in_array($criteria['office'] ?? null, $this->offices, true)) {
            throw DataSourceException::notAuthorized($this->getName(), 'this office is not one you may see.');
        }
        return $errors;
    }

    public function fetch(array $criteria = []): array
    {
        return $this->inner->fetch($criteria);
    }

    public function getCacheKey(array $criteria): string
    {
        return $this->inner->getCacheKey($criteria);
    }

    public function getCacheTTL(): int
    {
        return $this->inner->getCacheTTL();
    }
}
