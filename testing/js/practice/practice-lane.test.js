// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The Practice Lane (public/editor/practice-lane.js), mounted on its page (editor-page.js) over a practice store
 * that keeps what it is sent: its two imports (a rule, the demo's rules), each a copy in its _COPY set with its
 * values added to the data source; the DataSource; Run it and its set picker; what the browser keeps between
 * visits; and its docs links. setsOf(), the sets Run it offers, first.
 */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { window, LogicTapcraftEditor, operators, baseRule, resetPage, flush, click, type, search, button } from '../editor-page.js';
import { until } from '../support.js';

const { PracticeLane, setsOf, DEMO_RULES } = await import(new URL('../../../public/editor/practice-lane.js', import.meta.url));
const { exportRule } = await import(new URL('../../../public/editor/editor.js', import.meta.url));

test('setsOf: each tap\'s rules once, by type and then area', () => {
    const rule = (type, area) => ({ type, area });
    assert.deepEqual(setsOf([rule('B', 'X'), rule('A', 'Z'), rule('B', 'X'), rule('A', 'Y')]),
        [{ type: 'A', area: 'Y' }, { type: 'A', area: 'Z' }, { type: 'B', area: 'X' }]);
    assert.deepEqual(setsOf([]), []);
});

test('the lane\'s requests carry the host\'s headers in any form fetch takes; the JSON ones stay ours', async () => {
    const sent = [];
    const real = globalThis.fetch;
    globalThis.fetch = async (url, init) => { sent.push({ url, init }); return { status: 200, json: async () => ({}) }; };
    try {
        for (const headers of [new Headers({ Authorization: 'Bearer t', Accept: 'text/html' }), [['Authorization', 'Bearer t']]]) {
            sent.length = 0;
            const lane = { endpoint: 'https://api.test/practice/', fetchOptions: { credentials: 'include', headers } };
            await PracticeLane.prototype.request.call(lane, 'data');
            await PracticeLane.prototype.request.call(lane, 'import', { method: 'POST', body: '{}' });
            assert.deepEqual(sent.map(s => [s.url, s.init.credentials, Object.fromEntries(s.init.headers)]), [
                ['https://api.test/practice/data', 'include', { accept: 'application/json', authorization: 'Bearer t' }],
                ['https://api.test/practice/import', 'include', { accept: 'application/json', authorization: 'Bearer t', 'content-type': 'application/json' }],
            ], headers.constructor.name);
        }
    } finally {
        globalThis.fetch = real;
    }
});

// ---------------------------------------------------------------- the lane on its page

beforeEach(resetPage);

const LANE_NOW = new Date('2026-11-23T12:00:00Z');
const DEMO = JSON.parse(readFileSync(new URL('../../../public/modules/time-off-request/rules.json', import.meta.url), 'utf8'));

const practiceRule = {
    id: 1, active: 1, type: 'HAND', area: 'MADE', sequence: 1, target: ['page.test'],
    operator_name: 'is_true', criteria: null, sub_rule: null, on_fail: 'RESTRICT', on_pass: 'CONTINUE', reaction: null,
    pass: 'Rule Passed', fail: 'Rule Failed', warn: 'Rule Warns', description: 'A rule already in the practice store.',
    updated_by: 'test@logictapcraft.pkg', updated_at: '2026-11-23 10:00:00', created_at: '2026-11-23 10:00:00',
};

/** Every value already in `kept` stays; a value it lacks is added, a record's fields one by one (the server's merge). */
function merged(kept, given, count) {
    const out = { ...kept };
    for (const [name, value] of Object.entries(given)) {
        if (!(name in out)) {
            out[name] = value;
            count.n += value !== null && typeof value === 'object' ? Object.keys(value).length : 1;
        } else if (out[name] && typeof out[name] === 'object' && value && typeof value === 'object') out[name] = merged(out[name], value, count);
    }
    return out;
}

/**
 * The Practice Lane mounted from a config that names both stores, over a practice store that keeps what it
 * is sent: its rules and its one data source (data), import as the server does it (each rule a copy, its type
 * and area ending _COPY, at the end of its set; the data merged, the values held kept), Run it's evaluate, and
 * the demo's rules at the demo option. `refuse` makes import a 422; `state.rulesDown`, set by a test, makes rules
 * a 500. Every request is in urls, every body in sent.
 */
async function openLane({ rules = [practiceRule], data = null, refuse = false, options = {} } = {}) {
    const urls = [];
    const sent = [];
    const state = { rules: structuredClone(rules), data: structuredClone(data), next: 100 };
    const answer = (body, status = 200) => ({ status, ok: status === 200, json: async () => body });
    const stamped = (held) => ({ data: held, updated_by: 'test@logictapcraft.pkg', updated_at: '2026-11-25 20:00:00', created_at: '2026-11-25 19:00:00' });
    globalThis.fetch = async (url, init = {}) => {
        const method = init.method ?? 'GET';
        urls.push(`${method} ${url}`);
        const body = init.body ? JSON.parse(init.body) : null;
        if (body) sent.push({ url: String(url), body });
        if (String(url) === 'https://host.test/demo/rules.json') return state.demoDown ? answer({}, 404) : answer(structuredClone(DEMO));
        if (!String(url).startsWith('https://api.test/practice/')) return answer({ rules: [structuredClone(baseRule)], operators });
        const action = String(url).slice('https://api.test/practice/'.length);
        if (action === 'rules') return state.rulesDown ? answer({ error: 'The practice store could not be read.' }, 500) : answer({ rules: structuredClone(state.rules), operators });
        if (action === 'data' && method === 'GET') return answer(state.data ? stamped(state.data) : { data: null });
        if (action === 'data') { state.data = body.data; return answer(stamped(body.data)); }
        if (action === 'import') {
            if (refuse) return answer({ error: 'The rule has problems to fix before it can be saved.', errors: { fail: 'Too long.' }, index: 0 }, 422);
            const saved = body.rules.map(r => {
                const type = `${r.type}_COPY`;
                const area = `${r.area}_COPY`;
                const sequence = Math.max(0, ...state.rules.filter(h => h.type === type && h.area === area).map(h => h.sequence)) + 1;
                const rule = { ...structuredClone(r), id: state.next++, type, area, sequence, updated_by: 'test@logictapcraft.pkg' };
                state.rules.push(rule);
                return rule;
            });
            const count = { n: 0 };
            state.data = merged(state.data ?? {}, body.data, count);
            return answer({ rules: saved, added: count.n, ...stamped(state.data) });
        }
        if (action === 'delete') { state.rules = state.rules.filter(r => r.id !== body.id); return answer({ deleted: true, shifted: [] }); }
        if (action === 'evaluate') return answer({ success: true, data: { success: true, conclusion_by: null, conclusion_notice: null, evaluations: [] } });
        return answer({ error: 'no stub' }, 404);
    };
    const root = document.getElementById('root');
    root.replaceChildren();
    root.className = '';
    // Nothing kept between tests unless a test gives a store of its own.
    const lane = new PracticeLane(root, { config: { endpoints: { editor: 'https://api.test/editor', practice: 'https://api.test/practice' } }, storage: null,
        now: () => LANE_NOW, demo: 'https://host.test/demo/rules.json', ...options });
    await lane.mount();
    return { lane, root, urls, sent, state, below: root.querySelector('.ltc-lane-rule'), run: root.querySelector('.ltc-lane-run') };
}

const dialog = () => document.querySelector('.ltc-modal');
const change = (node, value) => { node.value = value; node.dispatchEvent(new window.Event('change', { bubbles: true })); };
const status = (root) => root.querySelector('.ltc-lane-run .ltc-run-status').textContent;
const runIt = async (root) => {
    click(button(root.querySelector('.ltc-lane-run'), 'Run it'));
    await until(() => !button(root.querySelector('.ltc-lane-run'), 'Run it').hasAttribute('aria-busy'), 'Run it to finish');
};

/** A rule as Rule Manager's Export writes it: switched off, one sub-rule, a reference in its criteria. */
const exported = exportRule({
    active: 0, type: 'STATUS', area: 'APPROVED', sequence: 4, target: ['request.days'], operator_name: 'num_<=', criteria: '["{{ policy.max_days }}"]',
    on_fail: 'RESTRICT', on_pass: 'CONTINUE', fail: 'Too many days for O\'Hogan.', pass: 'Within it.', warn: '',
    sub_rule: [{ active: 1, sequence: 4.1, depends: ['request.start'], operator_name: 'days_from_today_>=', criteria: [1], on_fail: 'WARN', on_pass: 'CONTINUE', fail: 'Soon.', pass: 'Later.', warn: 'Soon.' }],
    reaction: null, description: 'Days held to the policy.',
});

async function importText(root, text) {
    click(button(root.querySelector('.ltc-lane-header'), 'Import a rule'));
    type(dialog().querySelector('textarea'), text);
    click(button(dialog(), 'Import it'));
    await until(() => !button(dialog() ?? root, 'Import it')?.disabled, 'the import to answer');
    await flush();
}

test('the Rule Editor has no Practice Lane of its own: the lane is a page of its own', async () => {
    const root = document.getElementById('root');
    root.replaceChildren();
    globalThis.fetch = async () => ({ status: 200, json: async () => ({ rules: [structuredClone(baseRule)], operators }) });
    await new LogicTapcraftEditor(root, { config: { endpoints: { editor: 'https://api.test/editor', practice: 'https://api.test/practice' } } }).mount();
    assert.equal(button(root, 'Practice Lane'), undefined);
    assert.equal(button(root, 'Import the demo rules'), undefined);
});

test('the Practice Lane finds its routes at the config\'s endpoints.practice; an endpoint in code is used in its place', () => {
    const root = document.getElementById('root');
    assert.equal(new PracticeLane(root, { config: { endpoints: { practice: 'https://config.test/practice' } } }).endpoint, 'https://config.test/practice');
    assert.equal(new PracticeLane(root, { config: { endpoints: { practice: '/p' } }, endpoint: 'https://code.test/practice' }).endpoint, 'https://code.test/practice');
    for (const options of [{}, { config: { endpoints: { editor: '/editor' } } }]) {
        assert.throws(() => new PracticeLane(root, options),
            { message: 'PracticeLane: no endpoint: set endpoints.practice in the Tapcraft config, or pass endpoint.' }, JSON.stringify(options));
    }
    assert.throws(() => new PracticeLane(null, { endpoint: '/p' }), { message: 'PracticeLane: a root element is required.' });
});


test('the lane is its own page: its header and its imports, Run it, then the Rule Editor as it ships over the practice store, open', async () => {
    const { root, below, urls } = await openLane();
    assert.deepEqual([...root.children].map(n => n.className), ['ltc-header ltc-lane-header', 'ltc-alert ltc-alert-info ltc-lane-empty', 'ltc-lane-run ltc-run', 'ltc-lane-rule']);
    assert.equal(root.querySelector('.ltc-lane-header .ltc-title').textContent, 'The Practice Lane');
    assert.deepEqual([...root.querySelectorAll('.ltc-lane-imports button')].map(b => b.textContent), ['Import a rule', 'Import the demo rules']);
    assert.equal(root.querySelector('.ltc-wizard'), null, 'no wizard');
    assert.equal(root.querySelector('.ltc-lane-empty').hidden, true, 'the store holds a rule');
    assert.deepEqual(urls, ['GET https://api.test/practice/rules'], 'the practice store\'s rules only: its data source and the demo wait for a click');
    assert.equal(below.tagName, 'DETAILS', 'the Rule Editor card');
    assert.equal(below.open, true, 'open: the rules are the lane\'s work');
    assert.equal(below.querySelector('summary').textContent, 'Your practice rules (the Rule Editor)');
    assert.equal(below.querySelector('.ltc-editor .ltc-title').textContent, 'Rules', 'the page already says it is the Practice Lane');
    assert.equal(below.querySelector('.ltc-empty').textContent, 'Search, or choose a type or an area, to see its rules.', 'no rule listed until the author narrows the list');
    search(below.querySelector('.ltc-search'), 'practice');
    assert.equal(below.querySelector('.ltc-group-title').firstChild.textContent, 'HAND · MADE');
    // The practice store names no reserved sets: nothing is read only, an _COPY of Tapcraft's own sets included.
    assert.equal(below.querySelector('.ltc-reserved'), null, 'no read-only tag');
    assert.ok(below.querySelector('.ltc-toolbar .ltc-search'), 'the search');
    assert.ok(button(below, '+ New rule'));
});

test('an empty lane says how to start; Run it shows only while the practice store holds a rule, the DataSource button in it', async () => {
    const empty = await openLane({ rules: [] });
    assert.equal(empty.run.hidden, true, 'no practice rules: nothing to run');
    assert.equal(empty.root.querySelector('.ltc-lane-empty').hidden, false);
    assert.equal(empty.root.querySelector('.ltc-lane-empty').textContent, 'Nothing here yet. Export a rule from Rule Manager and import it here, start from the demo\'s rules, or add a new rule in the editor below.');

    const held = await openLane({ data: { order: { total: 420 } } });
    assert.equal(held.run.hidden, false);
    assert.equal(button(held.run, 'DataSource Editor').hidden, false, 'in the Run it card');

    await held.lane.editor.remove(1);
    assert.deepEqual(held.state.rules, [], 'deleted in the store');
    assert.equal(held.run.hidden, true, 'the last rule gone: Run it goes too');
    assert.equal(held.root.querySelector('.ltc-lane-empty').hidden, false, 'and the note is back');
});

test('Import a rule: an export comes in as a copy at the end of its _COPY set, switched as it was, its values added to the data source, and Run it picks its set', async () => {
    const { root, sent, state, below, lane } = await openLane({ data: { request: { days: 3 } } });
    await importText(root, exported);

    assert.equal(dialog(), null, 'the dialog closes');
    const [request] = sent.filter(s => s.url.endsWith('/practice/import')).map(s => s.body);
    assert.equal(request.rules.length, 1);
    assert.equal(request.rules[0].type, 'STATUS', 'sent as read: the server names the copy');
    assert.deepEqual(request.data, { request: { days: 0, start: '2026-11-23' }, policy: { max_days: 0 } }, 'a guess for each value it reads, today from the lane\'s now');
    assert.deepEqual(state.data, { request: { days: 3, start: '2026-11-23' }, policy: { max_days: 0 } }, 'the value already held kept');
    const copy = state.rules.find(r => r.id === 100);
    assert.deepEqual([copy.type, copy.area, copy.sequence, copy.active], ['STATUS_COPY', 'APPROVED_COPY', 1, 0]);
    assert.deepEqual([...below.querySelectorAll('.ltc-group-title')].map(t => t.firstChild.textContent), ['STATUS_COPY · APPROVED_COPY'], 'the editor shows its set');
    assert.deepEqual(lane.run.set, { type: 'STATUS_COPY', area: 'APPROVED_COPY' }, 'Run it picks its set');
    assert.deepEqual([...root.querySelectorAll('.ltc-run-set option')].map(o => o.textContent), ['HAND · MADE', 'STATUS_COPY · APPROVED_COPY']);
    assert.equal(status(root), 'Imported rule 100 into STATUS_COPY · APPROVED_COPY. 2 values added to your Practice Lane DataSource: a guess from each check, to change to your own.');

    await importText(root, exported);
    assert.deepEqual(state.rules.filter(r => r.type === 'STATUS_COPY').map(r => [r.id, r.sequence]), [[100, 1], [101, 2]], 'never replacing: the next at the end');
    assert.equal(status(root), 'Imported rule 101 into STATUS_COPY · APPROVED_COPY. 0 values added to your Practice Lane DataSource.');
});

test('Import a rule refused: said in the dialog, which stays open; text that is not one rule never reaches the server', async () => {
    const { root, sent } = await openLane({ refuse: true });
    click(button(root.querySelector('.ltc-lane-header'), 'Import a rule'));
    assert.equal(dialog().getAttribute('aria-label'), 'Import a rule into the Practice Lane');
    type(dialog().querySelector('textarea'), '[1]');
    click(button(dialog(), 'Import it'));
    await flush();
    assert.equal(dialog().querySelector('.ltc-import-problem').textContent, 'This is a list. Import one rule at a time: one JSON object, as Export writes it.');
    assert.equal(sent.length, 0);

    type(dialog().querySelector('textarea'), exported);
    click(button(dialog(), 'Import it'));
    await until(() => dialog().querySelector('.ltc-import-problem').textContent !== '', 'the refusal');
    assert.equal(dialog().querySelector('.ltc-import-problem').textContent, 'The rule has problems to fix before it can be saved. fail: Too long.');
    click(button(dialog(), 'Cancel'));
});

test('Import the demo rules: the demo\'s set comes in as copies, in its order, with a guess for each value it reads', async () => {
    const { root, sent, state, lane } = await openLane({ rules: [] });
    click(button(root.querySelector('.ltc-lane-header'), 'Import the demo rules'));
    await until(() => state.rules.length > 0 && !root.querySelector('.ltc-lane-run').hidden, 'the import');
    await flush();
    const [request] = sent.filter(s => s.url.endsWith('/practice/import')).map(s => s.body);
    assert.deepEqual(request.rules.map(r => r.sequence), [1, 2, 3, 4, 5, 6, 7], 'in their order');
    assert.deepEqual(Object.keys(request.data), ['page', 'request', 'policy', 'holidays', 'employee']);
    assert.ok(state.rules.every(r => r.type === 'LTC_DEMO_FORM_LOAD_COPY' && r.area === 'TIME_OFF_REQUEST_COPY'));
    assert.deepEqual(lane.run.set, { type: 'LTC_DEMO_FORM_LOAD_COPY', area: 'TIME_OFF_REQUEST_COPY' });
    assert.equal(root.querySelector('.ltc-lane-empty').hidden, true);
    assert.equal(status(root), 'Imported 7 rules into LTC_DEMO_FORM_LOAD_COPY · TIME_OFF_REQUEST_COPY. 12 values added to your Practice Lane DataSource: a guess from each check, to change to your own.');
});

test('the demo rules that can\'t be read are said; demo: false shows no such button; anything else is refused by name', async () => {
    const { root, state } = await openLane({ rules: [] });
    state.demoDown = true;
    click(button(root.querySelector('.ltc-lane-header'), 'Import the demo rules'));
    await until(() => !root.querySelector('.ltc-lane-run').hidden, 'the answer');
    assert.equal(status(root), 'The demo\'s rules could not be read: answered 404');

    const none = await openLane({ options: { demo: false } });
    assert.deepEqual([...none.root.querySelectorAll('.ltc-lane-imports button')].map(b => b.textContent), ['Import a rule']);
    assert.throws(() => new PracticeLane(document.getElementById('root'), { endpoint: '/p', demo: 7 }),
        { message: 'PracticeLane: demo is where the demo\'s rules are read from, or false: 7' });
    assert.ok(DEMO_RULES.endsWith('/public/modules/time-off-request/rules.json'), 'the demo\'s rules beside the lane, in the package');
});

test('Run it runs the set picked on the saved data source; before one is saved it says so and sends nothing', async () => {
    const before = await openLane();
    await runIt(before.root);
    assert.equal(status(before.root), 'Nothing to run on yet: import a rule, and its values are added to the Practice Lane DataSource, or add your own there.');
    assert.equal(before.sent.length, 0);

    const other = { ...practiceRule, id: 2, type: 'OTHER', area: 'SET' };
    const { root, sent, state, urls, lane } = await openLane({ rules: [practiceRule, other], data: { order: { number: 'A-1001', total: 420 } } });
    assert.equal(urls.includes('GET https://api.test/practice/data'), false, 'not read at mount');
    assert.deepEqual([...root.querySelectorAll('.ltc-run-set option')].map(o => o.textContent), ['HAND · MADE', 'OTHER · SET']);
    await runIt(root);
    assert.deepEqual(sent.filter(s => s.url.endsWith('/evaluate')).map(s => s.body),
        [{ type: 'HAND', area: 'MADE', data_sources: { order: { number: 'A-1001', total: 420 } }, log_levels: ['CRITICAL', 'ERROR', 'WARN', 'INFO', 'DEBUG'] }]);

    change(root.querySelector('.ltc-run-set'), '1');
    state.data = { order: { number: "O'Hogan 7", total: 999 } };
    await runIt(root);
    const second = sent.filter(s => s.url.endsWith('/evaluate')).map(s => s.body)[1];
    assert.deepEqual([second.type, second.area, second.data_sources], ['OTHER', 'SET', state.data], 'the set picked, on what the store holds now');
    assert.equal(lane.run.now, lane.now, 'Run it is handed the lane\'s now');
});

// ---------------------------------------------------------------- the Practice Lane, kept between visits, and its docs links

/** A browser store: what it holds, as text, by key. */
function store(held = {}) {
    const map = new Map(Object.entries(held));
    return { map, getItem: (k) => (map.has(k) ? map.get(k) : null), setItem: (k, v) => { map.set(k, String(v)); } };
}
const keptIn = (storage) => JSON.parse(storage.map.get('logictapcraft.practice-lane'));

test('the Run it card\'s fold and its set are kept, and the next visit opens as it was left', async () => {
    const storage = store();
    const other = { ...practiceRule, id: 2, type: 'OTHER', area: 'SET' };
    const first = await openLane({ rules: [practiceRule, other], options: { storage } });
    const fold = () => first.root.querySelector('.ltc-lane-run details.ltc-run-fold');
    assert.equal(fold().open, true, 'open on a first visit');
    fold().open = false;
    fold().dispatchEvent(new window.Event('toggle'));
    change(first.root.querySelector('.ltc-run-set'), '1');
    assert.deepEqual(keptIn(storage), { set: { type: 'OTHER', area: 'SET' }, runOpen: false });

    const again = await openLane({ rules: [practiceRule, other], options: { storage } });
    assert.equal(again.root.querySelector('.ltc-lane-run details.ltc-run-fold').open, false);
    assert.deepEqual(again.lane.run.set, { type: 'OTHER', area: 'SET' });
    assert.equal(again.root.querySelector('.ltc-run-set').value, '1');

    const gone = await openLane({ rules: [practiceRule], options: { storage } });
    assert.deepEqual(gone.lane.run.set, { type: 'HAND', area: 'MADE' }, 'a kept set no longer there: the first');
    const broken = await openLane({ options: { storage: store({ 'logictapcraft.practice-lane': '{"set": [1], "runOpen": "x"}' }) } });
    assert.deepEqual(broken.lane.run.set, { type: 'HAND', area: 'MADE' }, 'what was kept is read with care');
    const failing = { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } };
    const blocked = await openLane({ options: { storage: failing } });
    assert.equal(blocked.run.hidden, false, 'a store that fails keeps nothing, and nothing breaks');
});

