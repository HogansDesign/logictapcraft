// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE: a working Rule Editor to take into your own app and alter as you wish (see
 * docs/getting-started/js.md).
 *
 * LogicTapcraft Rule Editor: where the business owner states, tries and switches on compliance rules.
 *
 * No dependencies. Mount it into any element of a host page; it finds the host's routes for the
 * package's EditorController (GET rules, POST save, POST history, POST delete) at the LogicTapcraft configuration's
 * endpoints.editor, so the address is set once per environment, never in page code:
 *
 *   import config from '/assets/logictapcraft.config.js';
 *   import { LogicTapcraftEditor } from '/path/to/vendor/hogansdesign/logictapcraft/public/editor/editor.js';
 *   new LogicTapcraftEditor(document.getElementById('logictapcraft-editor'), { config }).mount();
 *
 * An `endpoint` given in code is used in place of the config's. The Practice Lane (practice-lane.js)
 * mounts this editor, as it is, over the practice store.
 *
 * and load editor.css beside it. LogicTapcraft has no login: mount the page behind the host's own access
 * control. Anyone who can reach the editor can change rules and author page scripts.
 */
import Rule from '../js/Rule.js';
import { readEndpoints } from '../js/endpoints.js';
import { announce, announcer, el, modal, uid } from './dom.js';

