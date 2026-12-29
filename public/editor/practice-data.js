// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, with the Practice Lane: the Practice Lane DataSource, the data its rules run on.
 *
 * Importing a rule into the lane adds a row for each value the rule reads to the user's data source
 * (stubData(): a guess from each operator, never a real value), and the DataSource Editor button
 * opens it in a modal: a flat list of keys and values with a type each (Your data), beside the Practice
 * Data Source, the data built from them as the engine reads it. Its own Save writes it back (POST
 * {practice}/data). The author never types JSON.
 *
 * The pure parts are exported: rowsFrom(), a saved data source read back into rows; buildData(), rows
 * into the data; readValue() and checkKey(), one value and one key; stubData(), the rows a rule's import adds;
 * mix(), several sources as the one the rules read.
 */
import { DOCS, docsLink, el, modal } from './dom.js';
import { toNumber } from '../js/engine/values.js';

const DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

/** Whether text is a real calendar day, YYYY-MM-DD. */
function isDay(text) {
    const m = DATE.exec(text);
    const d = m && new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
    return Boolean(d) && d.toISOString().slice(0, 10) === text;
}

/** A reference to a value in the data, as criteria writes one: "{{ source.field }}". */
export const REFERENCE = /^\{\{[ \t\n\v\f\r]*(.+?)[ \t\n\v\f\r]*\}\}$/;  // the engines' spaces: ASCII whitespace only

/**
 * The types a value can be: [type, label]. Empty is a field that holds nothing (null). A value no type
 * reads (a list) is KEPT as it is: shown, never edited.
 */
export const TYPES = [
    ['TEXT', 'Text'],
    ['NUMBER', 'Number'],
    ['YESNO', 'Yes/No'],
    ['DATE', 'Date'],
    ['EMPTY', 'Empty'],
];

/**
 * A value as typed, read as its type: { value } or { error }. Text is as typed; a number reads as the
 * engine reads one (toNumber: no hex, no Infinity); Yes/No is true or false; a date is a real
 * YYYY-MM-DD; Empty is null, a field that holds nothing.
 */
export function readValue(type, text) {
    switch (type) {
        case 'TEXT': return { value: text };
        case 'NUMBER': {
            const n = toNumber(text);
            return Number.isNaN(n) ? { error: 'Not a number. Type digits, like 420 or 19.99.' } : { value: n };
        }
        case 'YESNO':
            if (text === 'yes') return { value: true };
            if (text === 'no') return { value: false };
            return { error: 'Pick yes or no.' };
        case 'DATE': return isDay(text) ? { value: text } : { error: 'Not a date. Pick a day.' };
        case 'EMPTY': return { value: null };
        case 'KEPT': return { value: JSON.parse(text) };
        default: return { error: `Unknown type ${type}.` };
    }
}

/**
 * A key of Your data is source.field (a field may go deeper: source.field.sub): null, or what is wrong.
 * alone: a source with no fields ({}), whose key is its name only.
 */
export function checkKey(key, alone = false) {
    const parts = key.split('.');
    if (alone && parts.length === 1 && key !== '') return key.trim() === key ? null : 'No spaces at either end of a name.';
    if (parts.length < 2 || parts.some(p => p === '')) return 'Write it as source.field, like order.total.';
    if (parts.some(p => p.trim() !== p)) return 'No spaces at either end of a name.';
    return null;
}

/** Sets an own property, whatever its name (never a prototype, even for __proto__). */
function put(node, key, value) {
    Object.defineProperty(node, key, { value, enumerable: true, writable: true, configurable: true });
}

/**
 * The data, as the engine reads it, from the flat rows: { data, errors }. errors[i] is what is wrong
 * with rows[i]; a row with an error is left out of the data. A key named twice, and a key that would be
 * both a value and a record of fields (order.total and order.total.tax), are errors; so is a source kept
 * as something other than a record (rowsFrom() of {"flag": true}).
 *
 * @param {Array<{key: string, type: string, text: string}>} rows
 */