test('the header and Run it link to their docs pages, at the host\'s address or the product\'s public docs; false links nothing', async () => {
    const hrefs = (node) => [...node.querySelectorAll('a.ltc-docs-link')].map(a => a.getAttribute('href'));
    const site = await openLane({ options: { docs: '/docs/{page}' } });
    assert.deepEqual(hrefs(site.root.querySelector('.ltc-lane-header')), ['/docs/guides/practice-lane']);
    assert.deepEqual(hrefs(site.run), ['/docs/concepts/evaluation-model#tap-rules', '/docs/reference/data-sources'], 'what a tap\'s rules are, above the picker; what a data source is, above the DataSource Editor');
    assert.deepEqual([...site.run.querySelectorAll('.ltc-run-help')].map(p => p.textContent), [
        'A tap\'s rules are every rule of one type and area, run top to bottom in sequence order: your app asks for one by its type and area. Tap Rules ↗ (opens in a new tab)',
        'A data source is the data your rules read, each value named source.field (request.days). Here it is yours to fill in and change, and Run it runs on it. Data sources ↗ (opens in a new tab)']);
    assert.equal(site.run.querySelector('.ltc-run-data').lastElementChild, button(site.run, 'DataSource Editor'), 'the note directly above the button');
    const plain = await openLane();
    assert.equal(hrefs(plain.root.querySelector('.ltc-lane-header'))[0], 'https://github.com/HogansDesign/logictapcraft/blob/main/docs/guides/practice-lane.md', 'the public docs by default');
    const none = await openLane({ options: { docs: false } });
    assert.equal(none.root.querySelectorAll('.ltc-lane-header a, .ltc-lane-run a').length, 0);
    for (const docs of ['/docs/', '', 7]) {
        assert.throws(() => new PracticeLane(document.getElementById('root'), { endpoint: '/p', docs }),
            { message: `Invalid docs address: ${JSON.stringify(docs)} (an address with a {page} slot, such as "/docs/{page}", or false for none)` });
    }
});

