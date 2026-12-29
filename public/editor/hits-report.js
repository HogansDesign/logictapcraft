// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, with the Rule Editor: the Rule Hits report. What each rule did in your runtime over the last days,
 * read from the editor's routes (POST {editor}/hits, {"days": N}): the active rules never met (candidates to
 * retire), the rules met hardest (candidates to refine), the rules that decided their set most often, the sub-rule
 * that most often fails under each rule, and the slowest rules. Each view is a card, its headline figure on it;
 * pressing a card opens its detail below the cards, a table ranked by what it measures, and pressing it again
 * closes it. A column's heading sorts the table.
 *
 *   import { LogicTapcraftHitsReport } from '/logictapcraft/editor/hits-report.js';
 *   new LogicTapcraftHitsReport(document.getElementById('rule-hits'), { config }).mount();
 *
 * Given ruleLink, a page's address with {id} in it, each rule's set in a table links there: the Rule Editor's page,
 * mounted with that id as its rule option, opens the rule ('/rules?rule={id}').
 *
 * The pure parts are exported: percent(), micros() and count(), a share, a time and a number as the report writes
 * them; VIEWS, each view's heading, words, card and columns; sortRows(), a view's rows by a column.
 */
import { DOCS, announcer, announce, docsLink, el, titled } from './dom.js';
import { readEndpoints } from '../js/endpoints.js';

/** The windows offered, in days; the first shown is DEFAULT_DAYS. */
export const WINDOWS = [1, 7, 30, 90];
export const DEFAULT_DAYS = 7;

/** A share as the report writes it: "12%", "<1%" for a share above none that rounds to 0, "–" when there is nothing to share. */
export function percent(n, of) {
    if (!of) return '–';
    const p = Math.round((n / of) * 100);
    return p === 0 && n > 0 ? '<1%' : `${p}%`;
}

/** A time in microseconds as the report writes it: "850 µs", "1.3 ms", "2.4 s". */
export function micros(us) {
    if (us < 1000) return `${us} µs`;
    if (us < 1_000_000) return `${(us / 1000).toFixed(1)} ms`;
    return `${(us / 1_000_000).toFixed(1)} s`;
}

/** A number as the report writes it, its thousands grouped: "34,593". */
export function count(n) {
    return new Intl.NumberFormat('en').format(n);
}

/** A rule as every view names it. */
const set = (r) => `${r.type} · ${r.area}`;
const named = (r) => `${set(r)}, rule ${r.sequence}`;

/** A card's caption with a line break allowed after each underscore (LTC_<wbr>DEMO), so a narrow card wraps a long name there, not mid-word. */
const breakable = (text) => text.split('_').flatMap((part, i, all) => (i < all.length - 1 ? [`${part}_`, el('wbr')] : [part]));

/** A card's figure from its view's leading row: nothing in the window shows "–" and says so. */
const leader = (rows, card) => (rows.length === 0 ? { value: '–', caption: 'Nothing in this window.' } : card(rows[0]));

const RULE_COLUMNS = [
    { key: 'set', label: 'Tap Rules', value: set, links: true },
    { key: 'sequence', label: 'Rule', value: (r) => r.sequence, numeric: true },
];
/** A rule's hits, as every view that counts them means them. */
const HITS = { key: 'hits', label: 'Hits', value: (r) => r.hits, numeric: true,
    about: 'The runs of its tap it took part in: evaluated (passed or failed) or dropped out.' };

/**
 * Each view: its key in the report, its heading, what it measures and how (about), its card, and its columns
 * (label, value, how it shows; about, what a column counts, said under the heading where a label alone is not plain).
 */
