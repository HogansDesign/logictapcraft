<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\DataSource;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\DataSources\MemoryCache;
use LogicTapcraft\Exceptions\DataSourceException;
use LogicTapcraft\Services\DataSourceService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The data source check: holds one of your DataSourceInterface sources to the contract LogicTapcraft reads
 * it by. Extend it once per source, in your own PHPUnit suite, and say how to build the source and which
 * requests to ask it; every one is required, and every check runs:
 *
 *     final class YourSourceTest extends DataSourceContractTestCase
 *     {
 *         protected function source(): DataSourceInterface
 *         {
 *             return new YourSource(...);
 *         }
 *
 *         protected function answeredCriteria(): array
 *         {
 *             return ['foreign_key' => 'a-key-it-answers'];
 *         }
 *
 *         protected function otherAnsweredCriteria(): array
 *         {
 *             return ['foreign_key' => 'another-key'];
 *         }
 *
 *         protected function noRecordCriteria(): array
 *         {
 *             return ['foreign_key' => 'nowhere'];
 *         }
 *
 *         protected function refusedCriteria(): array
 *         {
 *             return ['foreign_key' => '../a-key-it-refuses'];
 *         }
 *     }
 *
 * What it checks: the source's name can lead a rule's path; validate() accepts a request the source
 * answers, and says why when it refuses one; the answer is JSON as DataSourceService::load() accepts it;
 * a request with no record is refused as no_record, never with an exception of another kind; the cache
 * key is the same for the same request and differs for another; the cache lifetime is zero or more. A
 * source that checks its caller extends CallerTrustContractTestCase instead, which adds that check.
 */
abstract class DataSourceContractTestCase extends TestCase
{
    /** The source under test, built as your host builds it. */
    abstract protected function source(): DataSourceInterface;

    /**
     * A request the source answers with a record.
     *
     * @return array<string, mixed>
     */
    abstract protected function answeredCriteria(): array;

    /**
     * Another request the source answers, with a record of its own: its cache key must differ.
     *
     * @return array<string, mixed>
     */
    abstract protected function otherAnsweredCriteria(): array;

    /**
     * A well-formed request for which the source has no record.
     *
     * @return array<string, mixed>
     */
    abstract protected function noRecordCriteria(): array;

    /**
     * A request validate() refuses (a criteria missing, or not of its form).
     *
     * @return array<string, mixed>
     */
    abstract protected function refusedCriteria(): array;

    #[Test]
    final public function itsNameCanLeadARulesPath(): void
    {
        $name = $this->source()->getName();

        self::assertMatchesRegularExpression('/^[^.\s](?:[^.]*[^.\s])?$/D', $name,
            'A source\'s name is the first part of every path that reads it ("order" in "order.total"): not empty, no dot, no space at either end.');
    }

    #[Test]
    final public function itAcceptsARequestItAnswers(): void
    {
        $problems = $this->source()->validate($this->answeredCriteria());

        self::assertSame([], $problems, 'validate() answers an empty list for a request the source answers.');
    }

    #[Test]
    final public function itAnswersAsJsonThroughTheService(): void
    {
        $source = $this->source();
        $service = (new DataSourceService(new NullLogger(), new MemoryCache()))->register($source);

        $data = null;
        $refused = null;
        try {
            $data = $service->load($source->getName(), $this->answeredCriteria());
        } catch (DataSourceException $e) {
            $refused = $e;
        }

        self::assertNull($refused, 'DataSourceService::load() refused the answered request'
            . ($refused === null ? '' : " ({$refused->reason}): {$refused->getMessage()}"));
        self::assertNotSame([], $data, 'The answer to a request with a record holds the record.');
    }

    #[Test]
    final public function aRequestWithNoRecordIsNoRecord(): void
    {
        $criteria = $this->noRecordCriteria();
        $source = $this->source();
        self::assertSame([], $source->validate($criteria), 'A request with no record is still well formed: validate() accepts it.');

        $thrown = null;
        try {
            $source->fetch($criteria);
        } catch (Throwable $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(DataSourceException::class, $thrown, 'fetch() throws DataSourceException::noRecord() when there is no record; '
            . ($thrown === null ? 'it answered instead.' : 'it threw ' . $thrown::class . ', which breaks the contract.'));
        self::assertSame('no_record', $thrown->reason, 'A request with no record is refused as no_record.');
    }

    #[Test]
    final public function theSameRequestHasTheSameCacheKey(): void
    {
        $criteria = $this->answeredCriteria();

        self::assertSame($this->source()->getCacheKey($criteria), $this->source()->getCacheKey($criteria),
            'The cache key is the same for the same request, from a source built anew.');
    }

    #[Test]
    final public function anotherRequestHasAnotherCacheKey(): void
    {
        $other = $this->otherAnsweredCriteria();
        $source = $this->source();

        self::assertNotSame($source->getCacheKey($this->answeredCriteria()), $source->getCacheKey($other),
            'The cache key holds every input that changes the answer: two requests with their own records never share one.');
        // By content, never identity: a nested record is an object, a new one on every fetch(), so two answers
        // alike would still not be the same instance.
        self::assertNotSame(serialize($source->fetch($this->answeredCriteria())), serialize($source->fetch($other)),
            'otherAnsweredCriteria() names a record of its own: the two answers differ.');
    }

    #[Test]
    final public function itsCacheLifetimeIsZeroOrMore(): void
    {
        self::assertGreaterThanOrEqual(0, $this->source()->getCacheTTL(), 'getCacheTTL() is seconds: 0 means never cache.');
    }

    #[Test]
    final public function aRefusedRequestIsSaidWhy(): void
    {
        $criteria = $this->refusedCriteria();
        $problems = $this->source()->validate($criteria);

        self::assertNotSame([], $problems, 'validate() refuses the request with at least one sentence.');
        self::assertTrue(array_is_list($problems), 'validate() answers a list.');
        foreach ($problems as $problem) {
            self::assertTrue(is_string($problem) && trim($problem) !== '', 'Each problem is a plain sentence: ' . var_export($problem, true));
        }
    }
}