export function buildData(rows) {
    const data = {};
    const errors = [];
    const taken = new Set();
    rows.forEach((row, i) => {
        // A source is a record: one kept as some other value is refused, in the PHP store's words (PracticeData).
        if (row.type === 'KEPT' && row.text !== '{}' && row.key !== '' && !row.key.includes('.')) {
            errors[i] = `Source ${row.key} is not a record: a record is an object of fields, {"total": 420}.`;
            return;
        }
        const keyError = checkKey(row.key, row.type === 'KEPT' && row.text === '{}');
        if (keyError) { errors[i] = keyError; return; }
        if (taken.has(row.key)) { errors[i] = `${row.key} is named twice. Keep one.`; return; }
        const read = readValue(row.type, row.text);
        if (read.error) { errors[i] = read.error; return; }
        const parts = row.key.split('.');
        let node = data;
        for (const part of parts.slice(0, -1)) {
            if (!Object.hasOwn(node, part)) put(node, part, {});
            else if (node[part] === null || typeof node[part] !== 'object') { node = null; break; }
            node = node[part];
        }
        const last = parts[parts.length - 1];
        if (node === null || Object.hasOwn(node, last)) {
            errors[i] = `${row.key} clashes with another key: a field holds a value or more fields, never both.`;
            return;
        }
        put(node, last, read.value);
        taken.add(row.key);
    });
    return { data, errors };
}

/** A record of fields: an object that is no list. */
const isRecord = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);

/**
 * Several data sources as the one the rules read: { data, over }. Field by field, the first given to hold a path keeps it, so
 * the student's own data, given first, stands in for a source's. over: each path a later one held with another value.
 *
 * @param {Array<{data: object}>} parts
 */
export function mix(parts) {
    const data = {};
    const over = [];
    const add = (into, from, prefix) => {
        for (const [key, value] of Object.entries(from)) {
            const path = prefix ? `${prefix}.${key}` : key;
            if (!Object.hasOwn(into, key)) put(into, key, structuredClone(value));
            else if (isRecord(into[key]) && isRecord(value)) add(into[key], value, path);
            else if (JSON.stringify(into[key]) !== JSON.stringify(value)) over.push(path);
        }
    };
    for (const part of parts) add(data, part.data, '');
    return { data, over };
}

/** The kind of value an operator reads, the guess stubData() makes from it. */
const NUMERIC = ['num_>', 'num_>=', 'num_<', 'num_<=', 'num_=', 'num_!=', 'between', 'outside'];
const DATED = ['date_tolerance', 'days_from_today_>=', 'days_from_today_<=', 'day_of_month_<='];
/** The string operators whose criteria holds values the data may hold: the first one passes the check. */
const MATCHED = ['str_=', 'in_set'];
/** The operators whose criteria is a set: a reference in it must hold a list. */
const SETS = ['in_set', 'not_in_set'];

/** A rule's or sub-rule's criteria as its entries: stored text read as JSON, a list as it is, else none. */
function entries(criteria) {
    let value = criteria;
    if (typeof value === 'string') {
        try { value = JSON.parse(value); } catch { return []; }
    }
    return Array.isArray(value) ? value : [];
}

/**
 * The rows an imported rule adds to Your data, as rowsFrom() reads them ({ key, type, text }): one for each
 * value the rule and its sub-rules read (each target and depends path, each {{ }} reference in criteria),
 * typed by what its operator reads. A guess, never the real thing: a number is the check's first number (0
 * when it has none), a date today, is_true and is_false their yes and no, is_empty Empty, str_= and in_set
 * their first value, a set with none to give "a value", any other text empty. A reference reads as a number for
 * a number or date operator (a date's criteria counts days), as a list of one for a set (a KEPT row; never [], which
 * drops the rule): "a value" for in_set, "another value" for not_in_set, so each passes; else as text. The first rule to
 * name a path decides its row; a path that is not source.field, or that clashes with one already named, is
 * left out.
 *
 * @param {Array<object>} rules rules in stored form, sub_rule and reaction lists or JSON text
 * @param {Date} [today]
 */
