// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * STARTER CODE, the demo's own: a rule's message (its fail, warn or pass) shown on a page. Its author may use a little
 * HTML and name a value of the data; a slip in either can spoil a sentence, never the page around it.
 *
 *   const message = createMessages(document, () => sources);
 *   li.append(message.render('Ask <a href="#who">{{ person.reports_to }}</a>.'));
 *
 * | In the message                    | On the page                                                                  |
 * |-----------------------------------|------------------------------------------------------------------------------|
 * | <a href>, to #, a path or http(s) | a link, with no other attribute                                              |
 * | strong, b, em, i, code, br        | themselves, with no attribute                                                |
 * | script, style and other embeds    | nothing                                                                      |
 * | any other tag                     | its words alone; a tag left open ends with the message                       |
 * | {{ source.field }}                | the value, as text on one line and never as HTML, MOST characters at most;   |
 * |                                   | "(not given)" when it is missing, blank, or not text or a number             |
 */

const KEPT = new Set(['A', 'STRONG', 'B', 'EM', 'I', 'CODE', 'BR']);
const DROPPED = new Set(['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'NOSCRIPT', 'TEMPLATE', 'TITLE', 'TEXTAREA', 'SELECT', 'SVG', 'MATH']);
/** Where a link may go: a place on the page, a page of the site or a web address; never javascript: or data:. */
const SAFE = /^(#|\?|\.{0,2}\/|https?:\/\/)/i;
const NAMED = /\{\{\s*([\w.-]+)\s*\}\}/g;

/** The longest a value may be in a message. */
const MOST = 80;
const NOT_GIVEN = '(not given)';

/** A value as a message may show it. */
function valueWords(value) {
    if (typeof value !== 'string' && typeof value !== 'number') return NOT_GIVEN;
    const letters = [...String(value).replace(/\s+/g, ' ').trim()];
    if (letters.length === 0) return NOT_GIVEN;
    return letters.length > MOST ? `${letters.slice(0, MOST - 1).join('')}…` : letters.join('');
}

/**
 * @param {Document} doc
 * @param {(function(): object)|null} [data] the data sources a {{ path }} is read from; null leaves it as it is written
 * @param {{links?: boolean}} [options] links: false keeps a link's words alone, where there is nowhere to go
 * @returns {{render: function(string): DocumentFragment}}
 */
export function createMessages(doc, data = null, { links = true } = {}) {
    const read = (path) => path.split('.').reduce((v, part) => (v !== null && typeof v === 'object' && Object.hasOwn(v, part) ? v[part] : undefined), data());
    const fill = (text) => (data ? text.replace(NAMED, (_, path) => valueWords(read(path))) : text);

    /** The nodes a message may have, each made anew: nothing its author wrote is moved into the page. */
    function copy(from, to) {
        for (const node of from.childNodes) {
            if (node.nodeType === 3) to.append(fill(node.data));   // a text node
            if (node.nodeType !== 1) continue;
            const tag = node.tagName.toUpperCase();
            if (DROPPED.has(tag)) continue;
            const href = tag === 'A' ? (node.getAttribute('href') ?? '').trim() : null;
            if (!KEPT.has(tag) || (tag === 'A' && !(links && SAFE.test(href)))) {
                copy(node, to);
                continue;
            }
            const made = doc.createElement(tag);
            if (href !== null) made.setAttribute('href', href);
            copy(node, made);
            to.append(made);
        }
        return to;
    }

    function render(message) {
        // A template's contents are inert: nothing in them runs or loads.
        const template = doc.createElement('template');
        template.innerHTML = String(message ?? '');
        return copy(template.content, doc.createDocumentFragment());
    }
    return { render };
}
