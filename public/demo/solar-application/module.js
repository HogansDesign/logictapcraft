// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * Acme Solar's loan application, a page module: the screen a sales agent works on, mountable on any page.
 *
 *   import { mount } from '/logictapcraft/demo/solar-application/module.js';
 *   const solar = await mount(el);
 *   // … someone picks a lender: the Tap Rules run, and a pop-up lists what is still needed
 *   solar.sources();   // the application, the lender picked and the battery bank, as the Tap Rules read them
 *   solar.unmount();   // take the page away
 *
 * All but one thing here is the company's own application, there before Logic Tapcraft: its tabs, what it works out
 * (desk.js), its people and fees (settings.json), and how it says which lenders can't take a loan. The one thing is the
 * tap, runRules(): the Tap Rules (rules.json, the set module.json names) over the application as it stands and the lender
 * asked for, and what they say (evaluation-notice.js). Turned off, that is all that goes.
 *
 * It runs at three moments. pickLender() and handOver() are the ones to copy: decisions, which rules are for.
 * savedApplication() is for demonstration only, not for production: each save runs them again, so a visitor sees a change
 * to the application answered.
 * Changes live in this page alone: nothing is saved, and the data handed in is never changed.
 *
 * The files beside this one are found from this module's own address, so the folder can be served anywhere. What a
 * person types and what a data file holds is always written as text, never parsed as markup.
 */
import { createDevLogger, createFileRuleSource, createLogicTapcraft } from '../../js/logictapcraft.js';
import { createDashboard } from './dashboard.js';
import { createDesk, money, percent } from './desk.js';
import { createMessages } from './evaluation-message.js';
import { createEvaluationNotice, createRuleLines, noticeLines, tapcraftBadge } from './evaluation-notice.js';

const HERE = new URL('./', import.meta.url);
const TABS = ['borrower', 'home', 'install', 'loan'];

/** What the sales manager may change of a lender: its field, how it is asked, and the step of its box. */
const LENDER_FIELDS = [
    ['left_this_month', 'Still lending this month, up to ($)', 1000],
    ['interest_rate', 'Interest rate (%)', 0.25],
    ['highest_fee', 'Highest fee it accepts (%)', 0.5],
    ['lowest_credit_score', 'Lowest credit score', 10],
    ['highest_debt_to_income', 'Highest debt-to-income (%)', 1],
    ['highest_loan_to_value', 'Highest loan-to-value (%)', 5],
    ['job_confirmed_over', 'Wants the job confirmed on solar over ($)', 1000],
    ['battery_promotion.off', 'Takes off a battery bank ($)', 500],
    ['battery_promotion.days_left', 'Days left of that promotion', 1],
];
/** The appraisal setting of a lender that can start on the tax appraisal, and what is then asked: how much may be owed. */
const CAN_FOLLOW = 'Can follow';
const TAX_FIELD = ['appraisal_standard.tax_value_up_to', 'Owed on the home, at most (% of the tax appraisal)', 1];
const OWNS = { mortgage: 'Owns it, with a mortgage', outright: 'Owns it outright', rents: 'Rents it' };

async function file(address, as = 'json') {
    const res = await fetch(new URL(address, HERE), { cache: 'no-store' });
    if (!res.ok) throw new Error(`solar-application: ${address}: HTTP ${res.status}`);
    return as === 'text' ? res.text() : res.json();
}

/** The object that holds a dotted path's last field, and that field's name. */
function holder(data, path) {
    const parts = path.split('.');
    const field = parts.pop();
    return [parts.reduce((v, part) => v[part], data), field];
}

const day = (iso) => new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
const placeName = (p) => `${p.state}, ${p.county}`;

/** The module's stylesheets, linked once per document. */
function linkStyles(doc) {
    if (doc.querySelector('link[data-logictapcraft-module="solar-application"]')) return;
    for (const sheet of ['evaluation-notice.css', 'module.css']) {
        const link = doc.createElement('link');
        link.rel = 'stylesheet';
        link.href = new URL(sheet, HERE).href;
        link.dataset.logictapcraftModule = 'solar-application';
        doc.head.append(link);
    }
}

/** The module's module.json: its tap, its sources and the values its rules read. */
export const definition = () => file('module.json');

/** The module's rule definitions (rules.json). */
export const rules = () => file('rules.json').then(json => json.rules);

/**
 * @param {Element} el                 where the page goes; its contents are replaced
 * @param {object}  [host]
 * @param {object}  [host.data]        { application, lender, battery, person }: each source's records by key. Unless given, the
 *                                     demo's own files (demo/data/)
 * @param {function(): Date} [host.now]  the clock
 * @param {object}  [host.logicTapcraft]  the host's engine (createLogicTapcraft), with its own rules. Unless given, one
 *                                     over this module's rules.json, with no backend
 * @param {object[]} [host.rules]       the rule definitions that engine reads, for the dashboard's and Closing's answers.
 *                                     Unless given, this module's rules.json. The sales manager's own limit is changed in them
 * @param {function} [host.onResult]   ({ result, sources, moment }) => void, after each evaluation: moment is what ran
 *                                     it, 'pick', 'save' or 'handoff'; null once Tapcraft is
 *                                     switched on or off, which starts again from no lender
 * @param {function} [host.onView]     (view) => void, each time the page is drawn: 'application', or the sales manager's 'dashboard'
 * @param {function} [host.onShowRules]  (sequences) => void: the pop-up then offers the rules behind it, and this shows them
 * @returns {Promise<{definition: object, sources: function, unmount: function}>}
 */
