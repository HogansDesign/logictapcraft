<!-- audience: adopter, author · depth: guide -->
<!-- summary: The JS port's console log: levels, a test run, reading a run, capture, a host's own logger -->
# DevLogger: reading an evaluation run

_Last updated: 2026-12-28 09:13:42 CST_

`devLogger` is the **JS port's** console logger. It is where a rule author sees how an evaluation run
in the browser went: which rules ran, what each read from the data, which passed or failed and why,
and whether the set could be evaluated at all. The Rule Editor checks a rule's shape on save; this is
the check on its **behaviour**, against data. The PHP port's logging is separate: it writes its own
lines to the host's PSR-3 logger, and nothing here applies to it.

---

## Levels

Each level is switched on by its number; only the levels switched on are printed.

| Level | Name | What the engine writes at it |
|---|---|---|
| 1 | CRITICAL 🛑 | Nothing: the engine never writes at it. It is the host's, for its own page's failures (a page module that would not load) |
| 2 | ERROR ⛔ | A rule or sub-rule **dropped because the engine couldn't check it** (a field not in the data, a row the engine refuses, a blank setting, a source that can't be had), a set that couldn't be evaluated (`engine_error`), an empty set, a bad value an operator refused (not a number, an invalid date, a pattern outside the shared syntax). An operator's error ends with the rule it came from: `{ rule: { id, sequence } }`, a sub-rule's sequence its own (`5.1`). A rule that fails its check is a verdict, not an error: it prints nothing here |
| 3 | WARN ⚠️ | Nothing failed, but something did nothing: a reaction whose element isn't on the page. Also the host's own warnings |
| 4 | INFO ℹ️ | One line per run, whatever decided it: `Tap Rules evaluated.`, the PHP port's line (the set and the verdict with its counts: `type`, `area`, `success`, `conclusion_by`, `rules` evaluated, `warnings`, and `engine_error`'s message when a rule dropped out) |
| 5 | DEBUG 🚧 | The run, one line per step: the Tap Rules as loaded, one line per rule and per sub-rule (what it read and decided), each rule dropped in full, the reactions to run and the whole result. Enough to find the spot to look closer at |
| 999 | FOCUS 🚦 | Yours alone: a line you add with `focus()` while working on a rule or the engine, to look closer at one spot, and take out before you commit. No shipped script writes one (a test fails if one does) |

**What a line carries.** CRITICAL, ERROR, WARN and INFO lines may reach more than an author: a host can
forward them to its monitoring, and a production page switches on 1–2. So they carry **names**, never
data: the rule (`id`, `sequence`), a reason code, a source, a field path, a column, a handler, a count.
The values a rule read, its criteria, a regex pattern, the key a source was loaded with, what a backend
answered, a reaction's script and the rule's own messages are on the DEBUG line beside it. DEBUG is never
switched on in production.

Each line leads with its level's road sign: the stop sign, no entry, the warning sign, information,
the work zone and the signal. They are the theme's `--ltc-sign-*` tokens ([theming](theming.md)): the
Practice Lane's Log shows the same signs, and the PHP port names them for a host's log
(`LogicTapcraft\Logging\LogSigns`, [PHP engine](../reference/php-engine.md)).