export const VIEWS = [
    {
        key: 'never_met', title: 'Never met',
        about: 'Active rules with no hit in this window: no run of their set reached them. Candidates to retire, or rules waiting on a path that never runs. A rule switched off is never listed.',
        tone: 'info',
        card: (report) => ({ value: count(report.never_met.count), caption: report.never_met.count === 1 ? 'active rule no evaluation reached' : 'active rules no evaluation reached' }),
        rows: (report) => report.never_met.rules,
        columns: [...RULE_COLUMNS, { key: 'description', label: 'Why it exists', value: (r) => (r.description ?? '').split('\n')[0],
            about: 'The first line of the rule\'s description.' }],
    },
    {
        key: 'met_hardest', title: 'Met hardest',
        about: 'Rules ranked by hits: one hit each time a run of its set took part in it. Where a refinement pays off most. Passed, Failed and Dropped out add up to Hits.',
        tone: 'go',
        card: (report) => leader(report.met_hardest, (r) => ({ value: count(r.hits), caption: `hits, the most: ${named(r)}` })),
        rows: (report) => report.met_hardest,
        columns: [...RULE_COLUMNS, HITS,
            { key: 'passed', label: 'Passed', value: (r) => r.passed, numeric: true,
                about: 'Its own check passed, so its sub-rules ran; one of them may still have failed (see Sub-rules failing most).' },
            { key: 'failed', label: 'Failed', value: (r) => r.failed, numeric: true,
                about: 'Its own check failed; its sub-rules did not run.' },
            { key: 'dropped', label: 'Dropped out', value: (r) => r.dropped, numeric: true,
                about: 'It could not be judged (a field it reads was missing, or a value neither engine can hold alike), so it neither passed nor failed.' }],
    },
    {
        key: 'blocking_most', title: 'Blocking most',
        about: 'Rules ranked by how often they decided their set: the first failed RESTRICT, whose message the person saw. The ones a person meets as "no": check each still says no for the right reason. Only rules that blocked at least once are listed.',
        tone: 'stop',
        card: (report) => leader(report.blocking_most, (r) => ({ value: count(r.blocked), caption: `times it decided its set: ${named(r)}` })),
        rows: (report) => report.blocking_most,
        columns: [...RULE_COLUMNS,
            { key: 'blocked', label: 'Blocked', value: (r) => r.blocked, numeric: true,
                about: 'The runs in which it, or one of its sub-rules, was the first failed RESTRICT and decided the set.' },
            HITS,
            { key: 'share', label: 'Blocked share', value: (r) => r.blocked / r.hits, show: (r) => percent(r.blocked, r.hits), numeric: true,
                about: 'Blocked out of Hits.' }],
    },
    {
        key: 'failing_sub_rules', title: 'Sub-rules failing most',
        about: 'Under each rule, the sub-rule most often the first not to pass, ranked by its misses. Sub-rules run only when their rule\'s own check passed, and each run records only the first of them not to pass. Where to look first when a rule misbehaves.',
        tone: 'caution',
        card: (report) => leader(report.failing_sub_rules, (r) => ({ value: count(r.count), caption: `misses by sub-rule ${r.sub_rule}: ${named(r)}` })),
        rows: (report) => report.failing_sub_rules,
        columns: [...RULE_COLUMNS,
            { key: 'sub_rule', label: 'Sub-rule', value: (r) => r.sub_rule, numeric: true,
                about: 'Its sequence under the rule (5.2 is rule 5\'s second).' },
            { key: 'sub_outcome', label: 'How it missed', value: (r) => (r.sub_outcome === 'DROPPED' ? 'dropped out' : 'failed'),
                about: 'Failed its check, or dropped out (it could not be judged).' },
            { key: 'count', label: 'Misses', value: (r) => r.count, numeric: true,
                about: 'The runs in which it was the first of its rule\'s sub-rules not to pass, that way.' },
            { key: 'share', label: 'Share of runs', value: (r) => r.count / (r.passed || 1), show: (r) => percent(r.count, r.passed), numeric: true,
                about: 'Misses out of the runs its sub-rules ran in (its rule\'s Passed).' },
            { key: 'sub_failures', label: 'All misses under the rule', value: (r) => r.sub_failures, numeric: true,
                about: 'The runs in which any of the rule\'s sub-rules was the first not to pass.' }],
    },
    {
        key: 'slowest', title: 'Slowest',
        about: 'Rules ranked by their average time: a rule with its sub-rules, timed by the engine that ran it (PHP or JS), in this runtime. Fetching data is not in it. Met hard and slow is the first to refine.',
        tone: 'slow',
        card: (report) => leader(report.slowest, (r) => ({ value: micros(r.avg_us), caption: `on average, the slowest: ${named(r)}` })),
        rows: (report) => report.slowest,
        columns: [...RULE_COLUMNS,
            { key: 'avg_us', label: 'Average time', value: (r) => r.avg_us, show: (r) => micros(r.avg_us), numeric: true,
                about: 'Its mean time over its hits.' },
            { key: 'max_us', label: 'Longest', value: (r) => r.max_us, show: (r) => micros(r.max_us), numeric: true,
                about: 'Its single longest hit.' },
            HITS],
    },
];

