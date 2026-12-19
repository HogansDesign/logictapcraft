<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing\Practice;

use Closure;
use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\ConfiguredAccessControl;
use LogicTapcraft\Testing\Support\RecordingLogger;
use LogicTapcraft\Testing\Support\TestHelpers;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * What the Practice Lane's tests share: a logger that records, the shipped tests' helpers (TestHelpers),
 * and the users a test acts as, under access settings of their own in the config template's shape
 * (ACCESS): a user for each level, beside the tests' own, granted every section. The lane's tests
 * ship with the package as worked tests of its controllers and its data source's stores: run them with
 * the package's testing/phpunit.xml.dist, and start your own tests from them. They need PHP and PHPUnit only.
 */
abstract class PracticeTestCase extends TestCase
{
    use TestHelpers;

    /** The tests' own user, the one every test acts as, granted every section. */
    private const string TESTER = 'tester@example.com';

    /**
     * The access these tests run under, in the config template's shape and levels (access.levels, users,
     * sections): a user for each level, the one each section asks for, beside the tests' own.
     */
    protected const array ACCESS = [
        'levels' => ['DEMO', 'PRACTICE', 'ADMIN'],
        'users' => [
            'visitor@example.com' => 'DEMO',
            'student@example.com' => 'PRACTICE',
            'admin@example.com' => 'ADMIN',
            self::TESTER => 'ADMIN',
        ],
        'sections' => ['demo' => 'DEMO', 'practice' => 'PRACTICE', 'rules' => 'ADMIN'],
    ];

    protected RecordingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->removeScratch();
        parent::tearDown();
    }

    /** The user every test acts as and stamps what it writes with. */
    protected static function user(): string
    {
        return self::TESTER;
    }

    /** The user granted exactly the level $section asks for, never the tests' own: the least user that section lets in. */
    protected static function userFor(string $section): string
    {
        $level = self::ACCESS['sections'][$section] ?? throw new LogicException("ACCESS names no section $section");
        foreach (self::ACCESS['users'] as $user => $granted) {
            if ($granted === $level && $user !== self::TESTER) {
                return (string) $user;
            }
        }
        throw new LogicException("ACCESS grants no user the level $section asks for ($level)");
    }

    /** Another writer, where a test tells two apart (who wrote a row, and who moved it): the rules' user. */
    protected static function otherUser(): string
    {
        return self::userFor('rules');
    }

    /**
     * The starter access control on ACCESS, acting as $user (no user: ''), or as whoever $user answers on
     * each request.
     *
     * @param string|Closure(): string|null $user
     */
    protected function access(string|Closure|null $user = null): AccessControlInterface
    {
        $user ??= self::user();
        return new ConfiguredAccessControl(self::ACCESS, is_string($user) ? static fn(): string => $user : $user);
    }
}
