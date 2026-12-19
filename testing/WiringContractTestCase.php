<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Access\AccessControlInterface;
use LogicTapcraft\Access\Gate;
use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Controllers\EvaluationController;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The wiring check: holds your host's wiring of LogicTapcraft to what the package reads it by. Extend it
 * once, in your own PHPUnit suite, and give the pieces as your host builds them:
 *
 *     final class LogicTapcraftWiringTest extends WiringContractTestCase
 *     {
 *         protected function evaluation(): EvaluationController
 *         {
 *             return MyHost::evaluationController();
 *         }
 *
 *         protected function request(): array
 *         {
 *             return ['type' => 'FORM_LOAD', 'area' => 'TIME_OFF_REQUEST', 'load' => [...]];
 *         }
 *
 *         protected function config(): mixed
 *         {
 *             return require __DIR__ . '/../logictapcraft.config.php';
 *         }
 *
 *         protected function access(string $user): AccessControlInterface
 *         {
 *             return MyHost::accessControlFor($user);
 *         }
 *
 *         protected function allowed(): array
 *         {
 *             return [['manager@example.com', 'rules']];
 *         }
 *
 *         protected function refused(): array
 *         {
 *             return [['employee@example.com', 'rules']];
 *         }
 *     }
 *
 * What it checks: your config is one LogicTapcraftConfig accepts; your EvaluationController answers a
 * request your rules answer with the result in its envelope, every rule of the set evaluated (none
 * dropped for want of data: the rule store, the data sources and the request wired together), and
 * refuses a request that is not one; your access control allows each user what you list, refuses what
 * you list, refuses every section to no user (NO_USER) and refuses a section it does not know. Every
 * piece is required, and every check runs: an empty list fails, naming its method.
 */
abstract class WiringContractTestCase extends TestCase
{
    /** The shipped sections, each of which asks the access control before it acts. */
    public const array SECTIONS = [AccessControlInterface::DEMO, AccessControlInterface::PRACTICE, AccessControlInterface::RULES];

    /** A section no host has: asking for it must be refused. */
    public const string UNKNOWN_SECTION = 'logictapcraft-kit-unknown-section';

    /** The keys of an evaluation's result, in order; engine_error only when something dropped out. */
    public const array RESULT = ['success', 'conclusion_by', 'conclusion_notice', 'evaluations', 'warnings', 'failed_without_blocking', 'reactions'];

    /** Your EvaluationController, built as your host builds it: its rule store, data sources and logger. */
    abstract protected function evaluation(): EvaluationController;

    /**
     * A request your rules answer, as your host's caller sends it to POST /evaluate: type and area,
     * data_sources given, load fetched.
     *
     * @return array<string, mixed>
     */
    abstract protected function request(): array;

    /** Your LogicTapcraft configuration, as your host reads it (the array its config file returns). */
    abstract protected function config(): mixed;

    /** Your access control as it is for $user acting ('' for no user), as your host builds it. */
    abstract protected function access(string $user): AccessControlInterface;

    /**
     * Users and the sections each may use: at least one.
     *
     * @return list<array{string, string}> [user, section] pairs
     */
    abstract protected function allowed(): array;

    /**
     * Users and the sections each may not use: at least one.
     *
     * @return list<array{string, string}> [user, section] pairs
     */
    abstract protected function refused(): array;

    #[Test]
    final public function theConfigIsOneLogicTapcraftAccepts(): void
    {
        $config = $this->config();

        $refused = self::thrownBy(static fn() => LogicTapcraftConfig::fromArray($config));

        self::assertNull($refused, 'LogicTapcraftConfig::fromArray() refuses your config: ' . $refused?->getMessage());
    }

    #[Test]
    final public function aRequestIsAnsweredWithTheResultInItsEnvelope(): void
    {
        [$status, $envelope] = $this->evaluation()->handle((string) json_encode($this->request(), JSON_THROW_ON_ERROR));

        self::assertSame(200, $status, 'POST /evaluate answers 200 for a request your rules answer; it answered ' . json_encode($envelope));
        self::assertSame(['success', 'data', 'error', 'error_code'], array_keys($envelope), 'The answer is the envelope {success, data, error, error_code}.');
        self::assertSame([true, null, null], [$envelope['success'], $envelope['error'], $envelope['error_code']], 'The envelope says success, with no error.');
        $keys = array_values(array_diff(array_keys((array) $envelope['data']), ['engine_error']));
        self::assertSame(self::RESULT, $keys, 'The data is the result: ' . implode(', ', self::RESULT) . ', and engine_error when something dropped out.');
    }

