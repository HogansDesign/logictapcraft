<!-- audience: adopter, author · depth: guide -->
<!-- summary: Tap Rules, parent and sub-rules and reactions, gates, missing and empty fields, what a rule can express -->
# Evaluation Model

_Last updated: 2026-12-24 13:03:49 CST_

This page explains how a tap's rules reach a verdict. Both engine ports implement this model. Where a
port differs, the difference is listed in [two engines › where the engines differ](two-engines.md#where-the-engines-differ).

---

## Tap Rules

A **tap** is the place in your code that asks: where it calls `evaluate(type, area)`. Its **Tap Rules** are the
rules written for that type and area. Two places that ask for the same pair share them, and rules written for a
pair nobody asks for wait, unused.

An evaluation is one run of one tap's rules. The engine loads every **active** rule whose type
matches and whose area matches exactly; there is no global area. The engine then evaluates the
rules in **sequence** order. An inactive rule never reaches an evaluation: a rule store's Tap Rules
leave it out, and the engine skips one handed to it anyway, before reading the rest of its row, so it
is never in the result, its reactions or `engine_error`.

**Type and area are free text** the host chooses: groupings, never a fixed list. For example:

| Type | A use |
|---|---|
| `STATUS` | A gate in front of a status transition. The caller blocks on the verdict |
| `FORM_LOAD`, `ACTION` | Page load or an in-page action. Mostly reactions. The caller usually has no verdict to act on |

**An area runs only where a caller evaluates it.** Rule Manager accepts any area string. A rule in an
area that no caller evaluates never runs, and nothing reports it. Each host keeps a list of its
**wired areas**. See [integrating a host](../guides/integrating-a-host.md).

## Parent, sub-rules, reactions

Both engines evaluate a set's active rules in **sequence** order, whatever order the set is handed
over in, and each parent's active sub-rules in their own `sequence` order. Each sub-rule stands
alone: it never reads another's outcome, so the sub-rules under a passing parent are joined by AND.
An inactive sub-rule is never evaluated: under a passing parent it is presented in the result as a
pass by default, marked `inactive`, and triggers no reaction and no warning; the rest still run.
Under an inactive parent, none runs. Sequences
are kept unique where rules are written (the store and the editor), so evaluation counts on them.

```text
evaluate parent P (target · operator · criteria)        P in sequence order; inactive P never runs
├─ P fails  → apply P.on_fail                          (sub-rules do NOT run)
└─ P passes → apply P.on_pass
              for each sub-rule Si, in Si.sequence order:
                 Si inactive → passed by default, marked inactive (nothing read, nothing fired)
                 evaluate Si (depends · operator · criteria)
                 Si fails → apply Si.on_fail
fire each reaction whose on_condition matches the outcome (parent and sub-rule reactions)
```

| `on_fail` | Effect |
|---|---|
| `RESTRICT` | The rule blocks. The first failed `RESTRICT`, in sequence order (a parent's sub-rules before the next parent), supplies the message |
| `WARN` | Adds a warning to the result. Its `warn` text is **required** (`pass` and `fail` text are required on every rule) |
| `LOG` | Records the outcome and does nothing else |

| `on_pass` | Effect |
|---|---|
| `CONTINUE` | Normal |
| `WARN` | Adds a warning on pass (rarely used) |

**Rules in an area are independent of each other.** A transition blocks if **any** rule blocks.

### The precondition (gate) pattern

| Parent `on_fail` | Parent acts as | When P fails | The rule blocks when |
|---|---|---|---|
| `RESTRICT` | a requirement | it blocks | ¬P, or P ∧ ¬Sᵢ |
| `WARN` | a requirement that only warns | a warning; nothing blocks | P ∧ ¬Sᵢ |
| **`LOG`** | **a precondition** | the outcome is recorded; nothing blocks | P ∧ ¬Sᵢ |

Sᵢ is any sub-rule whose own `on_fail` is `RESTRICT`: only a `RESTRICT`, parent or sub-rule, blocks.

A `LOG` parent is the most common shape. The parent decides **whether the rule applies**, and the
sub-rules do the checking. For example, to say "for sick-leave requests only, require a start
date", write:

| | Parent | Sub-rule 1 |
|---|---|---|
| Target / depends | `["request.leave_type"]` | `["request.start"]` |
| Operator | `in_set` | `exists` |
| Criteria | `["SICK"]` | — |
| on_fail | `LOG` | `RESTRICT` |
| Message | `LOG: not a sick-leave request` | `Enter the start date before moving to Approved.` |

## A field not in the data, or holding nothing

Every operator confirms it has a value to judge before it runs. A field that is **not in the data**
(its source, or a field along its path, isn't there) and a field that **holds nothing** (`null`, `""`,
blank text, `[]` or a list of only those) give it nothing to judge:

| The field | Answer | Operators |
|---|---|---|
| Not in the data | **The rule drops out, naming the field** (`field_missing`): it neither passes nor fails, a `RESTRICT` does not block, its sub-rules never run. Only that rule: the rest of the set runs and concludes as usual | every operator but `exists` |
| Holding nothing | **The rule drops out, naming the field** (`field_blank`), as above | every operator but `exists`, `is_empty` and the sets |
| Holding nothing | Judged: nothing is one member of a set, written `null` or `""` ([operators › Sets](../reference/operators.md#sets)) | `in_set`, `not_in_set` |
| Holding nothing | Passes: whether it holds anything is the question. Holding anything, it fails | `is_empty` |
| Not in the data, or holding nothing | Fails with the rule's own message: whether it has a value is the question | `exists` |
| Holding an object, or a list with one in it | **The rule drops out, naming the field** (`field_not_a_value`), as above | every operator but `exists` and `is_empty` |
| Holding several values (a list of more than one) | **The rule drops out, naming the field** (`field_several_values`), as above: never judged on its first | every operator but `exists` and `is_empty` |
| Holding something that is not a boolean | **The rule drops out, naming the field** (`field_not_a_boolean`), as above ([operators › Booleans](../reference/operators.md#booleans)) | `is_true`, `is_false` |
| Holding something that is not a number | **The rule drops out, naming the field** (`field_not_a_number`), as above ([operators › Numbers](../reference/operators.md#numbers)) | `num_*`, `between`, `outside` |
| Holding a number too large or too small to write as text | **The rule drops out, naming the field** (`field_number_out_of_range`), as above ([operators › Numbers as text](../reference/operators.md#numbers-as-text)) | `str_*`, `in_set`, `not_in_set`, `regex` |
| Holding something that is not a date | **The rule drops out, naming the field** (`field_not_a_date`), as above ([operators › Dates](../reference/operators.md#dates)) | the date operators |

Nothing is ever read as `0`, `""`, `false` or a date in its place ([operators](../reference/operators.md#a-field-not-in-the-data-or-holding-nothing)).

A **bound** in criteria is different from the sought value. A bound can be a data path, such as an
office's policy setting. A reference that resolves to nothing **drops the rule out of the set**, and
`engine_error` names the setting; so does one that resolves to an object (`field_not_a_value`), or, as a
number bound, to anything that is not a number (`field_not_a_number`). It never becomes a bound of `0`, and a `RESTRICT` so dropped does
not block. See [operators](../reference/operators.md#a-reference-that-resolves-to-nothing).

## What a rule can and cannot express

| Request | Rewrite as | Shape |
|---|---|---|
| Block when A **and** B | "When A is true, B must not be" | A `LOG` gate on A, with a sub-rule requiring the opposite of B |
| Block when A **or** B | "A must not be true", and "B must not be true" | Two requirements: two sub-rules under one gate, or two rules |
| Require A **or** B | — | **Not expressible**, except as set membership on one field, or when A is "this field is filled in" (below) |
| Require a field filled in **or** B | "If the field is empty, require B" | An `is_empty` `LOG` gate on the field, with a sub-rule requiring B |
| Apply only when A **and** B | — | **Not expressible directly.** Have the host build a **composite key** and test it with one `in_set` |

**Composite key, an example.** The host registers
`status_change = { from, to, scope }`, where `scope` is `"<APPLICATION_TYPE>:<FROM_STATUS>"`, for
example `SICK:APPROVED`. One `in_set` on `status_change.scope` then tests both conditions at once.

**Two fields compared to each other.** Use `num_*` with two `depends` paths and no criteria. Or use
`str_*` with a `{{ }}` reference as the criteria (`["{{ policy.office }}"]`), or `in_set` and `not_in_set` with a reference to a list (`["{{ policy.offices }}"]`).

## Conclusion

After every rule has evaluated, the engine:

1. Drops each rule it could not evaluate and records it in `engine_error`.
2. Aggregates the `WARN` messages from parents and sub-rules (an inactive sub-rule warns of nothing).
3. Concludes on the first failed `RESTRICT`, in sequence order, a parent before its own sub-rules:
   `success: false`, `conclusion_by` its sequence (a sub-rule's own, `5.1`) and `conclusion_notice`
   its `fail` message. With none, `success: true`; `conclusion_notice` is `These Tap Rules Passed.`, or
   `null` when nothing evaluated.
4. Counts what failed and blocked nothing (`failed_without_blocking`: `warned`, `logged`), so a pass over
   failures can be told from a clean one.

The full result shape and the caller's obligations are in
[results and failure semantics](../reference/results-and-failure-semantics.md).
