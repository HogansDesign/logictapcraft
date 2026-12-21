// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The demo (public/demo/) and its page module (public/modules/time-off-request/) on a jsdom page,
 * run on the demo rules (the module's rules.json):
 * the functional test that the module mounts, loads its source chain, evaluates on mount, on a change
 * and on Submit, its rules' reactions act on its form, and unmount leaves nothing; the demo hosts it and
 * shows what each run processed; resolveSchedule() turns recurring holidays into dates.
 *
 * Every test runs on a pinned day (TODAY): the form's default dates, the holidays and the engine's
 * today all read the clock, and on a real day the default start can land on a holiday.
 */
import { test, beforeEach, afterEach, mock } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import { JSDOM } from 'jsdom';
import { recordingLogger, until } from '../support.js';

const PUBLIC = new URL('../../../public/', import.meta.url);
const ENGINE_DIR = new URL('js/', PUBLIC);
const MODULE = new URL('modules/time-off-request/', PUBLIC);

/** fetch() over the package's files: a file:// address reads the file, a missing one answers 404. */
globalThis.fetch = async (url) => {
    let body;
    try {
        body = readFileSync(new URL(String(url)), 'utf8');
    } catch {
        return { ok: false, status: 404, json: async () => { throw new Error('404'); }, text: async () => '' };
    }
    return { ok: true, status: 200, json: async () => JSON.parse(body), text: async () => body };
};

const { createLogicTapcraft } = await import(new URL('logictapcraft.js', ENGINE_DIR));
const { mount, definition, rules } = await import(new URL('module.js', MODULE));
const { mountDemo, resolveSchedule } = await import(new URL('demo/demo.js', PUBLIC));
const RULES = JSON.parse(readFileSync(new URL('rules.json', MODULE), 'utf8')).rules;

/** The day every test runs on: its default start, 21 days on, is a working day. */
const TODAY = '2026-11-18T12:00:00Z';

let dom;
beforeEach(() => {
    mock.timers.enable({ apis: ['Date'], now: Date.parse(TODAY) });
    dom = new JSDOM('<!doctype html><html><head></head><body><main id="root"></main></body></html>');
    globalThis.document = dom.window.document;
    globalThis.Node = dom.window.Node;
});
afterEach(() => mock.timers.reset());

/** An engine as a host builds one: the demo rules, the demo's data files, this page's document. */
function engine({ missing = [], gate = null } = {}) {
    const transportCalls = [];
    const log = recordingLogger([2]);
    const logicTapcraft = createLogicTapcraft({
        rules: async (type, area) => RULES.filter(r => r.type === type && r.area === area),
        transport: (payloadJson, onSuccess, onError) => {
            const p = JSON.parse(payloadJson);
            transportCalls.push(p);
            if (missing.includes(p.dataset_name)) { onError(new Error('no such file')); return; }
            // One file per source, <name>.json, holding its records by key: the record the key names.
            Promise.resolve(gate?.wait()).then(() => fetch(new URL(`demo/data/${p.dataset_name}.json`, PUBLIC)))
                .then(res => res.ok ? res.json() : Promise.reject(new Error(`HTTP ${res.status}`)))
                .then(records => onSuccess(Object.hasOwn(records, p.foreign_key)
                    ? { success: true, data: resolveSchedule(records[p.foreign_key]) }
                    : { success: false, data: null, error_code: 'no_record' }), onError);
        },
        logger: log,
        document: dom.window.document,
    });
    return { logicTapcraft, transportCalls, log };
}

const root = () => dom.window.document.getElementById('root');
const hidden = (id) => dom.window.document.getElementById(id).style.display === 'none';

async function mounted(options = {}) {
    const { logicTapcraft, transportCalls } = engine(options);
    const runs = [];
    const tor = await mount(root(), { logicTapcraft, onResult: run => runs.push(run) });
    return { tor, runs, transportCalls, form: root().querySelector('form') };
}

/** Sets a field and runs, as a change would after its pause. */
async function change(tor, form, name, value) {
    form.elements[name].value = value;
    return tor.run();
}

test('page.html has exactly the fields module.json names, and each select offers its default', async () => {
    const def = await definition();
    const page = new JSDOM(readFileSync(new URL('page.html', MODULE), 'utf8')).window.document;
    const form = page.querySelector('form');
    const named = [...form.elements].filter(x => x.name).map(x => x.name).sort();
    assert.deepEqual(named, def.fields.map(f => f.path.split('.').slice(1).join('.')).sort());
    for (const f of def.fields) {
        const input = form.elements[f.path.split('.')[1]];
        if (input.tagName === 'SELECT') assert.ok([...input.options].some(o => o.value === f.default), `${f.path} offers ${f.default}`);
    }
    for (const id of Object.keys(def.screen_elements)) assert.ok(page.getElementById(id), `page.html has #${id}`);
});

test('the demo rules are the module\'s set only', async () => {
    const def = await definition();
    const demo = await rules();
    assert.equal(demo.length, 7);
    assert.ok(demo.every(r => r.type === def.tap.type && r.area === def.tap.area), 'every demo rule is the module\'s set');
});

test('every reaction in the demo rules acts on an element the form has', async () => {
    const def = await definition();
    const page = new JSDOM(readFileSync(new URL('page.html', MODULE), 'utf8')).window.document;
    const reactions = (await rules()).flatMap(r => [...(r.reaction || []), ...(r.sub_rule || []).flatMap(sub => sub.reaction || [])]);
    assert.ok(reactions.length > 0);
    for (const rx of reactions) {
        for (const id of rx.ids) {
            assert.ok(page.getElementById(id), `page.html has #${id}`);
            assert.ok(id in def.screen_elements, `module.json names #${id} among its screen elements`);
        }
    }
});

test('the module mounts with its defaults, loads its chain in order and evaluates once', async () => {
    const { runs, transportCalls, form } = await mounted();

    assert.equal(root().querySelector('#fld_user').value, 'sam', 'signed in as sam, the module\'s default');
    assert.equal(form.contains(root().querySelector('#fld_user')), false, 'who is signed in is not a form field');
    assert.equal(form.elements.employee, undefined, 'the form never asks who is filling it in');
    assert.equal(form.elements.days.value, '6');
    assert.deepEqual(transportCalls.map(p => `${p.dataset_name}:${p.foreign_key}`), ['employee:sam', 'policy:harbor', 'holidays:harbor']);
    assert.equal(runs.length, 1);
    assert.deepEqual(runs[0].keys, { employee: 'sam', policy: 'harbor', holidays: 'harbor' });
    assert.equal(runs[0].sources.policy.max_days, 10);
    assert.deepEqual(runs[0].page, { title: 'Time Off Request', user: 'sam' }, 'the signed-in user is the page\'s');
    assert.equal('employee' in runs[0].request, false);
    assert.equal(runs[0].submitted, false);
    assert.equal(runs[0].result.engine_error, undefined);
    assert.equal(runs[0].result.evaluations.length, RULES.filter(r => r.active).length);
});

test("the rules' reactions act on the module's form, and the next run restores what they hid", async () => {
    const { tor, form } = await mounted();
    assert.ok(hidden('grp_relationship'), 'Vacation hides Relationship');
    assert.ok(!hidden('grp_note'), '6 days is above the quick-approval limit (5): the note shows');

    await change(tor, form, 'type', 'Bereavement');
    assert.ok(!hidden('grp_relationship'), 'Bereavement shows Relationship');

    await change(tor, form, 'days', '3');
    assert.ok(hidden('grp_note'), 'within the quick-approval limit, the note is hidden');

    await change(tor, form, 'days', '6');
    assert.ok(!hidden('grp_note'), 'the next run restores it, and the rule no longer hides it');
});

test('what a run shows or hides is said to a screen reader in module.json\'s words; the first run, and a run that changes nothing, say nothing', async () => {
    const { tor, form } = await mounted();
    const said = () => root().querySelector('.tor-said');
    assert.equal(said().getAttribute('role'), 'status');
    assert.equal(said().textContent, '', 'the first run only sets the page up');

    await change(tor, form, 'type', 'Bereavement');
    assert.equal(said().textContent, 'The Relationship field is shown.');

    await change(tor, form, 'days', '3');
    assert.equal(said().textContent, 'The note for your manager is hidden.');

    await change(tor, form, 'note', 'Back on Monday.');
    assert.equal(said().textContent, 'The note for your manager is hidden.', 'nothing changed: nothing new is said');

    await change(tor, form, 'type', 'Vacation');
    await change(tor, form, 'days', '6');
    assert.equal(said().textContent, 'The note for your manager is shown.', 'each run says only its own change');
});

test('a change re-evaluates against the new data: too many days stops the request', async () => {
    const { tor, runs, form } = await mounted();
    const run = await change(tor, form, 'days', '12');
    assert.equal(run.result.success, false);
    assert.equal(runs.at(-1), run);
    assert.equal(form.querySelector('.tor-outcome').textContent, '', 'only Submit answers on the form');
});

test('Submit evaluates again and answers on the form', async () => {
    const { tor, form } = await mounted();
    form.elements.days.value = '12';
    const run = await tor.submit();
    assert.equal(run.submitted, true);
    assert.equal(form.querySelector('.tor-outcome').className, 'tor-outcome is-stopped');
    assert.equal(form.querySelector('.tor-outcome').textContent, run.result.conclusion_notice);
});

test("a source that can't be loaded is null in the run, and the rules that read it drop out", async () => {
    const { runs } = await mounted({ missing: ['policy'] });
    assert.equal(runs[0].sources.policy, null);
    const dropped = runs[0].result.engine_error.dropped;
    assert.ok(dropped.length > 0);
    assert.ok(dropped.every(d => d.reason === 'source_unavailable' && d.context.source === 'policy'));
});

test('unmount takes the form away and no run reports after it', async () => {
    const { tor, runs, form } = await mounted();
    form.elements.days.value = '9';
    const pending = tor.run();
    tor.unmount();
    assert.equal(await pending, null);
    assert.equal(runs.length, 1);
    assert.equal(root().childElementCount, 0);
});

/** A gate the transport waits on while it is shut: open() lets every waiting fetch through. */
function gate() {
    let shut = false;
    let release = () => {};
    let waiting = Promise.resolve();
    return {
        shut() { shut = true; waiting = new Promise(r => { release = r; }); },
        open() { shut = false; release(); },
        wait: () => (shut ? waiting : undefined),
    };
}

test('signing in as someone else loads their record, then their office\'s, and evaluates again', async () => {
    const { runs, transportCalls } = await mounted();
    const user = root().querySelector('#fld_user');
    const roster = JSON.parse(readFileSync(new URL('demo/data/employee.json', PUBLIC), 'utf8'));
    assert.deepEqual([...user.options].map(o => o.value).sort(), Object.keys(roster).sort(), 'one choice per key of employee.json');

    user.value = 'diego';
    user.dispatchEvent(new dom.window.Event('change'));
    await until(() => runs.length >= 2, 'the second run');

    assert.deepEqual(runs[1].keys, { employee: 'diego', policy: 'ridgeview', holidays: 'ridgeview' });
    assert.equal(runs[1].page.user, 'diego');
    assert.ok(transportCalls.some(p => p.dataset_name === 'employee' && p.foreign_key === 'diego'));
});

test('a run unmounted while its data is loading reports nothing', async () => {
    const g = gate();
    const { logicTapcraft, transportCalls } = engine({ gate: g });
    const runs = [];
    const tor = await mount(root(), { logicTapcraft, onResult: run => runs.push(run) });
    const form = root().querySelector('form');
    root().querySelector('#fld_user').value = 'priya';
    g.shut();
    const pending = tor.run();
    await until(() => transportCalls.some(p => p.foreign_key === 'priya'), "priya's data to be asked for");
    tor.unmount();
    g.open();
    assert.equal(await pending, null);
    assert.equal(runs.length, 1, 'only the run on mount reported');
});

test('a run asked for while another waits replaces it: only the newer one evaluates', async () => {
    const { tor, runs, form } = await mounted();
    form.elements.days.value = '8';
    const first = tor.run();
    form.elements.days.value = '9';
    const second = tor.run();
    assert.equal(await first, null);
    assert.equal((await second).request.days, '9');
    assert.equal(runs.length, 2, 'mount, then the newer run');
});

test("the default start moves past the office's holidays, by the signed-in employee's office", async () => {
    mock.timers.setTime(Date.parse('2026-12-03T12:00:00Z'));   // today + 21 is 12-24, a Harbor holiday
    const { tor, runs, form } = await mounted();
    assert.equal(form.elements.start.value, '2026-12-26', "Harbor's 12-24 and 12-25 are holidays");
    assert.equal(runs[0].request.start, '2026-12-26', 'the run evaluates the moved date');
    assert.equal(runs[0].result.success, true, 'the default request is not stopped by a holiday');

    // Priya's office, Lakeside, has 12-26 as a holiday: the field still holds the default, so it moves on.
    const user = root().querySelector('#fld_user');
    user.value = 'priya';
    const run = await tor.run();
    assert.equal(run.request.start, '2026-12-27', 'still the default: moved past Lakeside\'s 12-26');
});

test('a start date the visitor writes is kept, a holiday too', async () => {
    mock.timers.setTime(Date.parse('2026-12-03T12:00:00Z'));
    const { tor, form } = await mounted();
    const run = await change(tor, form, 'start', '2026-12-25');
    assert.equal(run.request.start, '2026-12-25');
    assert.equal(run.result.conclusion_notice, 'That start date is a company holiday. Pick a working day.');
});

test('the default start is the UTC date three weeks on, across a change of clocks', async () => {
    const before = process.env.TZ;
    process.env.TZ = 'America/New_York';   // its clocks go back on 2026-11-01
    try {
        mock.timers.setTime(Date.parse('2026-10-25T23:30:00Z'));   // 19:30 in New York
        const { form } = await mounted();
        assert.equal(form.elements.start.value, '2026-11-15');
    } finally {
        if (before === undefined) delete process.env.TZ;
        else process.env.TZ = before;
    }
});

/** A mount whose onResult throws on the next `failures` runs, logging to a recording logger. */
async function mountedFailing() {
    const { logicTapcraft } = engine();
    const log = recordingLogger([2]);
    const state = { failures: 0, runs: [] };
    const tor = await mount(root(), {
        logicTapcraft, log,
        onResult: (run) => {
            if (state.failures > 0) { state.failures--; throw new Error('host broke'); }
            state.runs.push(run);
        },
    });
    return { tor, log, state, form: root().querySelector('form') };
}

test('a run that fails rejects for its caller, is logged, and the next run still evaluates', async () => {
    const { tor, log, state } = await mountedFailing();
    state.failures = 1;
    await assert.rejects(tor.run(), { message: 'host broke' });
    const run = await tor.run();
    assert.equal(typeof run.result.success, 'boolean');
    assert.equal(state.runs.length, 2);
    assert.deepEqual(log.records.map(r => [r.level, r.args[0], r.args[1].err.message]),
        [['error', 'time-off-request: a run failed; the form still evaluates.', 'host broke']]);
});

test('a Submit that fails is logged, never left unhandled, and the form still evaluates after it', async () => {
    const { tor, log, state, form } = await mountedFailing();
    state.failures = 1;
    form.dispatchEvent(new dom.window.Event('submit', { cancelable: true }));
    const run = await tor.run();
    assert.equal(run.submitted, false);
    assert.equal(state.runs.length, 2);
    assert.equal(log.records.length, 1);
    assert.equal(log.records[0].args[1].err.message, 'host broke');
});

test('mount refuses a host that gives no engine', async () => {
    await assert.rejects(mount(root(), {}), /needs \{ logicTapcraft \}/);
});

test('the demo hosts the module: no editing, and What was processed names each source and its key', async () => {
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [] } });
    const page = root();

    assert.equal(page.querySelector('.ltcd-box-red'), null, page.textContent.slice(0, 200));
    assert.ok(page.querySelector('.ltcd-form-slot form.tor'), 'the module form is mounted');
    assert.equal(page.querySelectorAll('input:not(.ltcd-form-slot *), select:not(.ltcd-form-slot *), textarea:not(.ltcd-form-slot *)').length, 0,
        'nothing outside the form can be edited');
    assert.ok(![...page.querySelectorAll('button')].some(b => /edit|reset|undo/i.test(b.textContent)), 'no edit, reset or undo button');

    const processed = page.querySelector('.ltcd-processed');
    const text = processed.textContent;
    for (const label of ['The form', 'The page', 'HR system', 'Policies', 'Holiday schedule']) assert.ok(text.includes(label), label);
    assert.ok(text.includes('page.user') && text.includes('sam'), 'the employee is loaded by page.user = sam');
    assert.ok(!text.includes('request.employee'));
    const key = [...processed.querySelectorAll('td code')].find(c => c.textContent === 'employee.office');
    assert.ok(key, 'the policies are loaded by employee.office');
    assert.equal(key.innerHTML, 'employee.<wbr>office', 'a key may wrap after its dot, never mid-word, in a narrow column');
    assert.equal([...processed.querySelectorAll('td')].filter(td => td.textContent === 'loaded').length, 3);
    const ran = page.querySelector('.ltcd-ran');
    assert.equal(page.querySelector('.ltcd-says .ltcd-legend'), null, 'the key to the lights is not beside the verdict');
    assert.match(page.querySelector('.ltcd-rules .ltcd-legend')?.textContent ?? '', /stops the submit.*warns.*satisfied.*doesn't apply/,
        'it is with the rules whose lights it explains');
    const legend = page.querySelector('.ltcd-rules .ltcd-legend');
    assert.equal(legend.previousElementSibling.tagName, 'H3', 'just under the set\'s heading');
    assert.ok(legend.nextElementSibling.classList.contains('ltcd-rule-list'), 'above the lights');
    assert.ok(!page.textContent.includes('Click a message'), 'no instruction to click: a message shows it can be clicked');
    assert.ok(ran.textContent.includes('LTC_DEMO_FORM_LOAD · TIME_OFF_REQUEST'));
    assert.ok([...ran.querySelectorAll('.ltcd-facts li')].some(li => li.textContent === 'Reactions: hid the Relationship field (rule 6)'),
        'a reaction in plain words, the element by the name the module gives it, never its id');
    assert.equal(ran.querySelector('h2').textContent, 'The rules it ran', 'a card of its own, under the verdict');
    const tally = [...ran.querySelectorAll('.ltcd-facts li')].map(li => li.textContent).find(t => / evaluated: /.test(t));
    const [, failed, by] = tally.match(/^\d+ evaluated: \d+ passed, (\d+) failed(?: \((.+)\))?$/);
    assert.equal((by ?? '').split(', ').filter(Boolean).reduce((n, part) => n + Number(part.match(/^(\d+) (?:blocked|warned|only logged)$/)[1]), 0), Number(failed),
        `what each failure did adds up to the failures: ${tally}`);
    assert.ok([...ran.querySelectorAll('.ltcd-facts li')].some(li => /^Warnings: (none|rule \d+(\.\d+)?: .+)$/.test(li.textContent)),
        'the tally names each warning by its rule and its words, a sub-rule\'s too');
    assert.equal(processed.querySelector('.ltcd-log'), null, 'the log is under the hood, not here');

    // Under the hood: every line the engine wrote, DEBUG included, a rule's line as a sentence with its message.
    const hood = page.querySelector('.ltcd-hood');
    assert.equal(hood.querySelector('h2').textContent, "Under the hood: the engine's log");
    assert.match(hood.querySelector('.ltcd-log > summary').textContent, /^Show the \d+ lines it wrote$/);
    const items = [...hood.querySelectorAll('.ltcd-log > ol > li')];
    assert.ok(items.some(li => li.querySelector('.ltcd-tag').textContent === 'DEBUG'), 'DEBUG lines are shown');
    const ruleLine = items.find(li => /^DEBUG Rule 1 passed: page\.title str_= \["Time Off Request"\], read "Time Off Request"/.test(li.textContent));
    assert.ok(ruleLine, `a rule's line reads as a sentence: what it checked, what it read, what it decided`);
    assert.ok(ruleLine.querySelector('.ltcd-log-msg')?.textContent, 'and its message');
    assert.ok(items.some(li => /^DEBUG Sub-rule 1\.1 (passed|failed): request\.days num_<= \["\{\{ policy\.max_days \}\}"\] \(policy\.max_days = \d+\), read "?\d+"?[A-Z]/.test(li.textContent)),
        'a sub-rule\'s line names the value behind its reference, and reads one field\'s value alone');
    const summaryLine = items.find(li => li.textContent.includes('Tap Rules evaluated.'));
    assert.ok(summaryLine, 'the summary line is in the log');
    const logged = JSON.parse(summaryLine.querySelector('pre').textContent);
    assert.ok(!Array.isArray(logged), 'one logged value is shown alone, never wrapped in a list');
    assert.equal(logged.type, 'LTC_DEMO_FORM_LOAD');

    demo.tor.unmount();
});