export function stubData(rules, today = new Date()) {
    const day = new Date(Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), today.getUTCDate())).toISOString().slice(0, 10);
    const rows = [];
    const named = new Set();
    const add = (path, type, text) => {
        if (typeof path !== 'string' || named.has(path) || checkKey(path) !== null) return;
        if (buildData([...rows, { key: path, type, text }]).errors.some(Boolean)) return;
        named.add(path);
        rows.push({ key: path, type, text });
    };
    const read = (paths, operator, criteria) => {
        const list = entries(criteria);
        const literal = list.filter(v => !(typeof v === 'string' && REFERENCE.test(v)));
        let row;
        if (NUMERIC.includes(operator)) {
            const n = literal.map(v => toNumber(v)).find(v => !Number.isNaN(v));
            row = ['NUMBER', String(n ?? 0)];
        } else if (DATED.includes(operator)) row = ['DATE', day];
        else if (operator === 'is_true') row = ['YESNO', 'yes'];
        else if (operator === 'is_false') row = ['YESNO', 'no'];
        else if (operator === 'is_empty') row = ['EMPTY', ''];
        else if (operator === 'exists') row = ['TEXT', 'a value'];
        else if (MATCHED.includes(operator) && literal.length) row = ['TEXT', String(literal[0])];
        else row = ['TEXT', SETS.includes(operator) ? 'a value' : ''];
        for (const path of Array.isArray(paths) ? paths : entries(paths)) add(path, ...row);
        for (const v of list) {
            const ref = typeof v === 'string' ? REFERENCE.exec(v) : null;
            if (ref) add(ref[1], ...(NUMERIC.includes(operator) || DATED.includes(operator) ? ['NUMBER', '0'] : SETS.includes(operator) ? ['KEPT', operator === 'in_set' ? '["a value"]' : '["another value"]'] : ['TEXT', '']));
        }
    };
    for (const rule of rules) {
        read(rule.target, rule.operator_name, rule.criteria);
        let subs = rule.sub_rule;
        if (typeof subs === 'string') {
            try { subs = JSON.parse(subs); } catch { subs = null; }
        }
        if (subs && !Array.isArray(subs)) subs = [subs];
        for (const sub of subs ?? []) if (sub && typeof sub === 'object') read(sub.depends, sub.operator_name, sub.criteria);
    }
    return rows;
}

/**
 * A saved data source as rows, one per field, in its order: [{ key, type, text }]. Each value's type is
 * read from the value itself: a boolean is Yes/No, a number Number, null Empty, a day (YYYY-MM-DD) Date,
 * other text Text; a record of fields goes deeper (address.zip). A value none of them is (a list) is
 * KEPT: shown, never edited, saved as it is; so is a source or a record with no fields ({}), as a row
 * of its own, so it is never dropped. A source that is not a record (no store holds one: PracticeData
 * refuses it) is KEPT too, shown and refused by buildData() until it is removed, never dropped unseen.
 * buildData() of the rows is the data again.
 */
export function rowsFrom(data, prefix = '') {
    return Object.entries(data ?? {}).flatMap(([name, value]) => {
        const key = prefix ? `${prefix}.${name}` : name;
        if (value !== null && typeof value === 'object' && !Array.isArray(value)) {
            return Object.keys(value).length === 0 ? [{ key, type: 'KEPT', text: '{}' }] : rowsFrom(value, key);
        }
        // A source that is not a record ({"flag": true}): kept as a row, wrong until removed, never dropped.
        if (!prefix) return [{ key, type: 'KEPT', text: JSON.stringify(value) }];
        if (value === null) return [{ key, type: 'EMPTY', text: '' }];
        if (typeof value === 'boolean') return [{ key, type: 'YESNO', text: value ? 'yes' : 'no' }];
        if (typeof value === 'number') return [{ key, type: 'NUMBER', text: String(value) }];
        if (typeof value === 'string') return [{ key, type: isDay(value) ? 'DATE' : 'TEXT', text: value }];
        return [{ key, type: 'KEPT', text: JSON.stringify(value) }];
    });
}

export class DataEditor {
    /** @param {Array<{key: string, type: string, text: string}>} rows */
    constructor(rows, of = null) {
        this.of = of;   // whose data it is: a source's name, or null, the student's own
        this.list = rows.map(row => ({ ...row }));
        this.root = el('div', { class: 'ltc-data-editor' });
    }

    rows() {
        return this.list;
    }

