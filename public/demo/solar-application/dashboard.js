// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The sales manager's dashboard, a part of Acme Solar's page (module.js): the application that waits for the manager, and
 * whose it is to approve and to move to Closing; and what holds the team's applications up most. One rule is the manager's to
 * set, how long a deal may wait, and only its number: IT keeps the rest. A lender is picked on the application.
 *
 * Whose it is comes from the Tap Rules: `ask` runs them. The counts are samples (dashboard.json), and the page says so.
 */
import { noticeLines, tapcraftBadge } from './evaluation-notice.js';

/**
 * @param {object}   on
 * @param {Element}  on.within       the dashboard's section: its parts, by id, are page.html's
 * @param {function} on.make         an element from its tag, attributes and children, text as text
 * @param {object}   on.desk         what Acme Solar works out (desk.js)
 * @param {object}   on.sample       dashboard.json
 * @param {function(): {picked: ?string, sent: boolean, agent: {key: string, name: string}, tap: boolean, person: string, lead: string, amount: string}} on.now  the page as it stands
 * @param {function(string, string, string=): Promise<object>} on.ask  (lender, person, 'lender' or 'closing') => the rules' result, no run of the page's
 * @returns {{show: function, stop: function}}
 */
export function createDashboard({ within, make, desk, sample, now, ask }) {
    const $ = (id) => within.querySelector(`#${id}`);
    let turn = 0;
    const days = (n) => `${n} ${n === 1 ? 'day' : 'days'}`;

    /**
     * Whose it is to approve, and to move to Closing: what stops the agent and not the manager is the manager's. What stops both is
     * missing, or over what either may approve. With no lender picked, only what stops it at every lender that can
     * take the loan counts (at every lender, when none can). A check on who may
     * approve that could not be run answers for no one: that is what is said, and why. One on Closing alone that could not leaves only that unsaid.
     */
    async function whose({ picked, agent, person, lead }) {
        const all = Object.keys(desk.lenders);
        const able = all.filter(id => desk.against(id).length === 0);
        const lenders = picked ? [picked] : able.length ? able : all;
        const over = (sequence) => sample.approval.includes(sequence);
        const notRun = new Map();   // by rule, the engine's words; one with no rule is the whole set's
        let late = false;   // past the manager's own limit on how long a deal may wait
        const toLender = new Set();   // of those, the ones not run on the way to the lender: the rest are Closing's alone
        const stops = async (who, to) => {
            const each = await Promise.all(lenders.map(async id => noticeLines(await ask(id, who, to))));
            for (const line of each.flat().filter(l => l.kind === 'unchecked')) {
                notRun.set(line.sequence, line.text);
                if (to === 'lender') toLender.add(line.sequence);
            }
            late ||= each.flat().some(l => l.kind === 'warned' && l.sequence === sample.waiting);
            const [first, ...rest] = each.map(lines => lines.filter(l => l.kind === 'stopped').map(l => l.sequence));
            return first.filter(sequence => rest.every(other => other.includes(sequence)));
        };
        const [mine, agents, atClosing] = await Promise.all([stops(person, 'lender'), stops(agent.key, 'lender'), stops(agent.key, 'closing')]);
        const unsaid = [...notRun].find(([sequence]) => sequence === undefined || over(sequence));
        if (unsaid) return `Not checked: who can approve this one. ${unsaid[1]}`;
        const only = (theirs) => theirs.some(sequence => !mine.includes(sequence));
        const missing = mine.filter(sequence => !over(sequence)).length;
        const closing = [...notRun.keys()].some(sequence => !toLender.has(sequence));
        const says = mine.some(over) ? `This one is over what you can approve too. It needs ${lead || 'someone above you'}.`
            : only(agents) ? `${agent.name} can't approve this one. It needs you.`
                : only(atClosing) ? `${agent.name} can approve this one, but only you can move it to Closing for now.`
                    : closing ? `${agent.name} can approve this one. Who can move it to Closing could not be checked.` : `${agent.name} can approve this one, and so can you.`;
        return [says, missing ? `${missing} ${missing === 1 ? 'thing is' : 'things are'} still missing from it.` : '',
            late ? 'It has waited longer than you allow.' : '',
            notRun.size ? `${notRun.size} ${notRun.size === 1 ? 'thing' : 'things'} could not be checked.` : ''].filter(Boolean).join(' ');
    }

    /** The application that waits: whose it is, its amount, and what it waits on. */
    async function waiting() {
        const mine = ++turn;
        const at = now();
        const box = $('sol-waiting');
        box.setAttribute('aria-busy', 'true');
        const says = at.sent ? '✓ Handed to Closing.' : at.tap ? await whose(at) : 'Not checked: Logic Tapcraft is off.';
        if (mine !== turn) return;
        $('sol-waiting-title').textContent = at.sent ? 'Nothing is waiting for you' : 'Waiting for you';
        $('sol-waits-open').textContent = desk.application.borrower.name || 'No name';
        $('sol-waits-amount').textContent = `${at.amount} loan, waiting ${days(desk.application.days_waiting)}`;
        $('sol-waits-who').replaceChildren(...(at.tap && !at.sent ? [tapcraftBadge(within.ownerDocument), ' '] : []), says);
        box.setAttribute('aria-busy', 'false');
    }

    // What holds the team up: the most first, as dashboard.json lists it.
    $('sol-sample').textContent = `Out of ${sample.applications} applications in the last ${sample.days} days. Sample numbers.`;
    $('sol-holds').replaceChildren(...sample.holds.map(hold => make('tr', {}, make('th', { scope: 'row' }, hold.name),
        make('td', {}, make('strong', {}, String(hold.applications))), make('td', {}, days(hold.days)))));

    return {
        /** What waits, from what the page holds now. */
        show() {
            return waiting();
        },
        /** An answer still on its way is no longer wanted. */
        stop() { turn++; },
    };
}
