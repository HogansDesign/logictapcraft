// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The Rule Editor's page, for a test that mounts the editor or its Practice Lane (the lane's shipped tests in
 * practice/; start your own from it): one jsdom page whose window and document are the globals the editor reads, a stub server answering fetch from `replies`
 * and recording each request in `calls`, and the small hands a test clicks and types with. resetPage(), run
 * before every test, starts the server afresh and takes away what a test left on the page.
 */
import { JSDOM } from 'jsdom';

const dom = new JSDOM('<!doctype html><html><body><div id="root"></div></body></html>', { url: 'https://host.test/' });
const { window } = dom;
for (const key of ['window', 'document', 'Node', 'HTMLElement', 'Event', 'KeyboardEvent']) {  // atob/btoa: Node's own, as in a browser
    globalThis[key] = key === 'window' ? window : window[key];
}
window.HTMLElement.prototype.scrollIntoView = () => {};
// The page's storage is the browser's (jsdom's, for this page's origin), never Node's own experimental one,
// which warns on every read: a lane built with no storage of its own keeps its answers there.
Object.defineProperty(globalThis, 'localStorage', { value: window.localStorage, configurable: true, writable: true });
// The page's own long timers (a toast takes itself away seconds later, editor.js) never hold this file open:
// unref'd, each still fires while a test runs, but Node no longer waits for the last of them before the file
// can end, which it did for 7.6 s after the last test. A test's own waits are short, and stay held.
export const LONG_TIMER_MS = 1000;
const nodeSetTimeout = globalThis.setTimeout;
globalThis.setTimeout = (fn, ms, ...args) => {
    const timer = nodeSetTimeout(fn, ms, ...args);
    if (ms >= LONG_TIMER_MS) timer.unref();
    return timer;
};

const { LogicTapcraftEditor } = await import(new URL('../../public/editor/editor.js', import.meta.url));

export { window, LogicTapcraftEditor };

export const operators = [
    { name: 'exists', type: 'BOOLEAN', description: 'Checks if a field has a value' },
    { name: 'in_set', type: 'STRING', description: 'Checks if a value is within a given set' },
    { name: 'num_>=', type: 'NUMERIC', description: 'Checks if a number is at least the criteria' },
];

export const baseRule = {
    id: 7, active: 1, type: 'STATUS', area: 'APPROVED', sequence: 1, target: ['request.start'],
    operator_name: 'exists', criteria: null, sub_rule: null, on_fail: 'RESTRICT', on_pass: 'CONTINUE', reaction: null,
    pass: null, fail: 'A start date is required.', warn: null, description: 'Why: payroll needs it.\nMore detail.',
    updated_by: 'test@logictapcraft.pkg', updated_at: '2026-11-09 10:00:00', created_at: '2026-11-09 10:00:00',
};

export let calls;
export let replies;

function stubFetch() {
    globalThis.fetch = async (url, init = {}) => {
        const action = url.split('/').pop();
        const body = init.body ? JSON.parse(init.body) : undefined;
        calls.push({ method: init.method, action, body, init });
        // A reply may be a promise: a test holds a request open while it presses again.
        const reply = (await replies[action]?.(body)) ?? { status: 404, body: { error: 'no stub' } };
        return { status: reply.status, json: async () => reply.body };
    };
}

/** Before every test: the stub server afresh, and nothing left on the page from the last. */
export function resetPage() {
    calls = [];
    replies = {};
    stubFetch();
    document.querySelectorAll('.ltc-toasts, .ltc-backdrop').forEach(n => n.remove());
}

/**
 * The editor mounted on rules (and anything else the server's answer holds, as { reserved }). No rule is listed
 * until the list is narrowed, so where every rule shares one type it is chosen in the type filter, as an author
 * would; pass { narrow: false } to find the page as the author first does.
 */
export async function mounted(rules = [structuredClone(baseRule)], answer = {}, { narrow = true } = {}) {
    replies.rules = () => ({ status: 200, body: { rules, operators, ...answer } });
    const root = document.getElementById('root');
    root.replaceChildren();
    const editor = new LogicTapcraftEditor(root, { endpoint: 'https://api.test/editor' });
    await editor.mount();
    const types = new Set(rules.map(r => r.type));
    if (narrow && types.size === 1) choose(root.querySelector('[aria-label="Filter by type"]'), [...types][0]);
    return { editor, root };
}

/** A filter's option chosen, as the author picks it. */
export const choose = (select, value) => { select.value = value; select.dispatchEvent(new window.Event('change', { bubbles: true })); };

export const flush = () => new Promise(r => setTimeout(r, 0));
export const click = (node) => node.dispatchEvent(new window.Event('click', { bubbles: true }));
export const type = (node, value) => { node.value = value; node.dispatchEvent(new window.Event('input', { bubbles: true })); };
/** A search typed and Enter pressed, as the author does: the list redrawn at once, no redraw left waiting. */
export const search = (node, value) => {
    type(node, value);
    node.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
};
export const button = (root, text) => [...root.querySelectorAll('button')].find(b => b.textContent.trim() === text);