    /** The data as the engine reads it, and what is wrong with each row. */
    data() {
        return buildData(this.list);
    }

    /** The rows beside the Practice Data Source; returns the root to place. */
    render() {
        this.dataRoot = el('div', { class: 'ltc-data' });
        this.preview = el('pre', { class: 'ltc-data-json', tabindex: 0, role: 'region', 'aria-label': 'The Practice Data Source, as JSON' });
        this.root.replaceChildren(
            el('div', { class: 'ltc-row-between ltc-data-head' },
                el('h4', {}, this.of === null ? 'Your data' : `${this.of}'s data`),
                el('button', { class: 'ltc-btn ltc-btn-sm', type: 'button', onclick: () => this.add() }, '+ Add a value')),
            el('p', { class: 'ltc-help-text' }, 'One value per field, written source.field. Pick its type. Empty is a field that holds nothing: a rule that reads it drops out.'),
            // The rows and the data they build, side by side: each value beside what the engine reads.
            el('div', { class: 'ltc-data-side' },
                this.dataRoot,
                el('div', { class: 'ltc-data-source' },
                    el('h4', {}, 'Practice Data Source'),
                    el('p', { class: 'ltc-help-text' }, 'What both engines read of it: the data built from these values, one record per source.'),
                    this.preview)));
        this.renderRows();
        return this.root;
    }

    /** The rows. Drawn again only when rows come or go, so typing in one keeps its place. */
    renderRows() {
        this.dataRoot.replaceChildren(...this.list.map((row, i) => el('div', { class: 'ltc-data-row', role: 'group', 'aria-label': `Value ${i + 1}`, dataset: { row: String(i) } },
            el('input', { class: 'ltc-input ltc-input-sm ltc-data-key', type: 'text', value: row.key, placeholder: 'source.field', 'aria-label': `Value ${i + 1}: key`,
                oninput: (e) => { row.key = e.target.value; this.changed(); } }),
            this.renderValue(row, i),
            row.type === 'KEPT'
                ? el('span', { class: 'ltc-muted' }, row.text === '{}' ? 'no fields' : row.key.includes('.') ? 'a list' : 'not a record')
                : el('select', { class: 'ltc-input ltc-input-sm ltc-data-type', 'aria-label': `Value ${i + 1}: type`, onchange: (e) => this.retype(row, e.target.value) },
                    TYPES.map(([type, label]) => el('option', { value: type, selected: type === row.type }, label))),
            el('button', { class: 'ltc-btn ltc-btn-sm ltc-data-remove', type: 'button', 'aria-label': `Remove value ${i + 1}`, onclick: () => this.remove(row) }, '×'),
            el('span', { class: 'ltc-error ltc-data-error', id: `ltc-data-error-${i}` }))));
        if (this.list.length === 0) this.dataRoot.append(el('p', { class: 'ltc-muted ltc-data-none' }, 'No values yet. + Add a value starts one, and an import adds each value its rules read.'));
        this.changed();
    }

    /** A row's value, named by its place (Value 2: value), as its key and type are: a name that holds while the key is typed. */
    renderValue(row, i) {
        const set = (text) => { row.text = text; this.changed(); };
        const label = `Value ${i + 1}: value`;
        if (row.type === 'KEPT') return el('code', { class: 'ltc-data-value', title: 'Kept as it is: a list, a record with no fields, or a source that is not a record, is not edited here' }, row.text);
        if (row.type === 'EMPTY') return el('span', { class: 'ltc-muted ltc-data-value' }, 'holds nothing');
        if (row.type === 'YESNO') {
            return el('select', { class: 'ltc-input ltc-input-sm ltc-data-value', 'aria-label': label, onchange: (e) => set(e.target.value) },
                ['yes', 'no'].map(v => el('option', { value: v, selected: v === row.text }, v)));
        }
        return el('input', { class: 'ltc-input ltc-input-sm ltc-data-value', type: row.type === 'DATE' ? 'date' : 'text', value: row.text, 'aria-label': label,
            inputmode: row.type === 'NUMBER' ? 'decimal' : null, oninput: (e) => set(e.target.value) });
    }

