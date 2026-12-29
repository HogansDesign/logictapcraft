<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

use DateTimeImmutable;
use DateTimeZone;
use LogicTapcraft\Exceptions\LogicTapcraftEngineError;
use LogicTapcraft\Exceptions\MissingFieldException;
use LogicTapcraft\Exceptions\UnreadableBoundException;
use LogicTapcraft\Logging\DebugGate;
use Psr\Log\LoggerInterface;
use stdClass;

/**
 * Every operator the engine runs, and the data paths they read. Mirrors the JS engine's
 * engine/operators.js and engine/paths.js, operator for operator, so both ports reach the
 * same verdict. "Today" is the UTC calendar date; there is no timezone setting.
 */
final class EvaluationMethod
{
    /** operator_name => method. Rule::OPERATOR_ENUM must list exactly these names. */
    public const array OPERATORS = [
        'exists' => 'exists',
        'is_true' => 'isTrue',
        'is_false' => 'isFalse',
        'str_=' => 'strEquals',
        'str_!=' => 'strNotEquals',
        'regex' => 'regex',
        'num_>' => 'numGreater',
        'num_>=' => 'numGreaterOrEqual',
        'num_<' => 'numLess',
        'num_<=' => 'numLessOrEqual',
        'num_=' => 'numEqual',
        'num_!=' => 'numNotEqual',
        'in_set' => 'inSet',
        'not_in_set' => 'notInSet',
        'between' => 'between',
        'date_tolerance' => 'dateTolerance',
        'days_from_today_>=' => 'daysFromTodayGreaterOrEqual',
        'days_from_today_<=' => 'daysFromTodayLessOrEqual',
        'day_of_month_<=' => 'dayOfMonthLessOrEqual',
        'is_empty' => 'isEmpty',
        'outside' => 'outside',
    ];

    /** @var array<string, mixed> source name => data (stdClass objects and lists, as JSON decodes them) */
    private array $dataSources = [];

    /** @var array{id: int, sequence: int|float}|null */
    private ?array $at = null;

    /** The host's logger behind the gate (DebugGate::gate()). */
    private LoggerInterface $logger;

    /**
     * @param DateTimeImmutable|null $now the clock for the date operators; null means the current time
     */
    public function __construct(
        LoggerInterface $logger,
        private ?DateTimeImmutable $now = null,
    ) {
        $this->logger = DebugGate::gate($logger);
    }

    /**
     * The rule (or sub-rule, by its own sequence) being evaluated, or null between rules: an operator's
     * ERROR line carries it, so an author reading only errors can find the rule. LogicTapcraftService sets
     * it around each rule and sub-rule, as engine/evaluate.js does for the JS operators.
     *
     * @param array{id: int, sequence: int|float}|null $rule
     */
    public function scope(?array $rule): void
    {
        $this->at = $rule;
    }

    /** An operator's ERROR line, with the rule it came from once one is in scope. */
    private function error(string $message): void
    {
        $this->logger->error($message, $this->at === null ? [] : ['rule' => $this->at]);
    }

    /** @param array<string, mixed> $dataSources */
    public function setDataSource(array $dataSources): void
    {
        $this->dataSources = array_map(Values::normalize(...), $dataSources);
    }

    /**
     * Runs one operator.
     *
     * @throws LogicTapcraftEngineError for an operator the engine doesn't implement
     * @throws UnreadableBoundException when a bound path resolves to nothing
     */
    public function run(string $operator, mixed $values, mixed $criteria): bool
    {
        $method = self::OPERATORS[$operator] ?? null;
        if ($method === null) {
            throw new LogicTapcraftEngineError("Unsupported operator: $operator", 'unsupported_operator', ['operator' => $operator]);
        }
        return $this->$method($values, $criteria);
    }

    public function supports(string $operator): bool
    {
        return isset(self::OPERATORS[$operator]);
    }

