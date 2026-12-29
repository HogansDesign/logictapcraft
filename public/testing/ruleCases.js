// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The rule cases check: holds your rules to the cases you wrote for them, end to end, through the JS
 * engine: the same rules folder, cases and recorded results vendor/bin/logictapcraft-cases checks
 * (LogicTapcraft\Cases\RuleCases says what the folder holds). Run it in the browser's console or from any
 * test runner; hand it the folder's files, parsed (a browser cannot list a folder):
 *
 *     import { checkCases, formatReport } from '/logictapcraft/testing/ruleCases.js';
 *     const report = await checkCases({
 *         folders: { 'APPROVED-01-max-amount': ruleDefinition, … },           // each rule folder's rule_definition.json
 *         cases:   { 'STATUS/APPROVED': casesFile, … },                      // cases/<TYPE>/<AREA>.json
 *         results: { 'STATUS/APPROVED': resultsFile, … },                    // results/<TYPE>/<AREA>.json, as recorded
 *     });
 *     console.log(formatReport(report));
 *
 * What it checks, as the PHP kit does, in the same words: the folder holds its Tap Rules and a cases file
 * for each, and nothing else; every case reaches its expect on its whole set (each rule switched on, in
 * sequence order); every case's whole result is the one recorded, to the byte. A call's receipts are the
 * PHP port's alone (the browser hands a call to no handler), so they are not compared here. With
 * `record: true` the report also holds each set's results file as it would be recorded (`records`, by
 * 'TYPE/AREA'), for you to write; every expect is still checked. Every option is required and every
 * check runs: nothing skips. Nothing here needs Node or a test runner.
 */

import { evaluateTapRules } from '../js/engine/evaluate.js';
import { LogicTapcraftError } from '../js/engine/errors.js';

/** The keys a case may hold, in order; name, data_sources and expect are required. RuleCases::CASE_KEYS. */
export const CASE_KEYS = Object.freeze(['name', 'rule', 'scenario', 'today', 'data_sources', 'unavailable', 'expect', 'page']);

/** What a case's expect holds, in this order. RuleCases::EXPECT_KEYS. */
export const EXPECT_KEYS = Object.freeze(['success', 'conclusion_by', 'passed', 'dropped', 'reactions']);

const nothing = () => {};
const QUIET = Object.freeze({ debug: nothing, info: nothing, warn: nothing, error: nothing, setLevel: nothing });

const isObject = (v) => v !== null && typeof v === 'object' && !Array.isArray(v);
const isName = (v) => typeof v === 'string' && v !== '' && v.trim() === v && !v.includes('/');
const isToday = (v) => typeof v === 'string'
    && (/^\d{4}-\d{2}-\d{2}$/.test(v) || /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/.test(v));
const shown = (v) => JSON.stringify(v);
const sameKeys = (value, keys) => isObject(value) && shown(Object.keys(value)) === shown(keys);

/** A triggered reaction as one line: "<seq> <on_condition> <action> [<scope>] [<ids>]", a script's ids left out. */
export const reactionLine = (r) => [r.sequence, r.on_condition, r.action, r.scope, r.action === 'script' ? undefined : r.ids.join(',')]
    .filter(part => part !== undefined).join(' ');

/** What a result shows of what a case's expect states. RuleCases::expectOf(). */
export const expectOf = (result) => ({
    success: result.success,
    conclusion_by: result.conclusion_by,
    passed: result.evaluations.map(e => e.passed),
    dropped: (result.engine_error?.dropped ?? []).map(d => d.reason),
    reactions: result.reactions.map(reactionLine),
});

/** The folder read as sets: each by 'TYPE · AREA', its rules switched on in sequence order. Collects every problem. */
function readFolder(folders, casesFiles) {
    const problems = [];
    const sets = new Map();
    const sequences = new Map();
    for (const folder of Object.keys(folders).sort()) {
        const rule = isObject(folders[folder]) ? folders[folder] : {};
        const { type, area, sequence } = rule;
        if (!isName(type) || !isName(area) || !Number.isInteger(sequence) || sequence < 1) {
            problems.push(`${folder}/rule_definition.json: names no type, area and sequence (text, text, a whole number from 1)`);
            continue;
        }
        const set = `${type} · ${area}`;
        const taken = sequences.get(set) ?? new Map();
        sequences.set(set, taken);
        if (taken.has(sequence)) {
            problems.push(`${set}: ${taken.get(sequence)}/ and ${folder}/ both hold sequence ${sequence}`);
            continue;
        }
        taken.set(sequence, folder);
        if (!sets.has(set)) sets.set(set, { type, area, rules: [], folders: [], today: '', cases: null });
        sets.get(set).rules.push({ ...rule, active: 1 });   // the set as it will run once every rule in it is live
        sets.get(set).folders.push(folder);
    }
    for (const theSet of sets.values()) {
        const order = theSet.rules.map((r, i) => i).sort((a, b) => theSet.rules[a].sequence - theSet.rules[b].sequence);
        theSet.rules = order.map(i => theSet.rules[i]);
        theSet.folders = order.map(i => theSet.folders[i]);
    }
    const seen = new Set();
    for (const key of Object.keys(casesFiles).sort()) {
        const [type, area] = key.split('/');
        const set = `${type} · ${area}`;
        const rel = `cases/${type}/${area}.json`;
        seen.add(set);
        if (!sets.has(set)) {
            problems.push(`${rel}: no rule folder is ${set}`);
            continue;
        }
        readCasesFile(sets.get(set), set, rel, casesFiles[key], problems);
    }
    for (const [set, { type, area }] of sets) {
        if (!seen.has(set)) problems.push(`${set}: no cases file, cases/${type}/${area}.json`);
    }
    return { sets: new Map([...sets].sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0))), problems };
}

