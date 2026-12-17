// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The Practice Lane DataSource (public/editor/practice-data.js): rowsFrom(), a saved data source read back
 * into rows, each value's type read from the value; buildData() of those rows is the data again; readValue()
 * and checkKey(), one value and one key; stubData(), the rows an import adds. The modal itself is tested
 * through the lane.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

const { rowsFrom, buildData, readValue, checkKey, TYPES, stubData } = await import(new URL('../../../public/editor/practice-data.js', import.meta.url));


test('each value\'s type is read from the value itself', () => {
    assert.deepEqual(rowsFrom({ order: { number: 'A-1001', total: 420, price: 19.99, rush: true, held: false, note: null, due: '2026-12-01', code: '2026-02-30' } }), [
        { key: 'order.number', type: 'TEXT', text: 'A-1001' },
        { key: 'order.total', type: 'NUMBER', text: '420' },
        { key: 'order.price', type: 'NUMBER', text: '19.99' },
        { key: 'order.rush', type: 'YESNO', text: 'yes' },
        { key: 'order.held', type: 'YESNO', text: 'no' },
        { key: 'order.note', type: 'EMPTY', text: '' },
        { key: 'order.due', type: 'DATE', text: '2026-12-01' },
        { key: 'order.code', type: 'TEXT', text: '2026-02-30' },
    ], 'a day that is no day stays text');
});

test('a record of fields goes deeper; a list is kept as it is', () => {
    assert.deepEqual(rowsFrom({ customer: { address: { zip: '02134' } }, order: { tags: ['A', 'B'] } }), [
        { key: 'customer.address.zip', type: 'TEXT', text: '02134' },
        { key: 'order.tags', type: 'KEPT', text: '["A","B"]' },
    ]);
});

test('the rows build the data again, exactly: text stays text, quotes and accents and all', () => {
    for (const data of [
        { order: { number: 'A-1001', total: 420, rush: true, note: null, due: '2026-12-01' }, customer: { limit: 1000 } },
        { o: { name: 'O\'Hogan "Q" \\ café 🙂\nline', digits: '420', zero: 0, minus: -1.5 } },
        { customer: { address: { zip: '02134', line: 'x' } }, order: { tags: ['A', 'B'], nested: [{ a: 1 }] } },
    ]) {
        const { data: built, errors } = buildData(rowsFrom(data));
        assert.deepEqual(errors.filter(Boolean), [], JSON.stringify(data));
        assert.deepEqual(built, data, JSON.stringify(data));
    }
});

test('a source that is not a record is kept as a row, refused in the PHP store\'s words until it is removed, never dropped', () => {
    const data = { flag: true, list: [1, 2], none: null, order: { total: 420 } };
    const rows = rowsFrom(data);
    assert.deepEqual(rows, [
        { key: 'flag', type: 'KEPT', text: 'true' },
        { key: 'list', type: 'KEPT', text: '[1,2]' },
        { key: 'none', type: 'KEPT', text: 'null' },
        { key: 'order.total', type: 'NUMBER', text: '420' },
    ]);
    const { data: built, errors } = buildData(rows);
    assert.deepEqual(errors, [
        'Source flag is not a record: a record is an object of fields, {"total": 420}.',
        'Source list is not a record: a record is an object of fields, {"total": 420}.',
        'Source none is not a record: a record is an object of fields, {"total": 420}.',
    ]);
    assert.deepEqual(built, { order: { total: 420 } }, 'left out of the data until removed');
    assert.deepEqual(buildData(rows.slice(3)).errors, [], 'removed, nothing is wrong');
});

test('nothing saved reads as no rows', () => {
    assert.deepEqual(rowsFrom(null), []);
    assert.deepEqual(rowsFrom({}), []);
});

test('a source or a record with no fields is kept as a row of its own, never dropped; the rows build it again', () => {
    const data = { order: {}, customer: { address: {}, name: "O'Hogan" } };
    assert.deepEqual(rowsFrom(data), [
        { key: 'order', type: 'KEPT', text: '{}' },
        { key: 'customer.address', type: 'KEPT', text: '{}' },
        { key: 'customer.name', type: 'TEXT', text: "O'Hogan" },
    ]);
    const { data: built, errors } = buildData(rowsFrom(data));
    assert.deepEqual(errors.filter(Boolean), []);
    assert.equal(JSON.stringify(built), JSON.stringify(data));
    assert.deepEqual(buildData([{ key: 'order', type: 'TEXT', text: 'x' }]).errors, ['Write it as source.field, like order.total.'], 'only a record with no fields stands alone');
    assert.deepEqual(buildData([{ key: ' order', type: 'KEPT', text: '{}' }]).errors, ['No spaces at either end of a name.']);
});

