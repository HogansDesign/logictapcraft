// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, with the Practice Lane: Run it.
 *
 * Runs one tap's rules from the practice store, picked from those it holds, as saved, on the user's saved data source (the
 * Practice Lane DataSource), in both engines at once: in the browser, the JavaScript engine (createLogicTapcraft, over the rules as the store
 * serves them, with no page for reactions to act on), and on the server, the PHP engine (the host's
 * {practice}/evaluate route: EvaluationController over the practice store). It shows each result side by
 * side and says whether they agree, naming every difference. Only rules switched on run, as in every
 * evaluation; a rule not yet saved is not in the store.
 *
 * Each engine's card: its verdict, then the result itself in a card coloured by its tone (pass, warn, fail),
 * then the detail, then its log at the bottom: the browser engine's Log, and the PHP engine's Server log, what
 * the {practice}/evaluate route answers it logged (RunLog: as the host's logger got it, so with the
 * configuration's debug off no DEBUG line and an error its class alone). Each run records every level; the
 * Log levels boxes show or hide a level's lines in both logs at once (ERROR, WARN and INFO at first, DEBUG too
 * with debug on), each line's objects in a text box beneath it, Copy for the lines shown, as text. Reactions are listed, never run: the browser engine is given no page, as the
 * reactions act on an adopter's own page.
 *
 * The pure parts are exported: comparable(), differences(), summary(), tone(), logLine(), serverLine() and logText().
 */
import { DOCS, docsLink, el, titled, uid } from './dom.js';
import { createDevLogger, LEVELS, serializeArg } from '../js/DevLogger.js';
import { createLogicTapcraft } from '../js/logictapcraft.js';
import { referencePath } from '../js/engine/values.js';
import { httpTransport } from '../transport/httpTransport.js';

/**
 * A result as the two engines are held to the same: as JSON (an undefined key is no key), less what
 * only one port has by design: a call's receipts (handled), the PHP port's alone.
 */
export function comparable(result) {
    const copy = JSON.parse(JSON.stringify(result ?? null));
    for (const reaction of copy?.reactions ?? []) delete reaction.handled;
    return copy;
}

/**
 * The levels Run it's logs can be shown at, by the DevLogger's numbers: ERROR, WARN, INFO and DEBUG, each box
 * showing or hiding its lines in both logs at once. Neither engine logs at CRITICAL (a line a host's own code
 * logs there always shows); FOCUS is the DevLogger's, for an adopter to find in its docs.
 */
export const LOG_LEVELS = [2, 3, 4, 5];

/** What a run records, in both engines: every level the DevLogger has but FOCUS. What shows is the boxes' to say. */
const RECORDED = [1, 2, 3, 4, 5];

/** The levels shown until others are picked: ERROR, WARN and INFO, and DEBUG too when the configuration's debug is on. */
export const DEFAULT_LEVELS = [2, 3, 4];

/**
 * The tone of a result, as its card is coloured: 'fail' when a rule stopped it (or the engine could not run
 * it), 'warn' when it passed with a warning, a failure that blocked nothing, or a rule that dropped out,
 * 'none' when nothing ran, else 'pass'.
 */
export function tone(result) {
    const s = summary(result);
    if (s.outcome === 'none') return 'none';
    if (s.outcome === 'stop' || result.conclusion_by === 'engine') return 'fail';
    if (s.outcome === 'unchecked' || s.warnings.length || s.unblocked) return 'warn';
    return 'pass';
}

/**
 * A line the PHP engine logged on the run, as the server answers it ({level, message, context}), read as the
 * browser's are ({ level, text, objects }): its context, when it has one, the one object.
 */
export function serverLine(line) {
    const context = line?.context;
    const has = context !== null && typeof context === 'object' && Object.keys(context).length > 0;
    return { level: String(line?.level ?? 'INFO'), text: String(line?.message ?? ''), objects: has ? [context] : [] };
}

/**
 * One line the browser engine logged, as the devLogger printed it ("[⛔ ERROR]", then its arguments):
 * { level, text, objects }, its first argument as text and the rest as JSON-safe copies.
 */
