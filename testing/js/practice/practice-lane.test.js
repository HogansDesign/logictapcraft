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

const { PracticeLane, setsOf, DEMO_RULES, SANDBOX_KEY, sandboxKey } = await import(new URL('../../../public/editor/practice-lane.js', import.meta.url));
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
 * the demo's rules at the demo option, and the Tapcraft Sources the host offers (`sources`; POST source imports
 * `worked`, the source's answer and a sample beside it, or `state.sourceDown` makes it a 503, `state.asksItself` one with no copy to refresh). `refuse` makes import
 * a 422; `state.rulesDown`, set by a test, makes rules a 500; `state.hold`, an action's answer held until a promise
 * settles. Every request is in urls, every body in sent.
 */
async function openLane({ rules = [practiceRule], data = null, refuse = false, options = {}, sources = [], sandbox = false } = {}) {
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
        // The host's refresh: the source's provider asked again, so its copy is there (or, state.refreshDown, it stays down).
        if (String(url).startsWith('https://api.test/data-source/')) {
            if (state.refreshDown) return answer({ success: false, error: 'NHTSA could not be reached.' }, 502);
            state.sourceDown = false;
            return answer({ success: true, data: { outcomes: { Ford_F_150_2021: 'refreshed' } } });
        }
        if (String(url) === 'https://host.test/demo/rules.json') return state.demoDown ? answer({}, 404) : answer(structuredClone(DEMO));
        if (!String(url).startsWith('https://api.test/practice/')) return answer({ rules: [structuredClone(baseRule)], operators });
        const action = String(url).slice('https://api.test/practice/'.length);
        // A test holds one action's answer (state.hold = {action, until}) to make a later request come back first.
        if (state.hold?.action === action) await state.hold.until;
        if (action === 'rules') return state.rulesDown ? answer({ error: 'The practice store could not be read.' }, 500) : answer({ rules: structuredClone(state.rules), operators });
        if (action === 'data' && method === 'GET') return answer(state.data ? stamped(state.data) : { data: null });
        if (action === 'data') { state.data = body.data; return answer(stamped(body.data)); }
        if (action === 'sources') return answer({ sources: structuredClone(sources), sandbox });
        if (action.startsWith('sandbox')) {
            // The host's fence, as the server keeps it: one sandbox per tab key and choice, never in the practice store.
            const at = `${body.key}/${body.choice}`;
            if (action === 'sandbox') {
                if (state.sourceDown && body.choice !== 'demo') return answer({ error: 'NHTSA could not be read: no copy of it is kept, or the one kept could not be read, so no sandbox was opened. Refresh it, then pick it again.', reason: 'fetch_failed', source: 'recalls', provider: 'NHTSA', refreshable: !state.asksItself }, 503);
                const rules = body.choice === 'demo' ? body.rules : WORKED.map(r => ({ ...structuredClone(r), active: 1 }));
                const kept = { choice: body.choice, label: body.choice === 'demo' ? body.label : 'NHTSA', rules, data: body.choice === 'demo' ? body.data : { recalls: { is_stale: false }, trip: { car: 'Ford_F_150_2021' } } };
                state.sandboxes = { ...(state.sandboxes ?? {}), [at]: kept };
                return answer({ ...structuredClone(kept), sets: [...new Set(rules.map(r => `${r.type} · ${r.area}`))] });
            }
            const kept = state.sandboxes?.[at];
            if (!kept) return answer({ error: 'This sandbox is gone: pick its worked rules again for a fresh one.', reason: 'no_sandbox_open' }, 404);
            if (action === 'sandbox_data') {
                if ('data' in body) kept.data = body.data;
                return answer({ data: structuredClone(kept.data) });
            }
            if (action === 'sandbox_evaluate') return answer({ success: true, data: { success: false, conclusion_by: 1, conclusion_notice: 'Pick another car.', evaluations: [] }, log: [] });
            if (action === 'sandbox_transfer') {
                const saved = kept.rules.map(r => ({ ...structuredClone(r), id: state.next++, type: `${r.type}_COPY`, area: `${r.area}_COPY` }));
                const replaced = saved.filter(r => state.rules.some(h => h.type === r.type && h.area === r.area && h.sequence === r.sequence)).length;
                state.rules = [...state.rules.filter(h => !saved.some(r => r.type === h.type && r.area === h.area && r.sequence === h.sequence)), ...saved];
                return answer({ rules: saved, replaced, data: kept.data, source: kept.label });
            }
        }
        if (action === 'source') {
            if (state.sourceDown) return answer({ error: 'NHTSA could not be read: no copy of it is kept, or the one kept could not be read, so nothing was imported. Refresh it, then import again.', reason: 'fetch_failed', source: 'recalls', provider: 'NHTSA', refreshable: !state.asksItself }, 503);
            const saved = WORKED.map(r => ({ ...structuredClone(r), id: state.next++, type: `${r.type}_COPY`, area: `${r.area}_COPY`, active: 1 }));
            state.rules.push(...saved);
            const count = { n: 0 };
            state.data = merged(state.data ?? {}, { recalls: { is_stale: false }, trip: { car: 'Ford_F_150_2021' } }, count);
            return answer({ rules: saved, added: count.n, ...stamped(state.data), source: sources.find(x => x.source === body.source) });
        }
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

/** A Tapcraft Source's worked rules, as the host's POST source imports them. */
const WORKED = [1, 2].map(sequence => ({ type: 'LTC_NHTSA_RECALLS', area: 'CHECK_OUT', sequence, target: ['recall.do_not_drive'], operator_name: 'num_=', criteria: [0],
    on_fail: 'RESTRICT', on_pass: 'CONTINUE', fail: 'Pick another car.', pass: 'No do-not-drive recall.', warn: '', sub_rule: null, reaction: null, description: '' }));
const NHTSA = { source: 'recalls', provider: 'NHTSA', sets: ['LTC_NHTSA_RECALLS · CHECK_OUT'] };

/** Picks worked rules ('' the demo's, else a source's name) and clicks Import them. */
const importWorked = (root, value) => {
    const pick = root.querySelector('#ltc-lane-worked');
    pick.value = value;
    click(button(root.querySelector('.ltc-lane-header'), 'Import them'));
};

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
    assert.equal(button(root, 'Import them'), undefined);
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
    assert.deepEqual([...root.children].map(n => n.className), ['ltc-header ltc-lane-header', 'ltc-alert ltc-alert-info ltc-lane-empty', 'ltc-alert ltc-alert-info ltc-lane-sandbox', 'ltc-lane-run ltc-run', 'ltc-lane-rule']);
    assert.equal(root.querySelector('.ltc-lane-sandbox').hidden, true, 'no sandbox: the host keeps none');
    assert.equal(root.querySelector('.ltc-lane-header .ltc-title').textContent, 'The Practice Lane');
    assert.deepEqual([...root.querySelectorAll('.ltc-lane-imports button')].map(b => b.textContent), ['Import them', 'Refresh', 'Import a rule'], 'Rules from at the left, Import a rule at the far right');
    assert.deepEqual([...root.querySelectorAll('#ltc-lane-worked option')].map(o => [o.value, o.textContent]), [['', 'The demo: Time Off Request']], 'the demo\'s worked rules; the host offers no Tapcraft Source');
    assert.equal(root.querySelector('label[for="ltc-lane-worked"]').textContent, 'Rules from');
    assert.equal(root.querySelector('.ltc-wizard'), null, 'no wizard');
    assert.equal(root.querySelector('.ltc-lane-empty').hidden, true, 'the store holds a rule');
    assert.deepEqual(urls, ['GET https://api.test/practice/rules', 'GET https://api.test/practice/sources'], 'the practice store\'s rules, and which Tapcraft Sources the host offers: its data source and the demo wait for a click');
    assert.equal(below.tagName, 'DETAILS', 'the Rule Editor card');
    assert.equal(below.open, true, 'open: the store holds rules, and they are the lane\'s work');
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
    assert.equal(empty.root.querySelector('.ltc-lane-empty').textContent, 'Nothing here yet. Export a rule from Rule Manager and import it here, start from worked rules, or open the Rule Editor below to add a new rule.');
    assert.equal(empty.below.open, false, 'no practice rules: the Rule Editor opens folded');

    const held = await openLane({ data: { order: { total: 420 } } });
    assert.equal(held.run.hidden, false);
    assert.equal(button(held.run, 'DataSource Editor').hidden, false, 'in the Run it card');

    await held.lane.editor.remove(1);
    assert.deepEqual(held.state.rules, [], 'deleted in the store');
    assert.equal(held.run.hidden, true, 'the last rule gone: Run it goes too');
    assert.equal(held.root.querySelector('.ltc-lane-empty').hidden, false, 'and the note is back');
    assert.equal(held.below.open, true, 'folded only as the lane opens: the reader\'s editor never folds under them');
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

test('the demo\'s worked rules: its set comes in as copies, in its order, with a guess for each value it reads', async () => {
    const { root, sent, state, lane } = await openLane({ rules: [] });
    importWorked(root, '');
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

test('the demo rules that can\'t be read are said; demo: false offers none; anything else is refused by name', async () => {
    const { root, state } = await openLane({ rules: [] });
    state.demoDown = true;
    importWorked(root, '');
    await until(() => !root.querySelector('.ltc-lane-run').hidden, 'the answer');
    assert.equal(status(root), 'The demo\'s rules could not be read: answered 404');

    const none = await openLane({ options: { demo: false } });
    assert.equal(none.root.querySelector('.ltc-lane-worked').hidden, true, 'no demo and no Tapcraft Source: no worked rules to offer');
    assert.throws(() => new PracticeLane(document.getElementById('root'), { endpoint: '/p', demo: 7 }),
        { message: 'PracticeLane: demo is where the demo\'s rules are read from, or false: 7' });
    assert.ok(DEMO_RULES.endsWith('/public/modules/time-off-request/rules.json'), 'the demo\'s rules beside the lane, in the package');
});

test('each Tapcraft Source the host offers is a choice by its provider, after the demo\'s; one picked comes in with what it answers', async () => {
    const { root, sent, state, lane } = await openLane({ rules: [], sources: [NHTSA], options: { demoLabel: 'Acme-Demo: Time Off Request' } });
    assert.deepEqual([...root.querySelectorAll('#ltc-lane-worked option')].map(o => [o.value, o.textContent]), [['', 'Acme-Demo: Time Off Request'], ['recalls', 'NHTSA']]);
    importWorked(root, 'recalls');
    await until(() => state.rules.length > 0 && !root.querySelector('.ltc-lane-run').hidden, 'the import');
    await flush();
    assert.deepEqual(sent.filter(s => s.url.endsWith('/practice/source')).map(s => s.body), [{ source: 'recalls' }], 'the host asks the source and imports: the lane names it');
    assert.equal(sent.some(s => s.url.endsWith('/practice/import')), false);
    assert.deepEqual(lane.run.set, { type: 'LTC_NHTSA_RECALLS_COPY', area: 'CHECK_OUT_COPY' });
    assert.equal(status(root), 'Imported 2 rules into LTC_NHTSA_RECALLS_COPY · CHECK_OUT_COPY from NHTSA, with what it answers now and an example made from it. 2 values added to your Practice Lane DataSource.');
});

test('a Tapcraft Source that can\'t be read just now imports nothing, and says why; the demo alone offers only the demo', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA] });
    state.sourceDown = true;
    importWorked(root, 'recalls');
    await until(() => !root.querySelector('.ltc-lane-run').hidden, 'the answer');
    assert.equal(status(root), 'Not imported: NHTSA could not be read: no copy of it is kept, or the one kept could not be read, so nothing was imported. Refresh it, then import again.');
    assert.deepEqual(state.rules, []);
    assert.equal(root.querySelector('.ltc-lane-worked').querySelector('button[hidden]')?.textContent, 'Refresh', 'no refresh address given: no Refresh button');

    const plain = await openLane({ options: { demo: false }, sources: [NHTSA] });
    assert.deepEqual([...plain.root.querySelectorAll('#ltc-lane-worked option')].map(o => o.textContent), ['NHTSA'], 'no demo: the Tapcraft Sources alone');
});