/** A view's rows sorted by one of its columns: numbers and text each in their own order, ties as they came. */
export function sortRows(rows, column, direction = 'descending') {
    const sign = direction === 'ascending' ? 1 : -1;
    return rows.map((row, i) => [row, i]).sort(([a, i], [b, j]) => {
        const [x, y] = [column.value(a), column.value(b)];
        const order = column.numeric ? x - y : String(x).localeCompare(String(y));
        return order !== 0 ? sign * order : i - j;
    }).map(([row]) => row);
}

export class LogicTapcraftHitsReport {
    /**
     * @param {HTMLElement} root
     * @param {{config?: object, endpoint?: string, title?: string, heading?: number, fetchOptions?: RequestInit, docs?: string|false, ruleLink?: string|null}} options
     *        config: the LogicTapcraft configuration, whose endpoints.editor is where the report is read; endpoint: an
     *        address given in code, used in place of the config's; heading: the title's level (1 to 4), each view's one
     *        below; docs: where the docs are (DOCS by default; false for no links); ruleLink: where a rule opens in the
     *        Rule Editor, {id} its id (null, the default: a rule's set is text)
     */
    constructor(root, { config, endpoint, title = 'Rule Hits', heading = 2, fetchOptions = {}, docs = DOCS, ruleLink = null } = {}) {
        if (!root) throw new Error('LogicTapcraftHitsReport: a root element is required.');
        const address = endpoint ?? (config?.endpoints === undefined ? undefined : readEndpoints(config.endpoints).editor);
        if (!address) throw new Error('LogicTapcraftHitsReport: no endpoint: set endpoints.editor in the Tapcraft config, or pass endpoint.');
        if (![1, 2, 3, 4].includes(heading)) throw new Error(`Invalid heading: ${JSON.stringify(heading)} (the title's level, 1 to 4)`);
        if (ruleLink !== null && !(typeof ruleLink === 'string' && ruleLink.includes('{id}'))) throw new Error(`Invalid ruleLink: ${JSON.stringify(ruleLink)} (an address with {id} in it, or null)`);
        this.ruleLink = ruleLink;
        this.root = root;
        this.endpoint = address.replace(/\/$/, '');
        this.title = title;
        this.heading = heading;
        this.fetchOptions = fetchOptions;
        this.docs = docs;
        this.days = DEFAULT_DAYS;
        this.report = null;
        this.sorted = {};   // view key => {column, direction}: a heading the reader sorted by
        this.open = null;   // the view whose detail is open, by its key; null when none is
    }

    /** Draws the report and reads its first window. */
    async mount() {
        this.root.classList.add('ltc-editor', 'ltc-hits');
        announcer();
        const select = el('select', { id: 'ltc-hits-days', class: 'ltc-input', onchange: (e) => this.load(Number(e.target.value)) },
            WINDOWS.map(d => el('option', { value: d, selected: d === this.days }, d === 1 ? 'The last day' : `The last ${d} days`)));
        this.status = el('p', { class: 'ltc-muted ltc-hits-totals', role: 'status' });
        this.body = el('div', { class: 'ltc-hits-views' });
        this.root.replaceChildren(
            titled(`h${this.heading}`, this.title, docsLink(this.docs, 'guides/rule-hits', 'How rule hits work')),
            // The window and what it holds, on one line: the totals beside the choice that sets them.
            el('div', { class: 'ltc-hits-window' }, el('label', { for: 'ltc-hits-days' }, 'Window'), select, this.status),
            this.body,
        );
        await this.load(this.days);
    }