export function logLine(prefix, args) {
    const level = /^\[\S+ ([A-Z]+)\]$/.exec(prefix)?.[1] ?? 'INFO';
    const [first, ...rest] = args.map(a => serializeArg(a));
    return { level, text: typeof first === 'string' ? first : JSON.stringify(first ?? null), objects: rest };
}

/** The log as plain text, one line each, its objects as JSON after it: what Copy copies. */
export function logText(lines) {
    return lines.map(l => `[${l.level}] ${l.text}${l.objects.length ? ` ${l.objects.map(o => JSON.stringify(o)).join(' ')}` : ''}`).join('\n');
}

const kind = (v) => (v === null ? 'null' : Array.isArray(v) ? 'list' : typeof v);

/**
 * Every place two JSON values differ: [{ path, js, php }], path dotted ("evaluations.0.passed"), each
 * side's value as JSON (undefined where one has no such key). Types count: 1.1 and "1.1" differ.
 */
export function differences(js, php, path = '') {
    if (kind(js) !== kind(php)) return [{ path: path || '(the result)', js, php }];
    if (kind(js) === 'list' || kind(js) === 'object') {
        const keys = kind(js) === 'list'
            ? [...Array(Math.max(js.length, php.length)).keys()].map(String)
            : [...new Set([...Object.keys(js), ...Object.keys(php)])];
        return keys.flatMap(key => {
            const at = path ? `${path}.${key}` : key;
            if (!Object.hasOwn(js, key) || !Object.hasOwn(php, key)) return [{ path: at, js: js[key], php: php[key] }];
            return differences(js[key], php[key], at);
        });
    }
    return Object.is(js, php) ? [] : [{ path: path || '(the result)', js, php }];
}

/** One path through the data, as the engines walk it: the data's own fields and list items, never a built-in member. */
function walk(data, path) {
    let at = data;
    for (const part of path.split('.')) {
        const own = Array.isArray(at) ? /^(0|[1-9]\d*)$/.test(part) && Number(part) < at.length
            : at !== null && typeof at === 'object' && Object.hasOwn(at, part);
        if (!own) return { found: false };
        at = at[part];
    }
    return { found: true, value: at };
}

/** A value as the card shows it: "not in the data", "blank (\"\")", or its JSON, cut at 80 characters. */
function shown(found, value) {
    if (!found) return 'not in the data';
    const text = JSON.stringify(value) ?? String(value);
    const blank = value === null || (typeof value === 'string' && value.trim() === '') || (Array.isArray(value) && value.length === 0);
    const cut = text.length > 80 ? `${text.slice(0, 79)}…` : text;
    return blank ? `blank (${cut})` : cut;
}

/**
 * What a check is, in words, and what it read in the data the run was given: its paths (a rule's target, a sub-rule's
 * depends) and each {{ }} reference in its criteria, each with the value there. { check, read }: check as
 * "mitigation.reason exists" or "weather.TX.Travis.severe num_= [0]"; read as "mitigation.reason: not in the data",
 * or null with no data to read.
 */
export function reads(check, data = null) {
    const paths = check.target ?? check.depends ?? [];
    const operator = check.operator ?? check.operator_name;
    const criteria = check.criteria;
    const words = `${paths.join(', ')} ${operator}${criteria === null || criteria === undefined ? '' : ` ${JSON.stringify(criteria)}`}`;
    if (data === null) return { check: words, read: null };
    const references = (Array.isArray(criteria) ? criteria : []).map(referencePath).filter(r => r !== null);
    const read = [...new Set([...paths, ...references])].map(path => {
        const { found, value } = walk(data, path);
        return `${path}: ${shown(found, value)}`;
    }).join('; ');
    return { check: words, read };
}

/** The rule or sub-rule a run's conclusion_by names (3, or 3.1), from its evaluations: { what, check }, or null. */
function concluder(result) {
    const by = result.conclusion_by;
    if (typeof by !== 'number') return null;
    for (const e of result.evaluations ?? []) {
        if (e.sequence === by) return { what: `Rule ${by}`, check: e };
        const sub = (e.sub_rule ?? []).find(x => x.sequence === by);
        if (sub) return { what: `Sub-rule ${by}`, check: sub };
    }
    return null;
}

