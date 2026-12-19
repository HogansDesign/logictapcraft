// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * devLogger: the JS port's leveled console logger, for rule authors and testers.
 *
 *   devLogger.setLevel(1, 2, 4);          // CRITICAL, ERROR, INFO (names work too: 'error', 'INFO')
 *   devLogger.setLevel(999);              // focus() lines only
 *   devLogger.setLevel();                 // nothing
 *   devLogger.getLevel();                 // the levels switched on, ascending: [1, 2, 4]
 *
 *   devLogger.error("Something went wrong", { detail });
 *   devLogger.focus("Inspect this specific thing");
 *
 *   devLogger.capture(true);              // record every line printed from now on
 *   devLogger.report();                   // the record so far: { started, logs: [{ timestamp, level, args }] }
 *   devLogger.capture(false);             // stop, and print the record once
 *   devLogger.clearCaptures();            // empty the record
 *
 * Only the levels switched on are printed, and only printed lines are recorded. CRITICAL and ERROR
 * print through console.error, WARN through console.warn, the rest through console.log, so the
 * browser's own level filter works on them. A recorded argument is a JSON-safe copy (an Error keeps
 * its name, message and stack; a cycle reads "[Circular]"), so the record can be copied out whole.
 *
 * createDevLogger({ sink, clock, levels }) makes another one: `sink` is console-shaped (log, warn,
 * error), `clock` () => Date stamps recorded lines, `levels` is what starts switched on ([1]).
 */

export const LEVELS = Object.freeze({ 1: 'CRITICAL', 2: 'ERROR', 3: 'WARN', 4: 'INFO', 5: 'DEBUG', 999: 'FOCUS' });

/**
 * The road sign each level's lines lead with ("[⛔ ERROR] …"): the theme's --ltc-sign-* tokens
 * (public/css/logictapcraft-theme.css), which the PHP port names too (LogicTapcraft\Logging\LogSigns); a
 * test holds all three alike.
 */
export const SIGNS = Object.freeze({ CRITICAL: '🛑', ERROR: '⛔', WARN: '⚠️', INFO: 'ℹ️', DEBUG: '🚧', FOCUS: '🚦' });
const PRINT = Object.freeze({ CRITICAL: 'error', ERROR: 'error', WARN: 'warn', INFO: 'log', DEBUG: 'log', FOCUS: 'log' });
const NUMBER = Object.freeze(Object.fromEntries(Object.entries(LEVELS).map(([n, name]) => [name, Number(n)])));
const LEVEL_LIST = Object.entries(LEVELS).map(([n, name]) => `${n} ${name}`).join(', ');

/**
 * A JSON-safe copy of one logged argument. Never throws: what can't be read says so in place.
 * `ancestors` holds the objects above this one, so a cycle is named, and a value seen twice
 * side by side is copied twice.
 */
export function serializeArg(value, ancestors = new Set()) {
    switch (typeof value) {
        case 'undefined': return '[undefined]';
        case 'bigint': return `${value}n`;
        case 'symbol': return value.toString();
        case 'function': return `[Function ${value.name || 'anonymous'}]`;
        case 'number': return Number.isFinite(value) ? value : String(value);
        case 'object': break;
        default: return value;
    }
    if (value === null) return null;
    if (ancestors.has(value)) return '[Circular]';

    if (value instanceof Error) {
        const copy = { name: value.name, message: value.message, stack: value.stack };
        for (const key of Object.keys(value)) copy[key] = serializeArg(value[key], new Set([...ancestors, value]));
        if (value.cause !== undefined) copy.cause = serializeArg(value.cause, new Set([...ancestors, value]));
        return copy;
    }
    if (value instanceof Date) return Number.isNaN(value.getTime()) ? '[Invalid Date]' : value.toISOString();
    if (typeof value.nodeType === 'number' && typeof value.nodeName === 'string') {
        return `[${value.nodeName}${value.id ? '#' + value.id : ''}]`;
    }

    const inside = new Set([...ancestors, value]);
    if (Array.isArray(value)) return value.map(v => serializeArg(v, inside));
    if (value instanceof Map) return { '[Map]': [...value].map(([k, v]) => [serializeArg(k, inside), serializeArg(v, inside)]) };
    if (value instanceof Set) return { '[Set]': [...value].map(v => serializeArg(v, inside)) };

    const copy = {};
    for (const key of Object.keys(value)) {
        try {
            copy[key] = serializeArg(value[key], inside);
        } catch {
            copy[key] = '[Unreadable]';
        }
    }
    return copy;
}