    /** Reads the report over the last `days` days and draws it; an answer that comes after a later window was picked is left unshown. */
    async load(days) {
        const turn = this.loading = (this.loading ?? 0) + 1;
        this.days = days;
        this.status.textContent = 'Reading the rule hits…';
        const { status, body } = await this.request(days);
        if (turn !== this.loading) return;
        if (status !== 200) {
            this.report = null;
            this.body.replaceChildren();
            this.status.textContent = body?.error_code === 'NO_HITS'
                ? 'Rule hits are off: no run is recorded. Turn on hits in the Tapcraft config to start.'
                : (body?.error ?? `The report could not be read (${status}).`);
            return;
        }
        this.report = body.hits;
        this.draw();
        // The status line is a live region: writing it says it, once.
        this.status.textContent = `${count(this.report.runs)} ${this.report.runs === 1 ? 'run' : 'runs'} and ${count(this.report.hits)} ${this.report.hits === 1 ? 'hit' : 'hits'} in ${days === 1 ? 'the last day' : `the last ${days} days`}.`;
    }

    async request(days) {
        const { headers: extra, ...options } = this.fetchOptions || {};
        const headers = new Headers(extra);
        headers.set('Content-Type', 'application/json');
        headers.set('Accept', 'application/json');
        try {
            const response = await fetch(`${this.endpoint}/hits`, { ...options, method: 'POST', headers, body: JSON.stringify({ days }) });
            const body = await response.json().catch(() => null);
            return { status: body === null || typeof body !== 'object' ? 0 : response.status, body: body ?? { error: `The server answered ${response.status} without JSON.` } };
        } catch (err) {
            return { status: 0, body: { error: `The report could not reach the server (${err.message}).` } };
        }
    }

    draw() {
        const notes = this.report.recording_since === null ? ['Nothing is recorded yet.'] : [];
        this.cards = el('ul', { class: 'ltc-hits-cards', 'aria-label': 'The report at a glance' }, VIEWS.map(view => this.card(view)));
        this.detail = el('div', { id: 'ltc-hits-detail', class: 'ltc-hits-detail' });
        this.body.replaceChildren(
            ...notes.map(n => el('p', { class: 'ltc-hits-note' }, n)),
            this.cards,
            this.detail,
        );
        this.showDetail();
    }

    /** A view's card: its title, its headline figure and what the figure is; a button that opens and closes its detail. */
    card(view) {
        const { value, caption } = view.card(this.report);
        return el('li', {},
            el('button', {
                type: 'button', id: `ltc-hits-card-${view.key}`, class: `ltc-hits-card ltc-hits-tone-${view.tone}`,
                'aria-expanded': String(this.open === view.key), 'aria-controls': 'ltc-hits-detail',
                onclick: () => this.toggle(view),
            },
            el('span', { class: 'ltc-hits-card-title' }, view.title),
            el('span', { class: 'ltc-hits-card-value' }, value),
            el('span', { class: 'ltc-hits-card-caption' }, breakable(caption))));
    }

    /** Opens a view's detail, or closes it when it is the one open. The focus stays on its card. */
    toggle(view) {
        this.open = this.open === view.key ? null : view.key;
        for (const button of this.cards.querySelectorAll('.ltc-hits-card')) {
            button.setAttribute('aria-expanded', String(button.id === `ltc-hits-card-${this.open}`));
        }
        this.showDetail();
        if (this.open === null) {
            announce(`${view.title} closed.`);
            return;
        }
        const rows = view.rows(this.report).length;
        announce(`${view.title} opened below the cards: ${rows === 0 ? 'nothing in this window' : `${rows} ${rows === 1 ? 'rule' : 'rules'}`}.`);
    }

