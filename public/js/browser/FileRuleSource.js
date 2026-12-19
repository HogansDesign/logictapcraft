// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * A read-only rule source over one rule file: {"rules": [...]}, each rule as written (the
 * form the demo's rules.json holds). The JS port's counterpart of the PHP engine's
 * Repositories\FileRuleSource: both read a file alike, and refuse a file that is not one with the same
 * message.
 *
 * Pass what reads the file (a fetch, an import, rules held in memory); the source asks it on every
 * tap's rules, so a file edited meanwhile is read as it now is. Hand the source to createLogicTapcraft as its
 * `rules`:
 *
 *   const rules = createFileRuleSource(async () => (await fetch('/rules/time-off.json')).json());
 *   const logicTapcraft = createLogicTapcraft({ rules, transport });
 *
 * It answers the rows of a (type, area), matched exactly, in the file's order, each a copy; the engine
 * orders the set and skips a switched-off rule itself, and a row it refuses drops out alone.
 *
 * @param {function(): Promise<*>|*} read answers the file, parsed
 * @returns {function(string, string): Promise<object[]>}
 */
import { LogicTapcraftError } from '../engine/errors.js';
import Rule from '../Rule.js';
export function createFileRuleSource(read) {
    return async (type, area) => {
        const file = await read();
        const problem = ruleFileProblem(file);
        if (problem !== null) throw new LogicTapcraftError(problem);
        return file.rules.filter(r => r.type === type && r.area === area).map(r => structuredClone(r));
    };
}

/** What is wrong with a parsed rule file, or null. The PHP port's words are the same (FileRuleSource::problem()). */
export function ruleFileProblem(file) {
    // JSON.parse takes half a character (\ud800), which PHP's parser refuses: refused here in its words.
    if (Rule.holdsLoneSurrogate(file)) {
        return "A rule file's text is not valid Unicode: it holds half a character (a lone surrogate, as \\ud800).";
    }
    const isObject = v => v !== null && typeof v === 'object' && !Array.isArray(v);
    if (!isObject(file) || !Object.hasOwn(file, 'rules') || !Array.isArray(file.rules)) {
        return 'A rule file is a JSON object whose "rules" is a list of rules.';
    }
    const bad = file.rules.findIndex(r => !isObject(r));
    return bad === -1 ? null : `A rule file's rules are objects: rules.${bad} is ${JSON.stringify(file.rules[bad])}.`;
}