    /**
     * Values from the data sources by dotted path ("source.field.sub"). A string without a dot, and
     * any non-string, is a literal and is returned as given. A path that doesn't resolve, and a field
     * that holds null, give "". Whether a field is in the data at all is missingPaths()'s question.
     *
     * @return list<mixed>
     */
    public function getPropertyByPath(mixed $paths): array
    {
        $resolved = [];
        foreach (is_array($paths) ? $paths : [$paths] as $path) {
            $resolved[] = self::isPath($path) ? ($this->walk($path)[1] ?? '') : $path;
        }
        return $resolved;
    }

    /**
     * The data paths among $paths that are not in the data: a source, or a field along the way, that
     * isn't there. A field that is there and holds null or "" is not missing.
     *
     * @return list<string>
     */
    public function missingPaths(mixed $paths): array
    {
        $missing = [];
        foreach (is_array($paths) ? $paths : [$paths] as $path) {
            if (self::isPath($path) && !$this->walk($path)[0]) {
                $missing[] = $path;
            }
        }
        return $missing;
    }

    /** A data path ("source.field"): a string with a dot. Anything else is a literal. */
    private static function isPath(mixed $path): bool
    {
        return is_string($path) && str_contains($path, '.');
    }

    /**
     * One dotted path through the data: [found, value].
     *
     * @return array{0: bool, 1: mixed}
     */
    private function walk(string $path): array
    {
        $current = $this->dataSources;
        foreach (explode('.', $path) as $part) {
            if (is_array($current) && array_key_exists($part, $current)) {
                $current = $current[$part];
            } elseif ($current instanceof stdClass && property_exists($current, $part)) {
                $current = $current->$part;
            } else {
                return [false, null];
            }
        }
        return [true, $current];
    }

    /* ------------------------------------------------------------ existence and booleans */

    /** Whether the field holds a value: nothing is null, "", blank text, [] or a list of only nothing (Values::blank). */
    private function exists(mixed $values, mixed $criteria): bool
    {
        return !Values::blank($values);
    }

    /**
     * Whether a field that is in the data holds nothing: what exists is not. One that is not in the data
     * never gets here: the rule has already dropped out, naming it.
     */
    private function isEmpty(mixed $values, mixed $criteria): bool
    {
        return Values::blank($values);
    }

    private function isTrue(mixed $values, mixed $criteria): bool
    {
        $v = Values::firstScalar($values);
        return $v === true || $v === 'true' || $v === '1' || ((is_int($v) || is_float($v)) && $v == 1);
    }

    private function isFalse(mixed $values, mixed $criteria): bool
    {
        $v = Values::firstScalar($values);
        return $v === false || $v === 'false' || $v === '0' || ((is_int($v) || is_float($v)) && $v == 0);
    }

    /* ------------------------------------------------------------ strings */

    private function strEquals(mixed $values, mixed $criteria): bool
    {
        return $this->left($values) === $this->stringCriteria($criteria);
    }

    private function strNotEquals(mixed $values, mixed $criteria): bool
    {
        return $this->left($values) !== $this->stringCriteria($criteria);
    }

