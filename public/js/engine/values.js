// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * LogicTapcraft's value rules: what a value reads as (nothing, a number, a list, a date). Both ports
 * follow them; the PHP port's are in Services/Values.
 */
import { LogicTapcraftError } from './errors.js';

export const DAY_MS = 86400000;

/** A value as a flat list: nothing is [], a scalar is [v], an array is flattened. */
export const toFlatList = (v) => {
    if (v == null) return [];
    if (!Array.isArray(v)) return [v];
    return v.flat(Infinity);
};

/** The first element of an array, or the value itself. */
/**
 * A criteria entry that reads data: "{{ source.field }}", the whole entry, spaces inside the braces
 * optional: ASCII whitespace only (space, tab, a line break, a form feed), as the PHP port reads it. Any
 * other space (a no-break space, U+3000, U+FEFF) is part of the path, which Rule then refuses. Returns
 * the path it names, or null when the entry is anything else (a number, or text the author typed, dots
 * and all). Whether the path is well formed is Rule's to check.
 */
export function referencePath(entry) {
    if (typeof entry !== 'string') return null;
    const m = /^\{\{[ \t\n\v\f\r]*([^{}]*?)[ \t\n\v\f\r]*\}\}$/.exec(entry);
    return m === null ? null : m[1];
}

/**
 * Whether a value holds several values, where one is read: a list that, once a list of one is read as
 * its value (oneValue), is still a list and is not blank. Values::severalValues() in the PHP port.
 */
export const severalValues = (v) => { const one = oneValue(v); return Array.isArray(one) && !isBlank(one); };

/**
 * Whether a value is a boolean as is_true and is_false read one: true, false, 1, 0, "true", "false", "1"
 * or "0", and nothing else ("yes", "TRUE", " true", "1.0", 2). Values::isBooleanValue() in the PHP port.
 */
export const isBooleanValue = (v) => typeof v === 'boolean' || v === 1 || v === 0 || ['true', 'false', '1', '0'].includes(v);

export const firstScalar = (v) => (Array.isArray(v) ? v[0] : v);

/**
 * What a field holds, as a rule's target and a sub-rule's depends both read it: a list of exactly one
 * value, at any depth, is that value ([true] and [[true]] are true). Any other list is left as it is.
 * Values::oneValue() in the PHP port.
 */
export const oneValue = (v) => {
    while (Array.isArray(v) && v.length === 1) v = v[0];
    return v;
};

/**
 * The engine's one definition of "nothing", shared with exists(): null, undefined or "". A path that
 * can't be resolved reads as "" too; whether a field is in the data at all is paths.missing()'s
 * question, asked before an operator runs.
 */
export const isNothing = (v) => v === null || v === undefined || v === "";

/**
 * Trims exactly what PHP's trim() does (space, tab, newline, carriage return, NUL, vertical tab).
 * String.prototype.trim() also strips Unicode spaces, so a value of only a no-break space would be
 * blank here and a value in PHP.
 */
export const trimText = (s) => toText(s).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');

/**
 * What a {{ }} reference must not resolve to: nothing, blank text, or a list holding only those, at any
 * depth ([], [null], [""], [[" "]]). A list with one value in it is not blank. Values::blank() in the
 * PHP port.
 */
export const isBlank = (v) => {
    if (Array.isArray(v)) return v.flat(Infinity).every(isBlank);
    return isNothing(v) || (typeof v === 'string' && trimText(v) === '');
};

/**
 * Set membership. A set is not type-safe: each member and the value sought are read as text, so 3, 3.0
 * and "3" all match, as a form's "3" must. Nothing (isBlank: null, "", blank text, a list of only those)
 * is never a member, and never found: a blank among the items of a list read from the data matches no value.
 * Values::includes() in the PHP port.
 */
export const includes = (set, item) => !isBlank(item) && set.some(x => !isBlank(x) && toText(x) === toText(item));

