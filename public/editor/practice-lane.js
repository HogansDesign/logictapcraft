// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, with the Rule Editor: the Practice Lane, a page of its own.
 *
 * Where an author tries a rule before it is real. They export one from Rule Manager and import it here (or
 * start from worked rules: the demo's, or a Tapcraft Source's; or a new rule of their own), change it in the Rule
 * Editor below, and run it. A Tapcraft Source's worked rules come with what it answers now and a sample made from it
 * (POST {practice}/source); the host's GET {practice}/sources says which it offers.
 * An import is a copy: its type and area end _COPY, it goes at the end of that set, never replacing a rule,
 * and each value it reads is added to the user's own data source (stubData(), a guess from each operator),
 * the values already there kept (POST {practice}/import). The editor is the Rule Editor as it ships, every
 * part of it, over the practice store (the config's endpoints.practice, the host's EditorController on that
 * store); the values are in the Practice Lane DataSource (practice-data.js). Between them, Run it
 * (practice-run.js) runs one tap's rules of the practice store, picked from those it holds, on the saved data
 * source in both engines, the host's {practice}/evaluate route for the PHP one.
 *
 *   import config from '/assets/logictapcraft.config.js';
 *   import { PracticeLane } from '/path/to/vendor/hogansdesign/logictapcraft/public/editor/practice-lane.js';
 *   new PracticeLane(document.getElementById('practice-lane'), { config }).mount();
 *
 * and load editor.css beside it. setsOf(rules) is the Tap Rules the rules make, as Run it offers them.
 */
import { DOCS, docsAt, docsLink, el } from './dom.js';
import { LogicTapcraftEditor, importDialog } from './editor.js';
import { buildData, openDataSource, stubData } from './practice-data.js';
import { PracticeRun } from './practice-run.js';
import { readEndpoints } from '../js/endpoints.js';

/** The demo's rules, beside this file in the package's public/: where the lane's demo option points by default. */
export const DEMO_RULES = new URL('../modules/time-off-request/rules.json', import.meta.url).href;

/** The Tap Rules the rules make, each {type, area} once, by type and then area. */
export function setsOf(rules) {
    const seen = new Map();
    for (const r of rules) {
        const key = JSON.stringify([r.type, r.area]);
        if (!seen.has(key)) seen.set(key, { type: r.type, area: r.area });
    }
    return [...seen.values()].sort((a, b) => String(a.type).localeCompare(String(b.type)) || String(a.area).localeCompare(String(b.area)));
}

/** Where the lane keeps the Run it card's fold and the set it was left on, in this browser. */
export const KEPT_KEY = 'logictapcraft.practice-lane';

/**
 * The browser's storage, as the lane uses it: read and write never throw (storage can be off, full or
 * blocked), and what can't be read is nothing.
 */
function keeper(storage) {
    return {
        read() {
            try {
                const text = storage?.getItem(KEPT_KEY);
                const read = text ? JSON.parse(text) : null;
                return read !== null && typeof read === 'object' && !Array.isArray(read) ? read : {};
            } catch {
                return {};
            }
        },
        write(kept) {
            try { storage?.setItem(KEPT_KEY, JSON.stringify(kept)); } catch { /* kept for this visit only */ }
        },
    };
}

/** The browser's localStorage, or null where reading it throws (blocked site data). */
function localStore() {
    try { return globalThis.localStorage ?? null; } catch { return null; }
}

/** The browser's sessionStorage, or null where reading it throws: the tab's own, gone when the tab closes. */
function tabStore() {
    try { return globalThis.sessionStorage ?? null; } catch { return null; }
}

/** Where a tab keeps its sandbox key. */
export const SANDBOX_KEY = 'logictapcraft.practice-lane.sandbox';

/**
 * This tab's sandbox key: a random value it keeps for itself (sessionStorage), made the first time; with no storage, one for
 * this page. It scopes the tab's sandbox to the tab, and never guards anything: it is no security token.
 */
