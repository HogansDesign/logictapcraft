// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

/**
 * From evaluated rules to the answer: drop what can't be used, gather the warnings, reach the verdict,
 * and the one result the engine returns when it can't evaluate at all. The shape is in
 * docs/reference/results-and-failure-semantics.md; the PHP port's is LogicTapcraftService::finalEvaluationSummary().
 */

/**
 * The single result the engine returns when it could not evaluate.
 *
 * Rules are rails, not barriers. A broken rail does not close the road: the caller proceeds
 * without protection. So this reports `success: true`: nothing is blocked, because no rule ran.
 *
 * `engine_error` is the point. A failed evaluation must never be indistinguishable from a clean
 * pass, or a checklist can stop running and nobody finds out. A caller reads `engine_error` to
 * know the rails were down, and says so.
 *
 * Every "cannot answer" path funnels here rather than returning null or rejecting, both of which
 * a caller would read as an ordinary pass with nothing to report.
 */
export function engineUnevaluated(reason, log, where = {}) {
    // The one line both ports write when nothing was checked (EvaluationController, LogicTapcraftService),
    // naming the set (type, area) when it is known, so an alert on UNCHECKED sees either.
    // The sentence is `message`, as engine_error's: `reason` names a code on every other line.
    log.error('LogicTapcraft could not evaluate: proceeding UNCHECKED.', { ...where, message: reason });

    return {
        success: true,
        engine_error: { message: reason, dropped: [] },
        conclusion_by: 'engine',
        // No rule refused, so there is no refusal message. A caller must not present this as a
        // restriction: there is nothing for the user to go and fix.
        conclusion_notice: null,
        evaluations: [],
        warnings: [],
        failed_without_blocking: { warned: 0, logged: 0 },
        reactions: []
    };
}

/**
 * One entry of engine_error's `dropped`: the rule (its id, and its sequence: a sub-rule's own, 5.1), a
 * reason code, its message and the context it was dropped in. LogicTapcraftService::dropped().
 */
export function dropped(rule, reason, message, context = {}) {
    return { rule, reason, message, context };
}

/**
 * A dropped rule as an ERROR line carries it: the rule, the reason and the context's names (source,
 * fields, column, reads). The message is left out, and so are the criteria a source was loaded with and
 * its detail: they hold data, or the rule's own stored text, and are on the DEBUG line beside it.
 * LogicTapcraftService::logDropped().
 */
export function logDropped(log, message, entry) {
    const { criteria, detail, ...names } = entry.context ?? {};
    log.error(message, { rule: entry.rule, reason: entry.reason, context: names });
    log.debug('The rule dropped, in full:', entry);
}

/** engine_error's message: "2 rules and 1 sub-rule dropped out of the evaluation". */
function droppedLine(entries) {
    // A sub-rule's sequence has a fractional part (5.1); a parent's is whole.
    const subs = entries.filter(d => typeof d.rule.sequence === 'number' && !Number.isInteger(d.rule.sequence)).length;
    const rules = entries.length - subs;
    const parts = [];
    if (rules > 0) parts.push(`${rules} ${rules === 1 ? 'rule' : 'rules'}`);
    if (subs > 0) parts.push(`${subs} ${subs === 1 ? 'sub-rule' : 'sub-rules'}`);
    return `${parts.join(' and ')} dropped out of the evaluation`;
}

/**
 * The rules and sub-rules that failed and blocked nothing, by what their failure did: a WARN warned, a
 * LOG only logged. A parent counts when it failed; a sub-rule only when it ran (its parent passed, and
 * it is switched on) and failed. The verdict never reads them: they are there so the author can tell a
 * set that passed cleanly from one that passed over failures. LogicTapcraftService::failedWithoutBlocking().
 */
function failedWithoutBlocking(evaluations) {
    const counts = { warned: 0, logged: 0 };
    const count = (node) => {
        if (node.passed !== false) return;
        if (node.on_fail === 'WARN') counts.warned++;
        if (node.on_fail === 'LOG') counts.logged++;
    };
    for (const parent of evaluations) {
        count(parent);
        if (parent.passed === true) for (const sub of parent.sub_rule ?? []) if (!sub.inactive) count(sub);
    }
    return counts;
}

/**
 * The final verdict: the first RESTRICT that failed decides it, a parent before its own sub-rules,
 * in the order evaluated (sequence order). A WARN never blocks.
 *
 * @param results
 */
