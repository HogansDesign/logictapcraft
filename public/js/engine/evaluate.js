// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * Evaluates one tap's rules: each active rule in sequence order, its sub-rules in theirs when it passes
 * (an inactive one presented as a pass by default, never evaluated), and the answer.
 * Pure logic: the rules and data are handed in, and reactions go out through `react`, so nothing here
 * touches a page or a network. The PHP port's is Services/LogicTapcraftService.
 */
import Rule from '../Rule.js';
import { LogicTapcraftBlankField, LogicTapcraftEngineError, LogicTapcraftMissingField, failureDetail, notADate, notANumber, notAValue, numberOutOfRange , severalValues as severalValuesError , notABoolean } from './errors.js';
import { createOperators } from './operators.js';
import { createPaths } from './paths.js';
import { dateEpoch, holdsNumberOutOfTextRange, isBlank, oneValue, referencePath, toFlatList, toNumber , severalValues , isBooleanValue } from './values.js';
import { dropped, logDropped, finalEvaluationSummary } from './conclusion.js';

/**
 * The operator for which a field that is not in the data, or holds nothing, is an answer: exists asks
 * exactly that. Every other operator but is_empty (below) needs a value to judge, so a rule whose field
 * is missing or blank drops out, naming it. The PHP port's is LogicTapcraftService::ANSWERS_NOTHING.
 */
export const ANSWERS_NOTHING = new Set(['exists']);

/**
 * The operator for which a field that is there and holds nothing, or an object, is an answer: is_empty
 * asks whether it holds anything. A field that is not in the data is unknown, never empty, so it drops
 * the rule as for every other operator. The PHP port's is LogicTapcraftService::ANSWERS_EMPTY.
 */
export const ANSWERS_EMPTY = new Set(['is_empty']);

/**
 * The operators that seek a value in a set. A field that is there and holds nothing is judged: whether
 * nothing is a member is their question. The PHP port's is LogicTapcraftService::SET_OPERATORS.
 */
export const SET_OPERATORS = new Set(['in_set', 'not_in_set']);

/** The operators that read booleans. The PHP port's is LogicTapcraftService::BOOLEAN_OPERATORS. */
export const BOOLEAN_OPERATORS = new Set(['is_true', 'is_false']);

/** The operators that read dates. The PHP port's is LogicTapcraftService::DATE_OPERATORS. */
export const DATE_OPERATORS = new Set(['date_tolerance', 'days_from_today_>=', 'days_from_today_<=', 'day_of_month_<=']);

/** The operators that read numbers from the data. The PHP port's is LogicTapcraftService::NUMBER_OPERATORS. */
export const NUMBER_OPERATORS = new Set(['num_>', 'num_>=', 'num_<', 'num_<=', 'num_=', 'num_!=', 'between', 'outside']);

/** The operators that compare values as text. The PHP port's is LogicTapcraftService::TEXT_OPERATORS. */
export const TEXT_OPERATORS = new Set(['str_=', 'str_!=', 'in_set', 'not_in_set', 'regex']);

/** The most microseconds a time may hold: the hits tables' int unsigned (Run::MOST_US). */
export const MOST_US = 4294967295;

/**
 * 'data source "policy" is unavailable (no_record; loaded with {"foreign_key":"x"}); it reads
 * "policy.max_days"', as LogicTapcraftService::unavailableMessage() writes it.
 */
function unavailableMessage(source, { reason, detail = null, criteria = null }, paths) {
    let because = reason + (detail !== null && detail !== undefined ? `: ${detail}` : '');
    // Rule.jsonText(), as Rule::jsonText() writes it in PHP: a number past text is <number out of range>.
    if (criteria !== null && criteria !== undefined) because += `; loaded with ${Rule.jsonText(criteria)}`;
    return `data source "${source}" is unavailable (${because}); it reads ${paths.map(p => `"${p}"`).join(', ')}`;
}