/** A tab's storage, as sessionStorage keeps it: the sandbox key alone. */
const tabStorage = () => {
    const kept = new Map();
    return { getItem: (k) => kept.get(k) ?? null, setItem: (k, v) => kept.set(k, String(v)), kept };
};

test('with a host that keeps sandboxes, Rules from opens on Personal; a pick opens a sandbox at once, read only, said for this tab alone', async () => {
    const tab = tabStorage();
    const { root, sent, state, lane } = await openLane({ rules: [practiceRule], sources: [NHTSA], sandbox: true, options: { tabStorage: tab } });
    assert.deepEqual([...root.querySelectorAll('#ltc-lane-worked option')].map(o => o.textContent), ['Personal: the lane\'s rules, your own data', 'The demo: Time Off Request', 'NHTSA']);
    assert.equal(button(root.querySelector('.ltc-lane-header'), 'Import them').hidden, true, 'a pick opens; nothing is imported');

    change(root.querySelector('#ltc-lane-worked'), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');
    const key = tab.kept.get(SANDBOX_KEY);
    assert.match(key, /^[0-9a-f]{32}$/, 'a random key, kept by the tab');
    assert.deepEqual(sent.filter(s => s.url.endsWith('/practice/sandbox')).map(s => s.body), [{ key, choice: 'recalls' }]);
    assert.match(root.querySelector('.ltc-lane-sandbox-text').textContent, /^Sandbox: NHTSA's worked rules, read only\. Yours for this tab \(and a copy of it you make\): it is gone when you close them\./);
    assert.equal(root.querySelectorAll('.ltc-lane-sandbox-table tbody tr').length, 2, 'its rules, shown read only');
    assert.equal(root.querySelector('.ltc-lane-rule').hidden, true, 'Personal\'s editor waits');
    assert.deepEqual(lane.run.set, { type: 'LTC_NHTSA_RECALLS', area: 'CHECK_OUT' }, 'Run it runs the sandbox\'s set');
    assert.deepEqual(state.rules.map(r => r.id), [practiceRule.id], 'nothing written to the practice store');
    assert.equal(sandboxKey(tab), key, 'the same key for the tab from then on');
});

test('in a sandbox, Run it and the DataSource Editor work on it; Reset sandbox opens it fresh', async () => {
    const { root, sent, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(root.querySelector('#ltc-lane-worked'), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');
    await runIt(root);
    const asked = sent.find(s => s.url.endsWith('/practice/sandbox_evaluate')).body;
    assert.deepEqual([asked.choice, asked.type, asked.area, asked.data_sources], ['recalls', 'LTC_NHTSA_RECALLS', 'CHECK_OUT', { recalls: { is_stale: false }, trip: { car: 'Ford_F_150_2021' } }], 'the PHP engine runs the sandbox, on its data');
    assert.equal(sent.some(s => s.url.endsWith('/practice/evaluate')), false, 'never the practice store\'s');

    const [at] = Object.keys(state.sandboxes);
    state.sandboxes[at].data.trip.car = 'Mine';
    const said = () => root.querySelector('.ltc-lane-sandbox-said').textContent;
    assert.equal(button(root.querySelector('.ltc-lane-sandbox'), 'Reset sandbox').getAttribute('aria-describedby'), 'ltc-lane-reset-help', 'the button says what it does');
    assert.equal(root.querySelector('#ltc-lane-reset-help').textContent, 'Starts again from the source as it answers now: your changes to its data are gone.');
    click(button(root.querySelector('.ltc-lane-sandbox'), 'Reset sandbox'));
    assert.equal(said(), 'Starting fresh…', 'said at once, beside the button');
    await until(() => said().startsWith('Fresh'), 'the fresh open');
    assert.equal(said(), 'Fresh: the sandbox is on what NHTSA answers now; your changes to its data are gone.');
    assert.equal(root.querySelector('.ltc-lane-sandbox-said').getAttribute('role'), 'status', 'announced');
    assert.equal(state.sandboxes[at].data.trip.car, 'Ford_F_150_2021', 'every change gone');
});

test('Transfer a copy upserts the sandbox into Personal, and a second transfer replaces rather than duplicates', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(root.querySelector('#ltc-lane-worked'), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');
    const said = () => root.querySelector('.ltc-lane-sandbox-said').textContent;
    click(button(root.querySelector('.ltc-lane-sandbox'), 'Transfer a copy'));
    assert.equal(said(), 'Transferring a copy into Personal…', 'said at once, beside the button');
    await until(() => said().startsWith('Transferred'), 'the transfer');
    assert.equal(said(), 'Transferred a copy: 2 rules into LTC_NHTSA_RECALLS_COPY · CHECK_OUT_COPY (0 replaced, 2 new), and the sandbox\'s values into your Practice Lane DataSource. Go to Personal');
    click(button(root.querySelector('.ltc-lane-sandbox'), 'Transfer a copy'));
    // What the lane says of the host's answer; that the host never duplicates is the server's to prove (PracticeSandboxControllerTest).
    await until(() => said().includes('(2 replaced, 0 new)'), 'the second transfer');

    click(button(root.querySelector('.ltc-lane-sandbox-said'), 'Go to Personal'));
    await flush();
    assert.equal(root.querySelector('#ltc-lane-worked').value, 'personal:', 'Rules from says Personal');
    assert.equal(root.querySelector('.ltc-lane-sandbox').hidden, true, 'Personal: the sandbox put away');
    assert.equal(root.querySelector('.ltc-lane-rule').hidden, false, 'Personal\'s editor, with the copies in it');
});

test('a sandbox whose source can\'t be read is not opened, and says why; the demo\'s sandbox holds its rules and a guess for each value', async () => {
    const { root, sent, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage(), demoLabel: 'Acme-Demo: Time Off Request' } });
    state.sourceDown = true;
    change(root.querySelector('#ltc-lane-worked'), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-run').hidden && status(root).startsWith('No sandbox'), 'the refusal');
    assert.equal(status(root), 'No sandbox opened: NHTSA could not be read: no copy of it is kept, or the one kept could not be read, so no sandbox was opened. Refresh it, then pick it again.');
    assert.equal(root.querySelector('.ltc-lane-sandbox').hidden, true);

    change(root.querySelector('#ltc-lane-worked'), '');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the demo\'s sandbox');
    const opened = sent.filter(s => s.url.endsWith('/practice/sandbox')).at(-1).body;
    assert.deepEqual([opened.choice, opened.label, opened.rules.length, Object.keys(opened.data)], ['demo', 'Acme-Demo: Time Off Request', 7, ['page', 'request', 'policy', 'holidays', 'employee']]);
    assert.match(root.querySelector('.ltc-lane-sandbox-text').textContent, /^Sandbox: Acme-Demo: Time Off Request's worked rules, read only\./);
});

/** A promise and the function that settles it: an answer held until a test lets it go. */
const held = () => {
    let release;
    const until = new Promise(resolve => { release = resolve; });
    return { until, release };
};
const pick = (root) => root.querySelector('#ltc-lane-worked');
const PERSONAL_PICK = (root) => pick(root).options[0].value;

test('a sandbox that opens after the student picked Personal is never shown: the lane and the picker agree', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    const gate = held();
    state.hold = { action: 'sandbox', until: gate.until };
    change(pick(root), 'recalls');
    change(pick(root), PERSONAL_PICK(root));
    gate.release();
    await flush();
    await flush();

    assert.equal(root.querySelector('.ltc-lane-sandbox').hidden, true, 'the late sandbox left unshown');
    assert.equal(root.querySelector('.ltc-lane-rule').hidden, false, 'Personal\'s editor shown');
    assert.equal(pick(root).value, PERSONAL_PICK(root));
});

test('the DataSource Editor saves to what it opened on: Personal\'s data never lands in a sandbox opened behind it', async () => {
    const { root, state } = await openLane({ data: { order: { total: 1 } }, sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    const gate = held();
    state.hold = { action: 'sandbox', until: gate.until };
    change(pick(root), 'recalls');
    click(button(root.querySelector('.ltc-lane-run'), 'DataSource Editor'));
    await until(() => dialog(), 'the editor, on Personal');
    gate.release();
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox, behind it');
    state.data = null;
    click(button(dialog(), 'Save'));
    await until(() => document.querySelector('.ltc-data-status').textContent.startsWith('Saved'), 'the save');

    assert.deepEqual(state.data, { order: { total: 1 } }, 'saved to Personal');
    assert.deepEqual(Object.values(state.sandboxes)[0].data, { recalls: { is_stale: false }, trip: { car: 'Ford_F_150_2021' } }, 'the sandbox as it opened');
});

test('a sandbox\'s data that comes after the student went to Personal opens no editor there', async () => {
    const { root, lane, state } = await openLane({ sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(pick(root), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');
    const gate = held();
    state.hold = { action: 'sandbox_data', until: gate.until };
    const opening = lane.openData();
    change(pick(root), PERSONAL_PICK(root));
    gate.release();

    assert.equal(await opening, null);
    assert.equal(dialog(), null, 'the late answer left unshown');
});

test('a pick that opens no sandbox puts the picker back on what the lane shows', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    state.sourceDown = true;
    change(pick(root), 'recalls');
    await until(() => status(root).startsWith('No sandbox'), 'the refusal');
    assert.equal(pick(root).value, PERSONAL_PICK(root), 'on Personal, where the lane still is');

    state.sourceDown = false;
    change(pick(root), '');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the demo\'s sandbox');
    state.sourceDown = true;
    change(pick(root), 'recalls');
    await until(() => status(root).startsWith('No sandbox'), 'the refusal');
    assert.equal(pick(root).value, '', 'on the demo\'s sandbox, still open');
});

test('Reset sandbox on the demo\'s, its rules unreadable, says so and gives the buttons back', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(pick(root), '');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the demo\'s sandbox');
    state.demoDown = true;
    click(button(root.querySelector('.ltc-lane-sandbox'), 'Reset sandbox'));
    await until(() => root.querySelector('.ltc-lane-sandbox-said').textContent.startsWith('Not reset'), 'the refusal');

    assert.equal(root.querySelector('.ltc-lane-sandbox-said').textContent, 'Not reset: the demo\'s rules could not be read.');
    assert.equal(button(root.querySelector('.ltc-lane-sandbox'), 'Reset sandbox').disabled, false);
    assert.equal(button(root.querySelector('.ltc-lane-sandbox'), 'Transfer a copy').disabled, false);
});

test('a rule imported while a sandbox is open goes into Personal, and the lane goes there with it', async () => {
    const { root, lane } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(pick(root), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');

    const done = await lane.importRules([{ ...practiceRule, id: undefined }]);

    assert.equal(done.ok, true);
    assert.equal(root.querySelector('.ltc-lane-sandbox').hidden, true, 'the sandbox left');
    assert.equal(pick(root).value, PERSONAL_PICK(root));
    assert.deepEqual(lane.run.set, { type: 'HAND_COPY', area: 'MADE_COPY' }, 'Run it on the rule that came in');
});

test('a mode picked while Run it runs leaves that run\'s result unshown, and Run it is free again', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(pick(root), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');
    const gate = held();
    state.hold = { action: 'sandbox_data', until: gate.until };
    click(button(root.querySelector('.ltc-lane-run'), 'Run it'));
    change(pick(root), PERSONAL_PICK(root));   // Personal holds no rule: Run it has no set
    gate.release();
    await until(() => !button(root.querySelector('.ltc-lane-run'), 'Run it').hasAttribute('aria-busy'), 'Run it to finish');

    assert.equal(root.querySelector('.ltc-lane-run .ltc-run-results').children.length, 0, 'no result shown under Personal');
    assert.notEqual(status(root), 'Running…');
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

test('Refresh: a source with no copy offers its Refresh, which asks the host, then opens the sandbox; with no address, none', async () => {
    const { root, urls, sent, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true,
        options: { tabStorage: tabStorage(), refresh: 'https://api.test/data-source/{name}/refresh' } });
    const refresh = () => button(root.querySelector('.ltc-lane-worked'), 'Refresh NHTSA');
    state.sourceDown = true;
    change(root.querySelector('#ltc-lane-worked'), 'recalls');
    await until(() => status(root).startsWith('No sandbox'), 'the refusal');
    assert.equal(refresh().hidden, false, 'the source named, and its Refresh offered beside the worked rules');

    state.refreshDown = true;
    click(refresh());
    await until(() => status(root).startsWith('NHTSA was not refreshed'), 'the refresh refused');
    assert.equal(status(root), 'NHTSA was not refreshed: NHTSA could not be reached.');
    assert.equal([refresh().hidden, refresh().disabled].join(), 'false,false', 'still offered, to try again');

    state.refreshDown = false;
    click(refresh());
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox, once refreshed');
    assert.deepEqual(urls.filter(u => u.includes('/data-source/')), ['POST https://api.test/data-source/recalls/refresh', 'POST https://api.test/data-source/recalls/refresh']);
    assert.deepEqual(sent.filter(x => x.url.includes('/data-source/')).map(x => x.body), [{}, {}], 'a POST of {}');
    assert.equal(refresh().hidden, true, 'opened: no Refresh');
    assert.match(status(root), /^Opened a fresh sandbox: /);
});

test('Refresh: an import from a source with no copy offers it too, and imports once refreshed; a refresh address must name the source', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], options: { refresh: 'https://api.test/data-source/{name}/refresh' } });
    state.sourceDown = true;
    importWorked(root, 'recalls');
    await until(() => status(root).startsWith('Not imported'), 'the refusal');
    click(button(root.querySelector('.ltc-lane-worked'), 'Refresh NHTSA'));
    await until(() => status(root).startsWith('Imported'), 'the import, once refreshed');
    assert.equal(state.rules.length, 2);

    for (const refresh of ['/data-source/refresh', 42, '/{name}/{name}']) {
        assert.throws(() => new PracticeLane(window.document.createElement('div'), { endpoint: '/practice', refresh }), /refresh is where the host refreshes a Tapcraft Source/);
    }
});

test('Refresh: never offered for a source that asks its provider itself, which has no copy to refresh', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true,
        options: { tabStorage: tabStorage(), refresh: 'https://api.test/data-source/{name}/refresh' } });
    state.sourceDown = state.asksItself = true;
    change(pick(root), 'recalls');
    await until(() => status(root).startsWith('No sandbox'), 'the refusal');
    assert.equal(button(root.querySelector('.ltc-lane-worked'), 'Refresh').hidden, true);
});

