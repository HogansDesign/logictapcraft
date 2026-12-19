// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The host's transport, bounded in time: a request with no answer within `timeout` milliseconds fails
 * as fetch_failed, so no Tap Rules or data source waits forever, and the cache (RuleManager, DataLoader)
 * drops it, as it drops any failure, for the next call to try again. createLogicTapcraft() wraps the
 * host's transport once, with the config's timeout.
 *
 * The transport is called with a fourth argument, an AbortSignal, aborted when the time is up: a
 * transport may stop its request then (the shipped httpTransport does), or ignore it. Whichever comes
 * first, an answer, a failure or the timeout, is the one handed on; anything after it is ignored.
 */
import { LogicTapcraftError } from '../engine/errors.js';

/** Milliseconds a backend request may take when the config names no timeout. */
export const DEFAULT_TIMEOUT = 10000;

/**
 * @param {function} transport  (payloadJson, onSuccess, onError, signal): the host's backend call
 * @param {number}   timeout    milliseconds, a positive integer
 * @returns {function(string, function, function): void}
 */
export function timedTransport(transport, timeout) {
    return function timed(payloadJson, onSuccess, onError) {
        const controller = new AbortController();
        let settled = false;
        let timer;
        const once = (handler) => (...args) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            handler(...args);
        };
        const fail = once(onError);
        timer = setTimeout(() => {
            const err = new LogicTapcraftError(`The backend gave no answer within ${timeout} ms.`);
            err.reason = 'fetch_failed';
            fail(err);
            controller.abort(err);
        }, timeout);
        try {
            transport(payloadJson, once(onSuccess), fail, controller.signal);
        } catch (err) {
            // Thrown, not answered: the caller's own handling of a throwing transport stands.
            settled = true;
            clearTimeout(timer);
            throw err;
        }
    };
}