test('the Practice Lane DataSource: the saved data in a modal, Your data beside the Practice Data Source, its own Save', async () => {
    const { root, sent, state, urls } = await openLane({ data: { order: { number: 'A-1001', total: 420, due: '2026-12-01', rush: true, note: null } } });
    assert.equal(urls.includes('GET https://api.test/practice/data'), false, 'not read at mount');
    click(button(root.querySelector('.ltc-lane-run'), 'DataSource Editor'));
    await flush();
    assert.deepEqual(urls.filter(u => u.endsWith('/practice/data')), ['GET https://api.test/practice/data'], 'read as the button is clicked');
    const modalNode = dialog();
    assert.equal(modalNode.getAttribute('aria-label'), 'Practice Lane DataSource');
    const rows = () => [...modalNode.querySelectorAll('.ltc-data-row')];
    const shown = () => JSON.parse(modalNode.querySelector('.ltc-data-json').textContent.split('\n\n(')[0]);
    assert.deepEqual(rows().map(r => [r.querySelector('.ltc-data-key').value, r.querySelector('select[aria-label$=": type"]').value]),
        [['order.number', 'TEXT'], ['order.total', 'NUMBER'], ['order.due', 'DATE'], ['order.rush', 'YESNO'], ['order.note', 'EMPTY']], 'each type read from its value');
    assert.ok(modalNode.querySelector('.ltc-data-side > .ltc-data + .ltc-data-source'), 'the rows beside the Practice Data Source');
    assert.deepEqual(shown(), state.data, 'the data as saved');

    change(rows()[0].querySelector('select'), 'EMPTY');
    assert.equal(rows()[0].querySelector('.ltc-data-value').textContent, 'holds nothing');
    assert.equal(modalNode.ownerDocument.activeElement, rows()[0].querySelector('.ltc-data-type'), 'retyped, the rows drawn again, the focus stays on its type');
    change(rows()[0].querySelector('select'), 'TEXT');
    assert.equal(rows()[0].querySelector('.ltc-data-value').value, 'A-1001', 'its text kept');
    type(rows()[1].querySelector('.ltc-data-value'), '4 20');
    assert.equal(rows()[1].querySelector('.ltc-data-error').textContent, 'Not a number. Type digits, like 420 or 19.99.');
    assert.match(modalNode.querySelector('.ltc-data-json').textContent, /\(1 left out until fixed\)$/);
    const wrong = rows()[1].querySelector('.ltc-data-value');
    assert.equal(wrong.getAttribute('aria-invalid'), 'true', 'a wrong value says so to a screen reader');
    assert.equal(modalNode.ownerDocument.getElementById(wrong.getAttribute('aria-describedby')).textContent, 'Not a number. Type digits, like 420 or 19.99.');
    assert.equal(rows()[0].querySelector('.ltc-data-value').hasAttribute('aria-invalid'), false, 'a right one says nothing wrong');
    assert.deepEqual([rows()[1].getAttribute('aria-label'), rows()[1].querySelector('.ltc-data-key').getAttribute('aria-label')], ['Value 2', 'Value 2: key']);
    assert.equal(modalNode.querySelector('.ltc-data-json').getAttribute('aria-label'), 'The Practice Data Source, as JSON');
    click(button(modalNode, 'Save'));
    await flush();
    assert.equal(modalNode.querySelector('.ltc-data-status').textContent, '1 value to fix first: each says what is wrong.');
    assert.equal(sent.some(s => s.url.endsWith('/practice/data')), false, 'nothing sent while a value is wrong');

    type(rows()[1].querySelector('.ltc-data-value'), '500');
    assert.equal(rows()[1].querySelector('.ltc-data-value').hasAttribute('aria-invalid'), false, 'fixed, it says nothing wrong');
    click(button(modalNode, '+ Add a value'));
    type(rows()[5].querySelector('input.ltc-data-key'), 'customer.vip');
    change(rows()[5].querySelector('select[aria-label$=": type"]'), 'YESNO');
    assert.deepEqual([...rows()[5].querySelectorAll('[aria-label]')].map(n => n.getAttribute('aria-label')),
        ['Value 6: key', 'Value 6: value', 'Value 6: type', 'Remove value 6'], 'named by its place, whatever its key says');
    type(rows()[5].querySelector('input.ltc-data-key'), 'order.total');
    assert.equal(rows()[5].querySelector('.ltc-data-error').textContent, 'order.total is named twice. Keep one.');
    type(rows()[5].querySelector('input.ltc-data-key'), 'customer.vip');
    click(rows()[4].querySelector('button[aria-label^="Remove"]'));
    assert.equal(modalNode.ownerDocument.activeElement, rows()[4].querySelector('.ltc-data-key'), 'removed, the focus is on the row now in its place');
    click(button(modalNode, 'Save'));
    await flush();

    const saved = sent.filter(s => s.url.endsWith('/practice/data')).map(s => s.body);
    assert.deepEqual(saved, [{ data: { order: { number: 'A-1001', total: 500, due: '2026-12-01', rush: true }, customer: { vip: true } } }]);
    assert.equal(modalNode.querySelector('.ltc-data-status').textContent, 'Saved: 5 values.');
    assert.deepEqual(state.data, saved[0].data, 'and the store holds it');
    click(button(modalNode, 'Close'));
    assert.equal(dialog(), null);
});

