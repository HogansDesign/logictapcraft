<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\Services;

/**
 * The regex syntax both ports share. A `regex` pattern is matched by PCRE here and by JavaScript's
 * engine (with its u flag) in the browser; the two read the same pattern alike only inside this
 * syntax, so a pattern outside it is refused when its rule is read (the problem names what is
 * outside), in both ports, with the same words. Mirrors public/js/engine/pattern.js.
 *
 * | Shared                                  | Refused (examples)                                   |
 * |-----------------------------------------|------------------------------------------------------|
 * | literal characters, `.`, `^`, `$`, `|`   | a lone `]`, `{` or `}` (write `\]`, `\{`, `\}`)       |
 * | `\d \D \w \W \s \S \b \B \n \r \t`      | any other escape (`\A`, `\z`, `\x41`, `\~`, `\1`)    |
 * | `\` before `^ $ \ . * + ? ( ) [ ] { } | /` | `(?<name>…)`, `(?<=…)`, `(?<!…)`, `(?i)`, `(?P…)`    |
 * | classes `[a-z]`, `[^…]`, with the escapes | `[]`, `[[:alpha:]]`, `[z-a]`; `\S \D \W` in a class |
 * | groups `(…)`, `(?:…)`, `(?=…)`, `(?!…)`  | a quantifier on nothing or on a lookahead, `a++`      |
 * | quantifiers `* + ? {n} {n,} {n,m}`, lazy `?` | `{,3}`, `{5,2}`, a count above 65535 (PCRE's limit) |
 * | a group repeated with nothing variable inside | a repeated group with a variable quantifier inside: `(a+)+`, `(.*a){20}` |
 * | alternatives in a group not repeated, `(a|b)`; one of several characters repeated as a class, `[ab]+` | a repeated group with alternatives inside: `(a|aa)+`, `(a|b){2}` |
 * | unbounded repeats kept apart (`\s*\d+`, `\d+-\d+`, `[^@]*@.*`) | two that can match the same text, nothing keeping them apart: `.*.*`, `[a-z]+\w*`, `.*@.*`, `.*a?.*`, `(ab)*(ab)*` |
 * | at most 500 characters                  | a longer pattern                                     |
 *
 * A quantifier repeats when it is `*`, `+`, `{n,}` or a count above 1 (`{2}`, `{1,5}`); it is variable
 * when it is `*`, `+`, `?`, `{n,}` or `{n,m}` with m above n. A repeated group with a variable
 * quantifier inside can take a matcher exponentially long, so it is refused, and so is one with
 * alternatives inside, which may overlap (`(a|aa)+`). So are two unbounded repeats (`*`, `+`, `{n,}`),
 * each of a single character (a literal, an escape, `.`, a class) or of a group (as every character the
 * group can match), that can match the same character, when both can also match everything between them:
 * each takes a share of the text, and a failing match tries every share. Something between them that
 * either cannot match keeps them apart (`[^@]+\.[a-z]+`); what can be left out between them (`a?`, `(x)*`)
 * keeps nothing apart. The check sees through groups and lookaheads: `(.*)(.*)` and `\d*(?:x|\d+)` are
 * refused too. The rule is the strictest both ports keep alike: it refuses some patterns that would run
 * fast, so that both reach the same verdict on the rest. A value is matched only up to VALUE_MAX characters.
 *
 * pcre() writes a shared pattern for PCRE so it means what it means in JavaScript: `.` leaves out
 * the four line ends JavaScript's does, `\s` / `\S` cover JavaScript's whitespace, `\d`, `\w` and
 * `\b` stay ASCII (PHP's u modifier would make them Unicode; JavaScript's never are), and a class that opens
 * with `.`, `:` or `=` (`[.,.]`) stays its characters, never PCRE's POSIX class.
 */
final class Pattern
{
    private const string SYNTAX = '^$\\.*+?()[]{}|/';
    private const int COUNT_MAX = 65535;
    /** The longest pattern, in characters: a pattern is typed by an author, never generated. */
    public const int LENGTH_MAX = 500;
    private const string SPACES = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
    private const string DOT = '[^\n\r\x{2028}\x{2029}]';
    private const string WORD = 'A-Za-z0-9_';

