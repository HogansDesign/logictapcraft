// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

import Rule from '../Rule.js';
import { LogicTapcraftError } from '../engine/errors.js';

/**
 * Rule record management (the engine's data interface).
 *
 * Talks to the host's backend through its transport, transport(payloadJson, onSuccess, onError, signal), and
 * caches each tap's rules for the life of the page (invalidated on every write).
 *
 * @param {object}   host
 * @param {function} host.transport  (payloadJson, onSuccess, onError, signal): the host's backend call; signal aborts it
 * @param {object}   host.log        a devLogger-shaped logger
 * @returns {{getTapRules: function(string, string): Promise<object[]>, getAllRules: function(): Promise<Rule[]>,
 *         updateRule: function(object): Promise<object>, deleteRule: function(number): Promise<object>,
 *         invalidateCache: function(): void}}
 */
export function createRuleManager({ transport, log }) {
    const cache = new Map();

    function invalidateCache() {
        if (cache.size === 0) return;
        log.debug('RuleManager cache invalidated', { entries: cache.size });
        cache.clear();
    }

    /** One promise per key; a failed fetch is evicted so the next call tries again. */
    function getOrFetch(key, fetcher) {
        if (cache.has(key)) {
            log.debug('RuleManager cache HIT', { key });
            return cache.get(key);
        }
        log.debug('RuleManager cache MISS', { key });
        const promise = fetcher().catch(err => {
            cache.delete(key);
            throw err;
        });
        cache.set(key, promise);
        return promise;
    }

    /** A readable transport failure. A jQuery-style error callback passes (jqXHR, textStatus, errorThrown). */
    function transportFailure(jqXHR, textStatus, errorThrown) {
        const parts = [];
        // Compared with null, not truthiness: status 0 is the network-failure signature.
        if (jqXHR?.status != null) {
            parts.push(`HTTP ${jqXHR.status}`);
        }
        // textStatus carries the cause when the exchange itself succeeded (an unparseable body comes
        // back as 200 with textStatus 'parsererror'). 'error' is the generic value and says nothing.
        if (textStatus && textStatus !== 'error') {
            parts.push(textStatus);
        }
        const thrown = errorThrown?.message
            || (typeof errorThrown === 'string' ? errorThrown : null)
            || jqXHR?.statusText
            || (jqXHR instanceof Error ? jqXHR.message : null);
        if (thrown && !parts.includes(String(thrown))) {
            parts.push(String(thrown));
        }
        return parts.join(' ') || 'transport failure';
    }

    /**
     * The error a failed exchange rejects with. LogicTapcraft's own (a LogicTapcraftError the transport handed
     * on, such as timedTransport's "no answer within …") keeps its words; anything else is foreign (the
     * network's, the server's, the host's): a plain Error, so failureDetail() shows its text only with
     * the config's debug on, as the PHP port never shows a store's.
     */
    function transportError(what, jqXHR, textStatus, errorThrown) {
        const ours = [jqXHR, errorThrown].find(e => e instanceof LogicTapcraftError);
        if (ours) return new LogicTapcraftError(`${what}: ${ours.message}`);
        return new Error(`${what}: ${transportFailure(jqXHR, textStatus, errorThrown)}`);
    }

    /**
     * The stored rows for (type, area), as the backend sent them: the engine reads each through Rule as
     * it reaches it, so a row Rule refuses drops out of the set alone. Rejects when the Tap Rules can't
     * be loaded. It must never answer with an empty array on failure: zero rules evaluates as a clean
     * pass, so "could not load the checklist" and "the checklist is satisfied" would be the same
     * answer. logicTapcraft.evaluate() turns the rejection into an unevaluated result (success stays
     * true, engine_error carries the reason).
     */
    async function getTapRules(type, area) {
        // (type, area) as JSON: a type or area may hold ':', so joining them as text could make two sets one key.
        const key = `logictapcraft:rules:set:${JSON.stringify([type, area])}`;
        return getOrFetch(key, () => new Promise((resolve, reject) => {
            const payload = { action: 'get_tap_rules', type, area };
            transport(
                JSON.stringify(payload),
                function (response) {
                    if (response && response.success && Array.isArray(response.data)) {
                        resolve(response.data);
                    } else {
                        reject(new LogicTapcraftError(`Tap Rules ${type}:${area} were not returned.`));
                    }
                },
                function (jqXHR, textStatus, errorThrown) {
                    reject(transportError(`Tap Rules ${type}:${area} could not be fetched`, jqXHR, textStatus, errorThrown));
                }
            );
        }));
    }

    /** Every rule, for Rule Manager. Resolves [] when they can't be loaded. */
    async function getAllRules() {
        const key = 'logictapcraft:rules:all';
        try {
            return await getOrFetch(key, () => new Promise((resolve, reject) => {
                transport(
                    JSON.stringify({ action: 'get_all_logictapcraft_rules' }),
                    function (response) {
                        // Settled explicitly either way, as in getTapRules: a row Rule refuses throws here,
                        // inside a callback, and would otherwise leave the promise pending in the cache.
                        try {
                            if (response && response.success) {
                                resolve(response.data.map(rule => Rule.fromObject(rule)));
                            } else {
                                reject(new LogicTapcraftError('All rules were not returned.'));
                            }
                        } catch (err) {
                            const why = err?.message || (typeof err === 'string' ? err : 'no reason given');
                            reject(new LogicTapcraftError(`The rules hold one this client cannot parse: ${why}`));
                        }
                    },
                    function (jqXHR, textStatus, errorThrown) {
                        reject(transportError('All rules could not be fetched', jqXHR, textStatus, errorThrown));
                    }
                );
            }));
        } catch (error) {
            log.error('Error fetching all rules:', { error });
            return [];
        }
    }

    /** Creates or updates a rule. Resolves with the response; rejects when the backend refuses. */
    async function updateRule(rule) {
        log.debug('RuleManager.updateRule()', { rule });

        return new Promise((resolve, reject) => {
            transport(
                JSON.stringify({ action: 'upsert_logictapcraft_rule', data: rule }),
                function (response) {
                    if (response?.success === true) {
                        invalidateCache();
                        resolve(response);
                    } else {
                        reject(new LogicTapcraftError(response?.error || 'The rule was not saved.'));
                    }
                },
                function (jqXHR, textStatus, errorThrown) {
                    reject(transportError('The rule could not be saved', jqXHR, textStatus, errorThrown));
                }
            );
        });
    }

    /** Deletes a rule by id. Resolves with the response; rejects when the backend refuses. */
    async function deleteRule(ruleId) {
        log.debug('RuleManager.deleteRule()', { ruleId });

        return new Promise((resolve, reject) => {
            transport(
                JSON.stringify({ action: 'delete_logictapcraft_rule', data: ruleId }),
                function (response) {
                    if (response?.success === true) {
                        invalidateCache();
                        resolve(response);
                    } else {
                        reject(new LogicTapcraftError(response?.error || 'The rule was not deleted.'));
                    }
                },
                function (jqXHR, textStatus, errorThrown) {
                    reject(transportError('The rule could not be deleted', jqXHR, textStatus, errorThrown));
                }
            );
        });
    }

    return {
        getAllRules,
        getTapRules,
        updateRule,
        deleteRule,
        invalidateCache,
    };
}
