<!-- audience: adopter, author · depth: guide -->
<!-- summary: Console runs, and scenarios kept as cases your CI runs end to end on the whole set, in both engines -->
# Testing Rules

_Last updated: 2026-12-29 16:33:22 CST_

Test a rule two ways: run it in the console against live rules with mock data (§1), and keep its
scenarios (§2) as cases your CI runs on all of a tap's rules, in both engines. To check your own data
sources and backend, see
[Testing your implementation](testing-your-implementation.md).

---

## 1. Console: live rules, mock data

`logicTapcraft.testEvaluation(type, area, datasets, { rules }?)` evaluates the area's **live** Tap Rules
against mock data keyed by data source (by default `window.testApplication.datasets`), with every log
level on, and resolves the result. With `{ rules }`, it runs those rules instead (below).

**The console sees only what the page puts on `window`.** `logicTapcraft` here is the page's `createLogicTapcraft()` instance, so the page
says `window.logicTapcraft = createLogicTapcraft(…)`, in a sandbox at least. `devLogger` you import there yourself ([Logging](#logging), below).

```javascript
window.testApplication = {
    testing: true,
    datasets: {
        request: { payment_type: "LEASED", co_borrower_named: false,
                   start: "2026-11-12", end: "" },
        lender: { max_amount: 10 }
    }
};
logicTapcraft.testEvaluation("STATUS", "APPROVED");
```

Inspect a tap's rules (when the engine was given a `transport`; given `rules`, its `ruleManager` is `null`: call your own function):

```javascript
logicTapcraft.ruleManager.getTapRules("STATUS", "APPROVED").then(r => console.log(JSON.stringify(r, null, 2)));
```

Run a draft before it goes live: `{ rules }` replaces the stored set for that run. The rows run in
sequence order, as a stored set does, and each is read through `Rule` as a stored row is (a row it refuses drops out of the
run, named in `engine_error`). An inactive row is skipped, as in every evaluation: to try a rule that is
switched off, pass a copy with `active: 1`:

```javascript
const draft = { type: "STATUS", area: "APPROVED", sequence: 1, active: 1, target: ["request.amount"],
                operator_name: "num_<=", criteria: ["{{ lender.max_amount }}"],
                on_fail: "RESTRICT", on_pass: "CONTINUE", pass: "Within the lender's limit.", fail: "More than the lender allows." };
await logicTapcraft.testEvaluation("STATUS", "APPROVED", undefined, { rules: [draft] });  // undefined: the page's datasets
```

To try a draft beside the live rules, pass both: `{ rules: [...live, draft] }` with `live` from
`getTapRules()` above.

### Logging

```javascript
const { default: devLogger } = await import('/logictapcraft/js/DevLogger.js');
devLogger.setLevel(1, 2, 3, 4, 5);   // everything
devLogger.setLevel(999);             // focus() lines only
devLogger.capture(true);             // record every line printed; devLogger.report() reads it
```

What each log line means is in [DevLogger](dev-logger.md).

## 2. Scenarios

Each rule's `rule_description.md` lists Given / When / Then scenarios. Include the cases where the
rule must **not** fire:
- the gate doesn't apply;
- the value is exactly on the boundary;
- the value is empty and a companion `exists` rule owns it.

Try every scenario, in the [Practice Lane](practice-lane.md) or as cases (below), before **Active** is ticked.

### Cases: your scenarios, run end to end

Keep a scenario as a **case**: data, and what the Tap Rules must reach on it. Each rule folder holds
one rule's export; the cases sit beside them, one file per tap, and every case runs on its
**whole set**, so it proves how the rules work together (their order, the first `RESTRICT`, a gate that
stops the rest), in both engines, in your CI. Every result is recorded once and held to the byte after:
a change to any rule, message or reaction shows in the diff you review.

```text
rules/
├── APPROVED-01-max-amount/rule_definition.json     one folder per rule: its export
├── APPROVED-02-cover-named/rule_definition.json
├── cases/STATUS/APPROVED.json                    the set's cases
└── results/STATUS/APPROVED.json                  every case's whole result, recorded
```

A set is every rule folder of one (type, area), in sequence order, **each switched on**: the set as it
will run once its rules are switched on, whatever each file says. A cases file is
`{"today": "2026-11-08", "cases": [...]}`, `today` pinned (a date is noon UTC; a full ISO instant works
too), and each case:

| Key | Holds |
|---|---|
| `name` | What this case is: unique in its set |
| `rule`, `scenario` | Optional: the rule folder and the row of its description's scenario table this case proves |
| `today` | Optional: this case's own today |
| `data_sources` | The data, as the engine reads it |
| `unavailable` | Optional: the sources that could not be loaded, each with its reason, `{"user_authorization": "fetch_failed"}` |
| `expect` | What both engines reach: `success`, `conclusion_by`, `passed` per rule evaluated, the `reason` of each rule `dropped`, and the `reactions` triggered (`"<seq> <on_condition> <action> [<scope>] [<ids>]"`, a script's ids left out), in that order |
| `page` | Optional, for your own browser checks: what the reactions do to the page (the runner reads none of it) |

A whole cases file, for the two rules above, *the amount is within the lender's maximum* and *a cover is named*. `passed` is a plain
list, one `true` or `false` for each rule that was judged, in sequence order; a rule that dropped out is not in it, and gives its reason to
`dropped` instead. `success` stays `true` in the last case: a rule that could not be checked blocks nothing.

<!-- checked: cases/STATUS/APPROVED.json -->
```json
{
  "today": "2026-11-08",
  "cases": [
    {
      "name": "within the maximum, a cover named",
      "data_sources": {"request": {"amount": 8000, "cover": "Sam"}, "lender": {"max_amount": 10000}},
      "expect": {"success": true, "conclusion_by": null, "passed": [true, true], "dropped": [], "reactions": []}
    },
    {
      "name": "over the maximum, a cover named",
      "rule": "APPROVED-01-max-amount",
      "data_sources": {"request": {"amount": 12000, "cover": "Sam"}, "lender": {"max_amount": 10000}},
      "expect": {"success": false, "conclusion_by": 1, "passed": [false, true], "dropped": [], "reactions": []}
    },
    {
      "name": "the lender could not be loaded",
      "rule": "APPROVED-01-max-amount",
      "data_sources": {"request": {"amount": 12000, "cover": "Sam"}},
      "unavailable": {"lender": "fetch_failed"},
      "expect": {"success": true, "conclusion_by": null, "passed": [true], "dropped": ["source_unavailable"], "reactions": []}
    }
  ]
}
```

**Nothing skips:** a set with no cases file, a cases file with no set, a case out of this shape and a
set with nothing recorded each fail, naming what to add. Record the results with
`LOGICTAPCRAFT_CASES_RECORD=1`, the first time and whenever a rule changes on purpose, and review what it
writes as you review code. Record mode still checks every `expect`. A `call` reaction reaches only the
handlers you give the check (none by default: each receipt says `501`), so your real handlers never run
in a test; give fakes to record what a rule asked for.

**With PHP alone**, run the command the package installs:

```text
vendor/bin/logictapcraft-cases rules/             every case, to its expect and its recorded result
vendor/bin/logictapcraft-cases --record rules/    records each set's results, and checks every expect; a file it can't write fails
```

It prints each check and the verdict (`RULE CASES OK (3 of 3 passed)`), and exits `0` when every check
passes, `1` when one fails, `2` when it is asked wrongly (no folder, an option it doesn't know). Composer runs only your own project's scripts, so add it to your
`composer.json` to run it as `composer rules:check` (and `composer rules:record`), here and in CI:

```json
"scripts": {
    "rules:check": "logictapcraft-cases rules/",
    "rules:record": "logictapcraft-cases --record rules/"
}
```

No call reaction reaches a handler there.

**In JavaScript**, `checkCases()` (`/logictapcraft/testing/ruleCases.js`) runs the same files through the
JS engine, holding every case to the same `expect` and the same recorded results (the call receipts
are PHP's alone: the browser hands a call to no handler, so its record mode writes none; record a set
whose rules make a call with PHP). Hand it the files, parsed; with `record: true`
its report's `records` holds each set's results file to write. It runs in any test runner, or in
the browser's console (`const { checkCases } = await import('/logictapcraft/testing/ruleCases.js')`); in Node, saved as `check-rules.mjs` in your project's root and run with
`node check-rules.mjs` (it exits `1` when a check fails):

<!-- checked: check-rules.mjs -->
```javascript
import { readdirSync, readFileSync, existsSync } from 'node:fs';
import { checkCases, formatReport } from './vendor/hogansdesign/logictapcraft/public/testing/ruleCases.js';

const json = (path) => JSON.parse(readFileSync(path, 'utf8'));
const byPair = (dir) => existsSync(dir) ? Object.fromEntries(readdirSync(dir).flatMap(type =>
    readdirSync(`${dir}/${type}`).map(f => [`${type}/${f.replace(/\.json$/, '')}`, json(`${dir}/${type}/${f}`)]))) : {};
const folders = Object.fromEntries(readdirSync('rules').filter(f => existsSync(`rules/${f}/rule_definition.json`))
    .map(f => [f, json(`rules/${f}/rule_definition.json`)]));
const report = await checkCases({ folders, cases: byPair('rules/cases'), results: byPair('rules/results') });
console.log(formatReport(report));
process.exitCode = report.ok ? 0 : 1;
```

Installed by npm ([Getting Started: Node.js](../getting-started/node.md#1-get-it)), import it from `@hogansdesign/logictapcraft/testing/ruleCases.js` instead.

Each of the [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources#the-sources) ships its rules in a folder laid out so.
