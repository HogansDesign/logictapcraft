// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The engine's two kinds of failure, and how a failure reads to a person.
 */

/**
 * An error LogicTapcraft throws, whose message LogicTapcraft wrote: a rule refused, a field missing, a source
 * that can't be had, a config that isn't one. Its text is shown (in engine_error, to a caller) whatever
 * the config's debug. Any other error is foreign (the network's, a host's, a script's, the browser's
 * own): its text is detail, shown only with debug on (failureDetail(), debugGate()). LogicTapcraftException
 * in the PHP port. Its name stays "Error": it reads as any error does.
 */
export class LogicTapcraftError extends Error {}

/**
 * Raised when the engine cannot reach a verdict: a malformed rule, an unimplemented operator, a tap's
 * rules that would not load. Distinct from a rule that evaluated correctly and failed. `reason` and
 * `context` are what its entry in engine_error's `dropped` carries (evaluation_failed when nothing more
 * is known), as LogicTapcraftEngineError.php's.
 */
export class LogicTapcraftEngineError extends LogicTapcraftError {
    constructor(message, { reason = 'evaluation_failed', context = {} } = {}) {
        super(message);
        this.reason = reason;
        this.context = context;
    }
}

/**
 * Raised by an operator when a {{ }} reference in its criteria resolves to nothing (isBlank: null, "",
 * blank text, or a list of only those). The rule (or sub-rule) can't be evaluated: it drops out of the
 * set alone, and engine_error names the field.
 */
export class LogicTapcraftUnreadableBound extends LogicTapcraftError {
    constructor(path) {
        super(`This check cannot run because "${path}" is blank. Have it set, then try again.`);
        this.reason = 'blank_reference';
        this.context = { path };
    }
}

/**
 * A rule whose target or depends names a field that is not in the data (the source, or a field along
 * the way, isn't there). The engine can't check it: the rule (or sub-rule) drops out of the set,
 * nothing under it runs, and engine_error names the field (field_missing); the rest of the set still
 * runs. A field that is there and holds nothing is blank (LogicTapcraftBlankField), not missing.
 * MissingFieldException.php words it the same.
 */
export class LogicTapcraftMissingField extends LogicTapcraftError {
    constructor(paths) {
        super(`This check cannot run because "${[].concat(paths).join(', ')}" is not in the data.`);
        this.reason = 'field_missing';
        this.context = { fields: [].concat(paths) };
    }
}

/**
 * A rule whose target or depends names a field that is in the data but holds nothing (null, "", blank
 * text, [] or a list of only nothing, as isBlank reads it). The operator has nothing to judge, so the
 * rule (or sub-rule) drops out of the set, nothing under it runs, and engine_error names the field
 * (field_blank); the rest of the set still runs. BlankFieldException.php words it the same.
 */
export class LogicTapcraftBlankField extends LogicTapcraftError {
    constructor(paths) {
        super(`This check cannot run because "${[].concat(paths).join(', ')}" is blank. Have it set, then try again.`);
        this.reason = 'field_blank';
        this.context = { fields: [].concat(paths) };
    }
}

/**
 * A field, or a {{ }} reference, that holds an object (or a list with one in it) where a value is
 * judged: the rule (or sub-rule) drops out naming it, field_not_a_value. LogicTapcraftEngineError::notAValue()
 * in the PHP port writes it the same.
 */
export function notAValue(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" holds an object, not a value. Point the rule at a field inside it.`,
        { reason: 'field_not_a_value', context: { fields } });
}

/**
 * A regex pattern read from a {{ }} reference that is outside the regex syntax both ports share, or
 * that the shared guard refuses (Rule refuses a typed one when the rule is read): the rule (or
 * sub-rule) drops out naming the reference, field_not_a_pattern. LogicTapcraftEngineError::notAPattern()
 * in the PHP port writes it the same.
 */
export function notAPattern(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" is not a pattern in the regex syntax both engines share.`,
        { reason: 'field_not_a_pattern', context: { fields } });
}

