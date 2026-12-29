// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * The Acme Solar demo: the company's own screen (the solar-application page module), and Behind the scenes under it.
 *
 *   import { mountSolarDemo } from '/logictapcraft/demo/solar.js';
 *   mountSolarDemo(document.getElementById('acme-solar'));
 *   mountSolarDemo(root, { config, hits: (run) => send(run) });   // the host's LogicTapcraft config; each run recorded by the host
 *
 * This page is the module's host: it builds the engine over the module's rules.json, keeps each line the engine writes,
 * and hands every run to the fold. The rules are the module's file, the data the files in data/, and
 * the page writes neither.
 */
import { createFileRuleSource, createLogicTapcraft } from '../js/logictapcraft.js';
import { definition, mount, rules } from './solar-application/module.js';
import { BehindTheScenes, recordLines } from './behind-the-scenes.js';

/** Said with each run a save asked for: this page runs the rules more often than an application should. */
const ON_SAVE = 'Running the rules on every save is for this demonstration only: in production, run them where something is decided.';

const WORDS = {
    rules: 'The rules behind this page',
    note: "The rules a lender is checked by, the engine's log, and what was processed",
    moment: { heading: 'A lender is picked, or the application is saved or handed over' },
    stops: 'stops the pick',
    says: 'the checklist',
    nothing: 'Nothing has run yet. With Logic Tapcraft on, the rules run each time a lender is picked, and each time the application is saved or handed over.',
};

/** The value at a dotted path of the data. */
const read = (data, path) => path.split('.').reduce((v, part) => v?.[part], data);

/**
 * @param {Element} root               where the demo goes; its contents are replaced
 * @param {object}  [host]
 * @param {object}  [host.data]        the module's data, unless the demo's own files
 * @param {function(): Date} [host.now]  the clock
 * @param {object}  [host.config]      the host's LogicTapcraft config (default: levels 1 and 2 print)
 * @param {function(object): (Promise|void)} [host.hits]  records one run ({type, area, result, elapsed_us,
 *        rule_elapsed_us}) when the config's hits is on: the demo's rules are files, so whether and where a run is
 *        kept is the host's. Left out, the demo records nothing, whatever the config's hits says
 * @returns {Promise<{solar: object, behind: BehindTheScenes}>}
 */
export async function mountSolarDemo(root, { data = null, now = () => new Date(), config = null, hits = null } = {}) {
    const [def, set] = await Promise.all([definition(), rules()]);
    const { logLevels = [1, 2], hits: recording, ...rest } = config ?? {};
    const recorded = recordLines(logLevels);
    if (hits && recording !== undefined) rest.hits = recording;
    // Debug on, so Under the hood has each rule's line, unless the host's config turns it off: showing what the engine did is what the fold is for.
    const logicTapcraft = createLogicTapcraft({
        rules: createFileRuleSource(() => ({ rules: set })), logger: recorded.logger, now, document: root.ownerDocument,
        config: { ...rest, debug: rest.debug ?? true, logLevels: recorded.levels },
        // The page hands the engine all its data, so a run to record is all it ever sends.
        ...(hits ? { transport: (payload, onSuccess, onError) => {
            const { action, ...run } = JSON.parse(payload);
            Promise.resolve().then(() => hits(run)).then(onSuccess, onError);
        } } : {}),
    });

    const behind = new BehindTheScenes({ def, rules: set, words: WORDS });
    behind.update(null);
    const app = root.ownerDocument.createElement('div');
    const fold = root.ownerDocument.createElement('div');
    fold.className = 'ltcd';
    fold.append(behind.node);
    root.replaceChildren(app, fold);

    const solar = await mount(app, {
        data, now, logicTapcraft, rules: set,
        onResult(run) {
            const lines = recorded.take();
            behind.update(run && {
                result: run.result,
                data: run.sources,
                keys: Object.fromEntries(def.sources.map(({ name, key }) => [name, read(run.sources, key)])),
                when: {
                    pick: () => `${run.sources.lender.name} was picked, with the application as it stood then.`,
                    save: () => `The application was saved, ${run.sources.lender ? `with ${run.sources.lender.name} asked for` : 'with no lender asked for yet'}. ${ON_SAVE}`,
                    handoff: () => `The application was handed to Closing, with ${run.sources.lender.name} picked.`,
                }[run.moment](),
            }, lines);
        },
        onView(view) { fold.hidden = view === 'dashboard'; },   // the rules and the log go with the application
        onShowRules: (sequences) => behind.openRules(sequences),
    });
    return { solar, behind };
}