    #[Test]
    final public function everyRuleOfTheSetIsEvaluated(): void
    {
        [, $envelope] = $this->evaluation()->handle((string) json_encode($this->request(), JSON_THROW_ON_ERROR));
        $result = (array) ($envelope['data'] ?? []);

        self::assertNotSame([], $result['evaluations'] ?? [], 'The set evaluated no rule: the rule store answers nothing for '
            . json_encode([$this->request()['type'] ?? null, $this->request()['area'] ?? null]) . ' (no rule there, none switched on, or the wrong store).');
        self::assertArrayNotHasKey('engine_error', $result, 'A rule dropped out of the evaluation, so the wiring leaves it without what it reads: '
            . json_encode($result['engine_error'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    final public function aRequestThatIsNotOneIsRefused(): void
    {
        foreach (['not an object' => '[1]', 'no area' => json_encode(['type' => $this->request()['type'] ?? 'FORM_LOAD'])] as $what => $body) {
            [$status, $envelope] = $this->evaluation()->handle((string) $body);

            self::assertSame([422, false, 'VALIDATION_ERROR'], [$status, $envelope['success'], $envelope['error_code']], "A request with {$what} is refused 422 VALIDATION_ERROR.");
        }
    }

    #[Test]
    final public function eachUserIsAllowedTheSectionsListed(): void
    {
        $pairs = self::pairs($this->allowed(), 'allowed()', 'may use');
        foreach ($pairs as [$user, $section]) {
            $access = $this->access($user);

            self::assertSame($user, $access->user(), "The access control built for {$user} says {$user} is acting.");
            self::assertTrue($access->allows($user, $section), "{$user} may use the {$section} section.");
            self::assertSame([$user, null], Gate::check($access, $section), "The {$section} section lets {$user} in.");
        }
    }

    #[Test]
    final public function eachUserIsRefusedTheSectionsListed(): void
    {
        $pairs = self::pairs($this->refused(), 'refused()', 'may not use');
        foreach ($pairs as [$user, $section]) {
            $access = $this->access($user);

            self::assertFalse($access->allows($user, $section), "{$user} may not use the {$section} section.");
            self::assertSame('NOT_ALLOWED', Gate::check($access, $section)[1][1]['error_code'] ?? null, "The {$section} section refuses {$user} as NOT_ALLOWED.");
        }
    }

    #[Test]
    final public function noUserIsRefusedEverySection(): void
    {
        $access = $this->access('');

        self::assertSame('', $access->user(), 'With no one signed in, user() is the empty string.');
        foreach (self::SECTIONS as $section) {
            self::assertSame([403, 'NO_USER'], [Gate::check($access, $section)[1][0] ?? null, Gate::check($access, $section)[1][1]['error_code'] ?? null],
                "With no user, the {$section} section refuses 403 NO_USER.");
        }
    }

    #[Test]
    final public function aSectionItDoesNotKnowIsRefused(): void
    {
        $user = self::pairs($this->allowed(), 'allowed()', 'may use')[0][0];
        $access = $this->access($user);

        self::assertFalse($access->allows($user, self::UNKNOWN_SECTION), 'A section the access control does not know is refused, whoever asks.');
    }

    /** What the code threw, or null: asserted outside any catch. */
    private static function thrownBy(callable $code): ?Throwable
    {
        try {
            $code();
        } catch (Throwable $e) {
            return $e;
        }
        return null;
    }

    /**
     * The [user, section] pairs a method lists: at least one, each two strings, or the check fails naming it.
     *
     * @return non-empty-list<array{string, string}>
     */
    private static function pairs(array $pairs, string $method, string $what): array
    {
        self::assertNotSame([], $pairs, "{$method} lists no user and section: give at least one [user, section] the user {$what}.");
        foreach ($pairs as $pair) {
            self::assertTrue(is_array($pair) && array_is_list($pair) && count($pair) === 2 && is_string($pair[0]) && is_string($pair[1]),
                "{$method} lists [user, section] pairs, two strings each: " . json_encode($pair));
        }
        return array_values($pairs);
    }
}
