// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The Practice Lane's Run it (public/editor/practice-run.js): the saved practice set run on Your data in
 * both engines, the results side by side, and every place they differ. The server is a stub here.
 */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { until } from '../support.js';

const dom = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>', { url: 'https://host.test/' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.Node = dom.window.Node;

const { PracticeRun, comparable, differences, summary, reads, tone, serverLine, logLine, logText, LOG_LEVELS, DEFAULT_LEVELS } = await import(new URL('../../../public/editor/practice-run.js', import.meta.url));
const { createLogicTapcraft } = await import(new URL('../../../public/js/logictapcraft.js', import.meta.url));

const now = () => new Date('2026-11-23T12:00:00Z');
const quiet = { debug() {}, info() {}, warn() {}, error() {} };

/** A gate and one check, saved and switched on. */
const rule = {
    id: 3, active: 1, type: 'LTC_PRACTICE', area: 'PRACTICE_LANE', sequence: 1,
    target: ['order.number'], operator_name: 'exists', criteria: null, on_fail: 'LOG', on_pass: 'CONTINUE', reaction: null,
    pass: 'order.number has a value: on to the checks.', fail: 'order.number has no value: the checks are skipped.', warn: '', description: 'd',
    sub_rule: [{ active: 1, sequence: 1.1, depends: ['order.total'], operator_name: 'num_<=', criteria: [500], on_fail: 'RESTRICT', on_pass: 'CONTINUE',
        pass: 'order.total is at most 500.', fail: 'Over 500: call O\'Hogan.', warn: '', reaction: [] }],
    updated_by: 'test@logictapcraft.pkg', updated_at: '2026-11-23 10:00:00', created_at: '2026-11-23 10:00:00',
};
const other = { ...rule, id: 4, type: 'HAND', area: 'MADE', operator_name: 'is_true', target: ['page.test'], sub_rule: null };
const off = { ...rule, id: 5, sequence: 2, active: 0 };

/** What the JavaScript engine answers for these rules and data: the stub server answers the same unless told otherwise. */
const jsResult = (rules, data) => createLogicTapcraft({ rules: async () => rules, document: null, logger: quiet, now }).evaluate('LTC_PRACTICE', 'PRACTICE_LANE', data);

let requests;
let server;
beforeEach(() => {
    requests = [];
    server = { rules: [rule, off, other], evaluate: async (body) => ({ status: 200, body: { success: true, data: await jsResult([rule, off], body.data_sources) } }),
        record: () => ({ status: 200, body: { success: true, data: { hits: 1 }, error: null, error_code: null } }) };
    globalThis.fetch = async (url, init = {}) => {
        requests.push({ url, method: init.method ?? 'GET', headers: init.headers, body: init.body ? JSON.parse(init.body) : undefined });
        const reply = url.endsWith('/rules') ? { status: 200, body: { rules: structuredClone(server.rules), operators: [] } }
            : url.endsWith('/record_hits') ? server.record(JSON.parse(init.body)) : await server.evaluate(JSON.parse(init.body));
        return { status: reply.status, json: async () => reply.body };
    };
});