test('the demo shows each run: a change updates the verdict and the rules', async () => {
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [] } });
    const form = root().querySelector('form.tor');
    form.elements.days.value = '12';
    await demo.tor.run();
    assert.match(root().querySelector('.ltcd-says').textContent, /it would be stopped/);
    form.elements.days.value = '12';
    await demo.tor.submit();
    assert.match(root().querySelector('.ltcd-says').textContent, /You pressed Submit:\s*stopped/);
    demo.tor.unmount();
});

test('the host\'s hits: each run handed to the host to record; with no hits given the demo records nothing and says nothing', async () => {
    const recorded = [];
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [], hits: true }, hits: (run) => { recorded.push(run); } });
    await until(() => recorded.length >= 1, 'the mount\'s run to be recorded');
    assert.deepEqual(Object.keys(recorded[0]), ['type', 'area', 'result', 'elapsed_us', 'rule_elapsed_us']);
    assert.deepEqual([recorded[0].type, recorded[0].area], ['LTC_DEMO_FORM_LOAD', 'TIME_OFF_REQUEST']);
    assert.deepEqual(Object.keys(recorded[0].rule_elapsed_us).map(Number), recorded[0].result.evaluations.map(e => e.sequence), 'every demo rule ran, each timed');
    demo.tor.unmount();

    const quiet = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [], hits: true } });
    await quiet.tor.run();
    assert.equal(quiet.lines.filter(l => l.level === 'WARN').length, 0, 'the config\'s hits is set aside: nothing to record through');
    quiet.tor.unmount();
});