    /** The characters \s, \d, \w and . match (as code point ranges), for the side-by-side check. */
    private const array SET_SPACES = [[9, 13], [32, 32], [0xA0, 0xA0], [0x1680, 0x1680], [0x2000, 0x200A], [0x2028, 0x2029], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000], [0xFEFF, 0xFEFF]];
    private const array SET_DIGITS = [[48, 57]];
    private const array SET_WORD = [[48, 57], [65, 90], [95, 95], [97, 122]];
    private const array SET_LINE_ENDS = [[10, 10], [13, 13], [0x2028, 0x2029]];

    /** The refusal of alternatives in a repeated group, which may overlap and take a matcher exponentially long. */
    private const string ALTERNATIVES = 'a repeated group with alternatives inside, as in (a|aa)+ (for one of several characters, repeat a class: [ab]+)';
    /** The longest value a pattern is matched against, in characters: past it the rule drops out, never hangs. */
    public const int VALUE_MAX = 10000;
    /** The side-by-side refusal. */
    private const string SIDE_BY_SIDE = 'two unbounded repeats that can match the same text, nothing between them keeping them apart, as in .*.* or .*@.* (leave the character out of the first: [^@]*@.*)';
    /** \d \D \w \W \b \B, ASCII as in JavaScript. */
    private const array ASCII = [
        'd' => '[0-9]', 'D' => '[^0-9]', 'w' => '[A-Za-z0-9_]', 'W' => '[^A-Za-z0-9_]',
        'b' => '(?:(?<=[A-Za-z0-9_])(?![A-Za-z0-9_])|(?<![A-Za-z0-9_])(?=[A-Za-z0-9_]))',
        'B' => '(?:(?<=[A-Za-z0-9_])(?=[A-Za-z0-9_])|(?<![A-Za-z0-9_])(?![A-Za-z0-9_]))',
    ];

    /** What in the pattern is outside the shared syntax, or null when it is all inside. */
    public static function problem(string $pattern): ?string
    {
        return self::scan($pattern)[0];
    }

    /** The shared pattern written for PCRE, unanchored and undelimited (its ~ escaped for a ~ delimiter). */
    public static function pcre(string $pattern): string
    {
        [$problem, $pcre] = self::scan($pattern);
        if ($problem !== null) {
            throw new \InvalidArgumentException("Outside the shared regex syntax: $problem");
        }
        return $pcre;
    }

    /** @return array{?string, string} [problem, the pattern for PCRE] */
    private static function scan(string $pattern): array
    {
        $c = preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY);
        if ($c === false) {
            return ['text that is not UTF-8', ''];
        }
        $n = count($c);
        if ($n > self::LENGTH_MAX) {
            return ["a pattern of $n characters (at most " . self::LENGTH_MAX . ')', ''];
        }
        $out = '';
        // A stack of open groups: [lookahead, variable: a variable quantifier is inside, alternatives: a |
        // is inside, entry: the runs just before the group, ends: the runs that end its alternatives so far,
        // chars: every character it can match so far, or null].
        $groups = [];
        $atom = false;     // whether a quantifier may follow
        $closed = null;    // the group the atom is, when it is one just closed
        $set = null;       // the characters the atom matches, when it is a single character
        // The unbounded single-character runs still open: each {set, between}, its characters and the sets of what
        // has been read since it that it can match (everything since, or it would be closed). A run that can be
        // left out keeps those before it open.
        $run = [];         // the runs open after the last element
        $before = [];      // the same, before the element being read
        for ($i = 0; $i < $n; $i++, $closed = $justClosed) {
            $ch = $c[$i];
            $justClosed = null;
            if (!in_array($ch, ['*', '+', '?', '{'], true)) {
                // A new element: the one before it is now the one before.
                [$before, $run, $set] = [$run, [], null];
            }
            switch ($ch) {
                case '\\':
                    $next = $c[$i + 1] ?? null;
                    if ($next === null) {
                        return ['a trailing backslash', ''];
                    }
                    $i++;
                    if ($next === 's' || $next === 'S') {
                        $out .= ($next === 's' ? '[' : '[^') . self::SPACES . ']';
                        $atom = true;
                        $set = ['neg' => $next === 'S', 'r' => self::SET_SPACES];
                        $run = self::read($before, $set, $groups);
                    } elseif ($next === 'b' || $next === 'B') {
                        $out .= self::ASCII[$next];
                        $atom = false;
                        $run = $before;  // it matches no character
                    } elseif (str_contains('dDwW', $next)) {
                        $out .= self::ASCII[$next];
                        $atom = true;
                        $set = ['neg' => $next === 'D' || $next === 'W', 'r' => strtolower($next) === 'd' ? self::SET_DIGITS : self::SET_WORD];
                        $run = self::read($before, $set, $groups);
                    } elseif (str_contains('nrt', $next) || str_contains(self::SYNTAX, $next)) {
                        $out .= '\\' . $next;
                        $atom = true;
                        $cp = ['n' => 10, 'r' => 13, 't' => 9][$next] ?? self::codePoint($next);
                        $set = ['neg' => false, 'r' => [[$cp, $cp]]];
                        $run = self::read($before, $set, $groups);
                    } else {
                        return ['the escape \\' . $next, ''];
                    }
                    break;
                case '.':
                    $out .= self::DOT;
                    $atom = true;
                    $set = ['neg' => true, 'r' => self::SET_LINE_ENDS];
                    $run = self::read($before, $set, $groups);
                    break;
                case '[':
                    [$problem, $class, $i, $set] = self::scanClass($c, $i);
                    if ($problem !== null) {
                        return [$problem, ''];
                    }
                    $out .= $class;
                    $atom = true;
                    $run = self::read($before, $set, $groups);
                    break;
                case '(':
                    if (($c[$i + 1] ?? null) === '?') {
                        $kind = $c[$i + 2] ?? '';
                        if (!in_array($kind, [':', '=', '!'], true)) {
                            return ['the group (?' . $kind, ''];
                        }
                        $groups[] = ['lookahead' => $kind !== ':', 'variable' => false, 'alternatives' => false, 'entry' => $before, 'ends' => [], 'chars' => null];
                        $out .= '(?' . $kind;
                        $i += 2;
                    } else {
                        $groups[] = ['lookahead' => false, 'variable' => false, 'alternatives' => false, 'entry' => $before, 'ends' => [], 'chars' => null];
                        $out .= '(';
                    }
                    // A group's first element follows what came before the group; a lookahead's reads ahead.
                    if (!$groups[array_key_last($groups)]['lookahead']) {
                        $run = $before;
                    }
                    $atom = false;
                    break;
                case ')':
                    if ($groups === []) {
                        return ['an unmatched )', ''];
                    }
                    $out .= ')';
                    $group = array_pop($groups);
                    $atom = !$group['lookahead'];
                    $justClosed = $group;
                    // What follows a group follows each of its alternatives; a lookahead consumes nothing.
                    $run = $group['lookahead'] ? $group['entry'] : self::unique([...$group['ends'], ...$before]);
                    break;
                case '*':
                case '+':
                case '?':
                case '{':
                    $repeats = $ch !== '?';
                    $variable = true;
                    $least = $ch === '+' ? 1 : 0;
                    if ($ch === '{') {
                        if (preg_match('/^\{(\d+)(,(\d*))?\}/', implode('', array_slice($c, $i, 24)), $m) !== 1) {
                            return ["a { that doesn't start a count {3}, {2,} or {2,5}", ''];
                        }
                        // Read as digits, so a count too long for an int is still over the limit.
                        $low = self::count($m[1]);
                        $high = !isset($m[2]) ? $low : ($m[3] === '' ? null : self::count($m[3]));
                        if ($low > self::COUNT_MAX || ($high !== null && $high > self::COUNT_MAX)) {
                            return ['the count ' . $m[0] . ' (at most ' . self::COUNT_MAX . ')', ''];
                        }
                        if ($high !== null && $high < $low) {
                            return ['the count ' . $m[0], ''];
                        }
                        $least = $low;
                        $repeats = $high === null || $high > 1;
                        $variable = $high === null || $high > $low;
                        $quantifier = $m[0];
                        $i += strlen($m[0]) - 1;
                    } else {
                        $quantifier = $ch;
                    }
                    if (!$atom) {
                        return ['a quantifier with nothing to repeat', ''];
                    }
                    if ($repeats && $closed !== null && $closed['variable']) {
                        return ['a repeated group with a variable quantifier inside, as in (a+)+', ''];
                    }
                    if ($repeats && $closed !== null && $closed['alternatives']) {
                        return [self::ALTERNATIVES, ''];
                    }
                    $unbounded = $ch === '*' || $ch === '+' || ($ch === '{' && $high === null);
                    // The repeat: a single character, or a group as every character it can match; the runs open before it.
                    $repeat = $closed === null ? $set : $closed['chars'];
                    $open = $closed === null ? $before : $closed['entry'];
                    if ($unbounded && $repeat !== null) {
                        foreach ($open as $r) {
                            if (self::overlap($r['set'], $repeat) && array_all($r['between'], static fn(array $b): bool => self::covers($repeat, $b))) {
                                return [self::SIDE_BY_SIDE, ''];
                            }
                        }
                    }
                    // Left out, the element closes no run; repeated without bound, it opens one. A quantifier on a
                    // group keeps the runs the group ends with, and those before it when it can be left out.
                    if ($closed === null) {
                        if ($least === 0) {
                            $run = $before;
                        }
                        if ($unbounded && $set !== null) {
                            $run = self::unique([...$run, ['set' => $set, 'between' => []]]);
                        }
                    } else {
                        if ($unbounded && $repeat !== null) {
                            $run = self::unique([...$run, ['set' => $repeat, 'between' => []]]);
                        }
                        if ($least === 0) {
                            $run = self::unique([...$run, ...$closed['entry']]);
                        }
                    }
                    if ($variable) {
                        foreach ($groups as $g => $_) {
                            $groups[$g]['variable'] = true;
                        }
                    }
                    if (($c[$i + 1] ?? null) === '?') {
                        $quantifier .= '?';
                        $i++;
                    }
                    $out .= $quantifier;
                    $atom = false;
                    break;
                case ']':
                case '}':
                    return ['a lone ' . $ch, ''];
                case '|':
                    $out .= $ch;
                    $atom = false;
                    // Every group open here holds alternatives: repeated, any of them may overlap.
                    foreach ($groups as $g => $_) {
                        $groups[$g]['alternatives'] = true;
                    }
                    // The next alternative starts where its group did.
                    $top = array_key_last($groups);
                    if ($top !== null && !$groups[$top]['lookahead']) {
                        array_push($groups[$top]['ends'], ...$before);
                        $run = $groups[$top]['entry'];
                    }
                    break;
                case '^':
                case '$':
                    $out .= $ch;
                    $atom = false;
                    $run = $before;  // it matches no character
                    break;
                default:
                    $out .= $ch === '~' ? '\\~' : $ch;
                    $atom = true;
                    $cp = self::codePoint($ch);
                    $set = ['neg' => false, 'r' => [[$cp, $cp]]];
                    $run = self::read($before, $set, $groups);
            }
        }
        if ($groups !== []) {
            return ['an unclosed (', ''];
        }
        return [null, $out];
    }

    /**
     * Whether two character sets share a character. A set is {neg, r}: the code point ranges r, or every
     * character but them when neg.
     *
     * @param array{neg: bool, r: list<array{int, int}>} $a
     * @param array{neg: bool, r: list<array{int, int}>} $b
     */
    private static function overlap(array $a, array $b): bool
    {
        if ($a['neg'] && $b['neg']) {
            return true;
        }
        if (!$a['neg'] && !$b['neg']) {
            foreach ($a['r'] as [$lo, $hi]) {
                foreach ($b['r'] as [$lo2, $hi2]) {
                    if ($lo <= $hi2 && $lo2 <= $hi) {
                        return true;
                    }
                }
            }
            return false;
        }
        // One leaves out its ranges: they share a character when the other lists one outside them.
        [$out, $in] = $a['neg'] ? [$a['r'], $b['r']] : [$b['r'], $a['r']];
        usort($out, static fn(array $x, array $y): int => $x[0] <=> $y[0]);
        foreach ($in as [$lo, $hi]) {
            $at = $lo;
            foreach ($out as [$olo, $ohi]) {
                if ($olo <= $at && $at <= $ohi) {
                    $at = $ohi + 1;
                }
            }
            if ($at <= $hi) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether every character of the ranges inside is in the ranges outside.
     *
     * @param list<array{int, int}> $inside
     * @param list<array{int, int}> $outside
     */
    private static function within(array $inside, array $outside): bool
    {
        usort($outside, static fn(array $x, array $y): int => $x[0] <=> $y[0]);
        foreach ($inside as [$lo, $hi]) {
            $at = $lo;
            foreach ($outside as [$olo, $ohi]) {
                if ($olo <= $at && $at <= $ohi) {
                    $at = $ohi + 1;
                }
            }
            if ($at <= $hi) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether set $a matches every character set $b matches.
     *
     * @param array{neg: bool, r: list<array{int, int}>} $a
     * @param array{neg: bool, r: list<array{int, int}>} $b
     */
    private static function covers(array $a, array $b): bool
    {
        if (!$a['neg'] && $b['neg']) {
            return false;
        }
        if ($a['neg'] && !$b['neg']) {
            return !self::overlap(['neg' => false, 'r' => $a['r']], $b);
        }
        // Both list theirs ($b's inside $a's), or both leave theirs out ($a's inside $b's).
        return $a['neg'] ? self::within($a['r'], $b['r']) : self::within($b['r'], $a['r']);
    }

    /**
     * A single character of $set read: the runs still open after it, and every open group can match it.
     *
     * @param list<array{set: array, between: list<array>}> $before
     * @param array{neg: bool, r: list<array{int, int}>} $set
     * @param list<array<string, mixed>> $groups
     * @return list<array{set: array, between: list<array>}>
     */
    private static function read(array $before, array $set, array &$groups): array
    {
        foreach ($groups as $g => $group) {
            $groups[$g]['chars'] = $group['chars'] === null ? $set : self::union($group['chars'], $set);
        }
        return self::passOver($before, $set);
    }

    /**
     * The code point ranges in both $a and $b.
     *
     * @param list<array{int, int}> $a
     * @param list<array{int, int}> $b
     * @return list<array{int, int}>
     */
    private static function intersect(array $a, array $b): array
    {
        $both = [];
        foreach ($a as [$lo, $hi]) {
            foreach ($b as [$lo2, $hi2]) {
                if (max($lo, $lo2) <= min($hi, $hi2)) {
                    $both[] = [max($lo, $lo2), min($hi, $hi2)];
                }
            }
        }
        return $both;
    }

    /**
     * The code point ranges in $a and not in $b.
     *
     * @param list<array{int, int}> $a
     * @param list<array{int, int}> $b
     * @return list<array{int, int}>
     */
    private static function subtract(array $a, array $b): array
    {
        $left = $a;
        foreach ($b as [$blo, $bhi]) {
            $next = [];
            foreach ($left as [$lo, $hi]) {
                foreach ([[$lo, min($hi, $blo - 1)], [max($lo, $bhi + 1), $hi]] as [$l, $h]) {
                    if ($l <= $h) {
                        $next[] = [$l, $h];
                    }
                }
            }
            $left = $next;
        }
        return $left;
    }

    /**
     * The characters set $a or set $b matches.
     *
     * @param array{neg: bool, r: list<array{int, int}>} $a
     * @param array{neg: bool, r: list<array{int, int}>} $b
     * @return array{neg: bool, r: list<array{int, int}>}
     */
    private static function union(array $a, array $b): array
    {
        if (!$a['neg'] && !$b['neg']) {
            return ['neg' => false, 'r' => [...$a['r'], ...$b['r']]];
        }
        if ($a['neg'] && $b['neg']) {
            return ['neg' => true, 'r' => self::intersect($a['r'], $b['r'])];
        }
        return $a['neg'] ? ['neg' => true, 'r' => self::subtract($a['r'], $b['r'])] : ['neg' => true, 'r' => self::subtract($b['r'], $a['r'])];
    }

    /**
     * Each item once, items alike by their JSON.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private static function unique(array $items): array
    {
        $kept = [];
        foreach ($items as $item) {
            $kept[json_encode($item, JSON_THROW_ON_ERROR)] = $item;
        }
        return array_values($kept);
    }

    /**
     * The unbounded runs still open after a single character of $set: each that can match it, the character
     * added to what lies between it and the next.
     *
     * @param list<array{set: array, between: list<array>}> $runs
     * @param array{neg: bool, r: list<array{int, int}>} $set
     * @return list<array{set: array, between: list<array>}>
     */
    private static function passOver(array $runs, array $set): array
    {
        $open = [];
        foreach ($runs as $r) {
            if (self::covers($r['set'], $set)) {
                $open[] = ['set' => $r['set'], 'between' => self::unique([...$r['between'], $set])];
            }
        }
        return self::unique($open);
    }

    /**
     * One class, from the [ at $at.
     *
     * @param list<string> $c
     * @return array{?string, string, int} [problem, the class for PCRE, the index of its ]]
     */
    private static function scanClass(array $c, int $at): array
    {
        $n = count($c);
        $i = $at + 1;
        $out = '[';
        $neg = false;
        $ranges = [];        // what the class lists, as code point ranges (negated by $neg)
        if (($c[$i] ?? null) === '^') {
            $out .= '^';
            $neg = true;
            $i++;
        }
        if (($c[$i] ?? null) === ']') {
            return ['an empty class []', '', $i, null];
        }
        $prev = null;       // the code point of the last single character, for a range
        $afterEscape = false; // the last element was a class escape (\d, \w, \s …)
        for (; $i < $n; $i++) {
            $ch = $c[$i];
            if ($ch === ']') {
                return [null, $out . ']', $i, ['neg' => $neg, 'r' => $ranges]];
            }
            if ($ch === '[') {
                return ['a [ inside a class', '', $i, null];
            }
            $single = null;
            if ($ch === '-' && $afterEscape && ($c[$i + 1] ?? ']') !== ']') {
                return ['a range that starts at a class escape', '', $i, null];
            }
            $afterEscape = false;
            if ($ch === '\\') {
                $next = $c[$i + 1] ?? null;
                if ($next === null) {
                    return ['a trailing backslash', '', $i, null];
                }
                $i++;
                if ($next === 's') {
                    $out .= self::SPACES;
                    $afterEscape = true;
                    array_push($ranges, ...self::SET_SPACES);
                } elseif ($next === 'S' || $next === 'D' || $next === 'W') {
                    return ['\\' . $next . ' inside a class', '', $i, null];
                } elseif ($next === 'd' || $next === 'w') {
                    $out .= $next === 'd' ? '0-9' : self::WORD;
                    $afterEscape = true;
                    array_push($ranges, ...($next === 'd' ? self::SET_DIGITS : self::SET_WORD));
                } elseif ($next === 'n' || $next === 'r' || $next === 't') {
                    $out .= '\\' . $next;
                    $single = ['n' => 10, 'r' => 13, 't' => 9][$next];
                } elseif (str_contains(self::SYNTAX, $next) || $next === '-') {
                    $out .= '\\' . $next;
                    $single = self::codePoint($next);
                } else {
                    return ['the escape \\' . $next . ' inside a class', '', $i, null];
                }
            } elseif ($ch === '-' && $prev !== null && ($c[$i + 1] ?? ']') !== ']') {
                [$problem, $high, $i, $written] = self::rangeEnd($c, $i + 1);
                if ($problem !== null) {
                    return [$problem, '', $i, null];
                }
                if ($high < $prev) {
                    return ['a range that runs backwards', '', $i, null];
                }
                $out .= '-' . $written;
                // The range's low end was listed as a single character: it becomes the range.
                array_pop($ranges);
                $ranges[] = [$prev, $high];
                $prev = null;
                continue;
            } else {
                // PCRE takes a [ right before . : or = for the start of a POSIX class ([:alpha:]): the character is escaped there.
                $out .= $ch === '~' || ($out === '[' && str_contains('.:=', $ch)) ? '\\' . $ch : $ch;
                $single = self::codePoint($ch);
            }
            if ($single !== null) {
                $ranges[] = [$single, $single];
            }
            $prev = $single;
        }
        return ['an unclosed [', '', $i, null];
    }

    /**
     * The upper end of a range, at $i.
     *
     * @param list<string> $c
     * @return array{?string, int, int, string} [problem, its code point, its last index, as written for PCRE]
     */
    private static function rangeEnd(array $c, int $i): array
    {
        $ch = $c[$i];
        if ($ch === '[') {
            return ['a [ inside a class', 0, $i, ''];
        }
        if ($ch !== '\\') {
            return [null, self::codePoint($ch), $i, $ch === '~' ? '\\~' : $ch];
        }
        $next = $c[$i + 1] ?? null;
        if ($next === null) {
            return ['a trailing backslash', 0, $i, ''];
        }
        if ($next === 'n' || $next === 'r' || $next === 't') {
            return [null, ['n' => 10, 'r' => 13, 't' => 9][$next], $i + 1, '\\' . $next];
        }
        if (str_contains(self::SYNTAX, $next) || $next === '-') {
            return [null, self::codePoint($next), $i + 1, '\\' . $next];
        }
        return ['a range that ends in a class escape', 0, $i + 1, ''];
    }

    /** A count's digits as a number, any count above the limit read as one past it. */
    private static function count(string $digits): int
    {
        $digits = ltrim($digits, '0');
        return strlen($digits) > 5 ? self::COUNT_MAX + 1 : (int) $digits;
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
