// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * What Acme Solar's own application works out about a loan: what it comes to, what it costs a month, and which lenders
 * can't take it. It is the host's code, there before Logic Tapcraft, and no Tap Rule repeats any of it. No page here:
 * module.js shows what this answers.
 */

const DAY_MS = 86400000;

export const money = (n) => `$${Math.round(Number(n)).toLocaleString('en-US')}`;

/** A share as a percentage, to one place: 0.7532 is 75.3. */
export const percent = (share) => Math.round(share * 1000) / 10;

/** The UTC date `days` after `now`, YYYY-MM-DD: "today" is the UTC date, as it is in the engine. */
const dayAfter = (now, days) => new Date(now.getTime() + days * DAY_MS).toISOString().slice(0, 10);

/**
 * A desk over one application. It reads the objects it is given each time it is asked, so a change to one is in the
 * next answer. A lender and a battery bank are named by their keys.
 *
 * @param {object} on
 * @param {object} on.application  the application, as application.json holds one
 * @param {object} on.lenders      every lender's settings by key (lender.json)
 * @param {object} on.batteries    every battery bank by key (battery.json)
 * @param {object} on.settings     Acme Solar's own (settings.json); its `fees` are this loan's to change
 * @param {function(): Date} on.now
 */
export function createDesk({ application, lenders, batteries, settings, now }) {
    const { fees } = settings;
    const { borrower, home, appraisal, install } = application;

    const place = () => settings.places.find(p => p.state === home.state && p.county === home.county);
    const lendsHere = (id) => lenders[id].lends_in.includes(home.state);
    const firstName = () => borrower.name.trim().split(/\s+/)[0] || 'The borrower';

    /** What a lender takes off any battery bank right now: 0 when it has no promotion, or none here. */
    const promotion = (id) => {
        const { off, days_left: left } = lenders[id].battery_promotion;
        return off > 0 && left > 0 && lendsHere(id) ? off : 0;
    };
    const promotionEnds = (id) => dayAfter(now(), lenders[id].battery_promotion.days_left);
    /** The part of the document fee that is on the loan. */
    const feeOnLoan = () => (place().finance_document_fee && fees.charge_document_fee && fees.finance_document_fee ? settings.document_fee : 0);

    /** The loan with a battery bank on it: the solar, the bank less the lender's promotion, and the fee if it is financed. */
    const totalWith = (battery, id) => {
        const { price } = batteries[battery];
        return Number(install.price) + price - (id && price > 0 ? promotion(id) : 0) + feeOnLoan();
    };
    const total = (id = null) => totalWith(install.battery, id);

    /** The monthly payment on an amount, over the loan's years at a lender's rate. */
    const monthly = (amount, id) => {
        const rate = lenders[id].interest_rate / 1200;
        const months = settings.years * 12;
        return rate > 0 ? amount * rate / (1 - (1 + rate) ** -months) : amount / months;
    };
    const payment = (id) => monthly(total(id), id);
    /** The loan a lender offers, as a lender says it: "25-year fixed at 6.99%". The rate is the lender's data, already chosen; nothing here works it out. */
    const offer = (id) => {
        const { rate_type: type, interest_rate: rate } = lenders[id];
        return `${settings.years}-year ${type} ${type === 'adjustable' ? 'from' : 'at'} ${rate}%`;
    };
    /** What a battery bank adds to the monthly payment, in the whole dollars the page shows. */
    const adds = (battery, id) => Math.round(monthly(totalWith(battery, id), id)) - Math.round(monthly(totalWith('none', id), id));

    const debtToIncome = (id) => (borrower.monthly_income > 0 ? percent((Number(borrower.monthly_debts) + (id ? payment(id) : 0)) / borrower.monthly_income) : 100);

    const owed = () => (home.owns === 'mortgage' ? Number(home.mortgage_payoff) : 0);
    const dated = () => /^\d{4}-\d{2}-\d{2}$/.test(appraisal.date) && appraisal.date <= dayAfter(now(), 0);
    const appraised = () => dated() && appraisal.amount > 0;
    /** The mortgage and this loan against the appraised amount; null when there is nothing to measure it by. */
    const loanToValue = (id = null) => (appraised() && home.owns !== 'rents' ? percent((owed() + total(id)) / appraisal.amount) : null);

    /** What is owed on the home, this loan included, as a percentage of the county's tax appraisal; blank with no tax appraisal. A Tap Rule compares it: this works it out. */
    const percentOfTaxValue = (id = null) => (home.tax_value > 0 ? percent((owed() + total(id)) / home.tax_value) : '');

    /** The least a certified appraisal may come in at for this lender to keep the loan, in whole dollars. */
    const leastAppraisal = (id) => Math.ceil((owed() + total(id)) * 100 / lenders[id].highest_loan_to_value);

    /** Every reason a lender can't take this loan, in plain words; empty when it can. */
    function against(id) {
        const l = lenders[id];
        const value = loanToValue(id);
        return [
            [lendsHere(id), `they don't lend in ${home.state}`],
            [total(id) <= l.left_this_month, `they have only ${money(l.left_this_month)} left this month`],
            [fees.our_fee <= l.highest_fee, `our ${fees.our_fee}% fee is over their ${l.highest_fee}%`],
            [borrower.credit_score >= l.lowest_credit_score, `a ${Number(borrower.credit_score)} credit score is under their ${l.lowest_credit_score}`],
            [debtToIncome(id) <= l.highest_debt_to_income, `${debtToIncome(id)}% debt-to-income is over their ${l.highest_debt_to_income}%`],
            [home.owns !== 'rents', `${firstName()} rents the home`],
            [value === null || value <= l.highest_loan_to_value, `${value}% loan-to-value is over their ${l.highest_loan_to_value}%`],
        ].filter(([ok]) => !ok).map(([, reason]) => reason);
    }

    return {
        application, lenders, batteries, fees,
        place, lendsHere, firstName, promotion, promotionEnds, feeOnLoan, total, payment, offer, adds,
        /** The UTC date so many days from today. */
        dayAfter: (days) => dayAfter(now(), days),
        debtToIncome, owed, dated, appraised, loanToValue, percentOfTaxValue, leastAppraisal, against,
        /** The person's to pick: any lender for the sales manager, one that can take the loan for an agent. */
        canPick: (person, id) => person.manages || against(id).length === 0,
    };
}
