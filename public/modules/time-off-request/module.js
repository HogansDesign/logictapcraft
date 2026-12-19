// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The Employee Time Off Request page module: a form guarded by its Tap Rules, mountable on any page.
 *
 *   import { mount } from '/logictapcraft/modules/time-off-request/module.js';
 *   const tor = await mount(el, { logicTapcraft, log, onResult });
 *   tor.run();        // load its data and evaluate now (it also runs on every change)
 *   tor.unmount();    // take the form away; no callback fires after it
 *
 * The module owns its page: the signed-in user, simulated by a "Signed in as" choice above the form
 * (page.user: in an app, the page knows who it is for; the form never asks), the form (page.html), its
 * rule definitions (rules.json, the set module.json names: the demo rules), its source chain
 * (module.json: the signed-in employee's record from page.user, then that office's policy and holidays;
 * the default start, three weeks on, moves past that office's holidays while it is untouched)
 * and when it evaluates (on mount, on every change, on Submit). The host owns where rules and data come from: it builds `logicTapcraft`
 * (createLogicTapcraft) with its rules (rules() here, or the same rules from its own store), its transport
 * and the document the reactions act on.
 *
 * onResult(run) is called after each evaluation with
 *   { result, request, page, keys, sources, submitted }
 * where keys and sources are each loader's key and what load() answered (null when it could not).
 *
 * The files beside this one are found from this module's own address, so the folder can be served
 * anywhere. Nothing from a rule or a data file is ever parsed as markup.
 */

const HERE = new URL('./', import.meta.url);

/** How long the form waits after a keystroke before it evaluates. */
const DEBOUNCE_MS = 120;

async function file(name, as) {
    const res = await fetch(new URL(name, HERE), { cache: 'no-store' });
    if (!res.ok) throw new Error(`time-off-request: ${name}: HTTP ${res.status}`);
    return as === 'text' ? res.text() : res.json();
}

/** The value at a dotted path, or undefined. */
function read(data, path) {
    let v = data;
    for (const part of String(path).split('.')) v = v !== null && typeof v === 'object' ? v[part] : undefined;
    return v;
}

const DAY_MS = 86400000;

/** The UTC date `days` after today's (YYYY-MM-DD): "today" is the UTC date, as it is in the engine. */
function isoDaysFromNow(days) {
    return new Date(Date.now() + days * DAY_MS).toISOString().slice(0, 10);
}

/** The first date from `day` (YYYY-MM-DD) on that `avoid` (a list of dates) does not hold, at most a year on. */
function firstDayOutside(day, avoid) {
    const taken = new Set(avoid.map(String));
    let t = Date.parse(`${day}T00:00:00Z`);
    for (let i = 0; i <= 366 && taken.has(new Date(t).toISOString().slice(0, 10)); i++) t += DAY_MS;
    return new Date(t).toISOString().slice(0, 10);
}

/** The module's stylesheet, linked once per document. */
function linkStyles(doc) {
    if (doc.querySelector('link[data-logictapcraft-module="time-off-request"]')) return;
    const link = doc.createElement('link');
    link.rel = 'stylesheet';
    link.href = new URL('module.css', HERE).href;
    link.dataset.logictapcraftModule = 'time-off-request';
    doc.head.append(link);
}

/** The definition and the markup, read once and shared by every mount. */
let files = null;
export function definition() {
    files ??= Promise.all([file('module.json'), file('page.html', 'text')]).catch((err) => { files = null; throw err; });
    return files.then(([def]) => def);
}

/** The module's rule definitions (rules.json), in editor form: { rules: [...] }, read fresh each call. */
export function rules() {
    return file('rules.json').then(json => json.rules);
}

/**
 * @param {Element}  el                  where the form goes; its contents are replaced
 * @param {object}   host
 * @param {object}   host.logicTapcraft    the host's engine (createLogicTapcraft), with a transport
 * @param {object}   [host.log]          a devLogger-shaped logger for the module's own lines
 * @param {function} [host.onResult]     (run) => void, after each evaluation
 * @returns {Promise<{definition: object, run: function, submit: function, unmount: function}>}
 */
export async function mount(el, { logicTapcraft, log = null, onResult = () => {} } = {}) {
    if (!el || typeof el.replaceChildren !== 'function') throw new Error('time-off-request: mount() needs an element');
    if (!logicTapcraft || typeof logicTapcraft.evaluate !== 'function' || typeof logicTapcraft.load !== 'function') {
        throw new Error('time-off-request: mount() needs { logicTapcraft } from createLogicTapcraft(), with a transport');
    }
    const def = await definition();
    const markup = (await files)[1];
    const doc = el.ownerDocument;

    linkStyles(doc);
    const template = doc.createElement('template');
    template.innerHTML = markup;
    el.replaceChildren(template.content.cloneNode(true));

    const form = el.querySelector('form');
    const user = el.querySelector('#fld_user');
    if (!user) throw new Error('time-off-request: page.html has no "Signed in as" choice (#fld_user)');
    user.value = def.user.default;
    const button = form.querySelector('button[type="submit"]');
    const outcome = form.querySelector('.tor-outcome');
    const said = el.querySelector('.tor-said');
    const formSource = def.sources.find(s => s.kind === 'form');
    form.style.setProperty('--c', formSource.color);

    // page.html and module.json must name the same fields: a field one has and the other lacks is a mistake.
    const names = def.fields.map(f => f.path.split('.').slice(1).join('.'));
    const missing = names.filter(n => !form.elements[n]);
    if (missing.length) throw new Error(`time-off-request: page.html has no field ${missing.map(n => `"${n}"`).join(', ')}`);

    // A default date that names what it avoids ("defaultAvoids": a path to a list of dates, such as
    // holidays.dates) moves past those dates once its sources load, while the field still holds it.
    const movable = {};
    for (const f of def.fields) {
        const name = f.path.split('.').slice(1).join('.');
        form.elements[name].value = f.defaultDaysFromToday !== undefined ? isoDaysFromNow(f.defaultDaysFromToday) : (f.default ?? '');
        if (f.defaultAvoids !== undefined) movable[name] = { avoids: f.defaultAvoids, value: form.elements[name].value };
    }

    const loaders = def.sources.filter(s => s.kind === 'loader');
    const { type, area } = def.tap;
    let mounted = true;
    let timer = null;
    let latest = 0;
    let queue = Promise.resolve();
    let shownBefore = null;

    const record = () => Object.fromEntries(names.map(n => [n, String(form.elements[n].value).trim()]));

    /**
     * One evaluation: each loader loaded by its key (read from the form or an earlier source), the
     * screen restored (a hide is one-way), then the Tap Rules. Runs one at a time, so one run's data
     * never lands in another's; a run asked for while another waits replaces it. A run that fails
     * rejects for its caller and is logged; the runs after it still run.
     */
    function run(submitted = false) {
        const id = ++latest;
        const done = queue.then(async () => {
            if (!mounted || (id !== latest && !submitted)) return null;
            const request = record();
            const page = { title: def.title, user: String(user.value) };
            const known = { request, page };
            const keys = {};
            const sources = {};
            for (const src of loaders) {
                const key = read(known, src.key);
                keys[src.name] = key === undefined || key === null ? '' : String(key);
                sources[src.name] = await logicTapcraft.load(src.name, keys[src.name]);
                known[src.name] = sources[src.name];
                if (!mounted) return null;
            }
            for (const [name, m] of Object.entries(movable)) {
                const avoid = read(known, m.avoids);
                if (request[name] !== m.value || !Array.isArray(avoid)) continue;
                m.value = firstDayOutside(m.value, avoid);
                form.elements[name].value = m.value;
                request[name] = m.value;
            }
            for (const elId of Object.keys(def.screen_elements)) {
                const node = doc.getElementById(elId);
                if (node && el.contains(node)) node.style.display = '';
            }
            const result = await logicTapcraft.evaluate(type, area, { page, request });
            if (!mounted) return null;
            log?.debug?.('time-off-request: evaluated', { keys, success: result.success });
            if (submitted) answer(result);
            else outcome.textContent = '';
            sayWhatChanged();
            const done = { result, request, page, keys, sources, submitted };
            onResult(done);
            return done;
        });
        queue = done.catch((err) => { log?.error?.('time-off-request: a run failed; the form still evaluates.', { err }); });
        return done;
    }
    /** A run the form starts itself (a change, Submit): its failure is logged, never left unhandled. */
    const runQuietly = (submitted = false) => { run(submitted).catch(() => {}); };

    /**
     * What a run showed or hid, said to a screen reader in module.json's words ("The Relationship field is shown."):
     * a reaction changes the page without a word, and a reader who cannot see it would miss the field that came.
     * Nothing is said on the first run, which only sets the page up.
     */
    function sayWhatChanged() {
        const shown = Object.fromEntries(Object.keys(def.screen_elements).map((id) => {
            const node = doc.getElementById(id);
            return [id, Boolean(node && el.contains(node) && node.style.display !== 'none')];
        }));
        const changed = shownBefore === null ? [] : Object.keys(shown).filter(id => shown[id] !== shownBefore[id]);
        shownBefore = shown;
        if (!said || changed.length === 0) return;
        const lines = changed.map(id => `${def.screen_elements[id]} is ${shown[id] ? 'shown' : 'hidden'}`).join('; ');
        said.textContent = `${lines.charAt(0).toUpperCase()}${lines.slice(1)}.`;
    }

    /** What Submit says on the form: stopped, or through with its warnings counted. */
    function answer(result) {
        if (result.success === false) {
            button.classList.remove('tor-shake');
            void button.offsetWidth;
            button.classList.add('tor-shake');
            outcome.className = 'tor-outcome is-stopped';
            outcome.textContent = result.conclusion_notice ?? 'Stopped.';
            return;
        }
        const n = (result.warnings || []).length;
        outcome.className = 'tor-outcome is-through';
        outcome.textContent = n ? `Submitted, with ${n} warning${n > 1 ? 's' : ''} noted.` : 'Submitted.';
    }

    const schedule = () => {
        clearTimeout(timer);
        timer = setTimeout(() => runQuietly(), DEBOUNCE_MS);
    };
    const onSubmit = (e) => {
        e.preventDefault();
        clearTimeout(timer);
        runQuietly(true);
    };
    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    form.addEventListener('submit', onSubmit);
    user.addEventListener('change', schedule);

    await run();

    return {
        definition: def,
        run: () => run(),
        submit: () => run(true),
        unmount() {
            mounted = false;
            clearTimeout(timer);
            form.removeEventListener('input', schedule);
            form.removeEventListener('change', schedule);
            form.removeEventListener('submit', onSubmit);
            user.removeEventListener('change', schedule);
            el.replaceChildren();
        },
    };
}

export default mount;
