// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, with the Rule Editor: the Practice Lane, a page of its own.
 *
 * Where an author tries a rule before it is real. They export one from Rule Manager and import it here (or
 * start from the demo's rules, or a new rule of their own), change it in the Rule Editor below, and run it.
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

/** A set as kept, or null: {type, area}, both text. */
function keptSet(value) {
    return value !== null && typeof value === 'object' && typeof value.type === 'string' && typeof value.area === 'string'
        ? { type: value.type, area: value.area } : null;
}

export class PracticeLane {
    /**
     * @param {HTMLElement} root
     * @param {{config?: object, endpoint?: string, fetchOptions?: RequestInit, docs?: string|false, storage?: Storage|null, now?: function(): Date, demo?: string|false}} options
     *        config: the LogicTapcraft configuration, whose endpoints.practice is where the practice store's
     *        routes are (its debug and hits are Run it's browser engine's: with hits on, each of its runs is
     *        recorded through {practice}/record_hits); endpoint: an address given in code, used in place of the config's; docs: the docs'
     *        address with a {page} slot ('/docs/{page}'), the product repository's docs by default, false for
     *        no links; storage: where the Run it card's fold and its set are kept between visits (this
     *        browser's localStorage by default; null keeps nothing); now: the moment "today" is read from,
     *        for an import's dates and for Run it (the browser's clock by default); demo: where the demo's
     *        rules are read from for Import the demo rules (DEMO_RULES by default), false for no such button
     */
    constructor(root, { config, endpoint, heading = 2, fetchOptions = {}, docs = DOCS, storage = localStore(), now, demo = DEMO_RULES } = {}) {
        if (!root) throw new Error('PracticeLane: a root element is required.');
        const configured = config?.endpoints === undefined ? undefined : readEndpoints(config.endpoints).practice;
        this.endpoint = endpoint ?? configured;
        if (!this.endpoint) throw new Error('PracticeLane: no endpoint: set endpoints.practice in the Tapcraft config, or pass endpoint.');
        docsAt(docs, 'guides/practice-lane');   // a docs address with no {page} slot is refused here, by name
        if (demo !== false && typeof demo !== 'string') throw new Error(`PracticeLane: demo is where the demo's rules are read from, or false: ${JSON.stringify(demo)}`);
        this.root = root;
        this.fetchOptions = fetchOptions;
        this.docs = docs;
        if (![1, 2, 3].includes(heading)) throw new Error(`Invalid heading: ${JSON.stringify(heading)} (the title's level, 1 to 3)`);
        // The lane's title; its editor's title is one below it.
        this.heading = heading;
        this.keeper = keeper(storage);
        this.now = now;
        this.demo = demo;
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
     * The page: its header with the two imports, a note while the practice store holds no rule, Run it
     * (shown once it holds one, its set picker and the DataSource Editor button beside it; folded or
     * open as it was left), then the Rule Editor over the practice store. The data source is never read
     * here: Run it and the DataSource button each read it when clicked.
     */
    async mount() {
        const run = el('div', { class: 'ltc-lane-run', hidden: true });
        const editor = el('div');
        this.runCard = run;
        this.empty = el('p', { class: 'ltc-alert ltc-alert-info ltc-lane-empty', role: 'status', hidden: true },
            'Nothing here yet. Export a rule from Rule Manager and import it here, start from the demo\'s rules, or add a new rule in the editor below.');
        this.rulesCard = el('details', { class: 'ltc-lane-rule', open: true }, el('summary', { class: 'ltc-lane-rule-title' }, 'Your practice rules (the Rule Editor)'), editor);
        this.dataButton = el('button', { class: 'ltc-btn ltc-btn-outline', type: 'button', onclick: () => this.openData() }, 'DataSource Editor');
        this.root.classList.add('ltc-editor', 'ltc-lane');
        this.root.replaceChildren(
            el('header', { class: 'ltc-header ltc-lane-header' },
                el(`h${this.heading}`, { class: 'ltc-title' }, 'The Practice Lane'),
                el('p', { class: 'ltc-muted ltc-lead' }, 'Try a rule before it is real. Export one from Rule Manager and import it here as a copy, change it, and run it in both engines on data of your own. The rules here are kept apart from your real rules. ',
                    docsLink(this.docs, 'guides/practice-lane')),
                el('div', { class: 'ltc-actions ltc-lane-imports' },
                    el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: () => this.importOne() }, 'Import a rule'),
                    this.demo === false ? null : el('button', { class: 'ltc-btn', type: 'button', onclick: () => this.importDemo() }, 'Import the demo rules'))),
            this.empty, run, this.rulesCard);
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
                this.runCard.hidden = rules.length === 0;
                this.empty.hidden = rules.length !== 0;
                this.run.offer(setsOf(rules));
            } });
        await this.editor.mount();
    }

    async request(path, init = {}) {
        // The host's headers in any form fetch takes (an object, pairs, a Headers); the JSON ones are ours.
        const { headers: extra, ...options } = this.fetchOptions;
        const headers = new Headers(extra);
        headers.set('Accept', 'application/json');
        if (init.body) headers.set('Content-Type', 'application/json');
        try {
            const response = await fetch(`${this.endpoint.replace(/\/$/, '')}/${path}`, { ...options, ...init, headers });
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
    async loadData() {
        const { ok, status, body } = await this.request('data');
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
        let rules;
        try {
            const response = await fetch(this.demo);
            const file = await response.json();
            if (!response.ok || !Array.isArray(file?.rules)) throw new Error(`answered ${response.status}`);
            rules = [...file.rules].sort((a, b) => Number(a.sequence) - Number(b.sequence));
        } catch (e) {
            this.say(`The demo's rules could not be read: ${e.message}`);
            return { ok: false, error: e.message };
        }
        const done = await this.importRules(rules);
        if (!done.ok) this.say(`Not imported: ${done.error}`);
        return done;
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
        const saved = body.rules;
        const loaded = await this.editor.load();
        this.rulesCard.open = true;
        this.run.choose({ type: saved[0].type, area: saved[0].area });
        this.editor.showSet(saved[0].type, saved[0].area);
        const n = saved.length;
        const added = body.added ?? 0;
        this.say(`Imported ${n === 1 ? `rule ${saved[0].id}` : `${n} rules`} into ${saved[0].type} · ${saved[0].area}. `
            + `${added} value${added === 1 ? '' : 's'} added to your Practice Lane DataSource${added ? ': a guess from each check, to change to your own' : ''}.`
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
     */
    async openData() {
        let saved;
        try {
            saved = await this.loadData();
        } catch (e) {
            this.run.say(`The Practice Lane DataSource could not be read: ${e.message}`);
            return null;
        }
        return openDataSource({
            data: saved?.data ?? {},
            docs: this.docs,
            save: (data) => this.request('data', { method: 'POST', body: JSON.stringify({ data }) }),
            onSaved: () => {},
        });
    }
}
