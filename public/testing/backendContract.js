// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The backend check: holds your backend, through your transport, to the contract the JS engine reads it
 * by. Run it in the browser's console, on a page that can reach your backend, or from any test runner:
 *
 *     import { checkBackend, formatReport } from '/logictapcraft/testing/backendContract.js';
 *     const report = await checkBackend({
 *         transport,                                           // yours, as you pass it to createLogicTapcraft()
 *         source: { name: 'lender', answered: 'copperleaf', other: 'westmark', noRecord: 'nowhere', refused: '../copperleaf' },
 *         ruleStore: true,                                     // the check's rules are in your store; false: it serves no Tap Rules
 *     });
 *     console.log(formatReport(report));
 *
 * Data sources (action fetch_requested_data_source), for the source you name: a record is answered
 * {success: true, data} and the data is JSON holding it; another record is another answer; a request
 * with no record is no_record; a refusal carries a reason LogicTapcraft knows (SOURCE_REASONS) and its
 * text; a source the backend has not registered is not_found. Tap Rules (action get_tap_rules), once the
 * check's rules (rule-store-check.json, beside this file) are in your store: KIT · STORE reads back
 * through Rule.js exactly as written, and (type, area) is matched exactly; or, for a backend that serves
 * no Tap Rules (ruleStore: false), asking it for one is refused. Every option is required and every
 * check runs: nothing skips. Nothing here needs Node or a test runner.
 */

import Rule from '../js/Rule.js';
import { LogicTapcraftError } from '../js/engine/errors.js';
import { SOURCE_REASONS, createDataLoader } from '../js/browser/DataLoader.js';
import { DEFAULT_TIMEOUT } from '../js/browser/timedTransport.js';

/** The check's rules. */
export const RULE_STORE_CHECK = new URL('./rule-store-check.json', import.meta.url);

/** A source name no backend registers: asking for it must be refused as not_found. */
export const UNKNOWN_SOURCE = 'logictapcraft-kit-no-such-source';

const TYPE = 'KIT';
const AREA = 'STORE';
const nothing = () => {};
const QUIET = Object.freeze({ debug: nothing, info: nothing, warn: nothing, error: nothing });

class Failed extends Error {}

const fail = (message) => { throw new Failed(message); };
const shown = (value) => { try { return JSON.stringify(value); } catch { return String(value); } };

/**
 * One call through the transport, as the engine makes it. Resolves how it was answered: through
 * onSuccess (`body` the answer), through onError (`body` the envelope an HTTP error carries, if any), a
 * throw, or no answer in time.
 */
function call(transport, payload, timeout) {
    return new Promise((resolve) => {
        let done = false;
        const timer = setTimeout(() => finish({ via: 'timeout' }), timeout);
        function finish(answer) {
            if (!done) {
                done = true;
                clearTimeout(timer);
                resolve(answer);
            }
        }
        try {
            transport(JSON.stringify(payload), (body) => finish({ via: 'success', body }), (err) => finish({ via: 'error', body: err?.responseJSON, err }));
        } catch (err) {
            finish({ via: 'threw', err });
        }
    });
}

/** What an answer that should be a refusal says: its envelope, from a 200's body or an HTTP error's. */
function refusalOf(answer, what) {
    if (answer.via === 'timeout') fail(`${what}: the transport gave no answer in time.`);
    if (answer.via === 'threw') fail(`${what}: the transport threw (${answer.err?.message ?? answer.err}).`);
    const body = answer.body;
    if (answer.via === 'success' && body?.success === true) fail(`${what}: answered success, with ${shown(body.data)}.`);
    if (body === undefined || body === null || typeof body !== 'object') {
        fail(`${what}: the refusal carries no envelope ({success: false, error, error_code}) in its body${answer.via === 'error' ? ' (an HTTP error\'s responseJSON)' : ''}.`);
    }
    if (body.success !== false) fail(`${what}: a refusal is {success: false, …}; it answered ${shown(body)}.`);
    return body;
}

/** The data of an answer that should be a success. */
function dataOf(answer, what) {
    if (answer.via === 'timeout') fail(`${what}: the transport gave no answer in time.`);
    if (answer.via === 'threw') fail(`${what}: the transport threw (${answer.err?.message ?? answer.err}).`);
    if (answer.via === 'error') fail(`${what}: the transport failed${answer.body ? `, answering ${shown(answer.body)}` : ''}.`);
    if (answer.body?.success !== true) fail(`${what}: the answer is {success: true, data}; it was ${shown(answer.body)}.`);
    return answer.body.data;
}