/** The id and sequence of a row that could not be read: each a whole number as given ("3.000" too), or null. */
function rowRef(row) {
    // A number past what Rule reads (an id past 2^53 - 1, a sequence past MOST_RULES) is unreadable, so
    // neither port reads a different number than the other.
    const whole = (v, most) => {
        const n = Number.isInteger(v) ? v : (typeof v === 'string' && /^\d+(\.0{1,3})?$/.test(v)) ? Number(v) : null;
        return n === null || n > most ? null : n;
    };
    const get = key => (row !== null && typeof row === 'object' ? row[key] : undefined);
    return { id: whole(get('id'), Number.MAX_SAFE_INTEGER), sequence: whole(get('sequence'), Rule.MOST_RULES) };
}

/** The column a Rule refusal names ("Invalid criteria value: …" is criteria), or null. */
function refusedColumn(refusal) {
    let m = /^Invalid ([\w.]+) value\b/.exec(refusal);
    if (m) return m[1];
    m = /^(sub_rule|Reaction) (?:is )?missing required key: (\w+)/.exec(refusal);
    return m ? `${m[1].toLowerCase()}.${m[2]}` : null;
}

/** The reason code and context of what a rule threw. */
const classify = (err) => (typeof err?.reason === 'string'
    ? [err.reason, err.context ?? {}]
    : ['evaluation_failed', {}]);

/** A rule as given, or a stored row read through Rule.fromObject(). */
function read(row) {
    if (row instanceof Rule) return row;
    if (row === null || typeof row !== 'object') {
        throw new LogicTapcraftEngineError('the row is not an object of columns');
    }
    return Rule.fromObject(row);
}

/**
 * True for a rule that says it is switched off: a Rule whose active is false, or a row whose active is
 * 0, false or "0". It is checked before anything else in the row is read, so such a rule never reaches
 * an evaluation: not the result, its reactions or engine_error, even when the rest of the row is
 * broken. A row with no active is read, and refused (row_refused): active is required. An active Rule refuses (null, "yes", 2) is not inactive: the row is read,
 * and refused. Mirrors LogicTapcraftService::inactive().
 */
function inactive(row) {
    if (row instanceof Rule) return !row.active;
    if (row === null || typeof row !== 'object') return false;
    return row.active === 0 || row.active === false || row.active === '0';
}

/**
 * Evaluates every active rule in the set; an inactive one is skipped (inactive()). A rule that can't be evaluated takes ITSELF out of the set and
 * nothing else with it: the surviving rules still RESTRICT, still WARN and still fire their
 * reactions, and the failures are reported alongside the verdict they reach. That covers a row Rule
 * refuses, a {{ }} reference that resolves to nothing (null, "" or blank text), and a rule that reads a
 * source that could not be had (not loaded, or not JSON): a source that is down takes out only the
 * rules that read it, never the run. The caller turns a set that is not a list into engineUnevaluated().
 *
 * @param {Array<Rule|object>} rules    the Tap Rules for (type, area), as Rule objects or stored rows,
 *                                      in the order to evaluate them; each active row is read through
 *                                      Rule.fromObject() as it is reached
 * @param {object}             context
 * @param {string}             context.type
 * @param {string}             context.area
 * @param {function(): object} context.sources  the data sources the rules read
 * @param {object} [context.unavailable]  source name => { reason, detail, criteria }: why it could not be
 *                                        had; every rule or sub-rule that reads it drops out
 * @param {function(): Date}   context.now      the current moment ("today" is its UTC date)
 * @param {object}             context.log      a devLogger-shaped logger
 * @param {boolean}  [context.debug]  the config's debug: each rule's DEBUG line is built, and an error's own text may show
 * @param {function(object[]): void} [context.react]  runs the reactions a rule's outcome triggers
 * @param {object} [context.timings]  when given, filled as each parent rule is done: its sequence => its time with its
 *                                    sub-rules, in whole microseconds (a rule whose sequence can't be read is not
 *                                    timed). Left out, nothing is timed. Mirrors LogicTapcraftService's ruleElapsedUs
 * @param {function(): number} [context.clock]  milliseconds, as performance.now() counts them
 * @returns {object} the result shape
 */
