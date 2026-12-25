// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

import { patternProblem } from './engine/pattern.js';
import { isNumberText, isTextSafeNumber, referencePath } from './engine/values.js';
import { LogicTapcraftError } from './engine/errors.js';

/**
 * @class Rule
 * The rule model: enforces the row's structure and types, normalizes its JSON columns (stored text
 * or values), and validates sub-rules and reactions. Every rule the engine evaluates is a Rule.
 * A Rule never logs: it refuses by throwing, with the same message as Rule.php, and whoever reads the
 * row (the engine, a test) decides what to say about it.
 */
class Rule {
    // type and area are free-text groupings the host chooses: it asks for a tap's rules by
    // (type, area), e.g. FORM_LOAD · TIME_OFF_REQUEST. Neither is a fixed list.

    /** Exactly the operators engine/operators.js implements, in catalog order. */
    static OPERATOR_ENUM = [
        'exists',
        'is_true',
        'is_false',
        'regex',
        'num_>',
        'num_>=',
        'num_<',
        'num_<=',
        'num_=',
        'num_!=',
        'str_=',
        'str_!=',
        'in_set',
        'between',
        'date_tolerance',
        'not_in_set',
        'days_from_today_>=',
        'day_of_month_<=',
        'days_from_today_<=',
        'is_empty',
        'outside'
    ];

    static ON_FAIL_ENUM = ['RESTRICT', 'WARN', 'LOG'];
    static ON_PASS_ENUM = ['CONTINUE', 'WARN'];

    /**
     * A reaction's structure, the same in both ports. The action says where it runs: readonly, hide,
     * remove and script act on the page (this engine runs them), call names the host's handlers (the
     * PHP engine runs them). Each port lists the other side's triggered reactions in its result and
     * runs none of them. A rule never says which port it serves.
     */
    static REACTION_ACTION_ENUM = ['readonly', 'hide', 'remove', 'script', 'call'];
    /** The actions that act on page elements by id, and so take a scope. script and call take none. */
    static ELEMENT_ACTION_ENUM = ['readonly', 'hide', 'remove'];
    static REACTION_SCOPE_ENUM = ['self', 'parent', 'closest_li'];
    static REACTION_CONDITION_ENUM = ['on_pass', 'on_fail'];
    /** A call reaction's handler name: a letter or _, then letters, digits, _ and dots. Never a path. */
    static HANDLER_NAME = /^[A-Za-z_][A-Za-z0-9_.]*$/;

    /**
     * id or operator_id: a whole number of 0 or more, 0 when the rule has none yet (null or left out). A
     * string of digits is a stored row's form and is read as its number. Anything else (a negative, a
     * fraction, a boolean, other text, a list, or a number past 2^53 - 1, which JavaScript can't hold
     * exactly) is refused. Mirrors Rule::asId in Rule.php.
     */
    static asId(v, field) {
        let n = null;
        if (v === null || v === undefined) n = 0;
        else if (typeof v === 'number' && Number.isInteger(v)) n = v;
        else if (typeof v === 'string' && /^[0-9]+$/.test(v)) n = Number(v);
        if (n === null || n < 0 || n > Number.MAX_SAFE_INTEGER) {
            throw new LogicTapcraftError(Rule.invalid(field, v, 'a whole number from 0 to 9007199254740991'));
        }
        return n;
    }

    /** updated_at or created_at: text as the store wrote it, or null. Mirrors Rule::asTimestamp. */
    static asTimestamp(v, field) {
        if (v === null || v === undefined) return null;
        if (typeof v !== 'string') throw new LogicTapcraftError(Rule.invalid(field, v, 'text or null'));
        return v;
    }

    /**
     * The evaluation order within the Tap Rules (type, area): a whole number from 1 to MOST_RULES (999),
     * required (left out, it is refused, as a sub-rule's is); anything else (null, 0, a negative, a
     * fraction, a boolean, other text, a number past 999) is refused. Text of digits is a stored row's form and is read as its number, and so is
     * a DECIMAL column's "3.000": trailing zeros are insignificant. Mirrors Rule::asSequence in Rule.php.
     */
    static asSequence(v, field = 'sequence') {
        let n = null;
        if (typeof v === 'number' && Number.isInteger(v)) n = v;
        else if (typeof v === 'string' && /^[0-9]+(\.0{1,3})?$/.test(v)) n = Number(v);
        if (n === null || n < 1 || n > Rule.MOST_RULES) {
            throw new LogicTapcraftError(Rule.invalid(field, v, `a whole number from 1 to ${Rule.MOST_RULES}`));
        }
        return n;
    }

    /**
     * A sub-rule's sequence: its place under its rule, in decimal, the rule's own sequence as its whole
     * part and 1 to 3 places, not all 0: 5.1, 5.01, 5.001 under rule 5. A number, or its text ("5.10"
     * is 5.1: trailing zeros are insignificant, and so are leading ones). Anything else is refused.
     * Returns the number. Mirrors Rule::asSubSequence in Rule.php.
     */
    static asSubSequence(v, parent) {
        const text = typeof v === 'number' && Number.isFinite(v) ? String(v) : (typeof v === 'string' ? v : null);
        const m = text === null ? null : /^([0-9]+)\.([0-9]{1,3})$/.exec(text);
        if (!m || Number(m[1]) !== parent || /^0+$/.test(m[2])) {
            throw new LogicTapcraftError(Rule.invalid('sub_rule.sequence', v, `a decimal: its rule's sequence, a point, then 1 to 3 digits, not all 0, as ${parent}.1`));
        }
        return Number(`${m[1]}.${m[2]}`);
    }

