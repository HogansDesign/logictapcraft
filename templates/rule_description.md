# <Rule title>

<!--
Optional: for a rule you keep as a file (docs/guides/delivering-rules.md, Testing your rules as files).
Copy this file into the rule's folder, rules/{AREA}-{NN}-{short-slug}/, beside its rule_definition.json
(the rule's Export from Rule Manager, or templates/rule_definition.json filled in). A script reaction may
keep its readable source beside them as reaction-{n}.js; the rule stores it base64, as Export writes it.
Text is UTF-8.
-->

## 1. Summary

| Change | Type · Area · Sequence · Target | Needs deployed first |
|---|---|---|
| `<NEW / CHANGE>` | `<fill in>` | `<operator, data source or hook the rule needs, and the change that adds it - or None>`. **Never switch the rule on where it is missing** |

## 2. What it does

In plain words, for the business: when the rule applies, what it checks, and what the user sees. For
a change, say what is different.

`<fill in>`

## 3. Scenarios

Each row is one situation and what must happen. **Include the cases where the rule must not fire:** the
gate doesn't apply, the value is exactly on the boundary, the value is empty. Each row runs as a case
of the rule's set, in `cases/<TYPE>/<AREA>.json` beside the rule folders, naming this folder and the
row's number (`rule`, `scenario`).

| # | Given | When | Then |
|---|---|---|---|
| 1 | `<fill in>` | `<fill in>` | `<fill in>` |
| 2 | `<fill in>` | `<fill in>` | `<fill in>` |

## 4. Changes, and when to switch it on

For a change, list each difference from the rule as it reads today (`n/a` for a new rule):

| Field | From | To |
|---|---|---|
| `<fill in>` | `<fill in>` | `<fill in>` |

**Switch it on** `<when: after the scenarios pass, once a handler is registered, on a date>`.

## 5. DOM contract (ACTION rules with reactions)

| Element (id / class / data attribute) | Used by |
|---|---|
| `<fill in or "None">` | `<reaction-n.js / readonly ids>` |

## 6. Bringing it in

**Import** `rule_definition.json` in Rule Manager ([Rule Manager › the editor as shipped](../docs/guides/rule-manager.md#the-editor-as-shipped),
Export and import): it comes in switched off. **Save** it, try it in the Practice Lane if you like, and
switch it on as §4 says.
