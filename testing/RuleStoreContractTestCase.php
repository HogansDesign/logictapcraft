<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Testing;

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Repositories\RuleRepository;
use LogicTapcraft\Repositories\RuleRepositoryInterface;
use LogicTapcraft\Repositories\RuleSourceInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

/**
 * The rule store check: holds a rule store of yours to keeping a rule exactly as LogicTapcraft reads it.
 * Extend it once per store, in your own PHPUnit suite, and give the store, empty, as your host builds it
 * for a test (a fresh table, a new file):
 *
 *     final class RuleStoreTest extends RuleStoreContractTestCase
 *     {
 *         protected function store(): RuleSourceInterface
 *         {
 *             return new MyRuleStore($this->freshTestConnection());
 *         }
 *     }
 *
 * Each check writes the rules in public/testing/rule-store-check.json into the store (each the awkward text or
 * shape a store must keep: apostrophes and quotes, backslashes, accents, emoji, newlines, two data
 * paths, data references, sub-rules, reactions, messages at their full length, criteria at its full length,
 * 65,535 bytes, a switched-off rule),
 * reads them back as the engine does, and compares them through Rule::fromArray(), field by field and
 * type by type. A RuleRepositoryInterface store is written through save(), as the Rule Editor saves; for
 * a store written another way (a loader of your own beside a RuleSourceInterface), give write().
 *
 * What it checks: every rule reads back as written, none lost and none extra; a tap's rules are its
 * switched-on rules; (type, area) is matched exactly, so "kit" or "KIT " is never "KIT". Every check
 * runs. A store the Rule Editor writes to (a RuleRepositoryInterface) extends RuleRepositoryContractTestCase
 * instead, which adds that an update changes the rule in place.
 */
abstract class RuleStoreContractTestCase extends TestCase
{
    /**
     * The rules every check writes, in stored form, and the (type, area) pairs that must match nothing:
     * the same file the JS kit's checkBackend() reads a tap's rules against.
     */
    public const string RULES = __DIR__ . '/../public/testing/rule-store-check.json';

    public const string TYPE = 'KIT';
    public const string AREA = 'STORE';

    /** Your store, empty, built as your host builds it for a test. Called once per check. */
    abstract protected function store(): RuleSourceInterface;

    /**
     * Writes the rules into the store as your host writes rules. A RuleRepositoryInterface store is
     * written through save(), each rule in the editor form save() takes; give this for any other.
     *
     * @param list<array<string, mixed>> $rows in stored form
     */
    protected function write(RuleSourceInterface $store, array $rows): void
    {
        if (!$store instanceof RuleRepositoryInterface) {
            self::fail('The store is not a RuleRepositoryInterface: give write(), writing the rows as your host writes rules.');
        }
        foreach ($rows as $row) {
            $store->save(RuleRepository::fromRow(['id' => 0] + $row), $this->author());
        }
    }

    /** Who the rules are written as (updated_by): any text your store takes. */
    protected function author(): string
    {
        return 'logictapcraft-kit';
    }

    #[Test]
    final public function everyRuleReadsBackAsWritten(): void
    {
        $written = self::rules()['rules'];
        $store = $this->store();
        $this->write($store, $written);
        $read = self::bySequence(self::everyRow($store), 'read back');

        self::assertSame(array_map(self::sequence(...), $written), array_keys($read),
            'Every rule written reads back once, none lost and none extra (by sequence, in order).');
        foreach ($written as $row) {
            $expected = self::view(Rule::fromArray(['id' => 0] + $row));
            $actual = self::view(self::readBack($read[self::sequence($row)], "Rule {$row['sequence']} ({$row['description']})"));
            foreach ($expected as $field => $value) {
                self::assertSame(self::canonical($value), self::canonical($actual[$field]),
                    "Rule {$row['sequence']} ({$row['description']}): its {$field} reads back other than written.");
            }
        }
    }

