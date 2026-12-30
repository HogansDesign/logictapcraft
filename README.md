# Logic Tapcraft

_Last updated: 2026-12-29 22:24:29 CST_

**Nothing stays the same. That's why we have a job.**

A rules engine for PHP and JavaScript. Tap your code once, where something gets decided.
From then on, what gets checked there is a list you can read, test, count and change.

Two packages: [Logic Tapcraft](https://github.com/HogansDesign/logictapcraft), the core, and
[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources), ready-made integrations: live public data your rules can read today.

## Give the workaround somewhere to live

The business learns something it didn't know it didn't know, and it needs an answer by Friday. So you find a workaround, because you
always do. Then it's buried in the code, and the next one goes in on top of it.

Tapcraft gives the workaround somewhere to live: out in the open, with room to say who asked and why, and a count of how often it's
used. You say yes today, and your architecture is still standing when it's time to do it right.

## Send it down the line with a smile

You know the feeling. You push the button, and all the way home you wonder: what did I forget?

The next desk knows theirs: *"Damn, this is one of Luis's. I'd better check the appraisal. He always forgets the inspector's ID."*

Tapcraft checks the list before it leaves. Luis is reminded while he can still fix it, and the next desk opens it knowing he was.

![The demo, Acme Solar's loan application: Luis, a sales agent, has just picked First Westmark Bank for Rosa Whitaker's $42,000 loan. Tapcraft's answer is up: First Westmark Bank can't be picked yet, and the application still needs someone at the borrower's work to confirm the job, and a certified appraisal, each a link to its place on the page.](docs/images/demo-form.png)

*The demo that ships: the application is the app's, the list is the rules'. Everything still needed, at once, by that lender's own settings.*

## Is it doing you any good?

[Rule Hits](docs/guides/rule-hits.md) is a plain report, kept in MySQL: how often each rule ran, passed and blocked. It never says who, only what. Step back,
and it tells you whether any of this is helping.

1. **See it.** The inspector's ID stops more applications than anything else.
2. **Do something about it.** Ask for it sooner. Change the form. Call the inspector.
3. **Look again.** Did the blocks go down? Then check your own dates: are applications getting through faster?

## What it is

> **If you stumbled in here, introduce yourself.** Take this, use it, build on it. All I ask is that you treat it as a
> relay and not a race: if you get ahead, reach back and bring the rest of us along.
> [Come say hello](https://github.com/HogansDesign/logictapcraft/discussions).

**It comes as two packages:**

| | What it is |
|---|---|
| **[Logic Tapcraft](https://github.com/HogansDesign/logictapcraft)** | **The core.** The rules engine, in PHP and JavaScript, with its Rule Editor and Practice Lane |
| **[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources)** | **Ready-made integrations.** Live public data your rules can read today: weather alerts, drug shortages, car recalls, exchange rates, respiratory illness, exploited software. Free, with no key. Use one as it is, extend it, or copy it to build your own ([see them all](docs/reference/data-sources.md#ready-to-tap-the-tapcraft-sources)) |

Your app asks once, at a point in its execution it chooses (*is this ready for the next desk?* is one
such question). The rules for that point answer, in sequence, over the data your data sources supply:
block, warn or proceed, and the reactions that follow (a field locked, a warning shown, a handler of
yours called, which can reach any system you connect). The rules are configuration, stored in a database or in files: once your app asks at a
point, changing what it checks is not a code change. Who may change which rule is yours to decide
([keep your rules in check](docs/concepts/when-not-to-use.md#keep-your-rules-in-check)).

| | |
|---|---|
| **The answer explains itself** | Every result lists each rule's outcome and names the rule that decided; a rule that could not be evaluated is named, never silent, and lets the work go on, so one broken rule never stops everyone. In the browser, the DevLogger shows the run step by step |
| **An editor and a place to practise** | The Rule Editor, starter code you take and adapt, and the Practice Lane, where you import a copy of a rule, run it in both engines on data of your own, and export it back |
| **Two engines, one verdict** | PHP on the server, JavaScript in the browser or on your Node server, in one package. Both read a rule by one contract, refuse a malformed one in the same words, and pass one shared set of cases before every release |

Each evaluation of a tap is one synchronous pass over one snapshot of data, with no chaining inside it and a fixed set
of verdicts; how far it reaches is your data sources' and handlers'. It is not a workflow engine, feature
flags, access control or a no-code platform: see [*When not to use Logic Tapcraft*](docs/concepts/when-not-to-use.md),
and [*Logic Tapcraft and Its Neighbours*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/neighbours.md)
for the tools you may be weighing. What a decision costs, measured, is [*What It Costs*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/cost.md).

## Don't take our word for it

You are being asked to trust software from someone who isn't on your payroll. So check:

| | |
|---|---|
| **Almost nothing comes with it** | PHP and two small published standards. No framework underneath, so no framework's upgrade ever reaches you through us |
| **Two engines, checking each other** | PHP and JavaScript run the same cases, and their answers are compared to the byte. Every test passes before a change goes in |
| **We scan what we build with** | Our whole stack is held to the US government's list of flaws attackers are using, by Tapcraft's own rules. The list is free, and [you can run the same check on yours](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/known-exploited.md) |

The numbers, our versions and how to check each one: [*Don't Take Our Word for It*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/trust.md).

## Start small

Maybe all you ever build is one checklist between two departments that were tired of each other. If that helps your business,
you're a hero. It's free, and it's an easy place to start.

## Try it

Install it from Packagist (`@beta`, because it is a beta) and run the demo in your terminal:

```bash
composer require "hogansdesign/logictapcraft:^0.2@beta"
vendor/bin/logictapcraft-demo
```

Or see it in a browser: start this, then open <http://127.0.0.1:8787/logictapcraft/demo/>.

```bash
php -S 127.0.0.1:8787 vendor/hogansdesign/logictapcraft/bin/demo-router.php
```

The ready-made integrations, if you want them:

```bash
composer require "hogansdesign/logictapcraft-sources:^0.2@beta"
```

PHP 8.4 or later and nothing else: no PHP extension (`pdo_mysql` only for the MySQL rule store), web server, database, Node or npm. Its dependencies are two interface-only standards, `psr/log` (PSR-3) and `psr/simple-cache` (PSR-16).

**On Node, with no PHP at all?** The JavaScript engine runs there as it is: no dependencies, no build step, nothing from the npm registry: `npm install --ignore-scripts github:HogansDesign/logictapcraft` takes it from GitHub. We test it there, every shared case,
and its example runs in a container that can reach nothing. Take it, lock it in the same box, and see:
[**Getting Started: Node.js**](docs/getting-started/node.md).

## Getting Started

In the Tapcraft documentation, which ships in the package's [`docs/`](docs/) (start at [its index](docs/README.md)):

- [**Getting Started: PHP**](docs/getting-started/php.md): evaluate a rule on the server, then one on live public data
- [**Getting Started: JavaScript**](docs/getting-started/js.md): evaluate in the browser, with reactions
- [**Getting Started: Node.js**](docs/getting-started/node.md): evaluate on a Node server, with no PHP
- [**Tapcraft and Python**](docs/guides/python.md): let a rule read your model's answer, or ask from your own code
- [**Be careful: this is real power**](docs/concepts/real-power.md): read it before your first rule goes live

## What's in the package

| Folder | What it is |
|---|---|
| [`src/`](src/) | The PHP engine (`LogicTapcraft\`): the stable API, including two rule stores (`Repositories/RuleRepository` on MySQL, `Repositories/JsonFileRuleRepository` on one JSON file), the PHP configuration (`Config/`) and framework-free controllers for `POST /evaluate` and the Rule Editor (`Controllers/`) |
| [`backend/`](backend/) | Starter code that obeys your PHP configuration (`LogicTapcraft\Backend\`): it answers every address the Rule Editor, the Practice Lane and the browser ask, opens the stores and the cache the config names, and writes the log to files ([the backend](docs/reference/php-config.md#the-backend)) |
| [`public/`](public/) | Everything a browser loads; serve it at `/logictapcraft/`: the JS engine (`js/`), the HTTP transport for data sources and Tap Rules (`transport/`), the Rule Editor page and the Practice Lane (`editor/`, starter code), the theme and the read-only field styles (`css/`, starter code), the demo (`demo/`), its loan application among it |
| [`database/mysql/`](database/mysql/) | Starter SQL: the rule tables and the operator catalog, no rules. For a new, empty database only |
| [`database/operators.json`](database/operators.json) | The operator catalog for the file store: the schema file's, row for row, each operator's `arguments` (its grammar, as data) included |
| [`bin/`](bin/) | `logictapcraft-demo` (headless demo), `logictapcraft-cases` (your rules' cases, checked with PHP alone), `logictapcraft-benchmark` (what it costs on your machine, with PHP alone), `demo-router.php` (browser demo) |
| [`docs/`](docs/) | The documentation: for IT and developers (install, wire, configure, run) and for rule authors |
| [`CHANGELOG.md`](CHANGELOG.md) | Every change you would notice, newest first, by version |
| `coverage/TEST-SUMMARY.md` | Which of the package's own tests this copy passed before it was built: a release names its version and commit. The suites and any coverage report stay in the source repository; to see your installation work, run `vendor/bin/logictapcraft-demo` |
| [`testing/data-source/`](testing/data-source/) | The data source check (`LogicTapcraft\Testing\DataSource\`): the contract a data source of yours is held to, and an example to copy with its fixture, contract test and unit test ([its README](testing/data-source/README.md)) |
| [`templates/`](templates/) | A blank rule definition and its description (`rule_definition.json`, `rule_description.md`), the JS engine's configuration sample (`logictapcraft.config.js.dist`: log levels and the backend's `endpoints`, one copy per environment), the PHP one (`logictapcraft.config.php.dist`: the stores, the parts on or off, the cache and the log; all in files as it ships), and the HTTP API as an OpenAPI 3.1 spec (`openapi.json`) |

## Maintenance

A small core, maintained as PHP and JavaScript move on, and starter code given freely; no dependencies
but the languages; a security issue reported privately, through the repository's **Security** tab or to
security@hogansdesign.net ([`SECURITY.md`](SECURITY.md)); a question, in
[Discussions](https://github.com/HogansDesign/logictapcraft/discussions) or to support@hogansdesign.net; a contribution, as
`CONTRIBUTING.md` in the Tapcraft repository on GitHub says. See
[*What Is Promised*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/maintenance.md), and which parts are
starter code, yours once copied, in [*Maintenance*](docs/concepts/maintenance.md).

## License

Copyright 2026 James F. Hogan, Jr. Licensed under the [Apache License, Version 2.0](LICENSE); see
also [`NOTICE`](NOTICE). Every source file opens with the same two lines:

```text
SPDX-License-Identifier: Apache-2.0
Copyright 2026 James F. Hogan, Jr.
```

The license grants no right to the Tapcraft or HogansDesign names (its section 6).
