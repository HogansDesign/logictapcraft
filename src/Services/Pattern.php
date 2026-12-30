<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

use InvalidArgumentException;

/**
 * The `regex` operator's patterns: the syntax both ports share, and the matching. Both ports read a pattern with this
 * parser and match it with this matcher, never with the language's own, so they answer alike and no pattern can run away.
 * Mirrors public/js/engine/pattern.js.
 *
 * | Shared                                  | Refused (examples)                                   |
 * |-----------------------------------------|------------------------------------------------------|
 * | literal characters, `.`, `^`, `$`, `|`   | a lone `]`, `{` or `}` (write `\]`, `\{`, `\}`)       |
 * | `\d \D \w \W \s \S \b \B \n \r \t`      | any other escape (`\A`, `\z`, `\x41`, `\~`, `\1`)    |
 * | `\` before `^ $ \ . * + ? ( ) [ ] { } | /` | `(?<name>…)`, `(?<=…)`, `(?<!…)`, `(?i)`, `(?P…)`    |
 * | classes `[a-z]`, `[^…]`, with the escapes | `[]`, `[[:alpha:]]`, `[z-a]`; `\S \D \W` in a class |
 * | groups `(…)`, `(?:…)`, `(?=…)`, `(?!…)`  | a quantifier on nothing or on a lookahead, `a++`      |
 * | quantifiers `* + ? {n} {n,} {n,m}`, lazy `?` | `{,3}`, `{5,2}`, a count above 65535             |
 * | a group repeated with nothing variable inside | a repeated group with a variable quantifier inside: `(a+)+`, `(.*a){20}` |
 * | alternatives in a group not repeated, `(a|b)`; one of several characters repeated as a class, `[ab]+` | a repeated group with alternatives inside: `(a|aa)+`, `(a|b){2}` |
 * | at most 500 characters                  | a longer pattern                                     |
 *
 * Each means what it means to JavaScript, with its u flag: `\d`, `\w` and `\b` are ASCII, `.` leaves out the four line
 * ends, `\s` holds a no-break space and the line separators.
 *
 * **Why our own matcher.** The languages' matchers try one way through the text, and go back to try another when it fails.
 * Some patterns have more ways than could ever be tried, and no look at a pattern's shape finds them all. This one never
 * goes back. It asks each piece of the pattern once, last piece first: of all the places in the text, from which can you
 * start and end where the rest can carry on? Each answer is one pass over the text, whatever the counts, so a match costs
 * at most the pattern's pieces times the text's characters: LENGTH_MAX and VALUE_MAX at most.
 *
 * What is left of a repeated group, once those whose length can vary are refused, always has one length, which is what lets
 * a repeat be answered in one pass. A quantifier repeats when it is `*`, `+`, `{n,}` or a count above 1; it is variable
 * when it is `*`, `+`, `?`, `{n,}` or `{n,m}` with m above n.
 */
final class Pattern
{
    private const string SYNTAX = '^$\\.*+?()[]{}|/';
    private const int COUNT_MAX = 65535;
    /** The longest pattern, in characters: a pattern is typed by an author, never generated. */
    public const int LENGTH_MAX = 500;
    /** The longest value a pattern is matched against, in characters: past it the rule drops out. */
    public const int VALUE_MAX = 10000;