    /** @throws LogicTapcraftEngineError when PCRE cannot finish the match */
    private function regex(mixed $values, mixed $criteria): bool
    {
        // A sub-rule hands over its depends values as a list: the first is the one checked. The
        // pattern is matched against the value's characters: a number or a boolean as the text str_*
        // reads it (212 is "212", true is "true").
        $value = $this->left($values);
        // criteria is [pattern]: the pattern typed, or read from the data by a {{ }} reference, read as a
        // text reference is (blank, several values, an object drop the rule), then held to the regex
        // syntax both ports share and its guard here, as Rule holds a typed one when the rule is read:
        // one outside drops the rule, naming the reference. Written for PCRE so it means what it means
        // in the browser. The whole value must match: an alternation is anchored as a group.
        $entry = is_array($criteria) ? ($criteria[0] ?? '') : $criteria;
        $path = Values::reference($entry);
        $source = Values::string($path === null ? $entry : (Values::firstScalar($this->entryValue($entry)) ?? ''));
        $outside = Pattern::problem($source);
        if ($outside !== null && $path !== null) {
            throw LogicTapcraftEngineError::notAPattern([$path]);
        }
        if ($outside !== null) {
            $this->logger->debug('regex() - The pattern is outside the shared regex syntax:',
                ['outside' => $outside, 'pattern' => $source] + ($this->at === null ? [] : ['rule' => $this->at]));
            $this->error('regex() - The pattern is outside the shared regex syntax.');
            return false;
        }
        // A value past the most a pattern is matched against drops the rule out: a match never runs long.
        $length = (int) preg_match_all('/./su', $value);
        if ($length > Pattern::VALUE_MAX) {
            throw new LogicTapcraftEngineError("the value is $length characters, too long to match (at most " . Pattern::VALUE_MAX . ')');
        }
        $pattern = '^(?:' . Pattern::pcre($source) . ')$~Du';
        $result = @preg_match("~$pattern", $value);
        if ($result === false && preg_last_error() === PREG_JIT_STACKLIMIT_ERROR) {
            // The stack of PCRE's JIT, a small one of its own, ran out on a long value; matched without the JIT it isn't used.
            $result = @preg_match("~(*NO_JIT)$pattern", $value);
        }
        if ($result === false) {
            // PCRE gave up (its backtrack limit, or a pattern too large for it): the check never ran, so the rule drops out
            // rather than failing as if the value had not matched.
            throw new LogicTapcraftEngineError('the pattern could not be matched (' . preg_last_error_msg() . ')');
        }
        return $result === 1;
    }

    /* ------------------------------------------------------------ numbers */

    private function numGreater(mixed $v, mixed $c): bool
    {
        return $this->numBinary($v, $c, 'num_>', fn($a, $b) => $a > $b);
    }

    private function numGreaterOrEqual(mixed $v, mixed $c): bool
    {
        return $this->numBinary($v, $c, 'num_>=', fn($a, $b) => $a >= $b);
    }

    private function numLess(mixed $v, mixed $c): bool
    {
        return $this->numBinary($v, $c, 'num_<', fn($a, $b) => $a < $b);
    }

    private function numLessOrEqual(mixed $v, mixed $c): bool
    {
        return $this->numBinary($v, $c, 'num_<=', fn($a, $b) => $a <= $b);
    }

    private function numEqual(mixed $v, mixed $c): bool
    {
        return $this->numBinary($v, $c, 'num_=', fn($a, $b) => $a === $b);
    }

    private function numNotEqual(mixed $v, mixed $c): bool
    {
        return $this->numBinary($v, $c, 'num_!=', fn($a, $b) => $a !== $b);
    }

    /**
     * A value in the data read as a number by num_*: Values::number(). A field that is not in the
     * data, holds nothing, or holds anything that is not a number never gets here: the rule has already
     * dropped out, naming it.
     */
    private static function amount(mixed $v): float
    {
        return Values::number($v);
    }

    /**
     * Two forms: a sub-rule with depends [left, right] and no criteria compares the two values;
     * otherwise the left side is the target and the right side the criteria: a literal, or [bound]
     * where the bound is a literal or a data path (resolveBound).
     */
    private function numBinary(mixed $values, mixed $criteria, string $label, callable $cmp): bool
    {
        if (is_array($values) && ($criteria === null || $criteria === '')) {
            $a = self::amount($values[0] ?? null);
            $b = self::amount($values[1] ?? null);
            if (is_nan($a) || is_nan($b)) {
                $this->error("$label() - A depends value is not a number");
                return false;
            }
            return $cmp($a, $b);
        }

        $a = self::amount(Values::firstScalar($values));
        if (is_nan($a)) {
            $this->error("$label() - Left operand is not a number");
            return false;
        }

        if (is_array($criteria)) {
            $b = $this->resolveBound($criteria[0] ?? null);
        } else {
            $b = Values::number($criteria);
        }

        if (is_nan($b)) {
            $this->error("$label() - Right operand is not a number");
            return false;
        }
        return $cmp($a, $b);
    }

    /* ------------------------------------------------------------ sets */

    private function inSet(mixed $values, mixed $criteria): bool
    {
        // Compared as text. A field that holds nothing never gets here: the rule has already dropped out, naming it.
        $item = $this->setItem($values);
        $set = $this->comparisonSet($criteria, 'in_set');
        return $set !== null && Values::includes($set, $item);
    }

