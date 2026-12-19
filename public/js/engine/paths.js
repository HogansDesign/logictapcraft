// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * Reading the data sources: data paths ("source.field.sub") and bounds (a literal, or a data path that
 * must not be blank).
 */
import { LogicTapcraftUnreadableBound, notANumber, notAValue, severalValues as severalValuesError } from './errors.js';
import { isBlank, referencePath, severalValues, toFlatList, toNumber } from './values.js';

/**
 * @param {function(): object} sources  the data sources the rules read, at the moment of reading
 * @param {object}             log      a devLogger-shaped logger
 */
export function createPaths(sources, log) {
    /**
     * One dotted path through the data: { found, value }. Only the data's own fields and list items
     * are walked, never a built-in member such as a list's length or an object's constructor. A list
     * index is 0 or a number with no leading zero: 01 is no item, as in the PHP port.
     */
    function walk(dataSources, path, quiet = false) {
        let current = dataSources;
        for (const part of path.split(".")) {
            const own = Array.isArray(current)
                ? /^(0|[1-9]\d*)$/.test(part) && Number(part) < current.length
                : current !== null && typeof current === "object" && Object.hasOwn(current, part);
            if (!own) {
                if (!quiet) log.debug('A path is not in the data.', { path, missing: part });
                return { found: false, value: undefined };
            }
            current = current[part];
        }
        return { found: true, value: current };
    }

    /** True for a data path ("source.field"): a string with a dot. Anything else is a literal. */
    const isPath = (path) => typeof path === "string" && path.includes(".");

    /**
     * Values from the data sources by dotted path. A string without a dot, and any non-string, is a
     * literal and is returned as given. A path that doesn't resolve, and a field that holds null, give "".
     * Whether a field is in the data at all is missing()'s question.
     *
     * @param paths  one path or a list
     * @returns {Array}
     */
    function get(paths) {
        const dataSources = sources();
        if (!dataSources || typeof dataSources !== "object") {
            log.error("'dataSources' is not defined or not an object.");
            return [];
        }

        const resolvedValues = (Array.isArray(paths) ? paths : [paths]).map(path => {
            if (!isPath(path)) return path;
            const { value } = walk(dataSources, path);
            return value === undefined || value === null ? "" : value;
        });

        return resolvedValues;
    }

    /**
     * The data paths among `paths` that are not in the data: a source, or a field along the way, that
     * isn't there. A field that is there and holds null or "" is not missing.
     *
     * @param paths  one path or a list
     * @returns {string[]}
     */
    function missing(paths) {
        const dataSources = sources();
        const all = Array.isArray(paths) ? paths : [paths];
        if (!dataSources || typeof dataSources !== "object") return all.filter(isPath);
        return all.filter(path => isPath(path) && !walk(dataSources, path, true).found);
    }

    /**
     * One bound as a number. A reference, "{{ source.field }}", reads the data; anything else is a
     * literal read by toNumber() (0 included; Rule has checked it). A reference that resolves to nothing
     * (isBlank) throws LogicTapcraftUnreadableBound: a blank setting must never become a bound that silently
     * decides the rule. One that resolves to an object drops the rule naming the path
     * (field_not_a_value), one that holds several values too (field_several_values), and one that
     * resolves to anything else that is not a number drops it too
     * (field_not_a_number): never a NaN bound that fails the rule as if it were judged.
     *
     * @returns {number}
     */
    function bound(c) {
        const path = referencePath(c);
        if (path === null) return toNumber(c);

        const raw = get(path)[0];
        if (isBlank(raw)) {
            throw new LogicTapcraftUnreadableBound(path);
        }
        if (toFlatList(raw).some(v => v !== null && typeof v === 'object')) throw notAValue([path]);
        if (severalValues(raw)) throw severalValuesError([path]);

        const n = toNumber(raw);
        if (Number.isNaN(n)) throw notANumber([path]);
        return n;
    }

    return { get, missing, bound };
}

/** A part of a data path a rule can name: letters, digits, _ and - (Rule's path grammar). */
const NAMEABLE = /^[A-Za-z0-9_-]+$/;

/**
 * Every data path a rule can name in one source's data, and its value: each field of an object and
 * each item of a list (by its index, 0, 1, …), the containers as well as what they hold, in the data's
 * own order. A field whose key a path cannot spell (a dot, a space, an empty key) is not listed, and
 * nothing under it is: it is reported in `unnameable` with the path of the object that holds it. What
 * is listed is exactly what the engine resolves: each path reads its value through createPaths().
 * An authoring aid: what an author can assert against, before writing the rule.
 *
 * @param {string} sourceName  the name the source is loaded under (logicTapcraft.load(sourceName, …))
 * @param {*}      data        its data, as the backend answered it
 * @returns {{paths: {path: string, value: *}[], unnameable: {at: string, key: string}[]}}
 */
export function listPaths(sourceName, data) {
    const paths = [];
    const unnameable = [];
    const visit = (value, at) => {
        if (value === null || typeof value !== 'object') return;
        const entries = Array.isArray(value) ? value.map((v, i) => [String(i), v]) : Object.entries(value);
        for (const [key, child] of entries) {
            if (!NAMEABLE.test(key)) {
                unnameable.push({ at, key });
                continue;
            }
            const path = `${at}.${key}`;
            paths.push({ path, value: child });
            visit(child, path);
        }
    };
    visit(data, sourceName);
    return { paths, unnameable };
}