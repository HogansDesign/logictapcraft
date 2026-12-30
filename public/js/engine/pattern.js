// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The `regex` operator's patterns: the syntax both ports share, and the matching. Both ports read a pattern with this
 * parser and match it with this matcher, never with the language's own, so they answer alike and no pattern can run away.
 * Mirrors the PHP port's Services/Pattern.
 *
 * Shared: literal characters, `.`, `^`, `$`, `|`; the escapes `\d \D \w \W \s \S \b \B \n \r \t` and
 * `\` before `^ $ \ . * + ? ( ) [ ] { } | /`; classes `[a-z]`, `[^…]`; groups `(…)`, `(?:…)`, `(?=…)`,
 * `(?!…)`; quantifiers `* + ? {n} {n,} {n,m}`, each optionally lazy, a count at most 65535. `\S`, `\D` and `\W` are
 * refused inside a class. `\d`, `\w` and `\b` are ASCII. Each means what it means to JavaScript, with its u flag. A pattern
 * outside this is refused when its rule is read, in both ports, with the same words.
 *
 * **Why our own matcher.** The languages' matchers try one way through the text, and go back to try another when it fails.
 * Some patterns have more ways than could ever be tried, and no look at a pattern's shape finds them all. This one never
 * goes back. It asks each piece of the pattern once, last piece first: of all the places in the text, from which can you
 * start and end where the rest can carry on? Each answer is one pass over the text, whatever the counts, so a match costs
 * at most the pattern's pieces times the text's characters: 500 and 10000 at most.
 *
 * A repeated group with a variable quantifier inside, `(a+)+`, or with alternatives inside, `(a|aa)+`, is refused: what is
 * left always has one length, which is what lets a repeat be answered in one pass. A quantifier repeats when it is `*`, `+`,
 * `{n,}` or a count above 1; it is variable when it is `*`, `+`, `?`, `{n,}` or `{n,m}` with m above n.
 */
const SYNTAX = '^$\\.*+?()[]{}|/';
const COUNT_MAX = 65535;

/** The characters \s, \d, \w and (left out) . match, as code point ranges. Pattern's SET_*. */
const SET_SPACES = [[9, 13], [32, 32], [0xA0, 0xA0], [0x1680, 0x1680], [0x2000, 0x200A], [0x2028, 0x2029], [0x202F, 0x202F], [0x205F, 0x205F], [0x3000, 0x3000], [0xFEFF, 0xFEFF]];
const SET_DIGITS = [[48, 57]];
const SET_WORD = [[48, 57], [65, 90], [95, 95], [97, 122]];
const SET_LINE_ENDS = [[10, 10], [13, 13], [0x2028, 0x2029]];
/** The two refusals of a repeated group whose length can vary. Pattern::ALTERNATIVES, Pattern::VARIABLE. */
const ALTERNATIVES = 'a repeated group with alternatives inside, as in (a|aa)+ (for one of several characters, repeat a class: [ab]+)';
const VARIABLE = 'a repeated group with a variable quantifier inside, as in (a+)+';
/** The longest value a pattern is matched against, in characters: past it the rule drops out. Pattern::VALUE_MAX. */
export const PATTERN_VALUE_MAX = 10000;
/** The longest pattern, in characters: a pattern is typed by an author, never generated. Pattern::LENGTH_MAX. */
export const PATTERN_LENGTH_MAX = 500;

/** What in the pattern is outside the shared syntax, or null when it is all inside. */
export const patternProblem = (pattern) => parse(pattern)[0];

/** Whether the whole value matches the pattern, which is inside the shared syntax (patternProblem() found nothing). */
export function patternMatches(pattern, value) {
    const text = Array.from(value, (ch) => ch.codePointAt(0));
    const end = new Uint8Array(text.length + 1);
    end[text.length] = 1;
    return startsOfAny(parse(pattern)[1], end, text)[0] === 1;
}

/**
 * The pattern read: [problem, its ways]. The ways are a list of alternatives, each a list of pieces:
 *   { is: 'set', neg, r, length }         one character, in the ranges r (or in none of them, neg)
 *   { is: 'at', what, length }            ^ $ b B: a place, no character
 *   { is: 'look', not, ways, length }     a lookahead
 *   { is: 'group', ways, length }
 *   { is: 'repeat', of, low, high, length }
 * A length is how many characters the piece takes; it means something only where it cannot vary, inside a repeat.
 */
function parse(pattern) {
    const c = Array.from(pattern);
    const n = c.length;
    if (n > PATTERN_LENGTH_MAX) return [`a pattern of ${n} characters (at most ${PATTERN_LENGTH_MAX})`, []];
    // The groups open here, the whole pattern first: the piece each becomes, whether a variable quantifier or a | is
    // inside it, and its ways so far.
    const open = [{ piece: null, variable: false, alternatives: false, ways: [[]] }];
    let last = null;   // the piece a quantifier may follow, and its group when it is one
    const add = (piece, group = null) => {
        open.at(-1).ways.at(-1).push(piece);
        last = { piece, group };
    };
    const place = (piece) => { add(piece); last = null; };
    const character = (cp) => add({ is: 'set', neg: false, r: [[cp, cp]], length: 1 });
    for (let i = 0; i < n; i++) {
        const ch = c[i];
        switch (ch) {
            case '\\': {
                const next = c[++i];
                if (next === undefined) return ['a trailing backslash', []];
                if (next === 'b' || next === 'B') place({ is: 'at', what: next, length: 0 });
                else if ('dDwWsS'.includes(next)) {
                    add({ is: 'set', neg: next === next.toUpperCase(), r: { d: SET_DIGITS, w: SET_WORD, s: SET_SPACES }[next.toLowerCase()], length: 1 });
                } else if ('nrt'.includes(next) || SYNTAX.includes(next)) character({ n: 10, r: 13, t: 9 }[next] ?? next.codePointAt(0));
                else return [`the escape \\${next}`, []];
                break;
            }
            case '.':
                add({ is: 'set', neg: true, r: SET_LINE_ENDS, length: 1 });
                break;
            case '[': {
                const [problem, end, set] = scanClass(c, i);
                if (problem !== null) return [problem, []];
                i = end;
                add({ is: 'set', ...set, length: 1 });
                break;
            }
            case '(': {
                let piece = { is: 'group' };
                if (c[i + 1] === '?') {
                    const kind = c[i + 2] ?? '';
                    if (![':', '=', '!'].includes(kind)) return [`the group (?${kind}`, []];
                    if (kind !== ':') piece = { is: 'look', not: kind === '!' };
                    i += 2;
                }
                open.push({ piece, variable: false, alternatives: false, ways: [[]] });
                last = null;
                break;
            }
            case ')': {
                if (open.length === 1) return ['an unmatched )', []];
                const group = open.pop();
                const piece = { ...group.piece, ways: group.ways, length: 0 };
                if (piece.is === 'look') place(piece);
                else {
                    piece.length = group.ways[0].reduce((sum, inside) => sum + inside.length, 0);
                    add(piece, group);
                }
                break;
            }
            case '*':
            case '+':
            case '?':
            case '{': {
                let [low, high] = { '*': [0, Infinity], '+': [1, Infinity], '?': [0, 1] }[ch] ?? [0, 0];
                if (ch === '{') {
                    const m = /^\{(\d+)(,(\d*))?\}/.exec(c.slice(i, i + 24).join(''));
                    if (m === null) return ["a { that doesn't start a count {3}, {2,} or {2,5}", []];
                    low = Number(m[1]);
                    high = m[2] === undefined ? low : (m[3] === '' ? Infinity : Number(m[3]));
                    if (low > COUNT_MAX || (high !== Infinity && high > COUNT_MAX)) return [`the count ${m[0]} (at most ${COUNT_MAX})`, []];
                    if (high < low) return [`the count ${m[0]}`, []];
                    i += m[0].length - 1;
                }
                if (last === null) return ['a quantifier with nothing to repeat', []];
                if (high > 1 && last.group?.variable) return [VARIABLE, []];
                if (high > 1 && last.group?.alternatives) return [ALTERNATIVES, []];
                open.at(-1).ways.at(-1).splice(-1, 1, { is: 'repeat', of: last.piece, low, high, length: low * last.piece.length });
                if (high > low) for (const group of open) group.variable = true;
                if (c[i + 1] === '?') i++;   // lazy: which way is tried first, and here every way is
                last = null;
                break;
            }
            case ']':
            case '}':
                return [`a lone ${ch}`, []];
            case '|':
                for (const group of open) group.alternatives = true;
                open.at(-1).ways.push([]);
                last = null;
                break;
            case '^':
            case '$':
                place({ is: 'at', what: ch, length: 0 });
                break;
            default:
                character(ch.codePointAt(0));
        }
    }
    return open.length > 1 ? ['an unclosed (', []] : [null, open[0].ways];
}

/** Whether a set holds the character. */
const holds = (set, cp) => set.r.some(([low, high]) => low <= cp && cp <= high) !== set.neg;

/**
 * The places in the text from which one of the ways can start and end at a place in `ends`. A list of places is a flag
 * for each, 0 before the first character to text.length after the last.
 */
function startsOfAny(ways, ends, text) {
    const starts = ways.map((way) => way.reduceRight((to, piece) => startsOf(piece, to, text), ends));
    return starts.length === 1 ? starts[0] : ends.map((_, i) => (starts.some((from) => from[i]) ? 1 : 0));
}

/** The places from which the piece can start and end at a place in `ends`: one pass over the text. */
function startsOf(piece, ends, text) {
    const n = text.length;
    switch (piece.is) {
        case 'set':
            return ends.map((_, i) => (i < n && ends[i + 1] && holds(piece, text[i]) ? 1 : 0));
        case 'group':
            return startsOfAny(piece.ways, ends, text);
        case 'look': {
            const ahead = startsOfAny(piece.ways, new Uint8Array(n + 1).fill(1), text);
            return ends.map((to, i) => (to && (ahead[i] === 1) !== piece.not ? 1 : 0));
        }
        case 'at': {
            const word = (i) => i >= 0 && i < n && holds({ neg: false, r: SET_WORD }, text[i]);
            const here = { '^': (i) => i === 0, $: (i) => i === n, b: (i) => word(i - 1) !== word(i), B: (i) => word(i - 1) === word(i) }[piece.what];
            return ends.map((to, i) => (to && here(i) ? 1 : 0));
        }
        default:
            return startsOfRepeat(piece, ends, text);
    }
}

function startsOfRepeat({ of, low, high }, ends, text) {
    if (high === 0) return ends;
    if (high === 1) {
        const once = startsOf(of, ends, text);
        return low === 1 ? once : ends.map((to, i) => to | once[i]);
    }
    // What repeats has one length, so where it starts says where it ends, and steps of that length are all there is.
    const n = text.length;
    const step = of.length;
    const starts = startsOf(of, new Uint8Array(n + 1).fill(1), text);
    if (step === 0) return low === 0 ? ends : ends.map((to, i) => to & starts[i]);
    const fits = new Float64Array(n + 1);     // how many repeats, one after another, start here
    const nearest = new Float64Array(n + 1);  // how many steps from here to the nearest place in ends
    const found = new Uint8Array(n + 1);
    for (let i = n; i >= 0; i--) {
        fits[i] = starts[i] ? 1 + fits[i + step] : 0;
        nearest[i] = ends[i] ? 0 : (i + step <= n ? 1 + nearest[i + step] : Infinity);
        if (fits[i] < low) continue;
        const count = low + nearest[i + low * step];   // the fewest repeats that end at a place in ends
        if (count <= high && count <= fits[i]) found[i] = 1;
    }
    return found;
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
