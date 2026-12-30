<!-- audience: adopter · depth: guide -->
<!-- summary: What each rule does at runtime: switch rule hits on, read the report, ask the tables your own questions -->
# Rule Hits

_Last updated: 2026-12-29 20:28:09 CST_

A tap's rules are only worth what they do in your runtime. Rule hits record it: every evaluation an engine makes,
as a **run** (its verdict, the time it took) and a **hit** for each parent rule in it (passed, failed or dropped out,
whether it decided the set, the first of its sub-rules that did not pass, its own time). Read together, they say
which rules are never met, which are met hardest, which keep saying no, where a rule's sub-rules miss, and what each
rule costs, measured in your system on your traffic, not ours.

```text
an evaluation (any engine) ──▶ its result, as always
        │
        └──▶ recorder ──▶ logictapcraft_rule_runs   one row per evaluation: the set, the engine, the verdict, the time
                     └──▶ logictapcraft_rule_hits   one row per parent rule: outcome, blocked, the sub-rule that missed, its time
                                   ▲
           Rule Hits report ───────┘  never met · met hardest · blocking most · sub-rules failing most · slowest
```

![The Rule Hits report with Blocking most open. Five cards count the rules never met, met hardest, blocking most, sub-rules failing most and slowest. Below, a table ranks the rules by how often they blocked: rule 1 stopped 3 of 23 runs, 13%; rule 2 stopped 2, 9%; rule 7 stopped 1, 4%.](../images/rule-hits.png)

*The report on sample data: lenders picked on the demo's loan application. Rule 1 said no most often, so it is the first one to check. The rules never met here belong to other samples that no one ran.*

## Switch it on

