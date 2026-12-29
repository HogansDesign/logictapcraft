<!-- audience: adopter, author · depth: guide -->
<!-- summary: Why a rule didn't fire: configuration hazards, caches, comparing environments -->
# Diagnostics

_Last updated: 2026-12-28 20:38:33 CST_

Rules are configuration, read from a store any tool can write to, so the engine has to survive whatever a
rule store holds. Each hazard on this page
is a stored rule that **isn't doing its job**. Some are refused when the rule is read, and are
reported in `engine_error` ([failure semantics](../reference/results-and-failure-semantics.md)); some
evaluate without complaint, or never run, and nothing reports them. Either way the data has to be
fixed. The mistakes an author makes that way, and what to write instead, are in [rule authoring › silent
mistakes](rule-authoring.md#silent-mistakes).

**Before reporting a bug in the application, ask whether a rule is causing it.** A rule
acts out of sight of the application's code: a block, a warning, a hidden or read-only field, or a
`script` reaction. Search the rules' descriptions for the screen or field, and check the definition
of each rule found ([your rules are configuration you own](delivering-rules.md#your-rules-are-configuration-you-own)).

All SQL below is MySQL 8. Replace `{schema}` with the schema that holds the logictapcraft tables.

---

## Hazards

### A rule or sub-rule with a missing message

Every rule and every sub-rule states its `pass` and `fail` messages, and its `warn` message whenever
`on_fail` or `on_pass` is `WARN`. Both `Rule` classes refuse one that doesn't, when the rule is read,
so the row drops out of every evaluation of its set (`row_refused`, naming the field:
`Invalid warn value: "" (a rule that can WARN says what it warns of: warn is required)`). Flipping a
sub-rule from `RESTRICT` to `WARN` without adding a message is the most common way to cause it.
`null`, `''`, whitespace and the text `"null"` (any case) all count as missing. The editor refuses
such a save at the field.

Rules whose own messages are missing:

```sql
SELECT id, active, type, area, sequence, on_fail, on_pass
FROM {schema}.logictapcraft_rule
WHERE LOWER(TRIM(COALESCE(pass, ''))) IN ('', 'null')
   OR LOWER(TRIM(COALESCE(fail, ''))) IN ('', 'null')
   OR ((on_fail = 'WARN' OR on_pass = 'WARN') AND LOWER(TRIM(COALESCE(warn, ''))) IN ('', 'null'));
```

Sub-rules whose messages are missing, at every index:

```sql
SELECT gr.id, gr.active, gr.type, gr.area, j.idx,
       JSON_UNQUOTE(JSON_EXTRACT(j.depends,'$[0]')) AS first_depends, j.on_fail, j.on_pass
FROM {schema}.logictapcraft_rule gr,
     JSON_TABLE(COALESCE(gr.sub_rule, CAST('[]' AS JSON)), '$[*]' COLUMNS (
        idx     FOR ORDINALITY,
        depends JSON         PATH '$.depends',
        on_fail VARCHAR(16)  PATH '$.on_fail',
        on_pass VARCHAR(16)  PATH '$.on_pass',
        pass    VARCHAR(512) PATH '$.pass' DEFAULT '"__ABSENT__"' ON EMPTY,
        fail    VARCHAR(512) PATH '$.fail' DEFAULT '"__ABSENT__"' ON EMPTY,
        warn    VARCHAR(512) PATH '$.warn' DEFAULT '"__ABSENT__"' ON EMPTY )) j
WHERE LOWER(TRIM(COALESCE(j.pass, ''))) IN ('', 'null', '__absent__')
   OR LOWER(TRIM(COALESCE(j.fail, ''))) IN ('', 'null', '__absent__')
   OR ((j.on_fail = 'WARN' OR j.on_pass = 'WARN')
       AND LOWER(TRIM(COALESCE(j.warn, ''))) IN ('', 'null', '__absent__'));
```

**Two `JSON_TABLE` traps:**
- `COALESCE(..., CAST('[]' AS JSON))` is required. `JSON_TABLE` raises `ERROR 3141 … The document is
  empty` on a `NULL` document, and because it is a lateral join, a `WHERE` clause cannot filter that
  row out first.
- `DEFAULT … ON EMPTY` is parsed as JSON, so the sentinel must be a JSON string literal:
  `'"__ABSENT__"'`.

### A gated parent hides a broken sub-rule

Sub-rules run only when the parent passes. A malformed sub-rule is refused with its rule when the
row is read (and by the editor's save), so it is reported at once. But a well-formed sub-rule that is
wrong for the data (its `depends` names a field that is never there, or its criteria is not what was
meant) produces nothing while its parent fails. **It can stay dormant for months and then appear
suddenly**, the first time the gate opens. Whatever opened the gate will look like the cause, but it
only armed the defect. When diagnosing, check whether the gate was satisfied before drawing any
conclusion about the sub-rules.

### An operator that ignores its criteria

`exists`, `is_empty`, `is_true` and `is_false` take no criteria. A rule that gives them any (an `exists` with a
membership list, whose messages describe a membership test) is refused when the rule is read, in
both ports and in the editor's save: `Invalid criteria value: [...] (exists takes no criteria)`.

### An orphaned `operator_id`

The schema file's foreign key (`ON DELETE RESTRICT`) keeps every `operator_id` in the catalog. A
store without one can hold a rule whose operator row is gone. The package's `RuleRepository` reads
with a LEFT JOIN, so that rule reaches the engine with no operator name and is refused (`row_refused`,
in `engine_error`). A store of your own that reads with an INNER JOIN drops it **before the engine
sees it**, and nothing reports it.

```sql
SELECT gr.id, gr.type, gr.area, gr.operator_id
FROM {schema}.logictapcraft_rule gr
LEFT JOIN {schema}.logictapcraft_operator go ON go.id = gr.operator_id
WHERE go.id IS NULL;
```

### An area whose last active rule was switched off

The area then passes every transition, and the only signal is one line at ERROR, in the browser's console
or your server's log. A renamed area
string has the same effect.

```sql
SELECT gr.type, gr.area, COUNT(*) AS rows_total, SUM(gr.active = 1) AS rows_active
FROM {schema}.logictapcraft_rule gr
GROUP BY gr.type, gr.area
HAVING rows_active = 0
ORDER BY gr.type, gr.area;
```

An area that appears here once had protection and doesn't now. An area absent from the table
entirely was simply never configured.

### Renamed fields

A rule that reads a field the data no longer sends drops out of every evaluation, quietly as far as
the verdict goes: `engine_error.dropped` lists it (`field_missing`), saying *"This check cannot run
because "request.start" is not in the data."* (`exists` is the exception: a missing field
is its answer.) A field the data still sends but leaves empty drops the rule the same way, as
`field_blank` (`is_empty` alone passes). Rules store paths as strings, and the stored text may be encoded. Before renaming a field, or adding
a key whose name starts with an existing key's name, search the rules:

```sql
SELECT id, active, type, area, sequence
FROM {schema}.logictapcraft_rule
WHERE target LIKE '%request.start%'
   OR CAST(sub_rule AS CHAR) LIKE '%request.start%'
   OR criteria LIKE '%request.start%';
```

Scripts are stored base64-encoded, so this search can't see into them: search the sources you keep of them
as well.

### Caches

A change saved in the store may not be what an evaluation read yet. Two caches can hold a tap's rules:

| Cache | Holds | A change shows |
|---|---|---|
| The rule cache (the PHP configuration's [`ruleCache`](../reference/php-config.md#the-rule-cache), when on) | Each tap's rules, per type and area, as they were last deployed | When the author presses **Deploy** (its set) or **Re-Deploy** (every set) in the Rule Editor, or when its `ttl` runs out. A fix saved but not deployed "did nothing" yet; so did a direct data fix or a rule file a release delivered, until Re-Deploy. With debug on, the log says which: `Tap Rules read from the rule cache.` or `Tap Rules read from the store and kept in the rule cache.` |
| The browser's `RuleManager` | Each tap's rules, per type and area, for the life of the page | On the next page load, or after `invalidateCache()` |

## Comparing environments

Rule data is per environment, and row ids don't line up. Fingerprint what the engine actually reads:

```sql
SELECT gr.id, gr.active, gr.sequence,
       MD5(CONCAT_WS(CHAR(31),
           gr.active, gr.type, COALESCE(gr.area,''), gr.sequence, gr.target,
           COALESCE(go.name,'!!NO_OPERATOR_ROW!!'), COALESCE(gr.criteria,''),
           COALESCE(CAST(gr.sub_rule AS CHAR),''),
           COALESCE(gr.on_fail,''), COALESCE(gr.on_pass,''),
           COALESCE(CAST(gr.reaction AS CHAR),''),
           COALESCE(gr.pass,''), COALESCE(gr.fail,''), COALESCE(gr.warn,'')
       )) AS behaviour_md5
FROM {schema}.logictapcraft_rule gr
LEFT JOIN {schema}.logictapcraft_operator go ON go.id = gr.operator_id
ORDER BY gr.type, gr.area, gr.sequence;
```

- Hash the operator **name**, not its id, which can differ in each environment.
- Exclude `id`, `description`, `updated_by` and the timestamps, which differ for legitimate reasons.
- Match rows on Type · Area · Sequence · Target.
- **Run identical statement text on both environments.** A hash over JSON depends on MySQL's
  normalization, so a reworded statement produces digests that can't be compared.