    /** The most sub-rules a rule may have: three decimal places, 1 to 999. Rule::MOST_SUB_RULES. */
    static MOST_SUB_RULES = 999;

    /**
     * The most rules a tap may have, so a rule's sequence is 1 to 999, as a rule's sub-rules are .001
     * to .999. Rule::MOST_RULES.
     */
    static MOST_RULES = 999;

    /**
     * How deep a JSON column may nest, lists and objects counted alike (`[1]` is one level). No column a rule
     * has goes past a few; the limit is one every port can hold (PHP's parser stops at 512), so a deeper
     * column is refused in the same words everywhere, before it is decoded. Rule::MOST_DEPTH.
     */
    static MOST_DEPTH = 64;

    /**
     * A sub-rule's keys in the order every port and every store reads them: a row's own (the check, what
     * happens, the messages, the reaction), whatever order the store handed back (MySQL's JSON column sorts
     * them). A key outside these follows, in its stored order. Rule::SUB_RULE_ORDER.
     */
    static SUB_RULE_ORDER = ['active', 'sequence', 'depends', 'operator_name', 'criteria', 'on_fail', 'on_pass', 'pass', 'fail', 'warn', 'reaction'];

    /** A reaction's keys in that order: what it does, where, when, to which. Rule::REACTION_ORDER. */
    static REACTION_ORDER = ['action', 'scope', 'on_condition', 'ids'];

    /**
     * `object`'s keys in `order`, then any other in its own order: the same values, only placed. Each is
     * defined, never assigned, so a stored "__proto__" stays a key and never becomes a prototype.
     */
    static inOrder(object, order) {
        const placed = {};
        const put = (key) => Object.defineProperty(placed, key, { value: object[key], enumerable: true, writable: true, configurable: true });
        for (const key of order) if (Object.hasOwn(object, key)) put(key);
        for (const key of Object.keys(object)) if (!Object.hasOwn(placed, key)) put(key);
        return placed;
    }

    /** A sub-rule in SUB_RULE_ORDER, its own reactions (a list, or one bare object) in REACTION_ORDER. */
    static subRuleInOrder(sub) {
        const placed = Rule.inOrder(sub, Rule.SUB_RULE_ORDER);
        if (Array.isArray(placed.reaction)) {
            placed.reaction = placed.reaction.map(r => (r !== null && typeof r === 'object' && !Array.isArray(r) ? Rule.inOrder(r, Rule.REACTION_ORDER) : r));
        } else if (placed.reaction !== null && typeof placed.reaction === 'object') {
            placed.reaction = Rule.inOrder(placed.reaction, Rule.REACTION_ORDER);
        }
        return placed;
    }

    /** A sequence as whole thousandths (5.1 is 5100), so places compare exactly, never as floats. Mirrors Rule::place(). */
    static place(sequence) {
        return Math.round(Number(sequence) * 1000);
    }

    /**
     * A sub-rule's sequence under another parent: its place kept, its whole part the parent's (5.1 under
     * rule 7 is 7.1). Worked in thousandths, never float arithmetic. Mirrors Rule::underParent().
     */
    static underParent(sequence, parent) {
        return Number(`${parent}.${String(Rule.place(sequence) % 1000).padStart(3, '0')}`);
    }

    /**
     * The sequence of the sub-rule at `position` (1, 2, …) of `count` under rule `parent`, as every save
     * numbers them: one place up to 9 (5.1 … 5.9), two up to 99 (5.01 … 5.99), three up to 999
     * (5.001 … 5.999). Mirrors Rule::subSequence().
     */
    static subSequence(parent, position, count) {
        const places = count <= 9 ? 1 : (count <= 99 ? 2 : 3);
        return Number(`${parent}.${String(position).padStart(places, '0')}`);
    }

    /**
     * Where a sub-rule's sequence places it among its siblings: its fraction in thousandths (5.15 is
     * 150), whatever its whole part, or null when it is not a decimal of 1 to 3 places, not all 0 (a
     * number, or its text). Mirrors Rule::subPlace().
     */
    static subPlace(v) {
        const text = typeof v === 'number' && Number.isFinite(v) ? String(v) : (typeof v === 'string' ? v : null);
        const m = text === null ? null : /^[0-9]+\.([0-9]{1,3})$/.exec(text);
        if (!m || /^0+$/.test(m[1])) return null;
        return Number(m[1].padEnd(3, '0'));
    }

    /**
     * Trims exactly what PHP's trim() does: space, tab, newline, carriage return, NUL and vertical tab.
     * String.prototype.trim() also strips Unicode spaces (a no-break space pasted from a document,
     * U+2028), so the two ports would read the same text differently.
     */
    static trimText(v) {
        return v.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
    }