/**
 * A result in words, for its card: { verdict, why, outcome, notice, unblocked, ran, warnings, dropped, error, reactions }.
 * why, when a rule stopped the run: what that rule checked and what it read in the data the run was given; null otherwise.
 * Each line of ran says what its rule or sub-rule checked, and with the data, what it read.
 * unblocked says what failed and blocked nothing (failed_without_blocking), or is null when nothing did.
 * outcome is 'pass', 'unchecked' (passed, with a rule that dropped out), 'stop' or 'none': none when no
 * rule was evaluated (none switched on, or every one switched on dropped out), which the engines answer
 * as a pass (an empty set fails open), so the card never reads "Passed" for a run in which nothing was
 * checked.
 */
export function summary(result, data = null) {
    const dropped = (result.engine_error?.dropped ?? []).map(d => `${d.rule?.sequence ?? '?'}: ${d.message}`);
    const none = result.conclusion_by !== 'engine' && (result.evaluations ?? []).length === 0;
    // A rule that dropped out decided nothing (a RESTRICT among them blocked nothing), so a pass with one is
    // not a clean pass: its verdict says so, under the caution lamp.
    const unchecked = !none && result.success && result.conclusion_by !== 'engine' && dropped.length > 0;
    const verdict = result.conclusion_by === 'engine' ? 'Not evaluated: the engine could not run it'
        : none ? (dropped.length ? 'Nothing ran: every rule switched on dropped out' : 'Nothing ran: no rule is switched on')
        : unchecked ? 'Passed, but not every rule was checked'
        : result.success ? 'Passed' : `Stopped by rule ${result.conclusion_by}`;
    const line = (head, check) => {
        const { check: words, read } = reads(check, data);
        return `${head} · checked ${words}${read === null ? '' : ` · read ${read}`}`;
    };
    const ran = (result.evaluations ?? []).flatMap(e => [
        line(`Rule ${e.sequence}: ${e.passed ? 'passed' : 'failed'}`, e),
        ...(e.sub_rule ?? []).map(s => (s.inactive ? `  Sub-rule ${s.sequence}: off (passes by default)`
            : line(`  Sub-rule ${s.sequence}: ${s.passed ? 'passed' : 'failed'}`, s))),
    ]);
    const stopped = !result.success && result.conclusion_by !== 'engine' ? concluder(result) : null;
    const said = stopped ? reads(stopped.check, data) : null;
    return {
        verdict,
        why: stopped ? `${stopped.what} checked ${said.check}${said.read === null ? '.' : `, and read ${said.read}.`}` : null,
        outcome: none ? 'none' : unchecked ? 'unchecked' : result.success ? 'pass' : 'stop',
        notice: result.conclusion_notice ?? 'Nothing ran.',
        unblocked: unblocked(result.failed_without_blocking),
        ran,
        warnings: (result.warnings ?? []).map(w => `${w.sequence}: ${w.message}`),
        dropped,
        error: result.engine_error?.message ?? null,
        reactions: (result.reactions ?? []).map(r => `${r.action} ${r.on_condition} (${r.sequence})${(r.handled ?? []).map(h => ` · ${h.name} ${h.status} ${h.message}`).join('')}`),
    };
}

/** "Failed without blocking: 2 warned, 1 only logged.", or null when nothing failed and let the run through. */
function unblocked({ warned = 0, logged = 0 } = {}) {
    const parts = [[warned, 'warned'], [logged, 'only logged']].filter(([n]) => n > 0).map(([n, did]) => `${n} ${did}`);
    return parts.length ? `Failed without blocking: ${parts.join(', ')}.` : null;
}

