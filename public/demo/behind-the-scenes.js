// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * Behind the scenes: what a demo's last run did, for whoever will wire Tapcraft in. A fold with the rules in plain
 * words, each lit by what it decided and opened field by field; what the run came to; the sources it read and the
 * values its rules can name; and every line the engine wrote. It knows no page: a host hands it the module's
 * module.json, its rules and each run.
 *
 *   const recorded = recordLines();                          // the engine's logger, its lines kept
 *   const behind = new BehindTheScenes({ def, rules, words });
 *   page.append(behind.node);
 *   behind.update({ result, data, keys, when }, recorded.take());  // after each run; update(null) when nothing has run
 *   behind.openRules([2.1]);                                 // open the fold at a rule
 *
 * What a rule or a data file holds is written as text; a rule's message, as evaluation-message.js allows.
 */
import { createDevLogger, LEVELS, serializeArg } from '../js/DevLogger.js';
import { createMessages } from './solar-application/evaluation-message.js';
import { noticeLines } from './solar-application/evaluation-notice.js';

/** Two sequences at the same place, compared in thousandths (1.2 is 1.20), never as floats. */
const samePlace = (a, b) => Math.round(Number(a) * 1000) === Math.round(Number(b) * 1000);

const OUTCOME = { RESTRICT: 'red', WARN: 'amber', LOG: 'grey' };

/** The operators that take no criteria, and the word a range's two bounds are joined by. */
const NO_CRITERIA = new Set(['exists', 'is_empty', 'is_true', 'is_false']);
const RANGE = { between: ' and ', outside: ' to ' };

/** The log levels "Under the hood" shows, every one the engine writes; the host's config says which print. */
const RECORDED = [1, 2, 3, 4, 5];

/**
 * A logger for createLogicTapcraft() that keeps every line the engine writes, and prints only the levels the host
 * asked for. Give the engine `levels` as its config's logLevels.
 *
 * @param {Array<number|string>} [logLevels] the levels that print to the console
 * @returns {{logger: object, levels: Array, take: function(): Array<{level: string, args: Array}>}} take() answers
 *          the lines written since it was last called
 */
export function recordLines(logLevels = [1, 2]) {
    let lines = [];
    const number = (l) => typeof l === 'number' ? l : Number(Object.keys(LEVELS).find(n => LEVELS[n] === String(l).toUpperCase()));
    const printed = new Set(logLevels.map(number));
    const sink = {};
    for (const method of ['log', 'warn', 'error']) {
        sink[method] = (prefix, ...args) => {
            const name = /^\[\S+ ([A-Z]+)\]$/.exec(prefix)?.[1] ?? 'INFO';
            lines.push({ level: name, args: args.map(a => serializeArg(a)) });
            const n = Object.keys(LEVELS).find(k => LEVELS[k] === name);
            if (printed.has(Number(n))) console[method](prefix, ...args);
        };
    }
    // A level that isn't one is passed on as given, so the engine refuses it by name.
    const levels = [...new Set([...RECORDED, ...logLevels.map(l => Number.isNaN(number(l)) ? l : number(l))])];
    return { logger: createDevLogger({ sink, levels }), levels, take: () => { const taken = lines; lines = []; return taken; } };
}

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