export function sandboxKey(storage) {
    let key = null;
    try { key = storage?.getItem(SANDBOX_KEY) ?? null; } catch { /* a key for this page alone */ }
    if (typeof key !== 'string' || !/^[A-Za-z0-9_-]{16,64}$/.test(key)) {
        const bytes = new Uint8Array(16);
        globalThis.crypto.getRandomValues(bytes);
        key = [...bytes].map(b => b.toString(16).padStart(2, '0')).join('');
        try { storage?.setItem(SANDBOX_KEY, key); } catch { /* kept for this page only */ }
    }
    return key;
}

/** The choice that is the practice store itself (its rules shared, the student's data source their own), beside the sandboxes. */
const PERSONAL = 'personal:';

/** A set as kept, or null: {type, area}, both text. */
function keptSet(value) {
    return value !== null && typeof value === 'object' && typeof value.type === 'string' && typeof value.area === 'string'
        ? { type: value.type, area: value.area } : null;
}

/** A sandbox's rules, read only: each one's set (its area), its place, what it reads, its check, what happens when it fails, and what it says. */
function rulesTable(rules) {
    const line = (rule, sub) => el('tr', { class: sub ? 'is-sub' : '' },
        el('td', {}, sub ? '' : String(rule.area)),
        el('td', {}, String(rule.sequence)),
        el('td', {}, el('code', {}, (rule.target ?? rule.depends ?? []).join(', '))),
        el('td', {}, el('code', {}, `${rule.operator_name}${rule.criteria === null || rule.criteria === undefined ? '' : ` ${JSON.stringify(rule.criteria)}`}`)),
        el('td', {}, String(rule.on_fail)), el('td', {}, String(rule.fail ?? '')));
    return el('table', { class: 'ltc-table ltc-lane-sandbox-table' },
        el('caption', { class: 'ltc-visually-hidden' }, 'The sandbox\'s rules: each one\'s set, its place, what it reads, its check, what happens when it fails, and what it says'),
        el('thead', {}, el('tr', {}, ...['Set', 'Rule', 'Reads', 'Check', 'When it fails', 'It says'].map(t => el('th', { scope: 'col' }, t)))),
        el('tbody', {}, ...rules.flatMap(rule => [line(rule, false), ...(rule.sub_rule ?? []).map(sub => line(sub, true))])));
}