/** 'smooth', unless the reader's system asks for less motion: then 'auto', a jump. */
const motion = () => (globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');

const OUTCOME_HELP = {
    RESTRICT: 'Blocks the action and shows the fail message.',
    WARN: 'Lets the action go ahead and shows the warn message.',
    LOG: 'Records the result only; the user sees nothing.',
    CONTINUE: 'Nothing happens; evaluation moves on.',
};

/** How each operator reads in a sentence: [phrase, does it take criteria?]. Every operator has one (editor.test.js). */
export const PHRASES = {
    'exists': ['has a value', false],
    'is_empty': ['is empty', false],
    'is_true': ['is true', false],
    'is_false': ['is false', false],
    'regex': ['matches the pattern', true],
    'num_>': ['is greater than', true],
    'num_>=': ['is at least', true],
    'num_<': ['is less than', true],
    'num_<=': ['is at most', true],
    'num_=': ['equals', true],
    'num_!=': ['does not equal', true],
    'str_=': ['is exactly', true],
    'str_!=': ['is not', true],
    'in_set': ['is one of', true],
    'not_in_set': ['is not one of', true],
    'between': ['is between', true],
    'outside': ['is outside', true],
    'date_tolerance': ['are this many days apart', true],
    'days_from_today_>=': ['is at least this many days from today', true],
    'day_of_month_<=': ['falls on or before this day of the month', true],
    'days_from_today_<=': ['is within this many days of today', true],
};

/**
 * How each operator's criteria is written: always JSON, the grammar both Rule classes enforce
 * (Rule.criteriaProblem). Data is read with "{{ source.field }}", alone in its entry; any other string
 * is text the author typed, dots and all; a number for a numeric operator is a number ([180]).
 */
const CRITERIA_FORMS = {
    none: ['', 'Not used by this operator: leave it empty.'],
    exists: ['', 'Not used: leave it empty. exists asks "is it filled in?": a field that is empty, or not in the data, is a no.'],
    boolean: ['', 'Not used: leave it empty. Reads true, false, 1, 0, "true" or "false"; anything else drops the rule, naming it. For words such as "Yes" or "Y", use str_= or in_set.'],
    empty: ['', 'Not used: leave it empty. is_empty asks "was it left empty?": a field that is not in the data is unknown, so the rule drops out.'],
    number: ['[180]', 'One number, or one value read from the data: [180] or ["{{ lender.max_amount }}"].'],
    days: ['[10]', 'One number of days, or one value read from the data: [10] or ["{{ lender.notice_days }}"].'],
    text: ['["LEASED"]', 'One text you type, dots and all, or one value read from the data: ["LEASED"], ["a@b.com"] or ["{{ lender.code }}"]. A field that holds nothing is never compared: the rule drops out, naming it.'],
    set: ['["LEASED", "FINANCED"]', 'A list of text you type, numbers, true/false and lists read from the data: ["LEASED", 3, "19.99", "{{ lender.allowed }}"]. Every entry is compared as text, so 3 and "3" match. What {{ }} reads must be a list with something in it, or the rule drops out, naming it. A field that holds nothing is never compared: the rule drops out, naming it. To ask whether a field is filled in, use exists or is_empty.'],
    range: ['[1, 5]', 'Order is important: [lower, upper], the lower limit first, each a number or a value read from the data ("{{ lender.min }}"). Caution: between includes both limits. On [1, 5], 1 and 5 pass. A range written the other way round is refused, and one that reads the other way round from the data drops the rule, naming it: it is never swapped.'],
    outside: ['[1, 5]', 'Order is important: [lower, upper], the lower limit first, each a number or a value read from the data ("{{ lender.min }}"). Caution: outside is strict. On [1, 5], 1 and 5 fail; only below 1 or above 5 passes. A range written the other way round is refused, and one that reads the other way round from the data drops the rule, naming it: it is never swapped.'],
    tolerance: ['[3]', '[min] days, or [lower, upper] days, the lower limit first; each a number or a value read from the data ("{{ lender.days }}"). Order is important: a range written the other way round is refused, and one that reads the other way round from the data drops the rule, naming it: it is never swapped.'],
    pattern: ['["[A-Z]{3}"]', 'One pattern in a list: ["[A-Z]{3}"], or one read from the data: ["{{ lender.code_pattern }}"] (held to the same syntax when the rule runs; outside it, the rule drops out, naming it). The whole value must match. Only the regex syntax both engines share is accepted: characters, ., classes such as [A-Z] and \\d \\w \\s (ASCII letters and digits), groups, (?: ), (?= ), (?! ), | and counts such as {3}. Escape a symbol with \\ to match it. It is always typed text, never read from the data.'],
};
/** Each operator's criteria form, a key of CRITERIA_FORMS: every operator names one (editor.test.js). */
export const OPERATOR_FORM = {
    exists: 'exists', is_empty: 'empty', is_true: 'boolean', is_false: 'boolean', regex: 'pattern',
    'num_>': 'number', 'num_>=': 'number', 'num_<': 'number', 'num_<=': 'number', 'num_=': 'number', 'num_!=': 'number',
    'str_=': 'text', 'str_!=': 'text', in_set: 'set', not_in_set: 'set', between: 'range', outside: 'outside', date_tolerance: 'tolerance',
    'days_from_today_>=': 'days', 'day_of_month_<=': 'days', 'days_from_today_<=': 'days',
};
const criteriaForm = (operator) => CRITERIA_FORMS[OPERATOR_FORM[operator] || 'none'];

/** Text shaped like a data path: two or more names joined by dots, each starting with a letter or _. */
const LOOKS_LIKE_A_PATH = /^[A-Za-z_]\w*(?:\.[A-Za-z_]\w*)+$/;

/**
 * A caution for criteria text that reads like a data path without its {{ }}: as typed, "lender.max_amount"
 * is compared as those very letters, never read from the data. A hint only, never a refusal: typed text
 * may hold dots on purpose (example.com). A pattern (regex) is always typed text, so it gets none.
 * value is the criteria as the form holds it (JSON text, or a sub-rule's decoded value).
 */
export function criteriaHint(value, operator) {
    const form = OPERATOR_FORM[operator];
    if (!form || ['exists', 'empty', 'boolean', 'pattern'].includes(form)) return null;
    let entries = value;
    if (typeof value === 'string') {
        try { entries = JSON.parse(value); } catch { return null; }
    }
    if (!Array.isArray(entries)) return null;
    const paths = entries.filter(e => typeof e === 'string' && LOOKS_LIKE_A_PATH.test(e.trim()));
    if (paths.length === 0) return null;
    const p = paths[0].trim();
    return `"${p}" is compared as the text you typed. To read it from the data, write "{{ ${p} }}".`;
}

/**
 * A caution for a rule placed in a type and area no other rule uses: a tap asks for a set by its type and
 * area, so a mistyped area ("APROVED") saves cleanly and never runs, and nothing logs it. A hint only,
 * never a refusal: a new area is often meant. None while the type or area is blank, and none for a saved
 * rule left where it already is (a set of one is not news). rules are the saved rules; draft the open one.
 */
export function areaHint(rules, draft) {
    const type = draft?.type ?? '';
    const area = draft?.area ?? '';
    if (String(type).trim() === '' || String(area).trim() === '') return null;
    const saved = draft.id != null ? rules.find(r => r.id === draft.id) : null;
    if (saved && saved.type === type && saved.area === area) return null;
    if (rules.some(r => r.id !== draft.id && r.type === type && r.area === area)) return null;
    return `No other rule is in ${type} · ${area}. Your app must ask for this type and area, or this rule never runs.`;
}

/**
 * A caution for a rule in a reserved set: one whose type or area starts the reserved prefix (LTC_), such as
 * the demo's. The server refuses to save into one, change one or delete one unless the config opens them;
 * this says so before the author tries. reserved is what the server answered ({prefix, editable}, or
 * nothing: no caution); rules are the saved rules; draft the open one.
 */
export function reservedHint(reserved, rules, draft) {
    const prefix = reserved?.prefix;
    if (typeof prefix !== 'string' || prefix === '' || reserved.editable === true) return null;
    const starts = (name) => typeof name === 'string' && name.startsWith(prefix);
    const saved = draft?.id != null ? rules.find(r => r.id === draft.id) : null;
    if (saved && readOnly(reserved, saved)) {
        return `${saved.type} · ${saved.area} is a reserved set (its type or area starts ${prefix}): you can read this rule here, not change it.`;
    }
    if (starts(draft?.type) || starts(draft?.area)) {
        return `A type or area that starts ${prefix} is reserved for Tapcraft's own Tap Rules: this rule can't be saved there.`;
    }
    return null;
}

/**
 * Whether a saved rule is closed to authors: it is in a reserved set (its type or area starts the prefix the
 * server named) and the server has not opened them. The editor shows such a rule, and changes nothing of it.
 */
export function readOnly(reserved, rule) {
    const prefix = reserved?.prefix;
    if (typeof prefix !== 'string' || prefix === '' || reserved.editable === true || !rule) return false;
    return [rule.type, rule.area].some(name => typeof name === 'string' && name.startsWith(prefix));
}

const READ_ONLY = 'Tapcraft\'s own Tap Rules: read only here.';

/** Stored paths as the author reads them: ["source.field"]. */
const pathsText = (paths) => (Array.isArray(paths) && paths.length ? JSON.stringify(paths) : (typeof paths === 'string' ? paths : ''));

/** What the author typed, as the server expects it: a list when it is JSON, else the text as typed (refused, saying how). */
function parsePaths(value) {
    if (Array.isArray(value)) return value;
    const text = String(value ?? '').trim();
    if (text === '') return [];
    try { return JSON.parse(text); } catch { return text; }
}

const ON_FAIL = ['RESTRICT', 'WARN', 'LOG'];
const ON_PASS = ['CONTINUE', 'WARN'];
const REACTION_ACTIONS = ['readonly', 'hide', 'remove', 'script', 'call'];
/** The actions that act on page elements by id, and so take a scope. */
const ELEMENT_ACTIONS = ['readonly', 'hide', 'remove'];
const REACTION_SCOPES = ['self', 'parent', 'closest_li'];
const ACTION_LABELS = { readonly: 'readonly (page)', hide: 'hide (page)', remove: 'remove (page)', script: 'script (page)', call: 'call (host)' };

/** What an action's ids hold: element ids, one script, or handler names. A change of kind clears them. */
const idsKind = (action) => (ELEMENT_ACTIONS.includes(action) ? 'elements' : action);

/**
 * Where a rule's reactions act, its own and its sub-rules': 'page', 'host', 'both', or null when it
 * has none. Derived for the badge, stored nowhere.
 */
function actsOn(rule) {
    const all = [...(rule.reaction || []), ...(rule.sub_rule || []).flatMap(s => s?.reaction || [])];
    const host = all.some(r => r?.action === 'call');
    const page = all.some(r => r?.action !== 'call');
    return host && page ? 'both' : host ? 'host' : page ? 'page' : null;
}
const ACTS_ON_HELP = {
    page: 'Its reactions act on the page: the browser runs them.',
    host: 'Its reactions call the host\'s handlers: the server runs them.',
    both: 'Some reactions act on the page (the browser runs them), some call the host\'s handlers (the server runs them).',
};
const REACTION_WHEN = ['on_pass', 'on_fail'];
/** The most reactions a rule, or a sub-rule, holds: RuleValidator::MOST_REACTIONS. */
const MOST_REACTIONS = 50;

/**
 * A sub-rule's criteria as typed, as the server expects it: decoded only when it starts like JSON
 * ([, { or "), as Rule reads a JSON column's text; anything else is sent as typed, so 1.50 or true
 * is never rewritten (the server refuses it, saying the operator's notation). Nothing typed is null.
 */
export function subCriteria(value) {
    const text = String(value ?? '').trim();
    if (text === '') return null;
    if (!/^[[{"]/.test(text)) return text;
    try { return JSON.parse(text); } catch { return text; }
}
/** The most characters a description holds (RuleValidator::DESCRIPTION_MAX, its column's size), counted as the save counts them. */
const DESCRIPTION_MAX = 2000;
/** A description's length as its column counts it: characters (code points), an emoji one. */
const descriptionCount = (text) => `${[...(text || '')].length.toLocaleString('en-US')} of ${DESCRIPTION_MAX.toLocaleString('en-US')} characters`;
/**
 * What the author is told of a tag Rule.tagsProblem() refuses, by its reason: RuleValidator::TAG_ERRORS's words,
 * so a tag refused as it is added reads as one the save refuses.
 */
const TAG_ERRORS = {
    'a list of tags, [] for none': 'Tags are a list of words or short phrases; leave them empty for none.',
    [`at most ${Rule.MOST_TAGS} tags`]: `A rule has at most ${Rule.MOST_TAGS} tags.`,
    'each tag is text': 'A tag is text.',
    [`each tag is 1 to ${Rule.TAG_MAX} characters`]: `A tag is 1 to ${Rule.TAG_MAX} characters.`,
    'a tag has no space at either end': 'This tag has a space at its start or end: remove it.',
    'a tag holds no line break or control character': 'A tag holds no line break or control character.',
    'each tag once, compared without case': 'This tag is already on the rule (tags compare without case: Closing is closing).',
};
/** A rule's tags as a list: none when it holds no list. */
const tagsOf = (rule) => (Array.isArray(rule?.tags) ? rule.tags : []);

/**
 * The search: it waits SEARCH_DELAY_MS after the last keystroke (Enter searches at once), and searches only once
 * SEARCH_MIN_CHARS are typed, so a list of thousands is not redrawn for every letter, nor for one or two.
 */
export const SEARCH_DELAY_MS = 150;
export const SEARCH_MIN_CHARS = 3;

/**
 * Each listed rule's text the search reads, lowercased, made once per rule. A save or a load puts a new object in
 * the list; a listed rule changes in place only its sequence, which the search does not read.
 */
const searchable = new WeakMap();
function searchTextOf(rule) {
    let text = searchable.get(rule);
    if (text === undefined) {
        text = [rule.description, tagsOf(rule).join(' '), rule.target.join(' '), rule.operator_name, rule.criteria, rule.fail, rule.pass, rule.warn, rule.area]
            .filter(Boolean).join(' ').toLowerCase();
        searchable.set(rule, text);
    }
    return text;
}
/** Under each area's title: what sequence means for the author. */
const ORDER_NOTE = 'Runs top to bottom: put the most critical first. The first RESTRICT that fails is the message the user sees; reactions run in this order.';

/**
 * A row's lists as both engines read them: a reaction, a sub-rule or a sub-rule's reaction stored as one
 * bare object is a list of one (the rule schema). Every rule the editor takes in passes through here, so
 * the list, its counts and the form see lists only; anything else is left for the save to refuse.
 */
export function asLists(rule) {
    const list = (v) => (v !== null && typeof v === 'object' && !Array.isArray(v) ? [v] : v);
    const lists = { ...rule };
    if ('reaction' in rule) lists.reaction = list(rule.reaction);
    if ('sub_rule' in rule) {
        lists.sub_rule = list(rule.sub_rule);
        if (Array.isArray(lists.sub_rule)) {
            lists.sub_rule = lists.sub_rule.map(s => (s !== null && typeof s === 'object' && 'reaction' in s ? { ...s, reaction: list(s.reaction) } : s));
        }
    }
    return lists;
}

/**
 * A copy of a rule in stored form, as its form edits it: paths and sub-rule criteria as text
 * (["source.field"], as stored), every list there, the sub-rules in the order they run.
 */
function editable(rule) {
    const lists = asLists(rule);
    // A rule without tags has none; tags that are not a list are kept, for the save to refuse.
    const draft = clone({ ...lists, sub_rule: lists.sub_rule || [], reaction: lists.reaction || [], tags: lists.tags === undefined ? [] : lists.tags });
    draft.target = pathsText(draft.target);
    draft.sub_rule.forEach(s => {
        s.depends = pathsText(s.depends);
        s.reaction = s.reaction || [];
        s.criteria = s.criteria === null || s.criteria === undefined ? '' : (typeof s.criteria === 'string' ? s.criteria : JSON.stringify(s.criteria));
    });
    draft.sub_rule = bySequence(draft.sub_rule);
    return draft;
}

function options(values, selected, labels = {}) {
    return values.map(v => el('option', { value: v, selected: v === selected }, labels[v] ?? v));
}

const clone = (value) => JSON.parse(JSON.stringify(value));

/** A new rule's form, switched off, at (type, area, sequence). */
const blankRule = (type, area, sequence) => ({
    active: 0, type, area, sequence,
    target: '', operator_name: 'exists', criteria: '', sub_rule: [], on_fail: 'WARN', on_pass: 'CONTINUE',
    reaction: [], pass: '', fail: '', warn: '', description: '', tags: [],
});

/**
 * A rule's keys as Export writes them and Import reads them, in the order of the package's
 * templates/rule_definition.json: the rule itself, as a stored row, the demo and a rule case's
 * rule_definition.json hold it.
 */
export const RULE_KEYS = Object.freeze(['active', 'type', 'area', 'sequence', 'target', 'operator_name', 'criteria',
    'on_fail', 'on_pass', 'fail', 'pass', 'warn', 'sub_rule', 'reaction', 'description', 'tags']);
/** A store's own record of a row, never part of the rule: Export leaves them out, Import sets them aside. */
const STORE_KEYS = ['id', 'created_at', 'updated_at', 'updated_by', 'student_email'];

/** A sub-rule's keys as Export writes them, in the template's order. */
const SUB_RULE_KEYS = ['active', 'sequence', 'depends', 'operator_name', 'criteria', 'on_fail', 'on_pass', 'fail', 'pass', 'warn', 'reaction'];
/** A reaction's keys as Export writes them. */
const REACTION_KEYS = ['action', 'scope', 'on_condition', 'ids'];

/** An object's keys in `order` first, those it holds of them, then any other it holds, as they came. */
function ordered(value, order) {
    if (value === null || typeof value !== 'object' || Array.isArray(value)) return value;
    const out = {};
    for (const key of [...order.filter(k => Object.hasOwn(value, k)), ...Object.keys(value).filter(k => !order.includes(k))]) {
        Object.defineProperty(out, key, { value: value[key], enumerable: true, writable: true, configurable: true });
    }
    return out;
}

const orderedReactions = (list) => (Array.isArray(list) ? list.map(r => ordered(r, REACTION_KEYS)) : list);

/**
 * A rule as Export writes it, one row of the rule table: one JSON object, RULE_KEYS in their order (a key the
 * row lacks as null); its sub-rules and reactions as lists, their keys in the template's order however the
 * store handed them back; its criteria as the JSON its text holds (`"[5]"` as `[5]`), text that is not JSON
 * (or holds one JSON string) as it is; indented four spaces, a newline at the end. Import reads it back as the same rule.
 */
export function exportRule(rule) {
    const lists = asLists(rule);
    const out = {};
    for (const key of RULE_KEYS) out[key] = lists[key] === undefined ? null : lists[key];
    // A rule with no tags has none: [], never null, which a rule refuses.
    if (lists.tags === undefined) out.tags = [];
    if (typeof out.criteria === 'string') {
        // A JSON string read out of it would come back without its quotes: only a list, object, number or yes/no.
        try {
            const value = JSON.parse(out.criteria);
            if (typeof value !== 'string' && value !== null) out.criteria = value;
        } catch { /* text as typed stays text */ }
    }
    if (Array.isArray(out.sub_rule)) {
        out.sub_rule = out.sub_rule.map(s => {
            const sub = ordered(s, SUB_RULE_KEYS);
            if (sub && typeof sub === 'object' && 'reaction' in sub) sub.reaction = orderedReactions(sub.reaction);
            return sub;
        });
    }
    out.reaction = orderedReactions(out.reaction);
    return `${JSON.stringify(out, null, 4)}\n`;
}

/** The file name Export gives a rule: TYPE-AREA-SEQUENCE.json, any character but a letter, digit, _, . or - as _. */
export function exportName(rule, version = null) {
    const name = `${rule.type}-${rule.area}-${rule.sequence}${version === null ? '' : `-version-${version}`}`;
    return `${name.replace(/[^A-Za-z0-9_.-]/gu, '_')}.json`;
}

/**
 * Reads the text of an import, one rule as Export writes it: {rule} or {error}, the error said to the author.
 * A store's own keys (id, who saved it and when) are set aside; any other key a rule does not hold is refused,
 * by name. A sub_rule or reaction held as JSON text, as a stored row holds it, is read as its
 * list; the rule's criteria is held as the text the form edits. The rule always comes in switched off.
 */
export function readImport(text) {
    let value;
    try {
        value = JSON.parse(String(text ?? ''));
    } catch (e) {
        return { error: `This is not JSON: ${e.message}` };
    }
    if (Array.isArray(value)) return { error: 'This is a list. Import one rule at a time: one JSON object, as Export writes it.' };
    if (value === null || typeof value !== 'object') return { error: 'This is not a rule. Import one rule at a time: one JSON object, as Export writes it.' };
    const keys = Object.keys(value);
    if (keys.length === 1 && keys[0] === 'rules') {
        return { error: 'This is a rule file ({"rules": [...]}). Import one rule at a time: one JSON object, as Export writes it.' };
    }
    const unknown = keys.filter(k => !RULE_KEYS.includes(k) && !STORE_KEYS.includes(k));
    if (unknown.length) {
        return { error: `It holds ${unknown.map(k => JSON.stringify(k)).join(', ')}, which a rule does not. A rule's keys: ${RULE_KEYS.join(', ')}.` };
    }
    const rule = {};
    for (const key of RULE_KEYS) if (Object.hasOwn(value, key)) rule[key] = value[key];
    for (const key of ['sub_rule', 'reaction', 'tags']) {
        if (typeof rule[key] !== 'string') continue;
        try {
            rule[key] = JSON.parse(rule[key]);
        } catch (e) {
            return { error: `Its ${key} is text that is not JSON: ${e.message}` };
        }
    }
    if (rule.criteria !== undefined && rule.criteria !== null && typeof rule.criteria !== 'string') rule.criteria = JSON.stringify(rule.criteria);
    rule.active = 0;
    const read = asLists(rule);
    const problem = notObjects(read.sub_rule, 'sub_rule', 'sub-rule')
        ?? notObjects(read.reaction, 'reaction', 'reaction')
        ?? (read.sub_rule ?? []).map(s => notObjects(s.reaction, 'sub_rule', 'reaction', ' in a sub-rule\'s reaction')).find(Boolean);
    return problem ? { error: problem } : { rule: read };
}

/** Why a rule's list can't be shown in the form, or null: it is a list of objects, or null for none. */
function notObjects(list, key, what, where = '') {
    if (list === undefined || list === null) return null;
    if (!Array.isArray(list)) return `Its ${key} holds ${JSON.stringify(list)}${where}, which is not a list of ${what}s.`;
    const wrong = list.find(v => v === null || typeof v !== 'object' || Array.isArray(v));
    return wrong === undefined ? null : `Its ${key} holds ${JSON.stringify(wrong)}${where}, which is not a ${what}: each is one JSON object.`;
}

/** Sub-rules in the order they run: by their place (5.15 runs between 5.1 and 5.2), a tie in list order. */
const bySequence = (subs) => [...subs].sort((a, b) => (Rule.subPlace(a.sequence) ?? 0) - (Rule.subPlace(b.sequence) ?? 0));

/**
 * A sub-rule's sequence as the editor shows it: as stored, padded to the places its rule's count
 * numbers them to (5.1 among nine or fewer, 5.10 among ten or more), never rounded.
 */
export function showSub(sequence, count) {
    const places = count <= 9 ? 1 : (count <= 99 ? 2 : 3);
    const [whole, fraction] = String(sequence).split('.');
    return fraction === undefined ? String(sequence) : `${whole}.${fraction.padEnd(places, '0')}`;
}

/**
 * Numbers the sub-rules as every save does (EditorController::numberSubRules()): in the order their
 * places put them, under rule `parent`, one place up to 9 sub-rules, two up to 99, three up to 999
 * (Rule.subSequence()). Returns them in that order, each renumbered in place. Left as they are while
 * the rule's sequence or any sub-rule's is not readable, for the server to refuse.
 */
export function numberSubRules(subs, parent) {
    const p = wholeNumber(parent);
    if (p === null || subs.some(s => Rule.subPlace(s?.sequence) === null)) return subs;
    const ordered = bySequence(subs);
    ordered.forEach((s, i) => { s.sequence = Rule.subSequence(p, i + 1, ordered.length); });
    return ordered;
}

/**
 * Moves the sub-rule at `index` to the place `to` (5.1 puts it first) under rule `parent`, as a move of
 * a rule does on the server: it is lifted out and the rest close up, then it takes the place typed and
 * the one there, and those after it, move one place later. A place past the end is the end. Returns the
 * sub-rules in their new order, numbered.
 */
export function placeSubRule(subs, index, to, parent) {
    const p = wholeNumber(parent);
    const moving = subs[index];
    const rest = bySequence(subs.filter((_, i) => i !== index));
    if (p === null) return subs;
    // The rest closed up, numbered as they will be once it is back among them.
    const places = rest.map((_, i) => Rule.subPlace(Rule.subSequence(p, i + 1, subs.length)));
    const at = places.findIndex(place => place >= Rule.subPlace(to));
    rest.splice(at < 0 ? rest.length : at, 0, moving);
    rest.forEach((s, i) => { s.sequence = Rule.subSequence(p, i + 1, rest.length); });
    return rest;
}

/**
 * A sub-rule's place as the author types it: a decimal whose whole part is its rule's sequence, then 1
 * to 3 digits, not all 0 ("5.1"; spaces around it are ignored). Returns { to }, the number, or
 * { error }: a sub-rule stays under its rule, so another rule's number before the point is refused.
 */
export function readSubSequence(text, parent) {
    const p = wholeNumber(parent);
    const m = /^\s*([0-9]+)\.([0-9]{1,3})\s*$/.exec(String(text));
    if (m && Number(m[1]) !== p) return { error: `A sub-rule stays under its rule: type ${p ?? 'N'}.N.` };
    if (!m || /^0+$/.test(m[2])) return { error: `Type its place as ${p ?? 'N'}.1: its rule's sequence, a point, then 1 to 3 digits.` };
    return { to: Number(`${p}.${m[2]}`) };
}

/**
 * Where a save from the form will put the rule, and the rules it will shift, worked out from the loaded
 * list as the server does it (RuleRepositoryInterface::place() with make_room): the rule is lifted out,
 * its old set and its new one close up (1 … n, no gap), then it is placed. Kept in its place when its
 * place did not change (its rank among the rest: 1, 3, 7, the one at 3 is second); else at the place
 * typed, counted in the closed-up set, the rest from there one place later; a place past the end is the
 * end. Returns { to, past, shifts, full }: past true when the place typed was past the end; shifts as
 * [{ id, type, area, from, to }] in the order they will run; full true when the rule would join a set
 * that already holds Rule.MOST_RULES rules (a new rule, or one moved in from another set), which the
 * server refuses. The server's answer is the final word: the loaded list may be behind the store.
 */
export function previewMove(draft, rules) {
    const typed = wholeNumber(draft.sequence);
    if (typed === null || !draft.type || !draft.area) return { to: typed, past: false, shifts: [], full: false };
    const previous = draft.id ? rules.find(r => r.id === draft.id) : null;
    const setOf = (type, area) => rules.filter(r => r.id !== draft.id && r.type === type && r.area === area).sort((a, b) => a.sequence - b.sequence);
    const set = setOf(draft.type, draft.area);
    const samePlace = previous && previous.type === draft.type && previous.area === draft.area && Number(previous.sequence) === typed;
    const to = samePlace ? 1 + set.filter(r => Number(r.sequence) < typed).length : Math.min(typed, set.length + 1);
    const after = new Map(set.map((r, i) => [r, i + 1 < to ? i + 1 : i + 2]));
    if (previous && (previous.type !== draft.type || previous.area !== draft.area)) setOf(previous.type, previous.area).forEach((r, i) => after.set(r, i + 1));
    const shifts = [...after].filter(([r, seq]) => Number(r.sequence) !== seq)
        .map(([r, seq]) => ({ id: r.id, type: r.type, area: r.area, from: Number(r.sequence), to: seq }))
        .sort((a, b) => a.type.localeCompare(b.type) || a.area.localeCompare(b.area) || a.to - b.to);
    const joins = !previous || previous.type !== draft.type || previous.area !== draft.area;
    return { to, past: !samePlace && typed > to, shifts, full: joins && set.length >= Rule.MOST_RULES };
}

/** A full set, in the server's words (Numbering::refuseFullSet()). */
const fullSetText = (type, area) => `${type} · ${area} already holds ${Rule.MOST_RULES} rules, the most a tap may have: a rule can join it only once one leaves.`;

/** Removes the sub-rule at `index` under rule `parent`; the rest close up and are numbered. */
export function removeSubRule(subs, index, parent) {
    return numberSubRules(subs.filter((_, i) => i !== index), parent);
}

/** "rule 12 (2 → 3), rule 15 (3 → 4)": the rules the server moved. */
const shiftedText = (shifted) => shifted.map(m => `rule ${m.id} (${m.from} → ${m.to})`).join(', ');

/** A whole number of 1 or more, as the server reads one (a number, or digit text), or null. */
function wholeNumber(v) {
    const n = Number.isInteger(v) ? v : (typeof v === 'string' && /^[0-9]+$/.test(v) ? Number(v) : null);
    return n !== null && n >= 1 ? n : null;
}

/**
 * Numbers the rule's sub-rules as the server does (EditorController::numberSubRules()), in place, and
 * returns each one renumbered, with the server's message, in the order they will run. The rule's own
 * place is the server's to keep (place()): the preview beside Save shows where it will go.
 */
export function renumber(rule) {
    const moves = [];
    const subs = Array.isArray(rule.sub_rule) ? rule.sub_rule : [];
    const before = new Map(subs.map(s => [s, s?.sequence]));
    for (const s of numberSubRules(subs, rule.sequence)) {
        const from = before.get(s);
        if (Rule.subPlace(from) !== null && Rule.place(Number(from)) !== Rule.place(s.sequence)) {
            moves.push({ field: `sub_rule.${subs.indexOf(s)}.sequence`, from: Number(from), to: s.sequence, message: `Sub-rule ${Number(from)} is saved as ${s.sequence}.` });
        }
    }
    return moves;
}

function isAscii(text) {
    return /^[\x00-\x7F]*$/.test(text);
}

/**
 * Why a reaction script would not parse, or null when it does. The browser compiles it as the engine
 * will (new Function('sources', code)) and never calls it. Only a SyntaxError refuses it: what the
 * script does is its author's. A page whose CSP blocks new Function cannot check it here.
 */
function scriptSyntaxProblem(code) {
    try {
        new Function('sources', code);
        return null;
    } catch (err) {
        return err?.name === 'SyntaxError' ? `The script does not parse: ${err.message}` : null;
    }
}

/** The script of a script reaction, or null when there is none yet or ids[0] is not base64. */
function decodeScript(stored) {
    if (typeof stored !== 'string' || stored.trim() === '') return null;
    try {
        return atob(stored);
    } catch {
        return null;
    }
}

/**
 * The Import dialog: one rule as JSON, pasted or read from a file chosen, read by readImport(). Refused text
 * is said in the dialog, which stays open; a rule read is handed to onRead(rule, name) (name: the file's, or
 * null when pasted), and the dialog closes once onRead answers true (a promise of it too). The editor's
 * Import and the Practice Lane's both open it.
 *
 * @param {{title?: string, help?: string, action?: string, onRead: function(object, (string|null)): (boolean|Promise<boolean>|Promise<{error: string}>), returnTo?: function(): ?HTMLElement}} options
 *        onRead may answer {error} instead of false: the error is said in the dialog; returnTo, where the focus goes on
 *        closing when what opened the dialog is gone (modal()'s)
 */
export function importDialog({ title = 'Import a rule', help = 'One rule as JSON, as Export writes it: its sub-rules and reactions ride with it. Paste it, or choose its file. It comes in switched off and unsaved: nothing is stored until you save.',
    action = 'Load into the form', onRead, returnTo = null }) {
    let name = null;
    const area = el('textarea', { class: 'ltc-code', spellcheck: 'false', 'aria-label': 'The rule as JSON',
        placeholder: '{ "active": 0, "type": "STATUS", "area": "APPROVED", "sequence": 1, … }', oninput: () => { name = null; } });
    const problem = el('span', { class: 'ltc-error ltc-import-problem', role: 'alert' });
    const file = el('input', { class: 'ltc-import-file', type: 'file', accept: '.json,application/json', 'aria-label': 'A rule file',
        onchange: async (e) => {
            const chosen = e.target.files?.[0];
            if (!chosen) return;
            problem.textContent = '';
            try {
                area.value = await chosen.text();
                name = chosen.name;
            } catch (e) {
                problem.textContent = `${chosen.name} could not be read: ${e.message}`;
            }
        } });
    modal(title, el('div', { class: 'ltc-modal-body' }, el('p', { class: 'ltc-help-text' }, help), file, area, problem), (close) => {
        const go = el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: async () => {
            problem.textContent = '';
            const read = readImport(area.value);
            if (read.error) {
                problem.textContent = read.error;
                return;
            }
            go.disabled = true;
            try {
                const done = await onRead(read.rule, name);
                if (done === true) close();
                else if (done?.error) problem.textContent = done.error;
            } catch (e) {
                // Whatever went wrong is said here: a press that does nothing and says nothing is never the answer.
                problem.textContent = `This rule could not be imported: ${e.message}`;
            } finally {
                go.disabled = false;
            }
        } }, action);
        return [go, el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Cancel')];
    }, { wide: true, returnTo });
}

export class LogicTapcraftEditor {
    /**
     * @param {HTMLElement} root
     * @param {{config?: object, endpoint?: string, title?: string, fetchOptions?: RequestInit, onRules?: function(Array<object>): void, rule?: number|null}} options
     *        config: the LogicTapcraft configuration, whose endpoints.editor is where the routes are;
     *        endpoint: an address given in code, used in place of the config's; onRules: called with the
     *        rules each time the list changes (loaded, a save, a delete); rule: a rule's id to show once the
     *        rules are loaded (see show()), as a link to one rule asks, the Rule Hits report's for one
     */
    constructor(root, { config, endpoint, title = 'Rule Manager', heading = 2, fetchOptions = {}, onRules = () => {}, rule = null } = {}) {
        if (!root) throw new Error('LogicTapcraftEditor: a root element is required.');
        const endpoints = config?.endpoints === undefined ? {} : readEndpoints(config.endpoints);
        const configured = endpoints.editor;
        const address = endpoint ?? configured;
        if (!address) throw new Error('LogicTapcraftEditor: no endpoint: set endpoints.editor in the Tapcraft config, or pass endpoint.');
        this.root = root;
        this.endpoint = address.replace(/\/$/, '');
        this.title = title;
        if (![1, 2, 3, 4].includes(heading)) throw new Error(`Invalid heading: ${JSON.stringify(heading)} (the title's level, 1 to 4)`);
        if (rule !== null && !(Number.isInteger(rule) && rule > 0)) throw new Error(`Invalid rule: ${JSON.stringify(rule)} (a rule's id, a whole number above 0)`);
        this.startRule = rule;
        // The title's level; a set's heading is one below it, an open rule's two (the new rule's form one).
        this.heading = heading;
        this.fetchOptions = fetchOptions;
        this.onRules = onRules;
        this.rules = [];
        this.operators = [];
        this.reserved = null;   // the reserved sets the server named ({prefix, editable}), or null
        this.keepsHistory = false; // whether the store keeps each rule's history (the server says, with the rules)
        this.deploys = false;   // whether the server has the rule cache, so Deploy and Re-Deploy are offered (it says, with the rules)
        this.history = null;    // the open rule's history, once asked for: {entries, at, stash}; see renderHistory()
        this.refusals = [];     // the danger toasts of saves refused, until one succeeds
        this.loaded = null;     // the version Load this version put in the form, unsaved: {version}, until Save or Cancel
        // No rule is listed until the author narrows the list (a search, a type, an area or a tag); then every
        // rule that matches, switched on or off.
        this.filter = { text: '', type: '', area: '', tag: '' };
        this.kept = new Set(); // ids the author just saved: kept in view, whatever the filters, until they change
        this.searchTimer = null; // the redraw a keystroke in the search box has put off: see searchSoon()
        this.openId = null;     // id of the rule being edited, 'new', or null
        this.switched = new Map(); // how many switches of each rule are still being saved, by its id
        this.wanted = null;     // the rule to open once its switch is saved: see open()
        this.draft = null;      // working copy of the open rule
        this.errors = {};       // field path => message, from the server
        this.moved = new Map(); // rule id => "3 → 4": what the last save or delete moved, shown on its row
        this.left = null;       // {type, area, id}: the set the last save moved a rule out of, or a delete took it from
        this.notice = null;     // the lines of the "Sequences re-numbered" notice over the list, until dismissed
        this.subWas = new Map(); // sub-rule (in the draft) => its sequence when the rule was opened
        this.subOpen = new Set(); // the open rule's sub-rules unfolded in the form (folded by default)
        this.aboutOpen = false; // the open rule's Description and tags section unfolded (folded by default)
        this.tagTyped = '';     // what the tag box holds, not yet a tag: kept through a redraw, added by a save
        this.tagRefused = null; // why it can't be added, once it was tried
        this.dirty = false;
    }

    /**
     * Draws the editor and loads its rules. Mounted again, it reloads: its toasts container and its
     * unsaved-changes guard are added to the page once, whatever the number of mounts.
     */
    async mount() {
        this.root.classList.add('ltc-editor');
        this.root.replaceChildren(el('p', { class: 'ltc-muted', role: 'status' }, 'Loading rules...'));
        if (!this.toasts?.isConnected) {
            this.toasts = el('div', { class: 'ltc-toasts' });
            document.body.append(this.toasts);
        }
        // The announcer exists before its first line, so a screen reader is listening when that line comes.
        announcer();
        if (!this.guarded) {
            this.guarded = true;
            window.addEventListener('beforeunload', (e) => {
                if (this.dirty) e.preventDefault();
            });
            // A press in the form, from the mouse or Enter going down to its click or submit: a redraw asked for in between waits.
            this.root.addEventListener('mousedown', (e) => {
                this.pressing = Boolean(e.target.closest('.ltc-form')) && Boolean(e.target.closest('button, a, summary, label, input'));
            }, true);
            this.root.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.closest('.ltc-form input')) this.pressing = true; }, true);
            const released = () => { if (this.pressing) setTimeout(() => { this.pressing = false; this.settle(); }, 0); };
            for (const up of ['mouseup', 'keyup']) window.addEventListener(up, released, true);
        }
        const loaded = await this.load();
        if (loaded.ok && this.startRule !== null) this.show(this.startRule);
    }

    /**
     * Shows one rule: the list narrowed to its type and area, its form open. A rule not in the store is said in a
     * toast, the list left as it was. Answers whether it was shown.
     */
    show(id) {
        const rule = this.rules.find(r => r.id === id);
        if (!rule) {
            this.toast(`Rule ${id} is not in this store: it may have been deleted.`, 'warning');
            return false;
        }
        this.showSet(rule.type, rule.area);
        this.open(id);
        return this.openId === id;
    }

    // ---------------------------------------------------------------- data

    async request(method, action, body) {
        // The host's fetchOptions add to the request; its headers are merged, and the JSON ones always
        // stay (the server refuses a POST that isn't labelled JSON). Method and body are the editor's.
        const { headers: extra, ...options } = this.fetchOptions || {};
        const headers = new Headers(extra);
        headers.set('Content-Type', 'application/json');
        headers.set('Accept', 'application/json');
        let response;
        try {
            response = await fetch(`${this.endpoint}/${action}`, {
                ...options,
                method,
                headers,
                body: body === undefined ? undefined : JSON.stringify(body),
            });
        } catch (err) {
            return { status: 0, body: { error: `The editor could not reach the server (${err.message}).` } };
        }
        let data;
        try {
            data = await response.json();
        } catch {
            return { status: response.status, body: { error: `The server answered ${response.status} without JSON.` } };
        }
        // Every answer is a JSON object. Anything else (null, a list, a bare value) is no answer, even a
        // 200: status 0, as an unreachable server is, so no caller reads a rule from it.
        if (data === null || typeof data !== 'object' || Array.isArray(data)) {
            return { status: 0, body: { error: `The server answered ${response.status} without a JSON object.` } };
        }
        return { status: response.status, body: data };
    }

    /**
     * Reads the store's rules and operators and shows them: {ok: true}, or {ok: false, error}, the error
     * said on the page in the list's place.
     */
    async load() {
        const { status, body } = await this.request('GET', 'rules');
        if (status !== 200) {
            const error = body.error || 'The rules could not be loaded.';
            this.root.replaceChildren(el('div', { class: 'ltc-alert ltc-alert-danger', role: 'alert' }, error));
            return { ok: false, error };
        }
        this.rules = body.rules.map(asLists);
        this.operators = body.operators;
        this.reserved = body.reserved ?? null;
        this.keepsHistory = body.history === true;
        this.deploys = body.deploy === true;
        this.render();
        this.onRules(this.rules);
        return { ok: true };
    }

    /**
     * Forgets the open rule, its unsaved changes dropped without asking, and what the last save or delete
     * moved: for a host that has replaced the store's rules, before it calls load().
     */
    forget() {
        this.history = null;
        this.loaded = null;
        this.openId = null;
        this.draft = null;
        this.dirty = false;
        this.errors = {};
        this.sequenceTyped = false;
        this.subWas = new Map();
        this.subOpen = new Set();
        this.moved = new Map();
        this.notice = null;
        this.clearTag();
    }

    operator(name) {
        return this.operators.find(o => o.name === name);
    }

    areas() {
        return [...new Set(this.rules.map(r => r.area))].sort();
    }

    /** The types in use (free text), for the filter and the field's suggestions. */
    types() {
        return [...new Set(this.rules.map(r => r.type).filter(Boolean))].sort();
    }

    // ---------------------------------------------------------------- page

    render() {
        this.cancelSearch();
        // replaceChildren() writes a null as the text "null", so the closed panels are left out, not passed.
        this.keepFocus(() => this.root.replaceChildren(...[
            this.renderHeader(),
            this.openId === 'new' ? this.renderEditor() : null,
            this.renderGroups(),
        ].filter(Boolean)));
    }

    /**
     * Draws again without losing the keyboard's place: the control that had the focus, found again by what it is
     * (its rule, its kind, its field or name, its place among its likes), takes it back. Gone (a form closed,
     * a button no longer offered), its rule's summary takes it, or else + New rule. A redraw that placed the
     * focus itself keeps its own choice.
     */
    keepFocus(redraw) {
        const at = document.activeElement;
        const was = at && at !== document.body && this.root.contains(at) ? this.place(at) : null;
        redraw();
        if (was === null) return;
        const now = document.activeElement;
        if (now && now !== document.body && this.root.contains(now)) return;
        const reach = this.focusables();
        const find = (place) => (place ? reach.filter(n => this.focusKey(n) === place.key)[place.nth] ?? null : null);
        const same = reach.filter(n => this.focusKey(n) === was.key);
        const back = same[Math.min(was.nth, same.length - 1)]
            // Gone (a tag or a reaction removed, History opened), what came after it takes the focus, or else what came before.
            ?? find(was.next)
            ?? find(was.previous)
            ?? [...this.root.querySelectorAll('.ltc-rule')].find(n => n.dataset.rule === was.owner)?.querySelector('.ltc-summary')
            ?? this.root.querySelector('.ltc-header .ltc-btn-primary');
        back?.focus();
    }

    /** What the keyboard can reach in the editor, in page order. */
    focusables() {
        return [...this.root.querySelectorAll('a[href], button, input, select, textarea, summary')].filter(n => !n.disabled && !n.hidden);
    }

    /** The rule a control belongs to: its row's id, 'new' in the new rule's form, '' in the header. */
    ownerOf(node) {
        return node.closest('.ltc-rule')?.dataset.rule ?? (node.closest('.ltc-form') ? 'new' : '');
    }

    /** A control by what it is, never by the node: its rule, its kind, and its field, its name or its classes. */
    focusKey(node) {
        const what = node.dataset.path || node.getAttribute('aria-label')
            || [...node.classList].filter(c => c !== 'ltc-invalid').join('.') || node.textContent.trim();
        return `${this.ownerOf(node)}|${node.tagName}|${node.type ?? ''}|${what}`;
    }

    /** Where a control is: its key, how many controls of the same key come before it, and its rule. */
    place(node, near = true) {
        const key = this.focusKey(node);
        const reach = this.focusables();
        const all = reach.filter(n => this.focusKey(n) === key);
        const at = reach.indexOf(node);
        const here = { key, nth: Math.max(0, all.indexOf(node)), owner: this.ownerOf(node) };
        if (!near) return here;
        // Its neighbours, in the same rule only: the focus never jumps into another rule's controls.
        const next = reach.slice(at + 1).find(n => this.ownerOf(n) === here.owner);
        const previous = reach.slice(0, Math.max(0, at)).reverse().find(n => this.ownerOf(n) === here.owner);
        return { ...here, next: next ? this.place(next, false) : null, previous: previous ? this.place(previous, false) : null };
    }

    renderHeader() {
        const total = this.rules.length;
        const active = this.rules.filter(r => r.active).length;
        const typeSelect = el('select', { class: 'ltc-input ltc-input-sm', 'aria-label': 'Filter by type', onchange: (e) => this.setFilter({ type: e.target.value }) },
            el('option', { value: '' }, 'All types'), options(this.types(), this.filter.type));
        const areaSelect = el('select', { class: 'ltc-input ltc-input-sm', 'aria-label': 'Filter by area', onchange: (e) => this.setFilter({ area: e.target.value }) },
            el('option', { value: '' }, 'All areas'), options(this.areas(), this.filter.area));
        const search = el('input', {
            class: 'ltc-input ltc-input-sm ltc-search', type: 'search', placeholder: 'Descriptions, tags, targets, messages',
            value: this.filter.text, 'aria-label': 'Search rules',
            oninput: (e) => this.searchSoon(e.target.value),
            onkeydown: (e) => { if (e.key === 'Enter') this.searchNow(); },
        });
        return el('header', { class: 'ltc-header' },
            el('div', { class: 'ltc-title-row' },
                el('div', {},
                    el(`h${this.heading}`, { class: 'ltc-title' }, this.title),
                    el('p', { class: 'ltc-muted ltc-lead' },
                        `${total} rule${total === 1 ? '' : 's'}, ${active} active.`)),
                el('div', { class: 'ltc-actions' },
                    // Offered only when the server has the rule cache: every tap's rules, as saved, for its next evaluation.
                    this.deploys ? el('button', { class: 'ltc-btn ltc-btn-deploy ltc-redeploy', type: 'button',
                        title: 'Re-Deploy: every tap\'s rules, as saved, are read by the tap\'s next evaluation', onclick: () => this.confirmDeploy(null) }, 'Re-Deploy') : null,
                    el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: () => this.open('new') }, '+ New rule'))),
            el('div', { class: 'ltc-toolbar', role: 'search', 'aria-label': 'Find rules' },
                search, typeSelect, areaSelect,
                this.filter.tag ? el('button', { class: 'ltc-rule-tag ltc-tag-filter', type: 'button', title: 'Clear the tag',
                    'aria-label': `Clear the tag ${this.filter.tag}`,
                    onclick: () => this.setFilter({ tag: '' }) }, `Tag: ${this.filter.tag} `, el('span', { 'aria-hidden': 'true' }, '×')) : null),
        );
    }

    renderGroupsOnly() {
        this.cancelSearch();
        const current = this.root.querySelector('.ltc-groups');
        if (current) this.keepFocus(() => current.replaceWith(this.renderGroups()));
    }

    /**
     * Changes the filters and redraws: the whole page, or (while the search is typed in) the list alone, so the
     * search box keeps its focus. What was kept in view after a save or a switch goes with the change.
     */
    setFilter(changes, whole = true) {
        Object.assign(this.filter, changes);
        this.kept = new Set();
        if (whole) this.render(); else this.renderGroupsOnly();
        announce(this.shownText());
    }

    /** What the list shows after a filter changes, in words for a screen reader: the count, or why there is none. */
    shownText() {
        if (!this.narrowed()) return this.root.querySelector('.ltc-empty')?.textContent ?? '';
        const n = this.visibleRules().length;
        return n === 0 ? 'No rules match.' : `${n} rule${n === 1 ? '' : 's'} shown.`;
    }

    /**
     * The search box's text, kept at once (a redraw meanwhile shows it); the list is redrawn SEARCH_DELAY_MS after
     * the last keystroke, and only when what it shows changes: a search under SEARCH_MIN_CHARS is no search.
     */
    searchSoon(text) {
        const was = this.searchView();
        this.filter.text = text;
        if (this.searchView() === was) return;
        this.cancelSearch();
        this.searchTimer = setTimeout(() => this.setFilter({}, false), SEARCH_DELAY_MS);
    }

    /** The redraw put off, now (Enter in the search box). */
    searchNow() {
        if (this.searchTimer === null) return;
        this.setFilter({}, false);
    }

    cancelSearch() {
        clearTimeout(this.searchTimer);
        this.searchTimer = null;
    }

    /** The search, lowercased, once it has SEARCH_MIN_CHARS (spaces around it aside); until then ''. */
    searchText() {
        const text = this.filter.text.trim().toLowerCase();
        return text.length >= SEARCH_MIN_CHARS ? text : '';
    }

    /** What the search box changes in the list: its search, or that a search too short to run is typed. */
    searchView() {
        return this.searchText() || (this.filter.text.trim() ? 'short' : '');
    }

    /** Lists one tap's rules, as choosing its type and area does: for a host that puts the author there (an import). */
    showSet(type, area) {
        this.setFilter({ text: '', tag: '', type, area });
    }

    /** Whether the author has narrowed the list: a search, a type, an area or a tag. Until then no rule is listed. */
    narrowed() {
        return Boolean(this.searchText() || this.filter.type || this.filter.area || this.filter.tag);
    }

    visibleRules() {
        if (!this.narrowed()) return this.rules.filter(r => this.kept.has(r.id));
        const text = this.searchText();
        // A tag is matched whole, without case, as a rule's tags are told apart.
        const tag = this.filter.tag.toLowerCase();
        return this.rules.filter(r => this.kept.has(r.id) || (
            (!this.filter.type || r.type === this.filter.type)
            && (!this.filter.area || r.area === this.filter.area)
            && (!tag || tagsOf(r).some(t => t.toLowerCase() === tag))
            && (!text || searchTextOf(r).includes(text))));
    }

    /** A rule's tags as chips: each shows every rule that has it. */
    renderTagChips(rule) {
        const tags = tagsOf(rule);
        return tags.map(tag => el('button', {
            class: 'ltc-rule-tag', type: 'button', title: `Show every rule tagged ${tag}`,
            onclick: () => this.setFilter({ tag }),
        }, tag));
    }

    renderGroups() {
        const rules = this.visibleRules();
        if (rules.length === 0) {
            return el('div', { class: 'ltc-groups' }, el('p', { class: 'ltc-empty' },
                this.rules.length === 0 ? 'No rules yet. Start with "+ New rule".'
                    : !this.narrowed() ? (this.filter.text.trim()
                        ? `Type at least ${SEARCH_MIN_CHARS} characters to search, or choose a type or an area.`
                        : 'Search, or choose a type or an area, to see its rules.')
                        : 'No rules match.'));
        }
        const groups = new Map();
        const notice = this.notice ? el('div', { class: 'ltc-alert ltc-alert-info ltc-renumbered', role: 'status' },
            el('div', { class: 'ltc-row-between' },
                el('strong', {}, 'Sequences re-numbered'),
                el('button', { class: 'ltc-link', type: 'button', onclick: () => { this.notice = null; this.moved = new Map(); this.render(); } }, 'Dismiss')),
            el('ul', {}, this.notice.map(line => el('li', {}, line)))) : null;
        for (const rule of rules) {
            const key = `${rule.type} · ${rule.area}`;
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(rule);
        }
        // The set a rule just left (moved out by a save, or deleted): read as it was kept until it is deployed, so its
        // Deploy is offered here, where no form is open for it.
        const left = this.left && this.deploys ? el('div', { class: 'ltc-alert ltc-alert-info ltc-left-set', role: 'status' },
            el('p', {}, `${this.left.type} · ${this.left.area}, the set rule ${this.left.id} left, is read as it was kept until it is deployed.`),
            el('div', { class: 'ltc-actions' },
                el('button', { class: 'ltc-btn ltc-btn-deploy', type: 'button', onclick: () => this.confirmDeploy(this.left) }, `Deploy ${this.left.type} · ${this.left.area}`),
                el('button', { class: 'ltc-link', type: 'button', onclick: () => { this.left = null; this.render(); } }, 'Dismiss'))) : null;
        return el('div', { class: 'ltc-groups' }, notice, left,
            [...groups].map(([key, list]) => {
                const heading = uid();
                return el('section', { class: 'ltc-group', 'aria-labelledby': heading },
                el(`h${this.heading + 1}`, { class: 'ltc-group-title', id: heading }, key, el('span', { class: 'ltc-count' }, `${list.length}`, el('span', { class: 'ltc-visually-hidden' }, ` rule${list.length === 1 ? '' : 's'}`)),
                    readOnly(this.reserved, list[0]) ? el('span', { class: 'ltc-tag ltc-reserved', title: `Its type or area starts ${this.reserved.prefix}: one of Tapcraft's own sets, shown, never changed here.` }, 'read only') : null),
                el('p', { class: 'ltc-order-note' }, ORDER_NOTE),
                el('ol', { class: 'ltc-rules' }, list.map(rule => this.renderRule(rule))));
            }));
    }

    renderRule(rule) {
        const open = this.openId === rule.id;
        const subCount = (rule.sub_rule || []).length;
        const reactionCount = (rule.reaction || []).length + (rule.sub_rule || []).reduce((n, s) => n + (s.reaction || []).length, 0);
        const moved = this.moved.get(rule.id);
        // Open, the row's switch is the form's Active: both change the draft, and Save stores it. While an
        // earlier version is shown, the row keeps the author's own draft, and its switch waits.
        const draft = open ? (this.history?.stash?.draft ?? this.draft) : null;
        const on = draft ? Boolean(Number(draft.active)) : Boolean(rule.active);
        const reserved = readOnly(this.reserved, rule);
        const waits = open && this.browsing();
        const locked = reserved || waits;
        const row = el('li', { class: `ltc-rule${on ? '' : ' ltc-inactive'}${open ? ' ltc-open' : ''}${moved ? ' ltc-just-moved' : ''}`, dataset: { rule: String(rule.id) }, inert: open && this.waiting() },
            // The whole row opens and closes the rule; its own controls (the switch, a tag, the summary) answer for themselves.
            el('div', { class: 'ltc-rule-row', title: open ? 'Close this rule' : 'Open this rule',
                onclick: (e) => { if (!e.target.closest('button, label, input, select, a')) this.open(open ? null : rule.id); } },
                el('span', { class: 'ltc-seq', title: 'Sequence: where it runs in this area, top to bottom' }, rule.sequence),
                el('label', { class: 'ltc-switch', title: reserved ? `${on ? 'Active' : 'Inactive'}. ${READ_ONLY}` : waits ? `${on ? 'Active' : 'Inactive'}. Back to current to change it.` : `${on ? 'Active: switch off' : 'Inactive: switch on'}${open ? ' (saved with the rule)' : ''}` },
                    el('input', { type: 'checkbox', checked: on, 'aria-label': `Rule ${rule.sequence} active (${rule.type} · ${rule.area})`, disabled: locked,
                        onchange: (e) => (open ? this.setDraftActive(e.target.checked) : this.toggleActive(rule, e.target.checked)) }),
                    el('span', { class: 'ltc-slider' })),
                // Why the rule exists leads (the whole description on hover), what it checks under it; its tags
                // fill the row's middle.
                el('button', { class: `ltc-summary${rule.description ? ' ltc-described' : ''}`, type: 'button', 'aria-expanded': String(open),
                    title: rule.description || undefined, onclick: () => this.open(open ? null : rule.id) },
                    rule.description ? el('span', { class: 'ltc-desc-line' }, rule.description.split('\n')[0]) : null,
                    el('span', { class: 'ltc-sentence' }, this.sentence(rule))),
                el('span', { class: 'ltc-rule-tags' }, this.renderTagChips(rule)),
                el('span', { class: 'ltc-tags' },
                    moved ? el('span', { class: 'ltc-moved', title: 'Moved by the last change' }, moved) : null,
                    on ? null : el('span', { class: 'ltc-off' }, 'off · never evaluated'),
                    subCount ? el('span', { class: 'ltc-tag', title: 'Sub-rules' }, `${subCount} sub-rule${subCount > 1 ? 's' : ''}`) : null,
                    reactionCount ? el('span', { class: 'ltc-tag', title: `Reactions. ${ACTS_ON_HELP[actsOn(rule)]}` }, `${reactionCount} reaction${reactionCount > 1 ? 's' : ''} · ${actsOn(rule)}`) : null,
                    !rule.operator_name ? el('span', { class: 'ltc-tag ltc-tag-danger', title: 'The operator row is missing from the catalog' }, 'operator missing') : null,
                    el('span', { class: `ltc-badge ltc-badge-${rule.on_fail.toLowerCase()}`, title: OUTCOME_HELP[rule.on_fail] }, rule.on_fail))),
            subCount && !open ? this.renderSubOutline(rule) : null,
        );
        if (open) row.append(this.renderEditor());
        return row;
    }

    /** The Sequence field, with "was 1.3" beside its box when the sub-rule moved since the rule was opened. */
    withWas(sub, field) {
        if (this.subMoved(sub)) {
            const box = field.querySelector('input');
            const wrap = el('span', { class: 'ltc-seq-box' });
            box.replaceWith(wrap);
            wrap.append(box, el('span', { class: 'ltc-moved', title: 'Re-numbered: not saved yet' }, `was ${this.shown(this.subWas.get(sub))}`));
        }
        return field;
    }

    /** A sub-rule's sequence as the open rule's count shows it (showSub()). */
    shown(sequence) {
        return showSub(sequence, this.draft?.sub_rule.length ?? 0);
    }

    /** True for a sub-rule whose place changed since the rule was opened (compared in thousandths). */
    subMoved(sub) {
        const was = this.subWas.get(sub);
        return Rule.subPlace(was) !== null && Rule.subPlace(sub.sequence) !== null && Rule.place(was) !== Rule.place(sub.sequence);
    }

    /** The open rule's sub-rules whose place changed since it was opened, as "Sub-rule 5.3 → 5.1", in the order they now run. */
    subMoves() {
        if (!this.draft) return [];
        return this.draft.sub_rule.filter(s => this.subMoved(s)).map(s => `Sub-rule ${this.shown(this.subWas.get(s))} → ${this.shown(s.sequence)}`);
    }

    /** The rule's sub-rules under it, in the order they run, each by its own sequence: 2.1, 2.2, …. */
    renderSubOutline(rule) {
        return el('ol', { class: 'ltc-subs' }, bySequence(rule.sub_rule).map(sub => {
            const off = !Number(sub.active);
            const at = showSub(sub.sequence, rule.sub_rule.length);
            return el('li', { class: `ltc-sub-row${off ? ' ltc-inactive' : ''}` },
                el('span', { class: 'ltc-seq', title: `Sub-rule ${at}: where it runs under rule ${rule.sequence}` }, at),
                this.subSwitch(!off, rule.active, (on) => this.toggleSubActive(rule, sub, on), readOnly(this.reserved, rule), `Sub-rule ${at} active`),
                el('button', { class: 'ltc-summary', type: 'button', onclick: () => this.open(rule.id) },
                    el('span', { class: 'ltc-sentence' }, this.sentence({ target: sub.depends, operator_name: sub.operator_name, criteria: sub.criteria }))),
                el('span', { class: 'ltc-tags' },
                    off && rule.active ? el('span', { class: 'ltc-off' }, 'off · passes by default, never evaluated') : null,
                    el('span', { class: `ltc-badge ltc-badge-${String(sub.on_fail).toLowerCase()}`, title: OUTCOME_HELP[sub.on_fail] }, sub.on_fail)));
        }));
    }

    /** "If request.start has a value: otherwise RESTRICT." in plain words. */
    sentence(rule) {
        const [phrase, takesCriteria] = PHRASES[rule.operator_name] || [rule.operator_name || '(no operator)', true];
        const criteria = takesCriteria ? this.asWritten(rule.criteria) : '';
        const targets = this.asWritten(rule.target);
        return el('span', {}, 'Check that ', el('code', {}, targets || '(no target)'), ` ${phrase}`,
            criteria ? [' ', el('code', {}, criteria)] : null);
    }

    /** A column as the author writes it: stored text as it is, a stored list or object as its JSON. */
    asWritten(value) {
        if (value === null || value === undefined || value === '') return '';
        if (typeof value === 'string') return value.trim();
        if (Array.isArray(value) && value.length === 0) return '';
        return JSON.stringify(value);
    }

    // ---------------------------------------------------------------- editing

    /** Opens a rule's form: a saved rule by its id, 'new' for the new-rule form, null to close. */
    open(id) {
        // A save or a delete still on its way closes the form it came from: no other rule opens under it.
        if (this.waiting()) {
            this.toast('One moment: the last save or delete has not been answered yet.', 'warning');
            return;
        }
        // Its switch in the list is still being saved: the form would hold the rule as it was before, and its Save
        // put the switch back. It opens once the answer is in (saveSwitch()).
        this.wanted = this.switched.has(id) ? id : null;
        if (this.wanted !== null) {
            this.toast(`Rule ${id} opens as soon as its switch is saved.`);
            return;
        }
        if (this.dirty && !window.confirm('Discard the unsaved changes to this rule?')) return;
        this.history = null;
        this.loaded = null;
        this.subWas = new Map();
        this.subOpen = new Set();
        this.aboutOpen = false;
        this.clearTag();
        this.errors = {};
        this.dirty = false;
        this.openId = id;
        this.sequenceTyped = false;
        if (id === 'new') {
            const type = this.filter.type || 'STATUS';
            const area = this.filter.area || '';
            // At the end of its type and area: max(sequence) + 1, following them until a number is typed.
            this.draft = blankRule(type, area, this.endOf(type, area));
        } else if (id !== null) {
            this.draft = editable(this.rules.find(r => r.id === id));
            for (const s of this.draft.sub_rule) this.subWas.set(s, s.sequence);
        } else {
            this.draft = null;
        }
        this.render();
        if (id !== null) this.root.querySelector('.ltc-form')?.scrollIntoView({ behavior: motion(), block: 'nearest' });
    }

    change(mutator) {
        mutator(this.draft);
        this.dirty = true;
        // Unsaved: Save turns on its side and back until it is pressed, or Cancel is.
        this.root.querySelector('.ltc-form')?.classList.add('ltc-dirty');
        // What a save will move follows the typing: the notice beside Save is redrawn on its own.
        this.root.querySelector('.ltc-save-preview')?.replaceWith(this.renderPreview());
    }

    /**
     * Beside Save: "Sequences will renumber on save:", every rule and sub-rule the save will move. It
     * cannot be dismissed: saving or cancelling ends it. An empty placeholder when nothing will move.
     */
    renderPreview() {
        const d = this.draft;
        const lines = [];
        if (d) {
            const { to, past: pastEnd, shifts, full } = previewMove(d, this.rules);
            const previous = d.id ? this.rules.find(r => r.id === d.id) : null;
            const where = (m) => (m.type === d.type && m.area === d.area ? '' : ` in ${m.type} · ${m.area}`);
            const otherSet = previous && (previous.type !== d.type || previous.area !== d.area);
            const typed = wholeNumber(d.sequence);
            if (shifts.length || otherSet || pastEnd || (previous && typed !== null && Number(previous.sequence) !== to)) {
                const past = pastEnd ? ` (${typed} is past the end)` : '';
                lines.push(previous ? `This rule: ${previous.sequence} → ${to}${otherSet ? ` in ${d.type} · ${d.area}` : ''}${past}` : `This rule: at ${to}${past}`);
            }
            lines.push(...shifts.map(m => `Rule ${m.id}: ${m.from} → ${m.to}${where(m)}`), ...this.subMoves());
            if (full) {
                return el('div', { class: 'ltc-save-preview ltc-alert ltc-alert-danger', role: 'status' }, fullSetText(d.type, d.area));
            }
        }
        if (lines.length === 0) return el('div', { class: 'ltc-save-preview', hidden: true });
        return el('div', { class: 'ltc-save-preview ltc-alert ltc-alert-info ltc-renumbered', role: 'status' },
            el('strong', {}, 'Sequences will renumber on save:'),
            el('ul', {}, lines.map(line => el('li', {}, line))));
    }

    /**
     * The Description and tags section: folded by default to its title and a glimpse (the description's first
     * line, the tag count); unfolded while the author keeps it open, or while the save names a problem in it.
     */
    renderAbout(d, description, counter, locked) {
        const erred = Object.keys(this.errors).some(k => k === 'description' || k === 'tags' || k.startsWith('tags.'));
        const section = el('details', { class: 'ltc-fieldset ltc-section ltc-about', open: this.aboutOpen || erred },
            el('summary', { class: 'ltc-section-head' },
                el('span', { class: 'ltc-section-title' }, 'Description and tags'),
                el('span', { class: 'ltc-section-glimpse' }, this.aboutGlimpse(d))),
            this.field('In plain words', 'description', description),
            el('div', { class: 'ltc-row-between' }, counter,
                el('button', { class: 'ltc-link', type: 'button', onclick: () => this.descriptionModal() }, 'Open a larger editor')),
            this.tagsField(d, locked));
        section.addEventListener('toggle', () => { this.aboutOpen = section.open; });
        return section;
    }

    /** The folded section's glimpse: the description's first line, then the tag count. */
    aboutGlimpse(d) {
        const first = String(d.description || '').trim().split('\n')[0];
        const tags = tagsOf(d).length;
        return [first || 'No description yet', tags ? `${tags} tag${tags === 1 ? '' : 's'}` : null].filter(Boolean).join(' · ');
    }

    /** The tag box emptied: with the changes it was typed among, or once its tag is on the rule. */
    clearTag() {
        this.tagTyped = '';
        this.tagRefused = null;
    }

    /**
     * Puts what the tag box holds on the rule. False when the rule would refuse it (Rule.tagsProblem()): it stays
     * in the box, tagRefused saying why in the save's words. An empty box has nothing to add.
     */
    takeTag() {
        const tag = this.tagTyped.trim();
        const tags = tagsOf(this.draft);
        const problem = tag === '' ? null : Rule.tagsProblem([...tags, tag]);
        if (problem !== null) {
            this.tagRefused = TAG_ERRORS[problem[1]];
            return false;
        }
        this.clearTag();
        if (tag !== '') this.change((d) => { d.tags = [...tags, tag]; });
        return true;
    }

    /**
     * The rule's tags: a chip for each, removed by its ×, and a box that adds one on Enter, a comma or leaving it. A
     * tag the rule would refuse is not added: it stays in the box, and says why.
     */
    tagsField(d, locked) {
        const typed = locked ? '' : this.tagTyped;
        const refused = locked ? null : this.tagRefused;
        const errors = Object.keys(this.errors).filter(k => k === 'tags' || k.startsWith('tags.'));
        // Drawn with its reason already in it, it is read with the box, never said again as an alert.
        const said = el('span', { class: 'ltc-error', role: refused === null ? 'alert' : null, hidden: refused === null, id: uid() }, refused);
        const helpId = uid();
        const mark = () => {
            const invalid = errors.length > 0 || this.tagRefused !== null;
            entry.classList.toggle('ltc-invalid', invalid);
            if (invalid) entry.setAttribute('aria-invalid', 'true'); else entry.removeAttribute('aria-invalid');
        };
        const chip = (tag, i) => el('span', { class: `ltc-rule-tag${this.errors[`tags.${i}`] ? ' ltc-invalid' : ''}` }, tag,
            locked ? null : el('button', { class: 'ltc-tag-remove', type: 'button', 'aria-label': `Remove the tag ${tag}`,
                onclick: () => {
                    this.tagRefused = null;
                    this.change(() => { d.tags = tagsOf(d).filter((_, j) => j !== i); });
                    this.refreshForm();
                } }, '×'));
        // The tag is drawn in place, the form never redrawn: the press that left the box still finds its button.
        const add = () => {
            const before = tagsOf(d).length;
            if (!this.takeTag()) {
                said.textContent = this.tagRefused;
                said.hidden = false;
            } else {
                entry.value = '';
                tagsOf(d).slice(before).forEach((tag, i) => entry.before(chip(tag, before + i)));
                if (tagsOf(d).length > 0) entry.placeholder = 'Add another';
                this.root.querySelector('.ltc-about .ltc-section-glimpse').textContent = this.aboutGlimpse(d);
            }
            mark();
        };
        const entry = el('input', {
            class: 'ltc-input ltc-tag-entry', type: 'text', value: typed, 'aria-label': 'Add a tag', disabled: locked,
            'aria-describedby': `${said.id} ${helpId}`,
            placeholder: tagsOf(d).length ? 'Add another' : 'Add a tag, then Enter',
            oninput: () => {
                this.change(() => { this.tagTyped = entry.value; });
                this.tagRefused = null;
                said.hidden = true;
                said.setAttribute('role', 'alert');
                mark();
            },
            onkeydown: (e) => {
                if (e.key !== 'Enter' && e.key !== ',') return;
                e.preventDefault();
                add();
            },
            onchange: add,
        });
        mark();
        return el('div', { class: 'ltc-field', dataset: { path: 'tags' } },
            el('span', { class: 'ltc-label' }, 'Tags'),
            el('div', { class: 'ltc-tag-box', role: 'group', 'aria-label': 'Tags' }, tagsOf(d).map(chip), entry),
            el('span', { class: 'ltc-help-text', id: helpId }, `Words or short phrases to find the rule by (Closing, tax value): up to ${Rule.MOST_TAGS}, each up to ${Rule.TAG_MAX} characters. In the list, a tag shows every rule that has it.`),
            said,
            errors.map(k => el('span', { class: 'ltc-error' }, k === 'tags' ? this.errors[k] : `${tagsOf(d)[Number(k.slice(5))] ?? ''}: ${this.errors[k]}`)));
    }

    /** A labelled field bound to a draft value. path is the server's error key ("sub_rule.0.fail"). */
    field(label, path, control, help) {
        const error = this.errors[path];
        const helpId = help ? uid() : null;
        const errorId = error ? uid() : null;
        if (error) {
            control.classList.add('ltc-invalid');
            control.setAttribute('aria-invalid', 'true');
        }
        // The error first, then the help: what is wrong is said before how the field is written.
        const said = [errorId, helpId].filter(Boolean).join(' ');
        if (said) control.setAttribute('aria-describedby', said);
        control.dataset.path = path;
        return el('label', { class: 'ltc-field' },
            el('span', { class: 'ltc-label' }, label),
            control,
            help ? el('span', { class: 'ltc-help-text', id: helpId }, help) : null,
            error ? el('span', { class: 'ltc-error', id: errorId }, error) : null);
    }

    text(value, onInput, attrs = {}) {
        return el('input', { class: 'ltc-input', type: 'text', value: value ?? '', ...attrs, oninput: (e) => this.change(() => onInput(e.target.value)) });
    }

    /** A message's box: one line, where Enter saves; a message that holds a line break, which one line would drop, has a taller one. */
    message(value, onInput, attrs) {
        if (!/[\r\n]/.test(value ?? '')) return this.text(value, onInput, attrs);
        return el('textarea', { class: 'ltc-input ltc-textarea', rows: 2, ...attrs, oninput: (e) => this.change(() => onInput(e.target.value)) }, value);
    }

    select(values, value, onChange, labels) {
        return el('select', { class: 'ltc-input', onchange: (e) => { this.change(() => onChange(e.target.value)); this.refreshForm(); } }, options(values, value, labels));
    }

    /** Re-renders the open form in place (after a change that alters other fields' hints or requirements). */
    refreshForm() {
        this.unsettled = false;
        const form = this.root.querySelector('.ltc-form');
        if (form) this.keepFocus(() => form.replaceWith(this.renderEditor()));
    }

    /**
     * Redraws the form after a typed value is in (its change event). Pressing a button is what ends the typing:
     * redrawn at once, the button would be replaced under the mouse and its click lost, so the redraw waits for
     * the press to finish, and for a save that press sent.
     */
    settle(ask = this.unsettled) {
        this.unsettled = ask;
        if (ask && !this.pressing && !this.waiting()) this.refreshForm();
    }

    operatorSelect(value, onChange) {
        const byKind = new Map();
        for (const o of this.operators) {
            if (!byKind.has(o.type)) byKind.set(o.type, []);
            byKind.get(o.type).push(o);
        }
        return el('select', { class: 'ltc-input', onchange: (e) => { this.change(() => onChange(e.target.value)); this.refreshForm(); } },
            [...byKind].map(([kind, list]) => el('optgroup', { label: kind },
                list.map(o => el('option', { value: o.name, selected: o.name === value }, `${o.name}  ·  ${(PHRASES[o.name] || [''])[0]}`)))));
    }

    /**
     * Data paths as they are stored and as authors write them: ["source.field"], or ["a.b", "c.d"] for
     * more than one. Each path walks the data the way JavaScript walks an object.
     */
    pathsField(text, onChange, path, label = 'Data paths') {
        const help = uid();
        const error = this.errors[path] ? uid() : null;
        return el('div', { class: 'ltc-paths', dataset: { path } },
            el('input', { class: 'ltc-input ltc-mono', type: 'text', value: text ?? '', placeholder: '["source.field"]', 'aria-label': label,
                'aria-invalid': error ? 'true' : null, 'aria-describedby': [error, help].filter(Boolean).join(' '),
                oninput: (e) => this.change(() => onChange(e.target.value)) }),
            el('span', { class: 'ltc-help-text', id: help }, 'Written ["source.field"]; for more than one, ["a.b", "c.d"].'),
            error ? el('span', { class: 'ltc-error', id: error }, this.errors[path]) : null);
    }

    /**
     * The criteria input, its operator's help, and criteriaHint()'s caution, kept current as the author
     * types (the field is not re-rendered while it has the focus).
     */
    criteriaField(holder, path, operatorName) {
        const hint = el('span', { class: 'ltc-help-text ltc-warning ltc-criteria-hint', role: 'status' }, criteriaHint(holder.criteria, operatorName) ?? '');
        const input = this.text(holder.criteria, v => { holder.criteria = v; hint.textContent = criteriaHint(v, operatorName) ?? ''; },
            { class: 'ltc-input ltc-mono', placeholder: criteriaForm(operatorName)[0] || 'Not used by this operator' });
        const field = this.field('Criteria', path, input, criteriaForm(operatorName)[1]);
        field.insertBefore(hint, input.nextSibling);
        return field;
    }

    outcomeFields(target, prefix) {
        const warnNeeded = target.on_fail === 'WARN' || target.on_pass === 'WARN';
        return el('div', { class: 'ltc-grid ltc-grid-2' },
            this.field('When the check fails', `${prefix}on_fail`, this.select(ON_FAIL, target.on_fail, v => { target.on_fail = v; }), OUTCOME_HELP[target.on_fail]),
            this.field('When the check passes', `${prefix}on_pass`, this.select(ON_PASS, target.on_pass || 'CONTINUE', v => { target.on_pass = v; }), OUTCOME_HELP[target.on_pass || 'CONTINUE']),
            this.field('Fail message (required)', `${prefix}fail`, this.message(target.fail, v => { target.fail = v; }, { placeholder: 'What the user sees when this check fails' })),
            this.field(warnNeeded ? 'Warn message (required)' : 'Warn message', `${prefix}warn`, this.message(target.warn, v => { target.warn = v; }, { placeholder: warnNeeded ? 'Required for a WARN outcome' : 'Used by a WARN outcome' })),
            this.field('Pass message (required)', `${prefix}pass`, this.message(target.pass, v => { target.pass = v; }, { placeholder: 'What the user sees when this check passes' })));
    }

    renderEditor() {
        const d = this.draft;
        const op = this.operator(d.operator_name);
        const isNew = this.openId === 'new';
        const errorCount = Object.keys(this.errors).length;
        // A saved rule in a reserved set is shown, never changed: every control that would change it is off;
        // so is an earlier version, while its history is browsed.
        const reservedLock = !isNew && readOnly(this.reserved, this.rules.find(r => r.id === d.id));
        const browsing = this.browsing();
        const locked = reservedLock || browsing;

        const description = el('textarea', { class: 'ltc-input ltc-textarea', rows: 3, placeholder: 'Why this rule exists, what it protects, and who asked for it.',
            oninput: (e) => { this.change(() => { d.description = e.target.value; }); counter.textContent = descriptionCount(e.target.value); } }, d.description || '');
        const counter = el('span', { class: 'ltc-help-text' }, descriptionCount(d.description));
        // reservedHint()'s caution, or else areaHint()'s, kept current as the type or area is typed; a
        // read-only rule says so once, at the top.
        const hint = () => (locked ? '' : reservedHint(this.reserved, this.rules, d) ?? areaHint(this.rules, d) ?? '');
        const placeHint = el('span', { class: 'ltc-help-text ltc-warning ltc-area-hint', role: 'status' }, hint());
        const placed = () => { this.followEnd(); placeHint.textContent = hint(); };

        const heading = uid();
        const deleteWhy = el('span', { class: 'ltc-visually-hidden', id: uid() }, 'Switch the rule off before deleting it.');
        const form = el('form', { class: `ltc-form${locked ? ' ltc-read-only' : ''}${this.dirty && !browsing ? ' ltc-dirty' : ''}`, 'aria-labelledby': heading, novalidate: true, inert: this.waiting(), onsubmit: (e) => { e.preventDefault(); if (!locked) this.save(); } },
            // Export and Import in the head's upper right corner, out of the sections' way.
            el('div', { class: 'ltc-form-head' },
                el(`h${Math.min(6, this.heading + (isNew ? 1 : 2))}`, { id: heading, tabindex: -1 }, isNew ? 'New rule' : `Rule ${d.id}`),
                el('span', { class: 'ltc-preview' }, this.sentence(d)),
                this.renderTransfer(isNew, reservedLock)),
            reservedLock ? el('div', { class: 'ltc-alert ltc-alert-info ltc-read-only-note', role: 'status' }, reservedHint(this.reserved, this.rules, d)) : null,
            !isNew && this.keepsHistory ? this.renderHistory(reservedLock) : null,
            // "rule" is an error about the rule as a whole (no one field): it is shown here, in full.
            errorCount ? el('div', { class: 'ltc-alert ltc-alert-danger ltc-error-count', tabindex: -1 }, `${errorCount} thing${errorCount > 1 ? 's' : ''} to fix before this rule can be saved.`,
                this.errors.rule ? el('div', { class: 'ltc-error' }, this.errors.rule) : null) : null,

            // Why the rule exists and its tags first (under the count of what to fix, when there is any): folded to one
            // line until the author opens it, or a save finds a problem in it.
            this.renderAbout(d, description, counter, locked),

            el('fieldset', { class: 'ltc-fieldset' }, el('legend', {}, 'Where it applies'),
                el('div', { class: 'ltc-grid ltc-grid-4' },
                    this.field('Type', 'type', this.text(d.type, v => { d.type = v; placed(); }, { list: 'ltc-types', placeholder: 'e.g. STATUS' }), 'A grouping your app asks for, with the area.'),
                    this.field('Area', 'area', this.text(d.area, v => { d.area = v; placed(); }, { list: 'ltc-areas', placeholder: 'e.g. APPROVED' }), 'The status, action or screen it guards.'),
                    this.field('Sequence', 'sequence', el('input', { class: 'ltc-input', type: 'number', min: 1, max: Rule.MOST_RULES, step: 1, value: d.sequence,
                        required: true,
                        oninput: (e) => { this.sequenceTyped = true; this.change(() => { d.sequence = e.target.value === '' ? '' : Number(e.target.value); }); },
                        // The sub-rules are named by it (4.1, 4.2): renamed once the number is in.
                        // Its sub-rules are named by it (4.1, 4.2): renamed with it once the number is in.
                        onchange: () => {
                            const parent = wholeNumber(d.sequence);
                            if (parent !== null) this.change(() => { d.sub_rule = numberSubRules(d.sub_rule.map(s => (Rule.subPlace(s.sequence) === null ? s : Object.assign(s, { sequence: Rule.underParent(s.sequence, parent) }))), parent); });
                            this.settle(true);
                        } }), 'Where it runs in the area, top to bottom: most critical first. Typing a number another rule uses moves that rule, and those after it, one place later.'),
                    el('div', { class: 'ltc-field' }, el('span', { class: 'ltc-label', 'aria-hidden': 'true' }, 'Active'),
                        el('label', { class: 'ltc-switch' },
                            el('input', { type: 'checkbox', checked: Boolean(Number(d.active)), 'aria-label': 'Active', onchange: (e) => this.setDraftActive(e.target.checked) }),
                            el('span', { class: 'ltc-slider' })),
                        el('span', { class: 'ltc-help-text' }, 'Leave off until it is ready. Off, none of its sub-rules runs either.'))),
                placeHint,
                el('datalist', { id: 'ltc-areas' }, this.areas().map(a => el('option', { value: a }))),
                el('datalist', { id: 'ltc-types' }, this.types().map(t => el('option', { value: t })))),

            el('fieldset', { class: 'ltc-fieldset' }, el('legend', {}, 'The check'),
                el('div', { class: 'ltc-grid ltc-grid-3' },
                    el('div', { class: 'ltc-field' }, el('span', { class: 'ltc-label', 'aria-hidden': 'true' }, 'Target data'),
                        this.pathsField(d.target, v => { d.target = v; }, 'target', 'Target data')),
                    this.field('Operator', 'operator_name', this.operatorSelect(d.operator_name, v => { d.operator_name = v; }), op?.description || ''),
                    this.criteriaField(d, 'criteria', d.operator_name))),

            el('fieldset', { class: 'ltc-fieldset' }, el('legend', {}, 'What happens'), this.outcomeFields(d, '')),

            el('fieldset', { class: 'ltc-fieldset' }, el('legend', {}, `Sub-rules (${d.sub_rule.length})`),
                el('p', { class: 'ltc-help-text' }, 'They run only when the check above passes.'),
                d.sub_rule.length && !Number(d.active) ? el('p', { class: 'ltc-help-text' }, 'The rule is off, so none of them runs. Each keeps its own switch for when the rule is on.') : null,
                this.errors.sub_rule ? el('span', { class: 'ltc-error' }, this.errors.sub_rule) : null,
                d.sub_rule.map((sub, i) => this.renderSubRule(sub, i)),
                el('button', { class: 'ltc-btn ltc-btn-sm', type: 'button', onclick: () => {
                    // Switched off, as a new rule is, after every sub-rule there is, all numbered (ten or more take two places).
                    const parent = wholeNumber(d.sequence);
                    const next = parent === null ? '' : Rule.subSequence(parent, d.sub_rule.length + 1, d.sub_rule.length + 1);
                    const added = { active: 0, sequence: next, depends: '', operator_name: 'exists', criteria: '', on_fail: 'WARN', on_pass: 'CONTINUE', fail: '', pass: '', warn: '', reaction: [] };
                    this.subOpen.add(added);
                    this.change(() => d.sub_rule.push(added));
                    this.change(() => { d.sub_rule = numberSubRules(d.sub_rule, d.sequence); });
                    this.refreshForm();
                } }, '+ Add a sub-rule')),

            el('fieldset', { class: 'ltc-fieldset' }, el('legend', {}, `Reactions (${d.reaction.length})${actsOn(d) ? ` · acts on: ${actsOn(d)}` : ''}`),
                this.renderReactions(d.reaction, 'reaction')),

            browsing ? null : this.renderPreview(),
            // A version loaded from the history, or an imported rule, is unsaved until Save: said here, beside
            // Save, until it is saved or cancelled.
            this.loaded && !browsing ? this.renderLoaded(isNew) : null,
            // A rule that is read here (a reserved set's, an earlier version on show) has Close alone: no Save
            // or Delete that could only be pressed in vain.
            el('div', { class: 'ltc-form-actions' },
                locked ? null : el('button', { class: 'ltc-btn ltc-btn-primary ltc-save', type: 'submit', title: 'Save: store this rule. Unsaved changes keep this button turning' }, 'Save'),
                // Unsaved changes are asked about first (open()). Closed while browsing, the author's own draft comes back before that.
                el('button', { class: 'ltc-btn ltc-keep', type: 'button', onclick: () => {
                    if (this.browsing()) { this.backToCurrent(); this.open(null); return; }
                    this.open(null);
                } }, locked ? 'Close' : 'Cancel'),
                // Deploy changes no rule, so a read-only rule has it too: its set, as saved, to the next evaluation. Hidden
                // while the history is stepped through: an earlier version on show is never what would be deployed.
                isNew || !this.deploys || browsing ? null : el('button', { class: 'ltc-btn ltc-btn-deploy ltc-deploy', type: 'button',
                    title: `Deploy: ${d.type} · ${d.area}, as saved, is read by its next evaluation`, onclick: () => this.confirmDeploy(this.rules.find(r => r.id === d.id) ?? d) }, 'Deploy'),
                isNew || locked ? null : el('button', { class: 'ltc-btn ltc-btn-danger ltc-push-right', type: 'button', disabled: Boolean(d.active),
                    title: d.active ? 'Switch the rule off before deleting it' : null, 'aria-describedby': d.active ? deleteWhy.id : null,
                    onclick: () => this.confirmDelete() }, 'Delete'),
                d.active && !isNew && !locked ? deleteWhy : null),
            // Who changed it last, at the form's foot: read when wanted, never in the way.
            isNew ? null : el('p', { class: 'ltc-muted ltc-meta' }, `Last changed by ${d.updated_by || 'unknown'} · ${d.updated_at || ''}`),
        );
        if (locked) {
            // What reads stays: folding a sub-rule open, a script's view, Close. What would change it goes.
            for (const control of form.querySelectorAll('input, select, textarea, button')) {
                if (!control.matches('.ltc-fold, .ltc-keep, .ltc-deploy, .ltc-script-view, .ltc-history-nav, .ltc-export')) control.disabled = true;
            }
        }
        return form;
    }

    // ---------------------------------------------------------------- history

    /** Whether the form shows an earlier version of the open rule, read only, while its history is browsed. */
    browsing() {
        return Boolean(this.history?.stash);
    }

    /**
     * The open rule's history bar. Closed, a History button; open, its versions, oldest first (the first as
     * first saved, the last the rule as it stands), stepped through with Older and Newer. An earlier version
     * fills the form, read only; Load this version puts it in the form as unsaved changes, for Save to store.
     */
    renderHistory(reservedLock) {
        const h = this.history;
        // Closed, the bar is not drawn: its History button sits in the head's corner (renderTransfer()).
        if (!h) return null;
        const n = h.entries.length;
        if (n === 0) {
            return el('div', { class: 'ltc-history', role: 'status' },
                el('span', { class: 'ltc-help-text' }, 'No history is kept for this rule yet: it starts with its next save.'));
        }
        const entry = h.entries[h.at];
        const last = h.at === n - 1;
        const what = last ? `the rule as it stands${this.dirty ? ', with your unsaved changes' : ''}`
            : entry.kind === 'origin' ? 'as first saved' : 'an earlier version';
        return el('div', { class: `ltc-history${last ? '' : ' ltc-history-past'}`, role: 'group', 'aria-label': 'History' },
            el('div', { class: 'ltc-history-steps' },
                // On the oldest version there is nothing older: no button, as Newer on the newest.
                h.at === 0 ? null : el('button', { class: 'ltc-btn ltc-btn-sm ltc-history-nav', type: 'button', onclick: () => this.step(h.at - 1) }, el('span', { 'aria-hidden': 'true' }, '◀ '), 'Older'),
                el('span', { class: 'ltc-history-at', role: 'status' },
                    `Version ${h.at + 1} of ${n}, ${what} · saved by ${entry.rule.updated_by || 'unknown'}${entry.rule.updated_at ? ` · ${entry.rule.updated_at}` : ''}`),
                // On the newest version there is nothing newer: no button, never one pressed in vain.
                last ? null : el('button', { class: 'ltc-btn ltc-btn-sm ltc-history-nav', type: 'button', onclick: () => this.step(h.at + 1) }, 'Newer', el('span', { 'aria-hidden': 'true' }, ' ▶'))),
            last ? null : el('p', { class: 'ltc-help-text' }, `Version ${h.at + 1}, read only. The rule as it stands is version ${n}.`),
            last ? null : el('div', { class: 'ltc-history-actions' },
                el('button', { class: 'ltc-btn ltc-btn-sm ltc-history-nav', type: 'button', onclick: () => this.backToCurrent() }, 'Back to current'),
                el('button', { class: 'ltc-btn ltc-btn-sm ltc-btn-primary ltc-history-nav ltc-history-load', type: 'button', disabled: Boolean(reservedLock),
                    title: reservedLock ? 'A rule in a reserved set is read here, not changed.' : null, onclick: () => this.loadVersion() }, 'Load this version')));
    }

    /** Asks the server for the open rule's history and opens the bar at the rule as it stands. */
    async openHistory() {
        const d = this.draft;
        const answer = await this.once('history', () => this.request('POST', 'history', { id: d.id }));
        if (answer === null || this.draft !== d) return; // a second press, or the rule closed meanwhile
        const { status, body } = answer;
        if (status !== 200 || !Array.isArray(body.history)) {
            this.toast(body.error || `The history could not be read (${status}).`, 'danger');
            return;
        }
        this.history = { entries: body.history, at: body.history.length - 1, stash: null };
        this.refreshForm();
    }

    /**
     * Shows version `to` (an index into the history). The author's own draft, unsaved changes and all, is
     * kept aside while an earlier version is shown, and comes back at the newest.
     */
    step(to) {
        this.stepTo(to);
        const h = this.history;
        if (h) announce(`Version ${h.at + 1} of ${h.entries.length}.`);
    }

    stepTo(to) {
        const h = this.history;
        if (!h || to < 0 || to >= h.entries.length) return;
        if (to === h.entries.length - 1) {
            this.backToCurrent();
            return;
        }
        h.stash ??= { draft: this.draft, subWas: this.subWas, subOpen: this.subOpen, errors: this.errors };
        h.at = to;
        this.draft = editable(h.entries[to].rule);
        this.subWas = new Map();
        this.subOpen = new Set();
        this.errors = {};
        this.render();
    }

    /** Back to the author's own draft, as it was before the history was browsed. */
    backToCurrent() {
        const h = this.history;
        if (!h) return;
        if (h.stash) {
            ({ draft: this.draft, subWas: this.subWas, subOpen: this.subOpen, errors: this.errors } = h.stash);
            h.stash = null;
        }
        h.at = h.entries.length - 1;
        this.render();
    }

    /**
     * The version shown becomes the form's: unsaved changes to the rule, which Save stores as any edit (the
     * version it replaces becomes a revision, so this too can be undone). Its id and the record of who last
     * changed it stay the rule's own. Unsaved changes already in the form are asked about first. Beside Save, a
     * notice says it is loaded, not saved, until Save or Cancel.
     */
    loadVersion() {
        const h = this.history;
        if (!h?.stash) return;
        if (this.dirty && !window.confirm('Replace your unsaved changes with this version?')) return;
        const version = this.draft;
        const current = h.stash.draft;
        for (const key of ['id', 'created_at', 'updated_at', 'updated_by']) version[key] = current[key];
        this.loaded = { version: h.at + 1 };
        this.history = null;
        this.clearTag();
        this.dirty = true;
        this.render();
        this.root.querySelector('.ltc-loaded-note')?.scrollIntoView({ behavior: motion(), block: 'nearest' });
    }

    /** Above Save: what was loaded into the form, a history version or an imported rule, and that it is not saved. */
    renderLoaded(isNew) {
        const save = el('strong', {}, 'Save');
        const cancel = el('strong', {}, 'Cancel');
        const said = this.loaded.version !== undefined
            ? [`Version ${this.loaded.version} is loaded, not saved. `, save, ' brings it back; ', cancel, ' leaves the rule as it is.']
            : [`${this.loaded.imported ?? 'The pasted rule'} is imported, switched off, not saved. `, save,
                isNew ? ' adds it; ' : ' stores it as this rule; ', cancel, isNew ? ' leaves nothing behind.' : ' leaves the rule as it is.'];
        return el('div', { class: 'ltc-alert ltc-alert-info ltc-loaded-note', role: 'status' }, ...said);
    }

    // ---------------------------------------------------------------- export and import

    /**
     * Export and Import, under the form's head. Export downloads the rule as saved (or, while its history is
     * browsed, the version on show) as JSON; a new rule has none. Import loads a rule from JSON into the form,
     * switched off and unsaved; never into a rule that is read only.
     */
    renderTransfer(isNew, reservedLock) {
        return el('div', { class: 'ltc-transfer' },
            // History first, left of Export, while its bar is closed: a store that keeps none shows no button.
            !isNew && this.keepsHistory && !this.history ? el('button', { class: 'ltc-btn ltc-btn-sm ltc-history-nav ltc-history-open', type: 'button',
                title: 'Its earlier versions: step back through them, and bring one back.', onclick: () => this.openHistory() }, 'History') : null,
            isNew ? null : el('button', { class: 'ltc-btn ltc-btn-sm ltc-export', type: 'button', title: 'Export downloads the rule as saved, as JSON.', onclick: () => this.exportShown() }, 'Export'),
            el('button', { class: 'ltc-btn ltc-btn-sm ltc-import', type: 'button', disabled: Boolean(reservedLock),
                title: reservedLock ? 'A rule in a reserved set is read here, not changed.'
                    : isNew ? 'Import loads a rule from JSON into this form, switched off, for Save to add.'
                        : 'Import loads a rule from JSON into this form, switched off, for Save to store.',
                onclick: () => this.importModal() }, 'Import'));
    }

    /** Downloads the open rule as saved, or the version on show while its history is browsed. */
    exportShown() {
        const h = this.history;
        const past = this.browsing();
        const rule = past ? h.entries[h.at].rule : this.rules.find(r => r.id === this.draft.id);
        if (!rule) return;
        const name = exportName(rule, past ? h.at + 1 : null);
        this.download(name, exportRule(rule));
        this.toast(`${past ? `Version ${h.at + 1} of rule ${this.draft.id}` : `Rule ${rule.id}`} exported as ${name}.`, 'success');
    }

    /** Hands the browser a file to save: `text`, as `name`. */
    download(name, text) {
        const url = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
        const link = el('a', { href: url, download: name, hidden: true });
        document.body.append(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }

    /** Asks for the rule to import, then loads it into the form (loadImport()). */
    importModal() {
        importDialog({ onRead: (rule, name) => this.loadImport(rule, name), returnTo: () => this.root.querySelector('.ltc-form-head [tabindex="-1"]') });
    }

    /**
     * An imported rule becomes the form's, as a loaded version does: unsaved, switched off, the notice above
     * Save until Save or Cancel. An opened rule keeps its id and its record of who last changed it, so Save
     * stores the import as that rule's edit; on the new-rule form, Save adds it. Where the file names no
     * type, area or sequence, the form's stay. Unsaved changes are asked about first: false when kept.
     */
    loadImport(rule, name = null) {
        // Asked first whenever the form holds a rule: its unsaved changes, or a saved rule the import would stand in
        // for. Nothing is stored until Save, and Cancel brings the saved rule back; the new-rule form asks only
        // over what was typed into it.
        const asked = this.dirty ? 'Replace your unsaved changes with the imported rule?'
            : this.openId !== 'new' ? `Replace rule ${this.draft.id} in this form with the imported rule? Nothing is stored until you save, and Cancel brings rule ${this.draft.id} back.`
                : null;
        if (asked !== null && !window.confirm(asked)) return false;
        const current = this.draft;
        const place = { type: rule.type ?? current.type, area: rule.area ?? current.area, sequence: rule.sequence ?? current.sequence };
        const draft = editable({ ...blankRule(place.type, place.area, place.sequence), ...rule, ...place, active: 0 });
        draft.sub_rule = numberSubRules(draft.sub_rule, draft.sequence);
        if (this.openId !== 'new') for (const key of ['id', 'created_at', 'updated_at', 'updated_by']) draft[key] = current[key];
        this.draft = draft;
        if (rule.sequence !== undefined) this.sequenceTyped = true;
        this.loaded = { imported: name };
        this.history = null;
        this.clearTag();
        this.subWas = new Map();
        this.subOpen = new Set();
        this.errors = {};
        this.dirty = true;
        this.render();
        this.root.querySelector('.ltc-loaded-note')?.scrollIntoView({ behavior: motion(), block: 'nearest' });
        return true;
    }

    renderSubRule(sub, i) {
        const prefix = `sub_rule.${i}.`;
        const op = this.operator(sub.operator_name);
        const open = this.subOpen.has(sub);
        const fold = () => { if (!this.subOpen.delete(sub)) this.subOpen.add(sub); this.refreshForm(); };
        return el('div', { class: `ltc-card ltc-sub-card${open ? ' ltc-open' : ''}` },
            el('div', { class: 'ltc-sub-head' },
                el('button', { class: 'ltc-fold', type: 'button', 'aria-expanded': String(open), title: open ? 'Fold this sub-rule' : 'Open this sub-rule', onclick: fold },
                    el('span', { class: 'ltc-chevron', 'aria-hidden': 'true' }, open ? '▾' : '▸'),
                    el('strong', {}, `Sub-rule ${this.shown(sub.sequence)}`, Number(sub.active) ? null : ' · off'),
                    open ? null : el('span', { class: 'ltc-sentence' }, this.sentence({ target: sub.depends, operator_name: sub.operator_name, criteria: sub.criteria }))),
                this.subSwitch(Boolean(Number(sub.active)), Boolean(Number(this.draft.active)), (on) => { this.change(() => { sub.active = on ? 1 : 0; }); this.refreshForm(); }, false, `Sub-rule ${this.shown(sub.sequence)} active`),
                el('span', { class: `ltc-badge ltc-badge-${String(sub.on_fail).toLowerCase()}`, title: OUTCOME_HELP[sub.on_fail] }, sub.on_fail),
                el('button', { class: 'ltc-link ltc-link-danger', type: 'button', 'aria-label': `Remove sub-rule ${this.shown(sub.sequence)}`, onclick: () => { this.change(() => { this.draft.sub_rule = removeSubRule(this.draft.sub_rule, this.draft.sub_rule.indexOf(sub), this.draft.sequence); }); this.refreshForm(); } }, 'Remove')),
            // Folded, its fields stay in the form, hidden, so every path and its error still has its field.
            el('div', { class: 'ltc-sub-body', hidden: !open },
            el('div', { class: 'ltc-grid ltc-grid-3' },
                // Shown and typed as stored, and as the list shows it: 1.3 under rule 1.
                this.withWas(sub, this.field('Sequence', `${prefix}sequence`, el('input', { class: 'ltc-input', type: 'text', inputmode: 'decimal', value: this.shown(sub.sequence),
                    onchange: (e) => {
                        const { to, error } = readSubSequence(e.target.value, this.draft.sequence);
                        this.misread = Boolean(error);
                        if (error) this.errors[`${prefix}sequence`] = error;
                        else {
                            delete this.errors[`${prefix}sequence`];
                            this.change(() => { this.draft.sub_rule = placeSubRule(this.draft.sub_rule, i, to, this.draft.sequence); });
                        }
                        this.settle(true);
                    } }), `Where it runs under this rule, top to bottom: most critical first. Type ${this.draft.sequence}.1 to put it first; one already there, and those after it, move one place later.`))),
            el('div', { class: 'ltc-grid ltc-grid-3' },
                el('div', { class: 'ltc-field' }, el('span', { class: 'ltc-label', 'aria-hidden': 'true' }, 'Depends on'),
                    this.pathsField(sub.depends, v => { sub.depends = v; }, `${prefix}depends`, 'Depends on')),
                this.field('Operator', `${prefix}operator_name`, this.operatorSelect(sub.operator_name, v => { sub.operator_name = v; }), op?.description || ''),
                this.criteriaField(sub, `${prefix}criteria`, sub.operator_name)),
            this.outcomeFields(sub, prefix),
            el('div', { class: 'ltc-sub-reactions' }, el('span', { class: 'ltc-label' }, 'Reactions of this sub-rule'),
                this.renderReactions(sub.reaction, `${prefix}reaction`))));
    }

    /**
     * A sub-rule's switch: its own state, never changed by its rule's. Under a rule that is off it is
     * dimmed (the rule's switch stops every sub-rule) and still works, kept for when the rule is on.
     */
    subSwitch(on, ruleOn, onChange, locked = false, label = 'Sub-rule active') {
        const title = locked ? `${on ? 'Active' : 'Off'}. ${READ_ONLY}`
            : !ruleOn ? `The rule is off, so this sub-rule does not run; its own switch is ${on ? 'on' : 'off'}`
            : on ? 'Active: switch off' : 'Off: never evaluated, it passes by default and fires nothing. Switch on';
        return el('label', { class: `ltc-switch${ruleOn ? '' : ' ltc-switch-held'}`, title },
            el('input', { type: 'checkbox', checked: on, 'aria-label': label, disabled: locked, onchange: (e) => onChange(e.target.checked) }),
            el('span', { class: 'ltc-slider' }));
    }

    /** The open rule's Active, from the form or its row: one state, saved with the rule. */
    setDraftActive(on) {
        this.change(() => { this.draft.active = on ? 1 : 0; });
        this.render();
    }

    /** Unfolds every sub-rule an error names (sub_rule.2.depends), so the error is in sight. */
    unfoldErrored() {
        for (const path of Object.keys(this.errors)) {
            const at = /^sub_rule\.(\d+)\./.exec(path);
            const sub = at ? this.draft?.sub_rule[Number(at[1])] : null;
            if (sub) this.subOpen.add(sub);
        }
    }

    renderReactions(list, path) {
        return el('div', { class: 'ltc-reactions' },
            list.length === 0 ? el('p', { class: 'ltc-help-text' }, 'None. A reaction acts on the page, or calls the host\'s handlers, when the check passes or fails.') : null,
            list.map((r, i) => {
                const at = `${path}.${i}.`;
                const kind = idsKind(r.action);
                const script = kind === 'script' ? decodeScript(r.ids?.[0] ?? '') : null;
                const listField = (label, placeholder) => this.field(label, `${at}ids`, this.text((r.ids || []).join(', '),
                    v => { r.ids = v.split(',').map(s => s.trim()).filter(Boolean); }, { class: 'ltc-input ltc-mono', placeholder }));
                return el('div', { class: 'ltc-reaction', role: 'group', 'aria-label': `Reaction ${i + 1}` },
                    this.field('Action', `${at}action`, this.select(REACTION_ACTIONS, r.action, v => {
                        // The ids mean something else under another kind of action: they are cleared.
                        if (idsKind(v) !== kind) r.ids = [];
                        r.action = v;
                        if (ELEMENT_ACTIONS.includes(v)) r.scope = r.scope ?? 'self';
                        else delete r.scope;
                    }, ACTION_LABELS)),
                    kind === 'elements'
                        ? this.field('Scope', `${at}scope`, this.select(REACTION_SCOPES, r.scope, v => { r.scope = v; }))
                        : this.field('Scope', `${at}scope`, el('input', { class: 'ltc-input', value: 'none', disabled: true })),
                    this.field('When', `${at}on_condition`, this.select(REACTION_WHEN, r.on_condition, v => { r.on_condition = v; }, { on_pass: 'the check passes', on_fail: 'the check fails' })),
                    kind === 'script'
                        ? this.field('Script', `${at}ids`, el('button', { class: 'ltc-btn ltc-btn-sm ltc-script-view', type: 'button', onclick: () => this.scriptModal(r) },
                            script === null ? 'Write the script' : `Edit script (${script.split('\n').length} lines)`))
                        : kind === 'call'
                            ? listField('Handler names', 'flagForReview, notify')
                            : listField('Element ids', 'field_one, field_two'),
                    el('button', { class: 'ltc-icon-btn', type: 'button', title: 'Remove this reaction', 'aria-label': `Remove reaction ${i + 1}`, onclick: () => { this.change(() => list.splice(i, 1)); this.refreshForm(); } }, '×'));
            }),
            this.errors[path] ? el('span', { class: 'ltc-error' }, this.errors[path]) : null,
            list.length >= MOST_REACTIONS
                ? el('p', { class: 'ltc-help-text' }, `At most ${MOST_REACTIONS} reactions here: one reaction can name many element ids.`)
                : el('button', { class: 'ltc-link', type: 'button', onclick: () => {
                    this.change(() => list.push({ action: 'readonly', scope: 'self', on_condition: 'on_pass', ids: [] }));
                    this.refreshForm();
                } }, '+ add a reaction'));
    }

    // ---------------------------------------------------------------- modals

    /** A modal; closed, the focus goes back to what opened it, or, redrawn meanwhile, to the open rule's heading. */
    modal(title, body, actions, options = {}) {
        return modal(title, body, actions, { returnTo: () => this.root.querySelector('.ltc-form-head [tabindex="-1"]'), ...options });
    }

    descriptionModal() {
        const area = el('textarea', { class: 'ltc-input ltc-textarea ltc-textarea-tall', 'aria-label': 'Description' }, this.draft.description || '');
        const count = el('span', { class: 'ltc-help-text' }, descriptionCount(area.value));
        area.addEventListener('input', () => { count.textContent = descriptionCount(area.value); });
        this.modal(`Description: rule ${this.draft.id ?? '(new)'}`, el('div', { class: 'ltc-modal-body' }, area, count), (close) => [
            el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: () => { this.change(() => { this.draft.description = area.value; }); close(); this.refreshForm(); } }, 'Use this text'),
            el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Cancel'),
        ], { wide: true });
    }

    scriptModal(reaction) {
        // A rule in a reserved set shows its script, never changes it.
        const viewOnly = this.root.querySelector('.ltc-form')?.classList.contains('ltc-read-only') ?? false;
        const current = decodeScript(reaction.ids?.[0] ?? '') ?? '';
        const keys = el('p', { class: 'ltc-help-text', id: uid() }, viewOnly ? 'Read only.' : 'Tab indents; Shift+Tab leaves the box.');
        const area = el('textarea', { class: 'ltc-code', spellcheck: 'false', 'aria-label': 'Reaction script', 'aria-describedby': keys.id, readonly: viewOnly }, current);
        const status = el('span', { class: 'ltc-code-status', role: 'status' });
        const check = () => {
            const problem = !isAscii(area.value) ? 'Non-ASCII characters found: scripts must be ASCII only.' : scriptSyntaxProblem(area.value);
            const ok = problem === null;
            status.textContent = ok ? `${area.value.split('\n').length} lines · ASCII only · parses` : problem;
            status.classList.toggle('ltc-code-bad', !ok);
            return ok;
        };
        area.addEventListener('input', check);
        area.addEventListener('keydown', (e) => {
            // Tab indents; Shift+Tab is left to the browser, so the box is never a trap. Read only, Tab only moves on.
            if (e.key === 'Tab' && !e.shiftKey && !viewOnly) {
                e.preventDefault();
                const { selectionStart: s, selectionEnd: t } = area;
                area.value = `${area.value.slice(0, s)}    ${area.value.slice(t)}`;
                area.selectionStart = area.selectionEnd = s + 4;
                check();
            }
        });
        check();
        this.modal('Reaction script', el('div', { class: 'ltc-modal-body' },
            el('p', { class: 'ltc-warning' }, 'This script runs in the user\'s browser when the condition is met. It is stored base64-encoded.'),
            keys, area, status), (close) => viewOnly ? [el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Close')] : [
            el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: () => {
                if (!check()) return;
                this.change(() => { reaction.ids = area.value.trim() === '' ? [] : [btoa(area.value)]; });
                close();
                this.refreshForm();
            } }, 'Use this script'),
            el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Cancel'),
        ], { wide: true });
    }

    /**
     * Asks before a delete. Where the store keeps history, the rule's goes with it, and the caution says how
     * many saved versions that is (or "all its history" when it cannot be read).
     */
    async confirmDelete() {
        const d = this.draft;
        let lost = null;
        if (this.keepsHistory) {
            const { status, body } = await this.request('POST', 'history', { id: d.id });
            const n = status === 200 && Array.isArray(body.history) ? body.history.length : null;
            lost = n === null ? 'all its history' : `all its history (${n} saved version${n === 1 ? '' : 's'})`;
            if (this.draft !== d) return; // closed meanwhile
        }
        this.modal('Delete this rule?', el('div', { class: 'ltc-modal-body' },
            el('p', {}, this.sentence(d)),
            lost ? el('p', { class: 'ltc-alert ltc-alert-danger ltc-delete-history', role: 'alert' },
                `Deleting it deletes ${lost} too. Neither the rule nor any earlier version of it can be brought back.`) : null,
            el('p', { class: 'ltc-help-text' }, `${d.type} · ${d.area} · sequence ${d.sequence}. This cannot be undone. To stop a rule without losing it, switch it off instead.`)),
        (close) => [
            el('button', { class: 'ltc-btn ltc-btn-danger', type: 'button', onclick: async () => { close(); await this.remove(d.id); } }, 'Delete rule'),
            el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Keep it'),
        ]);
    }

    /**
     * Deploy (a rule: its whole set, type and area, as saved) or Re-Deploy (null: every set), asked first: the
     * server's rule cache forgets it, so the next evaluation reads what is saved. Unsaved changes are never
     * deployed: they are said so, and stay in the form.
     */
    confirmDeploy(rule) {
        const unsaved = this.dirty ? el('p', { class: 'ltc-alert ltc-alert-info ltc-deploy-unsaved', role: 'status' },
            'Your unsaved changes to this rule are not deployed: only what is saved is. Save first to deploy them.') : null;
        const body = rule === null
            ? [el('p', {}, 'Every tap\'s rules, as saved, are read by its next evaluation, wherever Tapcraft is tapped.'),
                el('p', { class: 'ltc-help-text' }, 'Until a set is deployed, its evaluations read it as it was when they last kept it, until the rule cache\'s time runs out.')]
            : [el('p', {}, `${rule.type} · ${rule.area}, every rule in it as saved, is read by its next evaluation.`),
                el('p', { class: 'ltc-help-text' }, 'A tap\'s rules are deployed whole: every rule saved in it since it was last deployed goes with this one.')];
        this.modal(rule === null ? 'Re-Deploy every tap\'s rules?' : 'Deploy these Tap Rules?', el('div', { class: 'ltc-modal-body' }, unsaved, ...body), (close) => [
            el('button', { class: 'ltc-btn ltc-btn-deploy', type: 'button', onclick: async () => { close(); await this.deploy(rule); } }, rule === null ? 'Re-Deploy' : 'Deploy'),
            el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Not now'),
        ]);
    }

    /** Asks the server to deploy (a rule's set) or re-deploy (null: every set); says what came of it. */
    async deploy(rule) {
        const action = rule === null ? 'redeploy' : 'deploy';
        const answer = await this.once(action, () => this.request('POST', action, rule === null ? {} : { type: rule.type, area: rule.area }));
        if (answer === null) return;
        const { status, body } = answer;
        if (status !== 200) {
            this.toast(body.error || `Deploying failed (${status}).`, 'danger');
            return;
        }
        if (rule === null || (this.left?.type === rule.type && this.left?.area === rule.area)) {
            this.left = null;
            this.render();
        }
        this.toast(rule === null ? 'Every tap\'s rules deployed: each tap reads them as saved at its next evaluation.'
            : `${rule.type} · ${rule.area} deployed: read as saved by its next evaluation.`, 'success');
    }

    // ---------------------------------------------------------------- actions

    /** The draft as the server expects it: paths parsed when they are JSON, sub-rule criteria by subCriteria(). */
    payload() {
        const d = clone(this.draft);
        d.target = parsePaths(d.target);
        // Numbered as the server numbers them, so what is sent is what will be stored.
        d.sub_rule = numberSubRules(d.sub_rule, d.sequence);
        d.sub_rule = d.sub_rule.map(s => {
            const sub = { ...s, depends: parsePaths(s.depends), criteria: subCriteria(s.criteria) };
            if (!sub.reaction?.length) delete sub.reaction;
            return sub;
        });
        for (const key of ['created_at', 'updated_at', 'updated_by']) delete d[key];
        return d;
    }

    /** The scripts in a rule that would not parse, by the server's error path ("sub_rule.0.reaction.1.ids"). */
    scriptProblems(rule) {
        const problems = {};
        const scan = (reactions, path) => (reactions || []).forEach((r, i) => {
            if (r?.action !== 'script' || !Array.isArray(r.ids) || r.ids.length !== 1) return;
            const code = decodeScript(r.ids[0]);
            const problem = code === null ? null : scriptSyntaxProblem(code);
            if (problem) problems[`${path}.${i}.ids`] = problem;
        });
        scan(rule.reaction, 'reaction');
        (rule.sub_rule || []).forEach((sub, i) => scan(sub?.reaction, `sub_rule.${i}.reaction`));
        return problems;
    }

    /** The sequence at the end of (type, area): max(sequence) + 1, or 1 for a set with no rule yet. */
    endOf(type, area) {
        return Math.max(0, ...this.rules.filter(r => r.type === type && r.area === area).map(r => Number(r.sequence))) + 1;
    }

    /** A new rule follows the end of the type and area being typed, until its own number is typed. */
    followEnd() {
        if (this.openId !== 'new' || this.sequenceTyped) return;
        this.draft.sequence = this.endOf(this.draft.type, this.draft.area);
        const box = this.root.querySelector('[data-path="sequence"]');
        if (box) box.value = this.draft.sequence;
    }

    /** Whether a save or a delete is on its way: the open rule is held as it was sent until the answer comes. */
    waiting() {
        return Boolean(this.inFlight?.has('save') || this.inFlight?.has('delete'));
    }

    /** The open rule, its row and its form, held (inert) while a save or a delete is on its way. */
    hold() {
        for (const node of this.root.querySelectorAll('.ltc-form, .ltc-rule.ltc-open')) node.toggleAttribute('inert', this.waiting());
    }

    /**
     * One request at a time for an action: while one is on its way, another (a double-click, a second
     * Enter) is ignored and answers null, and the form's submit button says it is busy. A second press
     * would otherwise send the same rule twice, a new rule created twice.
     */
    async once(action, send) {
        this.inFlight ??= new Set();
        if (this.inFlight.has(action)) return null;
        this.inFlight.add(action);
        const submit = this.root.querySelector('.ltc-form button[type="submit"]');
        const label = submit?.textContent;
        const focused = document.activeElement;
        if (submit && action === 'save') {
            submit.disabled = true;
            submit.setAttribute('aria-busy', 'true');
            submit.textContent = 'Saving…';
        }
        this.hold();
        try {
            return await send();
        } finally {
            this.inFlight.delete(action);
            this.hold();
            if (submit?.isConnected) {
                submit.disabled = false;
                submit.removeAttribute('aria-busy');
                submit.textContent = label;
            }
            // Holding the form took the keyboard's place with it: given back, when nothing else took it meanwhile.
            if (focused?.isConnected && document.activeElement === document.body) focused.focus({ preventScroll: true });
            this.settle();
        }
    }

    /**
     * After a refused save: the focus on the first field it names (its label, then its error, then its help are
     * read), or on the count of what to fix when no field is named; scrolled into view.
     */
    toErrors() {
        const target = this.root.querySelector('.ltc-form [aria-invalid="true"]') ?? this.root.querySelector('.ltc-error-count');
        if (!target) return;
        target.focus({ preventScroll: true });
        target.scrollIntoView({ behavior: motion(), block: 'center' });
    }

    async save() {
        if (this.inFlight?.has('save')) return;
        // The press that saves also ended the typing of a sub-rule's place that can't be read: said, never saved without it.
        if (this.unsettled && this.misread) {
            this.refreshForm();
            this.toErrors();
            this.refuse('A sub-rule\'s place can\'t be read, so the rule was not saved.');
            return;
        }
        // A tag still in its box goes with the rule; one the rule would refuse is said, never dropped.
        if (!this.takeTag()) {
            this.aboutOpen = true;
            this.refreshForm();
            this.root.querySelector('.ltc-tag-entry').focus();
            this.refuse('The tag in its box can\'t be added, so the rule was not saved.');
            return;
        }
        const rule = this.payload();
        // Required, as the server and the store require it: refused at the field, nothing is sent.
        const typed = wholeNumber(rule.sequence);
        const full = typed !== null && typed <= Rule.MOST_RULES && previewMove(rule, this.rules).full;
        if (typed === null || typed > Rule.MOST_RULES || full) {
            this.errors = { sequence: full ? fullSetText(rule.type, rule.area) : `The sequence is a whole number from 1 to ${Rule.MOST_RULES} (the evaluation order).` };
            this.refreshForm();
            this.toErrors();
            this.refuse(full ? 'Its Tap Rules are full: no rule can join them.' : 'The rule needs its sequence: where it runs in its type and area.');
            return;
        }
        const problems = this.scriptProblems(rule);
        if (Object.keys(problems).length > 0) {
            this.errors = problems;
            this.unfoldErrored();
            this.refreshForm();
            this.toErrors();
            this.refuse('A script does not parse, so the rule was not saved.');
            return;
        }
        // A save from the form is a move: the server gives the rule its sequence and shifts the others.
        const moves = renumber(rule);
        const answer = await this.once('save', () => this.request('POST', 'save', { rule, make_room: true }));
        if (answer === null) return;
        const { status, body } = answer;
        if (status === 422) {
            this.errors = body.errors || {};
            this.unfoldErrored();
            this.refreshForm();
            this.toErrors();
            this.refuse(body.error);
            return;
        }
        if (status !== 200) {
            this.refuse(body.error || `Saving failed (${status}).`);
            return;
        }
        const saved = asLists(body.rule);
        const index = this.rules.findIndex(r => r.id === saved.id);
        // What moved, shown on its row until the next change: the rule itself, and every rule shifted.
        this.moved = new Map((body.shifted || []).map(m => [m.id, `${m.from} → ${m.to}`]));
        const before = index >= 0 ? this.rules[index] : null;
        if (before && (before.sequence !== saved.sequence || before.area !== saved.area || before.type !== saved.type)) {
            this.moved.set(saved.id, `${before.sequence} → ${saved.sequence}`);
        }
        // Moved out of its set: the set it left is offered its own Deploy.
        if (before && (before.area !== saved.area || before.type !== saved.type)) this.left = { type: before.type, area: before.area, id: saved.id };
        // The "Sequences re-numbered" notice: every rule and sub-rule this save moved, until dismissed.
        const where = (m) => (m.type === saved.type && m.area === saved.area ? '' : ` in ${m.type} · ${m.area}`);
        const lines = [
            ...(this.moved.has(saved.id) ? [`Rule ${saved.id}: ${this.moved.get(saved.id)} (the rule you saved)`] : []),
            ...(body.shifted || []).map(m => `Rule ${m.id}: ${m.from} → ${m.to}${where(m)}`),
            ...this.subMoves(saved.sequence),
            ...[...moves, ...(body.renumbered || [])].map(m => m.message),
        ];
        this.notice = lines.length ? lines : null;
        for (const m of body.shifted || []) {
            const moved = this.rules.find(r => r.id === m.id);
            if (moved) moved.sequence = m.to;
        }
        if (index >= 0) this.rules[index] = saved; else this.rules.push(saved);
        this.kept.add(saved.id);
        this.rules.sort((a, b) => a.type.localeCompare(b.type) || a.area.localeCompare(b.area) || a.sequence - b.sequence);
        this.onRules(this.rules);
        this.dirty = false;
        this.errors = {};
        this.history = null;
        this.loaded = null;
        this.openId = null;
        this.draft = null;
        this.render();
        // What refused it before is put right: its notices go, and any other danger toast stays.
        for (const refusal of this.refusals.splice(0)) refusal.remove();
        // Every move, the editor's and any the server made against the store, so nothing moves unseen.
        const moved = [...moves, ...(body.renumbered || [])].map(m => m.message);
        const shifted = body.shifted?.length ? ` Moved to make room: ${shiftedText(body.shifted)}.` : '';
        this.toast(`Rule ${saved.id} saved.${moved.length ? ` ${moved.join(' ')}` : ''}${shifted}`, moved.length ? 'warning' : 'success');
        if (body.warning) this.toast(body.warning, 'warning');
    }

    /** Says why a save was refused or failed: a danger toast that also goes once a save succeeds (save()). */
    refuse(message) {
        const node = this.toast(message, 'danger');
        if (node) this.refusals.push(node);
    }

    async toggleActive(rule, active) {
        await this.saveSwitch(rule, (draft) => { draft.active = active ? 1 : 0; }, `Rule ${rule.id}`, active);
    }

    /** A sub-rule's switch in the list: that sub-rule alone changes, saved at once, as the rule's switch is. */
    async toggleSubActive(rule, sub, active) {
        const at = rule.sub_rule.indexOf(sub);
        await this.saveSwitch(rule, (draft) => { draft.sub_rule[at].active = active ? 1 : 0; },
            `Rule ${rule.id}'s sub-rule ${showSub(sub.sequence, rule.sub_rule.length)}`, active);
    }

    /**
     * A switch in the list, saved at once. One at a time, in the order pressed: each sends the whole rule, so
     * it starts from what the one before it saved, and never puts that one back.
     */
    async saveSwitch(rule, flip, what, active) {
        const before = this.switching;
        this.switched.set(rule.id, (this.switched.get(rule.id) ?? 0) + 1);
        const turn = (async () => {
            await before;
            await this.sendSwitch(this.rules.find(r => r.id === rule.id), flip, what, active);
        })();
        this.switching = turn.catch(() => {});
        try {
            await turn;
        } finally {
            const left = this.switched.get(rule.id) - 1;
            if (left > 0) this.switched.set(rule.id, left); else this.switched.delete(rule.id);
            if (left === 0 && this.wanted === rule.id) {
                this.wanted = null;
                if (this.rules.some(r => r.id === rule.id)) this.open(rule.id);
            }
        }
    }

    async sendSwitch(rule, flip, what, active) {
        if (!rule) return; // deleted while it waited
        const draft = clone(rule);
        flip(draft);
        for (const key of ['created_at', 'updated_at', 'updated_by']) delete draft[key];
        const { status, body } = await this.request('POST', 'save', { rule: draft });
        if (status === 200) {
            // Each field the server answered, copied as data: a "__proto__" key in its JSON (an own key
            // there) stays a field here, never this rule's prototype, as Object.assign() would make it.
            for (const [key, value] of Object.entries(body.rule ?? {})) {
                Object.defineProperty(rule, key, { value, enumerable: true, writable: true, configurable: true });
            }
            this.toast(`${what} ${active ? 'switched on' : 'switched off'}.`, 'success');
        } else {
            const first = body.errors ? Object.values(body.errors)[0] : body.error;
            this.toast(`${what} could not be ${active ? 'switched on' : 'switched off'}: ${first}`, 'danger');
        }
        this.render();
    }

    async remove(id) {
        const answer = await this.once('delete', () => this.request('POST', 'delete', { id }));
        if (answer === null) return;
        const { status, body } = answer;
        if (status !== 200) {
            this.toast(body.error || `Deleting failed (${status}).`, 'danger');
            return;
        }
        // The set it left is offered its own Deploy: no form is open for it now.
        const gone = this.rules.find(r => r.id === id);
        if (gone) this.left = { type: gone.type, area: gone.area, id };
        this.rules = this.rules.filter(r => r.id !== id);
        this.onRules(this.rules);
        this.moved = new Map((body.shifted || []).map(m => [m.id, `${m.from} → ${m.to}`]));
        this.notice = body.shifted?.length ? body.shifted.map(m => `Rule ${m.id}: ${m.from} → ${m.to}`) : null;
        for (const m of body.shifted || []) {
            const moved = this.rules.find(r => r.id === m.id);
            if (moved) moved.sequence = m.to;
        }
        this.rules.sort((a, b) => a.type.localeCompare(b.type) || a.area.localeCompare(b.area) || a.sequence - b.sequence);
        this.dirty = false;
        this.history = null;
        this.loaded = null;
        this.openId = null;
        this.draft = null;
        this.render();
        this.toast(`Rule ${id} deleted.${body.shifted?.length ? ` Moved to close the gap: ${shiftedText(body.shifted)}.` : ''}`, 'success');
    }

    /**
     * A notice in the corner, said to a screen reader once (its role is its only live region). A danger toast
     * stays until its × dismisses it: what went wrong is never taken away before it is read. It is answered, so
     * a refused save's can go once a save succeeds (refuse()).
     */
    toast(message, kind = 'info') {
        if (!message) return;
        if (kind === 'danger') {
            // Its × is drawn by the stylesheet, so the toast's text is its message alone; the button is named Dismiss.
            const node = el('div', { class: `ltc-toast ltc-toast-${kind}`, role: 'alert' }, el('span', {}, message),
                el('button', { class: 'ltc-icon-btn ltc-toast-close', type: 'button', title: 'Dismiss', 'aria-label': 'Dismiss', onclick: () => node.remove() }));
            this.toasts.append(node);
            return node;
        }
        const node = el('div', { class: `ltc-toast ltc-toast-${kind}`, role: 'status' }, message);
        this.toasts.append(node);
        setTimeout(() => node.classList.add('ltc-toast-out'), 3500);
        setTimeout(() => node.remove(), 4100);
    }
}

export default LogicTapcraftEditor;