test('a screen reader hears the verdict line alone, and only when it changes; Open rule puts the focus on the rule it opens', async () => {
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [] } });
    const doc = dom.window.document;
    const said = root().querySelector('p.ltcd-visually-hidden[role="status"]');
    assert.equal(root().querySelector('.ltcd-says').hasAttribute('aria-live'), false, 'the panel itself is not live: it would be read whole at each keystroke');
    const form = root().querySelector('form.tor');
    form.elements.days.value = '12';
    await demo.tor.run();
    assert.match(said.textContent, /it would be stopped/);
    let writes = 0;
    new dom.window.MutationObserver(() => { writes += 1; }).observe(said, { childList: true, characterData: true, subtree: true });
    await demo.tor.run();
    await new Promise(r => setTimeout(r, 0));
    assert.equal(writes, 0, 'the same verdict again: nothing said');

    const behind = root().querySelector('details.ltcd-behind');
    assert.equal(behind.open, false, 'behind the scenes starts folded away');
    assert.equal(behind.querySelector('summary .ltcd-behind-title').textContent, 'Behind the scenes');
    const open = root().querySelector('.ltcd-msg');
    assert.ok(open, 'a message that opens its rule');
    open.click();
    assert.equal(behind.open, true, 'opening a rule opens behind the scenes, where the rule is');
    assert.ok(doc.activeElement.classList.contains('ltcd-rule-head'), 'the focus is on the rule opened');
    assert.equal(doc.activeElement.getAttribute('aria-expanded'), 'true');
    demo.tor.unmount();
});