    /**
     * Any whitespace or invisible mark at either end, Unicode included (a no-break space or a byte-order
     * mark pasted from a document). An identity (type, area, a data path) with one never matches the
     * value it looks like. The same class as Rule::EDGE_SPACE in Rule.php.
     */
    static EDGE_SPACE = /^[\u{0009}-\u{000D}\u{0020}\u{0085}\u{00A0}\u{1680}\u{2000}-\u{200B}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{FEFF}]|[\u{0009}-\u{000D}\u{0020}\u{0085}\u{00A0}\u{1680}\u{2000}-\u{200B}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{FEFF}]$/u;

    /** Why a set refuses a number it could not write as text the same in both ports. Rule::SET_NUMBER_RANGE in Rule.php. */
    static SET_NUMBER_RANGE = 'a number in a set is 0, or 0.000001 to 9007199254740991 either side of 0; write a larger or smaller one as text, "9007199254740993"';

    /**
     * The one message shape for a refused value: "Invalid <field> value: <the value as JSON>". A number
     * outside isTextSafeNumber() is written <number out of range>, never 1e+21, so the message is the
     * same in both ports (Rule::invalid() in Rule.php).
     */
    static invalid(field, value, why = '') {
        return `Invalid ${field} value: ${Rule.jsonText(value)}${why ? ` (${why})` : ''}`;
    }

    /**
     * A value as a refusal shows it: its JSON, a number outside isTextSafeNumber() written
     * <number out of range>, never 1e+21, and no text ever taken for one, as Rule::jsonText in Rule.php
     * writes it; 'unencodable' for what JSON can't hold.
     */
    static jsonText(value) {
        // Written here, piece by piece, as JSON.stringify writes it, so no text of the value is ever
        // taken for a number: only a number outside isTextSafeNumber() is <number out of range>.
        const write = (v) => {
            if (v === null) return 'null';
            if (typeof v === 'object' && typeof v.toJSON === 'function') return write(v.toJSON());
            switch (typeof v) {
                case 'boolean': return String(v);
                // Infinity and NaN too, as Rule::jsonText() writes them: never JSON.stringify's null.
                case 'number': return isTextSafeNumber(v) ? JSON.stringify(v) : '<number out of range>';
                case 'string': return JSON.stringify(v);
                case 'bigint': throw new TypeError('a BigInt has no JSON');
                case 'object':
                    if (Array.isArray(v)) return `[${v.map(e => write(e) ?? 'null').join(',')}]`;
                    return `{${Object.keys(v).flatMap(k => { const w = write(v[k]); return w === undefined ? [] : [`${JSON.stringify(k)}:${w}`]; }).join(',')}}`;
                default: return undefined;   // undefined, a function, a symbol: left out, as JSON.stringify leaves them
            }
        };
        try {
            return write(value === undefined ? null : value) ?? 'unencodable';
        } catch {
            return 'unencodable';
        }
    }

    /**
     * type or area: text that is not blank and has no surrounding spaces. A tap's rules are found by an
     * exact (type, area) match, so " APPROVED" is never "APPROVED"; nothing trims it quietly.
     */
    static identity(v, field) {
        if (typeof v !== 'string' || Rule.trimText(v) === '' || Rule.EDGE_SPACE.test(v)) {
            throw new LogicTapcraftError(Rule.invalid(field, v, 'text, not blank, without surrounding spaces'));
        }
        return v;
    }

    /**
     * active: 1 or 0 (a tinyint), true or false (JSON), "1" or "0" (a driver that returns text),
     * required (left out, it is refused, as a sub-rule's is). Anything else ("yes", 2, null, "true") is refused. Mirrors Rule::asActive.
     */
    static asActive(v, field = 'active') {
        if (v === true || v === 1 || v === '1') return true;
        if (v === false || v === 0 || v === '0') return false;
        throw new LogicTapcraftError(Rule.invalid(field, v, '1, 0, true or false'));
    }