export class PracticeLane {
    /**
     * @param {HTMLElement} root
     * @param {{config?: object, endpoint?: string, fetchOptions?: RequestInit, docs?: string|false, storage?: Storage|null, now?: function(): Date, demo?: string|false, demoLabel?: string, tabStorage?: Storage|null}} options
     *        config: the LogicTapcraft configuration, whose endpoints.practice is where the practice store's
     *        routes are (its debug and hits are Run it's browser engine's: with hits on, each of its runs is
     *        recorded through {practice}/record_hits); endpoint: an address given in code, used in place of the config's; docs: the docs'
     *        address with a {page} slot ('/docs/{page}'), the product repository's docs by default, false for
     *        no links; storage: where the Run it card's fold and its set are kept between visits (this
     *        browser's localStorage by default; null keeps nothing); now: the moment "today" is read from,
     *        for an import's dates and for Run it (the browser's clock by default); demo: where the demo's
     *        rules are read from, the first of the worked rules offered (DEMO_RULES by default), false for none;
     *        demoLabel: what that choice is called ('The demo: Time Off Request' by default); tabStorage: where this tab keeps its
     *        sandbox key (the browser's sessionStorage by default); refresh: where the host refreshes a Tapcraft Source, its
     *        name in a {name} slot ('/data-source/{name}/refresh', a POST of {}), for a Refresh button beside the worked rules
     *        when a source has no copy to read; left out, no button
     */
    constructor(root, { config, endpoint, heading = 2, fetchOptions = {}, docs = DOCS, storage = localStore(), now, demo = DEMO_RULES, demoLabel = 'The demo: Time Off Request', tabStorage = tabStore(), refresh } = {}) {
        if (!root) throw new Error('PracticeLane: a root element is required.');
        const configured = config?.endpoints === undefined ? undefined : readEndpoints(config.endpoints).practice;
        this.endpoint = endpoint ?? configured;
        if (!this.endpoint) throw new Error('PracticeLane: no endpoint: set endpoints.practice in the Tapcraft config, or pass endpoint.');
        docsAt(docs, 'guides/practice-lane');   // a docs address with no {page} slot is refused here, by name
        if (demo !== false && typeof demo !== 'string') throw new Error(`PracticeLane: demo is where the demo's rules are read from, or false: ${JSON.stringify(demo)}`);
        if (refresh !== undefined && (typeof refresh !== 'string' || refresh.split('{name}').length !== 2)) {
            throw new Error(`PracticeLane: refresh is where the host refreshes a Tapcraft Source, its name in a {name} slot once: ${JSON.stringify(refresh)}`);
        }
        this.refreshAt = refresh;
        this.again = null;   // what the Refresh button tries again, once the source is refreshed
        this.root = root;
        this.fetchOptions = fetchOptions;
        this.docs = docs;
        if (![1, 2, 3].includes(heading)) throw new Error(`Invalid heading: ${JSON.stringify(heading)} (the title's level, 1 to 3)`);
        // The lane's title; its editor's title is one below it.
        this.heading = heading;
        this.keeper = keeper(storage);
        this.now = now;
        this.demo = demo;
        this.demoLabel = String(demoLabel);
        this.tabStorage = tabStorage;
        this.box = null;
        this.resetting = false;   // a Reset sandbox is out, holding the sandbox's buttons
        this.picking = 0;   // each sandbox pick a turn: a late answer to an earlier one is left unshown
        this.mine = [];
        // Run it's browser engine logs as the configuration's debug says: off, no DEBUG line.
        this.debug = config?.debug === true;
        // Run it's browser engine records its runs as the configuration's hits says: off, nothing is sent.
        this.hits = config?.hits === true;
    }

    /** One part of what is kept changed: the rest stays as it was. */
    keep(part) {
        this.keeper.write({ ...this.keeper.read(), ...part });
    }