test('a rule that could not run is said loudly: the verdict turns amber and names it, above the warnings', async () => {
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [] } });
    const result = (dropped) => ({ success: true, conclusion_by: null, conclusion_notice: 'These Tap Rules Passed.', evaluations: [],
        warnings: [{ level: 'parent', sequence: 3, message: 'Heads up.' }], reactions: [],
        ...(dropped ? { engine_error: { message: '1 rule dropped out of the evaluation', dropped: [{ rule: { id: 1, sequence: 1 }, reason: 'source_unavailable', message: 'policy could not be loaded.' }] } } : {}) });
    const says = () => root().querySelector('.ltcd-says');

    demo.last = { result: result(true), submitted: false };
    demo.renderSays();
    assert.match(says().querySelector('.ltcd-verdict').className, /ltcd-verdict-amber/);
    assert.match(says().textContent, /it would go through, with 1 warning, but not every rule could be checked\./);
    const boxes = [...says().querySelectorAll('.ltcd-box')];
    assert.deepEqual(boxes.map(b => b.className), ['ltcd-box ltcd-box-amber ltcd-unchecked', 'ltcd-box ltcd-box-amber'], 'not checked comes before the warnings');
    assert.match(boxes[0].textContent, /^Not checked: these couldn't run, so they stop nothing \(the rest still apply\)Rule 1: policy could not be loaded\.$/);

    demo.last = { result: result(false), submitted: true };
    demo.renderSays();
    assert.match(says().textContent, /You pressed Submit:\s*submitted, with 1 warning\./, 'a clean pass says nothing of checks');
    assert.equal(says().querySelector('.ltcd-unchecked'), null);
    demo.tor.unmount();
});

