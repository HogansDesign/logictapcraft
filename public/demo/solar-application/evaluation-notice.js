// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, the demo's own: an evaluation shown to the person at the screen, as a list of what is still needed. The
 * engine answers with a result; how a person sees it is the page's to choose, and this is one way to take and change.
 *
 *   const showEvaluation = createEvaluationNotice({ within: page, data: () => sources });
 *   const { href } = await showEvaluation(result, { title: 'Not yet', intro: 'The application still needs these.' });
 *
 * A button of your own beside Close is `actions: [{ label, run }]`. What the rules did to the work is `did`, said on the
 * badge: "Logic Tapcraft stopped this".
 *
 * What a rule caused is marked the same way everywhere, and nothing else is: tapcraftBadge() is the badge, and
 * createRuleLines() a message with its rule under it, which opens to what the rule read, compared and decided.
 *
 * The words are the rules' own: `fail` for what stopped, the warning's for what warned, the engine's for what could not
 * be checked. evaluation-message.js shows them: a link or a little emphasis as itself, a {{ path }} as the value there.
 * Name only what the rule itself has read, so a value that is missing drops the rule and its message is never shown.
 * Following a link is the page's own navigation.
 */

import { createMessages } from './evaluation-message.js';

/** What a person needs to hear of a result, in the rules' order: { kind: 'stopped' | 'warned' | 'unchecked', sequence, text }. */
export function noticeLines(result) {
    const stops = (result.evaluations ?? []).flatMap(rule => [rule, ...(rule.sub_rule ?? [])])
        .filter(rule => rule.passed === false && rule.on_fail === 'RESTRICT')
        .map(rule => ({ kind: 'stopped', sequence: rule.sequence, text: rule.fail }));
    const warns = (result.warnings ?? []).map(({ sequence, message }) => ({ kind: 'warned', sequence, text: message }));
    const { message, dropped = [] } = result.engine_error ?? {};
    const unchecked = (dropped.length ? dropped.map(d => ({ sequence: d.rule?.sequence, text: d.message })) : message ? [{ text: message }] : [])
        .map(line => ({ kind: 'unchecked', ...line }));
    return [...stops, ...warns, ...unchecked];
}

/** The mark of what a rule caused: put it there, and on nothing the page works out itself. */
export function tapcraftBadge(doc, did = '', tag = 'span') {
    const badge = doc.createElement(tag);
    badge.className = 'ltc-by';
    badge.textContent = `Logic Tapcraft ${did}`.trim();
    return badge;
}

/** An operator as a person says it; one that isn't here is shown by its name alone. */
const WORDS = {
    'exists': 'must be filled in', 'is_empty': 'must be blank', 'str_=': 'must be', 'in_set': 'must be one of', 'not_in_set': 'must not be one of',
    'num_=': 'must be', 'num_<': 'must be less than', 'num_<=': 'must be at most', 'num_>': 'must be more than', 'num_>=': 'must be at least',
    'days_from_today_<=': 'days from today, must be at most', 'days_from_today_>=': 'days from today, must be at least',
};
const REFERENCE = /^\{\{\s*([^{}]*?)\s*\}\}$/;

/** Two sequences at the same place, compared in thousandths, never as floats. */
const samePlace = (a, b) => Math.round(Number(a) * 1000) === Math.round(Number(b) * 1000);

/**
 * A line of noticeLines() as a list item: its message, and under it the rule that said it, opening in place.
 *
 * @param {Document} doc
 * @param {object} on
 * @param {function(): object} on.data   the data sources the run read
 * @param {Array<object>} [on.rules]     the Tap Rules: what a rule that dropped out would have read is found here, as the result has no evaluation of it
 * @returns {function(object, object): Element}  (line, result) => li
 */
