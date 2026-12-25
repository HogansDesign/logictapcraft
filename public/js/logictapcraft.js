// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * LogicTapcraft in the browser: the one way in.
 *
 *   import { createLogicTapcraft } from '/logictapcraft/js/logictapcraft.js';
 *
 *   const logicTapcraft = createLogicTapcraft({
 *       rules: async (type, area) => myRules(type, area),   // where Tap Rules come from
 *   });
 *   const result = await logicTapcraft.evaluate('FORM_LOAD', 'TIME_OFF_REQUEST', { request, policy });
 *
 * The host adapter says where rules and data come from, so the engine reads no globals:
 *   - rules      async (type, area) => rules (rows or Rule objects; a row Rule refuses drops out
 *                of the set alone, named in engine_error). Without it, the shipped
 *                RuleManager asks the host's backend through `transport`;
 *   - transport  (payloadJson, onSuccess, onError, signal): the host's backend call (abort it when signal fires: the engine's timeout), for RuleManager and
 *                DataLoader (docs/reference/js-engine.md, Transport);
 *   - logger     devLogger-shaped (debug, info, warn, error); the default is devLogger;
 *   - now        () => Date, the current moment ("today" is its UTC date);
 *   - document   the page the rules' reactions act on (the default: the current page, if any);
 *   - config     the host's LogicTapcraft configuration for this environment (templates/
 *                logictapcraft.config.js.dist): read once here and frozen. `logLevels` switches the
 *                logger's levels on; `debug` (left out: false) lets detail through (debugGate()); `hits` (left out:
 *                false) records each run through `transport` (recordHits()). An unknown key or a bad value throws, naming it;
 *   - clock      () => milliseconds, as performance.now() counts them: the runs' and the rules' times (hits).
 *
 * Every data source must be JSON: null, booleans, finite numbers, text, arrays and plain objects.
 * evaluate() never rejects: Tap Rules that can't be loaded or evaluated are a result with
 * engine_error, the same shape a verdict has (docs/reference/results-and-failure-semantics.md). A
 * source that can't be had (load() found no record, the backend is down, the data is not JSON) takes
 * out only the rules that read it, each named in engine_error; the rest of the set still applies.
 */
import devLogger, { createDevLogger, LEVELS } from './DevLogger.js';
import Rule from './Rule.js';
import { failureDetail, LogicTapcraftError } from './engine/errors.js';
import { engineUnevaluated } from './engine/conclusion.js';
import { evaluateTapRules, MOST_US } from './engine/evaluate.js';
import { jsonCopy } from './engine/values.js';
import { createReactions } from './browser/reactions.js';
import { createRuleManager } from './browser/RuleManager.js';
import { checkSourceName, createDataLoader } from './browser/DataLoader.js';
import { DEFAULT_TIMEOUT, timedTransport } from './browser/timedTransport.js';
import { createFileRuleSource } from './browser/FileRuleSource.js';
import { readEndpoints } from './endpoints.js';
import { debugGate } from './engine/debugGate.js';

export { Rule, devLogger, createDevLogger, createFileRuleSource };

/**
 * @param {object}   [host]
 * @param {function} [host.rules]      async (type, area) => rules
 * @param {function} [host.transport]  (payloadJson, onSuccess, onError, signal) => void
 * @param {object}   [host.logger]
 * @param {function} [host.now]
 * @param {Document} [host.document]
 * @param {object}   [host.config]
 * @param {function} [host.clock]
 */