test('the demo reads one file per source and answers the record its key names; a key with no record is none', async () => {
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [] } });
    const employees = JSON.parse(readFileSync(new URL('demo/data/employee.json', PUBLIC), 'utf8'));

    assert.deepEqual(await demo.logicTapcraft.load('employee', 'diego', { cache: false }), employees.diego);
    assert.equal((await demo.logicTapcraft.load('holidays', 'harbor', { cache: false })).dates.length > 0, true, 'a record of recurring days answers dates');
    assert.equal(await demo.logicTapcraft.load('employee', 'nobody', { cache: false }), null, 'no record: no_record, the rules that read it drop out');
    assert.equal(await demo.logicTapcraft.load('employee', 'toString', { cache: false }), null, 'only the file\'s own keys are records');
    demo.tor.unmount();
});

test('a rule\'s light says what it means to a screen reader; opening a rule keeps the focus on its button; each panel is named', async () => {
    const demo = await mountDemo(root(), { base: PUBLIC.href, config: { logLevels: [] } });
    const doc = dom.window.document;
    const MEANS = ['stops the submit: ', 'warns: ', 'satisfied: ', "doesn't apply: "];
    const heads = () => [...root().querySelectorAll('.ltcd-rule-head')];
    assert.ok(heads().length > 0);
    for (const head of heads()) assert.ok(MEANS.includes(head.querySelector('.ltcd-visually-hidden').textContent), head.textContent);
    assert.deepEqual([...root().querySelectorAll('section.ltcd-card')].map(s => s.getAttribute('aria-label')),
        ['The form', 'What Tapcraft says', 'The rules it ran', 'The rules behind this form', "Under the hood: the engine's log", 'What was processed']);
    const form = root().querySelector('form.tor');
    assert.equal(doc.getElementById(form.getAttribute('aria-labelledby')).textContent, 'Time Off Request', 'the form named by its heading');
    assert.deepEqual(root().querySelector('#fld_user').getAttribute('aria-describedby').split(' ').map(id => doc.getElementById(id).textContent.trim()),
        ['simulated', 'In your app this is the signed-in user; here you pick one to see the form as they would.']);

    const key = heads()[0].closest('.ltcd-rule').dataset.key;
    heads()[0].focus();
    heads()[0].click();
    assert.equal(heads()[0].getAttribute('aria-expanded'), 'true');
    assert.equal(doc.activeElement, heads()[0], 'the list drawn again, the focus stays on the rule');
    assert.equal(doc.activeElement.closest('.ltcd-rule').dataset.key, key);
    demo.tor.unmount();
});

