<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Demo;

use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\DataSources\FileDataSource;
use LogicTapcraft\Demo\RecurringScheduleSource;
use LogicTapcraft\Exceptions\DataSourceException;
use PHPUnit\Framework\Attributes\Test;

/** LogicTapcraft\Demo\RecurringScheduleSource: recurring days answered as the dates the rules read. */
final class RecurringScheduleSourceTest extends DemoTestCase
{
    private function source(string $today = '2026-11-15T18:30:00'): RecurringScheduleSource
    {
        $this->scratch('holidays-harbor.json', (string) json_encode([
            'office' => "O'Hogan's office",
            'recurring' => [['on' => '12-25', 'name' => 'Christmas Day'], ['on' => '01-01', 'name' => "New Year's Day"], ['on' => '02-29', 'name' => 'Leap day']],
        ]));
        $this->scratch('holidays-plain.json', '{"dates": ["2026-12-01"]}');
        return new RecurringScheduleSource(
            new FileDataSource('holidays', $this->scratch(), 'holidays-{foreign_key}.json', 0),
            static fn(): DateTimeImmutable => new DateTimeImmutable($today, new DateTimeZone('UTC')),
        );
    }

    #[Test]
    public function theRecurringDaysAreAnsweredAsTheDatesOfTheNextTwelveMonths(): void
    {
        $data = $this->source()->fetch(['foreign_key' => 'harbor']);

        self::assertSame(['2026-12-25', '2027-01-01'], $data['dates'], 'no 02-29 before 2028');
        self::assertSame(['2026-12-25' => 'Christmas Day', '2027-01-01' => "New Year's Day"], $data['names']);
        self::assertSame("O'Hogan's office", $data['office'], 'the rest of the answer as it is');
        self::assertArrayNotHasKey('recurring', $data, 'the rules read dates, never recurring');
    }

    #[Test]
    public function anAnswerWithNoRecurringDaysIsPassedOnAsItIs(): void
    {
        self::assertSame(['dates' => ['2026-12-01']], $this->source()->fetch(['foreign_key' => 'plain']));
    }

    #[Test]
    public function itIsTheSourceItWrapsForEverythingButTheAnswer(): void
    {
        $source = $this->source();

        self::assertSame('holidays', $source->getName());
        self::assertSame(['"foreign_key" is required.'], $source->validate([]));
        self::assertSame(['"foreign_key" must be a plain name (letters, digits, - and _).'], $source->validate(['foreign_key' => '../x']));
        self::assertSame(0, $source->getCacheTTL());
        self::assertSame('no_record', self::thrown(fn() => $source->fetch(['foreign_key' => 'lakeside']), DataSourceException::class)?->reason);
    }

    #[Test]
    public function theCacheKeyNamesTheSourcesKeyAndTheDayBecauseTheDatesChangeWithToday(): void
    {
        self::assertSame('holidays-harbor.json:2026-11-15', $this->source()->getCacheKey(['foreign_key' => 'harbor']));
        self::assertSame('holidays-harbor.json:2026-11-16', $this->source('2026-11-16T00:00:00')->getCacheKey(['foreign_key' => 'harbor']));
        self::assertSame('holidays-harbor.json:2026-11-16', $this->source('2026-11-15T23:30:00-05:00')->getCacheKey(['foreign_key' => 'harbor']), 'the day in UTC');
    }
}