function setConclusion(results) {
    const summary = {
        "success": true,
        "conclusion_by": null,
        // Only a set that actually evaluated can report a pass. With nothing evaluated (an empty
        // area, or every rule dropped) there is no verdict to report.
        "conclusion_notice": results.evaluations.length > 0 ? 'These Tap Rules Passed.' : null,
        "evaluations": results.evaluations,
        "warnings": results.warnings,
        "failed_without_blocking": failedWithoutBlocking(results.evaluations),
        "reactions": results.reactions
    };

    for (const parent of results.evaluations) {
        if (parent.passed === false && parent.on_fail === 'RESTRICT') {
            summary.conclusion_by = parent.sequence;
            summary.success = false;
            summary.conclusion_notice = parent.fail;
            return summary;
        }

        if (parent.passed === true && Array.isArray(parent.sub_rule) && parent.sub_rule.length > 0) {
            for (const sub of parent.sub_rule) {
                if (sub.passed === false && sub.on_fail === 'RESTRICT') {
                    summary.success = false;
                    summary.conclusion_notice = sub.fail;
                    summary.conclusion_by = sub.sequence;
                    return summary;
                }
            }
        }
    }

    return summary;
}

/**
 * The reactions the outcomes triggered, in order: each usable parent's whose on_condition matches its
 * outcome, then (sub-rules run only when the parent passed) each sub-rule's. Each is the reaction as
 * stored, plus where it came from: `sequence`, the parent's (5) or the sub-rule's own (5.1). The PHP
 * port's is LogicTapcraftService::triggeredReactions().
 */
function triggeredReactions(usable) {
    const triggered = [];
    const collect = (reactions, passed, sequence) => {
        const when = passed ? 'on_pass' : 'on_fail';
        for (const reaction of reactions ?? []) {
            if (reaction.on_condition === when) triggered.push({ ...reaction, sequence });
        }
    };
    for (const parent of usable) {
        collect(parent.reaction, parent.passed, parent.sequence);
        // An inactive sub-rule's pass is a default: it triggers nothing.
        for (const sub of parent.sub_rule ?? []) if (!sub.inactive) collect(sub.reaction, sub.passed, sub.sequence);
    }
    return triggered;
}

/**
 * Gathers the warnings and reaches the verdict. LogicTapcraftService::finalEvaluationSummary().
 *
 * @param results
 * @param engineErrors  dropped() entries collected upstream, reported in engine_error
 * @param log           a devLogger-shaped logger
 * @param where         { type, area }: the set, named on the summary line when known
 */
export function finalEvaluationSummary(results, engineErrors, log, where = {}) {
    // Every result here is usable: the engine builds each one (passed from an operator, the sequence read
    // by Rule, sub_rule a list), and a WARN always has its message, since Rule refuses one without.
    const usable = results;

    const structuredSummary = {
        success: true,
        evaluations: usable,
        conclusion_by: null,
        conclusion_notice: null,
        warnings: []
    };

    const warnBranchTaken = (node) =>
        (node.passed === false && node.on_fail === 'WARN')
        || (node.passed === true && node.on_pass === 'WARN');

    // Gather the WARNs, parent and sub-rule
    for (const parent of usable) {
        if (warnBranchTaken(parent)) {
            structuredSummary.warnings.push({
                level: 'parent',
                when: parent.passed ? 'on_pass' : 'on_fail',
                rule_id: parent.id,
                sequence: parent.sequence,
                type: parent.type,
                area: parent.area,
                message: String(parent.warn)
            });
        }

        if (Array.isArray(parent.sub_rule)) {
            parent.sub_rule.forEach((sub) => {
                // An inactive sub-rule's pass is a default: it warns of nothing.
                if (!sub.inactive && warnBranchTaken(sub)) {
                    structuredSummary.warnings.push({
                        level: 'sub_rule',
                        when: sub.passed ? 'on_pass' : 'on_fail',
                        rule_id: parent.id,
                        sequence: sub.sequence,
                        type: parent.type,
                        area: parent.area,
                        depends: sub.depends,
                        message: String(sub.warn)
                    });
                }
            });
        }
    }

    structuredSummary.reactions = triggeredReactions(usable);


    const summary = setConclusion(structuredSummary);

    // Both at once, deliberately. A rule that evaluated and restricted still restricts, while
    // engine_error reports the rules that couldn't be evaluated. A caller treats engine_error as
    // something to REPORT, never as a verdict.
    if (engineErrors.length > 0) {
        summary.engine_error = { message: droppedLine(engineErrors), dropped: engineErrors };
    }

    // The one line every run ends with, whatever decided it: the verdict and its counts, never the data
    // or the rules' text (INFO and above may reach a host's monitoring). The whole result is at DEBUG.
    log.debug('The result, in full:', { summary });
    // The PHP port's line, in its words and keys (EvaluationController): one alert finds either.
    log.info('Tap Rules evaluated.', {
        ...where, success: summary.success, conclusion_by: summary.conclusion_by,
        rules: (summary.evaluations || []).length, warnings: (summary.warnings || []).length,
        ...(summary.engine_error ? { engine_error: summary.engine_error.message } : {}),
    });
    return summary;
}