    /**
     * The page: its header with the imports (one rule, or worked rules picked from the demo's and the Tapcraft
     * Sources' the host offers, asked for once), a note while the practice store holds no rule, Run it
     * (shown once it holds one, its set picker and the DataSource Editor button beside it; folded or
     * open as it was left), then the Rule Editor over the practice store. The data source is never read
     * here: Run it and the DataSource button each read it when clicked.
     */
    async mount() {
        const run = el('div', { class: 'ltc-lane-run', hidden: true });
        // Worked rules to start from: the demo's, then each Tapcraft Source the host offers, filled in once it has said.
        this.pick = el('select', { class: 'ltc-input ltc-lane-pick', id: 'ltc-lane-worked', disabled: true });
        this.importButton = el('button', { class: 'ltc-btn', type: 'button', onclick: () => this.importWorked() }, 'Import them');
        // Shown only when a Tapcraft Source had no copy to read and the host said where to refresh it.
        this.refreshButton = el('button', { class: 'ltc-btn', type: 'button', hidden: true, onclick: () => this.refreshSource() }, 'Refresh');
        this.worked = el('span', { class: 'ltc-lane-worked', hidden: true },
            el('label', { class: 'ltc-label', for: 'ltc-lane-worked' }, 'Rules from'), this.pick, this.importButton, this.refreshButton);
        // The fence: a sandbox's worked rules, read only, its data the student's to change for this tab alone.
        this.stripText = el('p', { class: 'ltc-lane-sandbox-text' });
        this.sandboxRules = el('div', { class: 'ltc-lane-sandbox-rules' });
        // What a sandbox's buttons did, said beside them: a live region kept on the page, so each answer is announced.
        this.stripSaid = el('p', { class: 'ltc-lane-sandbox-said', role: 'status' });
        this.resetButton = el('button', { class: 'ltc-btn', type: 'button', 'aria-describedby': 'ltc-lane-reset-help', onclick: () => this.resetSandbox() }, 'Reset sandbox');
        this.transferButton = el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', 'aria-describedby': 'ltc-lane-transfer-help', onclick: () => this.transfer() }, 'Transfer a copy');
        this.strip = el('section', { class: 'ltc-alert ltc-alert-info ltc-lane-sandbox', 'aria-label': 'Sandbox', hidden: true },
            this.stripText,
            el('div', { class: 'ltc-lane-sandbox-actions' },
                el('div', {}, this.resetButton, el('p', { class: 'ltc-help-text', id: 'ltc-lane-reset-help' }, 'Starts again from the source as it answers now: your changes to its data are gone.')),
                el('div', {}, this.transferButton, el('p', { class: 'ltc-help-text', id: 'ltc-lane-transfer-help' }, 'Puts these rules and this data into Personal, to change and keep: a copy already there is replaced, never doubled.'))),
            this.stripSaid,
            this.sandboxRules);
        const editor = el('div');
        this.runCard = run;
        this.empty = el('p', { class: 'ltc-alert ltc-alert-info ltc-lane-empty', role: 'status', hidden: true },
            'Nothing here yet. Export a rule from Rule Manager and import it here, start from worked rules, or open the Rule Editor below to add a new rule.');
        // Folded until the editor first says how many rules there are: open with some, folded with none (onRules).
        this.rulesCard = el('details', { class: 'ltc-lane-rule' }, el('summary', { class: 'ltc-lane-rule-title' }, 'Your practice rules (the Rule Editor)'), editor);
        this.dataButton = el('button', { class: 'ltc-btn ltc-btn-outline', type: 'button', onclick: () => this.openData() }, 'DataSource Editor');
        this.root.classList.add('ltc-editor', 'ltc-lane');
        this.root.replaceChildren(
            el('header', { class: 'ltc-header ltc-lane-header' },
                el(`h${this.heading}`, { class: 'ltc-title' }, 'The Practice Lane'),
                el('p', { class: 'ltc-muted ltc-lead' }, 'Try a rule before it is real. Export one from Rule Manager and import it here as a copy, change it, and run it in both engines on data of your own. The rules here are kept apart from your real rules. ',
                    docsLink(this.docs, 'guides/practice-lane')),
                // Rules from at the left; Import a rule at the far right.
                el('div', { class: 'ltc-actions ltc-lane-imports' },
                    this.worked,
                    el('button', { class: 'ltc-btn ltc-btn-primary ltc-lane-import-one', type: 'button', onclick: () => this.importOne() }, 'Import a rule'))),
            this.empty, this.strip, run, this.rulesCard);
        const kept = this.keeper.read();
        this.run = new PracticeRun(run, { endpoint: this.endpoint, fetchOptions: this.fetchOptions, docs: this.docs, now: this.now, debug: this.debug, hits: this.hits,
            set: keptSet(kept.set), onSet: (set) => this.keep({ set }),
            data: async () => {
                const saved = await this.loadData();
                return saved ? { data: saved.data, errors: [] } : null;
            }, actions: [el('div', { class: 'ltc-run-data' },
                el('p', { class: 'ltc-help-text ltc-run-help' }, 'A data source is the data your rules read, each value named source.field (request.days). Here it is yours to fill in and change, and Run it runs on it. ',
                    docsLink(this.docs, 'reference/data-sources', 'Data sources')),
                this.dataButton)],
            open: kept.runOpen !== false, onFold: (open) => this.keep({ runOpen: open }) });
        this.run.render();
        this.editor = new LogicTapcraftEditor(editor, { endpoint: this.endpoint, title: 'Rules', heading: this.heading + 1, fetchOptions: this.fetchOptions,
            onRules: (rules) => {
                this.mine = rules;
                // On load alone: open when there are rules, folded when there are none; after that, the reader's fold stands.
                if (!this.rulesFolded) {
                    this.rulesFolded = true;
                    this.rulesCard.open = rules.length > 0;
                }
                if (this.box) return;   // a sandbox shows its own rules; Personal's wait for it
                this.runCard.hidden = rules.length === 0;
                this.empty.hidden = rules.length !== 0;
                this.run.offer(setsOf(rules));
            } });
        await this.editor.mount();
        await this.offerWorked();
    }