test('five types, each read as typed and never guessed', () => {
    assert.deepEqual(TYPES.map(([t]) => t), ['TEXT', 'NUMBER', 'YESNO', 'DATE', 'EMPTY']);
    assert.deepEqual(readValue('TEXT', '420'), { value: '420' }, 'text stays text, even digits');
    assert.deepEqual(readValue('TEXT', " O'Hogan \"é\" 🙂\n"), { value: " O'Hogan \"é\" 🙂\n" }, 'as typed: quotes, accents, emoji, spaces');
    assert.deepEqual(readValue('NUMBER', '420'), { value: 420 });
    assert.deepEqual(readValue('NUMBER', ' 19.99 '), { value: 19.99 }, 'trimmed as the engine trims');
    assert.deepEqual(readValue('YESNO', 'yes'), { value: true });
    assert.deepEqual(readValue('YESNO', 'no'), { value: false });
    assert.deepEqual(readValue('DATE', '2026-02-28'), { value: '2026-02-28' });
    assert.deepEqual(readValue('EMPTY', 'anything'), { value: null }, 'holds nothing');
});

test('a value that is not its type is refused, never coerced', () => {
    for (const text of ['', '0x1A', 'Infinity', '1e999', '12 kg', 'four']) {
        assert.ok(readValue('NUMBER', text).error, `NUMBER ${JSON.stringify(text)}`);
    }
    assert.ok(readValue('YESNO', 'true').error);
    for (const text of ['', '2026-02-30', '2026-2-3', '02/28/2026']) {
        assert.ok(readValue('DATE', text).error, `DATE ${JSON.stringify(text)}`);
    }
    assert.ok(readValue('MONEY', '1').error, 'no other type');
});

test('a key is source.field, and a field may go deeper', () => {
    assert.equal(checkKey('order.total'), null);
    assert.equal(checkKey('order.address.zip'), null);
    for (const key of ['', 'order', 'order.', '.total', 'order..total', ' order.total', 'order.total ']) {
        assert.ok(checkKey(key), JSON.stringify(key));
    }
});

test('the rows build one record per source, as the engine reads the data', () => {
    const { data, errors } = buildData([
        { key: 'order.total', type: 'NUMBER', text: '420' },
        { key: 'order.is_rush', type: 'YESNO', text: 'yes' },
        { key: 'order.address.zip', type: 'TEXT', text: '02134' },
        { key: 'customer.limit', type: 'NUMBER', text: '1000' },
        { key: 'customer.note', type: 'EMPTY', text: '' },
    ]);
    assert.deepEqual(errors.filter(Boolean), []);
    assert.deepEqual(data, { order: { total: 420, is_rush: true, address: { zip: '02134' } }, customer: { limit: 1000, note: null } });
});

test('a row that is wrong is left out, its error at its place', () => {
    const { data, errors } = buildData([
        { key: 'order.total', type: 'NUMBER', text: '420' },
        { key: 'order.total', type: 'NUMBER', text: '9' },
        { key: 'order.total.tax', type: 'NUMBER', text: '1' },
        { key: 'order', type: 'TEXT', text: 'x' },
        { key: 'order.count', type: 'NUMBER', text: 'two' },
    ]);
    assert.deepEqual(data, { order: { total: 420 } });
    assert.equal(errors[0], undefined);
    assert.equal(errors[1], 'order.total is named twice. Keep one.');
    assert.match(errors[2], /clashes with another key/);
    assert.match(errors[3], /source\.field/);
    assert.match(errors[4], /Not a number/);
});

test('a key that names a built-in member is only a key: never a prototype', () => {
    const { data } = buildData([{ key: '__proto__.polluted', type: 'TEXT', text: 'yes' }, { key: 'order.constructor', type: 'NUMBER', text: '1' }]);
    assert.equal({}.polluted, undefined);
    assert.deepEqual(Object.keys(data), ['__proto__', 'order']);
    assert.equal(JSON.stringify(data), '{"__proto__":{"polluted":"yes"},"order":{"constructor":1}}');
});

// ---------------------------------------------------------------- stubData(): the rows an import adds