test('the Practice Lane DataSource shows a source that is not a record, and Save waits until it is removed', async () => {
    const { root, sent } = await openLane({ data: { flag: true, order: { total: 420 } } });
    click(button(root.querySelector('.ltc-lane-run'), 'DataSource Editor'));
    await flush();
    const modalNode = dialog();
    const rows = () => [...modalNode.querySelectorAll('.ltc-data-row')];
    assert.deepEqual([rows()[0].querySelector('.ltc-data-key').value, rows()[0].querySelector('.ltc-data-value').textContent, rows()[0].querySelector('.ltc-muted').textContent],
        ['flag', 'true', 'not a record'], 'shown, never dropped');
    assert.equal(rows()[0].querySelector('.ltc-data-error').textContent, 'Source flag is not a record: a record is an object of fields, {"total": 420}.');
    click(button(modalNode, 'Save'));
    await flush();
    assert.equal(sent.some(s => s.url.endsWith('/practice/data')), false, 'nothing sent while it is there');

    click(rows()[0].querySelector('button[aria-label^="Remove"]'));
    click(button(modalNode, 'Save'));
    await flush();
    assert.deepEqual(sent.filter(s => s.url.endsWith('/practice/data')).map(s => s.body), [{ data: { order: { total: 420 } } }], 'removed by the author, then saved');
    click(button(modalNode, 'Close'));
});