    /**
     * The worked rules offered: the demo's (the demo option), then each Tapcraft Source the host's GET {practice}/sources
     * names, by its provider. A host that offers none, or can't be asked, leaves the demo's alone; with neither, none.
     */
    async offerWorked() {
        const { ok, body } = await this.request('sources');
        const sources = ok && Array.isArray(body?.sources) ? body.sources.filter(s => typeof s?.source === 'string') : [];
        // With a cache to keep it in, a pick opens a sandbox and Personal is the student's own; without, a pick is imported.
        this.sandboxOn = ok && body?.sandbox === true;
        const sets = [
            ...(this.demo === false ? [] : [el('option', { value: '' }, this.demoLabel)]),
            ...sources.map(s => el('option', { value: s.source }, String(s.provider ?? s.source))),
        ];
        const options = this.sandboxOn && sets.length ? [el('option', { value: PERSONAL }, 'Personal: the lane\'s rules, your own data'), ...sets] : sets;
        this.pick.replaceChildren(...options);
        this.pick.disabled = options.length === 0;
        this.worked.hidden = options.length === 0;
        this.importButton.hidden = this.sandboxOn;
        if (this.sandboxOn) this.pick.addEventListener('change', () => this.pickWorked());
    }

    /** A pick, with sandboxes on: Personal is the student's own; any other opens that sandbox. */
    pickWorked() {
        return this.pick.value === PERSONAL ? this.personal() : this.openSandbox(this.pick.value === '' ? 'demo' : this.pick.value);
    }

    /** The picker put back on what the lane shows: the open sandbox's choice, or Personal. */
    showPicked() {
        this.pick.value = this.box ? (this.box.choice === 'demo' ? '' : this.box.choice) : PERSONAL;
    }

    /** This tab's sandbox, as every request about it names it. */
    sandboxOf(choice) {
        return { key: sandboxKey(this.tabStorage), choice };
    }

    /**
     * Opens a sandbox, fresh: a Tapcraft Source's worked rules on a fresh read of it (the host reads it), or the demo's rules
     * with a guess for each value they read. The rules are shown read only; Run it and the DataSource Editor work on it.
     */
    async openSandbox(choice, again = false) {
        // Each pick is a turn: an answer that comes after a later pick (or Personal) is left unshown, so the lane never shows
        // one choice while the picker names another.
        const turn = ++this.picking;
        const stale = () => turn !== this.picking;
        const asked = this.sandboxOf(choice);
        // A reset this pick overtakes never comes back to release the buttons it held: they are released here.
        if (this.resetting) this.busy(null);
        if (again) this.busy('Starting fresh…');
        this.resetting = again;
        if (choice === 'demo') {
            const rules = await this.demoRules();
            if (stale()) return { ok: false };
            if (!rules) {
                if (again) this.busy(null, 'Not reset: the demo\'s rules could not be read.');
                this.showPicked();
                return { ok: false };
            }
            Object.assign(asked, { rules, data: buildData(stubData(rules, this.now ? this.now() : new Date())).data, label: this.demoLabel });
        }
        const { ok, body } = await this.request('sandbox', { method: 'POST', body: JSON.stringify(asked) });
        if (stale()) return { ok: false };
        if (!ok) {
            const error = `No sandbox opened: ${body?.error ?? 'the server could not be asked'}`;
            if (again) this.busy(null, error);
            this.offerRefresh(body, () => this.openSandbox(choice));
            this.say(error);
            this.showPicked();
            return { ok: false };
        }
        this.offerRefresh(null);
        this.box = body;
        this.stripText.textContent = `Sandbox: ${body.label}'s worked rules, read only. Yours for this tab (and a copy of it you make): it is gone when you close them. `
            + 'Change its data in the DataSource Editor and run it; Transfer a copy keeps the rules and the data in Personal.';
        this.sandboxRules.replaceChildren(rulesTable(body.rules));
        this.strip.hidden = false;
        this.rulesCard.hidden = true;
        this.empty.hidden = true;
        this.runCard.hidden = false;
        // Run it's source is this sandbox as it opened: a run still out when the student leaves it reads what it began on.
        const box = body;
        this.run.use({
            rules: async () => ({ status: 200, body: { rules: box.rules } }),
            evaluate: (payload) => this.request('sandbox_evaluate', { method: 'POST', body: JSON.stringify({ ...this.sandboxOf(box.choice), ...payload }) }),
        });
        this.run.offer(setsOf(body.rules));
        const on = body.label === this.demoLabel ? 'the demo\'s data' : `what ${body.label} answers now`;
        this.say(`Opened a fresh sandbox: ${body.sets.join(', ')}, on ${on}.`);
        this.busy(null, again ? `Fresh: the sandbox is on ${on}; your changes to its data are gone.` : '');
        return { ok: true };
    }