const today = new Date('2026-11-23T12:00:00Z');
const keysAndTypes = (rows) => rows.map(r => [r.key, r.type, r.text]);

test('an import of the demo\'s rules adds a row for each value they read, the first rule to name one deciding it', async () => {
    const { readFileSync } = await import('node:fs');
    const { rules } = JSON.parse(readFileSync(new URL('../../../public/modules/time-off-request/rules.json', import.meta.url), 'utf8'));
    const rows = stubData(rules, today);
    assert.deepEqual(keysAndTypes(rows), [
        ['page.title', 'TEXT', 'Time Off Request'],
        ['request.days', 'NUMBER', '0'],
        ['policy.max_days', 'NUMBER', '0'],
        ['policy.review_days', 'NUMBER', '0'],
        ['request.start', 'TEXT', ''],
        ['holidays.dates', 'TEXT', ''],
        ['request.type', 'TEXT', 'Vacation'],
        ['employee.vacation_allowance', 'NUMBER', '0'],
        ['policy.bereavement_days', 'NUMBER', '0'],
        ['policy.sick_note_days', 'NUMBER', '0'],
        ['employee.tenure_years', 'NUMBER', '0'],
        ['policy.first_year_max', 'NUMBER', '0'],
    ]);
    assert.deepEqual(buildData(rows).errors.filter(Boolean), [], 'every row builds');
});

test('each operator gives its guess: a number its first number, a date today, yes and no, Empty, a value, or blank text', () => {
    const rule = (target, operator_name, criteria) => ({ target, operator_name, criteria, sub_rule: null });
    const rows = stubData([
        rule(['a.n'], 'num_>=', '[12.5]'),
        rule(['a.r'], 'between', [3, 9]),
        rule(['a.d', 'a.e'], 'date_tolerance', [0, '{{ p.days }}']),
        rule(['a.t'], 'is_true', null),
        rule(['a.f'], 'is_false', null),
        rule(['a.x'], 'is_empty', null),
        rule(['a.has'], 'exists', null),
        rule(['a.s'], 'in_set', '["OPEN", "{{ p.other }}", "HELD"]'),
        rule(['a.g'], 'regex', '["^[A-Z]{3}$"]'),
        rule(['a.no'], 'not_in_set', ['X']),
        rule(['a.lim'], 'num_<=', ['{{ p.limit }}']),
    ], today);
    assert.deepEqual(keysAndTypes(rows), [
        ['a.n', 'NUMBER', '12.5'],
        ['a.r', 'NUMBER', '3'],
        ['a.d', 'DATE', '2026-11-23'], ['a.e', 'DATE', '2026-11-23'], ['p.days', 'NUMBER', '0'],
        ['a.t', 'YESNO', 'yes'],
        ['a.f', 'YESNO', 'no'],
        ['a.x', 'EMPTY', ''],
        ['a.has', 'TEXT', 'a value'],
        ['a.s', 'TEXT', 'OPEN'], ['p.other', 'TEXT', ''],
        ['a.g', 'TEXT', ''],
        ['a.no', 'TEXT', ''],
        ['a.lim', 'NUMBER', '0'], ['p.limit', 'NUMBER', '0'],
    ]);
});

test('a rule held as stored text reads the same; a path that is not source.field, or clashes, is left out', () => {
    const rows = stubData([
        { target: '["order.total"]', operator_name: 'num_<=', criteria: '[500]', sub_rule: '[{"depends":["order.total.tax"],"operator_name":"num_<=","criteria":[5]},{"depends":["title"],"operator_name":"exists","criteria":null}]' },
        { target: ['order.total'], operator_name: 'str_=', criteria: ['words'], sub_rule: { depends: ['O\'Hogan."Q" 🙂'], operator_name: 'str_=', criteria: ['café'] } },
    ], today);
    assert.deepEqual(keysAndTypes(rows), [['order.total', 'NUMBER', '500'], ['O\'Hogan."Q" 🙂', 'TEXT', 'café']],
        'order.total.tax would make order.total a record; title is no source.field; order.total is already named');
    assert.deepEqual(buildData(rows).data, { order: { total: 500 }, 'O\'Hogan': { '"Q" 🙂': 'café' } });
});

test('nothing read, no rows: a rule with no paths, or a broken one, adds nothing', () => {
    assert.deepEqual(stubData([], today), []);
    assert.deepEqual(stubData([{ target: 'not json', operator_name: 'exists', criteria: 'not json', sub_rule: 'not json' }], today), []);
});
