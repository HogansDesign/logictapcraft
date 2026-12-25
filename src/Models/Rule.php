<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Models;

use Closure;
use LogicTapcraft\Exceptions\InvalidRule;
use LogicTapcraft\Services\Pattern;
use LogicTapcraft\Services\Values;
use JsonException;
use stdClass;

/**
 * A rule: the row's structure and types, its JSON columns normalized (stored text or
 * values), its sub-rules and reactions validated. Mirrors Rule.js: the same defaults,
 * the same enums, the same refusals.
 *
 * JSON values decode the way they do in JavaScript: an object becomes a stdClass, a list a PHP list.
 */
final class Rule
{
    /** Exactly the operators the engine implements, in catalog order. */
    public const array OPERATOR_ENUM = [
        'exists', 'is_true', 'is_false', 'regex',
        'num_>', 'num_>=', 'num_<', 'num_<=', 'num_=', 'num_!=',
        'str_=', 'str_!=',
        'in_set', 'between', 'date_tolerance', 'not_in_set',
        'days_from_today_>=', 'day_of_month_<=', 'days_from_today_<=', 'is_empty',
        'outside',
    ];

    public const array ON_FAIL_ENUM = ['RESTRICT', 'WARN', 'LOG'];
    public const array ON_PASS_ENUM = ['CONTINUE', 'WARN'];

    /**
     * A reaction's structure, the same in both ports. The action says where it runs: readonly, hide,
     * remove and script act on the page (the JS engine runs them), call names the host's handlers (the
     * PHP engine runs them). Each port lists the other side's triggered reactions in its result and
     * runs none of them. A rule never says which port it serves.
     */
    public const array REACTION_ACTION_ENUM = ['readonly', 'hide', 'remove', 'script', 'call'];
    /** The actions that act on page elements by id, and so take a scope. script and call take none. */
    public const array ELEMENT_ACTION_ENUM = ['readonly', 'hide', 'remove'];
    public const array REACTION_SCOPE_ENUM = ['self', 'parent', 'closest_li'];
    public const array REACTION_CONDITION_ENUM = ['on_pass', 'on_fail'];
    /** A call reaction's handler name: a letter or _, then letters, digits, _ and dots. Never a path. */
    public const string HANDLER_NAME = '/^[A-Za-z_][A-Za-z0-9_.]*$/D';
    /** Digit text: one or more of 0-9 and nothing else (no sign, space, point or line break). */
    public const string DIGITS = '/^[0-9]+$/D';
    /** Text of ASCII bytes only (0x00 to 0x7F), read byte by byte. */
    public const string ASCII_ONLY = '/^[\x00-\x7F]*$/D';

    /** The largest whole number JavaScript holds exactly (Number.MAX_SAFE_INTEGER): an id's ceiling in both ports. */
    public const int MAX_SAFE_INTEGER = 9007199254740991;

    public readonly int $id;
    public readonly bool $active;
    /** A grouping the host targets Tap Rules with, like area: free text, never a fixed list. */
    public readonly string $type;
    public readonly string $area;
    public readonly int $sequence;
    /** @var list<string> */
    public readonly array $target;
    public readonly int $operatorId;
    public readonly string $operatorName;
    public readonly mixed $criteria;
    /** @var list<stdClass>|null */
    public readonly ?array $subRule;
    public readonly string $onFail;
    public readonly string $onPass;
    /** @var list<stdClass>|null */
    public readonly ?array $reaction;
    public readonly ?string $pass;
    public readonly ?string $fail;
    public readonly ?string $warn;
    public readonly ?string $description;
    /** @var list<string> The author's labels for finding the rule: never read by evaluation. */
    public readonly array $tags;
    /** The column is text (who saved it, e.g. an email address); null when not given. */
    public readonly ?string $updatedBy;
    public readonly ?string $updatedAt;
    public readonly ?string $createdAt;

    /**
     * @param array<string, mixed> $row a stored row (JSON columns as text) or a definition (as values)
     * @throws InvalidRule when the row is not a valid rule
     */
    public function __construct(array $row = [])
    {
        // Checked in this order, with these messages, in both ports (Rule.js). A field a rule must state
        // has no default: a missing one reads as null and is refused like any other bad value.
        $type = self::identity($row['type'] ?? null, 'type');
        $area = self::identity($row['area'] ?? null, 'area');
        $operator = $row['operator_name'] ?? null;
        if (!in_array($operator, self::OPERATOR_ENUM, true)) {
            throw new InvalidRule(self::invalid('operator_name', $operator));
        }
        $onFail = $row['on_fail'] ?? null;
        if (!in_array($onFail, self::ON_FAIL_ENUM, true)) {
            throw new InvalidRule(self::invalid('on_fail', $onFail));
        }
        $onPass = $row['on_pass'] ?? null;
        if (!in_array($onPass, self::ON_PASS_ENUM, true)) {
            throw new InvalidRule(self::invalid('on_pass', $onPass));
        }

        $this->id = self::asId($row['id'] ?? null, 'id');
        // Required, as a sub-rule's is: a row with no active is refused, never read as off.
        $this->active = self::asActive($row['active'] ?? null);
        $this->type = $type;
        $this->area = $area;
        // Required, as a sub-rule's is: a row with no sequence is refused, never placed at 1.
        $this->sequence = self::asSequence($row['sequence'] ?? null);
        $this->target = self::normalizeJson($row['target'] ?? null, 'target')
            ?? throw new InvalidRule(self::invalid('target', $row['target'] ?? null, 'a non-empty array of data paths'));
        $count = self::valuesProblem($operator, count($this->target), false);
        if ($count !== null) {
            throw new InvalidRule(self::invalid('target', $this->target, $count));
        }
        $this->operatorId = self::asId($row['operator_id'] ?? null, 'operator_id');
        $this->operatorName = $operator;
        $this->criteria = self::normalizeJson($row['criteria'] ?? null, 'criteria');
        $problem = self::criteriaProblem($operator, $this->criteria);
        if ($problem !== null) {
            throw new InvalidRule(self::invalid('criteria', $this->criteria, $problem));
        }
        $this->subRule = self::normalizeJson($row['sub_rule'] ?? null, 'sub_rule', $this->sequence);
        $this->onFail = $onFail;
        $this->onPass = $onPass;
        $this->reaction = self::normalizeJson($row['reaction'] ?? null, 'reaction');
        $this->pass = self::message($row['pass'] ?? null, 'pass', true, 'a rule says why it passes');
        $this->fail = self::message($row['fail'] ?? null, 'fail', true, 'a rule says why it fails');
        $this->warn = self::message($row['warn'] ?? null, 'warn', $onFail === 'WARN' || $onPass === 'WARN', 'a rule that can WARN says what it warns of');
        $this->description = self::normalizeText($row['description'] ?? null, 'description');
        // A row without tags has none; a tags that is there is a list, null included in what is refused.
        $this->tags = self::asTags(array_key_exists('tags', $row) ? $row['tags'] : []);
        $this->updatedBy = self::normalizeText($row['updated_by'] ?? null, 'updated_by');
        $this->updatedAt = self::asTimestamp($row['updated_at'] ?? null, 'updated_at');
        $this->createdAt = self::asTimestamp($row['created_at'] ?? null, 'created_at');
    }