export async function mount(el, { data = null, now = () => new Date(), logicTapcraft = null, rules: hostRules = null, onResult = () => {}, onView = () => {}, onShowRules = null } = {}) {
    if (!el || typeof el.replaceChildren !== 'function') throw new Error('solar-application: mount() needs an element');
    const [def, settings, markup, sample, set] = await Promise.all([definition(), file('settings.json'), file('page.html', 'text'), file('dashboard.json'), hostRules ?? rules()]);
    const names = def.sources.map(s => s.name);
    const missing = data && names.find(name => !data[name]);
    if (missing) throw new Error(`solar-application: mount() needs data.${missing}, its records by key`);
    const records = data
        ? structuredClone(data)
        : Object.fromEntries(await Promise.all(names.map(async name => [name, await file(`../data/${name}.json`)])));

    const desk = createDesk({ application: records.application[def.page.application], lenders: records.lender, batteries: records.battery, settings, now });
    const { application, lenders, batteries, fees } = desk;
    const people = records.person;   // the company's staff directory: this application reads it, and never changes it
    const state = { person: def.page.user, tab: 'loan', editing: false, lender: null, asked: null, stopped: null, open: null, tap: true, sent: null, view: 'application', agent: def.page.user };
    const person = () => ({ ...people[state.person], manages: settings.manages_lenders.includes(state.person) });

    const doc = el.ownerDocument;
    linkStyles(doc);
    const template = doc.createElement('template');
    template.innerHTML = markup;
    el.replaceChildren(template.content.cloneNode(true));
    const waitRule = set.find(rule => rule?.sequence === sample.waiting);   // the one rule the sales manager sets
    const $ = (id) => el.querySelector(`#${id}`);
    const root = el.querySelector('.sol');

    /** An engine of this module's own, over the rules as they stand. */
    const ownEngine = (page = doc) => createLogicTapcraft({ rules: createFileRuleSource(() => ({ rules: set })), logger: createDevLogger(), now, document: page });
    const engine = logicTapcraft ?? ownEngine();
    const quiet = ownEngine(null);   // asked by the dashboard and for Closing: nothing on the page reacts, and no host hears of it

    /** An element with its attributes (`class`, `aria-…`; true sets it bare, false leaves it out) and children, text as text. */
    function make(tag, attrs = {}, ...children) {
        const node = doc.createElement(tag);
        for (const [name, value] of Object.entries(attrs)) if (value !== false) node.setAttribute(name, value === true ? '' : String(value));
        node.append(...children.flat().filter(c => c !== null && c !== ''));
        return node;
    }
    const option = (value, label = value) => make('option', { value }, label);
    const hint = (...words) => make('span', { class: 'sol-hint' }, ...words);
    const only = (words) => make('span', { class: 'sol-visually-hidden' }, words);
    const check = (attrs, label) => make('label', { class: 'sol-check' }, make('input', { type: 'checkbox', ...attrs }), label);
    const field = (id, label, control) => make('div', { class: 'sol-field' }, make('label', { for: id }, label), control);

    // The record, read: a few answers a tab, each with a line or two behind it.

    const answer = (heading, big, ...lines) => make('section', {}, make('h3', {}, heading), make('p', { class: 'sol-answer' }, big), lines.map(l => make('p', {}, l)));

    function equity() {
        const { home, appraisal } = application;
        if (home.owns === 'rents') return ['None', `${desk.firstName()} rents this home`];
        const share = (value) => `${percent((value - desk.owed()) / value)}% equity`;
        if (!desk.appraised()) return [`About ${share(home.tax_value)}`, 'By the tax appraisal', 'An estimate until there is a certified one'];
        return [share(appraisal.amount), `${money(appraisal.amount - desk.owed())} of a ${money(appraisal.amount)} home`, 'By the certified appraisal'];
    }
    function taxAppraisal() {
        const { home } = application;
        return [money(home.tax_value), `On the ${home.county} tax record`, `${desk.percentOfTaxValue(state.lender)}% of it is owed, this loan included`];
    }
    function certified() {
        const { appraisal } = application;
        if (!appraisal.date && !appraisal.amount && !appraisal.certificate_id.trim()) return ['Not on file', 'Nothing entered yet'];
        return [appraisal.amount > 0 ? money(appraisal.amount) : 'No amount', desk.dated() ? day(appraisal.date) : 'No date that has come', appraisal.certificate_id.trim() ? `Certificate ${appraisal.certificate_id}` : 'No certificate ID',
            appraisal.issuer_license_id.trim() ? `Issuer's license ${appraisal.issuer_license_id}` : 'No issuer\'s license ID'];
    }
    function feeLines() {
        const fee = desk.place().document_fee && fees.charge_document_fee;
        return [`${fees.our_fee}% for us`, `${money(desk.total(state.lender) * fees.our_fee / 100)} on this loan`,
            fee ? `${money(settings.document_fee)} document fee, ${desk.feeOnLoan() ? 'on the loan' : 'paid up front'}` : 'No document fee'];
    }
    const reading = {
        borrower: () => {
            const { borrower } = application;
            return [
                answer('Contact', borrower.name || 'No name', borrower.street || 'No street address', borrower.phone.trim() || 'No phone number', borrower.email || 'No email'),
                answer('Credit and income', `${borrower.credit_score || 'No'} credit score`,
                    `${desk.debtToIncome(state.lender)}% debt-to-income ${state.lender ? 'with' : 'before'} this loan`,
                    `${money(borrower.monthly_income)} a month in, ${money(borrower.monthly_debts)} of it owed`,
                    borrower.job_confirmed_by.trim() ? `Job confirmed by ${borrower.job_confirmed_by.trim()}` : 'Job not confirmed yet'),
            ];
        },
        home: () => [answer('Home', application.borrower.street || 'No street address', placeName(application.home), OWNS[application.home.owns]), answer('Tax appraisal', ...taxAppraisal()), answer('Home equity', ...equity()), answer('Certified appraisal', ...certified())],
        install: () => [answer('Solar system', money(application.install.price), `${application.install.panels} panels, ${application.install.kilowatts} kW`), answer('Fees', ...feeLines())],
    };

    // The battery banks: a row a level. Any loan can carry one; a lender's promotion only makes it cheaper there.

    function batteryRows() {
        const here = Object.keys(lenders).filter(desk.lendsHere);
        const cost = (key) => {
            if (state.lender) return `+${money(desk.adds(key, state.lender))} a month`;
            return here.length ? `from +${money(Math.min(...here.map(id => desk.adds(key, id))))} a month` : '';
        };
        const rows = Object.entries(batteries).map(([key, b]) => {
            const on = key === application.install.battery;
            return make('tr', { class: on ? 'is-on' : false },
                make('td', {}, make('label', { class: 'sol-pick' }, make('input', { type: 'radio', name: 'battery', id: `sol-battery-${key}`, value: key, checked: on }), make('strong', {}, b.name))),
                make('td', {}, b.runs), make('td', { class: 'sol-number' }, b.price ? `+${money(b.price)}` : ''), make('td', { class: 'sol-number' }, b.price ? hint(cost(key)) : ''));
        });
        const deals = Object.keys(lenders).filter(desk.promotion)
            .map(id => make('p', { class: 'sol-deal' }, make('strong', {}, `${lenders[id].name}: ${money(desk.promotion(id))} off`), ` any battery bank until ${day(desk.promotionEnds(id))}.`));
        return [make('h3', { id: 'sol-bank' }, 'Battery bank'), make('div', { class: 'sol-scroll' }, make('table', { 'aria-labelledby': 'sol-bank' }, make('tbody', {}, rows))), deals];
    }

    function feeBoxes() {
        const place = desk.place();
        if (!place.document_fee) return [make('p', { class: 'sol-hint' }, `No document fee: ${place.state} does not allow one.`)];
        const boxes = [check({ id: 'sol-charge-fee', name: 'fees.charge_document_fee', checked: fees.charge_document_fee }, `Charge the ${money(settings.document_fee)} document fee`)];
        if (!fees.charge_document_fee) return boxes;
        const may = place.finance_document_fee;
        boxes.push(check({ id: 'sol-finance-fee', name: 'fees.finance_document_fee', checked: may && fees.finance_document_fee, disabled: !may }, 'Put that fee on the loan'));
        if (!may) boxes.push(make('p', { class: 'sol-hint' }, `Locked: ${place.state} does not let this fee be financed.`));
        return boxes;
    }

    /** The top of the Loan tab: what the other tabs come to. Nothing in it is typed. Who should lend it is under it. */
    function loan() {
        const id = state.lender;
        const lender = lenders[id];
        const bank = batteries[application.install.battery];
        const off = id && bank.price ? desk.promotion(id) : 0;
        const line = (what, n, total = false) => make('tr', { class: total ? 'sol-sum' : false }, make('th', { scope: 'row' }, what), make('td', { class: 'sol-number' }, `${n < 0 ? '−' : ''}${money(Math.abs(n))}`));
        const bill = make('table', { class: 'sol-bill', 'aria-label': 'What the loan is made of' }, make('tbody', {},
            line('Solar system', application.install.price), bank.price ? line(`${bank.name} battery bank`, bank.price) : null,
            off ? line(`${lender.name}'s promotion`, -off) : null, desk.feeOnLoan() ? line('Document fee', desk.feeOnLoan()) : null, line('The loan', desk.total(id), true)));

        const here = Object.keys(lenders).filter(desk.lendsHere).map(desk.payment);
        const month = (big, ...lines) => [make('p', { class: 'sol-month' }, big), lines.map(l => make('p', {}, l))];
        const added = id && bank.price ? desk.adds(application.install.battery, id) : 0;
        const value = desk.loanToValue(id);
        const upTo = (n) => (id ? `, and they take up to ${n}%` : '');
        const facts = [
            id ? ['Debt-to-income', `${desk.debtToIncome(id)}%${upTo(lender.highest_debt_to_income)}`] : null,
            value !== null ? ['Loan-to-value', `${value}%${upTo(lender?.highest_loan_to_value)}`] : null,
            desk.appraised() ? null : ['Owed, of the tax appraisal', `${desk.percentOfTaxValue(id)}%${lender?.appraisal_standard.tax_value_up_to > 0 ? upTo(lender.appraisal_standard.tax_value_up_to) : ''}`],
            id && !desk.appraised() ? ['Certified for at least', `${money(desk.leastAppraisal(id))}, or the loan does not hold`] : null,
            ['Our fee earns', `${money(desk.total(id) * fees.our_fee / 100)} (${fees.our_fee}%)`],
            desk.place().document_fee && fees.charge_document_fee && !desk.feeOnLoan() ? ['Paid up front', `${money(settings.document_fee)} document fee`] : null,
        ].filter(Boolean);
        return make('div', { class: 'sol-read' }, make('section', {}, bill), make('section', {},
            ...(id ? month(`${money(desk.payment(id))} a month`, `${desk.offer(id)}, with ${lender.name}.${added ? ` The battery bank is ${money(added)} of it.` : ''}`)
                : here.length ? month(`${money(Math.min(...here))} to ${money(Math.max(...here))} a month`, `Over ${settings.years} years. It depends on the lender, and none is picked yet.`)
                    : month('No lender works here')).flat(),
            make('dl', {}, facts.map(([what, says]) => [make('dt', {}, what), make('dd', {}, says)]).flat())));
    }

    // The lenders, in the Loan tab: a row each to compare, and a lender's settings under it when its name is pressed.

    function lenderCells(id) {
        const l = lenders[id];
        const no = desk.against(id);
        const may = desk.canPick(person(), id);
        const open = state.open === id;
        const value = desk.loanToValue(id);
        const promotion = desk.promotion(id);
        const pick = make('label', { class: 'sol-pick' }, make('input', { type: 'radio', name: 'lender', id: `sol-use-${id}`, value: id, checked: id === state.lender, disabled: !may }),
            only(`Pick ${l.name}`), may ? null : make('span', { role: 'img', 'aria-label': 'Locked' }, '🔒'));
        const name = make('button', { type: 'button', class: 'sol-name', id: `sol-lender-${id}`, 'data-open': id, 'aria-expanded': String(open) }, l.name, ' ', make('span', { 'aria-hidden': 'true' }, open ? '▾' : '▸'));
        const two = (big, small) => make('td', {}, big === null ? null : [make('strong', {}, big), make('br')], hint(small));
        return [
            make('td', {}, pick),
            // The last stop, by the lender it was about, until the next try: a rule's doing, so it wears the badge.
            make('th', { scope: 'row' }, name, id === state.stopped ? tapcraftBadge(doc, 'stopped this pick', 'p') : null),
            two(money(l.left_this_month), 'left this month'),
            two(`${money(desk.payment(id))} a month`, desk.offer(id)),
            two(money(desk.total(id) * l.highest_fee / 100), `up to ${l.highest_fee}% of the loan`),
            two(value === null ? null : `${value}%`, `takes up to ${l.highest_loan_to_value}%`),
            promotion ? two(`${money(promotion)} off a battery`, batteries[application.install.battery].price ? 'counted in this row' : `until ${day(desk.promotionEnds(id))}`) : two(null, 'None now'),
            make('td', {}, no.length ? [make('strong', { class: 'sol-no' }, 'Disqualified'), ` because ${no.join(', and ')}.`] : make('strong', { class: 'sol-yes' }, '✓ Yes')),
        ];
    }

    /** A lender's settings, built when they are opened and then left alone, so a box typed in keeps its caret. */
    function lenderSettings(id) {
        const l = lenders[id];
        const off = !person().manages;
        const own = (name) => ({ 'data-lender': id, name, disabled: off });
        const number = ([path, label, step]) => {
            const [at, last] = holder(l, path);
            const box = `sol-${id}-${path.replace('.', '-')}`;
            return field(box, label, make('input', { type: 'number', id: box, min: 0, step, value: at[last], ...own(path) }));
        };
        const numbers = LENDER_FIELDS.map(number);
        const standard = make('select', { id: `sol-${id}-standard`, ...own('standard') }, settings.appraisal_standards.map(s => option(s.name, s.name === CAN_FOLLOW ? s.name : `First, ${s.days} days old`)));
        standard.value = l.appraisal_standard.name;
        return make('tr', { class: 'sol-settings', id: `sol-settings-${id}` }, make('td', { colspan: 8 },
            make('h3', {}, `${l.name}: what it allows`),
            make('p', { class: 'sol-hint' }, off ? 'Only Morgan, the sales manager, changes these.' : 'Change one, and its row answers at once.'),
            make('div', { class: 'sol-allows' }, numbers, field(standard.id, 'Certified appraisal', standard),
                l.appraisal_standard.name === CAN_FOLLOW ? number(TAX_FIELD) : null,
                make('fieldset', {}, make('legend', {}, 'Where it lends'),
                    settings.places.map(p => check({ ...own('lends_in'), 'data-state': p.state, checked: l.lends_in.includes(p.state) }, p.state))))));
    }

    // The handoff to Closing, who draw up the contract, and what they find in it.

    function handoff() {
        const id = state.lender;
        if (!id) return [];
        const { name } = lenders[id];
        const no = desk.against(id);
        return [
            make('p', {}, `${desk.firstName()}'s ${money(desk.total(id))} loan with ${name}.`),
            no.length ? make('p', {}, make('strong', { class: 'sol-no' }, `${name} can't take it`), ` because ${no.join(', and ')}.`)
                : state.sent ? make('p', {}, make('strong', { class: 'sol-yes' }, '✓ Handed to Closing'))
                    : [make('p', { class: 'sol-hint' }, `For when ${desk.firstName()} has agreed to go ahead and the lender has approved the loan on conditions. Closing collects those, a paystub or a driver's license, then draws up the contract and sets the signing.`),
                        make('button', { type: 'button', id: 'sol-send', class: 'sol-send' }, 'Hand it to Closing')],
        ].flat();
    }

    /**
     * Closing always finds what is missing: with Tapcraft on, sales heard it first; off, it is three days later. Their
     * list is what the Tap Rules find in the application as it was handed over, standing in for a person going through it.
     */
    function closing() {
        if (!state.sent) return [];
        const { by, checked, result, sources } = state.sent;
        const messages = createMessages(doc, () => sources);
        const ruleLine = createRuleLines(doc, { data: () => sources, rules: set });
        const lines = noticeLines(result);
        const stops = lines.filter(line => line.kind === 'stopped');
        const others = lines.filter(line => line.kind !== 'stopped');
        const step = (days, what, says, found = [], stopped = false) => make('li', { class: stopped ? 'is-stopped' : false }, hint(day(desk.dayAfter(days))),
            make('p', {}, make('strong', {}, what)), make('p', {}, says),
            // With Tapcraft on, its rules found these; off, they stand in for a person at Closing, so nothing is marked as theirs.
            found.length ? make('ul', {}, found.map((line) => { if (checked) return ruleLine(line, result); const li = make('li'); li.append(messages.render(line.text)); return li; })) : null);
        const things = (n, more) => `${n} ${n === 1 ? 'thing is' : 'things are'} missing${more ? `, and ${more} more ${more === 1 ? 'is' : 'are'} worth a look` : ''}`;
        if (stops.length) {
            return [step(0, `${by} hands it over`, `${things(stops.length, others.length)}. Nobody notices.`, [], true),
                step(3, 'Closing opens it, and stops', 'They go through it by hand. The contract can\'t be drawn up from this, so it goes back with this list:', lines, true),
                step(3, `Back to ${by}`, `${by} starts on the list. ${desk.firstName()}'s contract waits.`, [], true)];
        }
        const these = others.length === 1 ? 'this' : 'these';
        const known = checked ? `Sales already knew of ${these}, and so does Closing:` : `Nobody had mentioned ${these}:`;
        return [step(0, `${by} hands it over`, checked ? [tapcraftBadge(doc, 'checked this'), ' The checklist found nothing missing.'] : 'Nobody checked it. Nothing is missing, this time.'),
            step(3, 'Closing draws up the contract', `Nothing holds it up. They collect what the lender's approval depends on, then set the signing.${others.length ? ` ${known}` : ''}`, others)];
    }

    // Showing it all.

    /** Runs what redraws the page, and puts the focus back on the control that had it, by its id. */
    function keepFocus(redraw) {
        const had = doc.activeElement;
        redraw();
        if (had?.id && !had.isConnected) $(had.id)?.focus();
    }

    /** Everything the page says, from what the desk holds now. The boxes a person types in are never rebuilt. */
    const show = () => keepFocus(() => {
        const { borrower, install } = application;
        const id = state.lender;
        const me = person();
        $('sol-may').textContent = `Approves up to ${money(me.approves_up_to)}. Reports to ${me.reports_to || 'no one on file'}. ${me.name} can pick any lender${
            me.manages ? ', and change what a lender allows.' : ' that can take the loan.'}`;
        $('sol-tap').setAttribute('aria-checked', String(state.tap));
        $('sol-tap-word').textContent = state.tap ? 'on' : 'off';
        $('sol-tap-says').textContent = state.tap ? 'Checks when a lender is picked, on each save and at the handoff' : 'Nothing checks until Closing';
        const boss = state.view === 'dashboard';
        $('sol-tap').hidden = boss;   // Tapcraft runs on the application
        $('sol-back').hidden = !me.manages || boss;
        for (const id of ['sol-back-to', 'sol-dash-title']) $(id).textContent = `${me.name}'s Dashboard`;
        $('sol-dashboard').hidden = !boss;
        $('sol-form-name').hidden = boss;   // the dashboard is no application
        $('sol-record').hidden = boss;
        $('sol-status').textContent = state.sent ? 'Handed to Closing' : 'In Progress';
        $('sol-name').textContent = borrower.name || 'No name';
        $('sol-reach').textContent = [borrower.street || 'no street address', borrower.phone.trim() || 'no phone number', borrower.email || 'no email'].join(' · ');
        $('sol-amount').textContent = money(desk.total(id));
        const bank = batteries[install.battery];
        $('sol-made').textContent = [`Solar ${money(install.price)}`, bank.price ? `${bank.name} battery ${money(bank.price)}` : '', desk.feeOnLoan() ? `document fee ${money(desk.feeOnLoan())}` : ''].filter(Boolean).join(' + ')
            + (id && bank.price && desk.promotion(id) ? `, less ${money(desk.promotion(id))} from ${lenders[id].name}` : '');

        for (const tab of TABS) {
            const on = tab === state.tab;
            $(`sol-tab-${tab}`).setAttribute('aria-selected', String(on));
            $(`sol-tab-${tab}`).tabIndex = on ? 0 : -1;
            $(tab).hidden = !on;
            if (tab === 'loan') continue;
            const read = $(tab).querySelector('.sol-read');
            read.replaceChildren(...reading[tab]());
            read.hidden = state.editing;
            $(tab).querySelector('.sol-edit').hidden = !state.editing;
        }
        $('sol-adds-up').replaceChildren(loan());
        $('sol-batteries').replaceChildren(...batteryRows().flat());
        $('sol-fees').replaceChildren(...feeBoxes());
        el.querySelector('[name="home.mortgage_payoff"]').disabled = application.home.owns !== 'mortgage';
        const edit = $('sol-edit');
        edit.hidden = state.tab === 'loan';
        edit.textContent = state.editing ? 'Save' : state.tab === 'install' ? 'Edit the solar and the fees' : `Edit ${desk.firstName()}'s details`;

        $('sol-next').hidden = Boolean(id) || !Object.keys(lenders).some(lender => desk.canPick(me, lender));
        $('sol-pays').textContent = `${desk.firstName()} pays`;
        for (const lender of Object.keys(lenders)) {
            const row = $(`sol-row-${lender}`);
            row.className = lender === id ? 'is-on' : '';
            row.replaceChildren(...lenderCells(lender));
        }
        $('sol-handoff').hidden = boss || !id;
        $('sol-hand-says').replaceChildren(...handoff());
        $('sol-desk').hidden = boss || !state.sent;
        $('sol-days').replaceChildren(...closing());
        if (boss) dashboard.show();
        onView(state.view);
    });

    /** The settings under the lender whose name was pressed, or none; built again when who may change them changes. */
    function showSettings() {
        el.querySelector('.sol-settings')?.remove();
        if (state.open) $(`sol-row-${state.open}`).after(lenderSettings(state.open));
    }

    // The tap.

    /** What the Tap Rules read, with a lender asked for (null when none is): the application as it stands, that lender's settings, the battery bank, who asks, and where the loan is going: a lender, or Closing. */
    const sourcesWith = (id, who = state.person, to = 'lender') => structuredClone({
        page: { ...def.page, user: who, lender: id },
        application: { ...application, loan: { percent_of_tax_value: desk.percentOfTaxValue(id), starts_on: application.appraisal.date ? 'certified appraisal' : 'tax appraisal', going_to: to } },
        lender: id ? lenders[id] : null,
        battery: batteries[application.install.battery],
        person: people[who],
    });
    const dashboard = createDashboard({
        within: $('sol-dashboard'), make, desk, sample,
        now: () => ({ picked: state.lender, sent: state.sent !== null, tap: state.tap, person: state.person, lead: person().reports_to, amount: money(desk.total(state.lender)), agent: { key: state.agent, name: people[state.agent].name } }),
        ask: (id, who, to) => quiet.evaluate(def.tap.type, def.tap.area, sourcesWith(id, who, to)),
    });
    let shown = {};
    const showEvaluation = createEvaluationNotice({ within: root, data: () => shown, rules: set });
    let latest = 0;

    /** The Tap Rules over the application as it stands and this lender: their result, or null when a newer run has replaced it. */
    async function runRules(id, moment) {
        const turn = ++latest;
        const sources = sourcesWith(id, state.person, moment === 'handoff' ? 'closing' : 'lender');
        const result = await engine.evaluate(def.tap.type, def.tap.area, sources);
        if (turn !== latest) return null;
        shown = sources;
        onResult({ result, sources, moment });
        return result;
    }

    /** The pop-up's button to the rules that spoke, when the host can show them. */
    function toTheRules(result) {
        const sequences = noticeLines(result).map(line => line.sequence).filter(Number.isFinite);
        return onShowRules && sequences.length ? [{ label: 'Show the rules behind this', run: () => onShowRules(sequences) }] : [];
    }

    /** The pop-up's button to the next step, picking a lender: on the one asked for, or the first this person can pick. */
    function toTheLenders(id) {
        const next = [id, ...Object.keys(lenders)].find(lender => lender && desk.canPick(person(), lender));
        return next ? [{ label: 'Go to the lenders', run: () => { openTab('loan'); $(`sol-use-${next}`).focus(); } }] : [];
    }

    /** A result without the checks that dropped out for want of a lender. */
    function withoutLenderChecks({ engine_error: error, ...result }) {
        const dropped = (error?.dropped ?? []).filter(({ message }) => !message.includes('"lender.'));
        return error && (dropped.length || !error.dropped?.length) ? { ...result, engine_error: { ...error, dropped } } : result;
    }

    /**
     * Someone picks a lender. With Tapcraft on, the Tap Rules run first: a stop leaves the lender unpicked and the pop-up
     * lists everything still needed; a warning, or a check that could not run, is shown and the pick stands.
     */
    async function pickLender(id) {
        state.asked = id;
        state.sent = null;
        state.stopped = null;
        const checked = state.tap;   // as it was when picked: it may be switched while the rules run
        const result = checked ? await runRules(id, 'pick') : null;
        if (checked && !result) return;
        const stopped = result?.success === false;
        const kept = stopped ? state.lender : null;   // a stop leaves the one picked before it, and a save is then about that one
        if (!stopped) state.lender = id;
        else state.stopped = id;
        state.asked = kept ?? id;
        show();
        say();
        if (!result || noticeLines(result).length === 0) return;
        const { name } = lenders[id];
        const actions = toTheRules(result);
        await showEvaluation(result, stopped
            ? { title: `NOPE. ${name} can't be picked yet.`, intro: `${desk.firstName()}'s application still needs these.${kept && kept !== id ? ` ${lenders[kept].name} is still picked.` : ''}`, actions }
            : { title: `${name} is picked.`, close: 'OK', actions });
    }

    /**
     * The application is saved: Save, or a battery bank chosen, which has no Save of its own. FOR DEMONSTRATION ONLY: each
     * save runs the Tap Rules, against the lender picked, or else the one last asked for, and always says what they found. In production, run them
     * where something is decided, as pickLender() does. A stop unpicks the lender; a save never picks one.
     */
    async function savedApplication() {
        state.sent = null;
        state.stopped = null;
        show();
        if (!state.tap) return;
        const id = state.asked;
        const result = await runRules(id, 'save');
        if (!result) return;
        const stopped = !result.success;
        const lost = stopped && state.lender !== null;
        if (lost) state.lender = null;
        if (stopped) state.stopped = id;   // null when no lender was asked for
        show();
        say();
        const name = lenders[id]?.name;
        const who = `${desk.firstName()}'s application`;
        const title = !id ? (stopped ? `Saved. ${who} is not ready yet.` : `Saved. Nothing is missing from ${who}.`)
            : lost ? `Saved. ${name} is no longer picked.`
                : stopped ? `Saved. ${name} still can't be picked.`
                    : state.lender ? `Saved. ${name} is still picked.` : `Saved. The rules no longer stop ${name}.`;
        const intro = !id ? 'No lender has been asked for, so the checks on a lender\'s own settings can\'t run yet.'
            : stopped ? `${who} still needs these.`
                : state.lender || !desk.canPick(person(), id) ? '' : 'It can be picked now.';
        // With no lender asked for, the intro has said why a lender's settings can't be checked: Behind the scenes names each check.
        const told = id ? result : withoutLenderChecks(result);
        const lenderNext = !stopped && !state.lender && state.tab !== 'loan' ? toTheLenders(id) : [];
        await showEvaluation(told, { title, intro, did: lost ? 'took the lender off' : 'checked this', close: stopped ? 'Close' : 'OK', actions: [...lenderNext, ...toTheRules(told)] });
    }

    /**
     * The application is handed to Closing. With Tapcraft on, the Tap Rules run once more, on the application as it
     * stands now: a stop keeps it here, the lender still picked. Off, it goes, whatever is missing: the rules then only
     * stand in for Closing going through it by hand, in an engine of this module's own: the host's neither runs nor
     * records it, and nothing on the page reacts.
     */
    async function handOver() {
        const checked = state.tap;
        const id = state.lender;
        let result;
        if (checked) result = await runRules(id, 'handoff');
        else {
            const turn = ++latest;
            shown = sourcesWith(id, state.person, 'closing');
            result = await quiet.evaluate(def.tap.type, def.tap.area, shown);
            if (turn !== latest) return;
        }
        if (!result) return;
        if (checked && !result.success) {
            await showEvaluation(result, { title: 'NOPE. This can\'t go to Closing yet.', intro: `${desk.firstName()}'s application still needs these.`, actions: toTheRules(result) });
            return;
        }
        state.sent = { by: person().name, checked, result, sources: shown };
        show();
        $('sol-desk-title').focus();   // the button that was pressed is gone: on to what came of it
    }

    /** Tapcraft on or off: the application starts again from no lender, and nothing else on the page changes. */
    function switchTap() {
        latest++;
        state.tap = !state.tap;
        state.lender = null;
        state.asked = null;
        state.sent = null;
        state.stopped = null;
        before = { total: desk.total(), lender: null };
        $('sol-said').textContent = '';
        onResult(null);
        show();
    }

    /** What a change came to, said once to a screen reader: the loan's new amount, or the lender picked. A box typed in says it when it is left. */
    let before = { total: desk.total(), lender: null };
    function say() {
        const id = state.lender;
        const total = desk.total(id);
        if (id !== before.lender && !id) $('sol-said').textContent = `${lenders[before.lender].name} is no longer picked.`;
        else if (id !== before.lender) $('sol-said').textContent = `${lenders[id].name} is picked. ${desk.firstName()} pays ${money(desk.payment(id))} a month.`;
        else if (total !== before.total) $('sol-said').textContent = `The loan is ${money(total)}.`;
        before = { total, lender: id };
    }

    // What a person does.

    const boxes = (within) => [...within.querySelectorAll('input:not(:disabled), select:not(:disabled)')];
    const firstBox = (within) => boxes(within)[0];

    function openTab(tab) {
        state.tab = tab;
        show();
    }

    /** A place on the page, by its id, ready at its first blank box, or its first when none is blank: one of the application's has its tab opened and its boxes out. */
    function goTo(id) {
        const place = $(id);
        if (!place || !firstBox(place)) return false;
        const panel = place.closest('[role=tabpanel]');
        if ($('sol-record').contains(place)) state.view = 'application';
        if (panel) {
            if (panel.id !== 'loan') state.editing = true;   // the Loan tab has no Edit: its boxes are always out
            openTab(panel.id);
        }
        (boxes(place).find(box => box.value.trim() === '') ?? firstBox(place)).focus();
        return true;
    }

    function changeLender(id, { name, value, checked, dataset }) {
        const l = lenders[id];
        state.sent = null;
        state.stopped = null;
        if (name === 'standard') l.appraisal_standard = { ...settings.appraisal_standards.find(s => s.name === value) };
        else if (name === 'lends_in') l.lends_in = settings.places.map(p => p.state).filter(s => (s === dataset.state ? checked : l.lends_in.includes(s)));
        else {
            const [at, last] = holder(l, name);
            at[last] = Number(value);
        }
    }

    function onInput({ target }) {
        const { id, name, type, value, checked, dataset } = target;
        if (id === 'sol-person') {
            state.person = value;
            state.stopped = null;   // it was the other person's pick
            state.editing = false;
            const { manages } = person();
            state.view = manages ? 'dashboard' : 'application';
            if (!manages) state.agent = value;
            showSettings();
        } else if (id === 'sol-wait-limit') {
            if (!waitRule || !/^\d{1,4}$/.test(value)) return;   // half typed, or no number of days: the rule stays as it was
            waitRule.criteria = [Number(value)];
        } else if (id === 'sol-place') {
            const { state: inState, county } = settings.places.find(p => placeName(p) === value);
            Object.assign(application.home, { state: inState, county });
        } else if (name === 'lender') return void pickLender(value);
        else if (name === 'battery') application.install.battery = value;
        else if (dataset.lender) {
            changeLender(dataset.lender, target);
            if (name === 'standard') keepFocus(showSettings);   // what it asks for depends on it
        }
        else if (name) {
            const [at, last] = holder({ ...application, fees }, name);
            at[last] = type === 'checkbox' ? checked : type === 'number' && value !== '' ? Number(value) : value;
        } else return;
        show();
        if (type === 'radio' || type === 'checkbox') say();   // redrawn already: its own change event never gets here
        if (name === 'battery') savedApplication();
    }

    function onClick(e) {
        const link = e.target.closest('a[href^="#"]');
        if (link && goTo(link.getAttribute('href').slice(1))) return e.preventDefault();
        const button = e.target.closest('button');
        if (!button) return undefined;
        if (button.id === 'sol-tap') switchTap();
        else if (button.dataset.view) {
            state.view = button.dataset.view;
            show();
            $(state.view === 'dashboard' ? 'sol-waits-open' : 'sol-view-dashboard').focus();   // what was pressed is gone from view
        }
        else if (button.id === 'sol-send') handOver();
        else if (button.getAttribute('role') === 'tab') openTab(button.getAttribute('aria-controls'));
        else if (button.id === 'sol-edit') {
            state.editing = !state.editing;
            show();
            if (state.editing) firstBox($(state.tab))?.focus();
            else savedApplication();
        } else if (button.dataset.open) {
            state.open = state.open === button.dataset.open ? null : button.dataset.open;
            showSettings();
            show();
        }
        return undefined;
    }

    function onKey(e) {
        if (e.key === 'Enter' && !e.isComposing && e.target.matches('.sol-edit input')) {   // Enter in a box is Save, as in any form
            e.preventDefault();
            $('sol-edit').click();
            return;
        }
        if (e.target.getAttribute('role') !== 'tab') return;
        const at = TABS.indexOf(state.tab);
        const to = { ArrowRight: (at + 1) % TABS.length, ArrowLeft: (at + TABS.length - 1) % TABS.length, Home: 0, End: TABS.length - 1 }[e.key];
        if (to === undefined) return;
        e.preventDefault();
        openTab(TABS[to]);
        $(`sol-tab-${TABS[to]}`).focus();
    }

    // The page as it opens: the choices filled in, each box holding what the application holds.

    $('sol-wait-limit').value = waitRule?.criteria[0] ?? '';
    $('sol-person').append(...Object.entries(people).map(([key, p]) => option(key, `${p.name}, ${p.title}`)));
    $('sol-person').value = state.person;
    $('sol-place').append(...settings.places.map(p => option(placeName(p))));
    $('sol-place').value = placeName(application.home);
    for (const box of el.querySelectorAll('[name]')) {
        const [at, last] = holder({ ...application, fees }, box.name);
        if (!Object.hasOwn(at, last)) throw new Error(`solar-application: page.html has a box for ${box.name}, which the application does not hold`);
        box.value = String(at[last]);
    }
    $('sol-lenders').append(...Object.keys(lenders).map(id => make('tr', { id: `sol-row-${id}` })));

    const listeners = { input: onInput, change: say, click: onClick, keydown: onKey };
    for (const [type, listener] of Object.entries(listeners)) root.addEventListener(type, listener);
    show();

    return {
        definition: def,
        /** What the Tap Rules read, as it stands: { page, application, lender, battery, person }; lender is null until one is picked. */
        sources: () => sourcesWith(state.lender),
        unmount() {
            latest++;
            dashboard.stop();
            for (const [type, listener] of Object.entries(listeners)) root.removeEventListener(type, listener);
            el.replaceChildren();
        },
    };
}