export function evaluateTapRules(rules, { type, area, sources, now, log, debug = false, react = () => {}, unavailable = {}, timings = null, clock = () => performance.now() }) {
    // The operators and paths say what went wrong but not where: their ERROR lines carry the rule
    // (and sub-rule) being evaluated, so an author reading only errors can find it.
    // A plain object that calls the host's logger, never one built on it: a logger class with private
    // fields throws when its methods run on anything but the logger itself.
    let at = null;
    const scoped = {
        debug: (...args) => log.debug(...args),
        info: (...args) => log.info(...args),
        warn: (...args) => log.warn(...args),
        error: (...args) => log.error(...args, ...(at ? [{ rule: { ...at } }] : [])),
    };
    const paths = createPaths(sources, scoped);
    /**
     * A DEBUG line's words for a check, and the value behind each {{ }} reference in its criteria: { checked, references? },
     * references only when the criteria hold one. The same words as the PHP port's, and the Practice Lane's Run it.
     */
    const checkedAndReferences = (fields, operator, criteria) => {
        const checked = `${fields.join(', ')} ${operator}${criteria === null || criteria === undefined ? '' : ` ${Rule.jsonText(criteria)}`}`;
        const read = (Array.isArray(criteria) ? criteria : []).map(referencePath).filter(r => r !== null);
        return read.length ? { checked, references: Object.fromEntries(read.map(r => [r, paths.get([r])[0]])) } : { checked };
    };
    /**
     * A DEBUG line's message: the text its outcome shows, the warning when the WARN branch is taken, else its pass or
     * fail text; { message } only when that text isn't blank. The same as the PHP port's (outcomeMessage()).
     */
    const outcomeMessage = (node, passed) => {
        const text = (passed ? node.on_pass : node.on_fail) === 'WARN' ? node.warn : (passed ? node.pass : node.fail);
        return typeof text === 'string' && text !== '' ? { message: text } : {};
    };
    const operators = createOperators({ paths, now, log: scoped });

    // An area with nothing to enforce passes: an unconfigured area must never gate anything. But
    // zero rules looks the same on screen as a checklist that ran and found nothing, so say so in
    // the console.
    const results = [];
    const engineErrors = [];
    let skipped = 0;
    const skip = (row) => {
        skipped++;
        log.debug('Rule is inactive and was skipped: an inactive rule never runs.', { rule: rowRef(row) });
    };

    // Evaluated in sequence order, whatever order the set came in: each row by the sequence it states,
    // before anything else in it is read, so its log lines and engine_error entries come in that order
    // too. A row whose sequence can't be read goes last. The store keeps a sequence unique in its (type,
    // area); the sort is stable, so rules that share one keep the order given.
    const place = (row) => rowRef(row).sequence ?? Rule.MOST_RULES + 1;
    const ordered = [...rules].sort((a, b) => place(a) - place(b));

    for (const row of ordered) {
        // Every row states active (Rule refuses one that does not), so this is the one check.
        if (inactive(row)) {
            skip(row);
            continue;
        }
        // Each parent timed with its sub-rules, only when the run is recorded.
        const timed = timings ? rowRef(row).sequence : null;
        const started = timed !== null ? clock() : 0;
        try {
            evaluateRow(row);
        } finally {
            if (timed !== null && timed >= 1) timings[timed] = Math.min(MOST_US, Math.max(0, Math.floor((clock() - started) * 1000)));
        }
    }

    /** One active row: read, evaluated, its result or its engine_error entry kept. */
    function evaluateRow(row) {
        let rule;
        try {
            rule = read(row);
        } catch (err) {
            const detail = failureDetail(err, 'the rule could not be read', debug);
            // One ERROR line per rule dropped (its names; the whole entry at DEBUG).
            const entry = dropped(rowRef(row), 'row_refused', detail, { column: refusedColumn(detail) });
            engineErrors.push(entry);
            logDropped(log, 'Rule could not be read and was SKIPPED; the rest of the set still applies.', entry);
            // The parser's own words for a column that isn't valid JSON, for the author fixing it by hand.
            if (err?.cause !== undefined) log.debug('The rule could not be read; the cause:', { exception: err.cause });   // PSR-3's key for an error, as every line
            return;
        }
        at = { id: rule.id, sequence: rule.sequence };
        try {
            const parsedTarget = typeof rule.target === "string" ? JSON.parse(rule.target) : rule.target;
            if (!Array.isArray(parsedTarget)) {
                throw new LogicTapcraftEngineError(`target is ${JSON.stringify(rule.target)}, which is not an array`, { reason: 'target_not_array', context: { target: rule.target } });
            }

            const evalResult = evaluateRule({...rule, target: parsedTarget}, engineErrors);

            results.push({
                id: rule.id,
                type: rule.type,
                area: rule.area,
                sequence: rule.sequence,
                passed: evalResult.passed,
                on_fail: rule.on_fail,
                on_pass: rule.on_pass,
                target: rule.target,
                operator: evalResult.operator,
                criteria: evalResult.criteria,
                pass: rule.pass,
                fail: rule.fail,
                warn: rule.warn,
                sub_rule: evalResult.sub_rule ?? null,
                reaction: rule.reaction
            });
        } catch (err) {
            const detail = failureDetail(err, 'the rule could not be evaluated', debug);
            const [reason, context] = classify(err);
            const entry = dropped({ id: rule.id, sequence: rule.sequence }, reason, detail, context);
            engineErrors.push(entry);
            logDropped(log, 'Rule could not be evaluated and was SKIPPED; the rest of the set still applies.', entry);
        }
    }
    at = null;
    if (skipped === rules.length) {
        log.error('LogicTapcraft Tap Rules are EMPTY: nothing was enforced. The area has no rules, or all are inactive.', { type, area });
    }

    const where = { ...(type !== undefined ? { type } : {}), ...(area !== undefined ? { area } : {}) };
    const summary = finalEvaluationSummary(results, engineErrors, log, where);

    // Reactions fire once the verdict is reached, and only those the result lists: a rule that dropped
    // out triggers nothing.
    if (summary.reactions.length > 0) {
        react(summary.reactions);
    }
    return summary;

    /**
     * Throws when the paths a rule (or sub-rule) reads reach a source that could not be had, so it drops
     * out of the set naming the source, why, the criteria it was loaded with and the paths it reads.
     */
    function refuseUnavailable(fields, criteria) {
        if (Object.keys(unavailable).length === 0) return;
        const entries = Array.isArray(criteria) ? criteria
            : (criteria !== null && typeof criteria === 'object') ? Object.values(criteria) : [criteria];
        const paths = (Array.isArray(fields) ? fields : []).filter(f => typeof f === 'string');
        for (const entry of entries) {
            const reference = referencePath(entry);
            if (reference !== null) paths.push(reference);
        }
        const bySource = new Map();
        for (const path of new Set(paths)) {
            const source = path.split('.')[0];
            bySource.set(source, [...(bySource.get(source) ?? []), path]);
        }
        for (const [source, read] of bySource) {
            if (Object.hasOwn(unavailable, source)) {
                const why = unavailable[source];
                throw new LogicTapcraftEngineError(unavailableMessage(source, why, read), { reason: 'source_unavailable', context: {
                    source, source_reason: why.reason, detail: why.detail ?? null, criteria: why.criteria ?? null, reads: read,
                } });
            }
        }
    }

    /**
     * Every operator but exists (and is_empty and the sets, once their field is in the data) confirms it has a value to
     * judge before it runs: a rule's target or a
     * sub-rule's depends that names a field not in the data throws LogicTapcraftMissingField, and one whose
     * field holds nothing (isBlank) throws LogicTapcraftBlankField, so the rule drops out naming the field,
     * nothing under it running. Never a verdict on nothing.
     */
    function refuseNothingToJudge(operator_name, fields) {
        if (ANSWERS_NOTHING.has(operator_name)) return;
        const absent = paths.missing(fields ?? []);
        if (absent.length > 0) throw new LogicTapcraftMissingField(absent);
        if (ANSWERS_EMPTY.has(operator_name)) return;
        const blank = (fields ?? []).filter(f => typeof f === 'string' && isBlank(paths.get([f])));
        if (blank.length > 0 && !SET_OPERATORS.has(operator_name)) throw new LogicTapcraftBlankField(blank);
        refuseObject(fields ?? []);
        refuseSeveral(fields ?? []);
        refuseNotABoolean(operator_name, fields ?? []);
        refuseNotANumber(operator_name, fields ?? []);
        refuseNumberOutOfTextRange(operator_name, fields ?? []);
        refuseNotADate(operator_name, fields ?? []);
    }

    /**
     * An operator judges a value, never an object: a field holding an object, or a list with one in it,
     * drops the rule out naming it (field_not_a_value), never read as "[object Object]".
     */
    function refuseObject(fields) {
        const isObject = v => v !== null && typeof v === 'object' && !Array.isArray(v);
        const objects = fields.filter(f => toFlatList(paths.get([f])).some(isObject));
        if (objects.length > 0) {
            throw notAValue(objects);
        }
    }

    /**
     * An operator reads one value from each field: a field holding several (a list of more than one, once a
     * list of one is read as its value) drops the rule out naming it (field_several_values), never judged
     * on its first.
     */
    function refuseSeveral(fields) {
        const several = fields.filter(f => severalValues(paths.get([f])[0]));
        if (several.length > 0) throw severalValuesError(several);
    }

    /**
     * is_true and is_false judge only booleans (isBooleanValue): a field holding anything else ("yes",
     * 7, "TRUE") drops the rule out naming it (field_not_a_boolean), never failed as if it were judged.
     */
    function refuseNotABoolean(operator_name, fields) {
        if (!BOOLEAN_OPERATORS.has(operator_name)) return;
        const notBooleans = fields.filter(f => !isBooleanValue(oneValue(paths.get([f])[0])));
        if (notBooleans.length > 0) throw notABoolean(notBooleans);
    }

    /**
     * A number operator judges only numbers (toNumber): a field holding anything else (text that is not
     * number text, a boolean) drops the rule out naming it
     * (field_not_a_number), never failed as if it were a number.
     */
    function refuseNotANumber(operator_name, fields) {
        if (!NUMBER_OPERATORS.has(operator_name)) return;
        const notNumbers = fields.filter(f => Number.isNaN(toNumber(paths.get([f])[0])));
        if (notNumbers.length > 0) throw notANumber(notNumbers);
    }

    /**
     * A text operator writes a number as text only inside isTextSafeNumber(): a field holding a number
     * past 9007199254740991, or nearer 0 than 0.000001 (or a list with one), drops the rule out naming it
     * (field_number_out_of_range), never compared as 1e+21 or a rounded whole number.
     */
    function refuseNumberOutOfTextRange(operator_name, fields) {
        if (!TEXT_OPERATORS.has(operator_name)) return;
        const outside = fields.filter(f => holdsNumberOutOfTextRange(paths.get([f])));
        if (outside.length > 0) throw numberOutOfRange(outside);
    }

    /**
     * A date operator judges only dates (dateEpoch): a field holding anything else drops the rule out
     * naming it (field_not_a_date), never read as some other date or failed as if it were one.
     */
    function refuseNotADate(operator_name, fields) {
        if (!DATE_OPERATORS.has(operator_name)) return;
        const notDates = fields.filter(f => toFlatList(paths.get([f])).some(v => dateEpoch(v) === null));
        if (notDates.length > 0) {
            throw notADate(notDates);
        }
    }

    /**
     * Evaluates one rule, then (when it passed) its sub-rules.
     *
     * @param rule
     * @param engineErrors  collects a dropped() entry for any sub-rule that could not be evaluated
     */
    function evaluateRule(rule, engineErrors) {
        const {target, operator_name, criteria, sub_rule, on_pass, on_fail} = rule;

        let targetValue = paths.get(target).map(oneValue).flat();
        if (targetValue.length === 1) {
            targetValue = targetValue[0];
        }

        let passed;

        if (!operators[operator_name]) {
            // Unreachable while Rule.OPERATOR_ENUM and the operator table agree. If they diverge,
            // failing the rule would read as a silent pass under on_fail LOG, so it is an engine error.
            throw new LogicTapcraftEngineError(`Unsupported operator: ${operator_name}`, { reason: 'unsupported_operator', context: { operator: operator_name } });
        }
        refuseUnavailable(target, criteria);

        // A target field not in the data (LogicTapcraftMissingField) or holding nothing (LogicTapcraftBlankField),
        // and a reference in the criteria that resolves to nothing (LogicTapcraftUnreadableBound), drop the
        // rule out, its sub-rules never running.
        refuseNothingToJudge(operator_name, target);
        passed = operators[operator_name](targetValue, criteria);
        // The one DEBUG line per rule: what it read and what it decided (LogicTapcraftService.php's too). Built with debug on alone.
        if (debug) {
            log.debug('Rule evaluated:', { rule: { id: rule.id, sequence: rule.sequence }, operator: operator_name, target, read: targetValue, criteria, passed,
                ...checkedAndReferences(target, operator_name, criteria), ...outcomeMessage(rule, passed) });
        }

        const subResults = [];
        if (passed && sub_rule) {
            const subRules = Array.isArray(sub_rule) ? sub_rule : [sub_rule];

            // Each sub-rule stands alone, in its own sequence order (5.1, 5.2; stable: a shared sequence
            // keeps the stored order), named by that sequence everywhere. An inactive one is presented,
            // never evaluated: nothing it reads is read, and it passes by default, marked inactive,
            // triggering no reaction and no warning.
            const ordered = [...subRules].sort((a, b) => Rule.place(a.sequence) - Rule.place(b.sequence));

            // The same isolation as the rule loop, one level down: a sub-rule that can't be evaluated
            // removes ITSELF; its siblings still apply. Each result is a copy: a host may cache the tap's
            //  objects for the life of the page.
            for (const sub of ordered) {
                at = { id: rule.id, sequence: sub.sequence };
                if (!sub.active) {
                    log.debug('sub_rule is inactive: presented as a pass, never evaluated.', { rule: { ...at } });
                    subResults.push({ ...sub, passed: true, inactive: true });
                    continue;
                }
                try {
                    const subEval = evaluateSubRule(sub);
                    subResults.push({...subEval, inactive: false});
                } catch (err) {
                    const detail = failureDetail(err, 'the sub_rule could not be evaluated', debug);
                    const [reason, context] = classify(err);
                    const entry = dropped({ id: rule.id, sequence: sub.sequence }, reason, detail, context);
                    engineErrors.push(entry);
                    logDropped(log, 'sub_rule could not be evaluated and was SKIPPED; its siblings still apply.', entry);
                }
            }
            at = { id: rule.id, sequence: rule.sequence };
        }

        const result = {
            passed,
            operator: operator_name,
            criteria,
            on_pass,
            on_fail,
            sub_rule: subResults
        };

        return result;
    }

    /** Evaluates one sub-rule against its `depends` values. */
    function evaluateSubRule(subRule) {
        const {depends, operator_name, criteria} = subRule;

        const values = Array.isArray(depends)
            ? depends.flatMap(dep => paths.get(dep).map(oneValue))
            : [];

        if (!operators[operator_name]) {
            // Unreachable while Rule.validateSubRule checks the operator against OPERATOR_ENUM; kept so
            // Tap Rules built some other way still fail as an engine error, never as a silent pass.
            throw new LogicTapcraftEngineError(`Unsupported sub_rule operator: ${operator_name}`, { reason: 'unsupported_operator', context: { operator: operator_name } });
        }
        refuseUnavailable(depends, criteria);

        refuseNothingToJudge(operator_name, depends);

        const passed = operators[operator_name](values, criteria);

        if (debug) {
            log.debug('sub_rule evaluated:', { rule: { ...at }, operator: operator_name, depends, read: values, criteria, passed,
                ...checkedAndReferences(depends, operator_name, criteria), ...outcomeMessage(subRule, passed) });
        }
        // A copy: subRule is the tap's own object, and the outcome belongs to this run.
        return {...subRule, passed};
    }
}