/** 'auto' when the reader's system asks for less motion, else 'smooth': for scrollIntoView(). */
const scrolling = () => (typeof globalThis.matchMedia === 'function' && globalThis.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth');

/** A data path with a line break allowed after each dot (person.<wbr>name), so a narrow column wraps it there, not mid-word. */
const dotted = (path) => String(path).split('.').flatMap((part, i, all) => (i < all.length - 1 ? [`${part}.`, el('wbr')] : [part]));

/** A coloured light; told what it means, it says so to a screen reader (the colour alone says nothing to one). */
const dot = (color, means = null) => (means
    ? el('span', {}, el('b', { class: `ltcd-dot ltcd-dot-${color}`, 'aria-hidden': 'true' }), el('span', { class: 'ltcd-visually-hidden', text: `${means}: ` }))
    : el('b', { class: `ltcd-dot ltcd-dot-${color}`, 'aria-hidden': 'true' }));

/** A button that closes everything a person opened in a list: one stands above the list and one below. `what` names the list to a screen reader. */
const collapseAll = (what, disabled, onclick) => el('button', { type: 'button', class: 'ltcd-collapse', disabled, onclick },
    'Collapse all', el('span', { class: 'ltcd-visually-hidden', text: ` ${what}` }));

export class BehindTheScenes {
    /**
     * @param {object}   host
     * @param {object}   host.def     the page module's module.json: tap, sources (each a colour, a short name) and data_fields
     * @param {object[]} host.rules   the rule definitions its set is in
     * @param {object}   host.words   the page's own: `rules` (that panel's title), `note` (beside the fold's title),
     *                                `moment` ({ heading }: when the rules run), `stops` (what a stop stops),
     *                                `says` (where the page says a dropped rule), `nothing` (before any run)
     */
    constructor({ def, rules, words }) {
        this.def = def;
        this.rules = rules;
        this.words = words;
        /** What each light means, in the legend's words. */
        this.means = { red: words.stops, amber: 'warns', green: 'satisfied', unchecked: 'not checked', grey: "doesn't apply" };
        this.open = new Set();      // rule keys whose detail is expanded
        this.run = null;            // the last run: { result, data (each source by name), keys, when }
        this.lines = [];            // what the engine wrote on it
        const panel = (kind, label) => el('section', { class: `ltcd-card ltcd-${kind}`, 'aria-label': label });
        this.ranPanel = panel('ran', 'The rules it ran');
        this.node = el('details', { class: 'ltcd-behind' },
            el('summary', {}, el('span', { class: 'ltcd-behind-title', text: 'Behind the scenes' }),
                el('span', { class: 'ltcd-behind-note', text: words.note })),
            el('div', { class: 'ltcd-bottom' },
                el('div', { class: 'ltcd-column' },
                    this.rulesPanel = panel('rules', words.rules),
                    this.hoodPanel = panel('hood', 'Under the hood: the engine\'s log')),
                el('div', { class: 'ltcd-column' },
                    this.ranPanel,
                    this.processedPanel = panel('processed', 'What was processed'))));
    }

    /** The last run, in every panel; null when nothing has run. */
    update(run, lines = []) {
        this.run = run;
        this.lines = run ? lines : [];
        this.renderHood();
        this.renderRules();
        this.renderProcessed();
        this.renderRan();
    }

    /** The set's rules, in sequence order. */
    get setRules() {
        const { type, area } = this.def.tap;
        return this.rules.filter(r => r.type === type && r.area === area).sort((a, b) => a.sequence - b.sequence);
    }

    /** A message as the page says it, each {{ path }} the value the run read; its links are words here, with nowhere to go. */
    message(text) {
        return createMessages(document, () => this.run?.data ?? {}, { links: false }).render(text);
    }

    /** A message as the rule holds it: each {{ path }} as it is written. */
    written(text) {
        return createMessages(document, null, { links: false }).render(text);
    }

    /** A light that says what it means to a screen reader. */
    told(color) {
        return dot(color, this.means[color]);
    }

    evaluationFor(rule) {
        return (this.run?.result?.evaluations || []).find(e => e.sequence === rule.sequence && e.area === rule.area) || null;
    }

    /** Opens Behind the scenes and these rules in it (by sequence; a sub-rule's opens its rule), scrolls to the first, puts the focus on it and highlights it for a moment. */
    openRules(sequences) {
        this.node.open = true;    // the rules are behind the scenes: they open with it
        const { type, area } = this.def.tap;
        const keys = sequences.map(sequence => ruleKey({ type, area, sequence: Math.trunc(sequence) }));
        keys.forEach(key => this.open.add(key));
        this.renderRules();
        const row = [...this.rulesPanel.querySelectorAll('.ltcd-rule')].find(li => li.dataset.key === keys[0]);
        if (!row) return;
        if (typeof row.scrollIntoView === 'function') row.scrollIntoView({ behavior: scrolling(), block: 'center' });
        // The focus goes with the eye: to the rule's own button, where a keyboard or a screen reader reads on.
        row.querySelector('.ltcd-rule-head')?.focus();
        row.classList.remove('is-flash');
        void row.offsetWidth;
        row.classList.add('is-flash');
    }

    /* ------------------------------------------------------------ The rules */

    renderRules() {
        const { type, area } = this.def.tap;
        const { heading } = this.words.moment;
        const collapse = () => collapseAll('the rules', !this.setRules.some(r => this.open.has(ruleKey(r))), () => {
            this.open.clear();
            this.renderRules();
            // The button pressed is gone, and from the foot of a long list so is the place: on to the first rule.
            this.rulesPanel.querySelector('.ltcd-rule-head')?.focus();
        });
        fill(this.rulesPanel,
            el('h2', { text: this.words.rules }),
            el('p', { class: 'ltcd-muted', text: 'Open a rule to see what it checks and where each value comes from.' }),
            el('div', { class: 'ltcd-rule-group' },
                el('h3', {}, heading, ' ', el('code', { text: `${type} · ${area}` })),
                // The key to each rule's light, above the lights it explains.
                this.run ? el('p', { class: 'ltcd-legend' }, ...Object.entries(this.means).map(([color, means]) => el('span', {}, dot(color), means)))
                    : el('p', { class: 'ltcd-muted', text: this.words.nothing }),
                collapse(),
                el('ol', { class: 'ltcd-rule-list' }, ...this.setRules.map(r => this.renderRule(r))),
                collapse()));
    }

    /**
     * A rule's light: what it decided, by the worst of what it and its sub-rules did (failed, or passed with a warning, on_pass WARN), whichever comes first; never green while a part of
     * it could not be checked. An active rule with no evaluation dropped out, or nothing was checked at all; a sub-rule that
     * dropped out leaves its rule in doubt, but for one that stops or warns.
     */
    light(rule, e) {
        if (!rule.active) return 'grey';
        if (!e) return 'unchecked';
        if (e.passed === false) return OUTCOME[e.on_fail] || 'grey';   // as the run had it: a page may have changed the rule since
        const did = [e, ...(e.sub_rule || [])].flatMap(s => (s.passed === false ? [OUTCOME[s.on_fail]] : s.on_pass === 'WARN' && !s.inactive ? ['amber'] : []));
        const said = ['red', 'amber'].find(light => did.includes(light)) ?? (did.length ? 'grey' : 'green');
        return said !== 'red' && said !== 'amber' && this.dropped(rule) ? 'unchecked' : said;
    }

    /** Whether one of the rule's sub-rules dropped out of the last run: 3.2 is rule 3's. */
    dropped(rule) {
        return (this.run?.result?.engine_error?.dropped ?? []).some(({ rule: out }) => Math.trunc(Number(out?.sequence)) === Number(rule.sequence));
    }

    /** Why a rule or a sub-rule has no result of its own: it dropped out, or nothing was evaluated at all, in the engine's words. */
    notChecked() {
        const { dropped = [], message } = this.run.result.engine_error ?? {};
        return dropped.length || !message ? 'not checked: it dropped out' : `not checked: ${message}`;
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
            this.run ? this.told(this.light(rule, e)) : null,
            el('span', { class: 'ltcd-rule-title', text: rule.description || `${rule.area} ${rule.sequence}` }),
            el('span', { class: 'ltcd-rule-srcs' }, ...this.sourcesOf(rule).map(src => this.pill(src, true))),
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

    sourceOf(path) {
        const name = String(path).split('.')[0];
        return this.def.sources.find(s => s.name === name) || null;
    }

    valueAt(path) {
        let v = this.run?.data;
        for (const p of String(path).split('.')) v = v && typeof v === 'object' ? v[p] : undefined;
        return v;
    }

    show(v) {
        if (v === undefined || v === null || v === '') return '(blank)';
        if (Array.isArray(v)) return v.length > 4 ? `${v.slice(0, 3).join(', ')} … (${v.length})` : v.join(', ');
        return String(v);
    }

    /** A value in full, for the table of values: a list has each entry on a line of its own, where a chip has its first few. */
    showWhole(v) {
        if (!Array.isArray(v) || v.length === 0) return this.show(v);
        return el('ul', { class: 'ltcd-val-list' }, ...v.map(entry => el('li', { text: this.show(entry) })));
    }

    /** A value chip: the path names the value, the colour says which source it lives in. */
    chip(path) {
        const src = this.sourceOf(path);
        return el('span', { class: `ltcd-chip${src ? '' : ' ltcd-chip-rule'}`, style: src ? `--c:${src.color}` : null, title: src?.label },
            el('code', { class: 'ltcd-path', text: path }), this.run ? el('span', { class: 'ltcd-val', text: ` = ${this.show(this.valueAt(path))}` }) : null);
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
        if (RANGE[operator]) return [this.literalChip(criteria.join(RANGE[operator]))];
        const isPath = (c) => this.refPath(c) !== null && this.sourceOf(this.refPath(c));
        const literals = criteria.filter(c => !isPath(c));
        return [...criteria.filter(isPath).map(c => this.chip(this.refPath(c))), literals.length ? this.literalChip(literals.join(', ')) : null];
    }

    renderDetail(rule, e) {
        const code = (t) => el('code', { class: 'ltcd-path', text: t });
        const crit = (op, c) => NO_CRITERIA.has(op) || c === null || c === undefined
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
            rows.push([k, el('q', {}, this.written(text))]);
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
                [k, el('q', {}, this.written(text))],
                ['result now', el('span', { text: !Number(sub.active) ? 'switched off: never runs' : !this.run ? 'not run yet' : !e ? 'not checked: its rule was not' : !e.passed ? 'not checked (the rule did not pass)' : se ? (se.passed ? 'passes' : 'fails') : this.notChecked() })],
            ];
            rows.push([`sub-rule ${sub.sequence}`, el('dl', { class: 'ltcd-detail ltcd-detail-sub' }, ...subRows.flatMap(([a, b]) => [el('dt', { text: a }), el('dd', {}, b)]))]);
        });
        for (const rx of rule.reaction || []) {
            rows.push(['reaction', el('span', { class: 'ltcd-sentence' },
                code(rx.action), code((rx.ids || []).join(', ')), code(rx.on_condition))]);
        }
        rows.push(['result now', el('span', { text: !rule.active ? 'active is 0: not evaluated.' : !this.run ? 'not run yet' : e ? (e.passed ? 'passes' : 'fails') : this.notChecked() })]);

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
        const { run } = this;
        const heading = el('h2', { text: 'What was processed' });
        if (!run) {
            fill(this.processedPanel, heading, el('p', { class: 'ltcd-muted', text: this.words.nothing }));
            return;
        }

        const sourceRow = (src) => {
            const from = el('span', {}, 'by ', el('code', {}, dotted(src.key)), ' = ', el('code', { text: run.keys[src.name] || '(blank)' }));
            const status = run.data[src.name] !== null ? 'loaded' : run.keys[src.name] ? "couldn't be loaded" : 'nothing to load yet';
            return el('tr', {}, el('th', {}, this.pill(src)), el('td', {}, from),
                el('td', { class: status === "couldn't be loaded" ? 'ltcd-red' : null, text: status }));
        };

        const values = this.def.data_fields.map(f =>
            el('tr', {}, el('th', {}, el('code', { class: 'ltcd-path' }, dotted(f.path)), el('span', { class: 'ltcd-th-note', text: f.label })),
                el('td', { class: 'ltcd-val', style: `--c:${this.sourceOf(f.path)?.color}` }, this.showWhole(this.valueAt(f.path)))));

        fill(this.processedPanel,
            heading,
            el('p', { class: 'ltcd-muted ltcd-small', text: run.when }),
            el('h3', { text: 'The sources it read' }),
            el('table', { class: 'ltcd-table' }, ...this.def.sources.map(sourceRow)),
            el('h3', { text: 'The values the rules can name' }),
            el('table', { class: 'ltcd-table' }, ...values));
    }

    /* ------------------------------------------------------------ The rules it ran */

    /** The last run in counts and words, under the verdict: what ran, what it did, the warnings and the verdict. */
    renderRan() {
        const heading = el('h2', { text: 'The rules it ran' });
        if (!this.run) {
            fill(this.ranPanel, heading, el('p', { class: 'ltcd-muted', text: this.words.nothing }));
            return;
        }
        const r = this.run.result;
        const { type, area } = this.def.tap;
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
        // By sequence, a sub-rule's its own (6.1): the counts above are of rules alone.
        const stops = noticeLines(r).filter(line => line.kind === 'stopped').map(line => line.sequence);

        fill(this.ranPanel,
            heading,
            el('ul', { class: 'ltcd-facts' },
                el('li', {}, el('code', { text: `${type} · ${area}` }), `: ${active} active rule${active === 1 ? '' : 's'}`),
                el('li', { text: `${evaluations.length} evaluated: ${passed} passed, ${evaluations.length - passed} failed${failedBy(evaluations)}` }),
                !dropped && r.engine_error ? el('li', { class: 'ltcd-red', text: `Nothing was checked: ${r.engine_error.message}` }) : null,
                dropped ? el('li', { class: 'ltcd-red', text: `${dropped} dropped out (see ${this.words.says})` }) : null,
                stops.length ? el('li', { text: `What stopped it: rule${stops.length === 1 ? '' : 's'} ${stops.join(', ')}` }) : null,
                el('li', { text: reactions.length
                    ? `Reactions: ${reactions.map(x => `${this.reactionWords(x)} (rule ${x.sequence})`).join('; ')}`
                    : 'Reactions: none' }),
                el('li', { text: warnings.length
                    ? `Warnings: ${warnings.map(w => `rule ${w.sequence}: ${this.message(w.message).textContent}`).join('; ')}`
                    : 'Warnings: none' }),
                el('li', {}, 'Verdict: ', el('code', { text: `success ${r.success}` }), ' ', this.message(r.conclusion_notice ?? ''))));
    }

    /** A reaction as its rule names it: the action, and the ids it acts on (a script's one id is the script itself, left out). */
    reactionWords(x) {
        return x.action === 'script' ? 'script' : `${x.action} ${x.ids.join(', ')}`;
    }

    /* ------------------------------------------------------------ Under the hood */

    /**
     * Every line the engine wrote on the last run, DEBUG included: what a host's log gets with every level on. A rule's
     * line reads as a sentence (what it checked, what it read, what it decided, its message); each line's detail, as it
     * was logged, is a click away. Drawn again on every run, so its open state is kept here.
     */
    renderHood() {
        const { lines } = this;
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
        const opened = () => [...box.querySelectorAll('.ltcd-log-detail')].filter(d => d.open);
        const collapse = () => collapseAll('the details', true, () => {
            for (const d of opened()) d.open = false;
            box.querySelector('.ltcd-log-detail > summary')?.focus();
        });
        const follow = () => { for (const b of box.querySelectorAll('.ltcd-collapse')) b.disabled = opened().length === 0; };
        const box = el('details', { class: 'ltcd-log' },
            el('summary', { text: `${shown ? 'Hide' : 'Show'} the ${lines.length} line${lines.length === 1 ? '' : 's'} it wrote` }),
            collapse(),
            el('ol', {}, ...lines.map(l => el('li', {},
                el('span', { class: `ltcd-tag ltcd-tag-${l.level.toLowerCase()}`, text: l.level }), ' ', said(l),
                typeof l.args[1]?.message === 'string' && /evaluated:$/.test(l.args[0])
                    ? el('span', { class: 'ltcd-log-msg' }, this.message(l.args[1].message)) : null,
                l.args.length > 1 ? el('details', { class: 'ltcd-log-detail', ontoggle: follow }, el('summary', { text: 'Detail' }),
                    el('pre', { class: 'ltcd-sql', text: JSON.stringify(detail(l), null, 2) })) : null))),
            collapse());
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
