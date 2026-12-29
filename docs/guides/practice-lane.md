<!-- audience: adopter, author · depth: guide -->
<!-- summary: Try a rule before it is real: import a copy, change it, and run it in both engines on your own data -->
# The Practice Lane

_Last updated: 2026-12-28 23:51:40 CST_

A page of its own, beside Rule Manager, where a rule author tries a rule before it is real:

1. **Export** a rule from Rule Manager ([export and import](rule-manager.md#the-editor-as-shipped)), then
   **Import a rule from JSON** here. Or start from **Quick Start** (the demo's worked rules, or a [Tapcraft Source](#a-tapcraft-source)'s), or a **+ New rule** of your own.
2. The import is a **copy**: its type and area end `_COPY`, so a glance at the name tells you that you are in the Practice Lane
   and not among the real rules, however busy the day. It goes at the end of that set, and no rule is
   ever replaced. Each value it reads is added to your **Practice Lane DataSource**, a guess you change to
   your own.
3. **Work on it:** the rule in the Rule Editor below, its values in the Practice Lane DataSource, each with
   its own Save, kept for the next visit.
4. **Run it** runs the Tap Rules you pick on your data in both engines, JavaScript in the browser and PHP on
   the server, and shows whether they agree and what the browser engine logged.
5. Happy with it? **Export** it from the lane's editor and **Import** it in Rule Manager, where it comes in
   switched off and unsaved, still named `_COPY`: give it the type and area your app asks for, then save. A
   copy of the demo's rules starts `LTC_`, a reserved name there, so it needs a name of your own first.

Each round trip puts the rule record in your hands, field by field: that is what builds confidence in it.

**Why both engines, every time:** so that you have three answers to hold against each other, yours, JavaScript's and PHP's.

| What you see | Look at |
|---|---|
| All three agree | Nothing: try the next case |
| The engines agree, and it isn't what you expected | The rule, or the data: one of them doesn't say what you meant |
| The engines disagree | Tapcraft: it is one of the [differences we list](../concepts/two-engines.md#where-the-engines-differ), or a fault of ours, and we'd like to [hear of it](https://github.com/HogansDesign/logictapcraft/discussions) |

---

![The Practice Lane, top to bottom. The header, with Quick Start set to US Centers for Disease Control and Prevention (CDC), and Reset All and Import a rule from JSON at the right. A sandbox holding CDC's five rules in a table: what each reads, its check, what happens when it fails and what it says, with Reset sandbox and Transfer a copy above. Then Run it: the Tap Rules picked, CDC DataSource Editor and Your DataSource Editor, the log levels, and Both engines agree over two cards, JavaScript and PHP, each saying Passed.](../images/practice-lane.png)

*The lane on the CDC's worked rules, in a sandbox, after **Run it**. Your own rules are in the Rule Editor, below the run.*

| Part | What it is |
|---|---|
| Header | **The Practice Lane**, one line on what it is for, a link to this page, and the imports: **Quick Start** at the left, a choice of the demo's and each Tapcraft Source's worked rules the host offers, by the full name the host gives it (`sourceNames`) or its provider, with **Import them** ([importing](#importing)); **[Reset All](#reset-all)** and **Import a rule from JSON** at the far right |
| What a pick is doing | Right under the header, from the moment a choice in **Quick Start** is picked: what the lane is waiting on, with a spinner, and, when it can't be opened, why, and where that leaves you. Run it is held meanwhile |
| A note | While you have no practice rule: how to start (pick one in **Quick Start**, import one, or add a new rule below) |
| Run it | Shown once the practice store holds a rule: above **Tap Rules**, what a tap's rules are, and above the **DataSource Editor** buttons, what a data source is, each a sentence with its docs link; the Tap Rules picked, run on the saved data source in both engines, side by side ([Run it](#run-it)), with the **DataSource Editor** button beside it ([the Practice Lane DataSource](#the-practice-lane-datasource)), and each engine's log at the bottom of its card ([the logs](#the-logs)). A card that folds: open on a first visit, then as it was left. What an import did is said here too |
| Screen readers | As in Rule Manager ([the editor as shipped](rule-manager.md#the-editor-as-shipped)); and here, whether the engines agree is said when a run ends (a disagreement at once), and not again when a log level is switched; each engine's card and its result are named and reached by **Tab**; in the DataSource Editor each value is named by its place (**Value 2: key**, **Value 2: type**, **Remove value 2**) and reads its own error, and after a type is changed or a value removed the focus stays in its row, or moves to the row now in its place ([accessibility](accessibility.md)) |
| Your practice rules | Open when the lane holds rules, folded when it holds none (the lane's note says to open it); after that, as the reader leaves it. The Rule Editor as it ships (`LogicTapcraftEditor`), every part of it, as in Rule Manager: search, filters, tags, **+ New rule**, **Save**, **Delete**, **History**, **Export** and **Import**, over the practice store. As in Rule Manager, no rule is listed until a search, a type, an area or a tag narrows the list |

## Importing

**Import a rule from JSON** opens the Import dialog, the same one Rule Manager's **Import** opens: one rule as JSON, as
Export writes it, pasted or from a file. Text that is not one rule is refused in the dialog, by name.
**Quick Start**, the demo's picked, reads the demo's Tap Rules (Acme Solar's, seven rules) and imports
them all, in their order, with the demo's own data: Rosa Whitaker's application, on its way to a lender (a Tapcraft Source picked is [below](#a-tapcraft-source)). Either way, one request, `POST {practice}/import {rules, data}`, all or nothing:

```
the rules ─┬─ each a copy: type and area end _COPY  ─► STATUS · APPROVED becomes STATUS_COPY · APPROVED_COPY
           ├─ each at the end of its set, in order  ─► never replacing a rule; its sub-rules numbered under it
           │                                           (switched on or off as it came)
           ├─ refused: 422, nothing saved, the rule named by its place, the reason said in the dialog
           └─ failed (a store down): 500, nothing saved, every rule it had saved taken back out, your data
                                       source as it was
the data ──┬─ a row for each value the rules read   ─► the guesses below (the demo and a source bring their own)
           └─ added to your data source             ─► every value already there kept as it is
then        the editor lists their set, Run it picks it, and says how many values were added
```

| The rules read | Its row starts as |
|---|---|
| a number (`num_>`, `num_<=`, `between`, `outside`, …) | Number: the check's first number, `0` when it has none |
| a date (`days_from_today_>=`, `date_tolerance`, `day_of_month_<=`, …) | Date: today |
| `is_true` · `is_false` | Yes/No: yes · no |
| `is_empty` | Empty |
| `exists` | Text: `a value` |
| `str_=` · `in_set` | Text: the check's first value, so it passes |
| an `in_set` with only references, and `not_in_set` | Text: `a value` |
| any other text (`str_!=`, `regex`) | Text, blank |
| a `{{ source.field }}` in criteria | Number `0` beside a number or date check (a date's criteria counts days); a list of one, `["a value"]` in an `in_set` and `["another value"]` in a `not_in_set`, so the check runs and passes; else blank Text |

The rows are a guess from each operator, never your data: change them in the **DataSource Editor**. The
first rule to name a field decides its row; a path that is not `source.field`, or that would make a field both
a value and a record, gets none. **Run it** then shows what drops out for want of data, as it would anywhere.

### A Tapcraft Source

A data source you register that implements `TapcraftSourceInterface` is a **Tapcraft Source**: an official, public source with
its worked Tap Rules, ready to tap now (some are written for you, and free: [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources)).
Give `PracticeController` your `DataSourceService`, and the lane offers each one by its provider:

| Request | Answers |
|---|---|
| `GET {practice}/sources` | `{"sources": [{"source": "recalls", "provider": "NHTSA", "sets": ["LTC_NHTSA_RECALLS · CHECK_OUT"]}], "sandbox": true}`: each one you registered, in that order (`[]` with none), and whether the lane keeps [sandboxes](#the-sandbox) |
| `POST {practice}/source {"source": "recalls"}` | With no sandbox: the source asked for its `sampleKey()`, as a tap asks it; then its worked rules imported as above, each switched on, with its answer and its `sample()` as the data. It answers what the import answers, and `source`, the one imported |
| The source can't be read | `503`: its `error` and `reason`, `source` (its name), `provider`, and `refreshable`; nothing imported, and the cause in your log, an ERROR. `refreshable` is `true` for a source that answers from a kept copy (`ShelvedSource`) and has none it can read: with a `refresh` address given, the lane refreshes it at once and asks again, saying so, and offers **Refresh** if that fails. A source that asks its provider itself has no copy to refresh: `false`, and no button |
| No Tapcraft Source by that name, or yours could not be set up (your log names it) | `404`, `unknown_source` |

Opt-in: a source that does not implement it is never offered, and with none registered the lane offers the demo's worked rules alone.

### The sandbox

Give `PracticeController` a cache as well (a PSR-16 cache that outlives a request and that every server shares: `FileCache` in a
folder of yours, or Redis), and the worked rules are **fenced**: picking the demo's or a Tapcraft Source's opens a **sandbox**, never
an import.

```
Quick Start ▾   Acme Solar demo             ┐ one at a time, each pick replacing the last: a sandbox, the worked rules, read only, on a
                NHTSA                       ┘ fresh read of the source and its sample, or the demo's files, kept in your cache for this tab alone
   always beside it: the practice store's rules (the Rule Editor below), and the student's own data, as above
   [Reset sandbox]  the same rules on a fresh read, every change gone
   [Transfer a copy] the rules among the student's own: each replaces the copy already at its place, never a duplicate. The
                     student's own data stays as it is; ticked, "Keep its data too" (the demo's alone) adds what it lacks
```

- **It says what came with it:** each source in its data, and how many values it holds. Its DataSource Editor's title names it.
- **Run it has two editors:** the source's (**FDA DataSource Editor**), its data the student's to change for this tab, and **Your
  DataSource Editor**, the student's own data, kept for the next visit. Run it runs on both together, in both engines. Where both hold a
  value the student's is used, and Run it names each one; removing it from theirs brings the source's back.
- **The sandbox's rules run as they are; the student's own can run here too.** **Tap Rules** lists the sandbox's sets under its name, then the practice
  store's under **Your own rules**, so a rule of their own can read `shortages.…` beside a value they made up. Nothing is written to the practice store but what the
  student saves in their own rules and data, until they transfer a copy.
- **A transfer takes a source's rules, never its data,** so an old copy never hides the source's fresh values. The copies read the source's values, fresh, whenever it is picked here; a change made to those
  values stays in the sandbox. A value to keep goes in **Your DataSource Editor**.
- **The demo's data can be kept too.** It is files that never change, so a kept copy never goes stale: tick **Keep its data too**, and Transfer a
  copy adds the application, the lender, the battery bank and the signed-in person, as you left them in the sandbox, to your own data. Every value you already had
  stays as it was. Rules and data are then yours, to change and run with nothing picked.
- **It is the tab's own:** each tab keeps a random **sandbox key** in `sessionStorage` and sends it with every request, so a closed
  tab can no longer reach its sandbox, and the cache lets it go a day later (`PracticeSandboxController::KEEP_FOR`). A tab the
  browser duplicates carries the same key, so the copy shares its sandbox. The key scopes a
  sandbox to a tab; it is not a security token: who may use the lane is your access control's, and your CSRF token goes in
  `fetchOptions` ([mounting](integrating-a-host.md#7-mount-the-rule-editor)).
- **Transferred copies are the student's:** a type changed to start `LTC_` there is theirs to keep tidy.
- **Every sandbox's key starts `practice_sandbox_`:** clear them all by it (in a file cache, its folder) to reset every student's.

| Request (each a POST of `{key, choice}`, `choice` a Tapcraft Source's name or `demo`) | Answers |
|---|---|
| `{practice}/sandbox` | Opens it fresh: `{choice, label, sets, rules, data}`. For `demo`, the lane sends the demo's `rules` and its `data`; each rule is checked as a save is (`422`). A source that can't be read opens none: `503`, as [an import](#a-tapcraft-source) answers it, unless the lane can refresh it first: it is `refreshable` and the lane has a `refresh` address |
| `{practice}/sandbox_data` | The sandbox, `{choice, label, sets, rules, data}`; with `data`, its data saved first |
| `{practice}/sandbox_evaluate` | Its rules of `{type, area}` run in the PHP engine on `data_sources`, as [Run it](#run-it) asks |
| `{practice}/sandbox_transfer` | Transfer a copy, all or nothing: `{rules, replaced, source}`. For `demo` alone, `"data": true` keeps its data too, and `added` says how many values the student lacked (`422` for a source's, `400` for anything but `true` or `false`). Each rule is numbered by its place in its set and replaces the student's own copy already at that place. Without `data`, the student's own is neither read nor written. A rule refused (`422`, with `index`) or a failure puts every rule back as it was |
| Gone (never opened, its tab closed, its time up) | `404`, `no_sandbox_open`; with no cache given, `404`, `no_sandbox` |

## Reset All

**Reset All** wipes your slate clean: every practice rule of yours, its history with it, and every value in your DataSource Editor,
together. It asks first, saying how many rules go. An open sandbox is closed, and unsaved changes in the Rule Editor go too.

- **Yours alone.** No other student's rules or data change, and neither do the rules in Rule Manager.
- **For good.** There is no undo: **Export** a rule first to keep it.
- **If it fails part way**, the lane says so and shows what is left. Press it again to finish.

It is one request, `POST {practice}/reset {}`, answered `{rules, data}`: how many rules were deleted, and whether there was a data source.

## The Practice Lane DataSource

The data the practice rules run on, added to by each import and kept: a student returning later
finds it as they left it. The **Your DataSource Editor** button sits in the Run it card, beside **Run it** (with the source's own beside it in [a sandbox](#the-sandbox)). The lane never reads
the data source when the page opens: the button reads it as it is clicked (`GET {practice}/data`, the user's
own: `{data, student_email, updated_by, updated_at, created_at}`, or `{data: null}`) and
opens it in a modal, empty when none is saved. A store that can't be read is said in Run it, and no
modal opens:

![The CDC DataSource Editor. Under CDC's data, one row per value: its key on a line of its own, then its value, its type and a button to remove it, such as illness.state, Texas, Text; + Add a value sits above. Beside the rows, Practice Data Source shows the JSON built from them.](../images/data-source.png)

*The rows on the left are yours to change; the JSON on the right is what both engines read.*

**Your data** (in a sandbox's, **CDC's data**) is a flat list, one row per field: its key (`source.field`), whole on a line of its own, then its value and its type. The
author changes a value, adds their own with **+ Add a value** and takes any out with **×**; they never
type JSON. Beside the rows (under them when the page is narrow), the **Practice Data Source** shows the
data built from them, one record per source, as both engines read it. **Save** writes it
(`POST {practice}/data {data}`); while a row is wrong it waits, saying how many to fix. It saves to what it
opened on, the student's own or a sandbox, whatever the lane shows by then.

| Type | Typed as | Read as | Refused |
|---|---|---|---|
| Text | anything | the text as typed, digits too (`"420"`) | never |
| Number | digits | a number, read as the engine reads one ([numbers as text](../reference/operators.md#numbers-as-text)) | anything else: `four`, `12 kg`, `0x1A`, `Infinity` |
| Yes/No | yes or no | `true` or `false` | |
| Date | a day | `YYYY-MM-DD` | a day that isn't one (`2026-02-30`) |
| Empty | nothing | `null`, a field that holds nothing ([nothing](../concepts/evaluation-model.md#a-field-not-in-the-data-or-holding-nothing)) | |

Opened, each saved value's type is read from the value: a boolean is Yes/No, a number Number, `null`
Empty, a real day Date, other text Text; a record of fields goes a level deeper (`address.zip`). A list,
or a record with no fields (`{}`), is shown and kept as it is, never edited. A row is left out of the data,
with its error beside it, when its key isn't `source.field`, it is named twice, it would make a field both
a value and a record of fields (`order.total` and `order.total.tax`), or its value isn't its type; Save
waits until none is.

## Run it

**Run it**, shown once the practice store holds a rule, runs the Tap Rules picked under it on the saved data
source, in both engines at once, and shows the two results side by side. One run at a time: while a run is in flight the button is disabled, so a double click runs
once. What a pass can still hide, and what to write instead, is in [rule authoring ›
silent mistakes](rule-authoring.md#silent-mistakes).

```
Run it ─┬─ GET  {practice}/data  ─► the saved data source, read as Run it is clicked
        ├─ GET  {practice}/rules ─► the saved set, as the store serves it
        ├─ JavaScript: createLogicTapcraft({ rules: the set, document: null, logger: the Log, config: { debug } }).evaluate(type, area, data)
        └─ PHP: POST {practice}/evaluate { type, area, data_sources: data, log_levels } ─► EvaluationController
                                                    over the practice store ─► the result, its log, and the server's debug
        both results compared ─► "Both engines agree." ("…: nothing ran." when no rule was evaluated) or each place they differ
```

| | |
|---|---|
| What runs | The rules **saved** in the set picked: **Tap Rules** lists every set the practice store holds, by type and then area, and an import picks the set it went into. A rule not yet saved isn't in the store. **Only rules switched on run**, as in every evaluation: the line above the results counts the set's rules and how many are on, and with none on says to switch one on in the editor |
| On what | The saved data source, read from the store at each click, exactly as the **Practice Data Source** showed it when saved. Before one is saved it says so and sends nothing; a store that can't be read is said so, and nothing runs |
| Each card | Top to bottom: the verdict and, when a rule stopped the run, why, then **the result** itself, the whole of it, in a card coloured by its tone (green: passed; amber: passed with a warning, a failure that blocked nothing, or a rule that dropped out; red: stopped, or not run; plain: nothing ran), then the detail, then that engine's log, last |
| The verdict | **Passed**, **Passed, but not every rule was checked** when a rule dropped out, under the caution lamp, since a rule that can't run blocks nothing, **Stopped by rule 1.1**, not evaluated, or **Nothing ran** when no rule was evaluated: none switched on, or every one switched on dropped out; the engines answer such a run as a pass, since an empty set fails open, so the card never calls it one |
| Why it stopped | Under **Stopped by rule 1.1**: what that rule checked, in its own terms, and what it read in the data the run was given: *Sub-rule 1.1 checked request.note exists, and read request.note: not in the data.* Each path it reads is named with its value, its `{{ }}` references too; a value that holds nothing is **blank**, and one cut at 80 characters ends in … |
| The detail | The notice the person would see, what failed without blocking ("Failed without blocking: 2 warned, 1 only logged.", from `failed_without_blocking`), what dropped out of the set and why (`engine_error`), then what ran (each rule and sub-rule, passed, failed or off, with what it checked and what it read), the warnings, and the reactions it triggered |
| Agreement | Both results as JSON, less a `call`'s receipts (`handled`, the PHP port's alone), compared place by place, types included (`1.1` is not `"1.1"`). Each difference is named by its path with both values |
| Reactions | Listed, never run: the browser engine is given no page (`document: null`). A reaction acts on an adopter's own page (its element ids, its scripts against its DOM), so nothing on the Practice Lane's page is hidden or changed. The lane gives the server no handlers: a `call` is listed with its receipt, `501`, never run |
| Logs | At the bottom of each card: [the logs](#the-logs), the browser engine's under its result, the PHP engine's under the server's |
| Docs | The agreement, the verdict, the result and each list (Dropped out, Ran, Warnings, Reactions) link to the docs page that explains it |
| The server | `{practice}/evaluate` is the package's `EvaluationController` over the practice store, given no data source of its own: the data is the request's. A server that can't answer is said so, and the browser's result still shows |

### The logs

What each engine logged on the run, one line each: its level (led by its road sign, the DevLogger's, from the
theme's `--ltc-sign-*`), its message, and its objects as JSON in a read-only text box under it, a few lines tall,
to drag taller. **Copy** copies the lines a log shows as text, a line each, its objects as JSON after it. Neither prints to the
browser's console.

| | Log (the JavaScript card) | Server log (the PHP card) |
|---|---|---|
| What it is | What the browser engine logged ([DevLogger](dev-logger.md)); in your own app the same lines go to the browser's developer tools, at the levels your configuration's `logLevels` switches on ([DevLogger › levels](dev-logger.md#levels)) | What the PHP engine logged, exactly as your server's logger (PSR-3) got it: `{practice}/evaluate` answers it with the result |
| Its debug | The Logic Tapcraft configuration's `debug` (the lane's `config`) | The PHP configuration's `debug` ([PHP configuration › debug](../reference/php-config.md#debug)) |
| Debug off | No DEBUG line, and an error is its kind alone | No DEBUG line, and an error is its class alone |
| Debug on | Every line whole: what each rule read and decided | The same |

Debug is off unless you turn it on, because a line's detail can hold a host, a table or a secret: each card
says which it is, and how to turn it on. Each run records every level both engines log; **Log levels**, under
the Tap Rules, shows or hides a level's lines in **both** logs at once, as you tick it, with no run again: ERROR,
WARN and INFO at first, DEBUG too when the configuration's debug is on. A log's heading counts what it shows
(`Server log (1 of 2 lines)`). Neither engine logs at CRITICAL, so it has no box, and a CRITICAL line (one your
own code logged) always shows. The DevLogger's FOCUS level is not offered here: see
[DevLogger › levels](dev-logger.md#levels).

**Rule hits.** With rule hits on, both engines' runs of the practice store's rules are recorded in its own hits, never the
rules' (a sandbox's runs are not recorded): the PHP engine's when your PHP configuration's `hits.practice` is on, and the browser's when the lane's
`config` has `hits: true` too, sent to `{practice}/record_hits` through the shipped transport
([rule hits](rule-hits.md)). Recording never changes a result; a run the server won't record is a WARN line in the
JavaScript card's Log.

## Kept between visits

The Practice Lane keeps, in this browser (the `storage` option, `localStorage` by default, under
`logictapcraft.practice-lane`), whether the Run it card is folded and the tap it was left on: the next
visit opens on it while the store still holds it, else on the first set. What is read back is held to its
form; a store that can't be read or written keeps nothing, and the page works on. The rules and the data
source are the practice store's, never the browser's.

<!-- audience: adopter -->
## The practice store

| | |
|---|---|
| Store | The PHP config's `practice` key, shaped as `rules` ([PHP configuration](../reference/php-config.md#the-keys)): its own file or database, never the rules'. It holds any Tap Rules its authors import (copies, named `_COPY`) or make, and starts empty: nothing is seeded into it. It names no reserved sets: a copy of the demo's rules is the author's to change ([reserved sets](../reference/php-config.md#reserved-sets)). **Each user has rules of their own** (the user the access control answers): two students may each hold rule 1 of the same type and area, and neither sees, runs, changes or deletes the other's. Why: practising means breaking things, and nobody can do that freely while someone else's work moves under them. A practice store of your own implements `Repositories\StudentRulesInterface` |
| Data source | **One per user**, the acting user's own (`student_email`, the user the access control answers; at most one each), beside it: in MySQL the `logictapcraft_practice_data` table of the practice store's database ([rule schema](../reference/rule-schema.md#practice-data-source-logictapcraft_practice_data)); in files, `<rule file>.data.json` beside its rule file (`logictapcraft-practice.json` → `logictapcraft-practice.data.json`). Deleting a rule keeps it; [Reset All](#reset-all) deletes both. `created_at` is kept for clearing old ones out |
| Routes | At the JS config's `endpoints.practice`, every one the package's `Controllers/PracticeController`, over the practice store and its data source ([integrating a host](integrating-a-host.md#7-mount-the-rule-editor)): `{practice}/rules`, `/save`, `/history`, `/delete`, the editor's own (`EditorController`); `GET` and `POST {practice}/data` and `POST {practice}/import` ([importing](#importing)) and `POST {practice}/reset` ([Reset All](#reset-all)), `PracticeDataController`; `GET {practice}/sources` and `POST {practice}/source` ([a Tapcraft Source](#a-tapcraft-source)), `PracticeSourcesController`, over the `DataSourceService` given; `POST {practice}/sandbox`, `/sandbox_data`, `/sandbox_evaluate` and `/sandbox_transfer` ([the sandbox](#the-sandbox)), `PracticeSandboxController`, over the cache given; `POST {practice}/record_hits`, with rule hits on ([rule hits](#run-it)); each of which answers `403` with its reason, before anything is read or written, to a user no store can keep as a student (not UTF-8 text; one of more than 255 characters is refused first, `403 USER_TOO_LONG`, as every section refuses it); and `POST {practice}/evaluate`, `EvaluationController` over the practice store with a `DataSourceService` that registers no source ([HTTP API › POST /evaluate](../reference/http-api.md#post-evaluate)), for Run it: asked any way but `POST` it is `405`, not labelled JSON `415` |

<!-- /audience -->
<!-- audience: adopter -->
## Mounting it

It ships in the package as **starter code**, as the editor does: an example to lift and shift into your
own host, configured by its options, not production-ready public software. Every request it makes asks
your access control for the `practice` section first (`AccessControlInterface`, [access](../reference/php-config.md#access)); the
user it answers is who each save records.

```html
<link rel="stylesheet" href="/logictapcraft/editor/editor.css">
<div id="practice-lane"></div>
<script type="module">
  import config from '/assets/logictapcraft.config.js';   // endpoints.practice: this environment's
  import { PracticeLane } from '/logictapcraft/editor/practice-lane.js';
  new PracticeLane(document.getElementById('practice-lane'), { config }).mount();
</script>
```

| Option | |
|---|---|
| `config` | the Tapcraft configuration; its `endpoints.practice` is where the routes are |
| `heading` | the lane's title's level, `1` to `3` (default `2`); its Rule Editor's title is one below it. Give `1` where the lane is the page's main heading |
| `endpoint` | an address given in code, used in place of the config's |
| `fetchOptions` | added to every request, as the editor's are: pass your CSRF token in its headers, and the lane sends it with every request ([mounting](integrating-a-host.md#7-mount-the-rule-editor)) |
| `docs` | where the docs links go (each opens in a new tab, and says so: a ↗, and "opens in a new tab" for a screen reader): an address with a `{page}` slot, filled with the page's path (`guides/practice-lane`), its `#part` after the whole address. `'/docs/{page}'` for docs the host serves; by default the product repository's docs, as released (`https://github.com/HogansDesign/logictapcraft/blob/main/docs/{page}.md`); `false` for no links. Any other value is refused, naming it |
| `storage` | where [what is kept between visits](#kept-between-visits) is kept: `getItem` and `setItem`, as `localStorage` has them; `null` keeps nothing |
| `now` | a function answering the moment "today" is read from: an import's dates, and what Run it evaluates on; the browser's clock by default |
| `demo` | where **Quick Start** reads the demo's rules, its first choice: by default the package's own, `public/demo/solar-application/rules.json` beside the lane (`DEMO_RULES`), which opens on the demo's own data (`public/demo/data/`, put together by the module's `cases.js`); rules of your own there open on a guess for each value they read; `false` for no such choice. Any other value is refused, naming it |
| `demoLabel` | what that choice is called: `Acme Solar demo` by default |
| `sourceNames` | what the picker calls each Tapcraft Source, by the source's name: `{ illness: 'US Centers for Disease Control and Prevention (CDC)' }`. One you leave out goes by its provider, `CDC`. Why a name of its own: the picker has room for the whole name, which a newcomer needs; the buttons and messages keep the provider's short one, so end yours with it. Anything but text for a name is refused |
| `tabStorage` | where this tab keeps its sandbox key: the browser's `sessionStorage` by default |
| `refresh` | where your host refreshes a Tapcraft Source, its name in a `{name}` slot (`'/data-source/{name}/refresh'`, a `POST` of `{}` answered `200` once the source's provider has been asked again). Given, a source picked whose kept copy can't be read is refreshed by the pick itself, then opened (or imported); if your host can't refresh it, the lane says why and shows a **Refresh** button beside the picker, to ask again. Left out, no button: the message says to refresh it where your host does. An address with no `{name}`, or two, is refused |

The code is `public/editor/practice-lane.js`: `PracticeLane` (the page) and `setsOf()` (the sets Run it
offers); `public/editor/editor.js`'s `importDialog()` (the Import dialog, the Rule Editor's too); and
`public/editor/practice-data.js`: `DataEditor` (Your data and the Practice Data Source), `rowsFrom()` (a
saved data source as rows), `buildData()`, `readValue()` and `checkKey()` (values read, and the data built), `mix()` (a source's data and the student's, as one),
`stubData()` (the rows an import adds) and `openDataSource()` (the modal and its Save); and
`public/editor/practice-run.js`: `PracticeRun` (Run it, its `offer()` and `choose()` the set picker), `comparable()`, `differences()`, `summary()`,
`tone()` (a result's colour), `logLine()`, `serverLine()` and `logText()`; and `public/editor/dom.js`'s `docsAt()`, `docsLink()` and
`titled()` (the docs links, beside their headings).
The server side is the package's `Controllers/PracticeController`, which hands each route to
`EditorController`, `PracticeDataController`, `PracticeSourcesController`, `PracticeSandboxController` or `EvaluationController`, and the repositories
(`PracticeDataRepositoryInterface`; `PracticeDataRepository` on MySQL, `JsonFilePracticeDataRepository`
in a file).

A practice store of your own implements `StudentRulesInterface`, whose doc says what each method must keep.

<!-- /audience -->