    #[Test]
    final public function aTapsRulesAreItsSwitchedOnRules(): void
    {
        $written = self::rules()['rules'];
        $store = $this->store();
        $this->write($store, $written);
        $active = array_values(array_map(self::sequence(...), array_filter($written, static fn(array $row): bool => (int) $row['active'] === 1)));
        $set = array_map(self::sequence(...), $store->tapRules(self::TYPE, self::AREA));

        if ($store instanceof RuleRepositoryInterface) {
            self::assertSame($active, $set, 'tapRules() answers the switched-on rules of the set, in sequence order, and no other.');
            return;
        }
        sort($set);
        self::assertSame([], array_values(array_diff($active, $set)), 'tapRules() answers every switched-on rule of the set.');
        self::assertSame([], array_values(array_diff($set, array_map(self::sequence(...), $written))), 'tapRules() answers no rule of another set.');
    }

    #[Test]
    final public function aTapsRulesAreMatchedExactly(): void
    {
        $store = $this->store();
        $this->write($store, self::rules()['rules']);

        foreach (self::rules()['probes'] as [$type, $area]) {
            self::assertSame([], $store->tapRules($type, $area),
                'A tap\'s rules are matched exactly, byte for byte: ' . json_encode([$type, $area], JSON_UNESCAPED_UNICODE)
                . ' is not ' . json_encode([self::TYPE, self::AREA]) . '. A case- or accent-insensitive comparison (a database\'s default collation) breaks it.');
        }
    }

    /** @return array{rules: list<array<string, mixed>>, probes: list<array{string, string}>} */
    protected static function rules(): array
    {
        return json_decode((string) file_get_contents(self::RULES), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Every row of the set, switched off too: all() of a RuleRepositoryInterface, or the source's tapRules().
     *
     * @return list<array<string, mixed>>
     */
    protected static function everyRow(RuleSourceInterface $store): array
    {
        if (!$store instanceof RuleRepositoryInterface) {
            return $store->tapRules(self::TYPE, self::AREA);
        }
        return array_values(array_filter($store->all(), static fn(array $row): bool => $row['type'] === self::TYPE && $row['area'] === self::AREA));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array<string, mixed>> by sequence, in order
     */
    protected static function bySequence(array $rows, string $what): array
    {
        $out = [];
        foreach ($rows as $row) {
            $sequence = self::sequence($row);
            self::assertArrayNotHasKey($sequence, $out, "Rule {$sequence} is {$what} twice.");
            $out[$sequence] = $row;
        }
        ksort($out);
        return $out;
    }

    /**
     * The row as Rule reads it; a row Rule refuses is a failed check, saying why.
     *
     * @param array<string, mixed> $row
     */
    protected static function readBack(array $row, string $which): Rule
    {
        $rule = null;
        $refused = null;
        try {
            $rule = Rule::fromArray($row);
        } catch (Throwable $e) {
            $refused = $e;
        }
        self::assertNull($refused, "{$which} reads back as a row LogicTapcraft refuses: " . $refused?->getMessage());
        return $rule;
    }

    /**
     * A rule's sequence, a whole number, as written or as the store keeps it (1, 1.0, "1.000").
     *
     * @param array<string, mixed> $row
     */
    private static function sequence(array $row): int
    {
        return is_numeric($row['sequence'] ?? null) ? (int) round(+$row['sequence']) : 0;
    }

    /** @return array<string, mixed> the rule as Rule reads it */
    protected static function view(Rule $rule): array
    {
        return [
            'active' => $rule->active, 'type' => $rule->type, 'area' => $rule->area, 'sequence' => $rule->sequence,
            'target' => $rule->target, 'operator_name' => $rule->operatorName, 'criteria' => $rule->criteria,
            'sub_rule' => $rule->subRule, 'on_fail' => $rule->onFail, 'on_pass' => $rule->onPass, 'reaction' => $rule->reaction,
            'pass' => $rule->pass, 'fail' => $rule->fail, 'warn' => $rule->warn, 'description' => $rule->description, 'tags' => $rule->tags,
        ];
    }

    /** JSON with object keys sorted: a value of another type, or text that differs at all, shows. */
    protected static function canonical(mixed $value): string
    {
        $walk = static function (mixed $v) use (&$walk): mixed {
            if ($v instanceof stdClass || (is_array($v) && !array_is_list($v))) {
                $o = $v instanceof stdClass ? get_object_vars($v) : $v;
                ksort($o);
                return (object) array_map($walk, $o);
            }
            return is_array($v) ? array_map($walk, $v) : $v;
        };
        return json_encode($walk($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION);
    }
}