export class PracticeRun {
    /**
     * @param {HTMLElement} root
     * @param {{endpoint: string, fetchOptions?: RequestInit, data: function(): Promise<{data: object, errors: Array}|null>, set?: {type: string, area: string}|null, onSet?: function({type: string, area: string}): void, now?: function(): Date, debug?: boolean, hits?: boolean, actions?: Array<Node>, docs?: string|false, open?: boolean, onFold?: function(boolean): void}} options
     *        endpoint: the practice store's routes ({endpoint}/rules, {endpoint}/evaluate); data: reads the
     *        saved data source as Run it is clicked, or null before one is saved (a store that can't be
     *        read is thrown); set: the Tap Rules it runs first, picked from those offer() gives it; onSet:
     *        told each time another set is picked; debug: the browser engine's debug, as the LogicTapcraft
     *        configuration's (off by default: no DEBUG line, an error its kind alone); hits: the browser engine's
     *        hits, as the LogicTapcraft configuration's (off by default): on, each run is sent to {endpoint}/record_hits
     *        through the shipped httpTransport, recorded beside the PHP engine's; now: the moment
     *        "today" is read from in the browser; actions: more buttons beside Run it (the Practice
     *        Lane's DataSource button); docs: the docs' address, with a {page} slot (false: no links);
     *        open: whether the card starts unfolded; onFold: told each time the card is folded or opened
     */
    constructor(root, { endpoint, fetchOptions = {}, data, set = null, onSet = () => {}, now, debug = false, hits = false, actions = [], docs = DOCS, open = true, onFold = () => {} } = {}) {
        this.root = root;
        this.endpoint = endpoint.replace(/\/$/, '');
        this.fetchOptions = fetchOptions;
        this.data = data;
        this.source = null;
        this.now = now;
        this.debug = debug === true;
        this.hits = hits === true;
        this.set = set;
        this.sets = [];
        this.heading = null;
        this.onSet = onSet;
        this.actions = actions;
        this.docs = docs;
        this.open = open;
        this.onFold = onFold;
        // With the configuration's debug on, DEBUG starts picked: the whole of what each rule read and decided.
        this.levels = this.debug ? [...DEFAULT_LEVELS, 5] : [...DEFAULT_LEVELS];
        this.lines = [];
        this.serverLines = [];
        this.serverDebug = false;
        this.last = null;   // the last run's results and the data it ran on, {js, php, data}, shown again as the boxes change
        this.running = null;
    }

    render() {
        this.status = el('p', { class: 'ltc-help-text ltc-run-status', role: 'status' });
        this.results = el('div', { class: 'ltc-run-results' });
        this.picker = el('select', { class: 'ltc-input ltc-run-set', 'aria-label': 'The Tap Rules to run', onchange: (e) => this.choose((this.sets.length ? this.sets : [this.set])[Number(e.target.value)]) });
        this.fold = el('details', { class: 'ltc-run-fold', open: this.open },
            el('summary', { class: 'ltc-run-title' }, 'Run it'),
            el('div', { class: 'ltc-run-body' },
                el('div', { class: 'ltc-run-controls' },
                    el('div', { class: 'ltc-run-pick' },
                        el('p', { class: 'ltc-help-text ltc-run-help' }, 'A tap\'s rules are every rule of one type and area, run top to bottom in sequence order: your app asks for one by its type and area. ',
                            docsLink(this.docs, 'concepts/evaluation-model#tap-rules', 'Tap Rules')),
                        el('label', { class: 'ltc-field' }, el('span', { class: 'ltc-label' }, 'Tap Rules'), this.picker),
                        // Shown only when narrow (editor.css), where the closed picker cuts the name off; the picker
                        // itself already says it to a screen reader, so this copy is hidden from one.
                        this.picked = el('p', { class: 'ltc-help-text ltc-mono ltc-run-picked', 'aria-hidden': 'true' })),
                    el('div', { class: 'ltc-actions' }, this.actions,
                        this.button = el('button', { class: 'ltc-btn ltc-btn-primary', type: 'button', onclick: () => this.run() }, 'Run it'))),
                this.renderLevels(),
                this.status, this.results));
        this.fillPicker();
        this.fold.addEventListener('toggle', () => { this.open = this.fold.open; this.onFold(this.open); });
        this.root.classList.add('ltc-run');
        this.root.replaceChildren(this.fold);
    }