    /** The sandbox's buttons held while a request is out, and what they did said beside them. */
    busy(working, said = working ?? '') {
        this.resetButton.disabled = this.transferButton.disabled = working !== null;
        if (working === null) this.resetting = false;
        this.stripSaid.replaceChildren(said);
    }

    /** Reset sandbox: the same worked rules on a fresh read, every change to its data gone. */
    resetSandbox() {
        return this.box ? this.openSandbox(this.box.choice, true) : null;
    }

    /** Personal: the practice store's rules and the student's own data source, as the lane is without a sandbox. */
    personal() {
        this.picking++;
        this.offerRefresh(null);
        this.box = null;
        this.strip.hidden = true;
        this.rulesCard.hidden = false;
        this.run.use(null);
        this.runCard.hidden = this.mine.length === 0;
        this.empty.hidden = this.mine.length !== 0;
        this.run.offer(setsOf(this.mine));
    }

    /**
     * Transfer a copy: the sandbox's rules and data into Personal (the host's upsert: each rule replaces the copy already at its
     * place, the sandbox's values replace the student's), then Personal's editor reads them back.
     */
    async transfer() {
        if (!this.box) return { ok: false };
        this.busy('Transferring a copy into Personal…');
        const { ok, body } = await this.request('sandbox_transfer', { method: 'POST', body: JSON.stringify(this.sandboxOf(this.box.choice)) });
        if (!ok) {
            this.busy(null, `Not transferred: ${body?.error ?? 'the server could not be asked'}`);
            return { ok: false };
        }
        await this.editor.load();
        const n = body.rules.length;
        const sets = [...new Set(body.rules.map(r => `${r.type} · ${r.area}`))].join(', ');
        const said = `Transferred a copy: ${n} rule${n === 1 ? '' : 's'} into ${sets} (${body.replaced} replaced, ${n - body.replaced} new), and the sandbox's values into your Practice Lane DataSource. `;
        this.busy(null);
        this.stripSaid.replaceChildren(said, el('button', { class: 'ltc-btn ltc-btn-sm', type: 'button', onclick: () => { this.pick.value = PERSONAL; this.personal(); } }, 'Go to Personal'));
        return { ok: true };
    }

    /**
     * Import them: the worked rules picked, the demo's (importDemo()) or a Tapcraft Source's (importSource()). The button waits
     * for the answer, so a double press imports them once.
     */
    async importWorked() {
        if (this.importButton.disabled) return { ok: false };
        this.importButton.disabled = true;
        try {
            return await (this.pick.value === '' ? this.importDemo() : this.importSource(this.pick.value));
        } finally {
            this.importButton.disabled = false;
        }
    }