export function createLogicTapcraft({
    rules,
    transport,
    logger = devLogger,
    now = () => new Date(),
    document = globalThis.document,
    config,
    clock = () => performance.now(),
} = {}) {
    const settings = readConfig(config, logger);
    if (settings.hits === true && !transport) {
        throw new LogicTapcraftError('LogicTapcraft config hits is true, but there is no transport to record through: pass transport to createLogicTapcraft()');
    }
    if (settings.logLevels !== undefined) logger.setLevel(...settings.logLevels);
    // The config's debug (off when left out): off, no DEBUG line and no error's own text reaches the
    // logger, and engine_error says a foreign error's fixed fallback, never its message.
    const debug = settings.debug === true;
    const log = debugGate(logger, debug);
    // Every backend request is bounded by the config's timeout: one with no answer fails as fetch_failed.
    const backend = transport ? timedTransport(transport, settings.timeout ?? DEFAULT_TIMEOUT) : null;
    const ruleManager = backend ? createRuleManager({ transport: backend, log }) : null;
    const dataLoader = backend ? createDataLoader({ transport: backend, log }) : null;
    const reactions = document ? createReactions({ document, log }) : null;
    const tapRules = rules ?? (ruleManager ? ruleManager.getTapRules : null);

    // Rule hits: each run sent through the backend, while it answers. A backend that says hits are off (HITS_OFF)
    // is told once, and no run is sent again.
    let recording = settings.hits === true;

    let dataSources = {};
    // Source name => { reason, criteria }: what load() could not fetch, until it is loaded or set.
    let unavailable = {};

    /** The one result for "could not evaluate": success stays true, engine_error says why. */
    const unevaluated = (reason, where) => engineUnevaluated(reason, log, where);

    /**
     * Evaluates the Tap Rules for (type, area) against the data sources (`sources`, merged over any
     * already set) and fires the reactions its outcome triggers. Always resolves with one shape.
     */
    function evaluate(type, area, sources) {
        return evaluateFrom(tapRules, type, area, sources);
    }

    /** evaluate(), with the rules from `getRules` (async (type, area) => rules). */
    async function evaluateFrom(getRules, type, area, sources) {
        const started = clock();
        try {
            if (sources !== undefined) setDataSources(sources);
            // The data as it is now, held to JSON: a source that is not is unavailable to this run, and
            // an evaluation still in flight never reads data set after it began.
            const { data, refused } = snapshot(dataSources);
            const missing = { ...unavailable, ...refused };
            if (!getRules) {
                throw new LogicTapcraftError('LogicTapcraft has nowhere to get rules from: pass `rules` or `transport` to createLogicTapcraft().');
            }
            const given = await getRules(type, area);
            if (!Array.isArray(given)) {
                // Its kind, never its content: the text is ours, shown whatever debug says.
                const kind = given === null ? 'null' : Array.isArray(given) ? 'a list' : typeof given === 'object' ? 'an object' : `a ${typeof given}`;
                throw new LogicTapcraftError(`the Tap Rules are ${kind}, not a list of rules`);
            }
            // Each row is read through Rule as the engine reaches it: one Rule refuses drops out alone.
            log.debug('Tap Rules to evaluate:', { type, area, rules: given });

            const timings = recording ? {} : null;
            const result = evaluateTapRules(given, {
                type, area, now, log, debug, unavailable: missing, timings, clock,
                sources: () => data,
                react: (list) => {
                    if (reactions) reactions.run(list, data);
                    else log.debug('No page to react on; reactions skipped.', { reactions: list });
                },
            });
            if (timings) recordHits(type, area, result, started, timings);
            return result;
        } catch (err) {
            // The set named as the PHP port names it; only there is its cause in a log the caller can't see.
            return unevaluated(failureDetail(err, `Tap Rules ${type} · ${area} could not be loaded`, debug), { type, area });
        }
    }

    /**
     * Sends one run to the backend to be recorded (the transport's record_hits; the shipped httpTransport POSTs it to
     * endpoints.hits): the result as returned, its time from evaluate() and each parent rule's. Fire and forget: it
     * never delays or changes the result. A run the backend can't record is a WARN, the words the PHP engine logs. A
     * backend whose hits are off (HITS_OFF), or a transport with nowhere to send it (an error whose reason is
     * 'no_endpoint'), is told once, then no run is sent. Mirrors EvaluationController's record() in the PHP port.
     */
    function recordHits(type, area, result, started, timings) {
        const elapsed = Math.min(MOST_US, Math.max(0, Math.floor((clock() - started) * 1000)));
        const run = { action: 'record_hits', type, area, result, elapsed_us: elapsed, rule_elapsed_us: timings };
        const failed = (err) => {
            const off = err?.responseJSON?.error_code === 'HITS_OFF' ? 'hits_off' : err?.reason === 'no_endpoint' ? 'no_endpoint' : null;
            if (off) recording = false;
            log.warn('Rule hits could not be recorded; the verdict stands.', {
                type, area, ...(off ? { reason: off } : {}),
                message: off === 'hits_off' ? 'the backend\'s hits are off: no run is sent again'
                    : off === 'no_endpoint' ? 'the transport has nowhere to send a run: no run is sent again'
                        : failureDetail(err, 'the run could not be recorded', debug),
            });
        };
        try {
            backend(JSON.stringify(run), () => {}, failed);
        } catch (err) {
            failed(err);
        }
    }

    /**
     * Each data source checked as JSON and copied (jsonCopy), as the PHP port holds them
     * (DataSourceService::load(), LogicTapcraftService). A source that is not JSON is left out, and
     * listed in `refused` with the value it could not carry.
     */
    function snapshot(all) {
        const data = {};
        const refused = {};
        for (const name of Object.keys(all)) {
            try {
                Object.defineProperty(data, name, { value: jsonCopy(all[name], name), enumerable: true, writable: true, configurable: true });
            } catch (err) {
                // Our own refusal says what is not JSON; a foreign error (a getter or a proxy that throws
                // while the source is read) keeps its text for debug on only, as failureDetail() does.
                const problem = failureDetail(err, `${name} could not be read as JSON`, debug);
                log.error('A data source is not JSON: the rules that read it drop out; the rest of the set still applies.', { source: name, problem });
                refused[name] = { reason: 'invalid_data_format', detail: problem, criteria: loadedWith[name] ?? null };
            }
        }
        return { data, refused };
    }

    /** Merges data sources into the set the rules read from; a source set is available again. */
    function setDataSources(sources) {
        if (typeof sources !== 'object' || sources === null) {
            throw new LogicTapcraftError("setDataSources() requires a valid object.");
        }
        for (const name of Object.keys(sources)) available(name);
        dataSources = { ...dataSources, ...sources };
    }

    function addDataSource(key, value) {
        checkSourceName(key);
        available(key);
        dataSources[key] = value;
    }

    // Source name => the criteria load() fetched it with, for the message of a rule that reads it.
    // With no prototype, so a source named "constructor" that was never loaded has none.
    const loadedWith = Object.create(null);
    // Source name => the ticket of its newest load() still waiting: only that one's answer is kept.
    const pending = new Map();

    /** A source set, loaded or added: available, and any load() of it still waiting is now stale. */
    function available(name) {
        delete unavailable[name];
        delete loadedWith[name];
        pending.delete(name);
    }

    /**
     * Fetches a data source through the backend (DataLoader) and adds it under its name. Resolves its
     * data, or null when it can't be had: a backend with no record for it (no_record), a backend that
     * refuses it (its error_code, e.g. not_authorized, its message kept as the detail), or a transport
     * that fails (fetch_failed, or the `reason` its error carries). Then the rules that read it drop
     * out of every evaluation, named in engine_error, until it is loaded or set; the rest still apply.
     * Only the newest answer for a source is kept: a load() that answers after a newer load() of it, or
     * after it was set, resolves its own answer and leaves the engine's data as the newer one made it.
     */
    async function load(sourceName, foreignKey, options = {}) {
        if (!dataLoader) {
            throw new LogicTapcraftError('LogicTapcraft has no backend to load data from: pass `transport` to createLogicTapcraft().');
        }
        checkSourceName(sourceName);
        const criteria = { foreign_key: foreignKey, ...(options.params ?? {}) };
        // Criteria are JSON, as a source's answer is: refused here, before anything is asked, never sent
        // with Infinity written null nor echoed in a result. The PHP port's POST /evaluate says the same.
        try {
            jsonCopy(criteria, `load.${sourceName}`);
        } catch (err) {
            throw new LogicTapcraftError(`${err.message}.`);
        }
        const ticket = {};
        pending.set(sourceName, ticket);
        const stale = () => {
            if (pending.get(sourceName) === ticket) return false;
            log.debug('A data source answered after a newer load or set; its answer is not kept.', { source: sourceName, criteria });
            return true;
        };
        let data;
        try {
            data = await dataLoader.fetch(sourceName, foreignKey, options);
        } catch (err) {
            if (stale()) return null;
            // A refusal's text is the backend's detail: kept when it is LogicTapcraft's own (a LogicTapcraftError,
            // a reason in SOURCE_REASONS), else only with debug on, as failureDetail() keeps foreign text.
            const ours = err instanceof LogicTapcraftError;
            return cannotLoad(sourceName, typeof err?.reason === 'string' ? err.reason : 'fetch_failed', criteria,
                failureDetail(err, 'the fetch failed', debug), typeof err?.detail === 'string' && (ours || debug) ? err.detail : null);
        }
        if (stale()) return data ?? null;
        if (data === null || data === undefined) {
            return cannotLoad(sourceName, 'no_record', criteria, 'the backend has no data for it');
        }
        addDataSource(sourceName, data);
        loadedWith[sourceName] = criteria;
        return data;
    }

    function cannotLoad(name, reason, criteria, why, detail = null) {
        pending.delete(name);
        delete dataSources[name];
        unavailable[name] = { reason, detail, criteria };
        loadedWith[name] = criteria;
        // What it was asked with (a record's key), why it failed and the backend's detail are data: DEBUG only.
        log.debug('A data source could not be loaded: what it was asked with.', { source: name, criteria, why, detail });
        // Fixed text, as the PHP port's line: the source and the reason (a backend's text) go in the context.
        log.error('A data source could not be loaded; the rules that read it drop out.', { source: name, reason });
        return null;
    }

    /**
     * Evaluates (type, area) against mock data and logs the result, with levels 1-5 and FOCUS switched
     * on: for designing rules in a page's console (they stay on afterwards). DEBUG lines reach the
     * logger only with the config's debug on; with it off, an INFO line says so. The data
     * defaults to window.testApplication.datasets (pass `undefined` to use it with options).
     *
     * `options.rules` (rows or Rule objects) is run in place of the area's stored set, in sequence
     * order as any set is: a draft can be tried before it goes live. Each row is read through Rule, as a
     * stored one is, and an inactive one is skipped, as in any evaluation: to try a rule that is switched
     * off, hand over a copy with `active: 1`.
     */
    function testEvaluation(type, area, datasets = globalThis.testApplication?.datasets, { rules: given } = {}) {
        if (!datasets || typeof datasets !== "object" || Object.keys(datasets).length === 0) {
            log.error("No test data: pass datasets, or set window.testApplication.datasets.");
            return Promise.resolve(undefined);
        }

        log.setLevel?.(1, 2, 3, 4, 5, 999);
        log.info(given === undefined ? "TEST MODE, WITH TEST DATA" : "TEST MODE, WITH TEST DATA AND THE RULES GIVEN");
        if (!debug) log.info('DEBUG lines (what each rule read and decided) need the config\'s debug: true; it is off.');

        const run = given === undefined
            ? evaluate(type, area, datasets)
            : evaluateFrom(async () => given, type, area, datasets);

        return run.then(result => {
            // Reported on its own line: a run that couldn't evaluate still answers success:true.
            if (result.engine_error) {
                log.error('Test Tap Rules NOT fully evaluated.', { engine_error: result.engine_error.message });
            }
            log.info('Test Tap Rules evaluated.', {
                type, area, success: result.success, conclusion_by: result.conclusion_by, rules: (result.evaluations || []).length,
            });
            return result;
        });
    }

    return {
        evaluate,
        setDataSources,
        addDataSource,
        getDataSources: () => dataSources,
        load,
        testEvaluation,
        // For a caller that fails BEFORE evaluating (loading data, reading the form), so it answers
        // with the same shape.
        unevaluated,
        ruleManager,
        dataLoader,
        // The configuration as read at instantiation, frozen.
        getConfig: () => settings,
    };
}