    private function notInSet(mixed $values, mixed $criteria): bool
    {
        $item = $this->setItem($values);
        $set = $this->comparisonSet($criteria, 'not_in_set');
        return $set !== null && !Values::includes($set, $item);
    }

    /* ------------------------------------------------------------ ranges and dates */

    /** Inclusive; the lower limit first. */
    private function between(mixed $values, mixed $criteria): bool
    {
        $range = $this->readRange('between', $values, $criteria);
        return $range !== null && $range[0] >= $range[1] && $range[0] <= $range[2];
    }

    /** The opposite of between, and strict: below the lower limit or above the upper. A limit itself is inside. */
    private function outside(mixed $values, mixed $criteria): bool
    {
        $range = $this->readRange('outside', $values, $criteria);
        return $range !== null && ($range[0] < $range[1] || $range[0] > $range[2]);
    }

    /**
     * The value and the range of between and outside: [lower, upper], each limit a number or a data
     * reference read by resolveBound(). null (after logging the operator's ERROR line) when the value is
     * not a number or the criteria is no range; a range whose lower limit is above its upper throws
     * rangeReversed, naming its references. Order is important: never swapped.
     *
     * @return array{0: float, 1: float, 2: float}|null [value, lower, upper]
     */
    private function readRange(string $name, mixed $values, mixed $criteria): ?array
    {
        $value = Values::number(is_array($values) ? ($values[0] ?? null) : $values);
        if (!is_finite($value)) {
            $this->error("$name() - The value is not a number");
            return null;
        }
        if (!is_array($criteria)) {
            $this->error("$name() - Unable to identify from and to.");
            return null;
        }
        $from = $this->resolveBound($criteria[0] ?? null);
        $to = $this->resolveBound($criteria[1] ?? null);
        if (!is_finite($from) || !is_finite($to)) {
            $this->error("$name() - Unable to identify from and to.");
            return null;
        }
        if ($from > $to) {
            throw LogicTapcraftEngineError::rangeReversed($this->referencesIn($criteria));
        }
        return [$value, $from, $to];
    }

    private function dateTolerance(mixed $values, mixed $criteria): bool
    {
        if (!is_array($values) || count($values) !== 2) {
            $this->error('date_tolerance() - Expects two dates.');
            return false;
        }
        $d1 = Values::dateEpoch($values[0]);
        $d2 = Values::dateEpoch($values[1]);
        if ($d1 === null || $d2 === null) {
            $this->error('date_tolerance() - Invalid dates.');
            return false;
        }
        $diff = abs($d2 - $d1) / Values::DAY_MS;

        if (!is_array($criteria) || $criteria === []) {
            $this->error('date_tolerance() - Criteria must be a non-empty array.');
            return false;
        }
        $bounds = array_map(fn($c) => $this->resolveBound($c), $criteria);

        if (count($bounds) === 1) {
            if (is_nan($bounds[0])) {
                $this->error('date_tolerance() - Invalid min value.');
                return false;
            }
            return $diff >= $bounds[0];
        }
        if (count($bounds) === 2) {
            [$min, $max] = $bounds;
            if (is_nan($min) || is_nan($max)) {
                $this->error('date_tolerance() - Invalid min or max value.');
                return false;
            }
            // Order is important: [lower, upper], never swapped.
            if ($min > $max) {
                throw LogicTapcraftEngineError::rangeReversed($this->referencesIn($criteria));
            }
            return $diff >= $min && $diff <= $max;
        }
        $this->error('date_tolerance() - Too many criteria values.');
        return false;
    }

    /** Calendar days (UTC) from today to the date >= criteria. */
    private function daysFromTodayGreaterOrEqual(mixed $values, mixed $criteria): bool
    {
        $d = Values::dateEpoch(Values::firstScalar($values));
        if ($d === null) {
            $this->error('days_from_today_>=() - Invalid date.');
            return false;
        }
        $days = floor(($d - Values::todayEpoch($this->now())) / Values::DAY_MS);
        $min = (is_array($criteria) ? $this->resolveBound($criteria[0] ?? null) : Values::number($criteria));
        if (!is_finite($min)) {
            $this->error('days_from_today_>=() - Invalid criteria threshold.');
            return false;
        }
        return $days >= $min;
    }

