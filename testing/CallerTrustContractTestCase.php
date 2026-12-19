<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Exceptions\DataSourceException;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

/**
 * The data source check for a source that checks its caller: every check of DataSourceContractTestCase,
 * and one more, that a caller it does not trust is refused as not_authorized, from validate() (where
 * DataSourceService::load() asks it on every request, before the cache). Extend it in place of
 * DataSourceContractTestCase for such a source; a source that trusts every caller (a FileDataSource)
 * extends DataSourceContractTestCase alone.
 *
 *     final class TeamPolicySourceTest extends CallerTrustContractTestCase
 *     {
 *         // ... the data source check's methods, for a caller the source trusts ...
 *         protected function untrustedSource(): DataSourceInterface
 *         {
 *             return new TeamPolicySource($outsider);
 *         }
 *     }
 */
abstract class CallerTrustContractTestCase extends DataSourceContractTestCase
{
    /** The source built, as your host builds it, for a caller it does not trust with answeredCriteria(). */
    abstract protected function untrustedSource(): DataSourceInterface;

    #[Test]
    final public function anUntrustedCallerIsNotAuthorized(): void
    {
        $thrown = null;
        try {
            $this->untrustedSource()->validate($this->answeredCriteria());
        } catch (Throwable $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(DataSourceException::class, $thrown, 'validate() throws DataSourceException::notAuthorized() for a caller the source does not trust; '
            . ($thrown === null ? 'it accepted the request.' : 'it threw ' . $thrown::class . '.'));
        self::assertSame('not_authorized', $thrown->reason, 'An untrusted caller is refused as not_authorized.');
    }
}
