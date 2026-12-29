<!-- audience: adopter, author · depth: reference -->
<!-- summary: The result shape, `engine_error`, what fails open or closed and why, and what a caller must do -->
# Results and Failure Semantics

_Last updated: 2026-12-28 23:51:40 CST_

---

## Result shape

```javascript
{
  success: true,              // the verdict: false only when a rule RESTRICTed
  engine_error: undefined,    // { message, dropped } when ANY rule (or the whole set) could not be evaluated
  conclusion_by: null,        // the sequence that restricted (5, or a sub-rule's own, 5.1) | "engine" | null
  conclusion_notice: "These Tap Rules Passed.",  // null when nothing ran
  evaluations: [              // one per active rule that survived evaluation, in sequence order
    { id, type, area, sequence, passed, on_fail, on_pass, target, operator,
      criteria, pass, fail, warn, sub_rule: [...], reaction }   // as stored; what the target read is
                                                                // in the DEBUG log, never repeated here
  ],                          // sub_rule: [] unless the parent passed; then one entry per sub-rule
                              // that did not drop, in its sequence order: the sub-rule as stored (its
                              // sequence its name, 5.1), plus passed and inactive. Its keys come in
                              // one order whatever order the store kept them in (a MySQL JSON column
                              // sorts them): active, sequence, depends, operator_name, criteria,
                              // on_fail, on_pass, pass, fail, warn, reaction, then any other (a
                              // whole-number key, "7", first); a
                              // reaction's: action, scope, on_condition, ids. An
                              // inactive one is never evaluated: passed true by default, inactive true,
                              // and it triggers no reaction and no warning
  warnings: [                 // aggregated WARN messages
    { level: "parent" | "sub_rule", when: "on_fail" | "on_pass",
      rule_id, sequence, type, area, message }   // sequence: the rule's (5) or the sub-rule's (5.1);
                                                  // a sub-rule's also carries its depends
  ],
  failed_without_blocking: {  // what failed and blocked nothing, counted by what the failure did
    warned: 0, logged: 0      // always present; both 0 when nothing did
  },
  reactions: [                // the reactions the outcomes triggered, in order; [] when none
    { action, scope, on_condition, ids, …, sequence,                // the rule's (5) or the sub-rule's (5.1)
      handled }               // PHP, a call only: one receipt per name, { name, status, ok, message }
  ]
}
```

## `failed_without_blocking`

`conclusion_notice` is written for the person at the step, and a pass reads `These Tap Rules Passed.` even
when `WARN` or `LOG` rules failed along the way. `failed_without_blocking` says how many did, so the
people who own the rules can tell a clean pass from a pass over failures:

| Counted | Not counted |
|---|---|
| A rule that failed, under `warned` (`on_fail: WARN`) or `logged` (`on_fail: LOG`) | A `RESTRICT` that failed: it blocks, and `conclusion_by` names the first |
| A sub-rule that ran and failed, the same way | A sub-rule that never ran (its parent failed) or is switched off |
| | A rule or sub-rule that dropped out: it is in `engine_error` |

Show it to authors and administrators (a log, a review screen), not to the person at the step: a `LOG`
rule records quietly by design. The verdict never reads it.

## `engine_error`

Absent when everything evaluated. Otherwise an object: one line to show or log, and one entry per rule
or sub-rule that dropped out of the set, so a host can act on each and a log stays one line per rule.

```javascript
engine_error: {
  message: "2 rules and 1 sub-rule dropped out of the evaluation",   // or, for the whole run, why it never ran
  dropped: [                                                         // [] when the whole run never ran
    { rule: { id: 12, sequence: 3 },                                 // a sub-rule: its own sequence, 3.1
      reason: "source_unavailable",
      message: "data source \"lender\" is unavailable (no_record; loaded with {\"foreign_key\":\"northshore\"}); it reads \"lender.max_amount\"",
      context: { source: "lender", source_reason: "no_record", detail: null,
                 criteria: { foreign_key: "northshore" }, reads: ["lender.max_amount"] } },
    …
  ]
}
```

