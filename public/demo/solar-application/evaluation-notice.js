// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, the demo's own: an evaluation shown to the person at the screen, as a list of what is still needed. The
 * engine answers with a result; how a person sees it is the page's to choose, and this is one way to take and change.
 *
 *   const showEvaluation = createEvaluationNotice({ within: page, data: () => sources });
 *   const { href } = await showEvaluation(result, { title: 'Not yet', intro: 'The application still needs these.' });
 *
 * A button of your own beside Close is `actions: [{ label, run }]`.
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

const HEADINGS = { stopped: 'Still needed', warned: 'Worth a look', unchecked: 'Could not be checked' };

/**
 * @param {object} host
 * @param {Element} host.within          the element the pop-up is put in, so your page's clicks and styles reach it
 * @param {function(): object} [host.data]  the data sources a {{ path }} is filled from
 * @returns {function(object, object=): Promise<{href: ?string}>} resolves as it closes, with the link followed, if one was
 */
export function createEvaluationNotice({ within, data = () => ({}) }) {
    const doc = within.ownerDocument;
    let count = 0;

    const messages = createMessages(doc, data);
    const say = (tag, message) => {
        const node = doc.createElement(tag);
        node.append(messages.render(message));
        return node;
    };

    return function showEvaluation(result, { title, intro = '', close = 'Close', actions = [] }) {
        const id = `ltc-notice-${++count}`;
        const dialog = doc.createElement('dialog');
        dialog.className = `ltc-notice ${result.success ? '' : 'ltc-notice-stopped'}`.trim();
        dialog.setAttribute('aria-labelledby', id);
        const heading = doc.createElement('h2');
        heading.textContent = title;
        heading.id = id;
        dialog.append(heading);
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
            list.append(...said.map(line => say('li', line.text)));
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