/**
 * Whether a value is JSON as the engine holds a source to: text, a finite number, true or false, null,
 * and lists and plain objects of them. NaN, Infinity, undefined, a function or a class instance is not
 * (JSON.stringify would quietly turn some of them into null).
 */
function isJson(value) {
    if (value === null || typeof value === 'string' || typeof value === 'boolean') return true;
    if (typeof value === 'number') return Number.isFinite(value);
    if (Array.isArray(value)) return value.every(isJson);
    if (typeof value === 'object') {
        const proto = Object.getPrototypeOf(value);
        return (proto === Object.prototype || proto === null) && Object.values(value).every(isJson);
    }
    return false;
}

/** JSON with object keys sorted: a value of another type, or text that differs at all, shows. */
function canonical(value) {
    const walk = (v) => Array.isArray(v) ? v.map(walk)
        : v !== null && typeof v === 'object' ? Object.fromEntries(Object.keys(v).sort().map(k => [k, walk(v[k])])) : v;
    return JSON.stringify(walk(value));
}

const FIELDS = ['active', 'type', 'area', 'sequence', 'target', 'operator_name', 'criteria', 'sub_rule', 'on_fail', 'on_pass', 'reaction', 'pass', 'fail', 'warn', 'description', 'tags'];

/** The row as Rule.js reads it, or a failed check saying why it refuses it. */
function asRule(row, which) {
    try {
        return Rule.fromObject(row);
    } catch (err) {
        return fail(`${which} reads as a row LogicTapcraft refuses: ${err.message}`);
    }
}

async function aRecordIsAnsweredAsJson({ transport, source, timeout, loader }) {
    const data = dataOf(await call(transport, { action: 'fetch_requested_data_source', dataset_name: source.name, foreign_key: source.answered, ...source.params }, timeout),
        `${source.name} for ${shown(source.answered)}`);
    if (!isJson(data)) fail(`${source.name}: its data is not JSON (a function, undefined, NaN or a class instance in it): ${shown(data)}.`);
    if (data === null || typeof data !== 'object' || Object.keys(data).length === 0) fail(`${source.name}: the answer to a request with a record holds the record; it was ${shown(data)}.`);
    const loaded = await loader().fetch(source.name, source.answered, { params: source.params, cache: false });
    if (canonical(loaded) !== canonical(data)) fail(`${source.name}: the DataLoader read ${shown(loaded)}, not the answer.`);
}

async function anotherRecordIsAnotherAnswer({ transport, source, timeout }) {
    const ask = async (key) => dataOf(await call(transport, { action: 'fetch_requested_data_source', dataset_name: source.name, foreign_key: key, ...source.params }, timeout), `${source.name} for ${shown(key)}`);
    const [one, other] = [await ask(source.answered), await ask(source.other)];
    if (canonical(one) === canonical(other)) fail(`${source.name}: ${shown(source.answered)} and ${shown(source.other)} answered the same; each key is its own record.`);
}

async function aRequestWithNoRecordIsNoRecord({ transport, source, timeout, loader }) {
    const body = refusalOf(await call(transport, { action: 'fetch_requested_data_source', dataset_name: source.name, foreign_key: source.noRecord, ...source.params }, timeout),
        `${source.name} for ${shown(source.noRecord)}`);
    if (body.error_code !== undefined && body.error_code !== null && body.error_code !== 'no_record') {
        fail(`${source.name}: no record is refused as no_record; it was ${shown(body.error_code)}.`);
    }
    const loaded = await loader().fetch(source.name, source.noRecord, { params: source.params, cache: false }).catch(err => fail(`${source.name}: the DataLoader rejected (${err.reason ?? err.message}) where no record resolves null.`));
    if (loaded !== null) fail(`${source.name}: the DataLoader resolved ${shown(loaded)} where no record resolves null.`);
}

