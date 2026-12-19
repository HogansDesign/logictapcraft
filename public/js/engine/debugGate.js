// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The config's debug switch, in front of the host's logger: what the engine and the browser parts log
 * through (createLogicTapcraft() builds it from the config's `debug`). Logging/DebugGate.php in the PHP
 * port, the same rule.
 *
 * Debug on: the host's logger itself, every line as it is.
 * Debug off: a DEBUG line is dropped, and every other line keeps its message and its names, but not its
 * detail: an error anywhere in what it logs becomes its name alone (TypeError, never its message or
 * stack, which may hold a host or a token), and a context's `debug` key (DETAIL: what a line offers only
 * for debugging) is removed. The lines themselves are the same either way.
 */

/** The context key whose entries a line keeps only with debug on. */
export const DETAIL = 'debug';

/** An error's name for a line with debug off: its class (LogicTapcraftEngineError, TypeError), never its text. */
function errorName(err) {
    return err.constructor?.name || err.name || 'Error';
}

function isPlainObject(value) {
    if (value === null || typeof value !== 'object') return false;
    const proto = Object.getPrototypeOf(value);
    return proto === Object.prototype || proto === null;
}

/**
 * What a line logs, as debug off shows it: every error in it (at any depth of plain objects and lists)
 * its name alone, and a plain object's `debug` key removed. Anything else is left as it is.
 */
export function plain(value) {
    if (value instanceof Error) return errorName(value);
    if (Array.isArray(value)) return value.map(plain);
    if (!isPlainObject(value)) return value;
    const out = {};
    for (const key of Object.keys(value)) {
        if (key !== DETAIL) out[key] = plain(value[key]);
    }
    return out;
}

/**
 * The logger to log through: `log` itself with debug on; with it off, one that drops DEBUG lines and
 * hands every other line's arguments to `log` as plain() shows them. setLevel() is the host logger's own.
 * A plain object that calls the host's logger, never one built on it: a logger class with private
 * fields throws when its methods run on anything but the logger itself.
 */
export function debugGate(log, debug) {
    if (debug) return log;
    const pass = (method) => (...args) => log[method]?.(...args.map(plain));
    return {
        critical: pass('critical'),
        error: pass('error'),
        warn: pass('warn'),
        info: pass('info'),
        debug: () => {},
        setLevel: (...levels) => log.setLevel?.(...levels),
    };
}
