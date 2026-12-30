<!-- audience: adopter, author · depth: start -->
<!-- summary: Does it belong in a rule, stating it, the syntax and its mistakes, silent ones too, severity, a test run -->
# Rule Authoring

_Last updated: 2026-12-29 22:28:28 CST_

This guide covers how to decide whether something belongs in a rule, how to state it as a
rule in the rule's own syntax, and how to run it against data. Delivering the rule is covered in [delivering rules](delivering-rules.md). The engine's
vocabulary is in [operators](../reference/operators.md) and [data sources](../reference/data-sources.md).

---

## 1. Does it belong in a rule?

**A rule may** compare the host's own data, or what its data sources bring, against values the host defines, at a
wired area. It may:
- block or warn on a status move (`STATUS`);
- make fields read-only, hide or remove them, or run a script (`ACTION`).

**A rule must not:**

| Limit | Why |
|---|---|
| Change data beyond the workflow step it exists for | A rule checks, warns, blocks and annotates. A reaction may change data only when that change *is* the rule's purpose, and the description says so |
| Name a customer, a lender or an office by its database id | Ids differ in every environment: compare a code that is the same in all of them, `["{{ lender.code }}"]` or `["FWB"]` |
| Be the last home of one customer's special case | It is a good first one: out in the open, with who asked and why in its description, where an `if` in the code is found by accident. When the same request keeps coming, make it configuration and retire the rules |
| Need a check no existing operator expresses | That is evidence the check is not a rule. A new operator is a separate, vetted engine change |
| Parse a compound value, or compare against provider-formatted values | That is business logic, and it belongs in the host |
| Target an area no caller evaluates | The rule would never run |

The furthest a rule should go is a business-owned control that gates a button, offers an
acknowledged bypass, and writes an audit note.

**A disabled rule is never a defect to engineer around.** Nothing breaks while a rule is off.

## 2. Find the owner

Look for a rule with the same type and area, and the same target field or the same intent.

| Situation | Do |
|---|---|
| The same precondition already exists (for example "leased systems at Approved") | **Add a sub-rule** to it |
| The same target, but a different threshold or message | **Change** that rule |
| A new precondition, or a new unconditional requirement | **New rule** |

## 3. State it as what must be true

A rule says one thing that must be true. Requests usually arrive the other way around, as "block when…", so turn each
one over: say what a good request looks like.

