// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The regex syntax both ports share. A `regex` pattern is matched by JavaScript's engine (with its u
 * flag) here and by PCRE on the server; the two read the same pattern alike only inside this syntax,
 * so a pattern outside it is refused when its rule is read, in both ports, with the same words.
 * Mirrors the PHP port's Services/Pattern (which also rewrites `.` and `\s` for PCRE).
 *
 * Shared: literal characters, `.`, `^`, `$`, `|`; the escapes `\d \D \w \W \s \S \b \B \n \r \t` and
 * `\` before `^ $ \ . * + ? ( ) [ ] { } | /`; classes `[a-z]`, `[^…]`; groups `(…)`, `(?:…)`, `(?=…)`,
 * `(?!…)`; quantifiers `* + ? {n} {n,} {n,m}`, each optionally lazy, a count at most 65535 (PCRE's
 * limit). `\S`, `\D` and `\W` are refused inside a class. `\d`, `\w` and `\b` are ASCII, as they are here.
 *
 * A repeated group with a variable quantifier inside, such as `(a+)+`, is refused: it can take a
 * matcher exponentially long. So is one with alternatives inside, which may overlap, such as `(a|aa)+`
 * or `(a|b){2}`: repeat a class for one of several characters, `[ab]+`. A quantifier repeats when it is `*`, `+`, `{n,}` or a count above 1
 * (`{2}`, `{1,5}`); it is variable when it is `*`, `+`, `?`, `{n,}` or `{n,m}` with m above n.
 * So are two unbounded repeats (`*`, `+`, `{n,}`), each of a single character (a literal, an escape, `.`, a
 * class) or of a group (as every character the group can match), that can match the same character, when
 * both can also match everything between them, as in `.*.*`, `\d*\d+`, `.*@.*`, `.*a?.*` or `(ab)*(ab)*`:
 * each takes a share of the text, and a failing match tries every share. Something between them that
 * either cannot match keeps them apart: `\s*\d+`, `\d+-\d+`, `[^@]*@.*`, `[^@]+\.[a-z]+`. What can be left
 * out between them (`a?`, `(x)*`) keeps nothing apart. The check sees through groups and lookaheads:
 * `(.*)(.*)` and `\d*(?:x|\d+)` are refused too. The rule is the strictest both ports keep alike: it
 * refuses some patterns that would run fast, so that both reach the same verdict on the rest. A value is
 * matched only up to PATTERN_VALUE_MAX characters. A pattern is at most 500 characters.
 */
const SYNTAX = '^$\\.*+?()[]{}|/';
const COUNT_MAX = 65535;

/** The characters \s, \d, \w and . match (as code point ranges), for the side-by-side check. Pattern's SET_*. */
const SET_SPACES = [[9, 13], [32, 32], [0xA0, 0xA0], [0x1680, 0x1680], [0x2000, 0x200A], [0x2028, 0x2029], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000], [0xFEFF, 0xFEFF]];
const SET_DIGITS = [[48, 57]];
const SET_WORD = [[48, 57], [65, 90], [95, 95], [97, 122]];
const SET_LINE_ENDS = [[10, 10], [13, 13], [0x2028, 0x2029]];
/** The refusal of alternatives in a repeated group, which may overlap and take a matcher exponentially long. Pattern::ALTERNATIVES. */
const ALTERNATIVES = 'a repeated group with alternatives inside, as in (a|aa)+ (for one of several characters, repeat a class: [ab]+)';
/** The longest value a pattern is matched against, in characters: past it the rule drops out, never hangs. Pattern::VALUE_MAX. */
export const PATTERN_VALUE_MAX = 10000;
const SIDE_BY_SIDE = 'two unbounded repeats that can match the same text, nothing between them keeping them apart, as in .*.* or .*@.* (leave the character out of the first: [^@]*@.*)';

/** Whether two character sets share a character: { neg, r }, the ranges r, or every character but them when neg. */
function overlap(a, b) {
    if (a.neg && b.neg) return true;
    if (!a.neg && !b.neg) return a.r.some(([lo, hi]) => b.r.some(([lo2, hi2]) => lo <= hi2 && lo2 <= hi));
    // One leaves out its ranges: they share a character when the other lists one outside them.
    const [out, inside] = a.neg ? [a.r, b.r] : [b.r, a.r];
    const sorted = [...out].sort((x, y) => x[0] - y[0]);
    return inside.some(([lo, hi]) => {
        let at = lo;
        for (const [olo, ohi] of sorted) if (olo <= at && at <= ohi) at = ohi + 1;
        return at <= hi;
    });
}
/** Whether every character of the ranges inside is in the ranges outside. */
function within(inside, outside) {
    const sorted = [...outside].sort((x, y) => x[0] - y[0]);
    return inside.every(([lo, hi]) => {
        let at = lo;
        for (const [olo, ohi] of sorted) if (olo <= at && at <= ohi) at = ohi + 1;
        return at > hi;
    });
}

/** Whether set a matches every character set b matches. Pattern::covers(). */
function covers(a, b) {
    if (!a.neg && b.neg) return false;
    if (a.neg && !b.neg) return !overlap({ neg: false, r: a.r }, b);
    // Both list theirs (b's inside a's), or both leave theirs out (a's inside b's).
    return a.neg ? within(a.r, b.r) : within(b.r, a.r);
}

/** The code point ranges in both a and b. */
function intersect(a, b) {
    const both = [];
    for (const [lo, hi] of a) {
        for (const [lo2, hi2] of b) if (Math.max(lo, lo2) <= Math.min(hi, hi2)) both.push([Math.max(lo, lo2), Math.min(hi, hi2)]);
    }
    return both;
}

/** The code point ranges in a and not in b. */
function subtract(a, b) {
    let left = a;
    for (const [blo, bhi] of b) {
        left = left.flatMap(([lo, hi]) => [[lo, Math.min(hi, blo - 1)], [Math.max(lo, bhi + 1), hi]].filter(([l, h]) => l <= h));
    }
    return left;
}

/** The characters set a or set b matches. Pattern::union(). */
function union(a, b) {
    if (!a.neg && !b.neg) return { neg: false, r: [...a.r, ...b.r] };
    if (a.neg && b.neg) return { neg: true, r: intersect(a.r, b.r) };
    return a.neg ? { neg: true, r: subtract(a.r, b.r) } : { neg: true, r: subtract(b.r, a.r) };
}

/** Each item once, items alike by their JSON. */
const unique = (items) => [...new Map(items.map((item) => [JSON.stringify(item), item])).values()];

/**
 * The unbounded runs still open after a single character of the set: each that can match it, the character
 * added to what lies between it and the next. Pattern::passOver().
 */
const passOver = (runs, set) => unique(runs.filter((r) => covers(r.set, set))
    .map((r) => ({ set: r.set, between: unique([...r.between, set]) })));

/** The longest pattern, in characters: a pattern is typed by an author, never generated. Pattern::LENGTH_MAX. */
export const PATTERN_LENGTH_MAX = 500;

/** What in the pattern is outside the shared syntax, or null when it is all inside. */
export function patternProblem(pattern) {
    const c = Array.from(pattern);
    const n = c.length;
    if (n > PATTERN_LENGTH_MAX) return `a pattern of ${n} characters (at most ${PATTERN_LENGTH_MAX})`;
    // A stack of open groups: { lookahead, variable: a variable quantifier is inside, alternatives: a |
    // is inside, entry: the runs just before the group, ends: the runs that end its alternatives so far,
    // chars: every character it can match so far, or null }.
    const groups = [];
    let atom = false;    // whether a quantifier may follow
    let closed = null;   // the group the atom is, when it is one just closed
    let set = null;      // the characters the atom matches, when it is a single character
    // The unbounded single-character runs still open: each {set, between}, its characters and the sets of what
    // has been read since it that it can match (everything since, or it would be closed). A run that can be
    // left out keeps those before it open.
    let run = [];        // the runs open after the last element
    let before = [];     // the same, before the element being read
    // A single character of the set read: it closes the runs that cannot match it, and every open group can match it.
    const read = (charSet) => {
        set = charSet;
        run = passOver(before, charSet);
        for (const group of groups) group.chars = group.chars === null ? charSet : union(group.chars, charSet);
    };
    for (let i = 0; i < n; i++) {
        const ch = c[i];
        // A new element: the one before it is now the one before.
        if (!['*', '+', '?', '{'].includes(ch)) [before, run, set] = [run, [], null];
        switch (ch) {
            case '\\': {
                const next = c[i + 1];
                if (next === undefined) return 'a trailing backslash';
                i++;
                if (next === 'b' || next === 'B') {
                    atom = false;
                    run = before;  // it matches no character
                } else if ('dDwWsS'.includes(next)) {
                    atom = true;
                    read({ neg: next === next.toUpperCase(), r: { d: SET_DIGITS, w: SET_WORD, s: SET_SPACES }[next.toLowerCase()] });
                } else if ('nrt'.includes(next) || SYNTAX.includes(next)) {
                    atom = true;
                    const cp = { n: 10, r: 13, t: 9 }[next] ?? next.codePointAt(0);
                    read({ neg: false, r: [[cp, cp]] });
                } else return `the escape \\${next}`;
                break;
            }
            case '.':
                atom = true;
                read({ neg: true, r: SET_LINE_ENDS });
                break;
            case '[': {
                const [problem, end, classSet] = scanClass(c, i);
                if (problem !== null) return problem;
                i = end;
                atom = true;
                read(classSet);
                break;
            }
            case '(':
                if (c[i + 1] === '?') {
                    const kind = c[i + 2] ?? '';
                    if (![':', '=', '!'].includes(kind)) return `the group (?${kind}`;
                    groups.push({ lookahead: kind !== ':', variable: false, alternatives: false, entry: before, ends: [], chars: null });
                    i += 2;
                } else {
                    groups.push({ lookahead: false, variable: false, alternatives: false, entry: before, ends: [], chars: null });
                }
                // A group's first element follows what came before the group; a lookahead's reads ahead.
                if (!groups.at(-1).lookahead) run = before;
                atom = false;
                closed = null;
                break;
            case ')': {
                if (groups.length === 0) return 'an unmatched )';
                const group = groups.pop();
                atom = !group.lookahead;
                closed = group;
                // What follows a group follows each of its alternatives; a lookahead consumes nothing.
                run = group.lookahead ? group.entry : unique([...group.ends, ...before]);
                continue;
            }
            case '*':
            case '+':
            case '?':
            case '{': {
                let repeats = ch !== '?';
                let variable = true;
                let unbounded = ch === '*' || ch === '+';
                let least = ch === '+' ? 1 : 0;
                if (ch === '{') {
                    const m = /^\{(\d+)(,(\d*))?\}/.exec(c.slice(i, i + 24).join(''));
                    if (m === null) return "a { that doesn't start a count {3}, {2,} or {2,5}";
                    const low = Number(m[1]);
                    const high = m[2] === undefined ? low : (m[3] === '' ? Infinity : Number(m[3]));
                    if (low > COUNT_MAX || (high !== Infinity && high > COUNT_MAX)) return `the count ${m[0]} (at most ${COUNT_MAX})`;
                    if (high < low) return `the count ${m[0]}`;
                    least = low;
                    repeats = high > 1;
                    variable = high > low;
                    unbounded = high === Infinity;
                    i += m[0].length - 1;
                }
                if (!atom) return 'a quantifier with nothing to repeat';
                if (repeats && closed !== null && closed.variable) return 'a repeated group with a variable quantifier inside, as in (a+)+';
                if (repeats && closed !== null && closed.alternatives) return ALTERNATIVES;
                // The repeat: a single character, or a group as every character it can match; the runs open before it.
                const repeat = closed === null ? set : closed.chars;
                const open = closed === null ? before : closed.entry;
                if (unbounded && repeat !== null && open.some((r) => overlap(r.set, repeat) && r.between.every((b) => covers(repeat, b)))) return SIDE_BY_SIDE;
                // Left out, the element closes no run; repeated without bound, it opens one. A quantifier on a
                // group keeps the runs the group ends with, and those before it when it can be left out.
                if (closed === null) {
                    if (least === 0) run = before;
                    if (unbounded && set !== null) run = unique([...run, { set, between: [] }]);
                } else {
                    if (unbounded && repeat !== null) run = unique([...run, { set: repeat, between: [] }]);
                    if (least === 0) run = unique([...run, ...closed.entry]);
                }
                if (variable) for (const group of groups) group.variable = true;
                if (c[i + 1] === '?') i++;
                atom = false;
                break;
            }
            case ']':
            case '}':
                return `a lone ${ch}`;
            case '|': {
                atom = false;
                // Every group open here holds alternatives: repeated, any of them may overlap.
                for (const open of groups) open.alternatives = true;
                // The next alternative starts where its group did.
                const group = groups.at(-1);
                if (group !== undefined && !group.lookahead) {
                    group.ends.push(...before);
                    run = group.entry;
                }
                break;
            }
            case '^':
            case '$':
                atom = false;
                run = before;  // it matches no character
                break;
            default: {
                atom = true;
                const cp = ch.codePointAt(0);
                read({ neg: false, r: [[cp, cp]] });
            }
        }
        closed = null;
    }
    return groups.length > 0 ? 'an unclosed (' : null;
}

/** One class, from the [ at `at`: [problem, the index of its ], the characters it matches]. */
function scanClass(c, at) {
    const n = c.length;
    let i = at + 1;
    let neg = false;
    const ranges = [];        // what the class lists, as code point ranges (negated by neg)
    if (c[i] === '^') { neg = true; i++; }
    if (c[i] === ']') return ['an empty class []', i];
    let prev = null;          // the code point of the last single character, for a range
    let afterEscape = false;  // the last element was a class escape (\d, \w, \s …)
    for (; i < n; i++) {
        const ch = c[i];
        if (ch === ']') return [null, i, { neg, r: ranges }];
        if (ch === '[') return ['a [ inside a class', i];
        let single = null;
        if (ch === '-' && afterEscape && (c[i + 1] ?? ']') !== ']') return ['a range that starts at a class escape', i];
        afterEscape = false;
        if (ch === '\\') {
            const next = c[i + 1];
            if (next === undefined) return ['a trailing backslash', i];
            i++;
            if (next === 's' || next === 'd' || next === 'w') {
                afterEscape = true;
                ranges.push(...{ s: SET_SPACES, d: SET_DIGITS, w: SET_WORD }[next]);
            }
            else if (next === 'S' || next === 'D' || next === 'W') return [`\\${next} inside a class`, i];
            else if (next === 'n' || next === 'r' || next === 't') single = { n: 10, r: 13, t: 9 }[next];
            else if (SYNTAX.includes(next) || next === '-') single = next.codePointAt(0);
            else return [`the escape \\${next} inside a class`, i];
        } else if (ch === '-' && prev !== null && (c[i + 1] ?? ']') !== ']') {
            const [problem, high, end] = rangeEnd(c, i + 1);
            if (problem !== null) return [problem, end];
            if (high < prev) return ['a range that runs backwards', end];
            i = end;
            // The range's low end was listed as a single character: it becomes the range.
            ranges.pop();
            ranges.push([prev, high]);
            prev = null;
            continue;
        } else {
            single = ch.codePointAt(0);
        }
        if (single !== null) ranges.push([single, single]);
        prev = single;
    }
    return ['an unclosed [', i];
}

/** The upper end of a range, at i: [problem, its code point, its last index]. */
function rangeEnd(c, i) {
    const ch = c[i];
    if (ch === '[') return ['a [ inside a class', 0, i];
    if (ch !== '\\') return [null, ch.codePointAt(0), i];
    const next = c[i + 1];
    if (next === undefined) return ['a trailing backslash', 0, i];
    if (next === 'n' || next === 'r' || next === 't') return [null, { n: 10, r: 13, t: 9 }[next], i + 1];
    if (SYNTAX.includes(next) || next === '-') return [null, next.codePointAt(0), i + 1];
    return ['a range that ends in a class escape', 0, i + 1];
}
