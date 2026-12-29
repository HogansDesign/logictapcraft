// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The shipped HTTP transport: a host's backend reached at the addresses its LogicTapcraft configuration
 * names, so no address is written in page code. It lives beside the engine, never in it: the engine
 * reaches a backend only through the transport the host passes in.
 *
 *   import config from '/assets/logictapcraft.config.js';
 *   import { createLogicTapcraft } from '/logictapcraft/js/logictapcraft.js';
 *   import { httpTransport } from '/logictapcraft/transport/httpTransport.js';
 *
 *   const logicTapcraft = createLogicTapcraft({ config, transport: httpTransport(config) });
 *   await logicTapcraft.load('appraisal', 'whitaker');   // POST endpoints.dataSource, {name} = appraisal
 *
 * It answers the DataLoader's requests (logicTapcraft.load(), dataLoader.fetch()): each is a POST of
 * {"foreign_key": …, …params} as JSON to endpoints.dataSource, and the backend's answer, the
 * {success, data} envelope, is handed back as it is. An HTTP error, or a 200 whose body is not JSON, is
 * handed to the DataLoader as {status, responseJSON} (null when the body is not JSON), which it reads a
 * refusal from; an unreadable answer fails as fetch_failed, never as no record. When the engine's timeout runs out it aborts
 * the request through the signal it passes.
 *
 * It answers the RuleManager's get_tap_rules too, when the config names endpoints.tapRules: a POST of
 * {"type": …, "area": …} there, answered by the backend's TapRulesController ({success, data: rows}), read from
 * its rule cache or its store. The engine never learns which. Without endpoints.tapRules, a tap's rules are
 * refused here: pass `rules` to createLogicTapcraft(), or name the endpoint.
 *
 * It answers the engine's record_hits too, when the config names endpoints.hits: a POST of the run there
 * ({"type", "area", "result", "elapsed_us", "rule_elapsed_us"}), answered by the backend's HitsController.
 *
 * An action the config names no endpoint for fails at once, with an Error whose reason is 'no_endpoint'.
 */
import { dataSourceUrl, readEndpoints } from '../js/endpoints.js';

/**
 * @param {object} config  the LogicTapcraft configuration; its endpoints.dataSource, endpoints.tapRules, endpoints.hits, or any of them
 * @param {object} [options]
 * @param {RequestInit} [options.init]   added to every request (credentials, headers such as a token)
 * @param {function}    [options.fetch]  the fetch to use (the page's own by default)
 * @returns {function(string, function, function, AbortSignal=): void} (payloadJson, onSuccess, onError, signal)
 */
export function httpTransport(config, { init = {}, fetch: send = globalThis.fetch } = {}) {
    const endpoints = readEndpoints(config?.endpoints ?? {});
    if (endpoints.dataSource === undefined && endpoints.tapRules === undefined && endpoints.hits === undefined) {
        throw new Error('httpTransport: the config names none of endpoints.dataSource, where the data sources are fetched, endpoints.tapRules, where the Tap Rules are, and endpoints.hits, where the runs are recorded.');
    }
    if (typeof send !== 'function') {
        throw new Error('httpTransport: there is no fetch to send requests with.');
    }

    return function transport(payloadJson, onSuccess, onError, signal) {
        const { action, dataset_name: name, ...criteria } = JSON.parse(payloadJson);
        let url;
        let body;
        if (action === 'fetch_requested_data_source' && endpoints.dataSource !== undefined) {
            url = dataSourceUrl(endpoints.dataSource, name);
            body = criteria;
        } else if (action === 'get_tap_rules' && endpoints.tapRules !== undefined) {
            url = endpoints.tapRules;
            body = { type: criteria.type, area: criteria.area };
        } else if (action === 'record_hits' && endpoints.hits !== undefined) {
            url = endpoints.hits;
            body = criteria;
        } else {
            const known = action === 'fetch_requested_data_source' ? 'the config names no endpoints.dataSource'
                : action === 'get_tap_rules' ? 'the config names no endpoints.tapRules (or pass rules to createLogicTapcraft())'
                    : action === 'record_hits' ? 'the config names no endpoints.hits'
                        : 'it needs a transport of your own';
            // Marked, so the engine can tell a transport with nowhere to send from a send that failed: a run it
            // cannot send is never tried again.
            onError(Object.assign(new Error(`httpTransport cannot send "${action}": ${known}.`), { reason: 'no_endpoint' }));
            return;
        }
        // The host's headers in any form fetch takes (an object, pairs, a Headers); the JSON type is ours.
        const headers = new Headers(init.headers);
        headers.set('Content-Type', 'application/json');
        // The host's own signal and the engine's timeout: either one stops the request.
        const signals = [init.signal, signal].filter(Boolean);
        send(url, {
            ...init,
            method: 'POST',
            headers,
            body: JSON.stringify(body),
            signal: signals.length > 1 ? AbortSignal.any(signals) : signals[0],
        }).then(async (response) => {
            const body = await response.json().catch(() => undefined);
            // A 200 whose body is not JSON (a proxy's page, a cut-off answer) is no answer: it fails as an
            // HTTP error with an unreadable body does, never as an empty one.
            if (response.ok && body !== undefined) onSuccess(body);
            else onError({ status: response.status, responseJSON: body ?? null });
        }, onError);
    };
}