const CONFIG_KEYS = ['logLevels', 'debug', 'timeout', 'endpoints', 'hits'];
const LEVEL_TEXT = Object.entries(LEVELS).map(([n, name]) => `${n} ${name}`).join(', ');

/** A DevLogger level, by number or name (any case), as setLevel() takes it. */
function isLevel(value) {
    if (typeof value === 'number') return LEVELS[value] !== undefined;
    if (typeof value === 'string') return Object.values(LEVELS).includes(value.toUpperCase());
    return false;
}

/**
 * The host's configuration, checked and frozen; {} when none is given. Nothing is defaulted or
 * repaired: an unknown key, a bad level, or logLevels on a logger with no setLevel() throws.
 */
function readConfig(config, log) {
    if (config === undefined) return Object.freeze({});
    if (config === null || typeof config !== 'object' || Array.isArray(config)) {
        throw new LogicTapcraftError(`Invalid LogicTapcraft config: ${JSON.stringify(config)} (an object, such as the one templates/logictapcraft.config.js.dist exports)`);
    }
    const unknown = Object.keys(config).filter(key => !CONFIG_KEYS.includes(key));
    if (unknown.length > 0) {
        throw new LogicTapcraftError(`Unknown LogicTapcraft config key: ${unknown.map(k => JSON.stringify(k)).join(', ')} (the keys are ${CONFIG_KEYS.join(', ')})`);
    }
    const settings = {};
    if (config.logLevels !== undefined) {
        const levels = config.logLevels;
        if (!Array.isArray(levels) || !levels.every(isLevel)) {
            throw new LogicTapcraftError(`Invalid LogicTapcraft config logLevels: ${JSON.stringify(levels)} (a list of levels: ${LEVEL_TEXT}; [] for none)`);
        }
        if (typeof log.setLevel !== 'function') {
            throw new LogicTapcraftError('LogicTapcraft config logLevels needs a logger with setLevel(): the logger given has none');
        }
        settings.logLevels = Object.freeze([...levels]);
    }
    if (config.debug !== undefined) {
        if (typeof config.debug !== 'boolean') {
            throw new LogicTapcraftError(`Invalid LogicTapcraft config debug: ${JSON.stringify(config.debug)} (true or false)`);
        }
        settings.debug = config.debug;
    }
    if (config.timeout !== undefined) {
        if (!Number.isInteger(config.timeout) || config.timeout <= 0) {
            throw new LogicTapcraftError(`Invalid LogicTapcraft config timeout: ${JSON.stringify(config.timeout)} (milliseconds, a whole number above 0)`);
        }
        settings.timeout = config.timeout;
    }
    if (config.hits !== undefined) {
        if (typeof config.hits !== 'boolean') {
            throw new LogicTapcraftError(`Invalid LogicTapcraft config hits: ${JSON.stringify(config.hits)} (true or false)`);
        }
        settings.hits = config.hits;
    }
    // Where the backend answers: data for the transport the host passes in (the engine fetches nothing).
    if (config.endpoints !== undefined) settings.endpoints = readEndpoints(config.endpoints);
    return Object.freeze(settings);
}