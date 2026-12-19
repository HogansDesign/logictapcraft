// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, with the Rule Editor. The DOM helpers the editor and the Practice Lane build with: el(),
 * modal(), announce() for a screen reader, and docsAt(), docsLink() and titled() for links to the docs.
 */

/** Builds an element: el('div', {class: 'x', onclick: fn}, child, 'text', ...). Text is always text. */
export function el(tag, attrs = {}, ...children) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs || {})) {
        if (value === null || value === undefined || value === false) continue;
        if (key.startsWith('on') && typeof value === 'function') node.addEventListener(key.slice(2), value);
        else if (key === 'class') node.className = value;
        else if (key === 'dataset') Object.assign(node.dataset, value);
        else if (value === true) node.setAttribute(key, '');
        else node.setAttribute(key, String(value));
    }
    for (const child of children.flat()) {
        if (child === null || child === undefined || child === false) continue;
        node.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
    return node;
}

/**
 * A modal dialog over the page: its title, its body, and its actions (given close, so a button can shut
 * it). Escape, a click outside it and its × close it; onClose runs once, however it was closed. Tab and
 * Shift+Tab stay inside it while it is open, and closed, the focus goes back to where it was.
 * Returns close.
 *
 * @param {string} title
 * @param {Node} body
 * @param {function(function(): void): Array<Node>} actions
 * @param {{wide?: boolean, onClose?: function(): void, returnTo?: function(): ?HTMLElement}} [options] returnTo
 *   names where the focus goes on closing when what opened the modal is no longer on the page.
 */
export function modal(title, body, actions, { wide = false, onClose = null, returnTo = null } = {}) {
    const backdrop = el('div', { class: 'ltc-backdrop' });
    const opener = document.activeElement;
    let closed = false;
    const close = () => {
        if (closed) return;
        closed = true;
        backdrop.remove();
        document.removeEventListener('keydown', onKey);
        onClose?.();
        // The page itself (nothing had the focus) is no place to go back to: returnTo's place is.
        const back = opener && opener !== document.body && opener.isConnected && typeof opener.focus === 'function' ? opener : returnTo?.();
        back?.focus();
    };
    const onKey = (e) => {
        if (e.key === 'Escape') close();
        else if (e.key === 'Tab') keepTab(e);
    };
    const dialog = el('div', { class: `ltc-modal${wide ? ' ltc-modal-wide' : ''}`, role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
        el('div', { class: 'ltc-modal-head' }, el('h4', {}, title), el('button', { class: 'ltc-icon-btn', type: 'button', title: 'Close', 'aria-label': 'Close', onclick: close }, '×')),
        body,
        el('div', { class: 'ltc-modal-actions' }, actions(close)));
    backdrop.append(dialog);
    backdrop.addEventListener('click', (e) => { if (e.target === backdrop) close(); });
    document.addEventListener('keydown', onKey);
    document.body.append(backdrop);
    // The first field of its body takes the focus; a dialog with none (a confirmation) starts on its ×, the safe choice.
    (body.querySelector?.('textarea, input:not([type="hidden"]), select') ?? dialog.querySelector('button'))?.focus();
    // Tab past the last control comes back to the first, and Shift+Tab before the first goes to the last.
    function keepTab(e) {
        const stops = [...dialog.querySelectorAll(FOCUSABLE)].filter(n => !n.disabled && !n.hidden);
        if (stops.length === 0) return;
        const first = stops[0];
        const last = stops[stops.length - 1];
        if (e.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) {
            e.preventDefault();
            first.focus();
        }
    }
    return close;
}

let ids = 0;

/** An id no other element of the page has, for aria-describedby and its kin: ltc-1, ltc-2, …. */
export function uid() {
    ids += 1;
    return `ltc-${ids}`;
}

/** What Tab stops on inside a modal. */
const FOCUSABLE = 'a[href], button, input, select, textarea, summary, [tabindex]:not([tabindex="-1"])';

/**
 * Says a line to a screen reader without showing it: a polite live region, hidden from sight, added to the
 * page once.
 */
export function announce(text) {
    const region = announcer();
    region.textContent = '';
    region.textContent = String(text);
}

/** The announcer's live region, added to the page the first time it is asked for: a host mounts it early so it is listened to. */
export function announcer() {
    let region = document.querySelector('.ltc-announcer');
    if (!region) {
        region = el('div', { class: 'ltc-announcer ltc-visually-hidden', role: 'status', 'aria-live': 'polite' });
        document.body.append(region);
    }
    return region;
}

/** Where the docs are when the host names no other place: the product repository's docs, as released, one page per file. */
export const DOCS = 'https://github.com/HogansDesign/logictapcraft/blob/main/docs/{page}.md';

/**
 * The docs' address for a page ("reference/operators#criteria-notation"): the template's {page} slot
 * takes the page's path, and its #part follows the whole address. The template is the host's: DOCS by
 * default, '/docs/{page}' for docs it serves itself; false or null for no links (null answered).
 */
export function docsAt(template, page) {
    if (template === false || template === null) return null;
    if (typeof template !== 'string' || !template.includes('{page}')) {
        throw new Error(`Invalid docs address: ${JSON.stringify(template)} (an address with a {page} slot, such as "/docs/{page}", or false for none)`);
    }
    const [path, part] = page.split('#');
    return template.replace('{page}', path) + (part ? `#${part}` : '');
}

/** A heading with its docs link beside it, never inside it: el('h4', {}, text) alone when there is no link. */
export function titled(tag, text, link) {
    const heading = el(tag, {}, text);
    return link ? el('div', { class: 'ltc-titled' }, heading, link) : heading;
}

/**
 * A link to a docs page, opened in a new tab; null when the host wants no links. It says so: a ↗ for the eye,
 * and "(opens in a new tab)" for a screen reader.
 */
export function docsLink(template, page, text = 'Read more') {
    const href = docsAt(template, page);
    return href === null ? null : el('a', { class: 'ltc-docs-link', href, target: '_blank', rel: 'noopener' }, text,
        el('span', { class: 'ltc-new-tab', 'aria-hidden': 'true' }, ' ↗'),
        el('span', { class: 'ltc-visually-hidden' }, ' (opens in a new tab)'));
}