| `reason` | Dropped because | `context` |
|---|---|---|
| `row_refused` | `Rule` refused the stored row (a message missing included); `rule.id` and `rule.sequence` are `null` when not a whole number | `column`: the column the refusal names, or `null` |
| `source_unavailable` | It reads a source that can't be had: no record, down, refused, or not JSON | `source`, `source_reason` (`not_authorized`, `no_record`, `fetch_failed`, `invalid_data_format`, `invalid_criteria`, `not_found`; in the browser, a backend's own `error_code` too), `detail` (in the browser, a backend's text only when its reason is one of `DataSourceException`'s, else only with debug on), `criteria` it was loaded with (in both engines, an object's keys that are whole numbers come first, in order, as JavaScript keeps them), the paths it `reads` |
| `field_missing` | Its target, or a sub-rule's `depends`, names a field that is not in the data (not for `exists`, for which that is the answer) | `fields`: the ones not there |
| `field_blank` | Its target, or a sub-rule's `depends`, names a field that holds nothing: `null`, `""`, blank text, `[]` or a list of only those ([operators](operators.md#a-field-not-in-the-data-or-holding-nothing); not for `exists` or `is_empty`) | `fields`: the ones that hold nothing |
| `field_not_a_value` | Its target, or a sub-rule's `depends`, names a field that holds an object, or a list with one in it ([operators](operators.md#a-field-not-in-the-data-or-holding-nothing); not for `exists` or `is_empty`) | `fields`: the ones that hold an object |
| `field_not_a_pattern` | A `regex` pattern read from a `{{ }}` reference is outside the regex syntax both ports share, or the shared guard refuses it ([operators](operators.md#regex-patterns)) | `fields`: the reference's path |
| `range_reversed` | A `between`, `outside` or `date_tolerance` range read from `{{ }}` references puts its lower limit above its upper: never swapped ([operators](operators.md#ranges)) | `fields`: the references the range reads |
| `field_not_a_boolean` | An `is_true` or `is_false` target, or a sub-rule's `depends`, names a field that is not a boolean: anything but `true`, `false`, `1`, `0`, `"true"`, `"false"`, `"1"`, `"0"` ([operators](operators.md#booleans)) | `fields`: the ones that are not booleans |
| `field_several_values` | Its target, a sub-rule's `depends`, or a `{{ }}` reference read as one value, holds a list of more than one ([operators](operators.md#a-field-not-in-the-data-or-holding-nothing); not for `exists` or `is_empty`) | `fields`: the fields, or the reference's path |
| `field_not_a_value` (a reference) | A `{{ }}` reference in the criteria resolved to an object, or a list with one in it ([operators](operators.md#a-reference-that-resolves-to-nothing)) | `fields`: the reference's path |
| `field_not_a_number` | A `num_*`, `between` or `outside` target, or a sub-rule's `depends`, names a field that holds something that is not a number, or a `{{ }}` bound resolved to one ([operators](operators.md#numbers)) | `fields`: the fields, or the bound's path |
| `field_number_out_of_range` | A `str_*`, `in_set`, `not_in_set` or `regex` target, `depends` or `{{ }}` reference holds a number outside `0.000001` to `9007199254740991` either side of 0, which is never written as text ([operators](operators.md#numbers-as-text)) | `fields`: the fields, or the reference's path |
| `field_not_a_date` | A date operator's target, or a sub-rule's `depends`, names a field that holds something that is not a date ([operators](operators.md#dates)) | `fields`: the ones that are not dates |
| `field_not_a_set` | A `{{ }}` reference in an `in_set` or `not_in_set` criteria holds a single value, not a list ([operators](operators.md#sets)) | `fields`: the reference's path |
| `field_missing` (a set's reference) | A `{{ }}` reference in an `in_set` or `not_in_set` criteria is not in the data ([operators](operators.md#sets)) | `fields`: the reference's path |
| `blank_reference` | A `{{ }}` reference resolved to nothing, an empty list in a set included ([operators](operators.md#a-reference-that-resolves-to-nothing)) | `path` |
| `unsupported_operator` | The operator is not in the engine | `operator` |
| `target_not_array` | The JS engine's alone: its target is not a list | `target` |
| `evaluation_failed` | Anything else it threw, a `regex` match the engine could not finish among them ([operators](operators.md#regex-patterns)) | — |

An entry's `message` is the engine's own words; `context` is `{}` when there is nothing more to say.
The two ports build the same entries, `target_not_array` apart.

**Your own words for a dropped rule.** The engine names a field by its data path (`"lender.max_amount" is
blank`), the same in every host. To show your users your own words, key them on `reason` and the path in
`context`, never on the message's text:

```javascript
const labels = { 'lender.max_amount': "the most a loan may be", 'request.start': 'the start date' };
const say = (entry) => {
    const path = entry.context.path ?? entry.context.fields?.[0];
    const label = labels[path];
    if (!label) return entry.message;                       // no words of yours: the engine's own
    if (entry.reason === 'blank_reference' || entry.reason === 'field_blank') return `Set ${label}, then try again.`;
    if (entry.reason === 'field_missing') return `${label} was not sent.`;
    return entry.message;
};
engine_error.dropped.map(say);
```

In PHP the entries are arrays with the same keys (`$entry['reason']`, `$entry['context']['path']`), its
`context` an empty `stdClass` when there is nothing more to say (`{}` in JSON), so read it with `(array)`.

**A foreign error's own text, only with debug on.** When a rule, a sub-rule or the whole set fails on
something Logic Tapcraft threw (a rule refused, a field missing, a match that could not finish), the
message is that error's. When it fails on anything else (a database's, a host's, the language's own,
a network's, a transport's that could not fetch the Tap Rules), the message is a fixed fallback (`the rule could not be read`, `the rule could not be
evaluated`, `the sub_rule could not be evaluated`, `the Tap Rules could not be evaluated`), and the error's own
text goes in it only with the config's `debug` on, in either port. Tap Rules that could not be loaded
is named in both: `Tap Rules <type> · <area> could not be loaded`; PHP adds `; the cause is in the server
log.`, where it logs the error whole, which the browser never does. A [rule file](js-engine.md#rules-from-a-file) that is JSON but not a
rule file is Logic Tapcraft's own refusal, so both say what is wrong with it: `A rule file is a JSON object whose
"rules" is a list of rules.`

## Fail open

> **A broken check does not stop the work.** When the engine cannot evaluate, the caller is not
> blocked. The user proceeds without protection.
>
> **The defect to prevent is silence, not permission.** An unchecked transition must never look the
> same as a checked one.

- **A rule that cannot be evaluated drops out of the set, and nothing else goes with it.** The rules
  around it still restrict, still warn, and still trigger their reactions; the dropped rule triggers none.
- **Only Tap Rules that can't be fetched are all-or-nothing:** there is nothing to salvage. A stored
  row is read through `Rule` as the engine reaches it, so one row it refuses drops out alone. (The rules kept in one
  JSON file, `JsonFileRuleRepository`, are read whole as the file is opened: a row broken by hand there stops them all.) A data
  source is a dependency of the rules that read it, never of the run: one that can't be had (no
  record, down, not JSON) takes out only those rules, a `RESTRICT` among them, and every other rule
  still applies.
- **`evaluate()` (JS) never rejects and never resolves `null`; `runEvaluation()` (PHP) never throws.**
  Every path that cannot answer returns the `engine_error` shape: a set that fails to load (the whole
  set), or a rule or sub-rule that drops out, for one of the reasons in [the table above](#engine_error).

### What fails open, what fails closed, and why

**The engine fails open. Who may change the rules fails closed.** An evaluation stands in the way of people's work, so a
broken check must not stop them all. A save, or a way into the editor, stands in the way of nothing that can't wait, so
in doubt the answer is no.

| When | It | Why |
|---|---|---|
| A rule can't be judged: its field is missing or blank, its source is down, its row is refused | **Fails open:** it drops out, named in `engine_error`, and blocks nothing | One broken rule, or a third party that is down, must not stop everyone |
| The Tap Rules can't be loaded | **Fails open:** `success: true`, `engine_error` set | The same: the work goes on, and the result says it was not checked |
| No rule is switched on | **Passes,** with no `engine_error` and an empty `evaluations` | Nothing was asked, so nothing failed ([an empty area](#an-empty-area-is-policy-not-oversight)) |
| A rule that dropped out has reactions | **Fails closed:** none fires | No `script` or `call` runs on an outcome nobody reached |
| An `exists` rule reads a field that isn't there or is blank | **Blocks,** when it is a `RESTRICT` | Whether it is there is its question, so it has its answer. When the whole source is down it has none, and drops out |
| A malformed rule is saved | **Fails closed:** refused, with the reason | Better no rule than one that can't run |
| Your access control says no, names no one or throws | **Fails closed:** the section is refused | Who may write rules is never guessed |

**To make a tap fail closed, close it in your own code.** No rule can: a rule that can't run can't stop anything. Where
unchecked must mean no (a payment, a permission), go on only when all three hold:

```php
$mayGoOn = $result['success']                   // no rule stopped it
    && !isset($result['engine_error'])          // every rule could be checked
    && $result['evaluations'] !== [];           // and there was at least one
```

```javascript
const mayGoOn = result.success && !result.engine_error && result.evaluations.length > 0;
```

Do it on the server: a browser's answer is the user's to change. And say *not checked*, never *refused*, when it was the
second or the third that failed: no rule told the person no. The price is yours to weigh: a tap closed this
way stops everyone while a source it reads is down.

It closes on what could not be checked, never on a mistake in a rule: a rule written `LOG`, one left switched off beside others,
or a reference without its braces still goes through ([silent mistakes](../guides/rule-authoring.md#silent-mistakes)).

## Outcomes

| Outcome | `success` | `engine_error` | `conclusion_notice` | Caller must |
|---|---|---|---|---|
| A rule restricted | `false` | — | the rule's `fail` | **Block** |
| All rules passed | `true` | — | `"These Tap Rules Passed."` | Proceed silently |
| The area has no active rules | `true` | — | `null` | Proceed silently |
| Some rules skipped, the rest passed | `true` | **set** | | Proceed **and report** |
| Some rules skipped, another restricted | `false` | **set** | | **Block and report** |
| The Tap Rules could not be loaded | `true` | set | `null` | Proceed and report |

### An empty area is policy, not oversight

An area nobody has configured must not gate the workflow. An empty set therefore carries no
`engine_error`, raises no toast and writes no note: it is a steady state of the configuration, not an
event on the record in front of the user. The engine says so **in its log, at ERROR, on every
evaluation**, in both ports (`LogicTapcraft Tap Rules are EMPTY: nothing was enforced. The area has no
rules, or all are inactive.`), because otherwise nothing distinguishes it from a checklist that ran
and found nothing. Use the health checks in [diagnostics](../guides/diagnostics.md) to find areas
whose rules have all been switched off.

<!-- audience: adopter -->
## Caller obligations

1. **Test the verdict first, then report `engine_error` separately.** Never return early on
   `engine_error`, because a real `RESTRICT` can arrive with it.
2. **Testing only `success` is also wrong.** It proceeds silently past skipped rules, which is
   exactly the silent failure this contract exists to prevent.
3. **An ACTION call site reads only `engine_error`.** It has no verdict to act on, because reactions
   fire inside the engine.
4. **Never present `engine_error` as a restriction.** No rule told the user no: a check
   could not be made.

### Report to three audiences

| Signal | Audience | Why |
|---|---|---|
| Console `error` (DevLogger) | developer | `engine_error.message`, with `dropped` as its context: one line, the detail beside it |
| A note on the record | the audit trail | Permanent. An unchecked transition stays auditable: `message`, and one line per entry of `dropped` |
| A non-blocking toast | the user | So they can ask an admin to repair the rules: `message` is enough |

### Partial vs total: say it differently

At rule granularity, `engine_error` usually means the surviving rules **did** enforce. A note that
says "no checklist was applied" would understate what happened, in the permanent record. To tell the
two apart, test whether the **surviving `evaluations` list is empty**. It is the only signal all the
nothing-ran paths share:

| Path | `conclusion_by` | `engine_error` | surviving `evaluations` |
|---|---|---|---|
| The set never loaded | `"engine"` | set | 0 |
| The set loaded, then every rule was skipped | `null` | set | 0 |
| The area has no active rules | `null` | absent | 0 |
| **Partial**: one rule skipped, others enforced | `null` / a sequence (`5` or `5.1`) | set | ≥ 1 |

Neither `conclusion_by` alone nor `engine_error` alone gives the right answer.

### Messages that end up in the record

Exception text is copied verbatim into permanent notes. `engine_error` is an object: write its
`message`, and one line per entry of `dropped` (its `rule.sequence` and `message`), never the object
itself, which reads as `"[object Object]"`. `dropped` is in sequence order, as the set runs. A sub-rule
is named by its own sequence (`5.1`: sub-rule 1 of rule 5, as Rule Manager shows it), so the number in
the record is the one the person reading it will find. A whole sequence is a rule; one with a decimal
part is a sub-rule.

<!-- /audience -->
