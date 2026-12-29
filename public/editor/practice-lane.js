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
 * source in both engines, the host's {practice}/evaluate route for the PHP one. Every rule and value here is the acting
 * user's own, kept apart from every other student's by the host; Reset All (POST {practice}/reset) deletes all of theirs.
 *
 *   import config from '/assets/logictapcraft.config.js';
 *   import { PracticeLane } from '/path/to/vendor/hogansdesign/logictapcraft/public/editor/practice-lane.js';
 *   new PracticeLane(document.getElementById('practice-lane'), { config }).mount();
 *
 * and load editor.css beside it. setsOf(rules) is the Tap Rules the rules make, as Run it offers them.
 */
import { DOCS, docsAt, docsLink, el, modal } from './dom.js';
import { LogicTapcraftEditor, importDialog } from './editor.js';
import { buildData, mix, openDataSource, rowsFrom, stubData } from './practice-data.js';
import { PracticeRun } from './practice-run.js';
import { readEndpoints } from '../js/endpoints.js';

/** The shipped demo, Acme Solar, beside this file in the package's public/: its module, and the files its data is in. */
const DEMO_MODULE = new URL('../demo/solar-application/', import.meta.url);
const DEMO_DATA = new URL('../demo/data/', import.meta.url);

/** The lender picked on the demo's application when it opens here: the one that asks the most, so the most rules have work to do. */
const DEMO_LENDER = 'copperleaf';

/** The demo's rules: where the lane's demo option points by default. */
export const DEMO_RULES = new URL('rules.json', DEMO_MODULE).href;

/** A JSON file, or an error that names it. */
async function readFile(at) {
    const response = await fetch(at);
    if (!response.ok) throw new Error(`${String(at).split('/').at(-1)} answered ${response.status}`);
    return response.json();
}

/** The shipped demo's own data, as its page puts it together when a lender is picked. */
async function demoData(now) {
    const definition = await readFile(new URL('module.json', DEMO_MODULE).href);
    const files = await Promise.all(definition.sources.map(async ({ name }) => [name, await readFile(new URL(`${name}.json`, DEMO_DATA).href)]));
    // Loaded only when the demo is picked: a host that leaves the demo's module out still has its lane.
    const { caseSources } = await import(new URL('cases.js', DEMO_MODULE).href);
    return caseSources({ lender: DEMO_LENDER }, definition, Object.fromEntries(files), now);
}

/** The Tap Rules the rules make, each {type, area} once, by type and then area. */
export function setsOf(rules) {
    const seen = new Map();
    for (const r of rules) {
        const key = JSON.stringify([r.type, r.area]);
        if (!seen.has(key)) seen.set(key, { type: r.type, area: r.area });
    }
    return [...seen.values()].sort((a, b) => String(a.type).localeCompare(String(b.type)) || String(a.area).localeCompare(String(b.area)));
}

/** The turning mark beside what is being waited on: the words beside it say what, so a screen reader skips it. */
const spinner = () => el('span', { class: 'ltc-spinner', 'aria-hidden': 'true' });

/** Text ended as a sentence, so another can follow it. */
const sentence = (text) => (/[.!?…]$/.test(text) ? text : `${text}.`);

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