async function aRefusalSaysWhy({ transport, source, timeout, loader }) {
    const body = refusalOf(await call(transport, { action: 'fetch_requested_data_source', dataset_name: source.name, foreign_key: source.refused, ...source.params }, timeout),
        `${source.name} for ${shown(source.refused)}`);
    if (!SOURCE_REASONS.includes(body.error_code) || body.error_code === 'no_record') {
        fail(`${source.name}: a refusal's error_code is one of ${SOURCE_REASONS.filter(r => r !== 'no_record').join(', ')}; it was ${shown(body.error_code)}. Any other is shown only with debug on.`);
    }
    if (typeof body.error !== 'string' || body.error.trim() === '') fail(`${source.name}: a refusal says why in error, a plain sentence; it was ${shown(body.error)}.`);
    const reason = await loader().fetch(source.name, source.refused, { params: source.params, cache: false }).then(() => null, err => err.reason ?? null);
    if (reason !== body.error_code) fail(`${source.name}: the DataLoader read the refusal as ${shown(reason)}, not ${body.error_code}.`);
}

async function anUnknownSourceIsNotFound({ transport, source, timeout }) {
    const body = refusalOf(await call(transport, { action: 'fetch_requested_data_source', dataset_name: UNKNOWN_SOURCE, foreign_key: source.answered }, timeout),
        `the unregistered source ${UNKNOWN_SOURCE}`);
    if (body.error_code !== 'not_found') fail(`A source your backend has not registered is refused as not_found; it was ${shown(body.error_code)}.`);
}

async function theKitsRulesReadBackAsWritten({ transport, timeout, rules }) {
    const rows = dataOf(await call(transport, { action: 'get_tap_rules', type: TYPE, area: AREA }, timeout), `the Tap Rules ${TYPE} · ${AREA}`);
    if (!Array.isArray(rows)) fail(`The Tap Rules ${TYPE} · ${AREA} are a list of rows; they were ${shown(rows)}.`);
    const written = new Map((await rules()).rules.map(row => [Number(row.sequence), row]));
    const read = new Map();
    for (const row of rows) {
        const rule = asRule(row, `A row of ${TYPE} · ${AREA}`);
        if (read.has(rule.sequence)) fail(`Rule ${rule.sequence} is in the set twice.`);
        if (!written.has(rule.sequence)) fail(`Rule ${rule.sequence} is not one of the check's rules: the store held more than they were.`);
        read.set(rule.sequence, rule);
    }
    for (const [sequence, row] of written) {
        const expected = asRule({ id: 0, ...row }, `The check's rule ${sequence}`);
        const actual = read.get(sequence);
        if (actual === undefined) {
            if (Number(row.active) === 1) fail(`Rule ${sequence} (${row.description}) is not in the set: load the check's rules into your store first.`);
            continue;
        }
        for (const field of FIELDS) {
            if (canonical(actual[field]) !== canonical(expected[field])) {
                fail(`Rule ${sequence} (${row.description}): its ${field} reads back ${shown(actual[field])}, not ${shown(expected[field])}.`);
            }
        }
    }
}

async function aTapsRulesAreMatchedExactly({ transport, timeout, rules }) {
    for (const [type, area] of (await rules()).probes) {
        const rows = dataOf(await call(transport, { action: 'get_tap_rules', type, area }, timeout), `the Tap Rules ${shown([type, area])}`);
        if (!Array.isArray(rows) || rows.length !== 0) {
            fail(`A tap's rules are matched exactly, byte for byte: ${shown([type, area])} is not ${shown([TYPE, AREA])}, so it holds no rules; it answered ${shown(rows)}. A case- or accent-insensitive comparison (a database's default collation) breaks it.`);
        }
    }
}

async function aBackendWithNoTapRulesRefusesThem({ transport, timeout }) {
    const answer = await call(transport, { action: 'get_tap_rules', type: TYPE, area: AREA }, timeout);
    if (answer.via === 'success' && answer.body?.success === true) {
        fail(`ruleStore: false says your backend serves no Tap Rules, but it answered ${TYPE} · ${AREA} with ${shown(answer.body.data)}: load the check's rules and give ruleStore: true.`);
    }
    if (answer.via === 'timeout') fail(`The Tap Rules ${TYPE} · ${AREA}: the transport gave no answer in time; a backend that serves no Tap Rules refuses them.`);
}

