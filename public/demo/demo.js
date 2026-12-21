// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * LogicTapcraft demo: a time-off request guarded by rules, running in the real JS engine.
 *
 *   import { mountDemo } from '/logictapcraft/demo/demo.js';
 *   mountDemo(document.getElementById('logictapcraft-demo'));          // base defaults to '/logictapcraft/'
 *   mountDemo(root, { config });                                     // the host's LogicTapcraft config
 *   mountDemo(root, { config, hits: (run) => send(run) });           // each run recorded by the host (config hits: true)
 *
 * The form is a page module (modules/<name>/, the one demo.json names): it owns its markup, its source
 * chain and when it evaluates. This page is its host: it creates the engine through its host adapter
 * (createLogicTapcraft), serves the Tap Rules (the module's rules.json, from memory, instead of a database), answers the
 * engine's data-source requests through its transport (the files in data/, instead of a backend), and
 * shows what each run did. Nothing here changes a rule or the data: they are the files beside this one.
 * Every element is built from text; nothing from a rule or data file is parsed as markup.
 */

/** Two sequences at the same place, compared in thousandths (1.2 is 1.20), never as floats. */
const samePlace = (a, b) => Math.round(Number(a) * 1000) === Math.round(Number(b) * 1000);

const OUTCOME = { RESTRICT: 'red', WARN: 'amber', LOG: 'grey' };

/** Each operator in plain words, and the kind of criteria it takes. */
const OPERATORS = {
    exists: { words: 'is filled in', criteria: 'none' },
    is_empty: { words: 'is left empty', criteria: 'none' },
    is_true: { words: 'is yes', criteria: 'none' },
    is_false: { words: 'is no', criteria: 'none' },
    'num_>': { words: 'is more than', criteria: 'number' },
    'num_>=': { words: 'is at least', criteria: 'number' },
    'num_<': { words: 'is less than', criteria: 'number' },
    'num_<=': { words: 'is at most', criteria: 'number' },
    'num_=': { words: 'equals', criteria: 'number' },
    'num_!=': { words: "isn't", criteria: 'number' },
    'str_=': { words: 'is exactly', criteria: 'text' },
    'str_!=': { words: "isn't exactly", criteria: 'text' },
    regex: { words: 'matches the pattern', criteria: 'text' },
    in_set: { words: 'is one of', criteria: 'list' },
    not_in_set: { words: 'is not one of', criteria: 'list' },
    between: { words: 'is between', criteria: 'range', joiner: ' and ' },
    outside: { words: 'is outside', criteria: 'range', joiner: ' to ' },
    'days_from_today_>=': { words: 'is at least this many days from today:', criteria: 'number' },
    'days_from_today_<=': { words: 'is at most this many days from today:', criteria: 'number' },
    'day_of_month_<=': { words: 'falls on or before this day of the month:', criteria: 'number' },
};

/** The log levels "Under the hood" shows, every one the engine writes; the host's config says which print. */
const RECORDED = [1, 2, 3, 4, 5];

const ruleKey = (r) => `${r.type}|${r.area}|${r.sequence}`;

function el(tag, props = {}, ...children) {
    const node = document.createElement(tag);
    for (const [k, v] of Object.entries(props)) {
        if (v === undefined || v === null || v === false) continue;
        if (k === 'class') node.className = v;
        else if (k === 'text') node.textContent = v;
        else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
        else if (k in node && typeof v !== 'string') node[k] = v;
        else node.setAttribute(k, v === true ? '' : v);
    }
    for (const c of children.flat()) {
        if (c === null || c === undefined || c === false) continue;
        node.append(c instanceof Node ? c : document.createTextNode(String(c)));
    }
    return node;
}

/** replaceChildren, skipping empty slots (null, undefined, false), which the DOM would print as text. */
function fill(node, ...children) {
    node.replaceChildren(...children.flat().filter(c => c !== null && c !== undefined && c !== false));
}

/** What each light means, in the legend's words: said to a screen reader where a light stands alone. */
const MEANS = { red: 'stops the submit', amber: 'warns', green: 'satisfied', grey: "doesn't apply" };

/** 'auto' when the reader's system asks for less motion, else 'smooth': for scrollIntoView(). */
const scrolling = () => (typeof globalThis.matchMedia === 'function' && globalThis.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');

/** A data path with a line break allowed after each dot (employee.<wbr>office), so a narrow column wraps it there, not mid-word. */
const dotted = (path) => String(path).split('.').flatMap((part, i, all) => (i < all.length - 1 ? [`${part}.`, el('wbr')] : [part]));

/** A coloured light; told, it also says what it means to a screen reader (the colour alone says nothing to one). */
const dot = (color, told = false) => (told
    ? el('span', {}, el('b', { class: `ltcd-dot ltcd-dot-${color}`, 'aria-hidden': 'true' }), el('span', { class: 'ltcd-visually-hidden', text: `${MEANS[color] ?? color}: ` }))
    : el('b', { class: `ltcd-dot ltcd-dot-${color}`, 'aria-hidden': 'true' }));

/**
 * What the demo's stand-in backend answers for a data file. A schedule of recurring holidays
 * ({on: "MM-DD"}) is answered as actual dates from today through the next twelve months, as a real
 * holiday endpoint would. No date is ever written into the demo's files, so it never goes stale.
 * A recurring day that doesn't exist in a year (02-29) is skipped that year.
 *
 * @param {object} data   a data file's contents
 * @param {Date}   today  "now" (for tests)
 * @returns {object} the file as given, or with `recurring` replaced by `dates` (sorted) and `names`
 */
export function resolveSchedule(data, today = new Date()) {
    if (!Array.isArray(data.recurring)) return data;
    const start = Date.UTC(today.getUTCFullYear(), today.getUTCMonth(), today.getUTCDate());
    const end = Date.UTC(today.getUTCFullYear() + 1, today.getUTCMonth(), today.getUTCDate());
    const names = {};
    for (const { on, name } of data.recurring) {
        const [mm, dd] = on.split('-').map(Number);
        for (const year of [today.getUTCFullYear(), today.getUTCFullYear() + 1]) {
            const t = Date.UTC(year, mm - 1, dd);
            if (new Date(t).getUTCDate() !== dd) continue; // 02-29 outside a leap year
            if (t >= start && t < end) names[new Date(t).toISOString().slice(0, 10)] = name;
        }
    }
    const { recurring, ...rest } = data;
    return { ...rest, dates: Object.keys(names).sort(), names };
}

/** The demo's Tapcraft config when the host gives none: it evaluates on every keystroke, so errors only. */
const DEMO_CONFIG = Object.freeze({ logLevels: [1, 2] });

/**
 * @param {HTMLElement} root
 * @param {object} [options]
 * @param {string} [options.base]    where the package's public/ is served
 * @param {object} [options.config]  the host's LogicTapcraft config
 * @param {function(object): (Promise|void)} [options.hits]  records one run ({type, area, result, elapsed_us,
 *        rule_elapsed_us}) when the config's hits is on: the demo's rules are files, so whether and where a run is
 *        kept is the host's. Left out, the demo records nothing, whatever the config's hits says
 */
export async function mountDemo(root, { base = '/logictapcraft/', config = DEMO_CONFIG, hits = null } = {}) {
    const demo = new LogicTapcraftDemo(root, base.replace(/\/?$/, '/'), config, hits);
    await demo.start();
    return demo;
}

class LogicTapcraftDemo {
    constructor(root, base, logicTapcraftConfig, hits = null) {
        this.root = root;
        this.base = base;
        this.logicTapcraftConfig = logicTapcraftConfig;
        this.hits = typeof hits === 'function' ? hits : null;
        this.open = new Set();      // rule keys whose detail is expanded
        this.last = null;           // the module's last run: { result, request, page, keys, sources, submitted }
        this.lines = [];            // what the engine logged since the last run
        this.flow = {};             // step key => { node }
        this.lastUsing = null;
    }

    /* ------------------------------------------------------------ start-up and the files */

    async start() {
        this.root.classList.add('ltcd');
        fill(this.root, el('p', { class: 'ltcd-muted', text: 'Loading the demo…' }));
        try {
            this.text = await this.file('demo.json');
            const module = await import(`${this.base}modules/${encodeURIComponent(this.text.module)}/module.js`);
            this.rules = await module.rules();
            this.def = await module.definition();
            await this.loadEngine();
            this.render();
            this.tor = await module.mount(this.formSlot, {
                logicTapcraft: this.logicTapcraft,
                log: this.logger,
                onResult: (run) => this.onRun(run),
            });
        } catch (e) {
            fill(this.root, el('p', { class: 'ltcd-box ltcd-box-red', text: `The demo could not start: ${e.message}` }));
        }
    }

    async file(name) {
        const res = await fetch(`${this.base}demo/${name}`, { cache: 'no-store' });
        if (!res.ok) throw new Error(`${name}: HTTP ${res.status}`);
        return res.json();
    }

    async loadEngine() {
        const { createLogicTapcraft, createDevLogger, createFileRuleSource } = await import(`${this.base}js/logictapcraft.js`);
        const { LEVELS, serializeArg } = await import(`${this.base}js/DevLogger.js`);

        // "Under the hood" shows every line of each run, DEBUG too; the host's logLevels say which print.
        const number = (l) => typeof l === 'number' ? l : Number(Object.keys(LEVELS).find(n => LEVELS[n] === String(l).toUpperCase()));
        // The host's hits is kept only when it gives the demo a way to record (mountDemo's hits).
        const { logLevels = [], hits: recording, ...rest } = this.logicTapcraftConfig ?? {};
        if (this.hits && recording !== undefined) rest.hits = recording;
        const printed = new Set(logLevels.map(number));
        const sink = {};
        for (const method of ['log', 'warn', 'error']) {
            sink[method] = (prefix, ...args) => {
                const name = /^\[\S+ ([A-Z]+)\]$/.exec(prefix)?.[1] ?? 'INFO';
                this.lines.push({ level: name, args: args.map(a => serializeArg(a)) });
                const n = Object.keys(LEVELS).find(k => LEVELS[k] === name);
                if (printed.has(Number(n))) console[method](prefix, ...args);
            };
        }
        // A level that isn't one is passed on as given, so the engine refuses it by name.
        const levels = [...new Set([...RECORDED, ...logLevels.map(l => Number.isNaN(number(l)) ? l : number(l))])];
        this.logger = createDevLogger({ sink, levels });

        this.logicTapcraft = createLogicTapcraft({
            // Debug on, so "Under the hood" has each rule's line, unless the host's config turns it off: the demo's data
            // is its own files, and showing what the engine did is what the page is for.
            config: { ...rest, debug: rest.debug ?? true, logLevels: levels },
            logger: this.logger,
            // The host serves the Tap Rules; here, the package's file store over the module's rules.json, as
            // read when the demo opened and as edited on the page since (the engine orders the set and
            // skips a switched-off rule).
            rules: createFileRuleSource(() => ({ rules: this.rules })),

            // The host's backend answers data-source requests; here, the data files beside the demo: one
            // file per source, <name>.json, holding its records by key, answered with the one the key names.
            transport: (payloadJson, onSuccess, onError) => {
                const p = JSON.parse(payloadJson);
                const safe = (s) => String(s).replace(/[^a-z0-9_-]/gi, '');
                if (p.action === 'record_hits' && this.hits) {
                    const { action, ...run } = p;
                    Promise.resolve().then(() => this.hits(run)).then(onSuccess, onError);
                    return;
                }
                if (p.action !== 'fetch_requested_data_source') {
                    onError(new Error(`The demo has no backend for "${p.action}".`));
                    return;
                }
                const file = `${safe(p.dataset_name)}.json`;
                const key = String(p.foreign_key);
                this.file(`data/${file}`).then((records) => {
                    const record = records !== null && typeof records === 'object' && !Array.isArray(records) && Object.hasOwn(records, key)
                        ? records[key] : undefined;
                    if (record === null || typeof record !== 'object') {
                        onSuccess({ success: false, data: null, error: `${file} has no record ${JSON.stringify(key)}.`, error_code: 'no_record' });
                        return;
                    }
                    onSuccess({ success: true, data: resolveSchedule(record) });
                }, err => onError(err));
            },

            // The rules' reactions show and hide parts of this form.
            document: this.root.ownerDocument,
        });
    }

    get loaders() {
        return this.def.sources.filter(s => s.kind === 'loader');
    }

    get tap() {
        return this.def.tap;
    }

    /** The set's rules, in sequence order. */
    get setRules() {
        const { type, area } = this.tap;
        return this.rules.filter(r => r.type === type && r.area === area).sort((a, b) => a.sequence - b.sequence);
    }

    /* ------------------------------------------------------------ layout */

    render() {
        fill(this.root,
            el('header', { class: 'ltcd-intro' },
                el('h1', { text: 'See Logic Tapcraft work' }),
                el('p', { class: 'ltcd-lead' },
                    'An ordinary time-off form. Its rules aren\'t in its code: they\'re data that Tapcraft loads at set moments, ',
                    'and the values they compare come from three outside sources the form doesn\'t have: the HR system, the Policies and the Holiday schedule.')),
            this.renderFlow(),
            el('div', { class: 'ltcd-top' },
                this.formSlot = el('section', { class: 'ltcd-card ltcd-form-slot', 'aria-label': 'The form' }),
                el('div', { class: 'ltcd-column' },
                    this.saysPanel = el('section', { class: 'ltcd-card ltcd-says', 'aria-label': 'What Tapcraft says' }),
                    this.ranPanel = el('section', { class: 'ltcd-card ltcd-ran', 'aria-label': 'The rules it ran' }))),
            // The rules, the engine's log and what was processed, folded away: the form and its verdict come first.
            this.behind = el('details', { class: 'ltcd-behind' },
                el('summary', {}, el('span', { class: 'ltcd-behind-title', text: 'Behind the scenes' }),
                    el('span', { class: 'ltcd-behind-note', text: "The rules behind this form, the engine's log, and what was processed" })),
                el('div', { class: 'ltcd-bottom' },
                    el('div', { class: 'ltcd-column' },
                        this.rulesPanel = el('section', { class: 'ltcd-card ltcd-rules', 'aria-label': 'The rules behind this form' }),
                        this.hoodPanel = el('section', { class: 'ltcd-card ltcd-hood', 'aria-label': 'Under the hood: the engine\'s log' })),
                    this.processedPanel = el('section', { class: 'ltcd-card ltcd-processed', 'aria-label': 'What was processed' }))),
            el('p', { class: 'ltcd-footnote', text: 'The rules and the data are files beside this page; nothing here changes them.' }),
            // The verdict alone is said to a screen reader, and only when it changes: the panel is drawn again on every
            // keystroke's run, and reading all of it each time would drown the form.
            this.verdictSaid = el('p', { class: 'ltcd-visually-hidden', role: 'status' }));
        this.lastVerdict = null;
    }

    /** The three moments: the form opens (its data loads), the form's rules run, Submit. */
    renderFlow() {
        const s = this.text.steps;
        const { type, area } = this.tap;
        const active = this.setRules.filter(r => r.active).length;
        const step = (key, def, meta) => {
            const node = el('li', { class: 'ltcd-step' },
                el('span', { class: 'ltcd-step-n', text: String(def.step) }),
                el('div', {},
                    el('strong', { text: def.heading }),
                    el('p', { class: 'ltcd-step-does', text: def.does }),
                    el('p', { class: 'ltcd-step-meta' }, ...meta)));
            this.flow[key] = { node };
            return node;
        };
        return el('ol', { class: 'ltcd-flow', 'aria-label': 'When the rules run' },
            step('load', s.load, this.loaders.flatMap((l, i) => [i ? ' → ' : '', this.pill(l)])),
            step('set', s.tap, [el('code', { text: `${type} · ${area}` }), ' ', `${active} active rule${active === 1 ? '' : 's'}`]),
            step('submit', s.submit, [el('code', { text: `${type} · ${area}` }), ' again']));
    }

    /** Lights a step for a moment as it runs. */
    pulse(key) {
        const f = this.flow[key];
        if (!f?.node) return;
        f.node.classList.remove('is-running');
        void f.node.offsetWidth;
        f.node.classList.add('is-running');
    }

    /** One run of the module: the panels follow it. */
    onRun(run) {
        this.last = run;
        this.lastLines = this.lines;
        this.lines = [];
        const using = JSON.stringify(run.keys);
        if (using !== this.lastUsing) {
            this.lastUsing = using;
            this.pulse('load');
        }
        this.pulse(run.submitted ? 'submit' : 'set');
        this.renderSays();
        this.renderHood();
        this.renderRules();
        this.renderProcessed();
    }

    evaluationFor(rule) {
        return (this.last?.result?.evaluations || []).find(e => e.sequence === rule.sequence && e.area === rule.area) || null;
    }

    /** Every failed RESTRICT (parent or sub-rule), in sequence order: all of them, not just the first. */
    restrictions(result) {
        const out = [];
        for (const e of result?.evaluations || []) {
            if (e.passed === false && e.on_fail === 'RESTRICT') out.push({ text: e.fail, sequence: e.sequence });
            if (e.passed === true) {
                for (const s of e.sub_rule || []) if (s.passed === false && s.on_fail === 'RESTRICT') out.push({ text: s.fail, sequence: e.sequence, sub: s.sequence });
            }
        }
        return out;
    }

    /** One line per rule that dropped out, or the one message when nothing could be checked. */
    errorLines(result) {
        const error = result?.engine_error;
        if (!error) return [];
        if (error.dropped.length === 0) return [error.message];
        return error.dropped.map(d => `${Number.isInteger(d.rule.sequence) || d.rule.sequence === null ? 'Rule' : 'Sub-rule'} ${d.rule.sequence ?? '?'}: ${d.message}`);
    }

    /* ------------------------------------------------------------ What Tapcraft says */

    renderSays() {
        const r = this.last?.result;
        const submitted = this.last?.submitted;
        const restricts = this.restrictions(r);
        // A sub-rule is named by its own sequence (1.2); its rule's is the whole part.
        const warnings = (r?.warnings || []).map(w => ({ text: w.message, sequence: Math.trunc(w.sequence), sub: w.level === 'sub_rule' ? w.sequence : undefined }));
        const errors = this.errorLines(r);
        const n = warnings.length;
        const withWarnings = n ? `, with ${n} warning${n > 1 ? 's' : ''}` : '';

        // A rule that couldn't run decides nothing, so a pass with one is not a clean pass: it says so.
        const unchecked = errors.length ? ', but not every rule could be checked' : '';

        // One verdict line: a preview while typing, the actual answer once Submit is pressed.
        const [tone, verdict] = restricts.length
            ? ['red', submitted ? 'stopped.' : 'it would be stopped.']
            : [n || errors.length ? 'amber' : 'green', submitted ? `submitted${withWarnings}${unchecked}.` : `it would go through${withWarnings}${unchecked}.`];
        const lead = submitted ? 'You pressed Submit:' : 'If you pressed Submit now:';

        const said = `${lead} ${verdict}`;
        if (said !== this.lastVerdict) {
            this.lastVerdict = said;
            this.verdictSaid.textContent = said;
        }
        fill(this.saysPanel,
            el('h2', { text: 'What Tapcraft says' }),
            el('p', { class: `ltcd-verdict ltcd-verdict-${tone}` }, dot(tone), el('span', { text: lead }), ' ', el('strong', { text: verdict })),
            restricts.length ? el('div', { class: 'ltcd-box ltcd-box-red' }, el('strong', { text: 'What stops it' }), this.messages(restricts)) : null,
            errors.length ? el('div', { class: 'ltcd-box ltcd-box-amber ltcd-unchecked' },
                el('strong', { text: "Not checked: these couldn't run, so they stop nothing (the rest still apply)" }),
                el('ul', {}, ...errors.map(t => el('li', { text: t })))) : null,
            n ? el('div', { class: 'ltcd-box ltcd-box-amber' }, el('strong', { text: 'Warnings' }), this.messages(warnings)) : null);
    }

    /** Each message, with the comparison that produced it, and a click that opens its rule. */
    messages(items) {
        return el('ul', { class: 'ltcd-msgs' }, ...items.map(m => {
            const rule = this.setRules.find(x => x.sequence === m.sequence);
            if (!rule) return el('li', { text: m.text });
            const sub = m.sub !== undefined ? rule.sub_rule?.find(s => samePlace(s.sequence, m.sub)) : null;
            const [paths, op, crit, label] = sub
                ? [sub.depends, sub.operator_name, sub.criteria, `Checked (sub-rule ${m.sub}):`]
                : [rule.target, rule.operator_name, rule.criteria, 'Checked:'];
            return el('li', {},
                el('button', { type: 'button', class: 'ltcd-msg', onclick: () => this.showRule(ruleKey(rule)), title: 'Open this rule' },
                    el('span', { class: 'ltcd-msg-text', text: m.text }),
                    el('span', { class: 'ltcd-why' }, el('span', { class: 'ltcd-why-k', text: label }),
                        this.sentence(paths, op, crit), el('span', { class: 'ltcd-why-k', text: '→ not met' })),
                    el('span', { class: 'ltcd-msg-open' }, 'Open rule', el('span', { 'aria-hidden': 'true', text: ' ›' }))));
        }));
    }

    /** Opens Behind the scenes and a rule in "The rules behind this form", scrolls to it, puts the focus on it and highlights it for a moment. */
    showRule(key) {
        this.behind.open = true;    // the rule is behind the scenes: they open with it
        this.open.add(key);
        this.renderRules();
        const row = [...this.rulesPanel.querySelectorAll('.ltcd-rule')].find(li => li.dataset.key === key);
        if (!row) return;
        if (typeof row.scrollIntoView === 'function') row.scrollIntoView({ behavior: scrolling(), block: 'center' });
        // The focus goes with the eye: to the rule's own button, where a keyboard or a screen reader reads on.
        row.querySelector('.ltcd-rule-head')?.focus();
        row.classList.remove('is-flash');
        void row.offsetWidth;
        row.classList.add('is-flash');
    }

    /* ------------------------------------------------------------ The rules behind this form */

    renderRules() {
        const { type, area } = this.tap;
        const step = this.text.steps.tap;
        fill(this.rulesPanel,
            el('h2', { text: 'The rules behind this form' }),
            el('p', { class: 'ltcd-muted', text: 'Open a rule to see what it checks and where each value comes from.' }),
            el('div', { class: 'ltcd-rule-group' },
                el('h3', {}, el('span', { class: 'ltcd-step-n ltcd-step-n-small', text: String(step.step) }),
                    step.heading, ' ', el('code', { text: `${type} · ${area}` })),
                // The key to each rule's light, above the lights it explains.
                el('p', { class: 'ltcd-legend' },
                    el('span', {}, dot('red'), 'stops the submit'), el('span', {}, dot('amber'), 'warns'),
                    el('span', {}, dot('green'), 'satisfied'), el('span', {}, dot('grey'), "doesn't apply")),
                el('ol', { class: 'ltcd-rule-list' }, ...this.setRules.map(r => this.renderRule(r)))));
    }

    light(rule, e) {
        if (!rule.active || !e) return 'grey';
        if (e.passed === false) return OUTCOME[rule.on_fail] || 'grey';
        const sub = (e.sub_rule || []).find(s => s.passed === false);
        if (sub) return OUTCOME[sub.on_fail] || 'grey';
        return 'green';
    }

    renderRule(rule) {
        const key = ruleKey(rule);
        const e = this.evaluationFor(rule);
        const isOpen = this.open.has(key);
        const head = el('button', {
            type: 'button', class: 'ltcd-rule-head', 'aria-expanded': String(isOpen),
            onclick: () => {
                isOpen ? this.open.delete(key) : this.open.add(key);
                this.renderRules();
                // The list is drawn again: the focus stays on this rule's button, not lost to the page.
                [...this.rulesPanel.querySelectorAll('.ltcd-rule')].find(n => n.dataset.key === key)?.querySelector('.ltcd-rule-head')?.focus();
            },
        },
            dot(this.light(rule, e), true),
            el('span', { class: 'ltcd-rule-title', text: rule.description || `${rule.area} ${rule.sequence}` }),
            // Only the outside sources: every rule reads the form, so a Form badge would say nothing.
            el('span', { class: 'ltcd-rule-srcs' }, ...this.sourcesOf(rule).filter(src => src.kind !== 'form').map(src => this.pill(src, true))),
            !rule.active ? el('span', { class: 'ltcd-tag', text: 'off' }) : null,
            el('span', { class: 'ltcd-chevron', 'aria-hidden': 'true', text: isOpen ? '▾' : '▸' }));
        return el('li', { class: `ltcd-rule${isOpen ? ' is-open' : ''}`, 'data-key': key }, head, isOpen ? this.renderDetail(rule, e) : null);
    }

    /* ---------- colour per source: what gets measured against what */

    /** A small badge in its source's colour, with the source's name (colour is never the only cue). */
    pill(src, short = false) {
        return el('span', { class: 'ltcd-pill', style: `--c:${src.color}`, text: short ? src.short : src.label });
    }

    /** The sources a rule reads, in the order they're listed: its target, its criteria, its sub-rules. */
    sourcesOf(rule) {
        const paths = [...(rule.target || [])];
        const crit = (c) => { if (Array.isArray(c)) paths.push(...c.map(x => this.refPath(x)).filter(Boolean)); };
        crit(rule.criteria);
        for (const sub of rule.sub_rule || []) { paths.push(...(sub.depends || [])); crit(sub.criteria); }
        const names = new Set(paths.map(p => this.sourceOf(p)?.name).filter(Boolean));
        return this.def.sources.filter(s => names.has(s.name));
    }

    /* ---------- reading a rule in plain words */

    label(path) {
        return [this.def.user, ...this.def.fields, ...this.def.data_fields].find(f => f?.path === path)?.label || path;
    }

    sourceOf(path) {
        const name = String(path).split('.')[0];
        return this.def.sources.find(s => s.name === name) || null;
    }

    valueAt(path) {
        const [name, ...rest] = String(path).split('.');
        const run = this.last;
        let v = !run ? undefined : name === 'request' ? run.request : name === 'page' ? run.page : run.sources[name];
        for (const p of rest) v = v && typeof v === 'object' ? v[p] : undefined;
        return v;
    }

    show(v) {
        if (v === undefined || v === null || v === '') return '(blank)';
        if (Array.isArray(v)) return v.length > 4 ? `${v.slice(0, 3).join(', ')} … (${v.length})` : v.join(', ');
        return String(v);
    }

    /** A value chip: the path names the value, the colour says which source it lives in. */
    chip(path) {
        const src = this.sourceOf(path);
        return el('span', { class: `ltcd-chip${src ? '' : ' ltcd-chip-rule'}`, style: src ? `--c:${src.color}` : null, title: src?.label },
            el('code', { class: 'ltcd-path', text: path }), el('span', { class: 'ltcd-val', text: ` = ${this.show(this.valueAt(path))}` }));
    }

    /** The path a criteria entry reads, "{{ source.field }}", or null for a value written in the rule. */
    refPath(c) {
        const m = typeof c === 'string' ? /^\{\{\s*([^{}]*?)\s*\}\}$/.exec(c) : null;
        return m ? m[1] : null;
    }

    literalChip(text) {
        return el('span', { class: 'ltcd-chip ltcd-chip-rule', title: 'Written in the rule' }, el('code', { class: 'ltcd-path', text }));
    }

    criteriaChips(operator, criteria) {
        const kind = OPERATORS[operator]?.criteria;
        if (kind === 'none') return [];
        const isPath = (c) => this.refPath(c) !== null && this.sourceOf(this.refPath(c));
        if (Array.isArray(criteria)) {
            if (kind === 'range') return [this.literalChip(criteria.join(OPERATORS[operator].joiner))];
            const paths = criteria.filter(isPath).map(c => this.refPath(c));
            const literals = criteria.filter(c => !isPath(c));
            return [...paths.map(p => this.chip(p)), literals.length ? this.literalChip(literals.join(', ')) : null];
        }
        return [this.literalChip(this.show(criteria))];
    }

    sentence(paths, operator, criteria) {
        return el('span', { class: 'ltcd-sentence' },
            ...paths.map(p => this.chip(p)),
            el('code', { class: 'ltcd-op', text: operator, title: OPERATORS[operator]?.words }),
            ...this.criteriaChips(operator, criteria));
    }

    renderDetail(rule, e) {
        const code = (t) => el('code', { class: 'ltcd-path', text: t });
        const crit = (op, c) => OPERATORS[op]?.criteria === 'none' || c === null || c === undefined
            ? code('NULL') : el('span', { class: 'ltcd-sentence' }, ...this.criteriaChips(op, c));
        const outcome = (onFail) => el('span', {}, dot(OUTCOME[onFail] || 'grey'), code(onFail));
        const message = (node) => node.on_fail === 'WARN' ? ['warn', node.warn] : ['fail', node.fail];
        const rows = [
            ['target', el('span', { class: 'ltcd-sentence' }, ...rule.target.map(p => this.chip(p)))],
            ['operator_name', code(rule.operator_name)],
            ['criteria', crit(rule.operator_name, rule.criteria)],
            ['on_fail', outcome(rule.on_fail)],
        ];
        if (rule.on_fail !== 'LOG') {
            const [k, text] = message(rule);
            rows.push([k, el('q', { text })]);
        }
        const subEvals = e?.sub_rule || [];
        [...(rule.sub_rule || [])].sort((a, b) => a.sequence - b.sequence).forEach((sub) => {
            const se = subEvals.find(x => samePlace(x.sequence, sub.sequence));
            const [k, text] = message(sub);
            const subRows = [
                ['depends', el('span', { class: 'ltcd-sentence' }, ...sub.depends.map(p => this.chip(p)))],
                ['operator_name', code(sub.operator_name)],
                ['criteria', crit(sub.operator_name, sub.criteria)],
                ['on_fail', outcome(sub.on_fail)],
                [k, el('q', { text })],
                ['result now', el('span', { text: !Number(sub.active) ? 'switched off: never runs' : !e?.passed ? 'not checked (the rule did not pass)' : se ? (se.passed ? 'passes' : 'fails') : 'not evaluated' })],
            ];
            rows.push([`sub-rule ${sub.sequence}`, el('dl', { class: 'ltcd-detail ltcd-detail-sub' }, ...subRows.flatMap(([a, b]) => [el('dt', { text: a }), el('dd', {}, b)]))]);
        });
        for (const rx of rule.reaction || []) {
            rows.push(['reaction', el('span', { class: 'ltcd-sentence' },
                code(rx.action), code((rx.ids || []).join(', ')), code(rx.on_condition))]);
        }
        rows.push(['result now', el('span', { text: !rule.active ? 'active is 0: not evaluated.' : e ? (e.passed ? 'passes' : 'fails') : 'not evaluated' })]);

        return el('div', { class: 'ltcd-rule-body' },
            el('dl', { class: 'ltcd-detail' }, ...rows.flatMap(([k, v]) => [el('dt', { text: k }), el('dd', {}, v)])),
            el('div', { class: 'ltcd-actions' },
                el('code', { class: 'ltcd-key', text: `${rule.type} · ${rule.area} · ${rule.sequence}` })));
    }

    /* ------------------------------------------------------------ What was processed */

    /**
     * The last run as the engine saw it: each source it read (and the key it was loaded by), the values
     * the rules can name, the rules run and what they did, and the log lines the run wrote.
     */
    renderProcessed() {
        const run = this.last;
        const r = run.result;
        const { type, area } = this.tap;

        const sourceRow = (src) => {
            let from;
            let status;
            if (src.kind === 'form') { from = 'what was typed'; status = 'read'; }
            else if (src.kind === 'page') { from = 'the app'; status = 'read'; }
            else {
                from = el('span', {}, 'by ', el('code', {}, dotted(src.key)), ' = ', el('code', { text: run.keys[src.name] || '(blank)' }));
                status = run.sources[src.name] === null ? "couldn't be loaded" : 'loaded';
            }
            return el('tr', {}, el('th', {}, this.pill(src)), el('td', {}, from),
                el('td', { class: status === "couldn't be loaded" ? 'ltcd-red' : null, text: status }));
        };

        const values = this.def.data_fields.map(f =>
            el('tr', {}, el('th', {}, el('code', { class: 'ltcd-path', text: f.path }), el('span', { class: 'ltcd-th-note', text: f.label })),
                el('td', { class: 'ltcd-val', style: `--c:${this.sourceOf(f.path)?.color}`, text: this.show(this.valueAt(f.path)) })));

        fill(this.processedPanel,
            el('h2', { text: 'What was processed' }),
            el('p', { class: 'ltcd-muted ltcd-small', text: run.submitted ? 'The run Submit asked for.' : 'The last run, on the form\'s latest change.' }),
            el('h3', { text: 'The sources it read' }),
            el('table', { class: 'ltcd-table' }, ...this.def.sources.map(sourceRow)),
            el('h3', { text: 'The values the rules can name' }),
            el('table', { class: 'ltcd-table' }, ...values));
        this.renderRan();
    }

    /* ------------------------------------------------------------ The rules it ran */

    /** The last run in counts and words, under the verdict: what ran, what it did, the warnings and the verdict. */
    renderRan() {
        const r = this.last.result;
        const { type, area } = this.tap;
        const evaluations = r.evaluations || [];
        const active = this.setRules.filter(x => x.active).length;
        const dropped = r.engine_error?.dropped?.length ?? 0;
        const passed = evaluations.filter(e => e.passed).length;
        // What the failures did: a LOG rule that fails only records a condition that didn't apply, never a block.
        const failedBy = (list) => {
            const failed = list.filter(e => !e.passed);
            const parts = [['RESTRICT', 'blocked'], ['WARN', 'warned'], ['LOG', 'only logged']]
                .map(([onFail, did]) => [failed.filter(e => e.on_fail === onFail).length, did])
                .filter(([n]) => n > 0).map(([n, did]) => `${n} ${did}`);
            return parts.length ? ` (${parts.join(', ')})` : '';
        };
        const reactions = r.reactions || [];

        const warnings = r.warnings || [];

        fill(this.ranPanel,
            el('h2', { text: 'The rules it ran' }),
            el('ul', { class: 'ltcd-facts' },
                el('li', {}, el('code', { text: `${type} · ${area}` }), `: ${active} active rule${active === 1 ? '' : 's'}`),
                el('li', { text: `${evaluations.length} evaluated: ${passed} passed, ${evaluations.length - passed} failed${failedBy(evaluations)}` }),
                dropped ? el('li', { class: 'ltcd-red', text: `${dropped} dropped out (see What Tapcraft says)` }) : null,
                el('li', { text: reactions.length
                    ? `Reactions: ${reactions.map(x => `${this.reactionWords(x)} (rule ${x.sequence})`).join('; ')}`
                    : 'Reactions: none' }),
                el('li', { text: warnings.length
                    ? `Warnings: ${warnings.map(w => `rule ${w.sequence}: ${w.message}`).join('; ')}`
                    : 'Warnings: none' }),
                el('li', {}, 'Verdict: ', el('code', { text: `success ${r.success}` }), ' ', r.conclusion_notice ?? '')));
    }

    /**
     * A reaction in plain words: what it did, to the elements by the names the module gives them (its screen_elements,
     * "the Relationship field"), an element the module doesn't name by its id. A script or a call says so.
     */
    reactionWords(x) {
        const names = (x.ids || []).map(id => this.def.screen_elements?.[id] ?? id).join(', ');
        const did = { hide: 'hid', readonly: 'made read-only', remove: 'removed' }[x.action];
        if (did) return `${did} ${names}`;
        if (x.action === 'call') return `called ${names}`;
        if (x.action === 'script') return 'ran a script';
        return `${x.action} ${names}`;
    }

    /* ------------------------------------------------------------ Under the hood */

    /**
     * Every line the engine wrote on the last run, DEBUG included: what a host's log gets with every level on. A rule's
     * line reads as a sentence (what it checked, what it read, what it decided, its message); each line's detail, as it
     * was logged, is a click away. Drawn again on every run, so its open state is kept here.
     */
    renderHood() {
        const lines = this.lastLines || [];
        const lineText = (l) => typeof l.args[0] === 'string' ? l.args[0] : JSON.stringify(l.args[0]);
        // A line's detail as it was logged: one value shown alone, never wrapped in a list it wasn't in.
        const detail = (l) => l.args.length === 2 ? l.args[1] : l.args.slice(1);
        const said = (l) => {
            const d = l.args[1];
            if (!/^(Rule|sub_rule) evaluated:$/.test(l.args[0]) || !d?.rule) return lineText(l);
            const who = l.args[0] === 'Rule evaluated:' ? 'Rule' : 'Sub-rule';
            // A sub-rule reads a list, one value per field it depends on: one field, its value alone.
            const read = who === 'Sub-rule' && Array.isArray(d.read) && d.read.length === 1 ? d.read[0] : d.read;
            const refs = Object.entries(d.references ?? {}).map(([path, v]) => `${path} = ${JSON.stringify(v)}`);
            return `${who} ${d.rule.sequence} ${d.passed ? 'passed' : 'failed'}: ${d.checked}${refs.length ? ` (${refs.join(', ')})` : ''}, read ${JSON.stringify(read)}`;
        };
        const shown = this.hoodOpen ?? false;
        const box = el('details', { class: 'ltcd-log' },
            el('summary', { text: `${shown ? 'Hide' : 'Show'} the ${lines.length} line${lines.length === 1 ? '' : 's'} it wrote` }),
            el('ol', {}, ...lines.map(l => el('li', {},
                el('span', { class: `ltcd-tag ltcd-tag-${l.level.toLowerCase()}`, text: l.level }), ' ', said(l),
                typeof l.args[1]?.message === 'string' && /evaluated:$/.test(l.args[0])
                    ? el('span', { class: 'ltcd-log-msg', text: l.args[1].message }) : null,
                l.args.length > 1 ? el('details', { class: 'ltcd-log-detail' }, el('summary', { text: 'Detail' }),
                    el('pre', { class: 'ltcd-sql', text: JSON.stringify(detail(l), null, 2) })) : null))));
        box.open = shown;
        box.addEventListener('toggle', () => {
            this.hoodOpen = box.open;
            box.querySelector('summary').textContent = `${box.open ? 'Hide' : 'Show'} the ${lines.length} line${lines.length === 1 ? '' : 's'} it wrote`;
        });
        fill(this.hoodPanel,
            el('h2', { text: 'Under the hood: the engine\'s log' }),
            el('p', { class: 'ltcd-muted ltcd-small', text: 'Every line Tapcraft wrote on the last run, DEBUG included: what your log gets with every level switched on.' }),
            box);
    }
}

export default mountDemo;
