<!-- audience: adopter, author · depth: reference -->
<!-- summary: The stored row, the operator catalog, the triggers, the rule hits tables, the schema file, `rule_definition.json` -->
# Rule Schema

_Last updated: 2026-12-29 18:08:04 CST_
A rule is kept in two shapes, which this page defines: the **stored row**, in the `logictapcraft_rule`
table, and the **delivered file**, `rule_definition.json`. The `Rule` class in each port reads either by
the same rules, with the same refusals.

---

## Stored row: `logictapcraft_rule`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint, auto-increment | **Per environment. Never used to identify a rule.** Read as a whole number from 0 to 9007199254740991 (the largest JavaScript holds exactly), or its digits as text; null or left out is 0 (not stored yet); anything else is refused |
| `active` | tinyint 0/1, default 0 | An inactive rule never reaches an evaluation: `RuleRepository::tapRules()` leaves it out, and both engines skip one handed to them, before the rest of its row is read (`0`, `false` or `"0"`), so it is never in the result, its reactions or `engine_error`. Both `Rule` classes read `1`, `0`, `true`, `false`, `"1"`, `"0"` and nothing else (`"yes"`, `2`, `null` and `"true"` are refused); required: a row handed to the engine without it is refused, never read as off. In the store it is never missing: the column starts a rule off (`DEFAULT 0`), and Rule Manager creates rules and sub-rules switched off |
| `type` | varchar(64), not blank, no surrounding spaces | **A grouping, not a fixed list**. With `area`, it's how the host targets a tap's rules: it asks for (type, area), e.g. `STATUS · APPROVED`, `FORM_LOAD · SOLAR_APPLICATION`. Use few, on purpose. A type or area that starts `LTC_` is reserved for Logic Tapcraft's own sets ([reserved sets](php-config.md#reserved-sets)) |
| `area` | varchar(128), not null, not blank, no surrounding spaces | The other half of the grouping, free text: whatever the adopter groups by (in an app a status, screen or feature; elsewhere a station, a sensor, a tenant). A tap's rules are an exact (type, area) match: there is no global area ([why](../concepts/evaluation-model.md#tap-rules)). **Both `type` and `area` are required, with no default**, and refused with whitespace of any kind at either end (a no-break space or byte-order mark included), because `" APPROVED"` never matches `APPROVED` |
| `sequence` | `smallint unsigned` `NOT NULL`, no default (a rule without one is refused), `CHECK (sequence >= 1)` | Evaluation order within the Tap Rules: both engines evaluate a set's active rules by `sequence`, whatever order they are handed over in. A whole number from 1 to 999: a tap has at most 999 rules, as a rule holds at most 999 sub-rules (whose sequences are in `sub_rule`, below, never this column); the column's room above 999 is the stores' own, to lift a rule out while its set closes up. Required, **unique per (type, area)** (`UNIQUE KEY type_area_sequence`; in a practice store, per student too), not across the table, and kept 1 … n with no gap where rules are written (`RuleRepositoryInterface::place()` and `delete()` keep it so; `save()` refuses, before writing, a rule that would leave a gap, and both refuse a rule that would join a set already holding 999). Both `Rule` classes refuse anything else (left out, null, 0, past 999, a fraction, a boolean, other text); a digit string is read as its number, and so is a decimal column's `"3.000"` (an adopter's own table may keep one) |
| `target` | varchar(1000): a JSON array of data paths | Stored as text. Example: `["request.start"]`. **Required**: a non-empty array of dotted paths, none with surrounding whitespace, as many as the operator reads: two for `date_tolerance`, one otherwise |
| `operator_id` | FK → `logictapcraft_operator.id` | Rule Manager saves by **operator name** and looks up the id. Read as `id` is |
| `criteria` | TEXT, nullable | **JSON, as text**: `'[180]'`, `'["{{ lender.max_amount }}"]'`, `'["LEASED","FINANCED"]'`, held to its operator's notation ([operators › criteria notation](operators.md#criteria-notation)). MySQL returns it as text and both `Rule` classes decode it; text that isn't JSON (`LEASED`, `[A-Z]{3}`, `['lender.max']`) is refused, and so is JSON that isn't a list (`5`). `NULL`, `''` and `'null'` are no criteria. A sub-rule's criteria is the JSON value itself |
| `sub_rule` | JSON, nullable; `CHECK` that it is a list, one object or null | An array of sub-rule objects, or one bare object (read as a list of one, and so shown and saved by Rule Manager). See below |
| `reaction` | JSON, nullable; `CHECK` that it is a list, one object or null | An array of reaction objects, or one bare object (read as a list of one, and so shown and saved by Rule Manager; a sub-rule's `reaction` too). See below |
| `on_fail` | enum `RESTRICT`, `WARN`, `LOG`; `CHECK (on_fail IS NOT NULL)` | **Required, no default.** Both `Rule` classes refuse a missing, null or other value. A CHECK, not `NOT NULL`: MySQL gives a `NOT NULL` enum its first value when an INSERT leaves it out |
| `on_pass` | enum `CONTINUE`, `WARN`; `CHECK (on_pass IS NOT NULL)` | **Required, no default.** Both `Rule` classes refuse a missing, null or other value. A CHECK, not `NOT NULL`: MySQL gives a `NOT NULL` enum its first value when an INSERT leaves it out |
| `pass`, `fail`, `warn` | varchar(255) | Messages: what a person sees for each outcome. `pass` and `fail` are **required on every rule**, and `warn` whenever `on_fail` or `on_pass` is `WARN`; a rule missing one (null, blank or `'null'`) is refused. Text or null only (a number or a list is refused, never turned into text); trimmed; blank and `'null'` (any case) read as null, so `warn` is null on a rule that cannot WARN and leaves it blank |
| `description` | varchar(2000), nullable | Free text in the author's own words, as in the delivered file: at most 2,000 characters. Read as the messages are |
| `tags` | JSON, `NOT NULL DEFAULT (JSON_ARRAY())`, `CHECK (JSON_TYPE(tags) = 'ARRAY')` | The author's labels for finding the rule, on the parent rule only; evaluation never reads them. A list of 0 to 20 tags (`["Closing", "start date"]`), `[]` for none; a row without the column, or a delivered file without the key, has none. Each tag is text of 1 to 40 characters (an accent or an emoji is one), with no whitespace of any kind at either end and no line break or control character; its case is kept as typed. A tag appears once, compared without case as both ports' regular expressions compare it (Unicode simple case folding: `Closing` is `closing`, `Café` is `CAFÉ`, `ß` is not `SS`). `null`, text, an object, or a list breaking any of these is refused, with the same message in both `Rule` classes |
| `updated_by`, `updated_at`, `created_at` | | Audit fields. Excluded from fingerprints. `updated_by` is text (whatever the host's access control names its user: an address, a login, an id), read as text; it has no default, so every write names its user; `updated_at` and `created_at` are text as the store writes it (`2026-11-19 20:55:22`) or null, kept as they are; anything else is refused |
| `student_email` | varchar(255), `NOT NULL DEFAULT ''`, indexed | **Not part of the rule.** The student whose practice rule it is, in the [Practice Lane](../guides/practice-lane.md#the-practice-store)'s store; blank everywhere else. Only `RuleRepository::forStudent()` reads or writes it, and no rule is ever served with it: your rules' own store never names the column |

**Text is stored exactly.** All six tables (`logictapcraft_rule`, `logictapcraft_rule_history`, `logictapcraft_rule_runs`, `logictapcraft_rule_hits`, `logictapcraft_operator`, `logictapcraft_practice_data`) are `utf8mb4` with the `utf8mb4_0900_bin` collation: (type,
area) is matched byte for byte, as both engines compare, so `test`, `TEST ` and `TÉST` are never
`TEST` (the server default collation would say `test` and `TÉST` are). Apostrophes, quotes, backslashes, accents,
emoji and newlines arrive in PHP and in JavaScript as they were stored.

**Lengths.** The Rule Editor's save refuses text longer than its column, counted as the column counts
it. A `varchar` counts characters (an accent or an emoji is one): `type` 64, `area` 128, `target` 1,000
(as JSON, as stored), each message 255, `description` 2,000. `criteria` is `TEXT`, which counts bytes (an
accent is two, an emoji four): at most 65,535, as stored. A sub-rule's criteria is held to the same 65,535
bytes, written as its JSON, though the `sub_rule` column it sits in has no such limit, so a store of your
own holds a rule's criteria in 64 KB and its sub-rules in more.

**Both `Rule` classes read a row the same way**, column by column, with the same refusals and the
same messages (`Invalid area value: " A" (…)`);
the shipped `RuleRepository` (and `JsonFileRuleRepository`, which keeps the same rows in one JSON file) reads and writes the columns through its `fromRow()` and `toRow()`, which
refuses a broken row (text that isn't JSON, a JSON scalar where a list belongs) instead of repairing
it (an evaluation from MySQL goes on without that one rule, named in `engine_error` as `row_refused`), and, writing, a value it would have to change to store (a target that is not a list of paths, an
`active` that is not 1 or 0, a boolean criteria) instead of converting it.

### Operator catalog: `logictapcraft_operator`

| Column | Notes |
|---|---|
| `id` | Per environment |
| `name` | Unique. This is what the engines read |
| `type` | `NUMERIC`, `STRING`, `BOOLEAN`, or `DATE` |
| `description` | Help text shown in Rule Manager |
| `arguments` | JSON, `CHECK (JSON_TYPE(arguments) = 'OBJECT')`. What a rule using the operator may say: `paths` (how many data paths its target and a sub-rule's depends name, and the message when the count is wrong), `criteria` (its form, `none`, a `list` of a length or a `set`, over the entry kinds `number`, `text`, `reference`, `boolean`, `nothing` and `pattern`, whether a range must ascend, and the message for each refusal) and `values` (what each shape of value its fields and references hold reaches: judged, passes, fails, or the reason it drops). The package's `database/operators.json` holds the same, and both `Rule` classes enforce the same grammar |

The catalog is defined and loaded by the schema file (below). Read rules with a
**LEFT** JOIN to the catalog. An INNER JOIN silently drops any rule whose operator row is missing.
See [diagnostics](../guides/diagnostics.md).

### Practice data source: `logictapcraft_practice_data`

The [Practice Lane](../guides/practice-lane.md#the-practice-store)'s data sources, in the practice store's
database: the data a student's rules run on, as the engine reads it. Each is one student's, who has at
most one.

| Column | Type | Notes |
|---|---|---|
| `id` | bigint, auto-increment | The row's own |
| `student_email` | varchar(255), `UNIQUE`, `CHECK (TRIM(student_email) <> '')` | The student whose data source it is: the user acting (the access control's user), any text but blank, never checked for a form. A store finds, saves and deletes the acting user's row alone |
| `data` | JSON, `CHECK (JSON_TYPE(data) = 'OBJECT')` | An object of records, one per source, each record an object (`{"order": {"total": 420}}`), at most 65,535 bytes as JSON (`Repositories\PracticeData::problem()`, which every store and route holds it to). Read with its objects kept (`{}` stays `{}`) |
| `updated_by`, `updated_at`, `created_at` | | Who saved it and when; `created_at` is kept so old ones can be cleared out |

A student's data source and their practice rules (`logictapcraft_rule.student_email`) are apart: neither is
deleted with the other. Read and written by `Repositories\PracticeDataRepository` (MySQL over PDO), a save
one statement on the `student_email` key (two first saves at once make one row);
`Repositories\JsonFilePracticeDataRepository` keeps the same rows in a file, one per student.

---

### History: `logictapcraft_rule_history`

Every rule's history, kept by the schema file's triggers, never written by hand: one row per rule per save,
the rule as that save left it (`RuleHistoryInterface`; `RuleRepository::history($id)` reads it, oldest first).

| Column | Holds |
|---|---|
| `rule_id` | The rule it is a version of: FK → `logictapcraft_rule.id` `ON DELETE CASCADE`, so deleting a rule deletes its history |
| `kind` | `origin`: the rule as first saved, written when it is inserted and kept as long as the rule. `revision`: as a later save left it. A rule keeps its origin and its last 50 revisions; the newest row is the rule as it stands. The limit is there so the table can't grow without end, even with a cat dancing on the keyboard; 50 itself is only a round number |
| `change_id` | The save that wrote it. `RuleRepository` sets `@logictapcraft_change` once per call, so every step of one save (a rule parked past its set's end, the others shifted and stamped) folds into one row per rule; it calls `logictapcraft_history_settle()` as it ends, which drops a row the save left the same as the version before it (who and when aside) and trims. Indexed (`KEY change_rule`, `change_id` then `rule_id`), so settling a save reads only the rules it wrote, however many others have a history. `NULL` for a change made with no save around it, SQL typed by hand: each statement that changes a rule is a row of its own |
| `active` … `created_at` | The rule's columns, as they were (above), `tags` among them: a change to a rule's tags alone is a revision |

A change to `student_email` alone, or to who and when alone, is no revision. `JsonFileRuleRepository` keeps
the same history in its file. A rule changed by editing that file by hand gets no revision, where one changed by
hand-typed SQL does: the file has no triggers.

### Rule hits: `logictapcraft_rule_runs` and `logictapcraft_rule_hits`

What each rule did at runtime, written by `Hits\RuleHitRepository` when the config's `hits` key turns it on
([PHP configuration › rule hits](php-config.md#rule-hits)); left out, both tables stay empty. Each evaluation is a
**run**; each parent rule in it a **hit**, its fields computed from the run's result as it is written; the result itself
is never kept. A run sent to `POST /hits` names only rules of its own set: one naming any other is refused, nothing of it written.
Runs older than the config's `keepDays` are cleared on one record in 100 (by run id) and before each report, a batch of at most
1,000 at a time, so the tables keep about that many days.

`logictapcraft_rule_runs`, one row per evaluation:

| Column | Holds |
|---|---|
| `type`, `area` | The Tap Rules |
| `port` | The engine that decided: `php`, `js`, or the name [an engine of your own](engine-contract.md#its-runs-in-rule-hits) goes by |
| `success` | The verdict: `1` passed, `0` blocked |
| `conclusion_by` | `decimal(6,3)`: the sequence that decided it (`5`, or a sub-rule's `5.3`); `NULL` when the set passed (a set the engine could not evaluate at all is never a run) |
| `elapsed_us` | The whole evaluation in microseconds, its data sources' loading included where the caller timed it (`EvaluationController` does) |
| `ran_at` | `datetime(3)`, MySQL's clock. Indexed alone (the purge) and after `type`, `area` |

`logictapcraft_rule_hits`, one row per parent rule per run:

| Column | Holds |
|---|---|
| `run_id` | FK → `logictapcraft_rule_runs.id` `ON DELETE CASCADE`: a purged run takes its hits |
| `rule_id` | The parent rule: FK → `logictapcraft_rule.id` `ON DELETE CASCADE`, so deleting a rule deletes its hits (its runs stay until they age out: a run is its whole set's) |
| `type`, `area`, `sequence` | The Tap Rules, and the parent's place in them at the time |
| `outcome` | `PASS`, `FAIL`, or `DROPPED` (out of the set, named in the result's `engine_error`) |
| `blocked` | `1` when this rule, or one of its sub-rules, decided the set (`conclusion_by`) |
| `sub_rule`, `sub_outcome` | The first of its sub-rules, in sequence order, that did not pass (`5.3`) and what it did, `FAIL` or `DROPPED`; both `NULL` when every one passed or none ran. A `CHECK` keeps them together. A sequence is the one at the time: the rule's history holds the version that was live |
| `elapsed_us` | The parent and its sub-rules, in microseconds |
| `hit_at` | Its run's `ran_at`. Indexed after `rule_id` (one rule over a window, and the rules with none in it) and after `type`, `area` (a set over a window) |

```sql
-- The sub-rules failing most under each rule of a set this week
SELECT rule_id, sub_rule, COUNT(*) AS n
FROM logictapcraft_rule_hits
WHERE type = 'FORM_LOAD' AND area = 'SOLAR_APPLICATION' AND hit_at > NOW() - INTERVAL 7 DAY AND sub_outcome IS NOT NULL
GROUP BY rule_id, sub_rule ORDER BY n DESC;
```

### Triggers: a rule held to its operator's arguments

`BEFORE INSERT` and `BEFORE UPDATE` triggers on `logictapcraft_rule` hold a rule, as it is written, to its
operator's `arguments` in the catalog, whoever writes it: `RuleRepository`, Rule Manager, or your own SQL.
One generic function reads them (`logictapcraft_rule_problem()`, with `logictapcraft_criteria_problem()` and
`logictapcraft_paths_problem()`), with nothing written per operator: an operator added to the catalog is held
by its row. An update is checked when it changes what the check reads: the target, the operator, the criteria
or the sub-rules (compared as their text, so `[5]` made `[5.0]` is a change). A rule moved, stamped or switched
on or off keeps what was checked when it was written, so a save that renumbers a long set does not check the whole
set again.

| Checked | Refused with (SQLSTATE `45000`) |
|---|---|
| The target: a JSON list of data paths, as many as the operator reads | `target: a non-empty array of data paths`, `target: each path is source.field: letters, digits, _ and -`, `target: between reads one data path: ["source.field"]` |
| The criteria: JSON in its operator's notation | `criteria: not valid JSON`, `criteria: the lower limit comes first: [lower, upper]`, `criteria: a number is written as a number: [180], not ["180"]`… |
| Each sub-rule (a list, or one object): an object; its depends, operator and criteria, as above | `sub_rule.0: each sub_rule must be an object`, `sub_rule.0.depends: …`, `sub_rule.0.operator_name: not in the catalog: "num_~"`, `sub_rule.1.criteria: …` |

A message is the field, then the words both `Rule` classes give for the same row, cut at 128 characters
(MySQL's limit for a `SIGNAL`); a list or object quoted inside one is written as MySQL writes JSON, with
a space after `,` and `:`. What the catalog does not state stays with the `Rule` classes, which refuse a
row they read whatever the database holds: a reaction's shape, a sub-rule's sequence, active flag and
messages, and a `regex` pattern's syntax. A pattern is held here only to being one non-empty pattern or a
reference: the [regex syntax both ports share](operators.md#regex-patterns) and its guard against slow
patterns are checked by both `Rule` classes, and again when a referenced pattern is read.

### The schema file

There are **no migrations**. The schema and the catalog are in one plain SQL file, maintained by hand,
the package's `database/mysql/logictapcraft_mysql_schema_create.sql` (starter code). It holds no rules:

| Rule | Detail |
|---|---|
| Destructive | Drops `logictapcraft_rule_hits`, `logictapcraft_rule_runs`, `logictapcraft_rule_history`, `logictapcraft_rule`, `logictapcraft_operator` and `logictapcraft_practice_data` if they exist, then re-creates them (`CREATE TABLE IF NOT EXISTS`). Every rule, its history, every recorded run and every data source is deleted |
| Catalog | The 21 operators, ids 1–21 in catalog order, each with its `arguments` |
| Triggers | The functions and triggers above. Written with `DELIMITER`, so run the file with the `mysql` client (or a console that reads `DELIMITER`). Creating a function needs the `CREATE ROUTINE` privilege, and with binary logging on, `SUPER` or `log_bin_trust_function_creators = 1` |
| Strict | It runs under strict SQL, so a value that doesn't fit the table fails instead of being truncated |
| Escaping | It runs with `NO_BACKSLASH_ESCAPES` and `SET NAMES utf8mb4`: a backslash is a backslash, and the one rule for text is SQL's own, an apostrophe doubled (`'O''Hogan'`) |
| No rules | No SQL writes a rule. Every rule is written through the Rule Editor's checks: Rule Manager, its Import, or the HTTP API's rule routes ([delivering rules](../guides/delivering-rules.md)) |

---

## Delivered file: `rule_definition.json`

This is the rule exactly as Rule Manager stores it, with two exceptions:
- a `script` reaction's `ids` gives the name of its `.js` file (stored, the script is base64 of ASCII);
- ids and timestamps are left out.

Text is UTF-8. The template is [`templates/rule_definition.json`](../../templates/rule_definition.json).

```json
{
    "active": 0,
    "type": "STATUS",
    "area": "APPROVED",
    "sequence": 3,
    "target": ["request.start"],
    "operator_name": "days_from_today_<=",
    "criteria": [10],
    "on_fail": "RESTRICT",
    "on_pass": "CONTINUE",
    "fail": "The start date can't be more than 10 days from today. |#calendar",
    "pass": "PASS: the start date is within 10 days",
    "warn": "",
    "sub_rule": null,
    "reaction": null,
    "description": "A request can't be approved more than 10 days before it starts.\nAn install further ahead is booked through the install calendar.",
    "tags": ["Closing", "start date"]
}
```

### Sub-rule object

| Key | Required | Notes |
|---|---|---|
| `active` | ✔ | `1`, `0`, `true`, `false`, `"1"` or `"0"`, read as the parent's is; left out or anything else is refused. Rule Manager adds a sub-rule switched off. Each sub-rule is switched on or off on its own. Under a passing parent, an inactive one is presented in the result, never evaluated: nothing it reads is read, it passes by default (`passed: true`, `inactive: true`; [why](../concepts/evaluation-model.md#parent-sub-rules-reactions)), and it triggers no reaction and no warning; the others still run. Under an inactive parent, every sub-rule is off with it |
| `sequence` | ✔ | Its place under its rule, in decimal: the rule's sequence as its whole part, a point, then 1 to 3 digits, not all 0 (`5.1` under rule 5; the text `"5.10"` is 5.1). Stored as shown. The order the rule's sub-rules run in, whatever their order in the list, and their name everywhere a result names one (`5.1` in `engine_error`, reactions, warnings and `conclusion_by`). Every save numbers them in their order: `5.1` … `5.9`, past nine all two places (`5.01` … `5.10`), past 99 three; at most 999 sub-rules. A rule that moves takes its sub-rules with it (5.1 under rule 7 is 7.1). Both `Rule` classes refuse anything else, a whole part that is not the rule's included; uniqueness is kept where rules are written, not checked when a set is evaluated |
| `depends` | ✔ | A non-empty array of data paths, none with surrounding whitespace, as many as the operator reads ([operators](operators.md#catalog)): two for `date_tolerance`, one or two for a `num_*` sub-rule, one otherwise |
| `operator_name` | ✔ | From the same catalog as parents; anything else is refused when the rule is read |
| `criteria` | ✔ (may be `null`) | A JSON value in its operator's notation (`[5]`, `["{{ d.max }}"]`); `null` for the two-`depends` numeric form |
| `on_fail` | ✔ | `RESTRICT`, `WARN` or `LOG` |
| `on_pass` | ✔ | `CONTINUE` or `WARN` |
| `fail` | ✔ | Text; a number, boolean, list or object is refused, never turned into text. Read as a parent's is: trimmed, and refused when blank (null, spaces or `'null'`) |
| `pass` | ✔ | Text, as `fail` |
| `warn` | **✔ when `on_fail` or `on_pass` is `WARN`** | Text, as `fail`, when the sub-rule can WARN; otherwise text or `null`, blank read as null. A sub-rule missing a message it needs is refused, so its rule drops out ([diagnostics](../guides/diagnostics.md#a-rule-or-sub-rule-with-a-missing-message)) |
| `reaction` | | A reaction object or an array of them, held to the reaction structure |
| Other keys | | The adopter's, kept as they are |

A sub-rule that is not an object, misses a required key, holds a value outside its enum or a message that is not text is refused
with the same message in both ports.

### Reaction object

| Key | Values |
|---|---|
| `action` | `readonly`, `hide`, `remove` (the page, by element id), `script` (the page, one script), `call` (the host, by handler name) |
| `scope` | `self`, `parent`, `closest_li`: required for `readonly`, `hide` and `remove`; refused on `script` and `call` |
| `on_condition` | `on_pass`, `on_fail` |
| `ids` | **A non-empty array of non-blank strings.** Element ids for `readonly`, `hide` and `remove`. For `script`, exactly one entry: the script, base64 (the `.js` filename in the delivered file). For `call`, handler names: a letter or `_`, then letters, digits, `_` and `.`, none twice |

Details are in [reactions](reactions.md).

### Message conventions

- A message can carry a **link anchor** after a pipe: `"Please name your cover. |#cover"`. The host
  renders the anchor as a link to that tab or section.
- Gate parents use self-describing log text: `"LOG: not a leased system; checklist skipped"`.
- `description` is free text, in your own words, with no set form: it is how the next person learns why
  the rule exists, what it protects and who asked for it, so write one for every rule. Its first line leads
  the rule in Rule Manager's list (and the whole of it shows on hover), so make that line a short summary.
  Rule Manager caps it at 2,000 characters, the size of the column: enough to say why, and small enough that
  an editor loading every rule stays quick.
- `tags` name what an author will look for (a team, a policy, a law, a project), never what `type` and
  `area` already say. Rule Manager shows them in each rule's row, and a click on one lists every rule
  that has it.