    /**
     * A Tapcraft Source's worked rules, imported as copies by the host ({practice}/source): the source asked as a tap
     * asks it, what it answers and a sample made from it added to the user's data source. One that can't be read just
     * now imports nothing, and says so.
     */
    async importSource(source) {
        const { ok, body } = await this.request('source', { method: 'POST', body: JSON.stringify({ source }) });
        if (!ok) {
            const error = body?.error ?? 'the server could not be asked';
            this.offerRefresh(body, () => this.importSource(source));
            this.say(`Not imported: ${error}`);
            return { ok: false, error };
        }
        this.offerRefresh(null);
        return this.imported(body, ` from ${body.source?.provider ?? source}, with what it answers now and an example made from it`);
    }

    /**
     * The Refresh button, offered when a Tapcraft Source had no copy to read (its answer names it, `refreshable`: one that
     * asks its provider itself has nothing to refresh) and the host said where to refresh it; hidden otherwise. Pressed,
     * it tries `retry` again once the source is refreshed.
     */
    offerRefresh(answer, retry = null) {
        const can = this.refreshAt !== undefined && answer?.refreshable === true && typeof answer?.source === 'string';
        this.again = can ? { source: answer.source, provider: String(answer.provider ?? answer.source), retry } : null;
        this.refreshButton.hidden = !can;
        this.refreshButton.disabled = false;
        if (can) this.refreshButton.textContent = `Refresh ${this.again.provider}`;
    }

    /** Refresh: the host asks the source's provider for a new copy; then what failed is tried again. */
    async refreshSource() {
        const again = this.again;
        if (!again) return { ok: false };
        this.refreshButton.disabled = true;
        this.say(`Asking ${again.provider} for a new copy…`);
        const { ok, body } = await this.request(this.refreshAt.replace('{name}', encodeURIComponent(again.source)), { method: 'POST', body: '{}' }, true);
        if (this.again !== again) return { ok: false };   // the student has moved on
        if (!ok) {
            this.refreshButton.disabled = false;
            this.say(`${again.provider} was not refreshed: ${body?.error ?? 'the server could not be asked'}`);
            return { ok: false };
        }
        return again.retry();
    }

    async request(path, init = {}, whole = false) {
        // The host's headers in any form fetch takes (an object, pairs, a Headers); the JSON ones are ours.
        const { headers: extra, ...options } = this.fetchOptions;
        const headers = new Headers(extra);
        headers.set('Accept', 'application/json');
        if (init.body) headers.set('Content-Type', 'application/json');
        try {
            const response = await fetch(whole ? path : `${this.endpoint.replace(/\/$/, '')}/${path}`, { ...options, ...init, headers });
            let body = null;
            try { body = await response.json(); } catch { /* answered below */ }
            return { ok: response.status === 200, status: response.status, body };
        } catch (e) {
            return { ok: false, status: 0, body: { error: e.message } };
        }
    }

    /**
     * The saved data source, read from the store each time it is needed: {data, updated_by, …}, or null
     * when none is saved. A store that can't be read is thrown, in words.
     */
    async loadData(box = this.box) {
        // A sandbox's data is its own, kept by the host for this tab; Personal's is the student's data source.
        const { ok, status, body } = box
            ? await this.request('sandbox_data', { method: 'POST', body: JSON.stringify(this.sandboxOf(box.choice)) })
            : await this.request('data');
        if (!ok) throw new Error(body?.error ?? `answered ${status}`);
        return body?.data ? body : null;
    }

    /** Import a rule: the Import dialog, the rule read from it imported as a copy (importRules()). */
    importOne() {
        importDialog({
            title: 'Import a rule into the Practice Lane',
            help: 'One rule as JSON, as Rule Manager\'s Export writes it: its sub-rules and reactions ride with it. Paste it, or choose its file. It is added as a copy, its type and area ending _COPY, at the end of that set, and each value it reads is added to your Practice Lane DataSource.',
            action: 'Import it',
            onRead: async (rule) => {
                const done = await this.importRules([rule]);
                return done.ok ? true : { error: done.error };
            },
        });
    }