    /** A row's type changed: the rows are drawn again, and the focus stays on that row's type. */
    retype(row, type) {
        row.type = type;
        if (type === 'YESNO' && row.text !== 'yes' && row.text !== 'no') row.text = 'yes';
        const at = this.list.indexOf(row);
        this.renderRows();
        this.dataRoot.querySelectorAll('.ltc-data-row')[at]?.querySelector('.ltc-data-type')?.focus();
    }

    /** A row removed: the focus goes to the key of the row now in its place, else the row before it, else + Add a value. */
    remove(row) {
        const at = this.list.indexOf(row);
        this.list.splice(at, 1);
        this.renderRows();
        const rows = this.dataRoot.querySelectorAll('.ltc-data-row');
        const next = (rows[at] ?? rows[at - 1])?.querySelector('.ltc-data-key')
            ?? [...this.root.querySelectorAll('button')].find(b => b.textContent === '+ Add a value');
        next?.focus();
    }

    add() {
        this.list.push({ key: '', type: 'TEXT', text: '' });
        this.renderRows();
        this.dataRoot.querySelector('.ltc-data-row:last-child .ltc-data-key')?.focus();
    }

    /** After any change: each row's error, then the Practice Data Source. */
    changed() {
        const { data, errors } = this.data();
        this.dataRoot.querySelectorAll('.ltc-data-row').forEach((node, i) => {
            const error = node.querySelector('.ltc-data-error');
            error.textContent = errors[i] ?? '';
            // The row's key and value say what is wrong with them, read with the field.
            for (const field of node.querySelectorAll('.ltc-data-key, input.ltc-data-value, select.ltc-data-value')) {
                if (errors[i]) {
                    field.setAttribute('aria-invalid', 'true');
                    field.setAttribute('aria-describedby', error.id);
                } else {
                    field.removeAttribute('aria-invalid');
                    field.removeAttribute('aria-describedby');
                }
            }
        });
        const left = errors.filter(Boolean).length;
        this.preview.textContent = JSON.stringify(data, null, 2) + (left ? `\n\n(${left} left out until fixed)` : '');
    }
}

/**
 * The Practice Lane DataSource modal: the saved data source in a DataEditor, and its own Save. Save
 * waits while a row is wrong, naming how many; it sends the data (POST {practice}/data) and calls
 * onSaved with the data source as saved.
 *
 * @param {{data: object, save: function(object): Promise<{ok: boolean, body: object}>, onSaved: function(object): void, docs?: string|false, of?: string|null}} options
 *        docs: the docs' address, with a {page} slot (false: no links); of: whose sandbox the data is, named in the
 *        modal (null: the student's own)
 */
export function openDataSource({ data, save, onSaved, docs = DOCS, of = null }) {
    const editor = new DataEditor(rowsFrom(data), of);
    const status = el('p', { class: 'ltc-help-text ltc-data-status', role: 'status' });
    const body = el('div', { class: 'ltc-modal-body' },
        el('p', { class: 'ltc-help-text' }, `${of === null ? 'The data your practice rules run on' : `The data of ${of}'s sandbox, which its rules run on`}. Change a value, add your own, then Save. Run it uses what is saved. `,
            docsLink(docs, 'guides/practice-lane#the-practice-lane-datasource')),
        editor.render(), status);
    return modal(of === null ? 'Practice Lane DataSource' : `Practice Lane DataSource: ${of}`, body, (close) => [
        el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Close'),
        el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: async () => {
            const { data: built, errors } = editor.data();
            const wrong = errors.filter(Boolean).length;
            if (wrong) {
                status.textContent = `${wrong} value${wrong === 1 ? '' : 's'} to fix first: each says what is wrong.`;
                return;
            }
            const keys = editor.rows().filter(row => !checkKey(row.key)).length;
            status.textContent = 'Saving…';
            const { ok, body: answer } = await save(built);
            if (!ok) {
                status.textContent = `Not saved: ${answer?.error ?? 'the server could not be asked'}`;
                return;
            }
            status.textContent = `Saved: ${keys} value${keys === 1 ? '' : 's'}.`;
            onSaved(answer);
        } }, 'Save'),
    ], { wide: true });
}
