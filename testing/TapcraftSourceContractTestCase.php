<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Cases\RuleCases;
use LogicTapcraft\Controllers\EvaluationController;
use LogicTapcraft\DataSources\TapcraftSourceInterface;
use LogicTapcraft\Repositories\RuleSourceInterface;
use LogicTapcraft\Services\DataSourceService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The check for a Tapcraft Source (TapcraftSourceInterface): what the Practice Lane relies on when it offers the source's worked
 * rules. It names its provider; its worked rules are a whole rules folder; its sample key is one it accepts; and the sample it
 * makes from its answer feeds every worked rule, so none drops out for want of data, a sub-rule behind a gate included. Extend it
 * once per Tapcraft Source, beside its data source check, giving the source ready to answer its sample key without calling its
 * provider (refreshed on a recorded answer, as your data source check builds it):
 *
 *     final class OurRecallsTapcraftSourceTest extends TapcraftSourceContractTestCase
 *     {
 *         protected function tapcraftSource(): TapcraftSourceInterface
 *         {
 *             $shelf = new Shelf(new MemoryCache());
 *             $source = new OurRecalls($shelf);
 *             (new Refresher($shelf, new Breaker(new MemoryCache()), new NullLogger()))->refresh($source, new RecordedRecallsFeed());   // your feed, a recorded answer
 *             return $source;
 *         }
 *     }
 */
abstract class TapcraftSourceContractTestCase extends TestCase
{
    /** The source under test, built as your host builds it, ready to answer its sample key (refreshed on a recorded answer). */
    abstract protected function tapcraftSource(): TapcraftSourceInterface;

    #[Test]
    final public function itsProviderIsNamed(): void
    {
        $provider = $this->tapcraftSource()->provider();

        self::assertNotSame('', trim($provider), 'provider() names who publishes it, as an author picks one');
        self::assertSame(0, preg_match('/[\x00-\x1F]/', $provider), 'provider() is one line of text');
    }

    #[Test]
    final public function itsWorkedRulesAreAWholeRulesFolder(): void
    {
        $cases = RuleCases::fromFolder($this->tapcraftSource()->workedRules());

        self::assertSame([], $cases->problems(), 'workedRules() is a rules folder: each rule a folder, with its cases and their recorded results');
        self::assertNotSame([], $cases->sets(), 'it holds a set at least');
    }

    #[Test]
    final public function itsSampleKeyIsOneItAccepts(): void
    {
        $source = $this->tapcraftSource();

        self::assertNotSame('', $source->sampleKey(), 'sampleKey() names what to ask it for');
        self::assertSame([], $source->validate(['foreign_key' => $source->sampleKey()]), 'sampleKey() is a request the source accepts');
    }

    #[Test]
    final public function itsSampleFeedsEveryWorkedRule(): void
    {
        $source = $this->tapcraftSource();
        $answer = $source->fetch(['foreign_key' => $source->sampleKey()]);
        $sample = $source->sample($answer);
        foreach ($sample as $name => $data) {
            self::assertMatchesRegularExpression(DataSourceService::NAME, (string) $name, "sample() names each data source as a rule's path starts: $name");
            self::assertIsArray($data, "sample()'s $name is a data source: a JSON object or list");
        }
        $given = [$source->getName() => $answer] + $sample;

        $cases = RuleCases::fromFolder($source->workedRules());
        foreach ($cases->sets() as $set) {
            $rules = $cases->rules($set);
            $read = new class ($rules) implements RuleSourceInterface {
                /** @param list<array<string, mixed>> $rules */
                public function __construct(private readonly array $rules)
                {
                }

                public function tapRules(string $type, string $area): array
                {
                    return array_map(static fn(array $rule, int $i): array => ['id' => $i + 1] + $rule, $this->rules, array_keys($this->rules));
                }
            };
            [$type, $area] = explode(' · ', $set, 2);
            $result = (new EvaluationController($read, new DataSourceService(new NullLogger()), new NullLogger()))->evaluate($type, $area, $given);
            $dropped = array_map(static fn(array $d): string => "rule {$d['rule']['sequence']} ({$d['reason']}): {$d['message']}", $result['engine_error']['dropped'] ?? []);
            self::assertSame([], $dropped, "$set: on the source's answer and its sample, every worked rule can be checked: none drops out for want of data. " . implode(' ', $dropped));
            // A run reaches only what its gates let through: every path a rule reads is held to the data too, a sub-rule's
            // behind a parent that did not pass on the sample included.
            $data = json_decode((string) json_encode($given), true);
            foreach (json_decode((string) json_encode($rules), true) as $rule) {
                foreach (self::pathsRead($rule) as $path) {
                    self::assertTrue(self::holds($data, $path), "$set, rule {$rule['sequence']}: the source's answer and its sample hold $path, which it reads");
                }
            }
        }
    }

    /**
     * Every path a rule reads: its target, each sub-rule's depends, and each {{ reference }} in their criteria; a target or a
     * depends read by `exists` is left out, since for it a field missing is an answer.
     *
     * @param array<string, mixed> $rule
     * @return list<string>
     */
    private static function pathsRead(array $rule): array
    {
        $paths = [];
        foreach ([$rule, ...(is_array($rule['sub_rule'] ?? null) ? $rule['sub_rule'] : [])] as $one) {
            if (($one['operator_name'] ?? null) !== 'exists') {
                array_push($paths, ...array_filter((array) ($one['target'] ?? $one['depends'] ?? []), 'is_string'));
            }
            foreach (is_array($one['criteria'] ?? null) ? $one['criteria'] : [] as $value) {
                if (is_string($value) && preg_match('/^\{\{\s*(\S+?)\s*\}\}$/D', $value, $m) === 1) {
                    $paths[] = $m[1];
                }
            }
        }
        return array_values(array_unique($paths));
    }

    /** Whether $data holds a value at $path (source.field, as deep as it goes). */
    private static function holds(array $data, string $path): bool
    {
        $at = $data;
        foreach (explode('.', $path) as $part) {
            if (!is_array($at) || !array_key_exists($part, $at)) {
                return false;
            }
            $at = $at[$part];
        }
        return true;
    }

    #[Test]
    final public function itsSampleOfNothingIsStillData(): void
    {
        $sample = $this->tapcraftSource()->sample([]);
        self::assertIsArray($sample, 'sample([]) answers data, never an error, when the source has nothing to say');
        foreach ($sample as $name => $data) {
            self::assertIsArray($data, "sample([]) answers data, never an error, when the source has nothing to say: $name");
        }
    }
}