    constructor({
                    id = 0,
                    active = null,
                    type = null,
                    area = null,
                    sequence = null,
                    target = null,
                    operator_id = 0,
                    operator_name = null,
                    criteria = null,
                    sub_rule = null,
                    on_fail = null,
                    on_pass = null,
                    reaction = null,
                    pass = null,
                    fail = null,
                    warn = null,
                    description = null,
                    tags = [],
                    updated_by = null,
                    updated_at = null,
                    created_at = null
                } = {}) {

        // Checked in this order, with these messages, in both ports (Rule.php). A field a rule must state
        // has no default: a missing one reads as null and is refused like any other bad value.
        type = Rule.identity(type, 'type');
        area = Rule.identity(area, 'area');
        if (!Rule.OPERATOR_ENUM.includes(operator_name)) throw new LogicTapcraftError(Rule.invalid('operator_name', operator_name));
        if (!Rule.ON_FAIL_ENUM.includes(on_fail)) throw new LogicTapcraftError(Rule.invalid('on_fail', on_fail));
        if (!Rule.ON_PASS_ENUM.includes(on_pass)) throw new LogicTapcraftError(Rule.invalid('on_pass', on_pass));

        this.id = Rule.asId(id, 'id');
        this.active = Rule.asActive(active);
        this.type = type;
        this.area = area;
        this.sequence = Rule.asSequence(sequence);
        this.target = Rule.normalizeJson(target, 'target');
        if (this.target === null) throw new LogicTapcraftError(Rule.invalid('target', target, 'a non-empty array of data paths'));
        const count = Rule.valuesProblem(operator_name, this.target.length, false);
        if (count !== null) throw new LogicTapcraftError(Rule.invalid('target', this.target, count));
        this.operator_id = Rule.asId(operator_id, 'operator_id');
        this.operator_name = operator_name;
        this.criteria = Rule.normalizeJson(criteria, 'criteria');
        const problem = Rule.criteriaProblem(operator_name, this.criteria);
        if (problem !== null) throw new LogicTapcraftError(Rule.invalid('criteria', this.criteria, problem));
        this.sub_rule = Rule.normalizeJson(sub_rule, 'sub_rule', this.sequence);
        this.on_fail = on_fail;
        this.on_pass = on_pass;
        this.reaction = Rule.normalizeJson(reaction, 'reaction');
        this.pass = Rule.message(pass, 'pass', true, 'a rule says why it passes');
        this.fail = Rule.message(fail, 'fail', true, 'a rule says why it fails');
        this.warn = Rule.message(warn, 'warn', on_fail === 'WARN' || on_pass === 'WARN', 'a rule that can WARN says what it warns of');
        this.description = Rule.normalizeText(description, 'description');
        // A row without tags has none; a tags that is there is a list, null included in what is refused.
        this.tags = Rule.asTags(tags);
        this.updated_by = Rule.normalizeText(updated_by, 'updated_by');
        this.updated_at = Rule.asTimestamp(updated_at, 'updated_at');
        this.created_at = Rule.asTimestamp(created_at, 'created_at');
    }

    /**
     * Refuses a column nested deeper than MOST_DEPTH: its JSON text scanned bracket by bracket (a bracket
     * inside a string is text, not nesting), or its value walked, never past the limit.
     */
    static refuseDeep(field, value) {
        let deep = false;
        if (typeof value === 'string') {
            let depth = 0;
            let inString = false;
            for (let i = 0; i < value.length && !deep; i++) {
                const c = value[i];
                if (inString) {
                    if (c === '\\') i++;
                    else if (c === '"') inString = false;
                } else if (c === '"') inString = true;
                else if (c === '[' || c === '{') deep = ++depth > Rule.MOST_DEPTH;
                else if (c === ']' || c === '}') depth--;
            }
        } else {
            const walk = (v, depth) => {
                if (v === null || typeof v !== 'object') return false;
                if (depth > Rule.MOST_DEPTH) return true;
                return Object.values(v).some(item => walk(item, depth + 1));
            };
            deep = walk(value, 1);
        }
        if (deep) throw new LogicTapcraftError(`Invalid ${field} value: it is nested more than ${Rule.MOST_DEPTH} levels deep`);
    }

    /** Whether a parsed value holds a number that is not finite, at any depth. */
    static holdsNonFinite(v) {
        if (typeof v === 'number') return !Number.isFinite(v);
        if (v !== null && typeof v === 'object') return Object.values(v).some(Rule.holdsNonFinite);
        return false;
    }

    /** Whether a parsed value holds text with a lone surrogate (not well-formed Unicode), in a key or a value. */
    static holdsLoneSurrogate(v) {
        if (typeof v === 'string') return !v.isWellFormed();
        if (v !== null && typeof v === 'object') return Object.entries(v).some(([k, x]) => !k.isWellFormed() || Rule.holdsLoneSurrogate(x));
        return false;
    }

    /** Whether a parsed value has a key that starts with NUL, at any depth: PHP's parser refuses one. */
    static holdsNulKey(v) {
        if (v !== null && typeof v === 'object') return Object.entries(v).some(([k, x]) => k.startsWith('\0') || Rule.holdsNulKey(x));
        return false;
    }