test('a data source that can\'t be read is said in Run it, and nothing runs; none saved, the DataSource modal opens empty', async () => {
    const { root, sent, lane } = await openLane();
    const card = root.querySelector('.ltc-lane-run');
    const fetch = globalThis.fetch;
    globalThis.fetch = async (url, init) => (String(url).endsWith('/practice/data')
        ? { status: 500, json: async () => ({ error: 'The store is down.' }) } : fetch(url, init));
    click(button(card, 'Run it'));
    await until(() => !button(card, 'Run it').hasAttribute('aria-busy'), 'Run it to finish');
    assert.equal(card.querySelector('.ltc-run-status').textContent, 'The Practice Lane DataSource could not be read: The store is down.');
    assert.equal(sent.some(s => s.url.endsWith('/evaluate')), false, 'nothing run');
    click(button(card, 'DataSource Editor'));
    await flush();
    assert.equal(dialog(), null, 'no modal over a store that answered nothing');
    assert.equal(card.querySelector('.ltc-run-status').textContent, 'The Practice Lane DataSource could not be read: The store is down.');

    globalThis.fetch = fetch;
    assert.equal(await lane.loadData(), null, 'none saved');
    click(button(card, 'DataSource Editor'));
    await flush();
    assert.equal(dialog().getAttribute('aria-label'), 'Practice Lane DataSource');
    assert.equal(dialog().querySelectorAll('.ltc-data-row').length, 0, 'empty: values to add');
    click(button(dialog(), 'Close'));
});