    /** The open view's detail under the cards, or nothing when none is open. */
    showDetail() {
        const view = VIEWS.find(v => v.key === this.open);
        this.detail.replaceChildren(...(view ? [this.section(view)] : []));
    }

    section(view) {
        const level = Math.min(this.heading + 1, 6);
        const id = `ltc-hits-${view.key}`;
        let rows = view.rows(this.report);
        const sort = this.sorted[view.key];
        if (sort) rows = sortRows(rows, view.columns.find(c => c.key === sort.column), sort.direction);
        const more = view.key === 'never_met' && this.report.never_met.count > rows.length
            ? el('p', { class: 'ltc-muted' }, `The first ${rows.length} of ${this.report.never_met.count}, by Tap Rules.`) : null;
        // Never met reads only as far back as the record: said here, where it matters, when recording began inside the window.
        const since = this.report.recording_since;
        const young = view.key === 'never_met' && since !== null && Date.parse(since.replace(' ', 'T') + 'Z') > Date.now() - this.days * 86_400_000
            ? el('p', { class: 'ltc-muted ltc-hits-since' }, `Recording began ${since.slice(0, 16)} UTC: a rule here may only be new to the record.`) : null;
        const table = rows.length === 0 ? el('p', { class: 'ltc-muted' }, 'Nothing in this window.') : el('table', { class: 'ltc-hits-table' },
            el('caption', { class: 'ltc-visually-hidden' }, view.title),
            el('thead', {}, el('tr', {}, view.columns.map(column => {
                const current = sort?.column === column.key ? sort.direction : null;
                return el('th', { scope: 'col', 'aria-sort': current ?? 'none', class: column.numeric ? 'ltc-num' : null },
                    el('button', { type: 'button', class: 'ltc-hits-sort', onclick: () => this.sortBy(view, column) },
                        column.label, el('span', { class: 'ltc-visually-hidden' }, current ? `, sorted ${current}` : ', sort')));
            }))),
            el('tbody', {}, rows.map(row => el('tr', {}, view.columns.map(column =>
                el('td', { class: column.numeric ? 'ltc-num' : null }, this.cell(column, row)))))));
        return el('section', { class: 'ltc-hits-view', 'aria-labelledby': id },
            el(`h${level}`, { id }, view.title),
            el('p', { class: 'ltc-muted' }, view.about),
            more,
            young,
            this.key(view),
            table);
    }

    /** Under a view's heading, what each column whose label is not plain on its own counts. */
    key(view) {
        const noted = view.columns.filter(c => c.about);
        return el('dl', { class: 'ltc-hits-key', 'aria-label': `${view.title}: what each column counts` },
            noted.flatMap(c => [el('dt', {}, c.label), el('dd', {}, c.about)]));
    }

    /** A cell's content: its text, and for a rule's set with ruleLink given, a link that opens the rule in the Rule Editor. */
    cell(column, row) {
        const text = column.show ? column.show(row) : String(column.value(row));
        if (!column.links || this.ruleLink === null) return text;
        return el('a', { href: this.ruleLink.replaceAll('{id}', encodeURIComponent(row.rule_id)) },
            text, el('span', { class: 'ltc-visually-hidden' }, `, rule ${row.sequence}: open it in the Rule Editor`));
    }

    /** Sorts a view by a column: descending first, then each press the other way. The focus stays on its heading. */
    sortBy(view, column) {
        const was = this.sorted[view.key];
        const direction = was?.column === column.key && was.direction === 'descending' ? 'ascending' : 'descending';
        this.sorted[view.key] = { column: column.key, direction };
        const fresh = this.section(view);
        this.detail.replaceChildren(fresh);
        [...fresh.querySelectorAll('.ltc-hits-sort')][view.columns.indexOf(column)]?.focus();
        announce(`${view.title} sorted by ${column.label}, ${direction}.`);
    }
}

export default LogicTapcraftHitsReport;
