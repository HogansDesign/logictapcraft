<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Demo;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\DataSources\DataSourceInterface;

/**
 * The demo's stand-in for a calendar system: a source whose answer may keep recurring days
 * ({"recurring": [{"on": "12-25", "name": "Christmas Day"}]}) answers them as the dates the rules read,
 * from today through the next twelve months (HeadlessDemo::resolveSchedule()); any other answer is passed
 * on as it is. It wraps the source that reads the data, a FileDataSource in the demo, and is that source
 * in everything but the answer. The browser demo does the same in demo.js.
 *
 * An integration class of the kind a host writes: what the rules read is shaped here, never in a rule.
 */
final class RecurringScheduleSource implements DataSourceInterface
{
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $today;

    /** @param (Closure(): DateTimeImmutable)|null $today the moment "today" is read from (now, in UTC, by default) */
    public function __construct(private readonly DataSourceInterface $source, ?Closure $today = null)
    {
        $this->today = $today ?? static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function getName(): string
    {
        return $this->source->getName();
    }

    public function validate(array $criteria): array
    {
        return $this->source->validate($criteria);
    }

    public function fetch(array $criteria = []): array
    {
        return HeadlessDemo::resolveSchedule($this->source->fetch($criteria), ($this->today)());
    }

    /** The source's key, and the day: the dates answered change with today. */
    public function getCacheKey(array $criteria): string
    {
        return $this->source->getCacheKey($criteria) . ':' . ($this->today)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
    }

    public function getCacheTTL(): int
    {
        return $this->source->getCacheTTL();
    }
}
