// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * Where the host's backend answers: the `endpoints` of a LogicTapcraft configuration (logictapcraft.config.js,
 * one copy per environment). Read here, checked and frozen, by createLogicTapcraft(), the shipped HTTP
 * transport (public/transport/httpTransport.js) and the Rule Editor. Nothing here reaches a backend: an
 * address is data until a transport uses it.
 *
 *   dataSource  where logicTapcraft.load() fetches a data source: holds {name} once, which becomes the
 *               source's name (encoded); the request is a POST of {"foreign_key": …, …params}
 *   tapRules    where the engine fetches a tap's rules: a POST of {"type": …, "area": …}, answered by the
 *               backend's TapRulesController (from its rule cache or its store: the browser never knows which)
 *   editor      where the Rule Editor's routes are: {editor}/rules, /operators, /save, /history, /delete,
 *               /deploy, /redeploy and /hits
 *   practice    where the Practice Lane's routes are: the editor's over the practice store
 *               ({practice}/rules, /operators, /save, /history, /delete), its data source (/data, /import), Reset All (/reset),
 *               its Tapcraft Sources (/sources, /source), its sandbox (/sandbox, /sandbox_data,
 *               /sandbox_evaluate, /sandbox_transfer), Run it (/evaluate) and, with hits on, its runs
 *               (/record_hits). Left out, a PracticeLane must be given its endpoint in code
 *   hits        where each run is recorded when the config's hits is on: a POST of the run, answered by the
 *               backend's HitsController
 *
 * Each address is https://…, http://… or a path on the page's own site (/…). Nothing is defaulted or
 * repaired: an address that is not one of these is refused, naming it.
 */
import { LogicTapcraftError } from './engine/errors.js';
export const ENDPOINT_KEYS = Object.freeze(['dataSource', 'tapRules', 'editor', 'practice', 'hits']);

const ADDRESS = /^(https?:\/\/[^\s/?#]+|\/(?!\/))[^\s]*$/;

function refuse(key, value, why) {
    return new LogicTapcraftError(`Invalid LogicTapcraft config endpoints.${key}: ${JSON.stringify(value)} (${why})`);
}

/**
 * The endpoints, checked and frozen. Each key is optional: a host leaves out what its backend does not
 * serve.
 *
 * @param {*} endpoints  the config's `endpoints`
 * @returns {Readonly<{dataSource?: string, tapRules?: string, editor?: string, practice?: string, hits?: string}>}
 */
export function readEndpoints(endpoints) {
    if (endpoints === null || typeof endpoints !== 'object' || Array.isArray(endpoints)) {
        throw new LogicTapcraftError(`Invalid LogicTapcraft config endpoints: ${JSON.stringify(endpoints)} (an object: ${ENDPOINT_KEYS.join(', ')})`);
    }
    const unknown = Object.keys(endpoints).filter(key => !ENDPOINT_KEYS.includes(key));
    if (unknown.length > 0) {
        throw new LogicTapcraftError(`Unknown LogicTapcraft config endpoints key: ${unknown.map(k => JSON.stringify(k)).join(', ')} (the keys are ${ENDPOINT_KEYS.join(', ')})`);
    }
    const read = {};
    for (const key of ENDPOINT_KEYS) {
        if (!(key in endpoints)) continue;
        const value = endpoints[key];
        if (typeof value !== 'string' || !ADDRESS.test(value)) {
            throw refuse(key, value, 'an address: https://…, http://… or a path on this site, /…, with no spaces');
        }
        if (key === 'dataSource' && value.split('{name}').length !== 2) {
            throw refuse(key, value, 'it must hold {name} once, where the data source\'s name goes');
        }
        if (key === 'tapRules' && value.includes('{')) {
            throw refuse(key, value, 'the one address every tap\'s rules are asked for at, with no {}');
        }
        if (key === 'hits' && value.includes('{')) {
            throw refuse(key, value, 'the one address every run is recorded at, with no {}');
        }
        if ((key === 'editor' || key === 'practice') && (value.includes('{') || value.endsWith('/'))) {
            throw refuse(key, value, 'the address its routes follow, with no {} and no trailing /');
        }
        read[key] = value;
    }
    return Object.freeze(read);
}

/** The dataSource address for one source: {name} replaced by the name, encoded for a URL. */
export function dataSourceUrl(template, name) {
    return template.replace('{name}', encodeURIComponent(name));
}