    /** The characters \s, \d, \w and (left out) . match, as code point ranges. */
    private const array SET_SPACES = [[9, 13], [32, 32], [0xA0, 0xA0], [0x1680, 0x1680], [0x2000, 0x200A], [0x2028, 0x2029], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000], [0xFEFF, 0xFEFF]];
    private const array SET_DIGITS = [[48, 57]];
    private const array SET_WORD = [[48, 57], [65, 90], [95, 95], [97, 122]];
    private const array SET_LINE_ENDS = [[10, 10], [13, 13], [0x2028, 0x2029]];

    /** The two refusals of a repeated group whose length can vary. */
    private const string ALTERNATIVES = 'a repeated group with alternatives inside, as in (a|aa)+ (for one of several characters, repeat a class: [ab]+)';
    private const string VARIABLE = 'a repeated group with a variable quantifier inside, as in (a+)+';

    /** What in the pattern is outside the shared syntax, or null when it is all inside. */
    public static function problem(string $pattern): ?string
    {
        return self::parse($pattern)[0];
    }

    /**
     * Whether the whole value matches the pattern.
     *
     * @throws InvalidArgumentException a pattern outside the shared syntax (problem() says so first), or a value that is not UTF-8
     */
    public static function matches(string $pattern, string $value): bool
    {
        [$problem, $ways] = self::parse($pattern);
        if ($problem !== null) {
            throw new InvalidArgumentException("Outside the shared regex syntax: $problem");
        }
        $text = self::characters($value) ?? throw new InvalidArgumentException('The value is not UTF-8');
        $text = array_map(self::codePoint(...), $text);
        $ends = array_fill(0, count($text) + 1, false);
        $ends[count($text)] = true;
        return self::startsOfAny($ways, $ends, $text)[0];
    }

    /**
     * The pattern read: [problem, its ways]. The ways are a list of alternatives, each a list of pieces:
     *   {is: 'set', neg, r, length}         one character, in the ranges r (or in none of them, neg)
     *   {is: 'at', what, length}            ^ $ b B: a place, no character
     *   {is: 'look', not, ways, length}     a lookahead
     *   {is: 'group', ways, length}
     *   {is: 'repeat', of, low, high, length}   high null: no bound
     * A length is how many characters the piece takes; it means something only where it cannot vary, inside a repeat.
     *
     * @return array{?string, list<list<array<string, mixed>>>}
     */
    private static function parse(string $pattern): array
    {
        $c = self::characters($pattern);
        if ($c === null) {
            return ['text that is not UTF-8', []];
        }
        $n = count($c);
        if ($n > self::LENGTH_MAX) {
            return ["a pattern of $n characters (at most " . self::LENGTH_MAX . ')', []];
        }
        // The groups open here, the whole pattern first: the piece each becomes, whether a variable quantifier or a | is
        // inside it, and its ways so far.
        $open = [['piece' => [], 'variable' => false, 'alternatives' => false, 'ways' => [[]]]];
        $quantifiable = false;   // whether a quantifier may follow the piece just read
        $closed = null;          // the group that piece is, when it is one
        for ($i = 0; $i < $n; $i++) {
            $ch = $c[$i];
            $top = array_key_last($open);
            $way = array_key_last($open[$top]['ways']);
            $piece = null;
            $group = null;
            switch ($ch) {
                case '\\':
                    $next = $c[++$i] ?? null;
                    if ($next === null) {
                        return ['a trailing backslash', []];
                    }
                    $piece = match (true) {
                        $next === 'b', $next === 'B' => ['is' => 'at', 'what' => $next, 'length' => 0],
                        $next === 's', $next === 'S' => self::set($next === 'S', self::SET_SPACES),
                        $next === 'd', $next === 'D' => self::set($next === 'D', self::SET_DIGITS),
                        $next === 'w', $next === 'W' => self::set($next === 'W', self::SET_WORD),
                        str_contains('nrt' . self::SYNTAX, $next) => self::character(self::escaped($next)),
                        default => null,
                    };
                    if ($piece === null) {
                        return ['the escape \\' . $next, []];
                    }
                    break;
                case '.':
                    $piece = self::set(true, self::SET_LINE_ENDS);
                    break;
                case '[':
                    [$problem, $i, $piece] = self::scanClass($c, $i);
                    if ($problem !== null) {
                        return [$problem, []];
                    }
                    break;
                case '(':
                    $opens = ['is' => 'group'];
                    if (($c[$i + 1] ?? null) === '?') {
                        $kind = $c[$i + 2] ?? '';
                        if (!in_array($kind, [':', '=', '!'], true)) {
                            return ['the group (?' . $kind, []];
                        }
                        if ($kind !== ':') {
                            $opens = ['is' => 'look', 'not' => $kind === '!'];
                        }
                        $i += 2;
                    }
                    $open[] = ['piece' => $opens, 'variable' => false, 'alternatives' => false, 'ways' => [[]]];
                    $quantifiable = false;
                    continue 2;
                case ')':
                    if ($top === 0) {
                        return ['an unmatched )', []];
                    }
                    $group = array_pop($open);
                    $piece = $group['piece'] + ['ways' => $group['ways'], 'length' => 0];
                    if ($piece['is'] === 'group') {
                        $piece['length'] = array_sum(array_column($group['ways'][0], 'length'));
                    }
                    $top--;
                    $way = array_key_last($open[$top]['ways']);
                    break;
                case '*':
                case '+':
                case '?':
                case '{':
                    [$low, $high] = ['*' => [0, null], '+' => [1, null], '?' => [0, 1]][$ch] ?? [0, 0];
                    if ($ch === '{') {
                        if (preg_match('/^\{(\d+)(,(\d*))?\}/', implode('', array_slice($c, $i, 24)), $m) !== 1) {
                            return ["a { that doesn't start a count {3}, {2,} or {2,5}", []];
                        }
                        $low = self::count($m[1]);
                        $high = !isset($m[2]) ? $low : ($m[3] === '' ? null : self::count($m[3]));
                        if (max($low, (int) $high) > self::COUNT_MAX) {
                            return ['the count ' . $m[0] . ' (at most ' . self::COUNT_MAX . ')', []];
                        }
                        if ($high !== null && $high < $low) {
                            return ['the count ' . $m[0], []];
                        }
                        $i += strlen($m[0]) - 1;
                    }
                    if (!$quantifiable) {
                        return ['a quantifier with nothing to repeat', []];
                    }
                    $repeats = $high === null || $high > 1;
                    if ($repeats && ($closed['variable'] ?? false)) {
                        return [self::VARIABLE, []];
                    }
                    if ($repeats && ($closed['alternatives'] ?? false)) {
                        return [self::ALTERNATIVES, []];
                    }
                    $of = array_pop($open[$top]['ways'][$way]);
                    $open[$top]['ways'][$way][] = ['is' => 'repeat', 'of' => $of, 'low' => $low, 'high' => $high, 'length' => $low * $of['length']];
                    if ($high !== $low) {
                        foreach ($open as $g => $_) {
                            $open[$g]['variable'] = true;
                        }
                    }
                    if (($c[$i + 1] ?? null) === '?') {
                        $i++;   // lazy: which way is tried first, and here every way is
                    }
                    $quantifiable = false;
                    continue 2;
                case ']':
                case '}':
                    return ['a lone ' . $ch, []];
                case '|':
                    foreach ($open as $g => $_) {
                        $open[$g]['alternatives'] = true;
                    }
                    $open[$top]['ways'][] = [];
                    $quantifiable = false;
                    continue 2;
                case '^':
                case '$':
                    $piece = ['is' => 'at', 'what' => $ch, 'length' => 0];
                    break;
                default:
                    $piece = self::character(self::codePoint($ch));
            }
            $open[$top]['ways'][$way][] = $piece;
            $quantifiable = $piece['is'] === 'set' || $piece['is'] === 'group';
            $closed = $group;
        }
        return count($open) > 1 ? ['an unclosed (', []] : [null, $open[0]['ways']];
    }

    /**
     * The places in the text from which one of the ways can start and end at a place in $ends. A list of places is a
     * flag for each, 0 before the first character to count($text) after the last.
     *
     * @param list<list<array<string, mixed>>> $ways
     * @param list<bool> $ends
     * @param list<int> $text
     * @return list<bool>
     */
    private static function startsOfAny(array $ways, array $ends, array $text): array
    {
        $any = null;
        foreach ($ways as $way) {
            $starts = $ends;
            for ($p = count($way) - 1; $p >= 0; $p--) {
                $starts = self::startsOf($way[$p], $starts, $text);
            }
            $any = $any === null ? $starts : array_map(static fn(bool $a, bool $b): bool => $a || $b, $any, $starts);
        }
        return $any ?? $ends;
    }

    /**
     * The places from which the piece can start and end at a place in $ends: one pass over the text.
     *
     * @param array<string, mixed> $piece
     * @param list<bool> $ends
     * @param list<int> $text
     * @return list<bool>
     */
    private static function startsOf(array $piece, array $ends, array $text): array
    {
        $starts = [];
        switch ($piece['is']) {
            case 'set':
                $holds = [];   // each character asked about once
                foreach ($text as $i => $cp) {
                    $starts[] = $ends[$i + 1] && ($holds[$cp] ??= self::holds($piece, $cp));
                }
                $starts[] = false;
                return $starts;
            case 'group':
                return self::startsOfAny($piece['ways'], $ends, $text);
            case 'look':
                $ahead = self::startsOfAny($piece['ways'], array_fill(0, count($ends), true), $text);
                foreach ($ends as $i => $to) {
                    $starts[] = $to && $ahead[$i] !== $piece['not'];
                }
                return $starts;
            case 'at':
                $n = count($text);
                $word = static fn(int $i): bool => isset($text[$i]) && self::holds(['neg' => false, 'r' => self::SET_WORD], $text[$i]);
                foreach ($ends as $i => $to) {
                    $starts[] = $to && match ($piece['what']) {
                        '^' => $i === 0,
                        '$' => $i === $n,
                        'b' => $word($i - 1) !== $word($i),
                        'B' => $word($i - 1) === $word($i),
                    };
                }
                return $starts;
            default:
                return self::startsOfRepeat($piece, $ends, $text);
        }
    }

    /**
     * @param array<string, mixed> $piece
     * @param list<bool> $ends
     * @param list<int> $text
     * @return list<bool>
     */
    private static function startsOfRepeat(array $piece, array $ends, array $text): array
    {
        ['of' => $of, 'low' => $low, 'high' => $high] = $piece;
        if ($high === 0) {
            return $ends;
        }
        if ($high === 1) {
            $once = self::startsOf($of, $ends, $text);
            return $low === 1 ? $once : array_map(static fn(bool $a, bool $b): bool => $a || $b, $ends, $once);
        }
        // What repeats has one length, so where it starts says where it ends, and steps of that length are all there is.
        $step = $of['length'];
        $starts = self::startsOf($of, array_fill(0, count($ends), true), $text);
        if ($step === 0) {
            return $low === 0 ? $ends : array_map(static fn(bool $a, bool $b): bool => $a && $b, $ends, $starts);
        }
        $most = $high ?? PHP_INT_MAX;
        $n = count($text);
        $fits = $nearest = $found = array_fill(0, $n + 1, 0);
        for ($i = $n; $i >= 0; $i--) {
            // How many repeats, one after another, start here; and how many steps from here to the nearest place in $ends, or null.
            $fits[$i] = $starts[$i] ? 1 + $fits[$i + $step] : 0;
            $further = $i + $step <= $n ? $nearest[$i + $step] : null;
            $nearest[$i] = $ends[$i] ? 0 : ($further === null ? null : 1 + $further);
            $steps = $fits[$i] < $low ? null : $nearest[$i + $low * $step];
            // The fewest repeats that end at a place in $ends: $low and those steps.
            $found[$i] = $steps !== null && $low + $steps <= $most && $low + $steps <= $fits[$i];
        }
        return $found;
    }

    /** @param array{neg: bool, r: list<array{int, int}>} $set */
    private static function holds(array $set, int $cp): bool
    {
        foreach ($set['r'] as [$low, $high]) {
            if ($low <= $cp && $cp <= $high) {
                return !$set['neg'];
            }
        }
        return $set['neg'];
    }

    /**
     * @param list<array{int, int}> $ranges
     * @return array{is: string, neg: bool, r: list<array{int, int}>, length: int}
     */
    private static function set(bool $neg, array $ranges): array
    {
        return ['is' => 'set', 'neg' => $neg, 'r' => $ranges, 'length' => 1];
    }

    /** @return array{is: string, neg: bool, r: list<array{int, int}>, length: int} */
    private static function character(int $cp): array
    {
        return self::set(false, [[$cp, $cp]]);
    }

    /**
     * One class, from the [ at $at.
     *
     * @param list<string> $c
     * @return array{?string, int, ?array<string, mixed>} [problem, the index of its ], the characters it matches]
     */
    private static function scanClass(array $c, int $at): array
    {
        $n = count($c);
        $i = $at + 1;
        $neg = false;
        $ranges = [];        // what the class lists, as code point ranges (negated by $neg)
        if (($c[$i] ?? null) === '^') {
            $neg = true;
            $i++;
        }
        if (($c[$i] ?? null) === ']') {
            return ['an empty class []', $i, null];
        }
        $prev = null;       // the code point of the last single character, for a range
        $afterEscape = false; // the last element was a class escape (\d, \w, \s …)
        for (; $i < $n; $i++) {
            $ch = $c[$i];
            if ($ch === ']') {
                return [null, $i, self::set($neg, $ranges)];
            }
            if ($ch === '[') {
                return ['a [ inside a class', $i, null];
            }
            $single = null;
            if ($ch === '-' && $afterEscape && ($c[$i + 1] ?? ']') !== ']') {
                return ['a range that starts at a class escape', $i, null];
            }
            $afterEscape = false;
            if ($ch === '\\') {
                $next = $c[$i + 1] ?? null;
                if ($next === null) {
                    return ['a trailing backslash', $i, null];
                }
                $i++;
                if ($next === 's' || $next === 'd' || $next === 'w') {
                    $afterEscape = true;
                    array_push($ranges, ...['s' => self::SET_SPACES, 'd' => self::SET_DIGITS, 'w' => self::SET_WORD][$next]);
                } elseif ($next === 'S' || $next === 'D' || $next === 'W') {
                    return ['\\' . $next . ' inside a class', $i, null];
                } elseif (str_contains('nrt-' . self::SYNTAX, $next)) {
                    $single = self::escaped($next);
                } else {
                    return ['the escape \\' . $next . ' inside a class', $i, null];
                }
            } elseif ($ch === '-' && $prev !== null && ($c[$i + 1] ?? ']') !== ']') {
                [$problem, $high, $i] = self::rangeEnd($c, $i + 1);
                if ($problem !== null) {
                    return [$problem, $i, null];
                }
                if ($high < $prev) {
                    return ['a range that runs backwards', $i, null];
                }
                // The range's low end was listed as a single character: it becomes the range.
                array_pop($ranges);
                $ranges[] = [$prev, $high];
                $prev = null;
                continue;
            } else {
                $single = self::codePoint($ch);
            }
            if ($single !== null) {
                $ranges[] = [$single, $single];
            }
            $prev = $single;
        }
        return ['an unclosed [', $i, null];
    }

    /**
     * The upper end of a range, at $i.
     *
     * @param list<string> $c
     * @return array{?string, int, int} [problem, its code point, its last index]
     */
    private static function rangeEnd(array $c, int $i): array
    {
        $ch = $c[$i];
        if ($ch === '[') {
            return ['a [ inside a class', 0, $i];
        }
        if ($ch !== '\\') {
            return [null, self::codePoint($ch), $i];
        }
        $next = $c[$i + 1] ?? null;
        if ($next === null) {
            return ['a trailing backslash', 0, $i];
        }
        return str_contains('nrt-' . self::SYNTAX, $next)
            ? [null, self::escaped($next), $i + 1]
            : ['a range that ends in a class escape', 0, $i + 1];
    }

    /** The code point of a character written with a backslash: \n, \r, \t, or the character itself. */
    private static function escaped(string $ch): int
    {
        return ['n' => 10, 'r' => 13, 't' => 9][$ch] ?? self::codePoint($ch);
    }

    /** A count's digits as a number, any count above the limit read as one past it, so one too long for an int is still over. */
    private static function count(string $digits): int
    {
        $digits = ltrim($digits, '0');
        return strlen($digits) > 5 ? self::COUNT_MAX + 1 : (int) $digits;
    }

    /** @return list<string>|null the text's characters, or null when it is not UTF-8 */
    private static function characters(string $text): ?array
    {
        $c = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return $c === false ? null : $c;
    }

    /** One UTF-8 character's code point. */
    private static function codePoint(string $ch): int
    {
        $b = array_values(unpack('C*', $ch) ?: []);
        return match (count($b)) {
            1 => $b[0],
            2 => (($b[0] & 0x1F) << 6) | ($b[1] & 0x3F),
            3 => (($b[0] & 0x0F) << 12) | (($b[1] & 0x3F) << 6) | ($b[2] & 0x3F),
            default => (($b[0] & 0x07) << 18) | (($b[1] & 0x3F) << 12) | (($b[2] & 0x3F) << 6) | ($b[3] & 0x3F),
        };
    }
}
