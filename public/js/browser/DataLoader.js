// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * Data loader: fetches a named data source from the host's backend, for rules that read data the
 * page doesn't already hold (settings, limits, reference lists).
 *
 * Asks through the host's transport, transport(payloadJson, onSuccess, onError, signal), with
 *   { action: "fetch_requested_data_source", dataset_name, foreign_key, ...params }
 * and caches each answer (one promise per source, key and params) for the life of the page. Pass
 * { cache: false } for data that can change while the page is open.
 *
 * @param {object}   host
 * @param {function} host.transport  (payloadJson, onSuccess, onError, signal): the host's backend call; signal aborts it
 * @param {object}   host.log        a devLogger-shaped logger
 * @returns {{fetch: function(string, *, object=): Promise<*>, invalidateCache: function(): void}}
 */
import { LogicTapcraftError } from '../engine/errors.js';
import { jsonCopy } from '../engine/values.js';

/**
 * The reasons a data source's refusal carries when the package answers it (DataSourceException::REASONS,
 * through DataSourceController): a refusal with one of them is LogicTapcraft's own text, written to be shown.
 * The PHP port lists the same reasons, in the same order.
 */
export const SOURCE_REASONS = Object.freeze(['not_found', 'already_registered', 'invalid_criteria', 'fetch_failed', 'invalid_data_format', 'not_authorized', 'no_record']);

/**
 * What a data source may be named: a letter first, a letter or a digit last, and only letters, digits,
 * _ and - between. Every such name is a key of the data alike in JavaScript and PHP (never __proto__,
 * which a JavaScript object would take for its prototype). DataSourceService::NAME in the PHP port.
 */
export const SOURCE_NAME = /^[A-Za-z](?:[A-Za-z0-9_-]*[A-Za-z0-9])?$/;

/** Throws, in the PHP port's words, unless `name` is a data source name (SOURCE_NAME). */
export function checkSourceName(name) {
    if (typeof name !== 'string' || !SOURCE_NAME.test(name)) {
        throw new LogicTapcraftError(`Invalid data source name: ${JSON.stringify(name) ?? String(name)}: it starts with a letter, ends with a letter or a digit, and holds only letters, digits, _ and - between.`);
    }
}

export function createDataLoader({ transport, log }) {
    const cache = new Map();

    function invalidateCache() {
        if (cache.size === 0) return;
        log.debug('DataLoader cache invalidated', { entries: cache.size });
        cache.clear();
    }

    /** One promise per key; a failed fetch is evicted so the next call tries again. */
    function getOrFetch(key, fetcher) {
        if (cache.has(key)) {
            log.debug('DataLoader cache HIT', { key });
            return cache.get(key);
        }
        log.debug('DataLoader cache MISS', { key });
        const promise = fetcher().catch(err => {
            cache.delete(key);
            throw err;
        });
        cache.set(key, promise);
        return promise;
    }

    /**
     * The backend's refusal as an error carrying its reason (error_code), its message (error) and its detail:
     * from a success:false answer, or from an HTTP error whose body (jqXHR.responseJSON) holds one. A reason in
     * SOURCE_REASONS is the package's answer (DataSourceController), its text written to be shown: a
     * LogicTapcraftError. Any other is the host's own, its text foreign: a plain Error, shown only with debug on.
     * The detail is the envelope's `detail` when it carries one (DataSourceController's: what was wrong in the
     * refusal's own words, or null), the same the PHP port reports; an envelope with none gives its error text.
     */
    function refusal(sourceName, body) {
        const text = typeof body?.error === 'string' && body.error ? body.error : null;
        const Kind = SOURCE_REASONS.includes(body.error_code) ? LogicTapcraftError : Error;
        const err = new Kind(text ?? `DataLoader: '${sourceName}' was refused (${body.error_code}).`);
        err.reason = body.error_code;
        err.detail = Object.hasOwn(body, 'detail') ? (typeof body.detail === 'string' && body.detail !== '' ? body.detail : null) : text;
        return err;
    }

    const reasonIn = (body) => typeof body?.error_code === 'string' && body.error_code !== '' ? body.error_code : null;

    /**
     * Fetches one data source. Resolves with its data, or null when the backend has none (success:false
     * with no reason, or error_code no_record). Rejects when the backend refuses it for another reason
     * (error_code: not_authorized, fetch_failed, …; the error carries it as `reason`, and the backend's
     * message as `detail`), answers with no envelope (fetch_failed), or the transport fails (an HTTP error
     * whose body holds an `error` and no reason: fetch_failed, that text its `detail`). A rejection is not cached.
     *
     * @param {string} sourceName   the data source's name (the first part of a rule's dotted path)
     * @param {*}      foreignKey   which record's data to fetch
     * @param {object} [options]    { params: extra request fields, cache: false to always re-read }
     */
    async function fetch(sourceName, foreignKey, { params = {}, cache: useCache = true } = {}) {
        if (typeof sourceName !== 'string' || sourceName.trim() === '') {
            throw new LogicTapcraftError('DataLoader: a data source name is required.');
        }
        // Criteria are JSON (JSON.stringify would send Infinity as null): refused as the PHP port's
        // DataSourceController refuses them, invalid_criteria, before the transport is asked.
        try {
            jsonCopy({ foreign_key: foreignKey, ...params }, 'criteria');
        } catch (err) {
            const text = `The request to "${sourceName}" is not valid: ${err.message}.`;
            throw Object.assign(new LogicTapcraftError(text), { reason: 'invalid_criteria', detail: text });
        }

        const request = () => new Promise((resolve, reject) => {
            const payload = { action: 'fetch_requested_data_source', dataset_name: sourceName, foreign_key: foreignKey, ...params };
            transport(
                JSON.stringify(payload),
                function (response) {
                    if (response === null || typeof response !== 'object' || !('success' in response)) {
                        // No envelope is no answer: the source could not be fetched, never "no record".
                        const err = new LogicTapcraftError(`DataLoader: '${sourceName}' answered with no envelope ({success, data}).`);
                        err.reason = 'fetch_failed';
                        reject(err);
                    } else if (response.success) {
                        resolve(response.data);
                    } else if (reasonIn(response) !== null && reasonIn(response) !== 'no_record') {
                        reject(refusal(sourceName, response));
                    } else {
                        // The key asked for and the backend's answer are data: DEBUG only. No line above
                        // DEBUG: null is the answer, and load() reports it once, as the PHP port does.
                        log.debug('DataLoader: what the backend was asked, and its answer:', { source: sourceName, foreignKey, response });
                        resolve(null);
                    }
                },
                function (err) {
                    // A jQuery-style error passes (jqXHR, textStatus, errorThrown): an HTTP error whose body
                    // is the backend's envelope keeps its reason. One with no reason keeps its text as the
                    // detail of a fetch_failed: the host's own words (a plain Error), shown only with debug on.
                    const body = err?.responseJSON;
                    if (reasonIn(body) === 'no_record') resolve(null);
                    else if (reasonIn(body) !== null) reject(refusal(sourceName, body));
                    else if (typeof body?.error === 'string' && body.error !== '') reject(Object.assign(new Error(body.error), { reason: 'fetch_failed', detail: body.error }));
                    else reject(err instanceof Error ? err : new LogicTapcraftError(`DataLoader: '${sourceName}' could not be fetched.`));
                }
            );
        });

        if (!useCache) {
            return request();
        }
        return getOrFetch(`logictapcraft:datasource:${sourceName}:${JSON.stringify([foreignKey, params])}`, request);
    }

    return {
        fetch,
        invalidateCache
    };
}
