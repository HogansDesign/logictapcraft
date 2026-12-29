<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource;

use LogicTapcraft\DataSources\Common\Breaker;
use LogicTapcraft\DataSources\Common\Feed;
use LogicTapcraft\DataSources\Common\Refresher;
use LogicTapcraft\DataSources\Common\Shelf;
use LogicTapcraft\DataSources\Common\ShelvedSource;
use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\Exceptions\DataSourceException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The data source check for a source that answers from the Shelf: every check of DataSourceContractTestCase,
 * asked after one refresh, and its own: it names its keys, its feed fills every one, it answers from the
 * Shelf alone, and it leaves the caching to the Shelf. Extend it in place of DataSourceContractTestCase for a
 * ShelvedSource:
 *
 *     final class YourShelvedSourceTest extends ShelvedSourceContractTestCase
 *     {
 *         // ... the data source check's requests ...
 *         protected function shelvedSource(Shelf $shelf): ShelvedSource
 *         {
 *             return new YourShelvedSource($shelf, ['first-key', 'second-key']);
 *         }
 *
 *         protected function feed(): Feed
 *         {
 *             return new YourFeed(...);   // on an answer you recorded: a test never calls the provider
 *         }
 *     }
 */
abstract class ShelvedSourceContractTestCase extends DataSourceContractTestCase
{
    /** The source under test, built as your host builds it, on the Shelf it is given. */
    abstract protected function shelvedSource(Shelf $shelf): ShelvedSource;

    /** The source's feed, over an answer you recorded: it reaches no network. */
    abstract protected function feed(): Feed;

    /** The source once its feed has been read, as after a refresh. */
    final protected function source(): DataSourceInterface
    {
        $cache = new MemoryCache();
        $source = $this->shelvedSource(new Shelf($cache));
        self::refresh($source, $this->feed(), $cache);
        return $source;
    }

    #[Test]
    final public function itNamesEachKeyOnce(): void
    {
        $keys = $this->shelvedSource(new Shelf(new MemoryCache()))->keys();

        self::assertNotSame([], $keys, 'keys() names what the Refresher downloads: at least one.');
        self::assertTrue(array_is_list($keys), 'keys() answers a list.');
        foreach ($keys as $key) {
            self::assertTrue(is_string($key) && trim($key) !== '', 'Each key is text: ' . var_export($key, true));
        }
        self::assertSame($keys, array_values(array_unique($keys)), 'Each key is named once, so it is downloaded once.');
    }

    #[Test]
    final public function itsFeedFillsEveryKey(): void
    {
        $cache = new MemoryCache();
        $source = $this->shelvedSource(new Shelf($cache));

        self::assertSame(array_fill_keys($source->keys(), Refresher::REFRESHED), self::refresh($source, $this->feed(), $cache),
            'The feed answers JSON for every key of the source.');
    }

    #[Test]
    final public function withNothingOnTheShelfItIsFetchFailed(): void
    {
        $thrown = null;
        try {
            $this->shelvedSource(new Shelf(new MemoryCache()))->fetch($this->answeredCriteria());
        } catch (Throwable $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(DataSourceException::class, $thrown, 'With no copy on the Shelf, fetch() throws DataSourceException::fetchFailed(); '
            . ($thrown === null ? 'it answered instead, so it does not read the Shelf alone.' : 'it threw ' . $thrown::class . ', which breaks the contract.'));
        self::assertSame('fetch_failed', $thrown->reason, 'A copy not there yet is fetch_failed, never no_record: the record may well exist.');
    }

    #[Test]
    final public function itLeavesTheCachingToTheShelf(): void
    {
        self::assertSame(0, $this->shelvedSource(new Shelf(new MemoryCache()))->getCacheTTL(),
            'getCacheTTL() is 0: the Shelf is its cache, and a second one would hide a copy\'s age.');
    }

    /** @return array<string, string> */
    private static function refresh(ShelvedSource $source, Feed $feed, MemoryCache $cache): array
    {
        return (new Refresher(new Shelf($cache), new Breaker($cache), new NullLogger()))->refresh($source, $feed);
    }
}