What a host switches on is the host's choice, per environment, in its
[Logic Tapcraft configuration](../reference/js-engine.md#tapcraft-configuration) (`logLevels`): for
example 1–5 in a sandbox and 1–2 in production. With none, `devLogger` prints CRITICAL and ERROR. The
demo prints 1–2 unless its host passes a configuration, so a visitor's console shows only what went wrong; its
Under the hood panel shows every line of each run, DEBUG included, through a logger of its own, with `debug` on
unless its host's configuration turns it off. At
1–2 a clean run, and a run that restricts, print nothing: only what went wrong. At 1–4 every run adds
its one `Tap Rules evaluated.`

## Switching levels in the console

The engine and the console share one `devLogger`, imported from the URL the page serves it at:

```javascript
const { default: devLogger } = await import('/logictapcraft/js/DevLogger.js');

devLogger.setLevel(1, 2, 3, 4, 5);   // everything
devLogger.setLevel(1, 2, 4);         // errors and each run's outcome
devLogger.setLevel('error', 'info'); // by name, any case
devLogger.setLevel(999);             // focus() lines only
devLogger.setLevel();                // nothing
devLogger.getLevel();                // the levels switched on, e.g. [1, 2]
```

A level stays as set until the page reloads. A level that isn't one (`setLevel(6)`, `setLevel('2')`)
changes nothing: it prints a warning listing the levels, and the levels on stay on. CRITICAL and
ERROR print through `console.error` and WARN through `console.warn`, so the browser console's own
level filter (Errors, Warnings) works on them; INFO, DEBUG and FOCUS print through `console.log`.

## A test run: `testEvaluation()`

`testEvaluation(type, area, datasets)` evaluates the area's **active** rules, as the page gets them,
against data you write, switches levels 1–5 and FOCUS on, and logs the outcome. DEBUG reaches the
logger only with the configuration's `debug: true`: with it off (the default), a test run shows levels 1–4
and FOCUS, never what the rules read, and says so after its banner: `[ℹ️ INFO] DEBUG lines (what each rule
read and decided) need the config's debug: true; it is off.` It reaches the page's
Tapcraft instance, which the host makes available to the console (for example
`window.logicTapcraft = createLogicTapcraft(…)`). It starts with `[ℹ️ INFO] TEST MODE, WITH TEST DATA`, and
switches FOCUS on so that a `focus()` line you have added prints.

```javascript
await logicTapcraft.testEvaluation('STATUS', 'APPROVED', {
    request: { amount: 12, status: 'APPROVED' },
    lender: { max_amount: 15 },
});
```

It ends with the whole result at DEBUG (to expand), then two lines at INFO, the run's `Tap Rules evaluated.`
and a recap, and resolves the [result](../reference/results-and-failure-semantics.md):

```text
[🚧 DEBUG] The result, in full: { summary: { success, conclusion_by, conclusion_notice, warnings, evaluations, reactions } }
[ℹ️ INFO] Tap Rules evaluated. { type: 'STATUS', area: 'APPROVED', success: true, conclusion_by: null, rules: 3, warnings: 0 }
[ℹ️ INFO] Test Tap Rules evaluated. { type: 'STATUS', area: 'APPROVED', success: true, conclusion_by: null, rules: 3 }
```

`evaluations` holds one entry per rule that ran: its `passed` and its `sub_rule` results. What a
rule's target read is in the log, not the result: the DEBUG line `Rule evaluated: { rule, operator, target, read, criteria, passed, checked, references, message }`
(the PHP port logs it too), `references` only when its criteria hold one and `message` only when the outcome has one. Leave a field out of the datasets to see what a missing field does, and
change one value at a time. The levels stay at 1–5 and FOCUS afterwards; set them back with `setLevel()`.

To run a rule that isn't live yet (a draft), pass it as a fourth argument. `{ rules }` runs those
rules in place of the stored set, in sequence order, skipping an inactive one as every evaluation
does (pass a copy with `active: 1` to try it); the banner reads `TEST MODE, WITH TEST DATA AND THE RULES GIVEN`:

```javascript
await logicTapcraft.testEvaluation('STATUS', 'APPROVED', datasets, { rules: [draft] });
```

Each row is read through `Rule`, as a stored row is: one it refuses drops out alone (`row_refused`), the
rest of the rules still run, and `engine_error` names it; anything but a list makes the run unevaluated.
Writing test data, and keeping scenarios, is in [testing rules](testing-rules.md).

## Reading a run

Every line's text is fixed: what varies (a source, an id, a reason) is in its context, never in the
text, so one alert or search finds every occurrence and no value can forge a line. The operators' own
ERROR lines are the one exception: each names its operator, in words both ports share.

| You see | It means | Do |
|---|---|---|
| `[ℹ️ INFO] Tap Rules evaluated.` with `success: true` and no `engine_error` | Every active rule ran; none that blocks failed | Nothing |
| `Tap Rules evaluated.` with `success: true` and an `engine_error` | None of the rules that ran blocked, but some dropped out unchecked: `engine_error` names them | Read their `Rule could not be evaluated and was SKIPPED` lines, above it |
| `Tap Rules evaluated.` with `success: false` and `conclusion_by: 7` | Rule 7 (by sequence) was the first `RESTRICT` to fail | Switch DEBUG on: `The result, in full:` has its `conclusion_notice`, and rule 7's `Rule evaluated:` line what it read and decided |
| `conclusion_by: 7.2` | Sub-rule 7.2 (of rule 7) concluded it | Look at rule 7's `sub_rule` results for 7.2 |
| `[⚠️ WARN] A reaction names an element that is not on the page; nothing done.` `{ action, id }`; its kin: `A reaction's element has no parent…` or `…no enclosing <li>…` `{ action, id, scope }`, `A readonly reaction's element holds no input, select or textarea…` `{ id, scope }`, `A readonly reaction found an input that cannot be made read-only…` `{ id, type }` | The rule's outcome triggered the reaction, but the page has no such element, or nothing it can act on | Fix the reaction's `ids` or `scope`, or the page |
| `[⛔ ERROR] A page reaction failed; the verdict stands.` `{ action, id, err }` | An element a `readonly`, `hide` or `remove` names could not be acted on: something threw. The reactions after it still ran | Look at that element, and at any code of yours that changes it |
| `[⛔ ERROR] A data source could not be loaded; the rules that read it drop out.` `{ source, reason }` (PHP: the same line, with `type` and `area` too); the criteria it was asked with, why it failed and the backend's detail are at DEBUG (`A data source could not be loaded: what it was asked with.`: `why`, the message it came with; PHP: the exception whole; and the DataLoader's own, `DataLoader: what the backend was asked, and its answer:`) | It could not be had (`not_authorized`, `no_record`: the backend has no data for it, `fetch_failed`, …). One line, in both ports. Each rule that reads it drops out, one line each, below | Check the key, or the system behind the source |
| `[⛔ ERROR] A data source is not JSON: the rules that read it drop out…` `{ source, problem }` | A source set or loaded holds a value JSON cannot carry; `problem` names it | Fix the data at its source |
| `[⛔ ERROR] Rule could not be evaluated and was SKIPPED; the rest of the set still applies.`, `sub_rule could not be evaluated and was SKIPPED; its siblings still apply.` or `Rule could not be read and was SKIPPED…` `{ rule, reason, context }` | One line per rule (or sub-rule) that dropped out, naming it: its rule, its reason and the context's names (the fields, the source, the column), never the message, the criteria a source was loaded with or its detail. DEBUG adds `The rule dropped, in full:` with **the same entry** as in `engine_error.dropped` ([reasons](../reference/results-and-failure-semantics.md#engine_error)): a field not in the data or holding nothing (`field_missing`, `field_blank`: send the field with its value, or fix the path), a blank setting, a source that can't be had, a row the engine refuses (a message missing among them). For a row that isn't valid JSON, DEBUG adds `The rule could not be read; the cause:` with the parser's own words (where it stopped) | Fix that rule, set the setting, or bring the source back |
| `[⛔ ERROR] LogicTapcraft could not evaluate: proceeding UNCHECKED.` `{ type, area, message }` (`message` is `engine_error`'s; `reason` names a code on every other line) (PHP: the same line, with the `exception`; the engine's own, for a throw past the rules, `{ exception }`) | Nothing was checked (no rules source, a set that wouldn't load, a rule store that is down). `success` is `true` and `engine_error` says why. Both ports write this one line whenever nothing was checked: alert on `UNCHECKED` | Fix the cause in `message`: **nothing was enforced** |
| `[⛔ ERROR] LogicTapcraft Tap Rules are EMPTY…` | No active rules for that type and area | Check the type, the area and `active` |

At DEBUG a run reads: `Tap Rules to evaluate:` (the rows as loaded), then **one line per rule**,
`Rule evaluated: { rule, operator, target, read, criteria, passed, checked, references, message }`, and one per sub-rule that ran,
`sub_rule evaluated: { rule, operator, depends, read, criteria, passed, checked, references, message }`, the same in both ports: `checked` is the check in words (`request.amount num_<= [10]`, as the Practice Lane's Run it writes it); `references`, there only when the criteria hold a `{{ }}` reference, the value behind each; and `message`, the text its outcome shows (its `warn` when it took a `WARN` branch, else its `pass` or `fail`);
`Reactions to run:`, then `The result, in full:`. Beside them, only what points at a cause: `A path is not
in the data.` `{ path, missing }` (exactly where a path stopped), an inactive rule skipped, `The rule dropped, in
full:`, the parser's cause, a pattern outside the shared syntax, what a source was asked with. A line
names its rule, so you know where to add a `focus()` of your own to look closer (an operator's own
working, say), and take it out again.

## Capture

`capture(true)` starts a fresh record of every line printed from then on (a level that is off is
neither printed nor recorded). `capture(false)` stops, prints the record once as a
`📎 Report: N entries` object to expand or copy, and answers it. `report()` reads the record at any
time; `clearCaptures()` empties it. Nothing is stored beyond the page.

```javascript
devLogger.capture(true);
await logicTapcraft.testEvaluation('STATUS', 'APPROVED', datasets);
const run = devLogger.capture(false);          // { started, logs: [{ timestamp, level, args }] }
copy(JSON.stringify(run, null, 2));            // the browser console's copy(): the whole run, as JSON
```

Each recorded argument is a copy taken when it was logged, so the record shows the data as it was
then, and is JSON whatever was logged: an `Error` keeps its name, message, stack, own fields and
cause; `undefined`, functions and BigInts are written as text (`"[undefined]"`); a cycle reads
`"[Circular]"`; a page element reads `"[INPUT#note]"`.

## A host's own logger

`createLogicTapcraft({ logger })` takes anything with `debug`, `info`, `warn` and `error`, a class with
private fields included (its methods are always called on the logger itself); `devLogger` is the default. A host that passes its own logger receives the same lines
([JS engine](../reference/js-engine.md)). `createDevLogger({ levels })`, exported beside it, makes a
second devLogger with levels of its own, for a widget that should log apart from the page.