function readCasesFile(theSet, set, rel, file, problems) {
    if (!sameKeys(file, ['today', 'cases']) || !isToday(file.today) || !Array.isArray(file.cases) || file.cases.length === 0) {
        problems.push(`${rel}: is {"today": "YYYY-MM-DD", "cases": [one case or more]}`);
        return;
    }
    const before = problems.length;
    const names = new Set();
    file.cases.forEach((c, i) => {
        let where = `${rel} case ${i + 1}`;
        if (!isObject(c)) {
            problems.push(`${where}: is an object`);
            return;
        }
        const unknown = Object.keys(c).filter(k => !CASE_KEYS.includes(k));
        if (unknown.length > 0) problems.push(`${where}: holds ${unknown.join(', ')} (a case takes ${CASE_KEYS.join(', ')})`);
        if (typeof c.name !== 'string' || c.name.trim() === '') {
            problems.push(`${where}: has no name`);
            return;
        }
        where = `${rel} ${shown(c.name)}`;
        if (names.has(c.name)) problems.push(`${where}: two cases share the name`);
        names.add(c.name);
        if (!isObject(c.data_sources)) problems.push(`${where}: data_sources is an object, each source => its data`);
        if ('unavailable' in c && (!isObject(c.unavailable) || Object.values(c.unavailable).some(r => typeof r !== 'string'))) {
            problems.push(`${where}: unavailable is an object, each source => the reason it could not be loaded`);
        }
        if ('today' in c && !isToday(c.today)) problems.push(`${where}: today is YYYY-MM-DD or an ISO instant`);
        if ('rule' in c && !theSet.folders.includes(c.rule)) problems.push(`${where}: rule names no rule folder of ${set}`);
        if ('scenario' in c && (!('rule' in c) || !Number.isInteger(c.scenario) || c.scenario < 1)) {
            problems.push(`${where}: scenario is a whole number from 1, beside the rule it is a scenario of`);
        }
        if (!sameKeys(c.expect, EXPECT_KEYS)) problems.push(`${where}: expect holds ${EXPECT_KEYS.join(', ')}, in that order`);
    });
    if (problems.length === before) {
        theSet.today = file.today;
        theSet.cases = file.cases;
    }
}

/** A copy, so nothing the engine does to what it is handed reaches the files. */
const copy = (v) => JSON.parse(JSON.stringify(v));

/**
 * One case's result: its whole set through the engine at its today, each source the case names
 * unavailable with its reason alone, as the PHP kit hands it to LogicTapcraftService.
 */
async function resultOf(theSet, c) {
    const today = c.today ?? theSet.today;
    const fixed = Date.parse(/^\d{4}-\d{2}-\d{2}$/.test(today) ? `${today}T12:00:00Z` : today);
    const unavailable = Object.fromEntries(Object.entries(c.unavailable ?? {}).map(([name, reason]) => [name, { reason, detail: null, criteria: null }]));
    const data = copy(c.data_sources);
    return evaluateTapRules(copy(theSet.rules), { type: theSet.type, area: theSet.area, sources: () => data, now: () => new Date(fixed), log: QUIET, unavailable });
}

/** A results file as record mode writes it: two spaces a level, as the PHP kit writes it. */
const resultsText = (set, entries) => `${JSON.stringify({ set, cases: entries }, null, 2)}\n`;

/** A recorded entry as this check compares it: the PHP port's receipts left out. */
const withoutReceipts = ({ handled, ...rest }) => rest;

/**
 * Runs every check. Resolves {ok, checks: [{check, status: 'pass' | 'fail', message}], records?}: ok
 * when every check passed. Never rejects for what your rules reach; throws at once for an option it is
 * not given, naming it.
 *
 * @param {object}  options
 * @param {object}  options.folders  each rule folder's name => its rule_definition.json, parsed
 * @param {object}  options.cases    'TYPE/AREA' => cases/<TYPE>/<AREA>.json, parsed
 * @param {object}  options.results  'TYPE/AREA' => results/<TYPE>/<AREA>.json, parsed: every one recorded
 * @param {boolean} [options.record] true: the report's `records` holds each set's results file to write
 */