test('Import them pressed twice imports once, and can be pressed again once it has answered', async () => {
    const { root, sent, state } = await openLane({ rules: [], sources: [NHTSA] });
    const gate = held();
    state.hold = { action: 'source', until: gate.until };
    importWorked(root, 'recalls');
    importWorked(root, 'recalls');
    gate.release();
    await until(() => status(root).startsWith('Imported'), 'the import');
    await flush();
    assert.equal(sent.filter(s => s.url.endsWith('/practice/source')).length, 1);
    assert.equal(state.rules.length, 2, 'its two rules, once');
    assert.equal(button(root.querySelector('.ltc-lane-header'), 'Import them').disabled, false);
});

test('a reset overtaken by a pick that fails leaves the sandbox\'s buttons working', async () => {
    const { root, state } = await openLane({ rules: [], sources: [NHTSA], sandbox: true, options: { tabStorage: tabStorage() } });
    change(pick(root), 'recalls');
    await until(() => !root.querySelector('.ltc-lane-sandbox').hidden, 'the sandbox');
    const gate = held();
    state.hold = { action: 'sandbox', until: gate.until };
    const buttons = () => ['Reset sandbox', 'Transfer a copy'].map(name => button(root.querySelector('.ltc-lane-sandbox'), name).disabled);
    click(button(root.querySelector('.ltc-lane-sandbox'), 'Reset sandbox'));
    assert.deepEqual(buttons(), [true, true], 'held while the reset is out');
    state.demoDown = true;
    change(pick(root), '');
    await until(() => pick(root).value === 'recalls', 'the pick refused, the picker back on the sandbox');
    gate.release();
    await flush();
    await flush();
    assert.deepEqual(buttons(), [false, false]);
    assert.equal(root.querySelector('.ltc-lane-sandbox-said').textContent, '', 'nothing still said to be starting');
});
