<!-- audience: adopter, author · depth: start -->
<!-- summary: The index: where to start, the guides and the reference, and the docs by task -->
# Logic Tapcraft Documentation

_Last updated: 2026-12-29 22:24:29 CST_

**Nothing stays the same. That's why we have a job.** Tap your code once, where something gets decided. From then on, what gets checked there is a list you can read, test, count and change.

**It comes as two packages:**

| | What it is |
|---|---|
| **[Logic Tapcraft](https://github.com/HogansDesign/logictapcraft)** | **The core.** The rules engine, in PHP and JavaScript, with its Rule Editor and Practice Lane |
| **[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources)** | **Ready-made integrations.** Live public data your rules can read today: weather alerts, drug shortages, car recalls, exchange rates, respiratory illness, exploited software. Free, with no key. Use one as it is, extend it, or copy it to build your own ([see them all](reference/data-sources.md#ready-to-tap-the-tapcraft-sources)) |

The rules are configuration: run at the point the host tapped, and answered with the name of the rule that decided and why. Both
engines share one rule contract. Start with the [overview](concepts/overview.md), then [Getting Started](getting-started/php.md).

> The examples in these docs are illustrations of how a host shapes its data. They are not part of
> the engine.

<!-- index -->

## Start here

| Page | What it holds | For |
|---|---|---|
| [Logic Tapcraft — Overview](concepts/overview.md) | What Tapcraft is, its two packages, what it is for, what sets it apart, who does what, its principles, the two ports | adopter, author |
| [Be Careful: This Is Real Power](concepts/real-power.md) | How far a mistaken rule reaches, how a stopping rule lets work through, and the habits that prevent both | adopter, author |
| [Getting Started: PHP](getting-started/php.md) | Install, both demos, a first rule, a rule on live public data, wiring it in, ready-made and starter code | adopter |
| [Getting Started: JavaScript](getting-started/js.md) | Serve `public/`, a first rule in the browser, wire it into a page, the Rule Editor | adopter |
| [Getting Started: Node.js](getting-started/node.md) | The JavaScript engine on a Node server: get it without PHP, a first decision, a new engine for each request | adopter |
| [Integrating a Host](guides/integrating-a-host.md) | Wired areas, building the context, calling the engine, acting on and reporting the result | adopter |
| [Rule Authoring](guides/rule-authoring.md) | Does it belong in a rule, stating it, the syntax and its mistakes, silent ones too, severity, a test run | adopter, author |

## Guides

| Page | What it holds | For |
|---|---|---|
| [Accessibility](guides/accessibility.md) | What the shipped screens do for a screen reader and a keyboard, the few settings that keep it so, and what stays yours | adopter, author |
| [Delivering Rules](guides/delivering-rules.md) | Changing rules safely: switched off until ready, tried in the Practice Lane, deployed when you say, kept by export | adopter, author |
| [DevLogger: reading an evaluation run](guides/dev-logger.md) | The JS port's console log: levels, a test run, reading a run, capture, a host's own logger | adopter, author |
| [Diagnostics](guides/diagnostics.md) | Why a rule didn't fire: configuration hazards, caches, comparing environments | adopter, author |
| [Evaluation Model](concepts/evaluation-model.md) | Tap Rules, parent and sub-rules and reactions, gates, missing and empty fields, what a rule can express | adopter, author |
| [Extending the Engine](guides/extending-the-engine.md) | Adding a data source or a derived key, and when not to extend | adopter |
| [Logic Tapcraft and Python](guides/python.md) | Your model as a data source, asking Tapcraft from Python, and a start on an engine of your own | adopter |
| [Maintenance](concepts/maintenance.md) | Which parts are maintained and which are starter code, yours once copied, and where to report an issue | adopter |
| [Measuring What It Costs](guides/measuring-cost.md) | What Tapcraft costs on your machine: deciding on your own rules and the file store, measured with PHP alone | adopter |
| [Rule Hits](guides/rule-hits.md) | What each rule does at runtime: switch rule hits on, read the report, ask the tables your own questions | adopter |
| [Rule Manager](guides/rule-manager.md) | The Rule Editor as shipped: its features, deploying, export and import, sequences, validation on save | adopter |
| [Testing Rules](guides/testing-rules.md) | Console runs, and scenarios kept as cases your CI runs end to end on the whole set, in both engines | adopter, author |
| [Testing Your Implementation](guides/testing-your-implementation.md) | Your data source tested: a fixture, a contract test and a unit test, with an example to copy | adopter |
| [The Practice Lane](guides/practice-lane.md) | Try a rule before it is real: import a copy, change it, and run it in both engines on your own data | adopter, author |
| [Theming](guides/theming.md) | The palette and its tokens: the look of every screen the package ships, and blending it into yours | adopter |
| [Two Engines, One Verdict](concepts/two-engines.md) | How both engines reach the same verdict, the semantics they share, where they differ, why a bad rule is refused | adopter, author |
| [When Not to Use Logic Tapcraft](concepts/when-not-to-use.md) | The narrow job Tapcraft does, when logic belongs in code instead, and the tools it is not | adopter, author |

## Reference

| Page | What it holds | For |
|---|---|---|
| [Data Sources](reference/data-sources.md) | The sources ready to tap, a source is JSON, one that can't be had, paths, kinds, the loader's backend contract | adopter, author |
| [Glossary](concepts/glossary.md) | The terms, defined once | adopter, author |
| [HTTP API](reference/http-api.md) | The Rule Editor's routes, the data and tap-rules endpoints, evaluation, rule administration, the OpenAPI spec | adopter |
| [JavaScript Engine](reference/js-engine.md) | `createLogicTapcraft`, its configuration and transport, `Rule`, `RuleManager`, `DataLoader`, rules from a file | adopter |
| [Operators](reference/operators.md) | The catalog, criteria notation, text and data, ranges, sets, numbers, regex, dates, bounds | adopter, author |
| [PHP Configuration](reference/php-config.md) | The PHP configuration: its keys, the parts on or off, debug, access, the rule store, the cache, the log, rule hits | adopter |
| [PHP Engine](reference/php-engine.md) | Structure, the rule stores and the rule cache, `DataSourceInterface`, exceptions, server-side evaluation | adopter |
| [Reactions](reference/reactions.md) | `readonly`, `hide`, `remove`, `script` and `call`: who writes them, their structure, limits | adopter, author |
| [Results and Failure Semantics](reference/results-and-failure-semantics.md) | The result shape, `engine_error`, what fails open or closed and why, and what a caller must do | adopter, author |
| [Rule Schema](reference/rule-schema.md) | The stored row, the operator catalog, the triggers, the rule hits tables, the schema file, `rule_definition.json` | adopter, author |
| [The Engine Contract](reference/engine-contract.md) | Building an engine in another language: its job, what it can reach, the order of its checks, when it is done | adopter |

<!-- /index -->

## By task

| I want to… | Read |
|---|---|
| Decide whether Tapcraft fits | [When not to use Tapcraft](concepts/when-not-to-use.md) · [Two engines, one verdict](concepts/two-engines.md) · [What is promised](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/maintenance.md) |
| Check what I would be trusting: what it depends on, how it is tested | [Don't take our word for it](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/trust.md) |
| Compare it with a tool I am weighing (a PHP rules engine, JsonLogic, json-rules-engine, Drools…) | [Logic Tapcraft and its neighbours](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/neighbours.md) |
| Run the same rules in the browser and on the server | [Two engines, one verdict](concepts/two-engines.md) → [Getting Started: JavaScript](getting-started/js.md) |
| Install it and try it | [Getting Started: PHP](getting-started/php.md) · [JavaScript](getting-started/js.md) · [Node.js](getting-started/node.md) |
| Run it on a Node server, with no PHP | [Getting Started: Node.js](getting-started/node.md) |
| Use it with Python, or put a model's answer behind a rule | [Tapcraft and Python](guides/python.md) |
| Build an engine in another language | [The engine contract](reference/engine-contract.md) |
| Say where the rules and the data files are | [PHP configuration](reference/php-config.md) · [JS configuration](reference/js-engine.md#tapcraft-configuration) |
| Understand how a rule decides | [Evaluation model](concepts/evaluation-model.md) |
| Look up a column, an operator, a reaction or a term | [Rule schema](reference/rule-schema.md) · [Operators](reference/operators.md) · [Reactions](reference/reactions.md) · [Glossary](concepts/glossary.md) |
| Use a ready-made integration: weather, drug shortages, recalls, exchange rates, illness, exploited software | [The Tapcraft Sources](reference/data-sources.md#ready-to-tap-the-tapcraft-sources) → [try one on live data](getting-started/php.md#4-let-a-rule-read-the-real-world) |
| Give the rules data of my own | [Data sources](reference/data-sources.md) |
| Run it on the server, or over HTTP | [PHP engine](reference/php-engine.md) · [HTTP API](reference/http-api.md) |
| Test my rules, or my data source and backend | [Testing rules](guides/testing-rules.md) · [Testing your implementation](guides/testing-your-implementation.md) |
| Know what can go wrong before a rule goes live | [Be careful: this is real power](concepts/real-power.md) |
| Write a rule | [Rule authoring](guides/rule-authoring.md) → [templates](../templates/) → [rules to start from](https://github.com/HogansDesign/logictapcraft-sources#the-sources) |
| Ship a rule | [Delivering rules](guides/delivering-rules.md) → [Rule Manager](guides/rule-manager.md) |
| Try a rule before it is real | [The Practice Lane](guides/practice-lane.md): import a copy of a rule, change it, and run it in both engines on your own data |
| Call Tapcraft from my app | [Integrating a host](guides/integrating-a-host.md) → [results](reference/results-and-failure-semantics.md) |
| Find out why a rule didn't fire | [DevLogger](guides/dev-logger.md) (a run in the browser) → [Diagnostics](guides/diagnostics.md) |
| Add a data source | [Extending the engine](guides/extending-the-engine.md) |
| Make the editor, the Practice Lane and the demo look like my app | [Theming](guides/theming.md): set a few tokens, or take the stripe away |
| See it work, or show someone | The demo: `vendor/bin/logictapcraft-demo`, or `php -S 127.0.0.1:8787 …/bin/demo-router.php` ([Getting Started: PHP](getting-started/php.md#2-try-it)) |