    /**
     * Any whitespace or invisible mark at either end, Unicode included (a no-break space or a byte-order
     * mark pasted from a document). An identity (type, area, a data path) with one never matches the
     * value it looks like. The same class as Rule.EDGE_SPACE in Rule.js.
     */
    public const string EDGE_SPACE ='/^[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]|[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]$/uD';

    /** The one message shape for a refused value: "Invalid <field> value: <the value as JSON>". */
    private static function invalid(string $field, mixed $value, string $why = ''): string
    {
        return "Invalid $field value: " . self::jsonText($value) . ($why === '' ? '' : " ($why)");
    }

    /**
     * A value as JSON.stringify writes it, so a message reads the same in both ports. Each number is
     * written by Values::string(), as JavaScript writes it (2.0 is 2, 0.00001 is 0.00001), never by
     * json_encode() (1.0e-5) or a PHP setting; one outside Values::isTextSafeNumber() is written
     * <number out of range>, as Rule.invalid() in Rule.js writes it, never 1e+21. An object's keys are in
     * JavaScript's order (jsOrder()). Mirrors Rule.jsonText in Rule.js.
     */
    public static function jsonText(mixed $value): string
    {
        // Written here, piece by piece, so no text of the value is ever taken for a number: only a
        // number is written by Values::string(), and every text whole by json_encode().
        $write = static function (mixed $v) use (&$write): ?string {
            return match (true) {
                $v === null => 'null',
                is_bool($v) => $v ? 'true' : 'false',
                is_int($v), is_float($v) && is_finite($v) => Values::isTextSafeNumber($v) ? Values::string($v) : '<number out of range>',
                // INF and NAN: no number JSON holds, written as one past text is, as Rule.jsonText() writes it.
                is_float($v) => '<number out of range>',
                is_string($v) => ($json = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS)) === false ? null : $json,
                is_array($v) && array_is_list($v) => self::joined('[', ']', array_map($write, $v)),
                is_array($v), $v instanceof stdClass => self::members($write, is_array($v) ? $v : get_object_vars($v)),
                default => null,   // a resource or an object of a class: JSON has no form for it
            };
        };
        return $write($value) ?? 'unencodable';
    }

    /**
     * An object as jsonText() writes it: its members in JavaScript's order (jsOrder()), each key and value
     * written by $write; null when any can't be.
     *
     * @param Closure(mixed): ?string $write
     * @param array<array-key, mixed> $members
     */
    private static function members(Closure $write, array $members): ?string
    {
        $parts = [];
        foreach (get_object_vars(self::jsOrder($members)) as $key => $member) {
            $parts[] = ($k = $write((string) $key)) === null || ($m = $write($member)) === null ? null : "$k:$m";
        }
        return self::joined('{', '}', $parts);
    }

    /**
     * $parts between $open and $close, comma-separated; null when any part is (it can't be written).
     *
     * @param list<?string> $parts
     */
    private static function joined(string $open, string $close, array $parts): ?string
    {
        return in_array(null, $parts, true) ? null : $open . implode(',', $parts) . $close;
    }

    /**
     * An object's members in the order JavaScript keeps them, so a value shows the same in both ports: the
     * keys that are array indexes (a whole number 0 to 4294967294, no sign, no leading zero) first, in
     * ascending order, then every other key in the order given ("01", "-1" and "4294967295" among them).
     * Always an object, even when its keys run 0, 1, 2.
     *
     * @param array<array-key, mixed> $members
     */
    private static function jsOrder(array $members): stdClass
    {
        return (object) self::inJsKeyOrder($members);
    }

    /**
     * A value with every object in it, at any depth, in the order JavaScript keeps its keys (jsOrder()), so
     * a value the host handed over (the criteria a source was loaded with) is answered alike in both ports.
     * An array stays an array and a stdClass a stdClass; a list keeps its order.
     */
    public static function jsOrdered(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return (object) self::inJsKeyOrder(array_map(self::jsOrdered(...), get_object_vars($value)));
        }
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::jsOrdered(...), $value);
        return array_is_list($value) ? $value : self::inJsKeyOrder($value);
    }

    /**
     * @param array<array-key, mixed> $members
     * @return array<array-key, mixed>
     */
    private static function inJsKeyOrder(array $members): array
    {
        $indexes = [];
        $rest = [];
        foreach ($members as $key => $member) {
            $key = (string) $key;
            if (preg_match('/^(0|[1-9][0-9]{0,9})$/D', $key) === 1 && (int) $key <= 4294967294) {
                $indexes[(int) $key] = $member;
            } else {
                $rest[] = [$key, $member];
            }
        }
        ksort($indexes, SORT_NUMERIC);
        // An array keeps the order members were added, and its cast to an object takes any key, the empty one too.
        $ordered = $indexes;
        foreach ($rest as [$key, $member]) {
            $ordered[$key] = $member;
        }
        return $ordered;
    }

    /** Why a set refuses a number it could not write as text the same in both ports. Rule.SET_NUMBER_RANGE in Rule.js. */
    public const string SET_NUMBER_RANGE = 'a number in a set is 0, or 0.000001 to 9007199254740991 either side of 0; write a larger or smaller one as text, "9007199254740993"';

    /**
     * type or area: text that is not blank and has no surrounding spaces. A tap's rules are found by an
     * exact (type, area) match, so " APPROVED" is never "APPROVED"; nothing trims it quietly.
     *
     * @throws InvalidRule
     */
    private static function identity(mixed $v, string $field): string
    {
        if (!is_string($v) || trim($v) === '' || preg_match(self::EDGE_SPACE, $v) !== 0) {
            throw new InvalidRule(self::invalid($field, $v, 'text, not blank, without surrounding spaces'));
        }
        return $v;
    }

    /**
     * active: 1 or 0 (a tinyint), true or false (JSON), "1" or "0" (a driver that returns text),
     * required (left out, it is refused, as a sub-rule's is). Anything else ("yes", 2, null, "true") is refused. Mirrors Rule.asActive.
     *
     * @throws InvalidRule
     */
    private static function asActive(mixed $v, string $field = 'active'): bool
    {
        return match (true) {
            // 1.0 and 0.0 too: JSON's 1.0 is a float here and plain 1 in JavaScript.
            $v === true, $v === 1, $v === 1.0, $v === '1' => true,
            $v === false, $v === 0, $v === 0.0, $v === '0' => false,
            default => throw new InvalidRule(self::invalid($field, $v, '1, 0, true or false')),
        };
    }

    /**
     * @param array<string, mixed> $row
     * @throws InvalidRule
     */
    public static function fromArray(array $row): self
    {
        return new self($row);
    }

    /**
     * A sub-rule's sequence: its place under its rule, in decimal, the rule's own sequence as its whole
     * part and 1 to 3 places, not all 0: 5.1, 5.01, 5.001 under rule 5. A number (written as JavaScript
     * writes it, Values::string()), or its text ("5.10" is 5.1: trailing zeros are insignificant, and so
     * are leading ones). Anything else is refused. Returns the number. Mirrors Rule.asSubSequence in Rule.js.
     *
     * @throws InvalidRule
     */
    public static function asSubSequence(mixed $v, int $parent): float
    {
        $text = match (true) {
            (is_int($v) || (is_float($v) && is_finite($v))) && Values::isTextSafeNumber($v) => Values::string($v),
            is_string($v) => $v,
            default => null,
        };
        if ($text === null || preg_match('/^([0-9]+)\.([0-9]{1,3})$/D', $text, $m) !== 1 || (int) $m[1] !== $parent || preg_match('/^0+$/D', $m[2]) === 1) {
            throw new InvalidRule(self::invalid('sub_rule.sequence', $v, "a decimal: its rule's sequence, a point, then 1 to 3 digits, not all 0, as $parent.1"));
        }
        return (float) "$m[1].$m[2]";
    }

    /** A sequence as whole thousandths (5.1 is 5100), so places compare exactly, never as floats. Mirrors Rule.place(). */
    public static function place(int|float $sequence): int
    {
        return (int) round($sequence * 1000);
    }

    /**
     * A sub-rule's sequence under another parent: its place kept, its whole part the parent's (5.1 under
     * rule 7 is 7.1). Worked in thousandths, never float arithmetic. Mirrors Rule.underParent().
     */
    public static function underParent(int|float $sequence, int $parent): float
    {
        return (float) sprintf('%d.%03d', $parent, self::place($sequence) % 1000);
    }

    /** The most sub-rules a rule may have: three decimal places, 1 to 999. */
    public const int MOST_SUB_RULES = 999;

    /**
     * The most rules a tap may have, so a rule's sequence is 1 to 999, as a rule's sub-rules are .001
     * to .999. The column has room above it (SMALLINT UNSIGNED): the stores' own, to move a rule.
     */
    public const int MOST_RULES = 999;

    /**
     * How deep a JSON column may nest, lists and objects counted alike (`[1]` is one level). No column a rule
     * has goes past a few; the limit is one every port can hold (PHP's parser stops at 512), so a deeper
     * column is refused in the same words everywhere, before it is decoded.
     */
    public const int MOST_DEPTH = 64;

    /**
     * The sequence of the sub-rule at $position (1, 2, …) of $count under rule $parent, as every save
     * numbers them: one place up to 9 (5.1 … 5.9), two up to 99 (5.01 … 5.99), three up to 999
     * (5.001 … 5.999). Mirrors Rule.subSequence().
     */
    public static function subSequence(int $parent, int $position, int $count): float
    {
        $places = $count <= 9 ? 1 : ($count <= 99 ? 2 : 3);
        return (float) sprintf("%d.%0{$places}d", $parent, $position);
    }

    /**
     * Where a sub-rule's sequence places it among its siblings: its fraction in thousandths (5.15 is
     * 150), whatever its whole part, or null when it is not a decimal of 1 to 3 places, not all 0 (a
     * number, or its text). Mirrors Rule.subPlace().
     */
    public static function subPlace(mixed $v): ?int
    {
        $text = match (true) {
            (is_int($v) || (is_float($v) && is_finite($v))) && Values::isTextSafeNumber($v) => Values::string($v),
            is_string($v) => $v,
            default => null,
        };
        if ($text === null || preg_match('/^[0-9]+\.([0-9]{1,3})$/D', $text, $m) !== 1 || preg_match('/^0+$/D', $m[1]) === 1) {
            return null;
        }
        return (int) str_pad($m[1], 3, '0');
    }

    /* ------------------------------------------------------------ normalizing */

    /**
     * The evaluation order within the Tap Rules (type, area): a whole number from 1 to MOST_RULES (999),
     * required (left out, it is refused); anything else (null, 0, a negative, a fraction, a boolean,
     * other text, a number past 999) is refused. Text of digits is a stored row's form and is read as its
     * number, and so is a DECIMAL column's "3.000": trailing zeros are insignificant. Mirrors
     * Rule.asSequence in Rule.js.
     *
     * @throws InvalidRule
     */
    private static function asSequence(mixed $v, string $field = 'sequence'): int
    {
        // A number past MOST_RULES is read as MOST_RULES + 1 before any cast, so no width of it overflows an int.
        $n = match (true) {
            is_int($v) => $v,
            is_float($v) && is_finite($v) && floor($v) === $v => abs($v) > self::MOST_RULES ? self::MOST_RULES + 1 : (int) $v,
            is_string($v) && preg_match('/^[0-9]+(\.0{1,3})?$/D', $v) === 1 => (int) min((float) $v, self::MOST_RULES + 1),
            default => null,
        };
        if ($n === null || $n < 1 || $n > self::MOST_RULES) {
            throw new InvalidRule(self::invalid($field, $v, 'a whole number from 1 to ' . self::MOST_RULES));
        }
        return $n;
    }

    /**
     * id or operator_id: a whole number of 0 or more, 0 when the rule has none yet (null or left out). A
     * string of digits is a stored row's form and is read as its number. Anything else (a negative, a
     * fraction, a boolean, other text, a list, or a number past 2^53 - 1, which JavaScript can't hold
     * exactly) is refused. Mirrors Rule.asId in Rule.js.
     *
     * @throws InvalidRule
     */
    private static function asId(mixed $v, string $field): int
    {
        $n = match (true) {
            $v === null => 0,
            is_int($v) => $v,
            is_float($v) && is_finite($v) && floor($v) === $v && abs($v) <= self::MAX_SAFE_INTEGER => (int) $v,
            // More than 16 digits is past 2^53 - 1 (and could overflow PHP's int): refused below.
            is_string($v) && preg_match(self::DIGITS, $v) === 1 => strlen(ltrim($v, '0')) > 16 ? -1 : (int) $v,
            default => null,
        };
        if ($n === null || $n < 0 || $n > self::MAX_SAFE_INTEGER) {
            throw new InvalidRule(self::invalid($field, $v, 'a whole number from 0 to 9007199254740991'));
        }
        return $n;
    }

    /**
     * updated_at or created_at: text as the store wrote it, or null. Mirrors Rule.asTimestamp.
     *
     * @throws InvalidRule
     */
    private static function asTimestamp(mixed $v, string $field): ?string
    {
        if ($v === null) {
            return null;
        }
        if (!is_string($v)) {
            throw new InvalidRule(self::invalid($field, $v, 'text or null'));
        }
        return $v;
    }

    /**
     * A JSON column as a value. Stored text that starts like JSON ({, [ or ") is decoded; nothing
     * (null, '', 'null') is null. target, sub_rule and reaction are then validated. criteria may be
     * plain text that only looks like JSON (a regex such as "[A-Z]{3}"), so text that doesn't decode is
     * kept as written.
     *
     * @throws InvalidRule
     */
    /**
     * Refuses a column nested deeper than MOST_DEPTH: its JSON text scanned bracket by bracket (a bracket
     * inside a string is text, not nesting), or its decoded value walked, never past the limit.
     */
    private static function refuseDeep(string $field, mixed $value): void
    {
        $deep = false;
        if (is_string($value)) {
            $depth = 0;
            $inString = false;
            for ($i = 0, $n = strlen($value); $i < $n && !$deep; $i++) {
                $c = $value[$i];
                if ($inString) {
                    if ($c === '\\') {
                        $i++;
                    } elseif ($c === '"') {
                        $inString = false;
                    }
                } elseif ($c === '"') {
                    $inString = true;
                } elseif ($c === '[' || $c === '{') {
                    $deep = ++$depth > self::MOST_DEPTH;
                } elseif ($c === ']' || $c === '}') {
                    $depth--;
                }
            }
        } else {
            $deep = self::nestedPast($value, 1);
        }
        if ($deep) {
            throw new InvalidRule("Invalid $field value: it is nested more than " . self::MOST_DEPTH . ' levels deep');
        }
    }

    /** Whether $v, at $depth, nests past MOST_DEPTH: walked never further than the limit. */
    private static function nestedPast(mixed $v, int $depth): bool
    {
        if (!is_array($v) && !$v instanceof stdClass) {
            return false;
        }
        if ($depth > self::MOST_DEPTH) {
            return true;
        }
        foreach ((array) $v as $item) {
            if ((is_array($item) || $item instanceof stdClass) && self::nestedPast($item, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A JSON column never holds a number too large to be one (1e400 reads as infinity): refused, with
     * no value in the message, as Rule.js refuses it, wherever it sits in the column.
     *
     * @throws InvalidRule
     */
    private static function refuseNonFinite(string $field, mixed $value): void
    {
        if (self::holdsNonFinite($value)) {
            throw new InvalidRule("Invalid $field value: it holds a number too large to read (not valid JSON)");
        }
    }

    /** Whether $v holds a float that isn't finite, wherever it sits. */
    private static function holdsNonFinite(mixed $v): bool
    {
        if (is_float($v)) {
            return !is_finite($v);
        }
        if (is_array($v) || $v instanceof stdClass) {
            foreach ((array) $v as $item) {
                if ((is_float($item) || is_array($item) || $item instanceof stdClass) && self::holdsNonFinite($item)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * A sub-rule's keys in the order every port and every store reads them: a row's own (the check, what
     * happens, the messages, the reaction), whatever order the store handed back (MySQL's JSON column sorts
     * them). A key outside these follows, in its stored order. Mirrors Rule.SUB_RULE_ORDER in Rule.js.
     */
    public const array SUB_RULE_ORDER = ['active', 'sequence', 'depends', 'operator_name', 'criteria', 'on_fail', 'on_pass', 'pass', 'fail', 'warn', 'reaction'];

    /** A reaction's keys in that order: what it does, where, when, to which. Mirrors Rule.REACTION_ORDER. */
    public const array REACTION_ORDER = ['action', 'scope', 'on_condition', 'ids'];

    /** $object's keys in $order, then any other in its own order: the same values, only placed. */
    private static function inOrder(stdClass $object, array $order): stdClass
    {
        $placed = new stdClass();
        foreach ($order as $key) {
            if (property_exists($object, $key)) {
                $placed->{$key} = $object->{$key};
            }
        }
        foreach (get_object_vars($object) as $key => $value) {
            if (!property_exists($placed, (string) $key)) {
                $placed->{$key} = $value;
            }
        }
        return $placed;
    }

    /** A sub-rule in SUB_RULE_ORDER, its own reactions (a list, or one bare object) in REACTION_ORDER. */
    private static function subRuleInOrder(stdClass $sub): stdClass
    {
        $placed = self::inOrder($sub, self::SUB_RULE_ORDER);
        if (is_array($placed->reaction ?? null)) {
            $placed->reaction = array_map(static fn(mixed $r): mixed => $r instanceof stdClass ? self::inOrder($r, self::REACTION_ORDER) : $r, $placed->reaction);
        } elseif (($placed->reaction ?? null) instanceof stdClass) {
            $placed->reaction = self::inOrder($placed->reaction, self::REACTION_ORDER);
        }
        return $placed;
    }

    private static function normalizeJson(mixed $input, string $field, ?int $parent = null): mixed
    {
        if ($input === null || $input === '' || $input === 'null') {
            return null;
        }

        if (is_string($input)) {
            $trimmed = trim($input);
            // criteria text is always JSON ('[180]', '["policy.max_days"]'); the other columns are JSON
            // when they look like it, and refused below when they don't.
            if ($field === 'criteria' || preg_match('/^[{\["]/', $trimmed) === 1) {
                self::refuseDeep($field, $trimmed);
                try {
                    $input = json_decode($trimmed, false, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    // A lone surrogate (\ud800) is refused here, as JSON.parse's answer is in Rule.js.
                    throw new InvalidRule(self::invalid($field, $input, 'not valid JSON'));
                }
                // Only a number with an exponent (a digit, e or E, a digit, a sign between them or not) or one
                // of 309 digits or more decodes past a float's range: text with neither is spared the walk.
                if (preg_match('/\d[eE][+-]?\d|\d{309}/', $trimmed) === 1) {
                    self::refuseNonFinite($field, $input);
                }
            }
        } elseif (is_array($input) || is_object($input)) {
            self::refuseDeep($field, $input);
            // A definition's values: objects become stdClass and lists stay lists, as in JavaScript. A number
            // that isn't finite can't be written as JSON: the encoder's refusal is refuseNonFinite()'s.
            try {
                $json = self::encode($input);
            } catch (JsonException $e) {
                if ($e->getCode() === JSON_ERROR_INF_OR_NAN) {
                    self::refuseNonFinite($field, $input);
                }
                throw $e;
            }
            try {
                $input = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                // What the encoder wrote is JSON: only a key PHP can't give an object, one that starts with NUL, fails here.
                throw new InvalidRule("Invalid $field value: it has a key that starts with NUL (not valid JSON)");
            }
        }

        switch ($field) {
            case 'target':
                if (!self::isListOfStrings($input)) {
                    throw new InvalidRule(self::invalid('target', $input, 'a non-empty array of data paths'));
                }
                foreach ($input as $item) {
                    if (preg_match(self::REFERENCE, $item) !== 1) {
                        throw new InvalidRule(self::invalid('target', $input, 'each path is source.field: letters, digits, _ and -'));
                    }
                }
                return $input;
            case 'sub_rule':
                $subs = is_array($input) && array_is_list($input) ? $input : [$input];
                foreach ($subs as $sub) {
                    self::validateSubRule($sub, (int) $parent);
                }
                return array_map(static fn(stdClass $sub): stdClass => self::subRuleInOrder($sub), $subs);
            case 'reaction':
                $reactions = is_array($input) && array_is_list($input) ? $input : [$input];
                foreach ($reactions as $reaction) {
                    self::validateReaction($reaction);
                }
                return array_map(static fn(stdClass $reaction): stdClass => self::inOrder($reaction, self::REACTION_ORDER), $reactions);
            default:
                return $input;
        }
    }

    /** The most tags a rule holds, and the most characters (Unicode code points) in one. */
    public const int MOST_TAGS = 20;
    public const int TAG_MAX = 40;
    /** A line break or a control character, which no tag holds. The same class as Rule.TAG_BREAK in Rule.js. */
    public const string TAG_BREAK = '/[\p{Cc}\x{2028}\x{2029}]/u';

    /**
     * Why a rule's tags are refused, or null when they are fine: [the tag's index, or null for the
     * list, why]. A list of at most MOST_TAGS, each text of 1 to TAG_MAX characters with no space at
     * either end (EDGE_SPACE) and no line break or control character, each once, compared without case
     * (Payroll is payroll); case is kept as typed. The one copy of the rule, read by RuleValidator too.
     * Mirrors Rule.tagsProblem in Rule.js.
     *
     * @return array{0: ?int, 1: string}|null
     */
    public static function tagsProblem(mixed $tags): ?array
    {
        if (!is_array($tags) || !array_is_list($tags)) {
            return [null, 'a list of tags, [] for none'];
        }
        if (count($tags) > self::MOST_TAGS) {
            return [null, 'at most ' . self::MOST_TAGS . ' tags'];
        }
        foreach ($tags as $i => $tag) {
            // Valid UTF-8, counted in code points, by PCRE: no extension needed.
            if (!is_string($tag) || preg_match('//u', $tag) !== 1) {
                return [$i, 'each tag is text'];
            }
            $length = preg_match_all('/./su', $tag);
            if ($length < 1 || $length > self::TAG_MAX) {
                return [$i, 'each tag is 1 to ' . self::TAG_MAX . ' characters'];
            }
            if (preg_match(self::EDGE_SPACE, $tag) === 1) {
                return [$i, 'a tag has no space at either end'];
            }
            if (preg_match(self::TAG_BREAK, $tag) === 1) {
                return [$i, 'a tag holds no line break or control character'];
            }
            // Without case as both ports' regex engines compare it (Unicode simple case folding, /iu), never a
            // lowercase mapping that differs by language: Payroll is payroll, Café is CAFÉ.
            for ($j = 0; $j < $i; $j++) {
                if (preg_match('/^' . preg_quote($tags[$j], '/') . '$/iuD', $tag) === 1) {
                    return [$i, 'each tag once, compared without case'];
                }
            }
        }
        return null;
    }

    /**
     * The tags column: a list of text (JSON text from a store, a list from a definition), held to
     * tagsProblem(). null is refused, never read as none. Mirrors Rule.asTags in Rule.js.
     *
     * @return list<string>
     * @throws InvalidRule
     */
    private static function asTags(mixed $value): array
    {
        $tags = self::normalizeJson($value, 'tags');
        $problem = self::tagsProblem($tags);
        if ($problem !== null) {
            [$at, $why] = $problem;
            throw new InvalidRule(self::invalid('tags', $tags ?? $value, $at === null ? $why : 'tag ' . ($at + 1) . ": $why"));
        }
        return $tags;
    }

    /**
     * A text column (pass, fail, warn, description, updated_by): text, trimmed, or null. Blank text and
     * the text "null" (any case) are null: a stored row's way of saying nothing. Anything that is not
     * text (a number, a boolean, a list) is refused, never turned into text. Mirrors Rule.normalizeText in Rule.js.
     *
     * @throws InvalidRule
     */
    private static function normalizeText(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidRule(self::invalid($field, $value, 'text or null'));
        }
        $normalized = trim($value);
        return ($normalized === '' || strtolower($normalized) === 'null') ? null : $normalized;
    }

    /**
     * A message (pass, fail, warn): text as normalizeText reads it. A message the rule can be concluded
     * with is required, so an outcome always says something: fail and pass always, warn when on_fail or
     * on_pass is WARN. Mirrors Rule.message in Rule.js.
     *
     * @throws InvalidRule
     */
    private static function message(mixed $value, string $field, bool $required, string $why): ?string
    {
        $text = self::normalizeText($value, $field);
        if ($required && $text === null) {
            $name = str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field;
            throw new InvalidRule(self::invalid($field, $value, "$why: $name is required"));
        }
        return $text;
    }

    /**
     * A sub-rule: an object with active (read as a parent's, true or false), sequence (its place under
     * its rule, asSubSequence()), depends (a non-empty list of strings), an operator from the catalog,
     * criteria (null allowed), on_fail and on_pass from their enums, and fail. Its messages are read and
     * required as a parent's are (message()) and kept as read. Its reactions, when it
     * has any, are held to the same structure as a parent's and normalized to a list. Other keys are
     * the adopter's and are kept. Mirrors Rule.validateSubRule in Rule.js.
     *
     * @throws InvalidRule
     */
    private static function validateSubRule(mixed $sub, int $parent): void
    {
        if (!$sub instanceof stdClass) {
            throw new InvalidRule('Each sub_rule must be an object.');
        }
        foreach (['active', 'sequence', 'depends', 'operator_name', 'criteria', 'on_fail', 'on_pass', 'fail'] as $key) {
            if (!property_exists($sub, $key)) {
                throw new InvalidRule("sub_rule missing required key: $key");
            }
        }
        // Each sub-rule is switched on or off, and ordered under its parent, on its own.
        $sub->active = self::asActive($sub->active, 'sub_rule.active');
        $sub->sequence = self::asSubSequence($sub->sequence, $parent);
        if (!self::isListOfStrings($sub->depends)
            || array_filter($sub->depends, static fn(string $d): bool => preg_match(self::REFERENCE, $d) !== 1) !== []) {
            throw new InvalidRule('sub_rule.depends must be a non-empty array of data paths (source.field).');
        }
        if (!in_array($sub->operator_name, self::OPERATOR_ENUM, true)) {
            throw new InvalidRule('Invalid sub_rule.operator_name value: ' . self::jsonText($sub->operator_name));
        }
        $count = self::valuesProblem($sub->operator_name, count($sub->depends), true);
        if ($count !== null) {
            throw new InvalidRule(self::invalid('sub_rule.depends', $sub->depends, $count));
        }
        $problem = self::criteriaProblem($sub->operator_name, $sub->criteria, count($sub->depends));
        if ($problem !== null) {
            throw new InvalidRule(self::invalid('sub_rule.criteria', $sub->criteria, $problem));
        }
        if (!in_array($sub->on_fail, self::ON_FAIL_ENUM, true)) {
            throw new InvalidRule('Invalid sub_rule.on_fail value: ' . self::jsonText($sub->on_fail));
        }
        if (!in_array($sub->on_pass, self::ON_PASS_ENUM, true)) {
            throw new InvalidRule('Invalid sub_rule.on_pass value: ' . self::jsonText($sub->on_pass));
        }
        // Read as a parent's are, and required as a parent's are.
        $canWarn = $sub->on_fail === 'WARN' || $sub->on_pass === 'WARN';
        $sub->pass = self::message($sub->pass ?? null, 'sub_rule.pass', true, 'a sub-rule says why it passes');
        $sub->fail = self::message($sub->fail, 'sub_rule.fail', true, 'a sub-rule says why it fails');
        if (property_exists($sub, 'warn') || $canWarn) {
            $sub->warn = self::message($sub->warn ?? null, 'sub_rule.warn', $canWarn, 'a sub-rule that can WARN says what it warns of');
        }
        if (property_exists($sub, 'reaction') && $sub->reaction !== null) {
            $reactions = $sub->reaction instanceof stdClass ? [$sub->reaction] : $sub->reaction;
            if (!is_array($reactions) || !array_is_list($reactions)) {
                throw new InvalidRule('sub_rule.reaction must be a reaction object or an array of them.');
            }
            foreach ($reactions as $reaction) {
                self::validateReaction($reaction);
            }
            $sub->reaction = $reactions;
        }
    }

    /**
     * A reaction: an object with action and on_condition from their enums, and ids, a non-empty list of
     * non-blank strings. readonly, hide and remove also need a scope, and their ids are element ids.
     * script and call take no scope: a script's ids hold exactly one base64 script, a call's ids are
     * handler names (HANDLER_NAME), none twice. Other keys are the adopter's
     * and are kept. Mirrors Rule.validateReaction in Rule.js.
     *
     * @throws InvalidRule
     */
    private static function validateReaction(mixed $reaction): void
    {
        if (!$reaction instanceof stdClass) {
            throw new InvalidRule('Each reaction must be an object.');
        }
        if (!property_exists($reaction, 'action')) {
            throw new InvalidRule('Reaction is missing required key: action');
        }
        $action = $reaction->action;
        if (!in_array($action, self::REACTION_ACTION_ENUM, true)) {
            throw new InvalidRule('Invalid reaction.action value: ' . self::jsonText($action));
        }
        if (in_array($action, self::ELEMENT_ACTION_ENUM, true)) {
            if (!property_exists($reaction, 'scope')) {
                throw new InvalidRule('Reaction is missing required key: scope');
            }
            if (!in_array($reaction->scope, self::REACTION_SCOPE_ENUM, true)) {
                throw new InvalidRule('Invalid reaction.scope value: ' . self::jsonText($reaction->scope));
            }
        } elseif (property_exists($reaction, 'scope')) {
            throw new InvalidRule("A $action reaction takes no scope: scope is for readonly, hide and remove.");
        }
        foreach (['on_condition', 'ids'] as $key) {
            if (!property_exists($reaction, $key)) {
                throw new InvalidRule("Reaction is missing required key: $key");
            }
        }
        if (!in_array($reaction->on_condition, self::REACTION_CONDITION_ENUM, true)) {
            throw new InvalidRule('Invalid reaction.on_condition value: ' . self::jsonText($reaction->on_condition));
        }
        if (!self::isListOfStrings($reaction->ids)) {
            throw new InvalidRule('reaction.ids must be a non-empty array of non-blank strings.');
        }
        if ($action === 'script' && count($reaction->ids) !== 1) {
            throw new InvalidRule("A script reaction's ids hold exactly one base64 script.");
        }
        if ($action === 'call') {
            $seen = [];
            foreach ($reaction->ids as $name) {
                if (preg_match(self::HANDLER_NAME, $name) !== 1) {
                    throw new InvalidRule('Invalid handler name in a call reaction: ' . self::jsonText($name)
                        . ' (a letter or _, then letters, digits, _ and .)');
                }
                if (isset($seen[$name])) {
                    throw new InvalidRule('A call reaction names a handler twice: ' . self::jsonText($name));
                }
                $seen[$name] = true;
            }
        }
    }

    /**
     * A data path: source.field[.more], letters, digits, _ and -. The grammar of target and depends,
     * and of what a criteria reference names inside its braces ("{{ policy.max_days }}").
     */
    public const string REFERENCE = '/^[A-Za-z_][A-Za-z0-9_-]*(\.[A-Za-z0-9_-]+)+$/D';

    /**
     * How many data paths (a parent's target, a sub-rule's depends) an operator reads: date_tolerance
     * two dates, a numeric sub-rule one (with criteria) or two (compared with each other; criteriaProblem
     * holds that pairing), every other operator one. A path the operator would never read is refused, not
     * left unchecked. Returns why the count is wrong, or null. Mirrors Rule.valuesProblem in Rule.js.
     */
    public static function valuesProblem(string $operator, int $count, bool $subRule): ?string
    {
        if ($operator === 'date_tolerance') {
            return $count === 2 ? null : 'date_tolerance reads two dates: ["source.from", "source.to"]';
        }
        if ($subRule && str_starts_with($operator, 'num_')) {
            return $count === 1 || $count === 2 ? null : 'a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)';
        }
        return $count === 1 ? null : "$operator reads one data path: [\"source.field\"]";
    }

    /**
     * What is wrong with an operator's criteria, or null when nothing is. The grammar, the same in both
     * ports (Rule.criteriaProblem in Rule.js) and used by the editor's validator:
     *
     * | Operator                                 | Criteria                                                  |
     * |------------------------------------------|-----------------------------------------------------------|
     * | exists, is_empty, is_true, is_false      | null                                                      |
     * | num_*                                    | [number or reference]; null in the two-depends form       |
     * | days_from_today_*, day_of_month_<=       | [number or reference]                                     |
     * | str_=, str_!=                            | [text or reference]                                       |
     * | in_set, not_in_set                       | a list (may be empty) of text, numbers, booleans, null and references to lists, compared as text |
     * | between, outside                         | [lower, upper], each a number or reference; never reversed      |
     * | date_tolerance                           | [min] or [lower, upper], each a number or reference; never reversed |
     * | regex                                    | [pattern] or [reference], a reference's pattern checked when evaluated |
     *
     * A reference reads data: "{{ source.field }}", alone in its entry. Any other string is text the
     * author typed, dots and all ("a@b.com"); it is not empty (but a set may name "" or null, nothing), holds no {{ or }} and has no surrounding space. A
     * number for a numeric operator is a number ([180], never ["180"]); a set's entries are all
     * compared as text.
     *
     * @param int|null $depends the sub-rule's depends count; null for a parent
     */
    public static function criteriaProblem(string $operator, mixed $criteria, ?int $depends = null): ?string
    {
        $isRef = static fn(mixed $e): bool => ($p = \LogicTapcraft\Services\Values::reference($e)) !== null && preg_match(self::REFERENCE, $p) === 1;
        $braces = static fn(mixed $e): bool => is_string($e) && (str_contains($e, '{{') || str_contains($e, '}}'));
        $isNumber = static fn(mixed $e): bool => (is_int($e) || is_float($e)) && is_finite($e);
        $isText = static fn(mixed $e): bool => is_string($e) && trim($e) !== '' && !$braces($e)
            && preg_match(self::EDGE_SPACE, $e) === 0;
        $one = static fn(callable ...$kinds): bool => is_array($criteria) && array_is_list($criteria) && count($criteria) === 1
            && array_filter($kinds, static fn(callable $k): bool => $k($criteria[0])) !== [];
        $entryProblem = static function (mixed $e) use ($isRef, $isText, $braces): ?string {
            // An empty value drops its rule before any operator runs, so "" could never be compared.
            if ($e === '') {
                return 'the empty text "": an empty value drops its rule, so it is never compared';
            }
            if (\LogicTapcraft\Services\Values::reference($e) !== null && !$isRef($e)) {
                return 'a data reference names a path, {{ source.field }}: ' . self::jsonText($e);
            }
            if ($braces($e) && !$isRef($e)) {
                return 'a data reference is written alone in its entry, "{{ source.field }}": ' . self::jsonText($e);
            }
            if (is_string($e) && !$isRef($e) && !$isText($e)) {
                return 'text has no surrounding space: ' . self::jsonText($e);
            }
            return null;
        };

        switch ($operator) {
            case 'exists':
            case 'is_empty':
            case 'is_true':
            case 'is_false':
                return $criteria === null ? null : "$operator takes no criteria";
            case 'num_>': case 'num_>=': case 'num_<': case 'num_<=': case 'num_=': case 'num_!=':
                if ($depends === 2) {
                    return $criteria === null ? null : 'two depends are compared with each other, with no criteria';
                }
                return $one($isNumber, $isRef) ? null : self::criteriaShape($criteria, $entryProblem, 'one number or data reference: [180] or ["{{ policy.max_days }}"]');
            case 'days_from_today_>=':
            case 'days_from_today_<=':
            case 'day_of_month_<=':
                return $one($isNumber, $isRef) ? null : self::criteriaShape($criteria, $entryProblem, 'one number of days or data reference: [10] or ["{{ policy.notice_days }}"]');
            case 'str_=':
            case 'str_!=':
                return $one($isText, $isRef) ? null : self::criteriaShape($criteria, $entryProblem, 'one text or data reference: ["SICK"] or ["{{ policy.code }}"]');
            case 'regex':
                if (!is_array($criteria) || !array_is_list($criteria) || count($criteria) !== 1 || !is_string($criteria[0]) || $criteria[0] === '') {
                    return 'one pattern or data reference: ["^[A-Z]{3}$"] or ["{{ policy.code_pattern }}"]';
                }
                // A reference's pattern is read, and held to the same syntax, when the rule is evaluated.
                if ($isRef($criteria[0])) {
                    return null;
                }
                $outside = Pattern::problem($criteria[0]);
                return $outside === null ? null : "outside the regex syntax both ports share: $outside";
            case 'in_set':
            case 'not_in_set':
                if (!is_array($criteria) || !array_is_list($criteria)) {
                    return 'a list of text, numbers, booleans, null and data references';
                }
                foreach ($criteria as $e) {
                    if ($e === null || $e === '') {
                        continue; // Nothing is a member an author may name.
                    }
                    if (!$isRef($e) && !$isText($e) && !$isNumber($e) && !is_bool($e)) {
                        return $entryProblem($e) ?? 'each entry is text, a number, a boolean, null or a data reference: ' . self::jsonText($e);
                    }
                    if ($isNumber($e) && !Values::isTextSafeNumber($e)) {
                        return self::SET_NUMBER_RANGE;
                    }
                }
                return null;
            case 'between':
            case 'outside':
                // A range is a list, [lower, upper]: an object is no range.
                $ok = is_array($criteria) && array_is_list($criteria) && count($criteria) === 2
                    && array_filter($criteria, static fn($e) => !$isNumber($e) && !$isRef($e)) === [];
                if (!$ok) {
                    return self::criteriaShape($criteria, $entryProblem, '[lower, upper], each a number or data reference');
                }
                // As floats, the numbers every port compares: past 2^53, two whole numbers a float can't tell apart are equal.
                return $isNumber($criteria[0]) && $isNumber($criteria[1]) && (float) $criteria[0] > (float) $criteria[1] ? 'the lower limit comes first: [lower, upper]' : null;
            case 'date_tolerance':
                $ok = is_array($criteria) && array_is_list($criteria) && in_array(count($criteria), [1, 2], true)
                    && array_filter($criteria, static fn($e) => !$isNumber($e) && !$isRef($e)) === [];
                if (!$ok) {
                    return self::criteriaShape($criteria, $entryProblem, '[min] or [lower, upper] days, each a number or data reference');
                }
                return count($criteria) === 2 && $isNumber($criteria[0]) && $isNumber($criteria[1]) && (float) $criteria[0] > (float) $criteria[1] ? 'the lower limit comes first: [lower, upper] days' : null;
            default:
                return null;
        }
    }

    /** The most specific reason a list's entries fail, else the operator's expected shape. */
    private static function criteriaShape(mixed $criteria, callable $entryProblem, string $expected): string
    {
        if (is_array($criteria) && array_is_list($criteria)) {
            foreach ($criteria as $e) {
                $problem = $entryProblem($e);
                if ($problem !== null) {
                    return $problem;
                }
            }
            foreach ($criteria as $e) {
                if (is_string($e) && preg_match(self::REFERENCE, $e) === 1) {
                    return 'a data reference is written "{{ ' . $e . ' }}", not ' . self::jsonText($e);
                }
                if (Values::isNumberText($e)) {
                    return 'a number is written as a number: [' . $e . '], not ["' . $e . '"]';
                }
            }
        }
        return $expected;
    }

    /** A non-empty list whose every item is a non-blank string. */
    private static function isListOfStrings(mixed $v): bool
    {
        if (!is_array($v) || !array_is_list($v) || $v === []) {
            return false;
        }
        foreach ($v as $item) {
            if (!is_string($item) || trim($item) === '') {
                return false;
            }
        }
        return true;
    }

    /** $v as JSON through Values::json(), so no number loses a digit to the host's serialize_precision. */
    private static function encode(mixed $v): string
    {
        return (string) Values::json($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }
}
