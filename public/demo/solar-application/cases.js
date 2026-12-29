// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * A case of cases.json as the data its rules read, and what a result says of it. SolarDemo (src/Demo/) does the
 * same in PHP. Nothing here reads a file: hand it the module's module.json and the demo's data files, parsed.
 */

const DAY_MS = 86400000;

/** The value at a dotted path, or undefined: only the data's own fields. */
const read = (data, path) => String(path).split('.').reduce((v, part) => (v !== null && typeof v === 'object' && Object.hasOwn(v, part) ? v[part] : undefined), data);

/** A case's value: {"days_ago": 45} is that date, counted from today's UTC date; anything else is itself. */
function valueOf(value, now) {
    if (value === null || typeof value !== 'object' || !Number.isInteger(value.days_ago)) return value;
    return new Date(now.getTime() - value.days_ago * DAY_MS).toISOString().slice(0, 10);
}

/**
 * The data sources of a case: each of the module's sources loaded by its key, in order, and the case's changes made to
 * them.
 *
 * @param {{lender: string, user?: string, changes?: object}} testCase  user: who is signed in, else the module's own
 * @param {{sources: object[], page: object}} definition the module's module.json
 * @param {Record<string, object>} files each source's records by key, by the source's name
 * @param {Date} now
 */
export function caseSources(testCase, definition, files, now) {
    const data = { page: { ...definition.page, lender: testCase.lender, ...(testCase.user && { user: testCase.user }) } };
    for (const { name, key } of definition.sources) {
        const id = read(data, key);
        if (!Object.hasOwn(files[name], id)) throw new Error(`solar-application: ${name}.json holds no "${id}"`);
        data[name] = structuredClone(files[name][id]);
        for (const [path, value] of Object.entries(testCase.changes ?? {}).filter(([path]) => path.startsWith(`${name}.`))) {
            const at = path.split('.');
            const field = at.pop();
            const record = read(data, at.join('.'));
            if (record === undefined || !Object.hasOwn(record, field)) throw new Error(`solar-application: a case changes ${path}, which ${name}.json does not hold`);
            record[field] = valueOf(value, now);
        }
    }
    return data;
}

/** Every rule and sub-rule that failed with this on_fail, in order: the evaluation's own entries. */
const failed = (result, onFail) => result.evaluations.flatMap(e => [e, ...(e.sub_rule ?? [])]).filter(e => e.passed === false && e.on_fail === onFail);

/** What a result shows of what a case expects. */
export const outcomeOf = (result) => ({
    success: result.success,
    conclusion_by: result.conclusion_by,
    stops: failed(result, 'RESTRICT').map(e => e.sequence),
    warns: failed(result, 'WARN').map(e => e.sequence),
});