export function createRuleLines(doc, { data, rules = [] }) {
    const messages = createMessages(doc, data);
    const make = (tag, ...children) => {
        const node = doc.createElement(tag);
        node.append(...children);
        return node;
    };
    const valueAt = (path) => path.split('.').reduce((v, part) => (v !== null && typeof v === 'object' && Object.hasOwn(v, part) ? v[part] : undefined), data());
    const words = (v) => (v === undefined || v === null || v === '' || (Array.isArray(v) && v.length === 0) ? '(blank)' : Array.isArray(v) ? v.join(', ') : String(v));

    /** What a rule or a sub-rule read: each path, and the value there. */
    const read = (rule) => (rule.target ?? rule.depends).flatMap((path, i) => [...(i ? [', '] : []), make('code', path), ' = ', make('strong', words(valueAt(path)))]);
    /** What it held that to: the operator in words, each value it names, and the operator's own name. */
    const compared = (rule) => {
        const name = rule.operator ?? rule.operator_name;
        const criteria = (Array.isArray(rule.criteria) ? rule.criteria : []).flatMap((entry, i) => {
            const path = REFERENCE.exec(entry)?.[1];
            return [i ? ', ' : ' ', make('strong', words(path ? valueAt(path) : entry)), ...(path ? [' from ', make('code', path)] : [])];
        });
        return [...(WORDS[name] ? [WORDS[name]] : []), ...criteria, ' ', make('code', name)];
    };
    const DECIDED = {
        stopped: 'and it is set to RESTRICT: it stops the work.',
        warned: 'and it is set to WARN: it says so, and the work goes on.',
        unchecked: 'Nothing: it could not be checked, so it dropped out and stopped nothing.',
    };

    function explain({ kind, sequence }, result) {
        const top = (list) => (list ?? []).find(rule => Number(rule.sequence) === Math.trunc(Number(sequence)));
        const below = (rule) => (rule?.sub_rule ?? []).find(sub => samePlace(sub.sequence, sequence));
        const ran = top(result.evaluations);
        const parent = ran ?? top(rules);
        const isSub = !Number.isInteger(Number(sequence));
        const rule = isSub ? below(ran) ?? below(top(rules)) : parent;
        if (!rule) return null;
        const rows = [
            ...(isSub && ran?.passed ? [['Ran because', [`rule ${parent.sequence} passed: `, ...read(parent), ', ', ...compared(parent)]]] : []),
            ['Read', read(rule)],
            ['Compared', compared(rule)],
            ['Decided', [kind === 'unchecked' ? DECIDED[kind] : `It ${rule.passed ? 'passed' : 'did not pass'}, ${DECIDED[kind]}`]],
        ];
        const details = make('details', make('summary', `Rule ${parent.sequence}${isSub ? ` › ${sequence}` : ''}`),
            make('dl', ...rows.flatMap(([name, said]) => [make('dt', name), make('dd', ...said)])));
        details.className = 'ltc-by-rule';
        return details;
    }

    return (line, result) => {
        const said = make('span', messages.render(line.text));
        said.className = 'ltc-by-said';
        const item = make('li', said);
        item.className = 'ltc-by-line';
        const why = Number.isFinite(Number(line.sequence ?? NaN)) ? explain(line, result) : null;
        if (why) item.append(why);
        return item;
    };
}

const HEADINGS = { stopped: 'Still needed', warned: 'Worth a look', unchecked: 'Could not be checked' };

/**
 * @param {object} host
 * @param {Element} host.within          the element the pop-up is put in, so your page's clicks and styles reach it
 * @param {function(): object} [host.data]  the data sources a {{ path }} is filled from
 * @param {Array<object>} [host.rules]  the Tap Rules, for a rule that dropped out
 * @returns {function(object, object=): Promise<{href: ?string}>} resolves as it closes, with the link followed, if one was
 */
export function createEvaluationNotice({ within, data = () => ({}), rules = [] }) {
    const doc = within.ownerDocument;
    let count = 0;

    const ruleLine = createRuleLines(doc, { data, rules });

    return function showEvaluation(result, { title, intro = '', did = result.success ? 'checked this' : 'stopped this', close = 'Close', actions = [] }) {
        const id = `ltc-notice-${++count}`;
        const dialog = doc.createElement('dialog');
        dialog.className = 'ltc-notice';
        dialog.setAttribute('aria-labelledby', id);
        const heading = doc.createElement('h2');
        heading.textContent = title;
        heading.id = id;
        const badge = tapcraftBadge(doc, did, 'p');
        badge.id = `${id}-by`;
        dialog.setAttribute('aria-describedby', badge.id);
        dialog.append(badge, heading);
        if (intro) {
            const p = doc.createElement('p');
            p.textContent = intro;
            dialog.append(p);
        }

        const lines = noticeLines(result);
        for (const [kind, name] of Object.entries(HEADINGS)) {
            const said = lines.filter(line => line.kind === kind);
            if (said.length === 0) continue;
            const list = doc.createElement('ul');
            list.append(...said.map(line => ruleLine(line, result)));
            const head = doc.createElement('h3');
            head.textContent = name;
            dialog.append(head, list);
        }

        // The way out first, then whatever else the page offers: each closes the pop-up, then does its part.
        const foot = doc.createElement('div');
        foot.className = 'ltc-notice-foot';
        for (const { label, run } of [{ label: close }, ...actions]) {
            const button = doc.createElement('button');
            button.type = 'button';
            button.textContent = label;
            button.addEventListener('click', () => { dialog.close(); run?.(); });
            foot.append(button);
        }
        dialog.append(foot);

        return new Promise((resolve) => {
            let href = null;
            // A link is the page's own to follow: the pop-up gets out of its way first.
            dialog.addEventListener('click', (e) => {
                const link = e.target.closest('a[href]');
                if (!link || e.ctrlKey || e.metaKey || e.shiftKey) return;
                href = link.getAttribute('href');
                dialog.close();
            });
            // Escape, the button and a link all end here, and nothing is left on the page.
            dialog.addEventListener('close', () => { dialog.remove(); resolve({ href }); });
            within.append(dialog);
            dialog.showModal();
        });
    };
}
