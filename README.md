# Logic Tapcraft

_Last updated: 2026-12-23 14:19:00 CST_

Tap any execution path once; then change its rules without a release: what they read, what they decide, what they set in motion.

> **If you stumbled in here, introduce yourself.** Take this, use it, build on it. All I ask is that you treat it as a
> relay and not a race: if you get ahead, reach back and bring the rest of us along.
> [Come say hello](https://github.com/HogansDesign/logictapcraft/discussions).

**It comes as two packages:**

| | What it is |
|---|---|
| **[Logic Tapcraft](https://github.com/HogansDesign/logictapcraft)** | **The core.** The rules engine, in PHP and JavaScript, with its Rule Editor and Practice Lane |
| **[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources)** | **Ready-made integrations.** Live public data your rules can read today: weather alerts, drug shortages, car recalls, exchange rates, respiratory illness, exploited software. Free, with no key. Use one as it is, extend it, or copy it to build your own ([see them all](docs/reference/data-sources.md#ready-to-tap-the-tapcraft-sources)) |

Your app asks once, at a point in its execution it chooses (*may this request move to Approved?* is one
such question). The rules for that point answer, in sequence, over the data your data sources supply:
block, warn or proceed, and the reactions that follow (a field locked, a warning shown, a handler of
yours called, which can reach any system you connect). The rules are configuration, stored in a database or in files: once your app asks at a
point, the people who own its rules change them without a release. A rules engine for PHP and
JavaScript.

![The demo's Time Off Request form: Sam Rivera asks for 6 days of vacation. Beside it, Tapcraft says the request would go through with 1 warning, longer than quick approval, because request.days is 6 and policy.review_days is 5; below that, the rules it ran.](docs/images/demo-form.png)

*The demo that ships: the form on the left is the app's, the answer on the right is the rules'. Each warning names the rule and the values behind it.*

| | |
|---|---|
| **The answer explains itself** | Every result lists each rule's outcome and names the rule that decided; a rule that could not be evaluated is named, never silent. In the browser, the DevLogger shows the run step by step |
| **An editor and a place to practise** | The Rule Editor, starter code you take and adapt, and the Practice Lane, where you import a copy of a rule, run it in both engines on data of your own, and export it back |
| **Two engines, one verdict** | PHP on the server, JavaScript in the browser, in one package. Both read a rule by one contract, refuse a malformed one in the same words, and pass one shared set of cases before every release |

Each evaluation of a tap is one synchronous pass over one snapshot of data, with no chaining inside it and a fixed set
of verdicts; how far it reaches is your data sources' and handlers'. It is not a workflow engine, feature
flags, access control or a no-code platform: see [*When not to use Logic Tapcraft*](docs/concepts/when-not-to-use.md),
and [*Logic Tapcraft and Its Neighbours*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.4/about/neighbours.md)
for the tools you may be weighing. What a decision costs, measured, is [*What It Costs*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.4/about/cost.md).

## Try it

```bash
composer require "hogansdesign/logictapcraft:^0.2@beta"                            # from Packagist; a beta, so @beta
composer require "hogansdesign/logictapcraft-sources:^0.2@beta"                    # the ready-made integrations, if you want them
vendor/bin/logictapcraft-demo                                                     # in the terminal
php -S 127.0.0.1:8787 vendor/hogansdesign/logictapcraft/bin/demo-router.php       # in a browser:
                                                                              # http://127.0.0.1:8787/logictapcraft/demo/
```

PHP 8.4 or later and nothing else: no PHP extension (`pdo_mysql` only for the MySQL rule store), web server, database, Node or npm. Its dependencies are two interface-only standards, `psr/log` (PSR-3) and `psr/simple-cache` (PSR-16).

## Getting Started

In the Tapcraft documentation, which ships in the package's [`docs/`](docs/) (start at [its index](docs/README.md)):

- [**Getting Started: PHP**](docs/getting-started/php.md): evaluate a rule on the server, then one on live public data
- [**Getting Started: JavaScript**](docs/getting-started/js.md): evaluate in the browser, with reactions

## What's in the package

| Folder | What it is |
|---|---|
| [`src/`](src/) | The PHP engine (`LogicTapcraft\`): the stable API, including two rule stores (`Repositories/RuleRepository` on MySQL, `Repositories/JsonFileRuleRepository` on one JSON file), the PHP configuration (`Config/`) and framework-free controllers for `POST /evaluate` and the Rule Editor (`Controllers/`) |
| [`public/`](public/) | Everything a browser loads; serve it at `/logictapcraft/`: the JS engine (`js/`), the HTTP transport for data sources and Tap Rules (`transport/`), the Rule Editor page and the Practice Lane (`editor/`, starter code), the theme and the read-only field styles (`css/`, starter code), the page modules (`modules/`: the demo's Time Off Request form), the demo (`demo/`) |
| [`database/mysql/`](database/mysql/) | Starter SQL: the rule tables and the operator catalog, no rules. For a new, empty database only |
| [`database/operators.json`](database/operators.json) | The operator catalog for the file store: the schema file's, row for row, each operator's `arguments` (its grammar, as data) included |
| [`bin/`](bin/) | `logictapcraft-demo` (headless demo), `logictapcraft-cases` (your rules' cases, checked with PHP alone), `logictapcraft-benchmark` (what it costs on your machine, with PHP alone), `demo-router.php` (browser demo) |
| [`docs/`](docs/) | The documentation: for IT and developers (install, wire, configure, run) and for rule authors |
| [`CHANGELOG.md`](CHANGELOG.md) | Every change you would notice, newest first, by version |
| `coverage/TEST-SUMMARY.md` | Which of the package's own tests this copy passed before it was built: a release names its version and commit. The suites and any coverage report stay in the source repository; to test your installation, run the adopter kit |
| [`testing/`](testing/) | The adopter kit (`LogicTapcraft\Testing\`): checks you run on your own code in your own PHPUnit suite. `DataSourceContractTestCase` holds a data source of yours to the contract (`CallerTrustContractTestCase`, one that checks its caller; `ShelvedSourceContractTestCase`, one that answers from a copy a timer keeps fresh; `TapcraftSourceContractTestCase`, a Tapcraft Source's worked rules and the sample they read), `RuleStoreContractTestCase` a rule store of yours to keeping a rule exactly (`RuleRepositoryContractTestCase`, one the Rule Editor writes to), `WiringContractTestCase` your config, evaluation endpoint and access control, `RuleCasesTestCase` your rules to the cases you wrote for them, on their whole sets; their worked examples hold the package's own pieces and worked rules to them. [`public/testing/`](public/testing/) holds the JavaScript side: `checkBackend()` holds your backend, through your transport, to what the JS engine reads, and `checkCases()` runs your rules' cases through the JS engine, in the browser's console or any test runner. Everything test-related, and optional: nothing else in the package uses it; [its `README.md`](testing/README.md) says what each part needs and how to run it, and [`testing/phpunit.xml.dist`](testing/phpunit.xml.dist) runs the shipped tests in place |
| [`templates/`](templates/), [`examples/`](examples/) | A blank rule definition and its description (`rule_definition.json`, `rule_description.md`), the JS engine's configuration sample (`logictapcraft.config.js.dist`: log levels and the backend's `endpoints`, one copy per environment), the PHP one (`logictapcraft.config.php.dist`: the rule store and the data-source folder), the HTTP API as an OpenAPI 3.1 spec (`openapi.json`) and worked rules |

## Maintenance

A small core, maintained as PHP and JavaScript move on, and starter code given freely; no dependencies
but the languages; a security issue reported privately, through the repository's **Security** tab or to
security@hogansdesign.net ([`SECURITY.md`](SECURITY.md)); a question, in
[Discussions](https://github.com/HogansDesign/logictapcraft/discussions) or to support@hogansdesign.net; a contribution, as
`CONTRIBUTING.md` in the Tapcraft repository on GitHub says. See
[*What Is Promised*](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.4/about/maintenance.md), and which parts are
starter code, yours once copied, in [*Maintenance*](docs/concepts/maintenance.md).

## License

Copyright 2026 James F. Hogan, Jr. Licensed under the [Apache License, Version 2.0](LICENSE); see
also [`NOTICE`](NOTICE). Every source file opens with the same two lines:

```text
SPDX-License-Identifier: Apache-2.0
Copyright 2026 James F. Hogan, Jr.
```

The license grants no right to the Tapcraft or HogansDesign names (its section 6).