/** The smallest number, either side of 0, that is written as text: 0.000001. */
export const TEXT_NUMBER_MIN = 0.000001;

/**
 * Whether a number is written as text the same in both ports, with no exponent: 0, or 0.000001 to
 * 9007199254740991 (2^53 − 1, the largest whole number JavaScript holds exactly), either sign. Outside
 * that, JavaScript writes 1e-7 and 1e+21 and rounds whole numbers, so str_* and the sets refuse to
 * compare it. Values::isTextSafeNumber() in the PHP port.
 */
export const isTextSafeNumber = (n) => typeof n === 'number' && Number.isFinite(n)
    && (n === 0 || (Math.abs(n) >= TEXT_NUMBER_MIN && Math.abs(n) <= Number.MAX_SAFE_INTEGER));

/** Whether a value is, or a list holds at any depth, a number that is not isTextSafeNumber(). */
export const holdsNumberOutOfTextRange = (v) => toFlatList(v).some(x => typeof x === 'number' && !isTextSafeNumber(x));

/**
 * A value as text, as String() writes it, except that an object is "[object Object]" whatever keys it
 * holds: String() would call a key of its own named toString, and throw when that is not a function
 * ({"toString": "x"}). A list joins with commas, null as "". A number is written only when
 * isTextSafeNumber(): one outside is refused before any comparison writes it, so reaching one here is
 * an engine error, never a 1e+21. Values::string() in the PHP port.
 */
export const toText = (v) => {
    if (Array.isArray(v)) return v.map(x => (x === null || x === undefined ? '' : toText(x))).join(',');
    if (typeof v === 'number' && Number.isFinite(v) && !isTextSafeNumber(v)) {
        throw new LogicTapcraftError('a number outside 0.000001 to 9007199254740991, either side of 0, is never written as text');
    }
    return v !== null && typeof v === 'object' ? '[object Object]' : String(v);
};

/**
 * Number text, the one grammar both ports read: an optional sign, digits with an optional fraction (or
 * a fraction alone), an optional exponent. Nothing else: no hex, 0b, 0o, Infinity, NaN or inner space.
 */
const NUMBER_TEXT = /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/;

/**
 * Whether text is a number as LogicTapcraft reads one: trimmed as trimText() trims it (never Unicode
 * spaces), it is NUMBER_TEXT and finite (1e999 is not). Values::isNumberText() in the PHP port.
 */
export const isNumberText = (s) => typeof s === 'string' && Number.isFinite(numberFromText(s));

/** Text as a number by NUMBER_TEXT, NaN when it isn't one. */
function numberFromText(s) {
    const t = trimText(s);
    if (!NUMBER_TEXT.test(t)) return NaN;
    const n = Number(t);
    return Number.isFinite(n) ? n : NaN;
}

/**
 * A value as a number, NaN when it isn't one. A finite number is itself; text is a number only by
 * isNumberText() (" 12 " is 12; "0x1A", "Infinity", "" and "12" with a no-break space are not); a list
 * of exactly one value reads as that value ([5] and ["5"] are 5). Nothing else is a number: null, a
 * boolean, an object, an empty or longer list. Never Number(), which reads "" as 0, trims Unicode
 * spaces and reads hex, 0b and 0o. Values::number() in the PHP port.
 */
export const toNumber = (v) => {
    if (typeof v === 'number') return Number.isFinite(v) ? v : NaN;
    if (typeof v === 'string') return numberFromText(v);
    if (Array.isArray(v)) return v.length === 1 ? toNumber(v[0]) : NaN;
    return NaN;
};

/** A moment's calendar date (UTC) at UTC midnight, in epoch milliseconds. */
export function utcDayEpoch(date) {
    return Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate());
}