/**
 * @param {object}   [options]
 * @param {object}   [options.sink]    console-shaped: log, warn, error
 * @param {function} [options.clock]   () => Date, stamps recorded lines
 * @param {Array}    [options.levels]  the levels switched on at the start: CRITICAL and ERROR by default,
 *                                     so what went wrong shows with no setup (the template's production levels)
 */
export function createDevLogger({ sink = globalThis.console, clock = () => new Date(), levels = [1, 2] } = {}) {
    let enabled = new Set();
    let capturing = false;
    let record = { started: null, logs: [] };

    /** A level's number, from its number or its name (any case); null when it isn't one. */
    function levelOf(given) {
        if (typeof given === 'number' && LEVELS[given] !== undefined) return given;
        if (typeof given === 'string' && NUMBER[given.toUpperCase()] !== undefined) return NUMBER[given.toUpperCase()];
        return null;
    }

    /**
     * Switches on exactly the levels given (none: logging off) and answers what is on. A level that
     * isn't one changes nothing: a typo never silences the console.
     */
    function setLevel(...given) {
        const wanted = given.map(levelOf);
        const invalid = given.filter((_, i) => wanted[i] === null);
        if (invalid.length > 0) {
            sink.warn(`[${SIGNS.WARN} devLogger] Invalid log level: ${invalid.map(v => JSON.stringify(v)).join(', ')}.`
                + ` The levels are ${LEVEL_LIST}. Levels unchanged: [${getLevel().join(', ')}].`);
            return getLevel();
        }
        enabled = new Set(wanted);
        return getLevel();
    }

    function getLevel() {
        return [...enabled].sort((a, b) => a - b);
    }

    function log(name, args) {
        if (!enabled.has(NUMBER[name])) return;
        sink[PRINT[name]](`[${SIGNS[name]} ${name}]`, ...args);
        if (capturing) {
            record.logs.push({ timestamp: clock().toISOString(), level: name, args: args.map(a => serializeArg(a)) });
        }
    }

    /** The record so far, as a copy: { started, logs }. */
    function report() {
        return { started: record.started, logs: record.logs.map(entry => ({ ...entry })) };
    }

    /** capture(true) starts a fresh record; capture(false) stops, prints the record once and answers it. */
    function capture(on = true) {
        if (on) {
            capturing = true;
            record = { started: clock().toISOString(), logs: [] };
            sink.log('[🟢 Capture] devLogger is recording what it prints.');
            return undefined;
        }
        capturing = false;
        const kept = report();
        sink.log(`[🔴 Capture] devLogger stopped recording. 📎 Report: ${kept.logs.length} entries`, kept);
        return kept;
    }

    function clearCaptures() {
        record = { started: capturing ? clock().toISOString() : null, logs: [] };
        sink.log(capturing ? '[🟢 Capture] devLogger record emptied; still recording.' : '[🔴 Capture] devLogger record emptied.');
    }

    setLevel(...levels);

    return {
        critical: (...args) => log('CRITICAL', args),
        error: (...args) => log('ERROR', args),
        warn: (...args) => log('WARN', args),
        info: (...args) => log('INFO', args),
        debug: (...args) => log('DEBUG', args),
        focus: (...args) => log('FOCUS', args),
        setLevel,
        getLevel,
        capture,
        isCapturing: () => capturing,
        report,
        clearCaptures,
        levels: LEVELS,
    };
}

const devLogger = createDevLogger();

export default devLogger;