| The business asks | State it as | Shape |
|---|---|---|
| Block when this **or** that: *"over $100,000, or no lender picked"* | Two things, each true on its own: *the loan is $100,000 or less*; *a lender is picked* | Two rules, or two sub-rules under one gate |
| Block when this **and** that: *"a leased system with no lease agreement"* | One thing, true in some cases: *when the system is leased, a lease agreement is attached* | A `LOG` gate on the first (*is it leased?*), with a sub-rule requiring the opposite of the second (*an agreement is attached*) |
| Require this **or** that: *"a paystub or a manager's approval"* | One thing, needed only without the other: *if there is no paystub, there must be a manager's approval* | A `LOG` gate on the first being missing, with a sub-rule requiring the second ([how](../concepts/evaluation-model.md#what-a-rule-can-and-cannot-express)). On one field, `in_set` lists the values allowed |
| Only when this **and** that: *"a leased system, still in Draft"* | — | Ask the host for a **composite key** (see [evaluation model](../concepts/evaluation-model.md#what-a-rule-can-and-cannot-express)) |

If you know De Morgan's laws, this is them at work.

If the request needs a shape the rules can't express, go back to step 1. The usual fix is
**upstream**: store the value as a plain enum that an existing operator can compare, and don't teach
the engine to take it apart.

## 4. Write it in the rule's syntax

A rule has a small syntax of its own, with only a few conventions. The Rule Editor checks every
one of them on save and shows what is wrong beside the field.

### The fields you fill

| Field | Holds | Example |
|---|---|---|
| Type, area | Where the rule runs: the grouping the host evaluates | `STATUS`, `APPROVED` |
| Sequence | Its place in the area: a whole number no other rule there uses | `4` |
| Target | The data checked: a list of data paths | `["request.amount"]` |
| Operator | The check, from the [catalog](../reference/operators.md#catalog) | `num_<=` |
| Criteria | What the data is compared with, in the operator's notation | `["{{ lender.max_amount }}"]` |
| On fail, on pass | What happens: `RESTRICT`, `WARN` or `LOG`; `CONTINUE` or `WARN` | `RESTRICT`, `CONTINUE` |
| Fail, warn, pass | What the user sees. `fail` and `pass` always; `warn` whenever a `WARN` can happen | `"More than the lender allows."` |
| Sub-rules | Checks that run only when this rule passes, each with its own outcome | see [§3](#3-state-it-as-what-must-be-true) |

### The syntax rules

1. **A data path is `source.field`.** It names a data source, then walks into it as into a JSON
   object, one dot per step: `application.install_year`, `items.0` for a list's first item, `items.1`
   for its second (never `items.01`: that names no item, and the rule drops out as not in the data).
   Letters, digits, `_` and `-`; at least one dot.
2. **Target and depends are always data.** A list of paths, never braces: `["request.amount"]`.
3. **Criteria is always JSON.** Double quotes, brackets, no trailing comma: `[180]`, `["LEASED"]`.
4. **A number is a JSON number.** `[180]` or `[19.99]`, never `["180"]`: PHP and JavaScript treat numbers and text
   differently, so you say which you mean, and both give the same answer.
5. **Text is exactly what you type,** in double quotes, dots and all: `["LEASED"]`, `["a@b.com"]`,
   `["v1.2"]`. Never empty, no space at either end: `[""]` is refused, since a field that holds nothing
   drops its rule before any comparison.
6. **Data in criteria is `{{ source.field }}`,** written as the whole entry: `["{{ lender.max_amount }}"]`.
   Anything without the braces is text.
7. **A pattern is one entry, matched against the whole value,** in the [shared regex syntax](../reference/operators.md#regex-patterns):
   `["[A-Z]{3}"]`, or read from the data, `["{{ lender.code_pattern }}"]`, held to the same syntax when the
   rule runs.
8. **A set compares as text:** `["LEASED", 3, "{{ lender.allowed }}"]` matches `"3"` and `3` alike.
9. **A field the rule reads must be in the data and hold something.** If it isn't there, or holds
   nothing (`null`, `""`, blank text, `[]`), the engine can't check the rule: it drops out, named in
   `engine_error`, and doesn't block. Only `exists` answers both, by failing; `is_empty` passes on a field
   that is there and holds nothing, and drops out on one that isn't there. Add an `exists` rule when a
   missing value should block with its own message ([details](../reference/operators.md#a-field-not-in-the-data-or-holding-nothing)).

### What to write in criteria

| Operator | Write | For example |
|---|---|---|
| `exists`, `is_empty`, `is_true`, `is_false` | nothing: leave criteria empty | |
| `num_>` `num_>=` `num_<` `num_<=` `num_=` `num_!=` | one number or data reference | `[180]`, `["{{ lender.max_amount }}"]` |
| `str_=`, `str_!=` | one text or data reference | `["LEASED"]`, `["{{ lender.code }}"]` |
| `regex` | one pattern, or one data reference | `["\\d{5}"]`, `["{{ lender.code_pattern }}"]` |
| `in_set`, `not_in_set` | a list of one entry or more: text, numbers, `true`/`false` and references to lists. Never `[]`, `null` or `""`: to ask about a field left empty, use `is_empty` | `["LEASED", "FINANCED"]`, `["{{ lender.allowed }}"]` |
| `between`, `outside` | `[lower, upper]`, the lower limit first, each a number or data reference | `[1, 5]`, `[1, "{{ lender.max }}"]` |
| `date_tolerance` | `[min]` or `[lower, upper]` days, the lower limit first, each a number or data reference | `[10]`, `[0, "{{ order.ship_days }}"]` |
| `days_from_today_>=`, `days_from_today_<=`, `day_of_month_<=` | one number or data reference | `[10]`, `["{{ lender.notice_days }}"]` |

**"Today" is the UTC date.** In the Americas it turns to tomorrow before the day is over (6 or 7 pm in Chicago), so a rule that counts from today is a day ahead from
then until midnight ([dates](../reference/operators.md#dates)).

A numeric sub-rule with **two** depends compares them with each other and takes no criteria.

### Ranges: order is important

`between`, `outside` and `date_tolerance` take a range as a list, `[lower, upper]`, the lower limit first, each limit
a number or a reference: `[1, 5]`, `[0, "{{ order.ship_days }}"]`. It is never swapped for you, since Tapcraft doesn't guess what a rule meant: written the other way round it
is refused when you save, and read the other way round from the data it drops the rule, naming the
references ([ranges](../reference/operators.md#ranges)).

> **Caution: both limits are in the range.** `between` is inclusive: on `[1, 5]`, `1` and `5` pass.
> `outside`, its exact opposite, is strict: on `[1, 5]`, `1` and `5` fail, and only a value below `1` or
> above `5` passes. Write the limits you mean: to leave `5` out of `between`, write the range so that it ends
> below `5`, or use `num_<`. Rules in one set whose ranges overlap are yours to reconcile.

### Yes and no

`is_true` and `is_false` read only `true`, `false`, `1`, `0` and their text forms
([booleans](../reference/operators.md#booleans)). For a field that holds words such as `"Yes"` or `"Y"`,
use `in_set` with every spelling the data sends: `["Yes", "Y", "True"]`.

### `exists` or `is_empty`?

A check has **three** answers, not two: yes (it passes), no (it fails) and **unknown** (the rule drops
out, and `engine_error` says why). The two operators differ in the unknown, and in which answer passes:

| The field | `exists` | `is_empty` |
|---|---|---|
| Holds something | yes | no |
| Is in the data and holds nothing | no | yes |
| Is not in the data | no | **unknown** |

- **`exists`: "is it filled in?"** Not there counts as no. Use it for a required field, or as the gate for
  "when this is filled in, then …".
- **`is_empty`: "was it left empty?"** Not there is unknown, so a mistyped path never reads as empty. Use
  it for a field that must be left empty, or as the gate for "when this is empty, then …".

### Common mistakes

| Written | Refused with | Write instead |
|---|---|---|
| target `request.amount` | `a non-empty array of data paths` | `["request.amount"]` |
| target `["amount"]` | `each path is source.field: letters, digits, _ and -` | `["request.amount"]` |
| target `["{{ request.amount }}"]` | the same: target is already data | `["request.amount"]` |
| `["180"]` for a number | `a number is written as a number: [180], not ["180"]` | `[180]` |
| `["lender.max_amount"]` for a number | `a data reference is written "{{ lender.max_amount }}", not "lender.max_amount"` | `["{{ lender.max_amount }}"]` |
| `[LEASED]`, `['LEASED']`, `[“LEASED”]` | `not valid JSON` | `["LEASED"]` |
| `[" LEASED"]`, `[" "]` | `text has no surrounding space` | `["LEASED"]` |
| `[""]` | `the empty text "": an empty value drops its rule, so it is never compared` | For "must be empty", use `is_empty`, with no criteria |
| `["v{{ d.major }}.0"]` | `a data reference is written alone in its entry` | Not expressible: compare the field itself |
| `["{{ max }}"]` | `a data reference names a path, {{ source.field }}` | `["{{ lender.max }}"]` |
| `[1]` on `exists` | `exists takes no criteria` | leave it empty |
| `"[A-Z]{3}"` on `regex` | `one pattern or data reference: ["^[A-Z]{3}$"] or ["{{ lender.code_pattern }}"]` | `["[A-Z]{3}"]` |
| `["\\p{L}+"]` on `regex` | `outside the regex syntax both ports share: the escape \p` | `["[A-Za-z]+"]` |
| `["lender.days"]` on `days_from_today_<=` | `a data reference is written "{{ lender.days }}", not "lender.days"` | `["{{ lender.days }}"]` |

### Silent mistakes

The mistakes above are refused, so you can't miss them. These save and run without complaint: the
screen says all is well while the rule does nothing, or less than you meant. An engine that can't run a
rule lets the work through rather than stop it ([fail open](../reference/results-and-failure-semantics.md#fail-open)),
so a check you need must be one that can run.

| Written | What you see | What happened | Write instead |
|---|---|---|---|
| A mistyped or new type or area (`STATUS · APROVED`) | The rule saves and is listed | Your app asks for `STATUS · APPROVED`, so this rule never runs, and nothing logs it | The exact type and area your app asks for. The editor cautions when no other rule shares them |
| A rule left switched off | The rule is listed | It never runs, nor do its sub-rules | Switch it on once its cases pass |
| Every rule of an area switched off | Every request goes through | Nothing was checked; the engine logs one ERROR line per evaluation ([an empty area](../reference/results-and-failure-semantics.md#an-empty-area-is-policy-not-oversight)) | Leave one rule on, or find such areas with [diagnostics](diagnostics.md#an-area-whose-last-active-rule-was-switched-off) |
| A `RESTRICT` that reads data that can be missing or blank | The set passes | The rule dropped out, named in `engine_error`; a `RESTRICT` that dropped out blocks nothing | Where missing data must stop the work, add an `exists` `RESTRICT` on that field, earlier in the sequence. When the whole source is down that rule drops out too: only your app, reading `engine_error`, can stop the work then |
| A list of what is allowed that comes back empty, `[]` | Nobody is allowed, so the work stops | The rule dropped out: an empty list gives it nothing to compare, and a `RESTRICT` that dropped out blocks nothing | An `exists` `RESTRICT` on the list itself, earlier in the sequence ([sets](../reference/operators.md#sets)) |
| `LOG` on a check that must stop the work | `These Tap Rules Passed.` | The rule failed and only recorded it, as `LOG` means; `failed_without_blocking` counts it | `RESTRICT` |
| `["lender.allowed_types"]` on `in_set` or `str_=` | The rule runs | It compared the letters `lender.allowed_types`, never the data. (On a number operator the same entry is refused, above) | `["{{ lender.allowed_types }}"]`. The editor cautions as you type |

The [Practice Lane](practice-lane.md#run-it) shows three of these as you practise: **Nothing ran** when no
rule is switched on, **Passed, but not every rule was checked** when a rule dropped out, and what failed
without blocking.

## 5. Severity, messages, sequence

- **Use `RESTRICT` only where work must stop.** Prefer `WARN`, which lets the user ignore it and
  proceed.
- **Ship a new check as `WARN` first**, and make it `RESTRICT` once it behaves as intended on real work.
- **Write `fail` and `pass` for the person who reads them,** in their words, not the data's. A screen reader
  reads them aloud as written: plain words, no symbols standing in for meaning ([accessibility](accessibility.md)).
- **Say in the description why the rule exists:** what it protects and who asked for it. The next person
  to change it needs that, and the more sub-rules it has the more they need it: a few minutes spent here can save
  them hours of digging.
- **Every `WARN` carries `warn` text.** Check this at every level and at every sub-rule. A
  `warn` of `"null"` or whitespace counts as blank.
- **A message tells the user what to fix and where.** Add a tab or section anchor:
  `"Name the colleague covering for you. |#cover"`.
- **A gate's `fail` text says that the rule was skipped:** `"LOG: not a leased system;
  checklist skipped"`.
- **Order by priority: the most critical first.** Every active rule in an area runs, top to bottom by
  `sequence`, and a passing rule's sub-rules run under it by theirs. Order changes no verdict, but it
  decides what is seen first: the first `RESTRICT` that fails is the message the user sees, reactions
  run in this order, and a reader of the list, the result or the console meets the rules in it.
  Logic Tapcraft cannot tell what is critical; the order is the author's. The same holds under a gate:
  the most important sub-rules at the top.

  | Sequence | Rule | Why here |
  |---|---|---|
  | 1 | The start date is there (`RESTRICT`) | Nothing else matters without it |
  | 2 | A co-borrower is named (`LOG` gate) | Its sub-rules check the co-borrower |
  | 2.1 | The co-borrower has agreed (`RESTRICT`) | The gate's most critical check |
  | 2.2 | The agreement is confirmed (`WARN`) | Worth a warning, not a stop |
  | 3 | The amount is within the lender's review limit (`WARN`) | Least critical |

  `2.1` is sub-rule 1 of rule 2: a sub-rule's sequence is its place, stored as it is shown, its whole
  part its rule's (2.1, 2.2, … up to 2.9; past nine they take two places, 2.01 … 2.10, and past 99
  three; a rule has at most 999, as a tap has at most 999 rules). A sequence is unique in its area (a sub-rule's under its rule); in
  Rule Manager, typing one already used moves that rule, and those after it, one place later.
- **Pair a date operator with an `exists` rule.** A date operator can't check a missing or blank date:
  its rule drops out (rule 9) and blocks nothing, so a companion `exists` rule blocks it with its own message.

## 6. Run it against data, and read the console

The editor proves a rule is well formed; only a run proves it does what you meant. Run the area
against data you write, in the browser console, and read what the engine logged. It needs a page whose developer has made the engine
reachable there, as `window.logicTapcraft` ([how](testing-rules.md#1-console-live-rules-mock-data)):

```javascript
await logicTapcraft.testEvaluation('STATUS', 'APPROVED', { request: { amount: 12 }, lender: { max_amount: 15 } });
```

- **ERROR** lines say which rules dropped out because the engine couldn't check them (a field not in
  the data, a blank setting, a source that can't be had, a row the engine refuses); **INFO** gives each run's verdict; **DEBUG** shows every
  rule's value, operator and result.
- Try the cases that matter: a pass, a fail, a field left out, a `null` and a `""`.
- `testEvaluation()` runs the area's **active** rules. To run a rule before it goes live, pass it:
  `testEvaluation(type, area, datasets, { rules: [draft] })` runs those rules instead. An inactive
  rule never runs, there too: pass a copy with `active: 1` ([testing rules](testing-rules.md#1-console-live-rules-mock-data)).

Levels, the run's lines and what each means are in [DevLogger](dev-logger.md); test data and
scenarios are in [testing rules](testing-rules.md). Switch a rule on only after its cases pass, and
only in environments that already have every operator, data source and hook it needs.

## Rules to start from

Each of the [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources#the-sources) (weather alerts, drug shortages, car
recalls and their fellows) ships with a complete set of rules for its data. Take a copy and make it yours.