    /** Import the demo rules: the demo's Tap Rules read from the demo option, imported as copies (importRules()). */
    async importDemo() {
        const rules = await this.demoRules();
        if (!rules) return { ok: false, error: 'the demo\'s rules could not be read' };
        const done = await this.importRules(rules);
        if (!done.ok) this.say(`Not imported: ${done.error}`);
        return done;
    }

    /** The demo's Tap Rules, read from the demo option, in their order; null, and said, when they can't be read. */
    async demoRules() {
        try {
            const response = await fetch(this.demo);
            const file = await response.json();
            if (!response.ok || !Array.isArray(file?.rules)) throw new Error(`answered ${response.status}`);
            return [...file.rules].sort((a, b) => Number(a.sequence) - Number(b.sequence));
        } catch (e) {
            this.say(`The demo's rules could not be read: ${e.message}`);
            return null;
        }
    }

    /**
     * Imports rules as copies, at once ({practice}/import): each in its _COPY set, at its end, the values they
     * read added to the user's data source (the values there kept). Then the editor shows them and Run it picks
     * their set, and says what came in. {ok: true}, or {ok: false, error} when nothing was saved.
     */
    async importRules(rules) {
        const { data } = buildData(stubData(rules, this.now ? this.now() : new Date()));
        const { ok, body } = await this.request('import', { method: 'POST', body: JSON.stringify({ rules, data }) });
        if (!ok) {
            const fields = body?.errors ? Object.entries(body.errors).map(([field, message]) => `${field}: ${message}`).join(' ') : '';
            return { ok: false, error: [body?.error ?? 'the server could not be asked', fields].filter(Boolean).join(' ') };
        }
        return this.imported(body, '');
    }

    /** What an import answered, shown: the editor reads the rules back, Run it picks their set, and the lane says what came in. */
    async imported(body, from) {
        const saved = body.rules;
        const loaded = await this.editor.load();
        // The rules went into Personal: a sandbox open is left for it, so the student sees what came in and Run it runs it.
        if (this.box) {
            this.personal();
            this.showPicked();
        }
        this.rulesCard.open = true;
        this.run.choose({ type: saved[0].type, area: saved[0].area });
        this.editor.showSet(saved[0].type, saved[0].area);
        const n = saved.length;
        const added = body.added ?? 0;
        this.say(`Imported ${n === 1 ? `rule ${saved[0].id}` : `${n} rules`} into ${saved[0].type} · ${saved[0].area}${from}. `
            + `${added} value${added === 1 ? '' : 's'} added to your Practice Lane DataSource${added && from === '' ? ': a guess from each check, to change to your own' : ''}.`
            + (loaded.ok ? '' : ` Your rules could not be read back: ${loaded.error} Reload the page to see them.`));
        return { ok: true };
    }

    /** A line in Run it's status, where the lane says what an import did. */
    say(text) {
        this.runCard.hidden = false;
        this.run.say(text);
    }

    /**
     * The Practice Lane DataSource: the saved data source, read as the button is clicked, in a modal with
     * its own Save; none saved yet, the modal opens empty. A store that can't be read is said in Run it.
     * What it opened on, Personal or a sandbox, is what it saves to, whatever the lane shows by then; an answer
     * that comes once the lane has moved on is left unshown.
     */
    async openData() {
        const box = this.box;
        const moved = () => this.box?.choice !== box?.choice;
        let saved;
        try {
            saved = await this.loadData(box);
        } catch (e) {
            if (moved()) return null;
            this.run.say(`The Practice Lane DataSource could not be read: ${e.message}`);
            return null;
        }
        if (moved()) return null;
        return openDataSource({
            data: saved?.data ?? {},
            docs: this.docs,
            save: (data) => (box
                ? this.request('sandbox_data', { method: 'POST', body: JSON.stringify({ ...this.sandboxOf(box.choice), data }) })
                : this.request('data', { method: 'POST', body: JSON.stringify({ data }) })),
            onSaved: () => {},
        });
    }
}