test('PracticeLane.request() answers a fetch that throws as not ok, status 0, its text the error: it never throws', async () => {
    const { lane } = await openLane();
    globalThis.fetch = async () => { throw new TypeError('Failed to fetch'); };
    assert.deepEqual(await lane.request('data'), { ok: false, status: 0, body: { error: 'Failed to fetch' } });
});

test('the DataSource modal says why a save was refused, in the server\'s words, stays open, and never calls onSaved', async () => {
    const { openDataSource } = await import(new URL('../../../public/editor/practice-data.js', import.meta.url));
    let saved = 0;
    const answers = [
        { ok: false, status: 422, body: { error: "The data source can't be saved: request.days is not a number." } },
        { ok: false, status: 0, body: null },
    ];
    openDataSource({ data: { request: { days: 3 } }, save: async () => answers.shift(), onSaved: () => { saved += 1; } });
    const status = () => dialog().querySelector('.ltc-data-status').textContent;

    click(button(dialog(), 'Save'));
    await flush();
    assert.equal(status(), "Not saved: The data source can't be saved: request.days is not a number.");
    click(button(dialog(), 'Save'));
    await flush();
    assert.equal(status(), 'Not saved: the server could not be asked', 'no answer at all');
    assert.equal(saved, 0, 'onSaved never called');
    assert.ok(dialog(), 'the modal stays open');
});