/** The picker's value while no common source is picked: its prompt, never a choice. */
const NONE = 'none:';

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
     * @param {{config?: object, endpoint?: string, fetchOptions?: RequestInit, docs?: string|false, storage?: Storage|null, now?: function(): Date, demo?: string|false, demoLabel?: string, sourceNames?: Record<string, string>, tabStorage?: Storage|null}} options
     *        config: the LogicTapcraft configuration, whose endpoints.practice is where the practice store's
     *        routes are (its debug and hits are Run it's browser engine's: with hits on, each of its runs is
     *        recorded through {practice}/record_hits); endpoint: an address given in code, used in place of the config's; docs: the docs'
     *        address with a {page} slot ('/docs/{page}'), the product repository's docs by default, false for
     *        no links; storage: where the Run it card's fold and its set are kept between visits (this
     *        browser's localStorage by default; null keeps nothing); now: the moment "today" is read from,
     *        for an import's dates and for Run it (the browser's clock by default); demo: where the demo's
     *        rules are read from, the first of the worked rules offered (DEMO_RULES by default, which comes with its own
     *        data; rules of your own come with a guess for each value they read), false for none;
     *        demoLabel: what that choice is called ('Acme Solar demo' by default); sourceNames: what the picker calls each
     *        Tapcraft Source, by its name ({ illness: 'US Centers for Disease Control and Prevention (CDC)' }), its provider where
     *        none is given: the picker has room for a full name, the buttons and messages keep the provider's short one; tabStorage: where this tab keeps its
     *        sandbox key (the browser's sessionStorage by default); refresh: where the host refreshes a Tapcraft Source, its
     *        name in a {name} slot ('/data-source/{name}/refresh', a POST of {}), for a Refresh button beside the worked rules
     *        when a source has no copy to read; left out, no button
     */
    constructor(root, { config, endpoint, heading = 2, fetchOptions = {}, docs = DOCS, storage = localStore(), now, demo = DEMO_RULES, demoLabel = 'Acme Solar demo', sourceNames = {}, tabStorage = tabStore(), refresh } = {}) {
        if (!root) throw new Error('PracticeLane: a root element is required.');
        const configured = config?.endpoints === undefined ? undefined : readEndpoints(config.endpoints).practice;
        this.endpoint = endpoint ?? configured;
        if (!this.endpoint) throw new Error('PracticeLane: no endpoint: set endpoints.practice in the Tapcraft config, or pass endpoint.');
        docsAt(docs, 'guides/practice-lane');   // a docs address with no {page} slot is refused here, by name
        if (demo !== false && typeof demo !== 'string') throw new Error(`PracticeLane: demo is where the demo's rules are read from, or false: ${JSON.stringify(demo)}`);
        if (refresh !== undefined && (typeof refresh !== 'string' || refresh.split('{name}').length !== 2)) {
            throw new Error(`PracticeLane: refresh is where the host refreshes a Tapcraft Source, its name in a {name} slot once: ${JSON.stringify(refresh)}`);
        }
        if (sourceNames === null || typeof sourceNames !== 'object' || Object.values(sourceNames).some(name => typeof name !== 'string' || name.trim() === '')) {
            throw new Error(`PracticeLane: sourceNames is what the picker calls each Tapcraft Source, by its name: ${JSON.stringify(sourceNames)}`);
        }
        this.sourceNames = sourceNames;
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
        this.providers = new Map();   // each Tapcraft Source offered, its provider by its name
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
            el('label', { class: 'ltc-label', for: 'ltc-lane-worked' }, 'Quick Start'), this.pick, this.importButton, this.refreshButton);
        // The fence: a sandbox's worked rules, read only, its data the student's to change for this tab alone.
        this.stripText = el('p', { class: 'ltc-lane-sandbox-text' });
        this.stripData = el('p', { class: 'ltc-lane-sandbox-data' });
        this.sandboxRules = el('div', { class: 'ltc-lane-sandbox-rules' });
        // What a sandbox's buttons did, said beside them: a live region kept on the page, so each answer is announced.
        this.stripSaid = el('p', { class: 'ltc-lane-sandbox-said', role: 'status' });
        this.resetButton = el('button', { class: 'ltc-btn', type: 'button', 'aria-describedby': 'ltc-lane-reset-help', onclick: () => this.resetSandbox() }, 'Reset sandbox');
        this.transferButton = el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', 'aria-describedby': 'ltc-lane-transfer-help', onclick: () => this.transfer() }, 'Transfer a copy');
        // Offered for the demo alone (openSandbox()).
        this.keepData = el('input', { type: 'checkbox', id: 'ltc-lane-keep' });
        this.keepHelp = el('div', { class: 'ltc-lane-keep', hidden: true }, el('label', {}, this.keepData, ' Keep its data too'));
        this.strip = el('section', { class: 'ltc-alert ltc-alert-info ltc-lane-sandbox', 'aria-label': 'Sandbox', hidden: true },
            this.stripText, this.stripData,
            el('div', { class: 'ltc-lane-sandbox-actions' },
                el('div', {}, this.resetButton, el('p', { class: 'ltc-help-text', id: 'ltc-lane-reset-help' }, 'Starts again from the source as it answers now: your changes to its data are gone.')),
                el('div', {}, this.transferButton, el('p', { class: 'ltc-help-text', id: 'ltc-lane-transfer-help' }, 'Puts these rules among your own, to change and keep: a copy already there is replaced, never doubled. Every value of your own stays as it is.'), this.keepHelp)),
            this.stripSaid,
            this.sandboxRules);
        const editor = el('div');
        this.runCard = run;
        // What a pick is doing and why one failed, right under the picker (tell()): kept on the page, so each line is announced.
        this.told = el('div', { class: 'ltc-lane-told', role: 'status' });
        this.empty = el('p', { class: 'ltc-alert ltc-alert-info ltc-lane-empty', role: 'status', hidden: true },
            'Nothing here yet. Export a rule from Rule Manager and import it here, start from worked rules, or open the Rule Editor below to add a new rule.');
        // Folded until the editor first says how many rules there are: open with some, folded with none (onRules).
        this.rulesCard = el('details', { class: 'ltc-lane-rule' }, el('summary', { class: 'ltc-lane-rule-title' }, 'Your practice rules (the Rule Editor)'), editor);
        this.dataButton = el('button', { class: 'ltc-btn ltc-btn-outline', type: 'button', onclick: () => this.openData(null) }, 'Your DataSource Editor');
        // Beside it while a sandbox is open: the editor of the source picked in Quick Start (showEditors()).
        this.boxDataButton = el('button', { class: 'ltc-btn ltc-btn-outline', type: 'button', hidden: true, onclick: () => this.openData(this.box) });
        this.dataHelp = el('span');
        // Where the student's own values stood in for the source's on the last run.
        this.dataSaid = el('p', { class: 'ltc-help-text', role: 'status' });
        this.root.classList.add('ltc-editor', 'ltc-lane');
        this.root.replaceChildren(
            el('header', { class: 'ltc-header ltc-lane-header' },
                el(`h${this.heading}`, { class: 'ltc-title' }, 'The Practice Lane'),
                el('p', { class: 'ltc-muted ltc-lead' }, 'Try a rule before it is real. Export one from Rule Manager and import it here as a copy, change it, and run it in both engines on data of your own. The rules here are kept apart from your real rules. ',
                    docsLink(this.docs, 'guides/practice-lane')),
                // Quick Start at the left; Reset All and Import a rule from JSON at the far right.
                el('div', { class: 'ltc-actions ltc-lane-imports' },
                    this.worked,
                    this.resetAllButton = el('button', { class: 'ltc-btn ltc-btn-danger ltc-lane-reset-all', type: 'button', onclick: () => this.confirmResetAll() }, 'Reset All'),
                    el('button', { class: 'ltc-btn ltc-btn-primary ltc-lane-import-one', type: 'button', onclick: () => this.importOne() }, 'Import a rule from JSON'))),
            this.told, this.empty, this.strip, run, this.rulesCard);
        const kept = this.keeper.read();
        this.run = new PracticeRun(run, { endpoint: this.endpoint, fetchOptions: this.fetchOptions, docs: this.docs, now: this.now, debug: this.debug, hits: this.hits,
            set: keptSet(kept.set), onSet: (set) => this.keep({ set }),
            data: () => this.runData(), actions: [el('div', { class: 'ltc-run-data' },
                el('p', { class: 'ltc-help-text ltc-run-help' }, this.dataHelp,
                    docsLink(this.docs, 'reference/data-sources', 'Data sources')),
                el('div', { class: 'ltc-run-editors' }, this.boxDataButton, this.dataButton), this.dataSaid)],
            open: kept.runOpen !== false, onFold: (open) => this.keep({ runOpen: open }) });
        this.run.render();
        this.showEditors();
        this.editor = new LogicTapcraftEditor(editor, { endpoint: this.endpoint, title: 'Rules', heading: this.heading + 1, fetchOptions: this.fetchOptions,
            onRules: (rules) => {
                this.mine = rules;
                // On load alone: open when there are rules, folded when there are none; after that, the reader's fold stands.
                if (!this.rulesFolded) {
                    this.rulesFolded = true;
                    this.rulesCard.open = rules.length > 0;
                }
                this.runCard.hidden = rules.length === 0 && this.box === null;
                this.showEmpty();
                this.offerSets();
            } });
        await this.editor.mount();
        await this.offerWorked();
    }

    /**
     * The worked rules offered: the demo's (the demo option), then each Tapcraft Source the host's GET {practice}/sources
     * names, by the full name the host gave it (sourceNames), else its provider. A host that offers none, or can't be asked, leaves the demo's alone; with neither, none.
     */
    async offerWorked() {
        const { ok, body } = await this.request('sources');
        const sources = ok && Array.isArray(body?.sources) ? body.sources.filter(s => typeof s?.source === 'string') : [];
        // With a cache to keep it in, a pick opens a sandbox beside the student's own rules and data; without, a pick is imported.
        this.sandboxOn = ok && body?.sandbox === true;
        const sets = [
            ...(this.demo === false ? [] : [el('option', { value: '' }, this.demoLabel)]),
            ...sources.map(s => el('option', { value: s.source }, String(this.sourceNames[s.source] ?? s.provider ?? s.source))),
        ];
        const options = this.sandboxOn && sets.length ? [el('option', { value: NONE, disabled: true, selected: true }, 'Pick a common data source…'), ...sets] : sets;
        this.pick.replaceChildren(...options);
        this.pick.disabled = options.length === 0;
        this.worked.hidden = options.length === 0;
        this.importButton.hidden = this.sandboxOn;
        this.providers = new Map(sources.map(s => [s.source, String(s.provider ?? s.source)]));
        if (this.sandboxOn && sets.length) {
            this.empty.textContent = 'Nothing of your own here yet. Pick one in Quick Start, above: its worked rules open here at once, with data to run them on. '
                + 'Or import a rule you exported from Rule Manager, or open the Rule Editor below to add a new one.';
        }
        if (this.sandboxOn) this.pick.addEventListener('change', () => this.pickWorked());
    }

    /** A pick, with sandboxes on: that source's sandbox, in place of the one open. The student's own rules and data stay. */
    pickWorked() {
        return this.openSandbox(this.pick.value === '' ? 'demo' : this.pick.value);
    }

    /** The picker put back on what the lane shows: the open sandbox's choice, or its prompt when none is. */
    showPicked() {
        this.pick.value = this.box ? (this.box.choice === 'demo' ? '' : this.box.choice) : NONE;
    }

    /** This tab's sandbox, as every request about it names it. */
    sandboxOf(choice) {
        return { key: sandboxKey(this.tabStorage), choice };
    }

    /**
     * Opens a sandbox, fresh: a Tapcraft Source's worked rules on a fresh read of it (the host reads it), or the demo's rules
     * on its data (workedDemo()). The rules are shown read only; Run it and the DataSource Editor work on it.
     * A source with no copy to read is refreshed first where the host said how (readSource()), unless it just was (`refreshed`).
     */
    async openSandbox(choice, again = false, refreshed = false) {
        // Each pick is a turn: an answer that comes after a later pick is left unshown, so the lane never shows
        // one choice while the picker names another.
        const turn = ++this.picking;
        const stale = () => turn !== this.picking;
        const asked = this.sandboxOf(choice);
        // A reset this pick overtakes never comes back to release the buttons it held: they are released here.
        if (this.resetting) this.busy(null);
        if (again) this.busy('Starting fresh…');
        this.resetting = again;
        const name = choice === 'demo' ? this.demoLabel : this.providers.get(choice) ?? choice;
        const working = (text) => (again ? this.busy(text) : this.tell(text, { working: true }));
        if (!again) {
            this.offerRefresh(null);
            working(choice === 'demo' ? `Opening ${name}…` : `Opening ${name}: reading its rules and what it answers now…`);
        }
        if (choice === 'demo') {
            const demo = await this.workedDemo(again ? undefined : (text) => stale() || this.tell(`${text}. ${this.stillOn()}`, { bad: true }));
            if (stale()) return { ok: false };
            if (!demo) {
                if (again) this.busy(null, 'Not reset: the demo\'s rules could not be read.');
                this.showPicked();
                return { ok: false };
            }
            Object.assign(asked, demo, { label: this.demoLabel });
        }
        const { ok, body, error: why } = await this.readSource(() => this.request('sandbox', { method: 'POST', body: JSON.stringify(asked) }), { working, stale, refreshed });
        if (stale()) return { ok: false };
        if (!ok) {
            const error = `No sandbox opened: ${why}`;
            this.offerRefresh(body, () => this.openSandbox(choice, false, true));
            if (again) this.busy(null, error);
            else this.tell(`${error} ${this.stillOn()}`, { bad: true });
            this.showPicked();
            return { ok: false };
        }
        this.offerRefresh(null);
        const ownPicked = this.box !== null && this.run.set !== null && !this.isBoxs(this.box, this.run.set);
        this.box = body;
        this.tell(null);
        this.stripText.textContent = `Sandbox: ${body.label}'s worked rules, read only. Yours for this tab (and a copy of it you make): it is gone when you close them. `
            + 'Change its data, or add your own beside it, in the two DataSource Editors and run it; Transfer a copy puts the rules among your own, to keep.';
        const sources = Object.entries(body.data ?? {}).map(([source, record]) => {
            const n = rowsFrom({ [source]: record }).length;
            return `${source} (${n} value${n === 1 ? '' : 's'})`;
        });
        this.stripData.textContent = `Its data, as it opened: ${sources.join(', ') || 'none'}. See each value in the ${body.label} DataSource Editor.`;
        this.sandboxRules.replaceChildren(rulesTable(body.rules));
        this.strip.hidden = false;
        // The demo's data is files that never change, so a student may keep it; a source's kept copy would go stale.
        this.keepHelp.hidden = choice !== 'demo';
        if (!again) this.keepData.checked = false;
        this.showEditors();
        this.showEmpty();
        this.runCard.hidden = false;
        // Run it's source is this sandbox as it opened: a run still out when the student leaves it reads what it began on.
        const box = body;
        this.run.use({
            // The student's own Tap Rules run here too, on the source's data and theirs: read from the practice store, evaluated there.
            rules: async () => (this.isBoxs(box, this.run.set) ? { status: 200, body: { rules: box.rules } } : this.request('rules')),
            evaluate: (payload) => (this.isBoxs(box, payload)
                ? this.request('sandbox_evaluate', { method: 'POST', body: JSON.stringify({ ...this.sandboxOf(box.choice), ...payload }) })
                : this.request('evaluate', { method: 'POST', body: JSON.stringify(payload) })),
        });
        this.offerSets();
        // The source's first set, unless the student was running a set of their own beside the last source, or this is a reset.
        if (!again && !ownPicked && body.rules.length) this.run.choose(setsOf(body.rules)[0]);
        const on = choice === 'demo' ? (this.ownsData() ? 'the demo\'s own data' : 'a guess for each value its rules read') : `what ${body.label} answers now`;
        this.say(`Opened a fresh sandbox: ${body.sets.join(', ')}, on ${on}.`);
        this.busy(null, again ? `Fresh: the sandbox is on ${on}; your changes to its data are gone.` : '');
        return { ok: true };
    }

    /**
     * Said right under the picker: what a pick is waiting on (`working`, with a spinner, Run it held until it is answered) or
     * why it failed (`bad`); null takes it away. The note on how to start gives way to it.
     */
    tell(text, { working = false, bad = false } = {}) {
        this.told.replaceChildren(...(text === null ? [] : [el('p', { class: `ltc-alert ${bad ? 'ltc-alert-danger' : 'ltc-alert-info'}` }, working ? spinner() : null, text)]));
        // Run it and its DataSource Editor would still be on what the lane showed before, not on what was picked.
        this.runCard.toggleAttribute('inert', working);
        this.showEmpty();
    }

    /** The note on how to start: while the student has no rule, no sandbox is open and nothing is being said in its place. */
    showEmpty() {
        this.empty.hidden = this.box !== null || this.mine.length !== 0 || this.told.hasChildNodes();
    }

    /** Where a pick that failed leaves the student. */
    stillOn() {
        return this.box ? `${this.box.label} is still open.` : 'No common data source is open; your own rules and data are as they were.';
    }

    /**
     * Asks the host for a Tapcraft Source (`ask`, a sandbox or an import). One with no copy to read, where the host said how
     * to refresh it, is refreshed and asked for once more, each step said (`working`): the student picked it, and never has
     * to know a copy was wanted. What the host answered, and `error`, why it could not be read. `stale`: a later pick was
     * made, so nothing more is asked; `refreshed`: it just was, so it is not refreshed twice.
     */
    async readSource(ask, { working, stale = () => false, refreshed = false }) {
        const first = await ask();
        const error = first.body?.error ?? 'the server could not be asked.';
        if (first.ok || refreshed || stale() || !this.canRefresh(first.body)) return { ...first, error };
        const provider = String(first.body.provider ?? first.body.source);
        working(`No copy of ${provider} is ready here: asking ${provider} for one now. This can take a moment…`);
        const { ok, body } = await this.refreshed(first.body.source);
        if (!ok) return { ...first, error: `no copy of ${provider} is ready here, and asking for one failed: ${sentence(body?.error ?? 'the server could not be asked')}` };
        if (stale()) return { ...first, error };
        const second = await ask();
        return { ...second, error: second.body?.error ?? 'the server could not be asked.' };
    }

    /** The data's editors in Run it: the student's own always, and the open sandbox's beside it, named for its source. */
    showEditors() {
        this.boxDataButton.hidden = this.box === null;
        this.boxDataButton.textContent = this.box ? `${this.box.label} DataSource Editor` : '';
        this.dataHelp.textContent = this.box
            ? `Your rules read ${this.box.label}'s data and your own together, each value named source.field (request.amount). Where both hold a value, yours is used. `
            : 'A data source is the data your rules read, each value named source.field (request.amount). Here it is yours to fill in and change, and Run it runs on it. ';
        this.dataSaid.textContent = '';
    }

    /**
     * What Run it runs on: the student's own data; in a sandbox, the source's with the student's beside it (mix()), the
     * student's value used where both hold one, and each such place said. Null when none is saved.
     */
    async runData() {
        const box = this.box;
        if (!box) {
            const saved = await this.loadData(null);
            return saved ? { data: saved.data, errors: [] } : null;
        }
        const [its, own] = await Promise.all([this.loadData(box), this.loadData(null)]);
        const { data, over } = mix([{ data: own?.data ?? {} }, { data: its?.data ?? {} }]);
        if (this.box === box) {
            const more = over.length > 5 ? ` and ${over.length - 5} more` : '';
            this.dataSaid.textContent = over.length === 0 ? ''
                : `Your value was used in place of ${box.label}'s: ${over.slice(0, 5).join(', ')}${more}. Remove yours to use ${box.label}'s.`;
        }
        return { data, errors: [] };
    }

    /** The sandbox's buttons held while a request is out, and what they did said beside them. */
    busy(working, said = working ?? '') {
        this.resetButton.disabled = this.transferButton.disabled = this.keepData.disabled = working !== null;
        if (working === null) this.resetting = false;
        this.stripSaid.replaceChildren(...(working === null ? [] : [spinner()]), said);
    }

    /** Reset sandbox: the same worked rules on a fresh read, every change to its data gone. */
    resetSandbox() {
        return this.box ? this.openSandbox(this.box.choice, true) : null;
    }

    /** Reset All, asked first: it says what goes, and that it can't be undone. */
    confirmResetAll() {
        const n = this.mine.length;
        const rules = n === 0 ? 'any rule of yours' : n === 1 ? 'your 1 practice rule, its history with it' : `all ${n} of your practice rules, their history with them`;
        modal('Reset everything of yours?', el('div', { class: 'ltc-modal-body' },
            el('p', {}, `This deletes ${rules}, and every value in your DataSource Editor. An open sandbox is closed.`),
            this.editor.dirty ? el('p', { class: 'ltc-alert ltc-alert-info' }, 'The rule open in the Rule Editor has unsaved changes: they go too.') : null,
            el('p', { class: 'ltc-help-text' }, 'Yours alone: no other student\'s rules or data change, and neither do your real rules. This cannot be undone; Export a rule first to keep it.')),
        (close) => [
            el('button', { class: 'ltc-btn ltc-btn-danger', type: 'button', onclick: async () => { close(); await this.resetAll(); } }, 'Reset All'),
            el('button', { class: 'ltc-btn', type: 'button', onclick: close }, 'Keep everything'),
        ]);
    }

    /**
     * Reset All: every rule and value of the student's deleted by the host ({practice}/reset), then the lane as a first visit
     * finds it: no sandbox (this tab's key dropped, so none it opened is reached again), nothing picked, no result shown.
     */
    async resetAll() {
        if (this.resetAllButton.disabled) return { ok: false };
        this.resetAllButton.disabled = true;
        this.picking++;   // a pick still out is overtaken: its answer is left unshown
        if (this.resetting) this.busy(null);
        this.offerRefresh(null);
        this.tell('Resetting everything of yours…', { working: true });
        const { ok, status, body } = await this.request('reset', { method: 'POST', body: '{}' });
        this.resetAllButton.disabled = false;
        if (!ok) {
            // A failure on the server may come after some of it went: the rules are read again, so what is shown is what is left.
            if (status === 500) {
                this.editor.forget();
                await this.editor.load();
            }
            if (this.box === null && this.sandboxOn) this.showPicked();
            this.tell(`Not reset: ${sentence(body?.error ?? 'the server could not be asked')} Press Reset All again to finish.`, { bad: true });
            return { ok: false };
        }
        try { this.tabStorage?.removeItem(SANDBOX_KEY); } catch { /* the sandbox is closed all the same */ }
        this.box = null;
        this.strip.hidden = true;
        this.busy(null, '');
        if (this.sandboxOn) this.showPicked();
        this.run.use(null);
        this.run.choose(null);
        this.keep({ set: null });
        this.showEditors();
        this.editor.forget();
        const loaded = await this.editor.load();
        const n = body.rules;
        this.tell(`All reset: ${n} rule${n === 1 ? '' : 's'} deleted${body.data ? ', and your data too' : ''}. `
            + (loaded.ok ? 'Start again with Quick Start, Import a rule from JSON, or + New rule below.' : `Your rules could not be read back: ${loaded.error} Reload the page.`));
        return { ok: true };
    }

    /** Whether a set is the sandbox's own: one the student holds by the same name is the sandbox's while it is open. */
    isBoxs(box, set) {
        return setsOf(box.rules).some(s => s.type === set?.type && s.area === set?.area);
    }

    /** The Tap Rules Run it offers: the open sandbox's, then the student's own, each under its heading. */
    offerSets() {
        const own = setsOf(this.mine);
        const box = this.box;
        if (!box) this.run.offer(own);
        else this.run.offer([...setsOf(box.rules), ...own.filter(set => !this.isBoxs(box, set))], (set) => (this.isBoxs(box, set) ? box.label : 'Your own rules'));
    }

    /**
     * Transfer a copy: the sandbox's rules into the student's own (the host's upsert: each rule replaces the copy already at
     * its place), the demo's data with them when asked, every value the student has kept; then their editor reads them back.
     */
    async transfer() {
        if (!this.box) return { ok: false };
        this.busy('Transferring a copy into your practice rules…');
        const data = this.box.choice === 'demo' && this.keepData.checked ? { data: true } : {};
        const { ok, body } = await this.request('sandbox_transfer', { method: 'POST', body: JSON.stringify({ ...this.sandboxOf(this.box.choice), ...data }) });
        if (!ok) {
            this.busy(null, `Not transferred: ${body?.error ?? 'the server could not be asked'}`);
            return { ok: false };
        }
        await this.editor.load();
        const n = body.rules.length;
        const sets = [...new Set(body.rules.map(r => `${r.type} · ${r.area}`))].join(', ');
        const said = `Transferred a copy: ${n} rule${n === 1 ? '' : 's'} into ${sets} (${body.replaced} replaced, ${n - body.replaced} new)`
            + (data.data ? `, and ${body.added} value${body.added === 1 ? '' : 's'} of its data into yours; every value you already had is as it was.`
                : `. They read ${this.box.label}'s values while it is picked here; your own data is as it was.`);
        this.rulesCard.open = true;
        this.busy(null, said);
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
     * now, once refreshed where the host said how (readSource()), imports nothing, and says so.
     */
    async importSource(source, refreshed = false) {
        const working = (text) => this.tell(text, { working: true });
        this.offerRefresh(null);
        working(`Importing from ${this.providers.get(source) ?? source}: reading its rules and what it answers now…`);
        const { ok, body, error } = await this.readSource(() => this.request('source', { method: 'POST', body: JSON.stringify({ source }) }), { working, refreshed });
        if (!ok) {
            this.offerRefresh(body, () => this.importSource(source, true));
            this.tell(`Not imported: ${error}`, { bad: true });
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
        const can = this.canRefresh(answer);
        this.again = can ? { source: answer.source, provider: String(answer.provider ?? answer.source), retry } : null;
        this.refreshButton.hidden = !can;
        this.refreshButton.disabled = false;
        if (can) this.refreshButton.textContent = `Refresh ${this.again.provider}`;
    }

    /** Whether a source that could not be read has a copy to refresh, and the host said where. */
    canRefresh(answer) {
        return this.refreshAt !== undefined && answer?.refreshable === true && typeof answer?.source === 'string';
    }

    /** Asks the host to refresh a source: its provider asked for a new copy. */
    refreshed(source) {
        return this.request(this.refreshAt.replace('{name}', encodeURIComponent(source)), { method: 'POST', body: '{}' }, true);
    }

    /** Refresh: the host asks the source's provider for a new copy; then what failed is tried again. */
    async refreshSource() {
        const again = this.again;
        if (!again) return { ok: false };
        this.refreshButton.disabled = true;
        this.tell(`Asking ${again.provider} for a new copy…`, { working: true });
        const { ok, body } = await this.refreshed(again.source);
        if (this.again !== again) return { ok: false };   // the student has moved on
        if (!ok) {
            this.refreshButton.disabled = false;
            this.tell(`${again.provider} was not refreshed: ${sentence(body?.error ?? 'the server could not be asked')}`, { bad: true });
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
        // A sandbox's data is its own, kept by the host for this tab; otherwise it is the student's data source.
        const { ok, status, body } = box
            ? await this.request('sandbox_data', { method: 'POST', body: JSON.stringify(this.sandboxOf(box.choice)) })
            : await this.request('data');
        if (!ok) throw new Error(body?.error ?? `answered ${status}`);
        return body?.data ? body : null;
    }

    /** Import a rule from JSON: the Import dialog, the rule read from it imported as a copy (importRules()). */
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

    /** Import the demo rules: the demo's Tap Rules read from the demo option, imported as copies with its data (importRules()). */
    async importDemo() {
        const demo = await this.workedDemo();
        if (!demo) return { ok: false, error: 'the demo\'s rules could not be read' };
        const done = await this.importRules(demo.rules, this.ownsData() ? demo.data : null);
        if (!done.ok) this.say(`Not imported: ${done.error}`);
        return done;
    }

    /** Whether the demo offered is the shipped one, which comes with its own data; a host's rules at `demo` get a guess. */
    ownsData() {
        return this.demo === DEMO_RULES;
    }

    /** The demo: its Tap Rules, read from the demo option, in their order, and its data; null, and said, when they can't be read. */
    async workedDemo(say = (text) => this.say(text)) {
        try {
            const response = await fetch(this.demo);
            const file = await response.json();
            if (!response.ok || !Array.isArray(file?.rules)) throw new Error(`answered ${response.status}`);
            const rules = [...file.rules].sort((a, b) => Number(a.sequence) - Number(b.sequence));
            const now = this.now ? this.now() : new Date();
            return { rules, data: this.ownsData() ? await demoData(now) : buildData(stubData(rules, now)).data };
        } catch (e) {
            say(`The demo's rules could not be read: ${e.message}`);
            return null;
        }
    }

    /**
     * Imports rules as copies, at once ({practice}/import): each in its _COPY set, at its end, the values they
     * read added to the user's data source (the values there kept): the data given (`own`), or a guess for each. Then the editor shows them and Run it picks
     * their set, and says what came in. {ok: true}, or {ok: false, error} when nothing was saved.
     */
    async importRules(rules, own = null) {
        const data = own ?? buildData(stubData(rules, this.now ? this.now() : new Date())).data;
        const { ok, body } = await this.request('import', { method: 'POST', body: JSON.stringify({ rules, data }) });
        if (!ok) {
            const fields = body?.errors ? Object.entries(body.errors).map(([field, message]) => `${field}: ${message}`).join(' ') : '';
            return { ok: false, error: [body?.error ?? 'the server could not be asked', fields].filter(Boolean).join(' ') };
        }
        return this.imported(body, '', own ? ': the demo\'s own' : ': a guess from each check, to change to your own');
    }

    /** What an import answered, shown: the editor reads the rules back, Run it picks their set, and the lane says what came in. */
    async imported(body, from, whose = '') {
        const saved = body.rules;
        this.tell(null);
        const loaded = await this.editor.load();
        this.rulesCard.open = true;
        this.run.choose({ type: saved[0].type, area: saved[0].area });
        this.editor.showSet(saved[0].type, saved[0].area);
        const n = saved.length;
        const added = body.added ?? 0;
        this.say(`Imported ${n === 1 ? `rule ${saved[0].id}` : `${n} rules`} into ${saved[0].type} · ${saved[0].area}${from}. `
            + `${added} value${added === 1 ? '' : 's'} added to your Practice Lane DataSource${added ? whose : ''}.`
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
     * What it opened on, the student's own (null) or a sandbox, is what it saves to, whatever the lane shows by then; an
     * answer that comes once the lane has moved on is left unshown.
     */
    async openData(box = this.box) {
        const at = this.box;
        const moved = () => this.box?.choice !== at?.choice;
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
            of: box ? box.label : null,
            docs: this.docs,
            save: (data) => (box
                ? this.request('sandbox_data', { method: 'POST', body: JSON.stringify({ ...this.sandboxOf(box.choice), data }) })
                : this.request('data', { method: 'POST', body: JSON.stringify({ data }) })),
            onSaved: () => {},
        });
    }
}