const given = (data, errors = []) => () => ({ data, errors });
function mounted(data = given({ order: { number: 'A-1001', total: 750 } }), options = {}) {
    const root = document.getElementById('root');
    root.replaceChildren();
    const run = new PracticeRun(root, { endpoint: 'https://api.test/practice/', data, set: { type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' }, now, ...options });
    run.render();
    return { run, root };
}
const runIt = async (root) => {
    const runButton = [...root.querySelectorAll('button')].find(b => b.textContent === 'Run it');
    runButton.click();
    await until(() => !runButton.hasAttribute('aria-busy'), 'Run it to finish');
};
const texts = (root, selector) => [...root.querySelectorAll(selector)].map(n => n.textContent);

test('a result is compared as JSON, less a call\'s receipts, the PHP port\'s alone', () => {
    const result = { success: true, engine_error: undefined, reactions: [{ action: 'call', ids: ['TEST'], handled: [{ name: 'TEST', status: 200 }] }] };
    assert.deepEqual(comparable(result), { success: true, reactions: [{ action: 'call', ids: ['TEST'] }] });
    assert.equal(result.reactions[0].handled.length, 1, 'the result itself is untouched');
});

test('differences names every place two results differ, types included', () => {
    assert.deepEqual(differences({ a: 1, b: [1, 2], c: { d: 'x' } }, { a: 1, b: [1, 2], c: { d: 'x' } }), []);
    assert.deepEqual(differences({ a: 1.1, b: [1, 2], c: { d: 'x' }, e: 0 }, { a: '1.1', b: [1], c: { d: 'y' }, f: 0 }), [
        { path: 'a', js: 1.1, php: '1.1' },
        { path: 'b.1', js: 2, php: undefined },
        { path: 'c.d', js: 'x', php: 'y' },
        { path: 'e', js: 0, php: undefined },
        { path: 'f', js: undefined, php: 0 },
    ]);
    assert.deepEqual(differences([], {}), [{ path: '(the result)', js: [], php: {} }], 'a list is not an object');
    assert.deepEqual(differences(null, {}), [{ path: '(the result)', js: null, php: {} }]);
});

test('a result in words: the verdict, what ran, what dropped out', async () => {
    const data = { order: { number: 'A-1001', total: 750 } };
    const stopped = summary(await jsResult([rule], data), data);
    assert.deepEqual([stopped.verdict, stopped.notice, stopped.ran], ['Stopped by rule 1.1', 'Over 500: call O\'Hogan.', [
        'Rule 1: passed · checked order.number exists · read order.number: "A-1001"',
        '  Sub-rule 1.1: failed · checked order.total num_<= [500] · read order.total: 750']]);
    assert.equal(stopped.why, 'Sub-rule 1.1 checked order.total num_<= [500], and read order.total: 750.', 'why it stopped: the check, and what it read');
    assert.equal(summary(await jsResult([rule], data)).why, 'Sub-rule 1.1 checked order.total num_<= [500].', 'with no data given, the check alone');
    const dropped = summary(await jsResult([rule], { order: { number: 'A-1001' } }));
    assert.equal(dropped.verdict, 'Passed, but not every rule was checked', 'a rule that dropped out decided nothing');
    assert.equal(dropped.dropped.length, 1);
    assert.match(dropped.dropped[0], /^1\.1: .*order\.total/);
    assert.equal(summary({ success: true, conclusion_by: 'engine', conclusion_notice: null }).verdict, 'Not evaluated: the engine could not run it');
    assert.deepEqual([stopped.outcome, dropped.outcome], ['stop', 'unchecked']);
    const both = summary({ success: false, conclusion_by: 2, evaluations: [{}], engine_error: { message: 'm', dropped: [{ rule: { sequence: 1 }, message: 'x' }] } });
    assert.deepEqual([both.verdict, both.outcome], ['Stopped by rule 2', 'stop'], 'a stop is a stop, whatever else dropped out');
    assert.deepEqual([stopped.unblocked, dropped.unblocked], [null, null], 'nothing failed and let the run through');
    assert.equal(dropped.why, null, 'nothing stopped it: no why');
});

test('what a check read: its paths and each reference in its criteria, a value missing or blank said so', () => {
    const check = { target: ['request.type'], operator: 'in_set', criteria: ['{{ policy.allowed_types }}', 'Sick'] };
    assert.deepEqual(reads(check, { request: { type: 'Personal' }, policy: { allowed_types: ['Vacation'] } }),
        { check: 'request.type in_set ["{{ policy.allowed_types }}","Sick"]', read: 'request.type: "Personal"; policy.allowed_types: ["Vacation"]' });
    assert.equal(reads({ depends: ['request.note'], operator_name: 'exists', criteria: null }, { request: {} }).read, 'request.note: not in the data');
    assert.equal(reads({ target: ['a.b'], operator: 'exists', criteria: null }, { a: { b: '  ' } }).read, 'a.b: blank ("  ")');
    assert.equal(reads({ target: ['a.length'], operator: 'exists', criteria: null }, { a: [1] }).read, 'a.length: not in the data', 'never a built-in member');
    assert.match(reads({ target: ['a.b'], operator: 'exists', criteria: null }, { a: { b: 'x'.repeat(200) } }).read, /^a\.b: "x{78}…$/, 'cut at 80 characters');
});

test('what failed without blocking is said under the notice, so a pass over failures never reads clean', async () => {
    const logged = { ...rule, sub_rule: [{ ...rule.sub_rule[0], on_fail: 'LOG' }, { ...rule.sub_rule[0], sequence: 1.2, on_fail: 'WARN', warn: 'Over 500.' }] };
    const passed = summary(await jsResult([logged], { order: { number: 'A-1001', total: 750 } }));
    assert.deepEqual([passed.verdict, passed.notice, passed.unblocked], ['Passed', 'These Tap Rules Passed.', 'Failed without blocking: 1 warned, 1 only logged.']);
    assert.equal(summary({ success: true, conclusion_by: null, evaluations: [{}], failed_without_blocking: { warned: 0, logged: 3 } }).unblocked, 'Failed without blocking: 3 only logged.');

    server.rules = [logged];
    server.evaluate = async (body) => ({ status: 200, body: { success: true, data: await jsResult([logged], body.data_sources) } });
    const { root } = mounted();
    await runIt(root);
    assert.deepEqual(texts(root, '.ltc-run-unblocked'), ['Failed without blocking: 1 warned, 1 only logged.', 'Failed without blocking: 1 warned, 1 only logged.']);
});

test('a run in which no rule was evaluated never reads Passed, though the engine answers success', async () => {
    const nothingOn = await jsResult([off], { order: { number: 'A-1001', total: 750 } });
    assert.equal(nothingOn.success, true, 'an empty set fails open');
    const quietly = summary(nothingOn);
    assert.deepEqual([quietly.verdict, quietly.outcome, quietly.ran, quietly.dropped], ['Nothing ran: no rule is switched on', 'none', [], []]);

    const limited = { ...rule, target: ['order.total'], operator_name: 'num_<=', criteria: ['{{ order.limit }}'], sub_rule: null };
    const allDropped = summary(await jsResult([limited], { order: { total: 750 } }));
    assert.deepEqual([allDropped.verdict, allDropped.outcome, allDropped.ran], ['Nothing ran: every rule switched on dropped out', 'none', []]);
    assert.match(allDropped.dropped[0], /^1: .*order\.limit/);
});

test('the host\'s headers go with every request in any form fetch takes; the JSON ones stay ours', async () => {
    for (const headers of [new Headers({ Authorization: 'Bearer t', Accept: 'text/html' }), [['Authorization', 'Bearer t'], ['Accept', 'text/html']]]) {
        requests = [];
        const { root } = mounted(undefined, { fetchOptions: { credentials: 'include', headers } });
        await runIt(root);
        assert.deepEqual(requests.map(r => Object.fromEntries(r.headers)), [
            { accept: 'application/json', authorization: 'Bearer t' },
            { accept: 'application/json', authorization: 'Bearer t', 'content-type': 'application/json' },
        ], headers.constructor.name);
    }
});

test('Run it runs the saved set in both engines on Your data, and says when they agree', async () => {
    const { root } = mounted();
    await runIt(root);
    assert.deepEqual(requests.map(r => `${r.method} ${r.url}`), ['GET https://api.test/practice/rules', 'POST https://api.test/practice/evaluate']);
    assert.deepEqual(requests[1].body, { type: 'LTC_PRACTICE', area: 'PRACTICE_LANE', data_sources: { order: { number: 'A-1001', total: 750 } }, log_levels: ['CRITICAL', 'ERROR', 'WARN', 'INFO', 'DEBUG'] });
    assert.equal(requests[1].headers.get('Content-Type'), 'application/json');
    assert.equal(root.querySelector('.ltc-run-agree').textContent, 'Both engines agree.');
    assert.deepEqual(texts(root, '.ltc-run-card h4'), ['JavaScript (this browser)', 'PHP (the server)']);
    assert.equal(root.querySelector('.ltc-run-agree').getAttribute('role'), 'status', 'the engines\' agreement is said to a screen reader');
    assert.deepEqual([...root.querySelectorAll('.ltc-run-card')].map(c => root.ownerDocument.getElementById(c.getAttribute('aria-labelledby')).textContent), ['JavaScript (this browser)', 'PHP (the server)']);
    assert.deepEqual([...root.querySelectorAll('.ltc-run-result pre')].map(p => [p.getAttribute('tabindex'), p.getAttribute('aria-label')]),
        [['0', 'JavaScript (this browser): the result, as JSON'], ['0', 'PHP (the server): the result, as JSON']], 'each result reached by Tab, and named');
    assert.deepEqual(texts(root, '.ltc-run-verdict'), ['Stopped by rule 1.1', 'Stopped by rule 1.1']);
    assert.equal(root.querySelector('.ltc-run-status').textContent, 'LTC_PRACTICE · PRACTICE_LANE: 2 rules, 1 switched on.', 'only rules switched on run');
});

test('with hits on, the browser\'s run is sent to record_hits with the host\'s headers, as the shipped transport sends it; off, nothing is', async () => {
    const { root } = mounted(undefined, { hits: true, fetchOptions: { headers: { Authorization: 'Bearer t' } } });
    await runIt(root);
    await until(() => requests.length === 3, 'the run to be sent');
    const sent = requests.find(r => r.url === 'https://api.test/practice/record_hits');
    assert.equal(sent.method, 'POST');
    assert.equal(new Headers(sent.headers).get('Authorization'), 'Bearer t');
    assert.deepEqual([sent.body.type, sent.body.area, sent.body.result.conclusion_by], ['LTC_PRACTICE', 'PRACTICE_LANE', 1.1]);
    assert.deepEqual(Object.keys(sent.body.rule_elapsed_us), ['1'], 'the parent rule switched on, timed');
    assert.ok(Number.isInteger(sent.body.elapsed_us));
    assert.equal(root.querySelector('.ltc-run-agree').textContent, 'Both engines agree.', 'recording changes no result');

    requests = [];
    const plain = mounted();
    await runIt(plain.root);
    assert.deepEqual(requests.map(r => r.url), ['https://api.test/practice/rules', 'https://api.test/practice/evaluate']);
});

test('a run the server will not record is a WARN line in the browser\'s log, and the results stand', async () => {
    server.record = () => ({ status: 404, body: { success: false, data: null, error: 'Rule hits are off: the config has no hits.', error_code: 'HITS_OFF' } });
    const { run, root } = mounted(undefined, { hits: true });
    await runIt(root);
    await until(() => run.lines.some(l => l.text.includes('Rule hits could not be recorded')), 'the WARN line');
    assert.equal(run.lines.find(l => l.text.includes('Rule hits could not be recorded')).level, 'WARN');
    assert.equal(root.querySelector('.ltc-run-agree').textContent, 'Both engines agree.');
    await until(() => root.querySelector('.ltc-log-lines')?.textContent.includes('Rule hits could not be recorded'), 'the Log drawn again with the late line');

    // Told once that the host records no hits, the page's engine sends no run again.
    await runIt(root);
    assert.equal(requests.filter(r => r.url === 'https://api.test/practice/record_hits').length, 1, 'one run sent, never a second');
});

test('with no rule switched on, Run it says nothing ran, and how to run one', async () => {
    server.rules = [off, other];
    server.evaluate = async (body) => ({ status: 200, body: { success: true, data: await jsResult([off], body.data_sources) } });
    const { root } = mounted();
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-status').textContent,
        'LTC_PRACTICE · PRACTICE_LANE: 1 rule, 0 switched on. Switch a rule on in the editor below to run it.');
    assert.equal(root.querySelector('.ltc-run-agree').textContent, 'Both engines agree: nothing ran.');
    assert.deepEqual(texts(root, '.ltc-run-verdict'), ['Nothing ran: no rule is switched on', 'Nothing ran: no rule is switched on']);
    assert.deepEqual([...root.querySelectorAll('.ltc-run-verdict')].map(n => n.className), ['ltc-run-verdict ltc-run-none', 'ltc-run-verdict ltc-run-none'], 'neither the pass lamp nor the stop lamp');
});

test('a double click runs once: Run it is disabled while a run is in flight, and back when it ends', async () => {
    let release;
    const held = new Promise(r => { release = r; });
    const answer = server.evaluate;
    server.evaluate = async (body) => { await held; return answer(body); };
    const { root } = mounted();
    const button = [...root.querySelectorAll('button')].find(b => b.textContent === 'Run it');

    button.click();
    button.click();
    await until(() => requests.some(r => r.url.endsWith('/evaluate')), 'the run to ask the server');
    assert.equal(button.disabled, true, 'disabled while the server is asked');
    assert.equal(button.getAttribute('aria-busy'), 'true');
    release();
    await until(() => !button.hasAttribute('aria-busy'), 'Run it to finish');
    assert.deepEqual(requests.map(r => `${r.method} ${r.url}`), ['GET https://api.test/practice/rules', 'POST https://api.test/practice/evaluate'], 'one run');
    assert.equal(button.disabled, false);
    assert.equal(button.hasAttribute('aria-busy'), false);
    assert.equal(root.querySelector('.ltc-run-agree').textContent, 'Both engines agree.');

    await runIt(root);
    assert.equal(requests.length, 4, 'a click after the run ends runs again');
});

test('a run that stops early gives Run it back too', async () => {
    const { root } = mounted(() => null);
    await runIt(root);
    const button = [...root.querySelectorAll('button')].find(b => b.textContent === 'Run it');
    assert.equal(button.disabled, false);
    await runIt(root);
    assert.match(root.querySelector('.ltc-run-status').textContent, /^Nothing to run on yet/);
});

test('when the engines differ, each place is named with both values', async () => {
    server.evaluate = async (body) => {
        const result = await jsResult([rule, off], body.data_sources);
        result.evaluations[0].sub_rule[0].sequence = '1.1';
        result.conclusion_notice = 'Something else';
        return { status: 200, body: { success: true, data: result } };
    };
    const { root } = mounted();
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-agree strong').textContent, 'The engines disagree in 2 places:');
    assert.equal(root.querySelector('.ltc-run-agree').getAttribute('role'), 'alert', 'a disagreement is said at once');
    const level = root.querySelector('.ltc-log-levels input');
    level.checked = !level.checked;
    level.dispatchEvent(new root.ownerDocument.defaultView.Event('change', { bubbles: true }));
    assert.equal(root.querySelector('.ltc-run-agree strong').textContent, 'The engines disagree in 2 places:', 'still shown');
    assert.equal(root.querySelector('.ltc-run-agree').hasAttribute('role'), false, 'drawn again for a log level, it is not said again');
    assert.deepEqual(texts(root, '.ltc-run-agree li'), [
        'conclusion_notice: JavaScript "Over 500: call O\'Hogan.", PHP "Something else"',
        'evaluations.0.sub_rule.0.sequence: JavaScript 1.1, PHP "1.1"',
    ]);
});

test('a server that can\'t answer is said so; the browser\'s result still shows', async () => {
    server.evaluate = async () => ({ status: 500, body: { success: false, error: 'The evaluation failed; the details are in the log.' } });
    const { root } = mounted();
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-agree').textContent, 'The server could not be asked: The evaluation failed; the details are in the log.');
    assert.deepEqual(texts(root, '.ltc-run-card h4'), ['JavaScript (this browser)']);
});

test('the practice store not read: said so, nothing run', async () => {
    globalThis.fetch = async () => ({ status: 404, json: async () => ({ error: 'No practice store: the config names none.' }) });
    const { root } = mounted();
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-status').textContent, 'The practice store could not be read: No practice store: the config names none.');
    assert.equal(root.querySelector('.ltc-run-card'), null);
});

test('with no data source saved yet it says so, and sends nothing', async () => {
    const { root } = mounted(() => null);
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-status').textContent, 'Nothing to run on yet: import a rule, and its values are added to the Practice Lane DataSource, or add your own there.');
    assert.deepEqual(requests, []);
});

test('a data source that can\'t be read is said, and nothing is sent', async () => {
    const { root } = mounted(async () => { throw new Error('answered 500'); });
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-status').textContent, 'The Practice Lane DataSource could not be read: answered 500');
    assert.deepEqual(requests, []);
    assert.equal(root.querySelector('.ltc-run-card'), null);
});

test('it runs the set picked, never another set the store holds; values left out are counted', async () => {
    server.rules = [rule, other];
    const { root } = mounted(given({ page: { test: true } }, [undefined, 'Not a number.']));
    const picker = root.querySelector('.ltc-run-set');
    assert.deepEqual(texts(root, '.ltc-run-set option'), ['LTC_PRACTICE · PRACTICE_LANE'], 'the set given, until sets are offered');
    await runIt(root);
    assert.deepEqual(requests.at(-1).body.type + ' · ' + requests.at(-1).body.area, 'LTC_PRACTICE · PRACTICE_LANE');
    assert.match(root.querySelector('.ltc-run-status').textContent, /^LTC_PRACTICE · PRACTICE_LANE: 1 rule, 1 switched on\. 1 value left out until fixed\.$/);
    assert.equal(picker.disabled, false);
});

test('the picker lists the sets offered; picking one runs it, tells onSet, and clears the last results', async () => {
    server.rules = [rule, other];
    server.evaluate = async (body) => ({ status: 200, body: { success: true, data: await createLogicTapcraft({ rules: async () => [other], document: null, logger: quiet, now }).evaluate(body.type, body.area, body.data_sources) } });
    const picked = [];
    const { run, root } = mounted(given({ page: { test: true } }), { onSet: (set) => picked.push(set) });
    run.offer([{ type: 'HAND', area: 'MADE' }, { type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' }]);
    assert.deepEqual(texts(root, '.ltc-run-set option'), ['HAND · MADE', 'LTC_PRACTICE · PRACTICE_LANE']);
    assert.equal(root.querySelector('.ltc-run-set').value, '1', 'the set given stays picked while it is offered');
    assert.deepEqual(picked, []);
    await runIt(root);
    assert.ok(root.querySelector('.ltc-run-card'));

    const picker = root.querySelector('.ltc-run-set');
    picker.value = '0';
    picker.dispatchEvent(new window.Event('change'));
    assert.deepEqual(picked, [{ type: 'HAND', area: 'MADE' }]);
    assert.equal(root.querySelector('.ltc-run-card'), null, 'the last set\'s results are cleared');
    await runIt(root);
    assert.deepEqual(requests.at(-1).body.type + ' · ' + requests.at(-1).body.area, 'HAND · MADE');
    assert.match(root.querySelector('.ltc-run-status').textContent, /^HAND · MADE: 1 rule, 1 switched on\.$/);

    run.offer([{ type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' }]);
    assert.deepEqual(picked.at(-1), { type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' }, 'a set no longer there: the first is picked');
    run.offer([]);
    assert.equal(root.querySelector('.ltc-run-set').disabled, true, 'none to pick');
    const before = requests.length;
    await runIt(root);
    assert.equal(root.querySelector('.ltc-run-status').textContent, 'No Tap Rules to run yet: import a rule, or add one in the editor below.');
    assert.equal(requests.length, before, 'nothing is sent');
});

test('the set picked is named in full under the picker, for a narrow screen, and hidden from a screen reader, which hears the picker', () => {
    const { run, root } = mounted();
    const named = root.querySelector('.ltc-run-picked');
    assert.equal(named.textContent, 'LTC_PRACTICE · PRACTICE_LANE', 'the set given');
    assert.equal(named.getAttribute('aria-hidden'), 'true');
    run.offer([{ type: 'HAND', area: 'MADE' }, { type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' }]);
    const picker = root.querySelector('.ltc-run-set');
    picker.value = '0';
    picker.dispatchEvent(new window.Event('change'));
    assert.equal(named.textContent, 'HAND · MADE', 'it follows the picker');
    run.offer([]);
    assert.equal(named.textContent, '', 'none picked, none named');
});

test('more actions sit beside Run it', async () => {
    const extra = document.createElement('button');
    extra.textContent = 'DataSource Editor';
    const { root } = mounted(undefined, { actions: [extra] });
    assert.deepEqual(texts(root, '.ltc-actions button'), ['DataSource Editor', 'Run it']);
});

test('the run fires no reaction on the page it is shown on', async () => {
    const hidden = document.createElement('div');
    hidden.id = 'target';
    document.body.append(hidden);
    server.rules = [{ ...rule, sub_rule: null, reaction: [{ action: 'hide', scope: 'self', on_condition: 'on_pass', ids: ['target'] },
        { action: 'script', on_condition: 'on_pass', ids: [btoa('document.body.dataset.touched = "yes";')] }] }];
    server.evaluate = async (body) => ({ status: 200, body: { success: true, data: await jsResult(server.rules, body.data_sources) } });
    const { root } = mounted();
    await runIt(root);
    assert.equal(hidden.style.display, '', 'listed in the result, never run here');
    assert.equal(document.body.dataset.touched, undefined, 'nor is a script: it is written for an adopter\'s own page');
    assert.deepEqual(texts(root, '.ltc-run-card li').filter(t => /^(hide|script)/.test(t)), ['hide on_pass (1)', 'script on_pass (1)', 'hide on_pass (1)', 'script on_pass (1)']);
    hidden.remove();
});

const click = (node) => node.dispatchEvent(new window.Event('click', { bubbles: true }));

test('the Run it card folds: open unless told otherwise, and each fold or open is told', async () => {
    const told = [];
    const { root } = mounted(given({}), { onFold: (open) => told.push(open) });
    const fold = root.querySelector('details.ltc-run-fold');
    assert.equal(fold.open, true);
    assert.equal(fold.querySelector('summary').textContent, 'Run it');
    fold.open = false;
    fold.dispatchEvent(new window.Event('toggle'));
    assert.deepEqual(told, [false]);
    assert.equal(mounted(given({}), { open: false }).root.querySelector('details.ltc-run-fold').open, false);
});

test('a logged line is its level, its first argument as text and the rest as copies; the log as text is a line each', () => {
    const line = logLine('[⛔ ERROR]', ['Rule could not be evaluated', { rule: { sequence: 1.1 }, err: new Error('x') }]);
    assert.equal(line.level, 'ERROR');
    assert.equal(line.text, 'Rule could not be evaluated');
    assert.equal(line.objects[0].rule.sequence, 1.1);
    assert.equal(line.objects[0].err.message, 'x');
    assert.deepEqual(logLine('[ℹ️ INFO]', [{ a: 1 }]), { level: 'INFO', text: '{"a":1}', objects: [] });
    assert.equal(logText([{ level: 'WARN', text: 'w', objects: [] }, { level: 'INFO', text: "O'Hogan \"q\" é 🙂", objects: [{ a: 1 }, [2]] }]),
        '[WARN] w\n[INFO] O\'Hogan "q" é 🙂 {"a":1} [2]');
    assert.deepEqual(LOG_LEVELS, [2, 3, 4, 5], 'no CRITICAL box (neither engine logs there), no FOCUS');
    assert.deepEqual(DEFAULT_LEVELS, [2, 3, 4]);
});

test('a run records every level in both engines; the Log levels boxes show or hide a level in both logs at once, with no run again', async () => {
    const { root } = mounted(given({ order: { number: 'A-1001' } }));
    const box = (n) => root.querySelector(`.ltc-log-levels input[value="${n}"]`);
    const flip = (n, on) => { box(n).checked = on; box(n).dispatchEvent(new window.Event('change')); };
    assert.deepEqual([...root.querySelectorAll('.ltc-log-levels input')].map(i => [i.value, i.checked]),
        [['2', true], ['3', true], ['4', true], ['5', false]], 'ERROR, WARN and INFO shown; DEBUG offered, off; no CRITICAL box, no FOCUS');
    server.evaluate = async (body) => ({ status: 200, body: { success: true, data: await jsResult([rule, off], body.data_sources), debug: false,
        log: [{ level: 'INFO', message: 'Tap Rules evaluated.', context: {} }, { level: 'CRITICAL', message: 'A host\'s own line.', context: {} }] } });
    await runIt(root);
    assert.deepEqual(requests.at(-1).body.log_levels, ['CRITICAL', 'ERROR', 'WARN', 'INFO', 'DEBUG'], 'the server asked for every level');
    const shown = (card) => texts(root.querySelectorAll('.ltc-run-card')[card], '.ltc-log-lines .ltc-log-tag');
    assert.ok(shown(0).includes('ERROR') && shown(0).includes('INFO'), shown(0).join());
    assert.deepEqual(shown(1), ['INFO', 'CRITICAL'], 'a CRITICAL line always shows: no box hides it');
    const runs = requests.length;

    flip(4, false);
    assert.equal(requests.length, runs, 'shown again, never run again');
    assert.equal(shown(0).includes('INFO'), false, 'INFO hidden in the browser\'s log');
    assert.deepEqual(shown(1), ['CRITICAL'], 'and in the server\'s');
    assert.match(root.querySelectorAll('.ltc-run-card')[1].querySelector('.ltc-log h5').textContent, /^Server log \(1 of 2 lines\)$/);
    flip(4, true);
    assert.deepEqual(shown(1), ['INFO', 'CRITICAL'], 'shown again');

    flip(5, true);
    assert.equal(shown(0).includes('DEBUG'), false, 'the configuration\'s debug off: no DEBUG line was logged to show');
    assert.match(root.querySelector('.ltc-log-note').textContent, /Its debug is off, so it logs no DEBUG line and an error is its kind alone: .* Turn debug on in your Tapcraft configuration to see the whole of it here\.$/);
    for (const n of [2, 3, 4, 5]) flip(n, false);
    assert.deepEqual(shown(0), []);
    assert.equal(root.querySelector('.ltc-log-empty').textContent, 'Nothing logged at these levels.');
    assert.equal(root.querySelector('.ltc-log button').disabled, true, 'nothing to copy');

    const on = mounted(given({ order: { number: 'A-1001' } }), { debug: true });
    assert.deepEqual([...on.root.querySelectorAll('.ltc-log-levels input')].map(i => [i.value, i.checked]),
        [['2', true], ['3', true], ['4', true], ['5', true]], 'the configuration\'s debug on: DEBUG starts shown');
    server.evaluate = async (body) => ({ status: 200, body: { success: true, data: await jsResult([rule, off], body.data_sources), debug: true,
        log: [{ level: 'DEBUG', message: 'Rule evaluated:', context: { rule: { id: 3 } } }] } });
    await runIt(on.root);
    assert.ok(['Tap Rules to evaluate:', 'Rule evaluated:', 'The result, in full:'].every(t => on.run.lines.some(l => l.level === 'DEBUG' && l.text === t)), on.run.lines.map(l => l.text).join(' | '));
    const debugShown = () => [...on.root.querySelectorAll('.ltc-run-card')].map(c => [...c.querySelectorAll('.ltc-log-tag')].some(t => t.textContent === 'DEBUG'));
    assert.deepEqual(debugShown(), [true, true], 'DEBUG in both logs');
    const debug = on.root.querySelector('.ltc-log-levels input[value="5"]');
    debug.checked = false;
    debug.dispatchEvent(new window.Event('change'));
    assert.deepEqual(debugShown(), [false, false], 'one box hides it in both');
    assert.match(on.root.querySelector('.ltc-log-note').textContent, /Its debug is on: every line, DEBUG too, whole\.$/);
});

test('a line\'s objects are JSON in a read-only text box beneath it; Copy copies the whole log as text', async () => {
    let copied = null;
    Object.defineProperty(globalThis.navigator, 'clipboard', { configurable: true, value: { writeText: async (text) => { copied = text; } } });
    const { run, root } = mounted(given({ order: { number: 'A-1001' } }));
    await runIt(root);
    const box = root.querySelector('.ltc-log-objects');
    assert.equal(box.tagName, 'TEXTAREA');
    assert.equal(box.readOnly, true);
    assert.equal(box.value, run.lines.find(l => l.objects.length).objects.map(o => JSON.stringify(o, null, 2)).join('\n'));
    assert.equal(box.rows, 4, 'a few lines tall until dragged taller');
    const note = root.querySelector('.ltc-log-note');
    assert.equal(note.textContent, 'What the JavaScript engine logged on this run. In your own app the same lines go to the browser\'s developer tools (the Console), at the levels your Tapcraft configuration switches on (logLevels ↗ (opens in a new tab)). Its debug is off, so it logs no DEBUG line and an error is its kind alone: a line\'s detail can hold what your page should not show. Turn debug on in your Tapcraft configuration to see the whole of it here.');
    assert.equal(note.querySelector('a').textContent, 'logLevels ↗ (opens in a new tab)');
    assert.equal(note.querySelector('a').getAttribute('href'), 'https://github.com/HogansDesign/logictapcraft/blob/main/docs/guides/dev-logger.md#levels', 'to the DevLogger docs');

    click([...root.querySelectorAll('.ltc-log button')].find(b => b.textContent === 'Copy'));
    await new Promise(r => setTimeout(r, 0));
    assert.equal(copied, logText(run.lines));
    assert.match(copied, /^\[(ERROR|WARN|INFO)\] /);
    assert.equal(root.querySelector('.ltc-log [role="status"]').textContent, 'Copied.');

    Object.defineProperty(globalThis.navigator, 'clipboard', { configurable: true, value: { writeText: async () => { throw new Error('denied'); } } });
    click([...root.querySelectorAll('.ltc-log button')].find(b => b.textContent === 'Copy'));
    await new Promise(r => setTimeout(r, 0));
    assert.equal(root.querySelector('.ltc-log [role="status"]').textContent, 'This browser would not copy it.');
});

test('each part links to its docs page at the host\'s address; false links nothing', async () => {
    const { root } = mounted(given({ order: { number: 'A-1001', total: 750 } }), { docs: '/docs/{page}' });
    await runIt(root);
    const links = [...root.querySelectorAll('a.ltc-docs-link')].map(a => a.getAttribute('href'));
    for (const href of ['/docs/reference/results-and-failure-semantics#outcomes',
        '/docs/concepts/evaluation-model#conclusion', '/docs/reference/results-and-failure-semantics#result-shape', '/docs/guides/dev-logger']) {
        assert.ok(links.includes(href), href);
    }
    assert.ok([...root.querySelectorAll('a.ltc-docs-link')].every(a => a.target === '_blank' && a.rel === 'noopener'));
    for (const a of root.querySelectorAll('a.ltc-docs-link')) {
        assert.equal(a.querySelector('.ltc-new-tab').getAttribute('aria-hidden'), 'true', 'its ↗ is for the eye alone');
        assert.equal(a.querySelector('.ltc-visually-hidden').textContent, ' (opens in a new tab)', 'a screen reader is told it opens a new tab');
    }
    assert.deepEqual(texts(root, '.ltc-run-card h5').slice(0, 1), ['The result'], 'a heading is its text alone');

    const plain = mounted(given({ order: { number: 'A-1001', total: 750 } }), { docs: false });
    await runIt(plain.root);
    assert.equal(plain.root.querySelectorAll('a').length, 0);
    const byDefault = mounted(given({ order: { number: 'A-1001', total: 750 } }));
    assert.equal(byDefault.root.querySelector('a.ltc-docs-link').getAttribute('href'), 'https://github.com/HogansDesign/logictapcraft/blob/main/docs/concepts/evaluation-model.md#tap-rules', 'what a tap\'s rules are, above the picker, before any run');
});

test('a result\'s tone: fail when stopped or not run, warn when it passed with a warning, a failure that blocked nothing or a rule that dropped out, none when nothing ran', () => {
    const base = { success: true, conclusion_by: null, evaluations: [{ sequence: 1, passed: true }], warnings: [] };
    assert.equal(tone(base), 'pass');
    assert.equal(tone({ ...base, success: false, conclusion_by: 1.1 }), 'fail');
    assert.equal(tone({ ...base, success: true, conclusion_by: 'engine', evaluations: [] }), 'fail', 'the engine could not run it');
    assert.equal(tone({ ...base, warnings: [{ sequence: 1, message: 'w' }] }), 'warn');
    assert.equal(tone({ ...base, failed_without_blocking: { warned: 0, logged: 1 } }), 'warn');
    assert.equal(tone({ ...base, engine_error: { dropped: [{ rule: { sequence: 2 }, message: 'm' }] } }), 'warn');
    assert.equal(tone({ ...base, evaluations: [] }), 'none');
});

test('a server log line reads as the browser\'s: its level, its message, its context the one object when it has one', () => {
    assert.deepEqual(serverLine({ level: 'ERROR', message: 'Rule could not be evaluated.', context: { rule: { sequence: 2 } } }),
        { level: 'ERROR', text: 'Rule could not be evaluated.', objects: [{ rule: { sequence: 2 } }] });
    assert.deepEqual(serverLine({ level: 'INFO', message: "O'Hogan 🙂", context: [] }), { level: 'INFO', text: "O'Hogan 🙂", objects: [] });
    assert.deepEqual(serverLine(null), { level: 'INFO', text: '', objects: [] });
});

test('each card reads top to bottom: its verdict, the result in a card of its tone, the detail, then its log last', async () => {
    const { root } = mounted();
    await runIt(root);
    const cards = root.querySelectorAll('.ltc-run-card');
    assert.equal(cards.length, 2, 'a card for each engine');
    for (const card of cards) {
        const order = [...card.children].map(n => n.className || n.tagName);
        assert.deepEqual(order, ['H4', 'ltc-titled', 'ltc-run-why', 'ltc-run-result ltc-run-tone-fail', 'ltc-run-detail', 'ltc-log'], order.join());
        assert.match(card.querySelector('.ltc-run-why').textContent, /^Sub-rule 1\.1 checked order\.total num_<= \[500\], and read order\.total: /, 'why, under the verdict');
        assert.equal(JSON.parse(card.querySelector('.ltc-run-result pre').textContent).conclusion_by, 1.1, 'the whole result');
    }
});

test('the PHP card shows the server log Run it was answered with, and says why DEBUG is missing while the server\'s debug is off', async () => {
    const answered = (debug, log) => async (body) => ({ status: 200, body: { success: true, data: await jsResult([rule, off], body.data_sources), log, debug } });
    server.evaluate = answered(false, [{ level: 'INFO', message: 'Tap Rules evaluated.', context: { type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' } }]);
    const { root } = mounted();
    await runIt(root);
    const php = root.querySelectorAll('.ltc-run-card')[1];
    assert.equal(php.querySelector('.ltc-log h5').textContent, 'Server log (1 line)');
    assert.deepEqual(texts(php, '.ltc-log-lines li .ltc-log-tag'), ['INFO']);
    assert.equal(php.querySelector('.ltc-log-objects').value, JSON.stringify({ type: 'LTC_PRACTICE', area: 'PRACTICE_LANE' }, null, 2));
    assert.equal(php.querySelector('.ltc-log-note').textContent, 'What the PHP engine logged on this run, as your server\'s logger (PSR-3) got it. Your configuration\'s debug is off, so it logs no DEBUG line and an error is its class alone: a line\'s detail can hold a host, a table or a secret. Turn debug on in your PHP configuration to see the whole of it here (debug ↗ (opens in a new tab)).');
    assert.equal(php.querySelector('.ltc-log-note a').getAttribute('href'), 'https://github.com/HogansDesign/logictapcraft/blob/main/docs/reference/php-config.md#debug');

    server.evaluate = answered(true, [{ level: 'DEBUG', message: 'Rule evaluated:', context: { rule: { id: 3 } } }]);
    await runIt(root);
    assert.deepEqual(texts(root.querySelectorAll('.ltc-run-card')[1], '.ltc-log-lines .ltc-log-tag'), [], 'DEBUG not shown until its box is ticked');
    const debug = root.querySelector('.ltc-log-levels input[value="5"]');
    debug.checked = true;
    debug.dispatchEvent(new window.Event('change'));
    const on = root.querySelectorAll('.ltc-run-card')[1];
    assert.deepEqual(texts(on, '.ltc-log-lines .ltc-log-tag'), ['DEBUG']);
    assert.equal(on.querySelector('.ltc-log-note').textContent, 'What the PHP engine logged on this run, as your server\'s logger (PSR-3) got it. Your configuration\'s debug is on: every line, DEBUG too, whole. ');
});
