// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The 21 operators, by a rule's `operator_name`. Each takes (values, criteria) and returns a boolean.
 * Rule.OPERATOR_ENUM lists exactly these names. The PHP port's are in Services/EvaluationMethod.
 */
import { LogicTapcraftError, LogicTapcraftMissingField, LogicTapcraftUnreadableBound, notAPattern, notASet, notAValue, numberOutOfRange, rangeReversed, severalValues as severalValuesError } from './errors.js';
import { patternProblem, PATTERN_VALUE_MAX } from './pattern.js';
import { DAY_MS, firstScalar, holdsNumberOutOfTextRange, includes, isBlank, oneValue, severalValues, referencePath, dateEpoch, toFlatList, toNumber, toText, utcDayEpoch } from './values.js';

/**
 * @param {object}           context
 * @param {object}           context.paths  createPaths(): get(paths) and bound(c) over the data sources
 * @param {function(): Date} context.now    the current moment; "today" is its UTC calendar date
 * @param {object}           context.log    a devLogger-shaped logger
 * @returns {Object<string, function(*, *): boolean>}
 */
export function createOperators({ paths, now, log }) {
    /**
     * A criteria entry as its value: a data reference, "{{ source.field }}", resolves, and one that
     * resolves to nothing (isBlank: [] and [null] included) throws LogicTapcraftUnreadableBound, so a missing
     * setting can never stand in as "" or as text, and one that resolves to
     * an object (or a list with one in it) drops the rule naming the path (field_not_a_value), one that
     * holds several values drops it too (field_several_values), never judged on its first, never
     * read as "[object Object]", and one that holds a number outside isTextSafeNumber() drops it too
     * (field_number_out_of_range): its caller compares it as text (str_*). Anything else is
     * the value the author typed, as typed (Rule.criteriaProblem has checked it).
     */
    function entryValue(entry) {
        const path = referencePath(entry);
        if (path === null) return entry;
        const resolved = paths.get(path)[0];
        if (isBlank(resolved)) {
            throw new LogicTapcraftUnreadableBound(path);
        }
        if (toFlatList(resolved).some(v => v !== null && typeof v === 'object')) throw notAValue([path]);
        if (severalValues(resolved)) throw severalValuesError([path]);
        if (holdsNumberOutOfTextRange(resolved)) throw numberOutOfRange([path]);
        return oneValue(resolved);
    }

    /**
     * The value and the range of between and outside: [lower, upper], each limit a number or a data
     * reference read by paths.bound(). null (after logging the operator's ERROR line) when the value is
     * not a number or the criteria is no range; a range whose lower limit is above its upper throws
     * rangeReversed, naming its references. Order is important: never swapped.
     */
    function readRange(name, values, criteria) {
        const value = toNumber(Array.isArray(values) ? values[0] : values);
        if (!Number.isFinite(value)) {
            log.error(`${name}() - The value is not a number`);
            return null;
        }
        if (!Array.isArray(criteria)) {
            log.error(`${name}() - Unable to identify from and to.`);
            return null;
        }
        const from = paths.bound(criteria[0]);
        const to = paths.bound(criteria[1]);
        if (!Number.isFinite(from) || !Number.isFinite(to)) {
            log.error(`${name}() - Unable to identify from and to.`);
            return null;
        }
        if (from > to) throw rangeReversed(referencesIn(criteria));
        return { value, from, to };
    }

    /** The data paths a range's criteria reads, in order: what a reversed range names. */
    function referencesIn(criteria) {
        return (Array.isArray(criteria) ? criteria : []).map(referencePath).filter(p => p !== null);
    }

    /** The right-hand side of a string comparison: ["text"] or ["source.field"]. */
    function stringCriteria(criteria) {
        const entry = Array.isArray(criteria) ? criteria[0] : criteria;
        return toText(firstScalar(entryValue(entry)) ?? "");
    }

    /** The sought value of a set operator: a text, number or boolean, or the first element of an array. Nothing is "". */
    function setItem(values) {
        if (isBlank(values)) return "";
        if (["string", "number", "boolean"].includes(typeof values)) return values;
        if (Array.isArray(values)) return values[0] ?? "";
        return "";
    }

    /**
     * The members a set's reference, "{{ source.field }}", gives: the items of the list it holds, at any
     * depth. Every reference must be a list with something in it: one that is not in the data drops the rule
     * naming the path (field_missing), one that holds nothing ([], null, "", a list of only those) does too, as
     * a bound's does (LogicTapcraftUnreadableBound, blank_reference), one that holds an object, or a list with one in it, too
     * (field_not_a_value), one that holds anything else but a list was no set (field_not_a_set), and one
     * that holds a number outside isTextSafeNumber() is out of range (field_number_out_of_range).
     */
    function referenceMembers(path) {
        if (paths.missing([path]).length > 0) throw new LogicTapcraftMissingField([path]);
        const resolved = paths.get(path)[0];
        if (isBlank(resolved)) throw new LogicTapcraftUnreadableBound(path);
        if (toFlatList(resolved).some(v => v !== null && typeof v === 'object')) throw notAValue([path]);
        if (!Array.isArray(resolved)) throw notASet([path]);
        if (holdsNumberOutOfTextRange(resolved)) throw numberOutOfRange([path]);
        return toFlatList(resolved);
    }

    /**
     * The set in_set / not_in_set compare with. Each criteria entry is a nested list, a reference to a
     * list (its items), or a literal. It is never empty: Rule refuses [], and an empty reference drops the
     * rule. Null (and logged) when criteria isn't a list.
     */
    function comparisonSet(criteria, label) {
        if (!Array.isArray(criteria)) {
            log.error(`${label}() - Criteria must be an array.`);
            return null;
        }

        const set = [];
        for (const c of criteria) {
            const path = referencePath(c);
            if (Array.isArray(c)) {
                set.push(...toFlatList(c));
            } else if (path !== null) {
                set.push(...referenceMembers(path));
            } else {
                set.push(c);
            }
        }
        return set;
    }

    /**
     * A value in the data read as a number by num_*: toNumber(v). A field that is not in the data,
     * holds nothing, or holds anything that is not a number never gets here: the rule has already
     * dropped out, naming it.
     */
    const amount = (v) => toNumber(v);

    /**
     * The num_* operators. Two forms:
     *   - a sub-rule with depends [left, right] and no criteria compares the two values;
     *   - otherwise the left side is the target and the right side is the criteria: a literal, or
     *     [bound] where the bound is a literal or a data path (paths.bound).
     */
    const numBinary = (values, criteria, label, cmp) => {
        if (Array.isArray(values) && (criteria === null || criteria === '')) {
            const [left, right] = values;
            const a = amount(left), b = amount(right);
            if (isNaN(a) || isNaN(b)) {
                log.error(`${label}() - A depends value is not a number`);
                return false;
            }
            const result = cmp(a, b);
            return result;
        }

        const a = amount(firstScalar(values));
        if (isNaN(a)) {
            log.error(`${label}() - Left operand is not a number`);
            return false;
        }

        const b = Array.isArray(criteria) ? paths.bound(criteria[0]) : toNumber(criteria);

        if (isNaN(b)) {
            log.error(`${label}() - Right operand is not a number`);
            return false;
        }

        const result = cmp(a, b);
        return result;
    };

    /**
     * Every operator the engine runs, by the rule's `operator_name`. Each takes (values, criteria)
     * and returns a boolean. Rule.OPERATOR_ENUM must list exactly these names.
     */
    const operators = {
        // Existence and boolean checks
        "exists": (values) => {
            // Nothing is null, "", blank text, [] or a list of only nothing (isBlank), as for every operator.
            const result = !isBlank(values);
            return result;
        },
        // Whether a field that is in the data holds nothing: what exists is not. One that is not in the
        // data never gets here: the rule has already dropped out, naming it.
        "is_empty": (values) => isBlank(values),
        "is_true": (values) => {
            const v = firstScalar(values);
            const result = v === true || v === "true" || v === 1 || v === "1";
            return result;
        },
        "is_false": (values) => {
            const v = firstScalar(values);
            const result =
                v === false || v === "false" || v === 0 || v === "0";
            return result;
        },
        // String comparisons. An array criteria is resolved as data paths (or literals).
        "str_=": (values, criteria) => {
            const left = toText(firstScalar(values) ?? "");
            const right = stringCriteria(criteria);
            const result = left === right;
            return result;
        },
        "str_!=": (values, criteria) => {
            const left = toText(firstScalar(values) ?? "");
            const right = stringCriteria(criteria);
            const result = left !== right;
            return result;
        },
        // criteria is [pattern]: the pattern typed, or read from the data by a {{ }} reference.
        "regex": (values, criteria) => {
            // A sub-rule hands over its depends values as a list: the first is the one checked. The
            // pattern is matched against the value's characters: a number or a boolean as the text
            // str_* reads it (212 is "212", true is "true").
            const value = toText(firstScalar(values) ?? "");
            const entry = Array.isArray(criteria) ? criteria[0] : criteria;
            // A pattern read from the data is read as a text reference is (blank, several values, an
            // object drop the rule), then held to the shared syntax and its guard here, as Rule holds a
            // typed one when the rule is read: one outside drops the rule, naming the reference.
            const path = referencePath(entry);
            const pattern = path === null ? entry : toText(firstScalar(entryValue(entry)));

            try {
                // In the regex syntax both ports share, read with the u flag so it means what it means
                // on the server. The whole value must match.
                const outside = patternProblem(String(pattern));
                if (outside !== null && path !== null) throw notAPattern([path]);
                if (outside !== null) {
                    log.debug("regex() - The pattern is outside the shared regex syntax:", { outside, pattern });
                    log.error("regex() - The pattern is outside the shared regex syntax.");
                    return false;
                }
                // A value past the most a pattern is matched against drops the rule out: a match never runs long.
                const length = Array.from(value).length;
                if (length > PATTERN_VALUE_MAX) throw new LogicTapcraftError(`the value is ${length} characters, too long to match (at most ${PATTERN_VALUE_MAX})`);
                const result = new RegExp(`^(?:${pattern})$`, 'u').test(value);
                return result;
            } catch (err) {
                if (err instanceof LogicTapcraftError) throw err;
                // The engine could not run the match: the check never ran, so the rule drops out
                // rather than failing as if the value had not matched (as PCRE giving up does in PHP).
                throw new LogicTapcraftError(`the pattern could not be matched (${err.message})`);
            }
        },
        // Numeric comparisons
        "num_>":  (values, criteria) => numBinary(values, criteria, "num_>",  (a, b) => a > b),
        "num_>=": (values, criteria) => numBinary(values, criteria, "num_>=", (a, b) => a >= b),
        "num_<":  (values, criteria) => numBinary(values, criteria, "num_<",  (a, b) => a < b),
        "num_<=": (values, criteria) => numBinary(values, criteria, "num_<=", (a, b) => a <= b),
        "num_=":  (values, criteria) => numBinary(values, criteria, "num_=",  (a, b) => a === b),
        "num_!=": (values, criteria) => numBinary(values, criteria, "num_!=", (a, b) => a !== b),
        // Set membership, compared as text. A field that holds nothing never gets here: the rule has already
        // dropped out, naming it.
        "in_set": (values, criteria) => {
            const item = setItem(values);
            const set = comparisonSet(criteria, "in_set");
            if (set === null) return false;

            const result = includes(set, item);
            return result;
        },
        "not_in_set": (values, criteria) => {
            const item = setItem(values);
            const set = comparisonSet(criteria, "not_in_set");
            if (set === null) return false;

            const result = !includes(set, item);
            return result;
        },
        // Range checking: [lower, upper], literals or data paths. Inclusive; the lower limit first.
        "between": (values, criteria) => {
            const range = readRange("between", values, criteria);
            if (range === null) return false;
            const { value, from, to } = range;
            const result = value >= from && value <= to;
            return result;
        },
        // The opposite of between, and strict: below the lower limit or above the upper. A limit itself is inside.
        "outside": (values, criteria) => {
            const range = readRange("outside", values, criteria);
            if (range === null) return false;
            const { value, from, to } = range;
            const result = value < from || value > to;
            return result;
        },
        // Days between two dates: [min] or [lower, upper] (literals or data paths)
        "date_tolerance": (values, criteria) => {

            if (!Array.isArray(values) || values.length !== 2) {
                log.error("date_tolerance() - Expects two dates.");
                return false;
            }

            const [date1, date2] = values.map(dateEpoch);
            if (date1 === null || date2 === null) {
                log.error("date_tolerance() - Invalid dates.");
                return false;
            }

            const diff = Math.abs(date2 - date1) / DAY_MS;

            if (!Array.isArray(criteria) || criteria.length === 0) {
                log.error("date_tolerance() - Criteria must be a non-empty array.");
                return false;
            }

            const bounds = criteria.map(paths.bound);

            if (bounds.length === 1) {
                const [min] = bounds;
                if (isNaN(min)) {
                    log.error("date_tolerance() - Invalid min value.");
                    return false;
                }
                const result = diff >= min;
                return result;
            }

            if (bounds.length === 2) {
                const [min, max] = bounds;
                if (isNaN(min) || isNaN(max)) {
                    log.error("date_tolerance() - Invalid min or max value.");
                    return false;
                }
                // Order is important: [lower, upper], never swapped.
                if (min > max) throw rangeReversed(referencesIn(criteria));
                const result = diff >= min && diff <= max;
                return result;
            }

            log.error("date_tolerance() - Too many criteria values.");
            return false;
        },
        // Calendar days (UTC) from today to the date >= criteria: a number, or a reference read as a bound.
        "days_from_today_>=": (values, criteria) => {

            const d = dateEpoch(firstScalar(values));
            if (d === null) {
                log.error("days_from_today_>=() - Invalid date.");
                return false;
            }

            const diffDays = Math.floor((d - utcDayEpoch(now())) / DAY_MS);

            const min = (Array.isArray(criteria) ? paths.bound(criteria[0]) : toNumber(criteria));
            if (!Number.isFinite(min)) {
                log.error("days_from_today_>=() - Invalid criteria threshold.");
                return false;
            }

            const result = diffDays >= min;
            return result;
        },
        // Calendar days (UTC) from today to the date <= criteria.
        "days_from_today_<=": (values, criteria) => {

            const epoch = dateEpoch(firstScalar(values));
            if (epoch === null) {
                log.error("days_from_today_<=() - Invalid date.");
                return false;
            }

            const max = (Array.isArray(criteria) ? paths.bound(criteria[0]) : toNumber(criteria));
            if (!Number.isFinite(max)) {
                log.error("days_from_today_<=() - Invalid criteria threshold.");
                return false;
            }

            // Today is UTC midnight, so flooring counts the calendar days to the date's UTC day.
            const diffDays = Math.floor((epoch - utcDayEpoch(now())) / DAY_MS);

            const result = diffDays <= max;
            return result;
        },
        // The date's day of the month (UTC) <= criteria.
        "day_of_month_<=": (values, criteria) => {

            const epoch = dateEpoch(firstScalar(values));
            if (epoch === null) {
                log.error("day_of_month_<=() - Invalid date.");
                return false;
            }
            const day = new Date(epoch).getUTCDate();

            const max = (Array.isArray(criteria) ? paths.bound(criteria[0]) : toNumber(criteria));
            if (!Number.isFinite(max)) {
                log.error("day_of_month_<=() - Invalid criteria threshold.");
                return false;
            }

            const result = day <= max;
            return result;
        }
    };

    return operators;
}