    /** Calendar days (UTC) from today to the date <= criteria. */
    private function daysFromTodayLessOrEqual(mixed $values, mixed $criteria): bool
    {
        $epoch = Values::dateEpoch(Values::firstScalar($values));
        if ($epoch === null) {
            $this->error('days_from_today_<=() - Invalid date.');
            return false;
        }
        $max = (is_array($criteria) ? $this->resolveBound($criteria[0] ?? null) : Values::number($criteria));
        if (!is_finite($max)) {
            $this->error('days_from_today_<=() - Invalid criteria threshold.');
            return false;
        }
        // Today is UTC midnight, so flooring counts the calendar days to the date's UTC day.
        return floor(($epoch - Values::todayEpoch($this->now())) / Values::DAY_MS) <= $max;
    }

    /** The date's day of the month (UTC) <= criteria. */
    private function dayOfMonthLessOrEqual(mixed $values, mixed $criteria): bool
    {
        $d = Values::dateEpoch(Values::firstScalar($values));
        if ($d === null) {
            $this->error('day_of_month_<=() - Invalid date.');
            return false;
        }
        $max = (is_array($criteria) ? $this->resolveBound($criteria[0] ?? null) : Values::number($criteria));
        if (!is_finite($max)) {
            $this->error('day_of_month_<=() - Invalid criteria threshold.');
            return false;
        }
        return Values::utcDayOfMonth($d) <= $max;
    }

    /* ------------------------------------------------------------ helpers */