/**
 * A value as a moment, in epoch milliseconds, or null when it isn't one. Read: a date (2026-11-15) or a
 * date-time with no zone (2026-11-15 20:00:00, or a T for the space), years 1000 to 9999. It is
 * computed as UTC and never converted: what time it stands for is the data source's to decide. A date
 * is read only if writing it back gives the same text, so 2026-02-30 and 24:00:00 are refused, never
 * rolled over. Anything else (a zone, fractions, 11/15/2026, a number) is not a date.
 * Values::dateEpoch() in the PHP port.
 */
export function dateEpoch(v) {
    if (typeof v !== 'string' || !/^[1-9]\d{3}-\d{2}-\d{2}([T ]\d{2}:\d{2}:\d{2})?$/.test(v)) return null;
    const text = v.replace('T', ' ');
    const [y, mo, d, h = 0, mi = 0, s = 0] = text.split(/[- :]/).map(Number);
    const epoch = Date.UTC(y, mo - 1, d, h, mi, s);
    return new Date(epoch).toISOString().slice(0, 19).replace('T', ' ').startsWith(text) ? epoch : null;
}
/** How deep a data source may nest lists and objects; the source itself is level 1. */
export const JSON_MAX_DEPTH = 100;

/** Text with a lone surrogate (half a character) is not valid Unicode, as text that is not UTF-8 isn't in PHP. */
const LONE_SURROGATE = /\p{Surrogate}/u;

/**
 * What a data source must be: JSON. null, true and false, a finite number, text that is valid
 * Unicode, an array, or a plain object of these, nested at most JSON_MAX_DEPTH levels. Anything else
 * (undefined, a function, a Date or other class instance, NaN or Infinity, a bigint, a key that starts with NUL) is refused,
 * naming where it is. Returns a copy built from JSON's values alone, so an evaluation reads the data
 * as it was when it started, whatever the page does to its own objects meanwhile. Mirrors
 * Services/JsonData in the PHP port: the same checks, the same messages.
 *
 * @param {*}      value
 * @param {string} path  where the value sits, written as a rule names it ("request.items.0")
 * @returns {*} the copy
 * @throws {Error} "<path> is ..." for the first value JSON cannot carry
 */
export function jsonCopy(value, path, depth = 1) {
    if (value === null || typeof value === 'boolean') return value;
    if (typeof value === 'number') {
        if (Number.isFinite(value)) return value;
        throw new LogicTapcraftError(`${path} is ${value}, not a finite number`);
    }
    if (typeof value === 'string') {
        if (LONE_SURROGATE.test(value)) throw new LogicTapcraftError(`${path} is text that is not valid Unicode`);
        return value;
    }
    const isList = Array.isArray(value);
    const proto = typeof value === 'object' ? Object.getPrototypeOf(value) : undefined;
    if (isList || proto === Object.prototype || proto === null) {
        if (depth > JSON_MAX_DEPTH) throw new LogicTapcraftError(`${path} is nested deeper than ${JSON_MAX_DEPTH} levels`);
        if (isList) {
            return Array.from({ length: value.length }, (_, i) => jsonCopy(value[i], `${path}.${i}`, depth + 1));
        }
        const copy = {};
        for (const key of Object.keys(value)) {
            if (LONE_SURROGATE.test(key)) throw new LogicTapcraftError(`${path} has a key that is not valid Unicode`);
            // JSON allows it, but the PHP port has no such property name: refused alike in both.
            if (key.startsWith('\0')) throw new LogicTapcraftError(`${path} has a key that starts with NUL`);
            // Defined, not assigned: a "__proto__" key stays a key, as JSON.parse keeps it.
            Object.defineProperty(copy, key, { value: jsonCopy(value[key], `${path}.${key}`, depth + 1), enumerable: true, writable: true, configurable: true });
        }
        return copy;
    }
    const kind = typeof value === 'object' ? `an object of class ${value.constructor?.name || '(none)'}`
        : typeof value === 'undefined' ? 'undefined' : `a ${typeof value}`;
    throw new LogicTapcraftError(`${path} is ${kind}, not a JSON value`);
}