    /**
     * The Tap Rules there are to run, each {type, area}, in the order given: the picker lists them. The set
     * picked stays picked while it is there; else the first is picked (onSet told), or none when there are none.
     */
    /**
     * Where the rules and the PHP engine's verdict come from: a sandbox ({rules(), evaluate(body)}, each answering
     * {status, body} as a request does), or null for the practice store's own routes.
     */
    use(source) {
        this.source = source ?? null;
    }

    offer(sets, heading = null) {
        this.sets = sets;
        this.heading = heading;   // the heading a set is listed under, given the set; null for a plain list
        const there = this.set && sets.some(s => s.type === this.set.type && s.area === this.set.area);
        if (!there) {
            if (sets.length) this.choose(sets[0]);
            else this.set = null;
        }
        this.fillPicker();
    }

    /** The picker's options: the sets offered, or the set given alone until any are; the one picked selected. */
    fillPicker() {
        if (!this.picker) return;
        const shown = this.sets.length ? this.sets : (this.set ? [this.set] : []);
        const at = this.set ? shown.findIndex(s => s.type === this.set.type && s.area === this.set.area) : -1;
        const options = shown.map((s, i) => el('option', { value: String(i), selected: i === at }, `${s.type} · ${s.area}`));
        const groups = new Map();
        if (this.heading) shown.forEach((s, i) => groups.set(this.heading(s), [...(groups.get(this.heading(s)) ?? []), options[i]]));
        this.picker.replaceChildren(...(this.heading ? [...groups].map(([label, list]) => el('optgroup', { label }, ...list)) : options));
        this.picker.disabled = shown.length === 0;
        this.picked.textContent = this.set ? `${this.set.type} · ${this.set.area}` : '';
    }

    /** Picks the set Run it runs; the picker shows it, the last run's results are cleared. */
    choose(set) {
        const same = this.set && set && this.set.type === set.type && this.set.area === set.area;
        this.set = set ?? null;
        if (this.picker && set) {
            const at = this.sets.findIndex(s => s.type === set.type && s.area === set.area);
            if (at !== -1) this.picker.value = String(at);
            this.picked.textContent = `${set.type} · ${set.area}`;
        }
        if (same) return;
        if (this.status) {
            this.status.textContent = '';
            this.results.replaceChildren();
            this.last = null;
        }
        if (set) this.onSet(set);
    }

    async request(path, init = {}) {
        // The host's headers in any form fetch takes (an object, pairs, a Headers); the JSON ones are ours.
        const { headers: extra, ...options } = this.fetchOptions;
        const headers = new Headers(extra);
        headers.set('Accept', 'application/json');
        if (init.body) headers.set('Content-Type', 'application/json');
        const response = await fetch(`${this.endpoint}/${path}`, { ...options, ...init, headers });
        let body = null;
        try { body = await response.json(); } catch { /* answered as below */ }
        return { status: response.status, body };
    }

    /**
     * Both engines on the saved set and Your data; the results side by side. One run at a time: while
     * one runs, Run it is disabled, and run() answers that run's promise, so a double click runs once.
     */
    run() {
        if (this.running) return this.running;
        this.button.disabled = true;
        this.button.setAttribute('aria-busy', 'true');
        this.running = this.runOnce().finally(() => {
            this.running = null;
            this.button.disabled = false;
            this.button.removeAttribute('aria-busy');
        });
        return this.running;
    }