const SOURCE_CHECKS = [aRecordIsAnsweredAsJson, anotherRecordIsAnotherAnswer, aRequestWithNoRecordIsNoRecord, aRefusalSaysWhy, anUnknownSourceIsNotFound];
const RULE_CHECKS = [theKitsRulesReadBackAsWritten, aTapsRulesAreMatchedExactly];
const NO_RULE_CHECKS = [aBackendWithNoTapRulesRefusesThem];

/** The checks, by name, in the order they run: the source's, then the Tap Rules' (ruleStore: true) or the one for a backend that serves none (false). */
export const CHECKS = Object.freeze({
    source: Object.freeze(SOURCE_CHECKS.map(check => check.name)),
    ruleStore: Object.freeze(RULE_CHECKS.map(check => check.name)),
    noTapRules: Object.freeze(NO_RULE_CHECKS.map(check => check.name)),
});

/** The keys a source is given by, every one required. */
const SOURCE_KEYS = ['name', 'answered', 'other', 'noRecord', 'refused'];

/**
 * Runs every check. Resolves {ok, checks: [{check, status: 'pass' | 'fail', message}]}: ok when every
 * check passed. Never rejects for what your backend answers; throws at once for an option it is not
 * given or cannot run on, naming it.
 *
 * @param {object}   options
 * @param {function} options.transport   (payloadJson, onSuccess, onError, signal): yours, as createLogicTapcraft() takes it
 * @param {object}   options.source      {name, answered, other, noRecord, refused, params?}: one of your data sources,
 *                                       a key it has a record for, another with its own, a well-formed key with
 *                                       none, and one it refuses (malformed, or not this caller's)
 * @param {boolean}  options.ruleStore   true: the check's rules are in your store; false: your backend serves no Tap Rules
 * @param {function} [options.read]      () => the check's rules file, parsed (default: fetched from beside this file)
 * @param {number}   [options.timeout]   milliseconds to wait for each answer (default 10000, the engine's own)
 */
export async function checkBackend({ transport, source, ruleStore, read, timeout = DEFAULT_TIMEOUT } = {}) {
    if (typeof transport !== 'function') throw new LogicTapcraftError('checkBackend: give transport, (payloadJson, onSuccess, onError), as createLogicTapcraft() takes it.');
    if (source === null || typeof source !== 'object') {
        throw new LogicTapcraftError('checkBackend: give source, {name, answered, other, noRecord, refused}: one of your data sources and the keys to ask it.');
    }
    const missing = SOURCE_KEYS.filter(key => source[key] === undefined);
    if (missing.length > 0) throw new LogicTapcraftError(`checkBackend: source needs ${missing.join(', ')}: every key is required (${SOURCE_KEYS.join(', ')}).`);
    if (typeof source.name !== 'string' || source.name === '') throw new LogicTapcraftError('checkBackend: source.name is the name your backend registers the source by.');
    if (typeof ruleStore !== 'boolean') {
        throw new LogicTapcraftError('checkBackend: give ruleStore: true once the check\'s rules are in your store, or false when your backend serves no Tap Rules.');
    }
    let file = null;
    const rules = async () => file ??= await (read ?? (async () => (await fetch(RULE_STORE_CHECK)).json()))();
    const context = { transport, source: { params: {}, ...source }, timeout, rules, loader: () => createDataLoader({ transport, log: QUIET }) };
    const checks = [];
    for (const check of [...SOURCE_CHECKS, ...(ruleStore ? RULE_CHECKS : NO_RULE_CHECKS)]) {
        try {
            await check(context);
            checks.push({ check: check.name, status: 'pass', message: '' });
        } catch (err) {
            checks.push({ check: check.name, status: 'fail', message: err instanceof Failed ? err.message : `The check itself failed: ${err?.message ?? err}` });
        }
    }
    return { ok: checks.every(c => c.status === 'pass'), checks };
}

/** The report as lines to print: each check, then the verdict. */
export function formatReport({ ok, checks }) {
    const mark = { pass: '✔', fail: '✘' };
    const failed = checks.filter(c => c.status === 'fail').length;
    return [
        ...checks.map(c => `${mark[c.status]} ${c.check}${c.message ? `: ${c.message}` : ''}`),
        ok ? `BACKEND CONTRACT OK (${checks.length} of ${checks.length} passed)` : `BACKEND CONTRACT FAILED: ${failed} of ${checks.length} checks`,
    ].join('\n');
}
