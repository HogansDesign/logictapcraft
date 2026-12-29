<!-- audience: adopter, author · depth: reference -->
<!-- summary: The terms, defined once -->
# Glossary

_Last updated: 2026-12-28 20:06:30 CST_

| Term | Meaning |
|---|---|
| **Data source check** | The contract test an adopter runs on a data source of their own: can Tapcraft read it? The package's `testing/data-source/`, with an example to copy ([testing your implementation](../guides/testing-your-implementation.md)) |
| **ARIA** | The attributes (`aria-label`, `aria-describedby`, `role="status"`, …) that tell a screen reader what a control is, what state it is in and what changed, where the HTML alone can't. The shipped screens use them ([accessibility](../guides/accessibility.md)) |
| **Area** | The second half of the grouping that names a tap's rules, free text like the type: a status or a form in an app (`APPROVED`, `SOLAR_APPLICATION`), or whatever the host needs. With the type, it is how the host asks for a tap's rules |
| **Boolean** | What `is_true` and `is_false` read: `true`, `false`, `1`, `0` and their text forms; anything else drops the rule ([booleans](../reference/operators.md#booleans)) |
| **Bound** | A numeric limit in `criteria`: a number (`[180]`), or a `{{ }}` reference (`["{{ lender.max_amount }}"]`) read when the rule runs |
| **Composite key** | One value the host builds from two facts (`LEASED:APPROVED`), so that one `in_set` can test both |
| **Criteria** | What the data is compared with: a JSON list in its operator's notation, or `null` ([criteria notation](../reference/operators.md#criteria-notation)) |
| **Data path** | A dot-notation path into the data sources, such as `request.start` |
| **Data source** | A named set of data the host supplies for an evaluation (`application`, `lender`, …) ([data sources](../reference/data-sources.md)) |
| **Tapcraft Source** | A data source that is official and public, ready to tap now, with its **worked rules** (`TapcraftSourceInterface`); some are written for you, and free: [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources) ([the Practice Lane](../guides/practice-lane.md#a-tapcraft-source)) |
| **Worked rules** | A set of rules shipped with its cases, each case a worked example both engines run and whose result is recorded: a source's own, or yours to start from |
| **Sandbox** | In the Practice Lane, worked rules to play with on a fresh read of their source, read only, for one browser tab, never saved until the author transfers a copy ([the sandbox](../guides/practice-lane.md#the-sandbox)) |
| **Depends** | A sub-rule's data paths: the sub-rule's `target` |
| **`engine_error`** | The result's report of what could not be evaluated: `{message, dropped}`, one entry per rule or sub-rule that dropped out. Something to report, never a verdict ([results](../reference/results-and-failure-semantics.md#engine_error)) |
| **Fingerprint** | A hash of the columns the engine reads, to compare rules across environments ([diagnostics](../guides/diagnostics.md#comparing-environments)) |
| **Gate** | A rule with `on_fail: LOG` whose sub-rules hold the checks: it decides whether they apply |
| **Nothing** | `null`, `""`, blank text, `[]`, or a list of only those. Every rule but `exists` and `is_empty` drops out on it, naming the field ([a field holding nothing](../reference/operators.md#a-field-not-in-the-data-or-holding-nothing)) |
| **Operator** | The comparison a rule makes, from a fixed catalog ([operators](../reference/operators.md)) |
| **Range** | `[lower, upper]`, the lower limit first, both limits in the range, for `between`, `outside` and `date_tolerance` ([ranges](../reference/operators.md#ranges)) |
| **Reserved set** | The rules of a tap whose type or area starts `LTC_`: one of Logic Tapcraft's own (the demo's, the Tapcraft Sources' worked rules). The Rule Editor shows it but does not change it, so none is changed by a slip, unless your config opens them ([reserved sets](../reference/php-config.md#reserved-sets)) |
| **Reaction** | What a rule's outcome triggers: on the page `readonly`, `hide`, `remove` or `script`; on the server `call`, a handler of the host's by name ([reactions](../reference/reactions.md)) |
| **Rule** | One rule, with any sub-rules: a row of `logictapcraft_rule`, or a `rule_definition.json` |
| **Rule identity** | **Type · Area · Sequence · Target**, never the row id, which differs in every environment |
| **Rule Manager** | The admin page where rules are written, changed, exported and imported, switched on and retired ([Rule Manager](../guides/rule-manager.md)) |
| **Schema file** | The SQL file that builds the tables and the operator catalog, `database/mysql/logictapcraft_mysql_schema_create.sql`: starter code, for a new, empty database only. It holds no rules |
| **Sequence** | A rule's place in its Tap Rules, and the order it runs in: unique in its (type, area), numbered 1 … n with no gap ([sequences](../guides/rule-manager.md#sequences)) |
| **Several values** | A list of more than one value. Every operator but `exists` and `is_empty` reads one, so its rule drops out, never judged on the first ([operators](../reference/operators.md)) |
| **Starter code** | The working samples shipped for an adopter to take and alter: the backend's pieces, the Rule Editor and the Practice Lane, the theme, the schema file, the demo, the templates and the data source check. Not the stable API ([maintenance](maintenance.md)) |
| **Sub-rule** | A check nested under a rule, run only when the rule passes |
| **Tap** | The place in your code that asks for a decision: where it calls `evaluate(type, area)`. It is the place, never one run of it: a run is an evaluation |
| **Tap Rules** | A tap's rules: every active rule of its (type, area), in sequence order ([evaluation model](evaluation-model.md#tap-rules)) |
| **Tapcraft** | The product: the engine that evaluates rules. In code, `LogicTapcraft\`, `hogansdesign/logictapcraft`, the `logictapcraft_*` tables |
| **Type** | The first half of the grouping that names a tap's rules: free text the adopter designs, such as a moment in an app (`STATUS`). Not a fixed list |
| **Wired area** | An area some caller in the host actually evaluates. Rules in any other area never run |