test('resolveSchedule answers recurring days as the next twelve months of dates, skipping a missing 02-29', () => {
    const today = new Date(Date.UTC(2026, 10, 22));
    const out = resolveSchedule({ office: 'x', recurring: [{ on: '01-01', name: 'New Year' }, { on: '12-25', name: 'Winter' }, { on: '02-29', name: 'Leap' }] }, today);
    assert.deepEqual(out.dates, ['2026-12-25', '2027-01-01']);
    assert.deepEqual(out.names, { '2026-12-25': 'Winter', '2027-01-01': 'New Year' });
    assert.equal(out.office, 'x');
    assert.equal('recurring' in out, false);
    assert.deepEqual(resolveSchedule({ a: 1 }, today), { a: 1 });

    const leap = resolveSchedule({ recurring: [{ on: '02-29', name: 'Leap' }] }, new Date(Date.UTC(2027, 5, 1)));
    assert.deepEqual(leap.dates, ['2028-02-29']);
    const holidays = JSON.parse(readFileSync(new URL('demo/data/holidays.json', PUBLIC), 'utf8'));
    assert.ok(Object.keys(holidays).length > 0);
    for (const [office, record] of Object.entries(holidays)) {
        assert.ok(resolveSchedule(record, today).dates.length > 0, `holidays.json's ${office} answers dates`);
    }
});