    private function now(): DateTimeImmutable
    {
        return $this->now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** The left side of a string comparison. */
    private function left(mixed $values): string
    {
        $v = Values::firstScalar($values);
        return Values::string($v ?? '');
    }

    /**
     * A criteria entry as its value: a data reference, "{{ source.field }}", resolves, and one that
     * resolves to nothing (Values::blank: [] and [null] included) throws UnreadableBoundException, so a
     * missing setting can never stand in as "" or as text, and one that
     * resolves to an object (or a list with one in it) drops the rule naming the path
     * (field_not_a_value), never read as "[object Object]", one that holds several values drops it too
     * (field_several_values), never judged on its first, and one that holds a number outside
     * Values::isTextSafeNumber() drops it too (field_number_out_of_range): its caller compares it as
     * text (str_*). Anything else is the value the author typed, as typed
     * (Rule::criteriaProblem has checked it).
     *
     * @throws UnreadableBoundException|LogicTapcraftEngineError
     */
    private function entryValue(mixed $entry): mixed
    {
        $path = Values::reference($entry);
        if ($path === null) {
            return $entry;
        }
        $resolved = $this->getPropertyByPath($path)[0] ?? null;
        if (Values::blank($resolved)) {
            throw new UnreadableBoundException($path);
        }
        self::refuseObjectAt($path, $resolved);
        if (Values::severalValues($resolved)) {
            throw LogicTapcraftEngineError::severalValues([$path]);
        }
        if (Values::holdsNumberOutOfTextRange($resolved)) {
            throw LogicTapcraftEngineError::numberOutOfRange([$path]);
        }
        return Values::oneValue($resolved);
    }

    /**
     * The data paths a range's criteria reads, in order: what a reversed range names.
     *
     * @return list<string>
     */
    private function referencesIn(mixed $criteria): array
    {
        return array_values(array_filter(array_map(Values::reference(...), is_array($criteria) ? $criteria : []), static fn(?string $p): bool => $p !== null));
    }

    /** The right side of a string comparison: ["text"] or ["source.field"]. */
    private function stringCriteria(mixed $criteria): string
    {
        $entry = is_array($criteria) ? ($criteria[0] ?? null) : $criteria;
        return Values::string(Values::firstScalar($this->entryValue($entry)) ?? '');
    }

    /** The sought value of a set operator: a text, number or boolean, or the first element of a list. Nothing is "". */
    private function setItem(mixed $values): mixed
    {
        if (Values::blank($values)) {
            return '';
        }
        if (is_scalar($values)) {
            return $values;
        }
        if (is_array($values)) {
            return $values[0] ?? '';
        }
        return '';
    }

    /**
     * The members a set's reference, "{{ source.field }}", gives: the items of the list it holds, at any
     * depth. Every reference must be a list with something in it: one that is not in the data drops the rule
     * naming the path (field_missing), one that holds nothing ([], null, "", a list of only those) does too, as
     * a bound's does (UnreadableBoundException, blank_reference), one that holds an object, or a list with one in it, too
     * (field_not_a_value), one that holds anything else but a list was no set (field_not_a_set), and one
     * that holds a number outside Values::isTextSafeNumber() is out of range (field_number_out_of_range).
     *
     * @return list<mixed>
     * @throws MissingFieldException|UnreadableBoundException|LogicTapcraftEngineError
     */
    private function referenceMembers(string $path): array
    {
        if ($this->missingPaths([$path]) !== []) {
            throw new MissingFieldException([$path]);
        }
        $resolved = $this->getPropertyByPath($path)[0] ?? null;
        if (Values::blank($resolved)) {
            throw new UnreadableBoundException($path);
        }
        self::refuseObjectAt($path, $resolved);
        if (!is_array($resolved)) {
            throw LogicTapcraftEngineError::notASet([$path]);
        }
        if (Values::holdsNumberOutOfTextRange($resolved)) {
            throw LogicTapcraftEngineError::numberOutOfRange([$path]);
        }
        return Values::flatList($resolved);
    }

    /**
     * The set in_set / not_in_set compare with. Each criteria entry is a nested list, a reference to a
     * list (its items), or a literal. It is never empty: Rule refuses [], and an empty reference drops the
     * rule. Null (and logged) when criteria isn't a list.
     *
     * @return list<mixed>|null
     */
    private function comparisonSet(mixed $criteria, string $label): ?array
    {
        if (!is_array($criteria)) {
            $this->error("$label() - Criteria must be an array.");
            return null;
        }
        $set = [];
        foreach ($criteria as $c) {
            $path = Values::reference($c);
            if (is_array($c)) {
                array_push($set, ...Values::flatList($c));
            } elseif ($path !== null) {
                array_push($set, ...$this->referenceMembers($path));
            } else {
                $set[] = $c;
            }
        }
        return $set;
    }

    /**
     * One bound as a number. A reference, "{{ source.field }}", reads the data; anything else is a
     * literal read by Values::number() (0 included; Rule has checked it). A reference that resolves to
     * nothing (Values::blank) throws UnreadableBoundException: a blank setting must never become a bound
     * that silently decides the rule. One that resolves to an object drops the rule naming the path
     * (field_not_a_value), one that holds several values too (field_several_values), and one that
     * resolves to anything else that is not a number drops it too
     * (field_not_a_number): never a NAN bound that fails the rule as if it were judged.
     *
     * @throws UnreadableBoundException|LogicTapcraftEngineError
     */
    private function resolveBound(mixed $c): float
    {
        $path = Values::reference($c);
        if ($path === null) {
            return Values::number($c);
        }
        $raw = $this->getPropertyByPath($path)[0] ?? null;
        if (Values::blank($raw)) {
            throw new UnreadableBoundException($path);
        }
        self::refuseObjectAt($path, $raw);
        if (Values::severalValues($raw)) {
            throw LogicTapcraftEngineError::severalValues([$path]);
        }
        $n = Values::number($raw);
        if (is_nan($n)) {
            throw LogicTapcraftEngineError::notANumber([$path]);
        }
        return $n;
    }

    /** @throws LogicTapcraftEngineError when what a reference resolved to is, or holds, an object */
    private static function refuseObjectAt(string $path, mixed $resolved): void
    {
        foreach (Values::flatList($resolved) as $v) {
            if ($v instanceof stdClass) {
                throw LogicTapcraftEngineError::notAValue([$path]);
            }
        }
    }
}