export async function checkCases({ folders, cases, results, record = false } = {}) {
    for (const [name, value, what] of [['folders', folders, "each rule folder's name => its rule_definition.json"],
        ['cases', cases, "'TYPE/AREA' => cases/<TYPE>/<AREA>.json"], ['results', results, "'TYPE/AREA' => results/<TYPE>/<AREA>.json, as recorded"]]) {
        if (!isObject(value)) throw new LogicTapcraftError(`checkCases: give ${name}, ${what}, parsed.`);
    }
    const { sets, problems } = readFolder(folders, cases);
    const checks = [];
    const records = {};
    const outcomes = new Map();
    const run = async (theSet) => {
        if (!outcomes.has(theSet)) outcomes.set(theSet, await Promise.all(theSet.cases.map(c => resultOf(theSet, c))));
        return outcomes.get(theSet);
    };
    const broken = 'The rules folder breaks its layout: theRulesFolderHoldsEachSetAndItsCases says how';

    checks.push(problems.length === 0
        ? { check: 'theRulesFolderHoldsEachSetAndItsCases', status: 'pass', message: '' }
        : { check: 'theRulesFolderHoldsEachSetAndItsCases', status: 'fail', message: `The rules folder breaks its layout:\n${problems.join('\n')}` });

    const missed = [];
    if (problems.length === 0) {
        for (const [set, theSet] of sets) {
            (await run(theSet)).forEach((result, i) => {
                const c = theSet.cases[i];
                const reached = expectOf(result);
                if (shown(reached) !== shown(c.expect)) missed.push(`${set} › ${c.name}:\n  expected ${shown(c.expect)}\n  reached  ${shown(reached)}`);
            });
        }
    }
    checks.push(problems.length > 0 ? { check: 'everyCaseReachesItsExpect', status: 'fail', message: broken }
        : missed.length === 0 ? { check: 'everyCaseReachesItsExpect', status: 'pass', message: '' }
            : { check: 'everyCaseReachesItsExpect', status: 'fail', message: `${missed.length} case(s) did not reach their expect:\n${missed.join('\n')}` });

    const changed = [];
    if (problems.length === 0) {
        for (const [set, theSet] of sets) {
            const key = `${theSet.type}/${theSet.area}`;
            const where = `results/${key}.json`;
            const entries = (await run(theSet)).map((result, i) => ({ name: theSet.cases[i].name, result }));
            if (record) {
                records[key] = resultsText(set, entries);
                continue;
            }
            const file = results[key];
            if (file === undefined) {
                changed.push(`${set}: nothing recorded at ${where}: run once with LOGICTAPCRAFT_CASES_RECORD=1 (or record: true) and review what it writes`);
                continue;
            }
            const recorded = new Map((isObject(file) && Array.isArray(file.cases) ? file.cases : []).map(e => [e?.name, e]));
            let differs = 0;
            for (const entry of entries) {
                const held = recorded.get(entry.name);
                const reached = JSON.stringify(entry, null, 2);
                const was = held === undefined ? null : JSON.stringify(withoutReceipts(held), null, 2);
                if (was !== reached) {
                    differs += 1;
                    changed.push(`${set} › ${entry.name}: ${was === null ? 'nothing recorded\n' : `recorded\n${was}\n  reached\n`}${reached}`);
                }
            }
            if (differs === 0 && (file.set !== set || shown(file.cases.map(e => e.name)) !== shown(entries.map(e => e.name)))) {
                changed.push(`${set}: ${where} holds its cases in another order, or more: record it again`);
            }
        }
    }
    checks.push(problems.length > 0 ? { check: 'everyCaseReachesItsRecordedResult', status: 'fail', message: broken }
        : changed.length === 0 ? { check: 'everyCaseReachesItsRecordedResult', status: 'pass', message: '' }
            : { check: 'everyCaseReachesItsRecordedResult', status: 'fail',
                message: `Results that are not the ones recorded (a change on purpose: record again with LOGICTAPCRAFT_CASES_RECORD=1 and review the diff):\n${changed.join('\n')}` });

    const report = { ok: checks.every(c => c.status === 'pass'), checks };
    return record ? { ...report, records } : report;
}

/** The report as lines to print: each check, then the verdict. */
export function formatReport({ ok, checks }) {
    const mark = { pass: '✔', fail: '✘' };
    const failed = checks.filter(c => c.status === 'fail').length;
    return [
        ...checks.map(c => `${mark[c.status]} ${c.check}${c.message ? `: ${c.message}` : ''}`),
        ok ? `RULE CASES OK (${checks.length} of ${checks.length} passed)` : `RULE CASES FAILED: ${failed} of ${checks.length} checks`,
    ].join('\n');
}
