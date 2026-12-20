# Changelog

Every change to this package an adopter would notice, newest first. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versions follow
[Semantic Versioning](https://semver.org/spec/v2.0.0.html): below 1.0, any release may change what you
rely on, and says so here.

## [Unreleased]

## [0.1.0-beta.5] - 2026-12-20

### Added

- **A rule can read a service outside your organization without waiting on it.** `LogicTapcraft\DataSources\Common` holds the
  pieces: a timer downloads through your `Feed`, the `Refresher` checks the answer and keeps it in your own cache, and your
  `ShelvedSource` answers the tap from that copy, saying when it is stale. A provider that keeps failing is left alone for a
  while, and its last good copy stands until it is too old. You write two small classes; the package makes no outside call
  of its own. *Data Sources*, under *A source on someone else's service*, shows how.
- **A cache that needs no server:** `LogicTapcraft\DataSources\FileCache` is a PSR-16 cache kept as files in a folder you
  name, so a source on someone else's service, or the rule cache, works without Redis. It is for one machine, or servers
  that share a disk. Keep the folder where your web server never serves it. *PHP Configuration*, under *A cache kept as
  files*, has the rest.
- **The adopter kit checks a source on someone else's service:** extend `ShelvedSourceContractTestCase`. Its worked example,
  `testing/Examples/OfficeClosureSource.php`, is one to copy.
- **A page of cautions, *Be Careful: This Is Real Power*:** how far a mistaken rule reaches, how a stopping rule can let
  work through without a word, and what to check before you switch one on. It says two things the docs did not: a `call`
  fires on its own rule's outcome even when another rule restricts, and an `exists` rule drops out with the rest when its
  source is down.
- **What fails open, what fails closed, and why,** in *Results and Failure Semantics*, with the three tests that make a tap of
  yours fail closed: no rule stopped it, every rule could be checked, and there was at least one.

### Changed

- **The operators page says to send a zip code as text,** as any code that can start with a zero: cast to a number, `02134`
  is `2134` and matches nothing.

## [0.1.0-beta.4] - 2026-12-18

### Changed

- **SwitchCraft is now Logic Tapcraft**, Tapcraft for short, and `LogicTapcraft` in code. The name changes everywhere;
  what a rule means and how it decides do not. The package is `hogansdesign/logictapcraft`, and nothing more is released
  as `hogansdesign/switchcraft`. To move from an earlier beta:
  - **Composer:** `composer remove hogansdesign/switchcraft`, then `composer require hogansdesign/logictapcraft:^0.1@beta`.
  - **PHP:** the namespace `SwitchCraft\` is `LogicTapcraft\`, and the classes that held the name follow it
    (`SwitchCraftService` is `LogicTapcraftService`).
  - **JavaScript:** `switchcraft.js` is `logictapcraft.js`, `createSwitchCraft` is `createLogicTapcraft`, and every other
    export that held the name follows it.
  - **Config, CSS and commands:** `switchcraft.config.php` and `switchcraft.config.js` are `logictapcraft.config.*`,
    `SWITCHCRAFT_DB_USER` and `SWITCHCRAFT_DB_PASSWORD` are `LOGICTAPCRAFT_DB_*`, the stylesheets and classes named
    `switchcraft…` are `logictapcraft…` (the short prefixes too: `sc-` is `ltc-`, `scd-` is `ltcd-`), and the three
    commands are `logictapcraft-demo`, `-cases` and `-benchmark`.
  - **MySQL:** every `switchcraft_*` table, function, procedure and trigger is `logictapcraft_*`. The schema file drops and
    creates its own: export your rules first, build the new schema, then import them.
  - **The reserved sets** start `LTC_` where they started `SC_`.
  - **Your cache** needs nothing: its keys have new names, so the first request of each fills it again.
- **A rule set is now called Tap Rules.** A tap is the place in your code that calls `evaluate(type, area)`; its Tap Rules
  are the rules of that type and area. How they are stored, matched and decided is unchanged. The names that move:
  - **PHP:** `RuleSourceInterface::ruleSet()` is `tapRules()`, so a rule store of your own renames that method;
    `Services::ruleSets()` is `tapRules()`, `RuleSetController` is `TapRulesController`, and `RuleSetCache` is `TapRulesCache`.
    `LogicTapcraftService`'s argument `$ruleSet` is `$tapRules`, if you pass it by name.
  - **JavaScript:** `RuleManager.getRuleSet()` is `getTapRules()`, `evaluateRuleSet()` is `evaluateTapRules()`, and the config's
    `endpoints.ruleSet` is `endpoints.tapRules`. A transport of your own answers the action `get_tap_rules`, where it
    answered `get_rule_set`.
  - **HTTP:** `POST /rule-set` is `POST /tap-rules`, its body and answer unchanged.
  - **A page module's `module.json`:** `ruleset` is `tap`.
  - **What you read:** a pass says `These Tap Rules Passed.` where it said `This rule set Passed.`, and the log says
    `Tap Rules evaluated.` where it said `Rule set evaluated.`: change any alert or test that matches the old words, and
    record your rule cases' results again.

## [0.1.0-beta.3] - 2026-12-17

### Changed

- **The package's keywords say what it is.** On Packagist it is listed under `rules-engine`, `rule-engine`,
  `business-rules`, `decision-engine`, `rules`, `rule-editor` and `javascript`; `workflow`, `automation`,
  `validation`, `hooks` and `extensibility` are gone, since SwitchCraft is none of a workflow engine, an automation
  tool or an input validator.

## [0.1.0-beta.2] - 2026-12-17

### Added

- **SwitchCraft's first public release, a beta.** Tap any execution path once; then change its rules without a
  release: what they read, what they decide, what they set in motion. Everything below is new to you: nothing earlier
  was published. Below 1.0 any release may still change what you rely on, and says so here.
- **Two engines, one verdict:** the PHP engine (`SwitchCraft\`, PHP 8.4 or later) on the server and the JavaScript
  engine (`public/js/`) in the browser. Both read a rule by one contract, refuse a malformed one in the same words and
  reach the same verdict on the same rules and data; where the languages make that impossible, the docs say so, port
  by port (*Two Engines, One Verdict*).
- **Rules as configuration:** block, warn or proceed, evaluated in sequence over the data your data sources supply
  (`DataSourceInterface`), kept in MySQL (`RuleRepository`) or in one JSON file (`JsonFileRuleRepository`). Every
  result lists each rule's outcome and names the rule that decided; a rule that could not be evaluated is named in
  `engine_error`, never silent.
- **Reactions:** what an outcome does beyond the verdict. On the page, `readonly`, `hide`, `remove` and `script`; on
  the server, `call`, which hands the reaction to handlers of yours by name.
- **Starter code, yours to take and adapt:** the Rule Editor and its Practice Lane (import a copy of a rule, run it
  in both engines on data of your own, export it back), framework-free controllers for `POST /evaluate` and rule
  administration, the HTTP transport, the theme, the demo's Time Off Request form, the MySQL schema and operator
  catalog, the configuration samples, the HTTP API as an OpenAPI 3.1 spec, and worked rules.
- **The adopter kit** (`testing/`, `public/testing/`): checks you run on your own code. Your data sources, rule store
  and wiring held to their contracts in PHPUnit, and your rules held to the cases you write for them, in PHP and in
  the browser.
- **With PHP alone:** `vendor/bin/switchcraft-demo` (the demo, headless), `switchcraft-cases` (your rules' cases) and
  `switchcraft-benchmark` (what a decision costs on your machine); `bin/demo-router.php` serves the demo to a browser.
- **The documentation**, in `docs/`: Getting Started for PHP and for JavaScript, then the concepts, the reference and
  the guides, for developers and for rule authors.

[Unreleased]: https://github.com/HogansDesign/logictapcraft/compare/v0.1.0-beta.5...HEAD
[0.1.0-beta.5]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.5
[0.1.0-beta.4]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.4
[0.1.0-beta.3]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.3
[0.1.0-beta.2]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.2
