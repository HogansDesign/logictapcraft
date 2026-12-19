// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * What the shipped JS tests share: a logger that records instead of printing, and a wait for what a test
 * waits for. They run under Node's own runner (`node --test`), with jsdom for a page: both are yours to
 * add, only to run these tests (`npm install --save-dev jsdom`); nothing LogicTapcraft ships needs them.
 */

/** The DevLogger's levels, by method. */
const LEVELS = { critical: 1, error: 2, warn: 3, info: 4, debug: 5, focus: 999 };

/** A devLogger-shaped logger that records each line at the levels switched on: { level, args }. */
export function recordingLogger(enabled = []) {
    const levels = new Set(enabled);
    const records = [];
    const logger = { records, setLevel: (...l) => { levels.clear(); l.forEach(x => levels.add(x)); } };
    for (const [name, level] of Object.entries(LEVELS)) {
        logger[name] = (...args) => { if (levels.has(level)) records.push({ level: name, args }); };
    }
    return logger;
}

/** How long until() waits before it gives up. */
export const UNTIL_LIMIT_MS = 2000;

/**
 * A test's wait for what it waits for, never a fixed sleep: checks ready() once each turn of the event
 * loop and resolves the moment it holds, or rejects, naming `what`, past its limit. The limit is read from
 * performance.now(), which a test that mocks Date leaves alone.
 */
export async function until(ready, what, limitMs = UNTIL_LIMIT_MS) {
    const start = performance.now();
    while (!ready()) {
        if (performance.now() - start > limitMs) throw new Error(`gave up after ${limitMs} ms waiting for ${what}`);
        await new Promise(r => setTimeout(r, 0));
    }
}
