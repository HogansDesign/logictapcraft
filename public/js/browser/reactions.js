// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The rules' reactions on the page: readonly, hide, remove and script. The only engine code that
 * touches the DOM, and the only place a rule's code runs: a `script` reaction, through new Function.
 * A `call` reaction names the host's handlers: the PHP engine runs it, so it is listed, not run here.
 * See docs/reference/reactions.md.
 */

/**
 * @param {object}   context
 * @param {Document} context.document  the page the reactions act on
 * @param {object}   context.log       a devLogger-shaped logger
 * @returns {{run: function(object[], object=): void}}  run(reactions, sources)
 */
export function createReactions({ document, log }) {
    /** Element ids from a reaction: an array as given, or comma-separated text. */
    function reactionIds(ids) {
        return Array.isArray(ids)
            ? ids
            : String(ids).split(',').map(id => id.trim()).filter(Boolean);
    }

    /**
     * The page element a reaction names, or null. A missing one is a WARN, not an error: nothing
     * failed, but the reaction did nothing, which is the usual answer to "why didn't it hide?".
     */
    function element(id, action) {
        const el = document.getElementById(id);
        // Fixed text: the action and the id (an author's) go in the context, never into the line itself.
        if (!el) log.warn('A reaction names an element that is not on the page; nothing done.', { action, id });
        return el;
    }

    /**
     * The element a reaction acts on: the named element itself (scope `self`), its parent (`parent`) or
     * the nearest <li> holding it, itself included (`closest_li`). Null, with a WARN, when there is none.
     */
    function scoped(id, scope, action) {
        const el = element(id, action);
        if (!el) return null;

        const target = scope === 'parent' ? el.parentElement
            : scope === 'closest_li' ? el.closest('li')
            : el;
        if (!target) {
            log.warn(scope === 'closest_li' ? 'A reaction\'s element has no enclosing <li>; nothing done.' : 'A reaction\'s element has no parent; nothing done.', { action, id, scope });
        }
        return target;
    }

    /** Input types the browser's own read-only applies to. */
    const TEXT_LIKE = ['text', 'search', 'url', 'tel', 'email', 'password', 'number',
        'date', 'month', 'week', 'time', 'datetime-local'];
    const FIELDS = 'input, select, textarea';

    /** Blockers shared by every locked field, so the same listener is never added twice. */
    const block = e => e.preventDefault();
    // Every key but Tab: the field can still be reached, and read, by the keyboard and a screen reader; it can't be changed.
    const blockKeys = e => { if (e.key !== 'Tab') e.preventDefault(); };

    /**
     * What each locked select or box held when it was locked. A change that comes some way no blocker sees (a touch
     * screen's own picker, a screen reader's adjust gesture, a script) is put back before the page hears of it.
     */
    const held = new WeakMap();
    /** A radio's locked group, itself included: choosing one lets go of another, so they are kept and put back together. */
    const lockedGroup = el => el.type !== 'radio' || el.name === '' ? [el]
        : [el, ...[...el.getRootNode().querySelectorAll('input[type="radio"]')].filter(r => r !== el && r.name === el.name && r.form === el.form && held.has(r))];
    const keep = el => {
        if (el.tagName === 'SELECT') held.set(el, [...el.options].map(o => o.selected));
        else lockedGroup(el).forEach(box => held.set(box, box.checked));
    };
    const putBack = e => {
        const el = e.currentTarget;
        const was = held.get(el);
        if (Array.isArray(was)) [...el.options].forEach((o, i) => { o.selected = was[i] ?? false; });
        else lockedGroup(el).forEach(box => { box.checked = held.get(box); });
        e.stopImmediatePropagation();
    };
    const guard = el => {
        keep(el);
        // In the capture phase, so it runs before the page's own listeners on the field.
        el.addEventListener('input', putBack, true);
        el.addEventListener('change', putBack, true);
    };

    /** What the keyboard can reach, for a focus that would be lost with what a reaction hides or removes. */
    const FOCUSABLE = 'a[href], button, input, select, textarea, summary, [tabindex]:not([tabindex="-1"])';

    /** True unless the element, or one around it, is hidden: by the hidden attribute or by a reaction's display: none. */
    function shown(node) {
        for (let n = node; n && n.nodeType === 1; n = n.parentElement) {
            if (n.hidden || n.style.display === 'none') return false;
        }
        return true;
    }

    /**
     * Before a reaction hides or removes the element holding the focus, the focus moves to the nearest control
     * before it in the page (else after it), so a keyboard or a screen reader keeps its place.
     */
    function moveFocusFrom(target) {
        const at = document.activeElement;
        if (!at || at === document.body || !target.contains(at)) return;
        const outside = [...document.querySelectorAll(FOCUSABLE)].filter(n => !target.contains(n) && !n.disabled && shown(n));
        const before = outside.filter(n => n.compareDocumentPosition(target) & 4 /* target follows n */);
        const next = before.at(-1) ?? outside.find(n => target.compareDocumentPosition(n) & 4);
        if (next) next.focus();
        else at.blur();
    }

    /**
     * Locks one field and marks it `logictapcraft-readonly` and `aria-readonly`. A field already marked is left as it is, so
     * a rule that fires again adds nothing. Answers false for a field the reaction cannot lock.
     */
    function lock(el) {
        if (el.classList.contains('logictapcraft-readonly')) return true;
        const tag = el.tagName;
        const type = el.type;

        if ((tag === 'INPUT' && TEXT_LIKE.includes(type)) || tag === 'TEXTAREA') {
            el.readOnly = true;
        } else if (tag === 'SELECT') {
            el.addEventListener('mousedown', block);
            el.addEventListener('keydown', blockKeys);
            guard(el);
        } else if (tag === 'INPUT' && ['checkbox', 'radio'].includes(type)) {
            el.addEventListener('click', block);
            el.addEventListener('keydown', blockKeys);
            guard(el);
        } else {
            return false;
        }
        el.classList.add('logictapcraft-readonly');
        // Said to a screen reader too: a select or a box that refuses a change is otherwise silent about why.
        el.setAttribute('aria-readonly', 'true');
        return true;
    }

    /**
     * Each element a page reaction names, handed to `act` with its id and scope. One that throws is logged and the
     * rest still run: the verdict is reached before any reaction, and nothing here may take it back.
     */
    function onEach(action, reactionList, act) {
        reactionList.forEach(({ ids, scope = 'self' }) => {
            reactionIds(ids).forEach(id => {
                try {
                    const target = scoped(id, scope, action);
                    if (target) act(target, id, scope);
                } catch (err) {
                    log.error('A page reaction failed; the verdict stands.', { action, id, err });
                }
            });
        });
    }

    const logicTapcraftActionHandlers = {
        remove(reactionList) {
            onEach('remove', reactionList, target => {
                moveFocusFrom(target);
                target.remove();
            });
        },
        hide(reactionList) {
            onEach('hide', reactionList, target => {
                moveFocusFrom(target);
                target.style.display = 'none';
            });
        },
        /**
         * Locks the field the reaction names or, when its scope is a container, every field inside
         * it. A field it cannot lock (a file, range, color or button input) is a WARN naming it.
         */
        readonly(reactionList) {
            onEach('readonly', reactionList, (target, id, scope) => {
                const fields = target.matches(FIELDS) ? [target] : [...target.querySelectorAll(FIELDS)];
                if (fields.length === 0) {
                    log.warn('A readonly reaction\'s element holds no input, select or textarea; nothing done.', { id, scope });
                }
                fields.forEach(field => {
                    if (field.type === 'hidden' || lock(field)) return;
                    log.warn('A readonly reaction found an input that cannot be made read-only; nothing done.', { id: field.id || id, type: field.type });
                });
            });
        },
        /**
         * Runs each reaction's one script, stored base64. A script that is not base64 is not run as it
         * stands: the reaction is skipped with an error. One that throws is logged; the others still run.
         */
        script(reactionList, sources) {
            // A copy, so a script can't change what the rules read. Data that can't be copied is passed as is.
            let copy;
            try { copy = structuredClone(sources); } catch { copy = sources; }

            reactionList.forEach(({ ids }) => {
                let code;
                try {
                    code = atob(ids[0]);
                } catch {
                    log.debug("'script' reaction: the text that is not base64:", { ids });
                    log.error("'script' reaction: the script is not base64; it was not run.");
                    return;
                }

                log.debug("'script' reaction running its script", { code });
                try {
                    // The script sees one variable from the engine: `sources`, a copy of the data the
                    // rules read. Everything else it reaches through the page, as any page script does.
                    const fn = new Function('sources', code);
                    fn(copy);
                } catch (err) {
                    log.error("'script' reaction: the script failed", { err });
                }
            });
        },
        /** A call names the host's handlers, which run on the server: listed in the result, never run here. */
        call(reactionList) {
            log.debug("'call' reaction: the host runs it; nothing to do on the page.", { reactionList });
        }
    };

    /** Groups reactions by action and runs each group through its handler. */
    function run(reactions = [], sources = {}) {
        log.debug('Reactions to run:', { reactions });
        const actionsToRun = {};

        reactions.forEach(reaction => {
            const action = reaction.action;

            if (!action) {
                log.debug('Reaction is missing an action:', { reaction });
                log.error('Reaction is missing an action; it was not run.', { sequence: reaction?.sequence ?? null });
                return;
            }
            if (!actionsToRun[action]) {
                actionsToRun[action] = [];
            }
            actionsToRun[action].push(reaction);
        });

        Object.entries(actionsToRun).forEach(([actionName, reactionsForAction]) => {
            const handler = logicTapcraftActionHandlers[actionName];

            if (typeof handler === 'function') {
                handler(reactionsForAction, sources);
            } else {
                log.error('No handler for reaction action', { actionName });
            }
        });
    }

    return { run };
}