/**
 * A range, [lower, upper], whose lower limit is above its upper once its {{ }} references are read:
 * order is important, and no range is ever swapped. The rule (or sub-rule) drops out naming the
 * references, range_reversed. A typed range never gets here: Rule refuses it when the rule is read.
 * LogicTapcraftEngineError::rangeReversed() in the PHP port writes it the same.
 */
export function rangeReversed(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because ${fields.length > 0 ? `"${fields.join(', ')}"` : 'its range'} puts the lower limit above the upper. Send the range as [lower, upper].`,
        { reason: 'range_reversed', context: { fields } });
}

/**
 * A field that is_true or is_false reads and that is not a boolean (isBooleanValue()): the rule (or
 * sub-rule) drops out naming it, field_not_a_boolean, never failed as if it were judged.
 * LogicTapcraftEngineError::notABoolean() in the PHP port writes it the same.
 */
export function notABoolean(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" is not true or false. Send true, false, 1, 0, "true" or "false".`,
        { reason: 'field_not_a_boolean', context: { fields } });
}

/**
 * A field, or a {{ }} reference, that an operator reads as one value and that holds several (a list of
 * more than one, once a list of one is read as its value): the rule (or sub-rule) drops out naming it,
 * field_several_values, never judged on its first. LogicTapcraftEngineError::severalValues() in the PHP
 * port writes it the same.
 */
export function severalValues(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" holds several values, not one. Point the rule at one of them, or send one value.`,
        { reason: 'field_several_values', context: { fields } });
}

/**
 * A {{ }} reference in a set's criteria that holds one value, not a list (text, a number, a boolean; one
 * that holds nothing is blank_reference): no set was provided, so the rule (or sub-rule) drops out naming it, field_not_a_set.
 * LogicTapcraftEngineError::notASet() in the PHP port writes it the same.
 */
export function notASet(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" is not a list. Send it as a list, even of one value.`,
        { reason: 'field_not_a_set', context: { fields } });
}

/**
 * A field, or a {{ }} reference, that a number operator reads and that is not a number (toNumber() is
 * NaN): the rule (or sub-rule) drops out naming it, field_not_a_number. LogicTapcraftEngineError::notANumber()
 * in the PHP port writes it the same.
 */
export function notANumber(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" is not a number. Write it as 1200 or -19.99.`,
        { reason: 'field_not_a_number', context: { fields } });
}

/**
 * A field, or a {{ }} reference, that str_* or a set would write as text and that holds a number outside
 * isTextSafeNumber() (past 9007199254740991, or nearer 0 than 0.000001): the rule (or sub-rule) drops
 * out naming it, field_number_out_of_range. LogicTapcraftEngineError::numberOutOfRange() in the PHP port
 * writes it the same.
 */
export function numberOutOfRange(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" is a number too large or too small to compare as text. Send it as text.`,
        { reason: 'field_number_out_of_range', context: { fields } });
}

/**
 * A field that a date operator reads and that is not a date (dateEpoch() is null): the rule (or
 * sub-rule) drops out naming it, field_not_a_date. LogicTapcraftEngineError::notADate() in the PHP port
 * writes it the same.
 */
export function notADate(fields) {
    return new LogicTapcraftEngineError(
        `This check cannot run because "${fields.join(', ')}" is not a date. Write it as 2026-11-15 or 2026-11-15 20:00:00.`,
        { reason: 'field_not_a_date', context: { fields } });
}

/**
 * What engine_error says went wrong: the message of an error LogicTapcraft threw (LogicTapcraftError: a rule
 * refused, a field missing, a pattern that could not be matched); a foreign one's (the network's, a
 * host's, the browser's own, a thrown string) only with the config's debug on, else the fixed fallback.
 * Never "undefined", "[object Object]" or blank. LogicTapcraftService::failureDetail() in the PHP port.
 */
export function failureDetail(err, fallback, debug = false) {
    const message = err instanceof Error ? err.message.trim() : (typeof err === 'string' ? err.trim() : '');
    return message !== '' && (err instanceof LogicTapcraftError || debug) ? message : fallback;
}