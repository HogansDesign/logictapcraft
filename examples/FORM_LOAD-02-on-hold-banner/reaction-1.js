// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/*
 * Example script reaction - a banner on a record that is on hold.
 * ASCII only (stored base64 via btoa/atob).
 *
 * Mechanics shown: run-once guard, reading the rule's data through `sources`, text written only as
 * text (textContent, never HTML), and re-applying when the host re-renders the form.
 * DOM contract: #record_form. Data: sources.record.hold_reason, sources.record.hold_contact.
 */
(() => {
    if (window._onHoldBannerBound) return;   // evaluation may run many times per page
    window._onHoldBannerBound = true;

    const record = (sources && sources.record) || {};
    const reason = String(record.hold_reason || 'No reason was given.');
    const contact = String(record.hold_contact || 'your supervisor');

    const apply = () => {
        const form = document.getElementById('record_form');
        if (!form || document.getElementById('on-hold-banner')) return;   // no form, or already shown

        const banner = document.createElement('div');
        banner.id = 'on-hold-banner';
        banner.className = 'logictapcraft-banner';
        banner.setAttribute('role', 'status');

        const title = document.createElement('strong');
        title.textContent = 'This record is on hold. ';
        const detail = document.createElement('span');
        detail.textContent = reason + ' Questions go to ' + contact + '.';

        banner.append(title, detail);
        form.prepend(banner);
    };

    // The host may rebuild the form: put the banner back when it does.
    new MutationObserver(apply).observe(document.body, { childList: true, subtree: true });
    apply();
})();