Rule hits are kept in MySQL, beside your rules: the schema file builds both tables
([rule schema › rule hits](../reference/rule-schema.md#rule-hits-logictapcraft_rule_runs-and-logictapcraft_rule_hits)).
They need a database even when your rules are kept in files: every run adds a row for itself and one for each rule it met, and the
report sorts and counts them all. That is too much data to read through and sort in files.
Each engine has its own switch, so you choose which runtime you measure.

| Where | Setting | What it does |
|---|---|---|
| `logictapcraft.config.php` | `'hits' => ['keepDays' => 90, 'php' => true, 'practice' => false]` | Records the PHP engine's evaluations (`php`) and the Practice Lane's (`practice`), each run kept `keepDays` days ([PHP configuration › rule hits](../reference/php-config.md#rule-hits)) |
| Your PHP wiring | `hits: $services->phpHits()` to `EvaluationController` | The PHP engine's runs reach the recorder |
| `logictapcraft.config.js` | `hits: true`, and `endpoints.hits` | The JS engine sends each run to `POST /hits` ([JS engine › rule hits](../reference/js-engine.md#rule-hits)) |
| Your routes | `new HitsController($services->ruleHits(), …)` at `POST /hits` | The browser's runs are recorded ([HTTP API › data](../reference/http-api.md#data)) |
| An engine of your own | `POST /hits`, with its name as `port` | Its runs are counted beside ours ([the engine contract](../reference/engine-contract.md#its-runs-in-rule-hits)) |
| The report | `hitsReport: $services->ruleHitsReport()` to your `EditorController` | `POST {editor}/hits` answers the report |

Recording never changes a verdict: a run that can't be recorded is a `WARNING` (PHP) or a `WARN` (JS), and the
evaluation goes on as it would have. Off, nothing is recorded and nothing is timed. A set the engine could not
evaluate at all (its `UNCHECKED` line in your log) is no run, in either engine.

## What is kept, and for how long

| Kept | Never kept |
|---|---|
| A run: the set (`type`, `area`), the engine, the verdict, the sequence that decided it, its time | The result: no data value, no message, no `engine_error` |
| A hit per parent rule: its id and place, passed, failed or dropped out, whether it decided the set, the first sub-rule that did not pass, its time | Anything a data source answered, or a value a rule read |

Each run is kept `keepDays` days (90 unless you set it; 1 to 3,650), its hits with it. The recorder clears what has
aged out itself, a batch of at most 1,000 runs at a time: on one record in 100 (by run id, so on a MySQL whose
`auto_increment_increment` is not 1 only the reports clear it) and before each report, never in every request. A deleted rule takes its hits. **Why** a rule dropped out is your log's to say, never the tables':
the engine writes one line per rule dropped when it happens (its names; the whole entry at `DEBUG`).

## The report

`LogicTapcraftHitsReport` (`public/editor/hits-report.js`, starter code beside the Rule Editor) reads the report over
the last day, 7, 30 or 90 days. It asks the editor's own route, so the same access control guards it.

```html
<link rel="stylesheet" href="/logictapcraft/css/logictapcraft-theme.css">
<link rel="stylesheet" href="/logictapcraft/editor/editor.css">
<div id="rule-hits"></div>
```

```js
import { LogicTapcraftHitsReport } from '/logictapcraft/editor/hits-report.js';
new LogicTapcraftHitsReport(document.getElementById('rule-hits'), { config, fetchOptions: { headers } }).mount();
```

| Option | Default | What it is |
|---|---|---|
| `config` | none | Your Tapcraft configuration: its `endpoints.editor` is where the report is read |
| `endpoint` | the config's | That address given in code, in place of the config's. One of the two is required |
| `title` | `Rule Hits` | The report's title |
| `heading` | `2` | The title's heading level, 1 to 4: `1` where the report is the page's main content |
| `fetchOptions` | `{}` | Added to every request, such as a token's `headers` |
| `docs` | the published docs | Where its help links lead; `false` for none |
| `ruleLink` | `null` | Where a rule opens in your Rule Editor (below) |

| View | What it measures, and its columns | What to do with it |
|---|---|---|
| **Never met** | Active rules with no hit in the window (a rule switched off is never listed); **Why it exists** is the first line of its description | Retire them, or find the path that should reach them and doesn't. When recording began inside the window, its table says so: a rule there may only be new to the record |
| **Met hardest** | Rules by **Hits**: the runs of its set it took part in. **Passed**: its own check passed, so its sub-rules ran. **Failed**: its own check failed. **Dropped out**: it could not be judged. The three add up to Hits | Refine these first: a change here touches the most decisions |
| **Blocking most** | Rules by **Blocked**: the runs in which it, or one of its sub-rules, was the first failed `RESTRICT` and decided the set. **Blocked share** is Blocked out of Hits | The rules a person meets as "no". Check each still says no for the right reason |
| **Sub-rules failing most** | Under each rule, the sub-rule most often the first not to pass (each run records only the first, on purpose, so a later one can fail more often than it shows here): **How it missed** (failed or dropped out), its **Misses**, their **Share of runs** (out of its rule's Passed, the runs its sub-rules ran in), and **All misses under the rule** | Where to look first when a rule misbehaves: then read your log's line for the rule, at the hit's time, for the detail |
| **Slowest** | Rules by **Average time**, a rule with its sub-rules, timed by the engine that ran it (fetching data is not in it), and its **Longest** hit | Met hard and slow is the first to refine |

Under each heading the report says what its view measures and what each column counts. Each view is a card with its headline figure (how many rules were never met; the leading rule's hits, blocks, misses
or average time). Press a card and its table opens below the cards; press it again to close it. Each table names a rule
as it stands now, by its id, and lists at most 100. A column's heading sorts its table.

Give `ruleLink`, your Rule Editor page's address with `{id}` in it, and each rule's set in a table links there:
on that page, read the id from the address and, when it is a whole number above 0, mount the editor with it as its
`rule` option: the link opens the rule, its set listed.

```js
new LogicTapcraftHitsReport(root, { config, ruleLink: '/rules?rule={id}' }).mount();
```

## Your own questions

The tables are yours to query. The indexes serve a window by time, one rule over time, and one tap's rules over time.

```sql
-- Rules of one set that failed most often this week, with the sub-rule behind it
SELECT rule_id, sequence, sub_rule, sub_outcome, COUNT(*) AS n
FROM logictapcraft_rule_hits
WHERE type = 'FORM_LOAD' AND area = 'SOLAR_APPLICATION' AND hit_at > NOW() - INTERVAL 7 DAY AND outcome = 'PASS' AND sub_rule IS NOT NULL
GROUP BY rule_id, sequence, sub_rule, sub_outcome ORDER BY n DESC;

-- What a set costs your requests, by engine, in your own runtime: data sources included where PHP timed them
SELECT port, COUNT(*) AS runs, ROUND(AVG(elapsed_us)) AS avg_us, MAX(elapsed_us) AS max_us
FROM logictapcraft_rule_runs WHERE type = 'FORM_LOAD' AND area = 'SOLAR_APPLICATION' AND ran_at > NOW() - INTERVAL 1 DAY
GROUP BY port;

-- When a rule last dropped out, and in which run: its log line at that time says why
SELECT h.hit_at, h.run_id, r.port FROM logictapcraft_rule_hits h JOIN logictapcraft_rule_runs r ON r.id = h.run_id
WHERE h.rule_id = 42 AND h.outcome = 'DROPPED' ORDER BY h.hit_at DESC LIMIT 1;
```

## Your own benchmark, every day

`vendor/bin/logictapcraft-benchmark` measures the engine on your machine, on cases you hand it
([measuring what it costs](measuring-cost.md)). Rule hits measure it where it matters: in your runtime, on the data
your users send, with your own implementation around it. A run's `elapsed_us` counts what the PHP engine's caller
timed (`EvaluationController` times from before your data sources load), so your sources' cost is in it; a hit's
counts its rule alone. Read the two side by side: what Logic Tapcraft costs, and what your integration around it costs.

| Rule | Detail |
|---|---|
| The numbers differ by engine | The JS engine times a run from `evaluate()` and reads the browser's clock, which may be coarse; the PHP engine from before its data sources load. Which rules are timed, and the hits a result makes, are alike ([two engines › where the engines differ](../concepts/two-engines.md#where-the-engines-differ)) |
| What recording costs | A clock read before and after each parent rule, and per evaluation one write (a run and its hits; a browser's run first reads the rules it names); one record in 100 also clears what has aged out. Measure it on your own traffic: compare a set's `elapsed_us` with hits on to the benchmark's |
| A browser's runs | Recorded as the page sent them, labelled JSON, and only against rules of the set it names: a run naming any other rule is refused, nothing of it recorded, so no page can move another rule's numbers (one read of the rules it names). A page is the visitor's; the PHP engine's runs name the rows it evaluated and are not asked |
| The tables keep themselves | Runs older than `keepDays` are cleared on one record in 100 and before each report, a batch at a time; a run takes its hits with it, and a deleted rule takes its hits |