    async runOnce() {
        // What this run is of, taken once: a mode or a set picked while it runs leaves its result unshown, the newer pick's to say.
        const source = this.source;
        const picked = this.set;
        const moved = () => this.source !== source || this.set?.type !== picked?.type || this.set?.area !== picked?.area;
        // A run left behind says nothing more, and leaves no "Running…" for the newer pick.
        const behind = () => {
            if (!moved()) return false;
            if (this.status.textContent === 'Running…') this.status.textContent = '';
            return true;
        };
        if (!picked) {
            this.status.textContent = 'No Tap Rules to run yet: import a rule, or add one in the editor below.';
            this.results.replaceChildren();
            this.last = null;
            return;
        }
        this.status.textContent = 'Running…';
        let given;
        try {
            given = await this.data();
        } catch (e) {
            if (!behind()) this.say(`The Practice Lane DataSource could not be read: ${e.message}`);
            return;
        }
        if (behind()) return;
        if (!given) {
            this.status.textContent = 'Nothing to run on yet: import a rule, and its values are added to the Practice Lane DataSource, or add your own there.';
            this.results.replaceChildren();
            this.last = null;
            return;
        }
        let rules;
        try {
            // A sandbox's rules are its own (use()); otherwise the practice store's.
            const { status, body } = source ? await source.rules() : await this.request('rules');
            if (status !== 200 || !Array.isArray(body?.rules)) throw new Error(body?.error ?? `answered ${status}`);
            rules = body.rules;
        } catch (e) {
            if (!behind()) this.status.textContent = `${source ? 'The sandbox' : 'The practice store'} could not be read: ${e.message}`;
            return;
        }
        if (behind()) return;
        const { type, area } = picked;
        const set = rules.filter(r => r.type === type && r.area === area);
        const on = set.filter(r => Number(r.active) === 1).length;

        // The browser engine logs into this run's Log. A sandbox's rules are not the practice store's: its runs are never recorded.
        const lines = [];
        this.runLines = lines;
        this.runSet = set;
        const logicTapcraft = this.engine(this.hits && !source);
        const [js, php] = await Promise.all([
            logicTapcraft.evaluate(type, area, given.data),
            (source ? source.evaluate({ type, area, data_sources: given.data, log_levels: RECORDED.map(n => LEVELS[n]) })
                : this.request('evaluate', { method: 'POST', body: JSON.stringify({ type, area, data_sources: given.data, log_levels: RECORDED.map(n => LEVELS[n]) }) }))
                .then(({ status, body }) => (status === 200 && body?.success
                    ? { result: body.data, log: Array.isArray(body.log) ? body.log.map(serverLine) : [], debug: body.debug === true }
                    : { failed: body?.error ?? `answered ${status}` }))
                .catch(e => ({ failed: e.message })),
        ]);
        if (behind()) return;
        this.lines = lines;
        this.serverLines = php.log ?? [];
        this.serverDebug = php.debug === true;
        const left = given.errors.filter(Boolean).length;
        this.status.textContent = `${type} · ${area}: ${set.length} rule${set.length === 1 ? '' : 's'}, ${on} switched on.`
            + (on === 0 ? ' Switch a rule on in the editor below to run it.' : '')
            + (left ? ` ${left} value${left === 1 ? '' : 's'} left out until fixed.` : '');
        this.last = { js, php, data: given.data };
        this.show(js, php);
    }

    /**
     * The browser engine, made once for the page (one recording, one not), so what it learns stays learned: told once that the
     * host records no hits, it sends no run again. It reads the run's set and logs into the run's Log; it is given no page, so
     * its reactions are listed, never run. With hits on, a run is recorded as an app's page records it: the shipped transport,
     * to the practice store's hits.
     */
    engine(recording) {
        this.engines ??= {};
        const key = recording ? 'recording' : 'plain';
        if (!this.engines[key]) {
            const sink = { log: (prefix, ...args) => this.logged(logLine(prefix, args)) };
            sink.warn = sink.log;
            sink.error = sink.log;
            const logger = createDevLogger({ sink, levels: RECORDED });
            const more = recording
                ? { config: { debug: this.debug, hits: true }, transport: httpTransport({ endpoints: { hits: `${this.endpoint}/record_hits` } }, { init: this.fetchOptions }) }
                : { config: { debug: this.debug } };
            this.engines[key] = createLogicTapcraft({ rules: async () => this.runSet, document: null, logger, ...more, ...(this.now ? { now: this.now } : {}) });
        }
        return this.engines[key];
    }

    /** A line the browser engine logged: into its run's Log; one that comes once the Log is drawn (a run recorded late) draws it again. */
    logged(line) {
        const lines = this.runLines ?? [];
        lines.push(line);
        if (this.last && this.lines === lines) this.show(this.last.js, this.last.php, false);
    }

