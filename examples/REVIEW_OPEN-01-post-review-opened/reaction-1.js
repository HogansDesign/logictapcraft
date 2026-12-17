// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/*
 * Example script reaction - when a request is opened for review, the page tells the office's review log.
 * ASCII only (stored base64 via btoa/atob).
 *
 * Mechanics shown: the address read from a data source and checked before it is used; one post per
 * request per page, however often the rules run; fire and forget: the request is sent and never awaited,
 * so nothing the endpoint does, or fails to do, reaches the evaluation.
 * Data: sources.office.review_log_endpoint, sources.request.id. DOM contract: none.
 */
(() => {
    const endpoint = String((sources.office || {}).review_log_endpoint || '');
    const request = sources.request || {};

    // Only https://... or a path on this site (/...): any other address is not posted to.
    if (!/^(https:\/\/[^\s/?#]+|\/(?!\/))\S*$/.test(endpoint)) {
        console.warn('review log: not an https:// address or a path on this site; nothing was posted');
        return;
    }

    // The rules may run many times on one page: post once per request and address.
    const posted = (window._reviewOpenedPosted = window._reviewOpenedPosted || new Set());
    const key = endpoint + ' ' + String(request.id);
    if (posted.has(key)) return;
    posted.add(key);

    fetch(endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ event: 'review_opened', request_id: request.id }),
        keepalive: true,   // sent even if the page is left at once
    }).catch(() => console.warn('review log: the post failed'));
})();