    /**
     * A JSON column as a value; nothing (null, '', 'null') is null. criteria text is always JSON
     * ('[180]', '["policy.max_days"]'); the other columns' text is decoded when it starts like JSON
     * ({, [ or "). target, sub_rule and reaction are then validated; criteria is held to its
     * operator's grammar by the constructor (Rule.criteriaProblem).
     */
    static normalizeJson(input, field, parent = null) {
        if (input === null || input === undefined || input === '' || input === 'null') {
            return null;
        }

        const clone = (value) =>
            (value && typeof value === 'object') ? JSON.parse(JSON.stringify(value)) : value;

        if (typeof input === 'string') {
            const trimmed = Rule.trimText(input);

            if (field === 'criteria' || /^([{\["])/.test(trimmed)) {
                const text = input;
                Rule.refuseDeep(field, trimmed);
                try {
                    input = JSON.parse(trimmed);
                } catch (err) {
                    // The parser's own words ("Unexpected token...") differ by parser and by port, so
                    // they ride as the cause, never in the message both ports share.
                    throw new LogicTapcraftError(Rule.invalid(field, input, 'not valid JSON'), { cause: err });
                }
                // JSON.parse takes a lone surrogate (\ud800), which PHP's parser refuses: refused here too.
                // So is a key that starts with NUL, which no PHP object can hold.
                if (Rule.holdsLoneSurrogate(input) || Rule.holdsNulKey(input)) throw new LogicTapcraftError(Rule.invalid(field, text, 'not valid JSON'));
            }
        } else if (typeof input === 'object') {
            Rule.refuseDeep(field, input);
        }
        // A number too large to be one (1e400 reads as Infinity), wherever it sits: refused with no value in
        // the message (JSON.stringify writes it null), as the PHP port refuses it.
        if (Rule.holdsNonFinite(input)) throw new LogicTapcraftError(`Invalid ${field} value: it holds a number too large to read (not valid JSON)`);
        if (Rule.holdsNulKey(input)) throw new LogicTapcraftError(`Invalid ${field} value: it has a key that starts with NUL (not valid JSON)`);

        switch (field) {
            case 'target': {
                if (!Rule.isListOfStrings(input)) throw new LogicTapcraftError(Rule.invalid('target', input, 'a non-empty array of data paths'));
                if (!input.every(item => Rule.REFERENCE.test(item))) {
                    throw new LogicTapcraftError(Rule.invalid('target', input, 'each path is source.field: letters, digits, _ and -'));
                }

                return clone(input);
            }
            case 'sub_rule': {
                // Validated on a copy: validateSubRule normalizes a sub-rule's reactions in place.
                const subs = clone(Array.isArray(input) ? input : [input]);
                subs.forEach(sub => Rule.validateSubRule(sub, parent));

                return subs.map(sub => Rule.subRuleInOrder(sub));
            }
            case 'reaction': {
                const reactions = clone(Array.isArray(input) ? input : [input]);
                reactions.forEach(react => Rule.validateReaction(react));

                return reactions.map(react => Rule.inOrder(react, Rule.REACTION_ORDER));
            }
            default:
                return clone(input);
        }
    }

    /** The most tags a rule holds, and the most characters (Unicode code points) in one. */
    static MOST_TAGS = 20;
    static TAG_MAX = 40;
    /** A line break or a control character, which no tag holds. The same class as Rule::TAG_BREAK in Rule.php. */
    static TAG_BREAK = /[\p{Cc}\u{2028}\u{2029}]/u;

    /**
     * Why a rule's tags are refused, or null when they are fine: [the tag's index, or null for the
     * list, why]. A list of at most MOST_TAGS, each text of 1 to TAG_MAX characters with no space at
     * either end (EDGE_SPACE) and no line break or control character, each once, compared without case
     * (Payroll is payroll); case is kept as typed. The one copy of the rule, read by the editor too.
     * Mirrors Rule::tagsProblem in Rule.php.
     */
    static tagsProblem(tags) {
        if (!Array.isArray(tags)) return [null, 'a list of tags, [] for none'];
        if (tags.length > Rule.MOST_TAGS) return [null, `at most ${Rule.MOST_TAGS} tags`];
        for (const [i, tag] of tags.entries()) {
            if (typeof tag !== 'string' || !tag.isWellFormed()) return [i, 'each tag is text'];
            const length = [...tag].length;
            if (length < 1 || length > Rule.TAG_MAX) return [i, `each tag is 1 to ${Rule.TAG_MAX} characters`];
            if (Rule.EDGE_SPACE.test(tag)) return [i, 'a tag has no space at either end'];
            if (Rule.TAG_BREAK.test(tag)) return [i, 'a tag holds no line break or control character'];
            // Without case as both ports' regex engines compare it (Unicode simple case folding, iu), never a
            // lowercase mapping that differs by language: Payroll is payroll, Café is CAFÉ.
            const quote = (text) => text.replace(/[\\^$.*+?()[\]{}|/]/g, '\\$&');
            if (tags.slice(0, i).some(earlier => new RegExp(`^${quote(earlier)}$`, 'iu').test(tag))) {
                return [i, 'each tag once, compared without case'];
            }
        }
        return null;
    }

    /**
     * The tags column: a list of text (JSON text from a store, a list from a definition), held to
     * tagsProblem(). null is refused, never read as none. Mirrors Rule::asTags in Rule.php.
     */
    static asTags(value) {
        const tags = Rule.normalizeJson(value, 'tags');
        const problem = Rule.tagsProblem(tags);
        if (problem !== null) {
            const [at, why] = problem;
            throw new LogicTapcraftError(Rule.invalid('tags', tags ?? value, at === null ? why : `tag ${at + 1}: ${why}`));
        }
        return tags;
    }

    /**
     * A text column (pass, fail, warn, description, updated_by): text, trimmed, or null. Blank text and
     * the text "null" (any case) are null: a stored row's way of saying nothing. Anything that is not
     * text (a number, a boolean, a list) is refused, never turned into text. Mirrors
     * Rule::normalizeText in Rule.php.
     */
    static normalizeText(value, field) {
        if (value === null || value === undefined) return null;
        if (typeof value !== 'string') throw new LogicTapcraftError(Rule.invalid(field, value, 'text or null'));

        const normalized = Rule.trimText(value);
        return (normalized === '' || normalized.toLowerCase() === 'null') ? null : normalized;
    }

    /**
     * A message (pass, fail, warn): text as normalizeText reads it. A message the rule can be concluded
     * with is required, so an outcome always says something: fail and pass always, warn when on_fail or
     * on_pass is WARN. Mirrors Rule::message in Rule.php.
     */
    static message(value, field, required, why) {
        const text = Rule.normalizeText(value, field);
        if (required && text === null) {
            throw new LogicTapcraftError(Rule.invalid(field, value, `${why}: ${field.split('.').pop()} is required`));
        }
        return text;
    }

    /**
     * A sub-rule: an object with active (read as a parent's, true or false), sequence (its place under
     * its rule, asSubSequence()), depends (a non-empty list of strings), an operator from the catalog,
     * criteria (null allowed), on_fail and on_pass from their enums, and fail. Its messages are read and
     * required as a parent's are (message()) and kept as read. Its reactions, when it
     * has any, are held to the same structure as a parent's and normalized to a list. Other keys are
     * the adopter's and are kept. Mirrors Rule::validateSubRule in Rule.php.
     */
    static validateSubRule(sub, parent) {
        if (!Rule.isPlainObject(sub)) {
            throw new LogicTapcraftError('Each sub_rule must be an object.');
        }

        for (const key of ['active', 'sequence', 'depends', 'operator_name', 'criteria', 'on_fail', 'on_pass', 'fail']) {
            if (!(key in sub)) {
                throw new LogicTapcraftError(`sub_rule missing required key: ${key}`);
            }
        }
        // Each sub-rule is switched on or off, and ordered under its parent, on its own.
        sub.active = Rule.asActive(sub.active, 'sub_rule.active');
        sub.sequence = Rule.asSubSequence(sub.sequence, parent);

        if (!Rule.isListOfStrings(sub.depends) || !sub.depends.every(d => Rule.REFERENCE.test(d))) {
            throw new LogicTapcraftError('sub_rule.depends must be a non-empty array of data paths (source.field).');
        }
        if (!Rule.OPERATOR_ENUM.includes(sub.operator_name)) {
            throw new LogicTapcraftError(`Invalid sub_rule.operator_name value: ${Rule.jsonText(sub.operator_name)}`);
        }
        const count = Rule.valuesProblem(sub.operator_name, sub.depends.length, true);
        if (count !== null) throw new LogicTapcraftError(Rule.invalid('sub_rule.depends', sub.depends, count));
        const problem = Rule.criteriaProblem(sub.operator_name, sub.criteria, sub.depends.length);
        if (problem !== null) throw new LogicTapcraftError(Rule.invalid('sub_rule.criteria', sub.criteria, problem));
        if (!Rule.ON_FAIL_ENUM.includes(sub.on_fail)) {
            throw new LogicTapcraftError(`Invalid sub_rule.on_fail value: ${Rule.jsonText(sub.on_fail)}`);
        }
        if (!Rule.ON_PASS_ENUM.includes(sub.on_pass)) {
            throw new LogicTapcraftError(`Invalid sub_rule.on_pass value: ${Rule.jsonText(sub.on_pass)}`);
        }
        // Read as a parent's are, and required as a parent's are.
        const canWarn = sub.on_fail === 'WARN' || sub.on_pass === 'WARN';
        sub.pass = Rule.message(sub.pass ?? null, 'sub_rule.pass', true, 'a sub-rule says why it passes');
        sub.fail = Rule.message(sub.fail, 'sub_rule.fail', true, 'a sub-rule says why it fails');
        if ('warn' in sub || canWarn) {
            sub.warn = Rule.message(sub.warn ?? null, 'sub_rule.warn', canWarn, 'a sub-rule that can WARN says what it warns of');
        }
        if ('reaction' in sub && sub.reaction !== null) {
            const reactions = Rule.isPlainObject(sub.reaction) ? [sub.reaction] : sub.reaction;
            if (!Array.isArray(reactions)) {
                throw new LogicTapcraftError('sub_rule.reaction must be a reaction object or an array of them.');
            }
            reactions.forEach(reaction => Rule.validateReaction(reaction));
            sub.reaction = reactions;
        }
    }

    /**
     * A reaction: an object with action and on_condition from their enums, and ids, a non-empty list of
     * non-blank strings. readonly, hide and remove also need a scope, and their ids are element ids.
     * script and call take no scope: a script's ids hold exactly one base64 script, a call's ids are
     * handler names (HANDLER_NAME), none twice. Other keys are the adopter's
     * and are kept. Mirrors Rule::validateReaction in Rule.php.
     */
    static validateReaction(reaction) {
        if (!Rule.isPlainObject(reaction)) {
            throw new LogicTapcraftError('Each reaction must be an object.');
        }
        if (!('action' in reaction)) {
            throw new LogicTapcraftError('Reaction is missing required key: action');
        }
        const { action } = reaction;
        if (!Rule.REACTION_ACTION_ENUM.includes(action)) {
            throw new LogicTapcraftError(`Invalid reaction.action value: ${Rule.jsonText(action)}`);
        }
        if (Rule.ELEMENT_ACTION_ENUM.includes(action)) {
            if (!('scope' in reaction)) {
                throw new LogicTapcraftError('Reaction is missing required key: scope');
            }
            if (!Rule.REACTION_SCOPE_ENUM.includes(reaction.scope)) {
                throw new LogicTapcraftError(`Invalid reaction.scope value: ${Rule.jsonText(reaction.scope)}`);
            }
        } else if ('scope' in reaction) {
            throw new LogicTapcraftError(`A ${action} reaction takes no scope: scope is for readonly, hide and remove.`);
        }
        for (const key of ['on_condition', 'ids']) {
            if (!(key in reaction)) {
                throw new LogicTapcraftError(`Reaction is missing required key: ${key}`);
            }
        }
        if (!Rule.REACTION_CONDITION_ENUM.includes(reaction.on_condition)) {
            throw new LogicTapcraftError(`Invalid reaction.on_condition value: ${Rule.jsonText(reaction.on_condition)}`);
        }
        if (!Rule.isListOfStrings(reaction.ids)) {
            throw new LogicTapcraftError('reaction.ids must be a non-empty array of non-blank strings.');
        }
        if (action === 'script' && reaction.ids.length !== 1) {
            throw new LogicTapcraftError("A script reaction's ids hold exactly one base64 script.");
        }
        if (action === 'call') {
            const seen = new Set();
            for (const name of reaction.ids) {
                if (!Rule.HANDLER_NAME.test(name)) {
                    throw new LogicTapcraftError(`Invalid handler name in a call reaction: ${Rule.jsonText(name)} (a letter or _, then letters, digits, _ and .)`);
                }
                if (seen.has(name)) {
                    throw new LogicTapcraftError(`A call reaction names a handler twice: ${Rule.jsonText(name)}`);
                }
                seen.add(name);
            }
        }
    }

    /**
     * A data path: source.field[.more], letters, digits, _ and -. The grammar of target and depends,
     * and of what a criteria reference names inside its braces ("{{ policy.max_days }}").
     */
    static REFERENCE = /^[A-Za-z_][A-Za-z0-9_-]*(\.[A-Za-z0-9_-]+)+$/;

    /**
     * How many data paths (a parent's target, a sub-rule's depends) an operator reads: date_tolerance
     * two dates, a numeric sub-rule one (with criteria) or two (compared with each other; criteriaProblem
     * holds that pairing), every other operator one. A path the operator would never read is refused, not
     * left unchecked. Returns why the count is wrong, or null. Mirrors Rule::valuesProblem in Rule.php.
     *
     * @param {string}  operator
     * @param {number}  count
     * @param {boolean} subRule
     * @returns {string|null}
     */
    static valuesProblem(operator, count, subRule) {
        if (operator === 'date_tolerance') {
            return count === 2 ? null : 'date_tolerance reads two dates: ["source.from", "source.to"]';
        }
        if (subRule && operator.startsWith('num_')) {
            return count === 1 || count === 2 ? null : 'a numeric sub-rule takes one depends (with criteria) or two (compared, no criteria)';
        }
        return count === 1 ? null : `${operator} reads one data path: ["source.field"]`;
    }

    /**
     * What is wrong with an operator's criteria, or null when nothing is. The grammar is the same in
     * both ports (Rule::criteriaProblem in Rule.php has the table) and the editor's validator uses it.
     * A reference reads data: "{{ source.field }}", alone in its entry. Any other string is text the
     * author typed, dots and all ("a@b.com"); it is not empty (but a set may name "" or null, nothing), holds no {{ or }} and has no surrounding space. A
     * number for a numeric operator is a number ([180], never ["180"]); a set's entries are all
     * compared as text.
     *
     * @param {string} operator
     * @param {*} criteria
     * @param {number|null} [depends]  the sub-rule's depends count; null for a parent
     * @returns {string|null}
     */
    static criteriaProblem(operator, criteria, depends = null) {
        const isRef = (e) => { const p = referencePath(e); return p !== null && Rule.REFERENCE.test(p); };
        const braces = (e) => typeof e === 'string' && (e.includes('{{') || e.includes('}}'));
        const isNumber = (e) => typeof e === 'number' && Number.isFinite(e);
        const isText = (e) => typeof e === 'string' && Rule.trimText(e) !== '' && !braces(e) && !Rule.EDGE_SPACE.test(e);
        const isList = Array.isArray(criteria);
        const one = (...kinds) => isList && criteria.length === 1 && kinds.some(k => k(criteria[0]));
        const entryProblem = (e) => {
            // An empty value drops its rule before any operator runs, so "" could never be compared.
            if (e === '') return 'the empty text "": an empty value drops its rule, so it is never compared';
            if (referencePath(e) !== null && !isRef(e)) {
                return `a data reference names a path, {{ source.field }}: ${Rule.jsonText(e)}`;
            }
            if (braces(e) && !isRef(e)) {
                return `a data reference is written alone in its entry, "{{ source.field }}": ${Rule.jsonText(e)}`;
            }
            if (typeof e === 'string' && !isRef(e) && !isText(e)) {
                return `text has no surrounding space: ${Rule.jsonText(e)}`;
            }
            return null;
        };
        const shape = (expected) => {
            if (isList) {
                for (const e of criteria) {
                    const problem = entryProblem(e);
                    if (problem !== null) return problem;
                }
                for (const e of criteria) {
                    if (typeof e === 'string' && Rule.REFERENCE.test(e)) {
                        return `a data reference is written "{{ ${e} }}", not ${Rule.jsonText(e)}`;
                    }
                    if (isNumberText(e)) {
                        return `a number is written as a number: [${e}], not ["${e}"]`;
                    }
                }
            }
            return expected;
        };

        switch (operator) {
            case 'exists':
            case 'is_empty':
            case 'is_true':
            case 'is_false':
                return criteria === null ? null : `${operator} takes no criteria`;
            case 'num_>': case 'num_>=': case 'num_<': case 'num_<=': case 'num_=': case 'num_!=':
                if (depends === 2) {
                    return criteria === null ? null : 'two depends are compared with each other, with no criteria';
                }
                return one(isNumber, isRef) ? null : shape('one number or data reference: [180] or ["{{ policy.max_days }}"]');
            case 'days_from_today_>=':
            case 'days_from_today_<=':
            case 'day_of_month_<=':
                return one(isNumber, isRef) ? null : shape('one number of days or data reference: [10] or ["{{ policy.notice_days }}"]');
            case 'str_=':
            case 'str_!=':
                return one(isText, isRef) ? null : shape('one text or data reference: ["SICK"] or ["{{ policy.code }}"]');
            case 'regex': {
                if (!isList || criteria.length !== 1 || typeof criteria[0] !== 'string' || criteria[0] === '') {
                    return 'one pattern or data reference: ["^[A-Z]{3}$"] or ["{{ policy.code_pattern }}"]';
                }
                // A reference's pattern is read, and held to the same syntax, when the rule is evaluated.
                if (isRef(criteria[0])) return null;
                const outside = patternProblem(criteria[0]);
                return outside === null ? null : `outside the regex syntax both ports share: ${outside}`;
            }
            case 'in_set':
            case 'not_in_set':
                if (!isList) {
                    return 'a list of text, numbers, booleans, null and data references';
                }
                for (const e of criteria) {
                    if (e === null || e === '') continue; // Nothing is a member an author may name.
                    if (!isRef(e) && !isText(e) && !isNumber(e) && typeof e !== 'boolean') {
                        return entryProblem(e) ?? `each entry is text, a number, a boolean, null or a data reference: ${Rule.jsonText(e)}`;
                    }
                    if (isNumber(e) && !isTextSafeNumber(e)) {
                        return Rule.SET_NUMBER_RANGE;
                    }
                }
                return null;
            case 'between':
            case 'outside':
                // A range is a list, [lower, upper]: an object is no range.
                if (!(isList && criteria.length === 2 && criteria.every(e => isNumber(e) || isRef(e)))) return shape('[lower, upper], each a number or data reference');
                return criteria.every(isNumber) && criteria[0] > criteria[1] ? 'the lower limit comes first: [lower, upper]' : null;
            case 'date_tolerance':
                if (!(isList && (criteria.length === 1 || criteria.length === 2) && criteria.every(e => isNumber(e) || isRef(e)))) {
                    return shape('[min] or [lower, upper] days, each a number or data reference');
                }
                return criteria.length === 2 && criteria.every(isNumber) && criteria[0] > criteria[1] ? 'the lower limit comes first: [lower, upper] days' : null;
            default:
                return null;
        }
    }

    /** A JSON object: not null, not an array. */
    static isPlainObject(v) {
        return typeof v === 'object' && v !== null && !Array.isArray(v);
    }

    /** A non-empty list whose every item is a non-blank string. */
    static isListOfStrings(v) {
        return Array.isArray(v) && v.length > 0 && v.every(item => typeof item === 'string' && Rule.trimText(item) !== '');
    }

    toObject() {
        return { ...this };
    }

    /**
     * Every data path the rule reads, and where: its target, then each {{ }} reference in its criteria,
     * then for each sub-rule its depends and references, in the order written. `where` is the rule's
     * sequence ("1") or the sub-rule's ("1.3"); `as` is target, depends or criteria. A path read twice is
     * listed twice. An authoring aid: which rules read a field of the data.
     *
     * @returns {{path: string, where: string, as: string}[]}
     */
    readPaths() {
        const references = (criteria) => {
            const entries = Array.isArray(criteria) ? criteria
                : (criteria !== null && typeof criteria === 'object') ? Object.values(criteria) : [criteria];
            return entries.map(referencePath).filter(path => path !== null);
        };
        const read = [];
        const at = String(this.sequence);
        for (const path of this.target) read.push({ path, where: at, as: 'target' });
        for (const path of references(this.criteria)) read.push({ path, where: at, as: 'criteria' });
        for (const sub of this.sub_rule ?? []) {
            const subAt = String(sub.sequence);
            for (const path of sub.depends) read.push({ path, where: subAt, as: 'depends' });
            for (const path of references(sub.criteria)) read.push({ path, where: subAt, as: 'criteria' });
        }
        return read;
    }

    static fromObject(obj) {
        return new Rule(obj);
    }

}

export default Rule;