    /** A line in the card's status, the results cleared: what Run it (or a button beside it) could not do. */
    say(text) {
        this.status.textContent = text;
        this.results.replaceChildren();
        this.last = null;
    }

    /**
     * The results of a run, side by side. Fresh (a run that just ended), whether the engines agree is said to a
     * screen reader, a disagreement at once; drawn again for the log levels, it is shown and not said again.
     */
    show(js, php, fresh = true) {
        const diffs = php.result ? differences(comparable(js), comparable(php.result)) : null;
        const said = (role) => (fresh ? role : null);
        const agree = diffs === null
            ? el('div', { class: 'ltc-alert ltc-alert-danger ltc-run-agree', role: said('alert') }, `The server could not be asked: ${php.failed}`)
            : diffs.length === 0
                ? el('div', { class: 'ltc-alert ltc-alert-info ltc-run-agree', role: said('status') }, summary(js).outcome === 'none' ? 'Both engines agree: nothing ran.' : 'Both engines agree.')
                : el('div', { class: 'ltc-alert ltc-alert-danger ltc-run-agree', role: said('alert') },
                    el('strong', {}, `The engines disagree in ${diffs.length} place${diffs.length === 1 ? '' : 's'}:`),
                    el('ul', {}, diffs.map(d => el('li', {}, el('code', {}, d.path), `: JavaScript ${JSON.stringify(d.js)}, PHP ${JSON.stringify(d.php)}`))));
        this.results.replaceChildren(agree,
            el('div', { class: 'ltc-run-sides' },
                this.card('JavaScript (this browser)', js, this.renderLog('Log', this.lines, [
                    'What the JavaScript engine logged on this run. In your own app the same lines go to the browser\'s developer tools (the Console), at the levels your Tapcraft configuration switches on (',
                    docsLink(this.docs, 'guides/dev-logger#levels', 'logLevels') ?? 'logLevels', '). ',
                    this.debug
                        ? 'Its debug is on: every line, DEBUG too, whole.'
                        : 'Its debug is off, so it logs no DEBUG line and an error is its kind alone: a line\'s detail can hold what your page should not show. Turn debug on in your Tapcraft configuration to see the whole of it here.'])),
                php.result ? this.card('PHP (the server)', php.result, this.renderLog('Server log', this.serverLines, [
                    'What the PHP engine logged on this run, as your server\'s logger (PSR-3) got it. ',
                    this.serverDebug
                        ? 'Your configuration\'s debug is on: every line, DEBUG too, whole. '
                        : 'Your configuration\'s debug is off, so it logs no DEBUG line and an error is its class alone: a line\'s detail can hold a host, a table or a secret. Turn debug on in your PHP configuration to see the whole of it here (',
                    this.serverDebug ? null : (docsLink(this.docs, 'reference/php-config#debug', 'debug') ?? 'debug'),
                    this.serverDebug ? null : ').'])) : null));
    }

    /**
     * One engine's card, top to bottom: its verdict; the result itself, the whole of it, in a card coloured by
     * its tone (tone()); what it means in detail (the notice, what failed without blocking, what dropped out,
     * what ran, the warnings, the reactions); then its log, last.
     */
    card(title, result, log = null) {
        const s = summary(result, this.last?.data ?? null);
        const list = (heading, items, page) => (items.length ? [titled('h5', heading, docsLink(this.docs, page)), el('ul', {}, items.map(item => el('li', {}, item)))] : []);
        const heading = uid();
        return el('section', { class: 'ltc-run-card', 'aria-labelledby': heading },
            el('h4', { id: heading }, title),
            el('div', { class: 'ltc-titled' },
                el('p', { class: `ltc-run-verdict ltc-run-${s.outcome}` }, s.verdict),
                docsLink(this.docs, 'reference/results-and-failure-semantics#outcomes', 'What the verdict means')),
            s.why ? el('p', { class: 'ltc-run-why' }, s.why) : null,
            el('section', { class: `ltc-run-result ltc-run-tone-${tone(result)}` },
                titled('h5', 'The result', docsLink(this.docs, 'reference/results-and-failure-semantics#result-shape', 'The result shape')),
                el('pre', { class: 'ltc-data-json', tabindex: 0, role: 'region', 'aria-label': `${title}: the result, as JSON` }, JSON.stringify(result, null, 2))),
            el('div', { class: 'ltc-run-detail' },
                el('p', {}, s.notice),
                s.unblocked ? el('p', { class: 'ltc-run-unblocked' }, s.unblocked) : null,
                s.error ? el('p', { class: 'ltc-error' }, s.error) : null,
                list('Dropped out', s.dropped, 'reference/results-and-failure-semantics#engine_error'),
                list('Ran', s.ran, 'concepts/evaluation-model#conclusion'),
                list('Warnings', s.warnings, 'reference/results-and-failure-semantics#outcomes'),
                list('Reactions', s.reactions, 'reference/reactions')),
            log);
    }

    /** The levels both logs show, by the DevLogger's names: ERROR, WARN and INFO at first (DEBUG too with debug on), each box live. */
    renderLevels() {
        const levels = LOG_LEVELS.map(n => el('label', { class: 'ltc-log-level' },
            el('input', { type: 'checkbox', value: n, checked: this.levels.includes(n),
                onchange: (e) => {
                    const level = Number(e.target.value);
                    this.levels = e.target.checked ? [...this.levels, level].sort((a, b) => a - b) : this.levels.filter(l => l !== level);
                    // Drawn again for the levels alone: the engines' agreement was said when the run ended, not again.
                    if (this.last) this.show(this.last.js, this.last.php, false);
                } }),
            ` ${LEVELS[n]}`));
        return el('fieldset', { class: 'ltc-log-levels', title: 'Shows or hides each level\'s lines in both logs. DEBUG lines exist only where that engine\'s debug is on.' }, el('legend', {}, 'Log levels'), levels);
    }

    /**
     * A log, at the very bottom of its card: what an engine logged on the last run, a line each, its objects
     * opened on demand; Copy, the whole as text.
     */
    renderLog(title, all, note) {
        // What the boxes show: their levels, and CRITICAL always (no box hides it).
        const lines = all.filter(l => l.level === 'CRITICAL' || this.levels.some(n => LEVELS[n] === l.level));
        const count = lines.length === all.length ? `${all.length} line${all.length === 1 ? '' : 's'}` : `${lines.length} of ${all.length} lines`;
        const copied = el('span', { class: 'ltc-help-text', role: 'status' });
        return el('section', { class: 'ltc-log' },
            el('div', { class: 'ltc-row-between' },
                titled('h5', `${title} (${count})`, docsLink(this.docs, 'guides/dev-logger')),
                el('div', { class: 'ltc-actions' }, copied,
                    el('button', { class: 'ltc-btn ltc-btn-sm', type: 'button', disabled: lines.length === 0, onclick: async () => {
                        try {
                            await globalThis.navigator.clipboard.writeText(logText(lines));
                            copied.textContent = 'Copied.';
                        } catch {
                            copied.textContent = 'This browser would not copy it.';
                        }
                    } }, 'Copy'))),
            el('p', { class: 'ltc-help-text ltc-log-note' }, ...note),
            lines.length === 0
                ? el('p', { class: 'ltc-help-text ltc-log-empty' }, 'Nothing logged at these levels.')
                : el('ol', { class: 'ltc-log-lines', 'aria-label': title }, lines.map(line => el('li', {},
                    el('span', { class: `ltc-log-tag ltc-log-${line.level.toLowerCase()}` }, line.level), ' ', line.text,
                    line.objects.length ? this.objects(line.objects) : null))));
    }

    /** A line's objects as JSON, in a read-only text box a few lines tall: drag its corner to see more. */
    objects(list) {
        const text = list.map(o => JSON.stringify(o, null, 2)).join('\n');
        return el('textarea', { class: 'ltc-input ltc-mono ltc-log-objects', readonly: true, rows: Math.min(4, text.split('\n').length),
            'aria-label': 'What this line logged, as JSON', spellcheck: 'false' }, text);
    }
}
