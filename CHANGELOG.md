# Changelog

Every change to this package an adopter would notice, newest first. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versions follow
[Semantic Versioning](https://semver.org/spec/v2.0.0.html): below 1.0, any release may change what you
rely on, and says so here.

## [Unreleased]

## [0.2.0-beta.4] - 2026-12-23

### Changed

- **Questions have a place of their own:** Tapcraft's Discussions on GitHub, for both packages, or support@hogansdesign.net as before. The
  README opens with a welcome that leads there, and an issue is for a bug, an operator you'd like or an idea.

### Fixed

- **A `regex` whose class opens with `.`, `:` or `=`, and closes with it too, decides in PHP as it does in the browser:** `[.,.]` or `[:;:]`
  dropped its rule on the server, so a `RESTRICT` there blocked nothing.
- **One key that starts with the NUL character no longer switches off every rule on the server.** Its data source alone is refused, in both
  engines, `has a key that starts with NUL`; the rules that read it drop out, and the rest still apply.
- **The data sources page says how the browser reads a source kept fresh by a timer:** load it with `{cache: false}`, or a page left open keeps its first answer.
- **A slow save in the Rule Editor no longer closes another rule's form, its edits lost.** Until a save or a delete is answered, the open
  rule is held as it was sent and no other opens.
- **The first press of Save (or Enter) after typing a sequence in the Rule Editor saves.** The form was redrawn under the press, which did
  nothing and said nothing.
- **Two switches pressed quickly on one rule are both kept.** The second put the first back, and both said "switched on".
- **The Practice Lane's DataSource Editor saves to what it opened on.** Personal data could be saved into a sandbox that opened behind it.
- **An import into the Practice Lane takes a field named with a number** (`order.items.0`) its data source already holds: it answered `500`.

## [0.2.0-beta.3] - 2026-12-21

### Changed

- **No change to the package since 0.2.0-beta.2,** which was never published: this is the first release with what it lists.

## [0.2.0-beta.2] - 2026-12-21

### Added

- **Getting Started has a rule on live public data** (`docs/getting-started/php.md`, step 4): add the free Tapcraft Sources, and a rule
  decides on this week's flu figures for your state.
- **The docs show the screens** (`docs/images/`): the demo in the README and the overview, the rules in Rule Manager, the Practice
  Lane after a run, a data source beside the JSON it is, and the Rule Hits report. Each is described in words too. Five small files, about
  420 KB in all, come with the package.

### Changed

- **The README and the docs open with the two packages:** Logic Tapcraft, the core, and Tapcraft Sources, its ready-made integrations.
- **The docs say up front what your rules can read:** the overview's *What it is for* starts from forms you already have; it, Getting Started and the README name the six Tapcraft Sources, and
  the data sources page opens with them: the path a rule reads, who publishes it, its worked rules and its page.
- **Data sources: the short way to read someone else's service** (`docs/reference/data-sources.md`): when one person can wait once, a plain
  `DataSourceInterface` makes the call and your cache answers everyone after, with no feed and no timer. It says what that costs when the
  provider is down.

### Fixed

- **Rule Hits and the Rule Editor zoomed to 400%, or on a narrow screen** (`public/editor/editor.css`): an open Rule Hits view no longer
  makes the whole page scroll sideways, only its table; a reaction's fields stand one under the other, so what is chosen in each can
  be read; the field you move to by keyboard stops clear of the bar that holds **Save**, never behind it; and a button that reads as
  a link (**Open a larger editor**) is 24 pixels tall. If you keep your own copy of the stylesheet, take these with it.

## [0.2.0-beta.1] - 2026-12-21

### Added

- **Each rule's DEBUG line carries its message:** `Rule evaluated:` and `sub_rule evaluated:` add `message`, the text the rule's
  outcome shows (its `warn` on a `WARN` branch, else its `pass` or `fail`), so the log says in words what each rule decided. The same
  in both engines.
- **The demo shows what happened under the hood:** a card of its own, *Under the hood: the engine's log*, holds every line of the last
  run, DEBUG included, each rule's line a sentence with its message and its detail a click away. The demo turns the engine's `debug`
  on for it unless your configuration sets `debug: false`. *What was processed* now names each warning by its rule and its words.
- **The DEBUG line of each rule says what it checked, in words, and what its references read:** `Rule evaluated:` and
  `sub_rule evaluated:` add `checked` (`request.days num_<= [10]`, as Run it writes it) and, when the criteria hold a `{{ }}`
  reference, `references`, the value behind each. The same in both engines.
- **Run it says why a run stopped:** under *Stopped by rule 1.1*, what that rule checked (`request.note exists`) and what
  it read in the data the run was given (`request.note: not in the data`); each line of what ran says the same of its rule.
- **`ShelvedSourceBase::shelf()`:** a source names the Shelf it reads, so a refresh fills that very Shelf and the two can never be
  wired to different caches.
- **Rule Manager offers Deploy for the set a rule left:** after a delete, or a save that moves a rule to another set, the set it
  left is named over the list with its own **Deploy**: it was read as it was kept, with no form open to deploy it from.
- **`ShelvedSourceBase`, for a source on someone else's service** (`DataSources\Common`): extend it, and write only what is your
  source's own. It gives `tuning()` from five constants of your class, the cache key, and `fromShelf()`, which reads your copies and
  says how old the oldest is (`updated_at`, `is_stale`). A `ShelvedSource` written without it works as before.
- **The Practice Lane's Refresh** (`refresh`, an address with a `{name}` slot): when a Tapcraft Source has no copy to read, a
  **Refresh** button beside the picker asks your host for a new one, then opens the sandbox or imports again. Its `503` now names the
  source and its provider, and says to refresh it, never "try again later": waiting never brought a copy.
- **The docs point to data sources that are ready to use.** Tapcraft Sources (`hogansdesign/logictapcraft-sources`) is a free
  package of its own that reads US weather alerts, drug shortages, car recalls, and the software flaws attackers are using.
  *Data Sources*, under *A source on someone else's service*, says how to install it, and Composer now suggests it.
- **A Tapcraft Source is ready to tap from the Practice Lane** (`LogicTapcraft\DataSources\TapcraftSourceInterface`): a data
  source that implements it names its provider, its worked rules, what to ask it for and the sample its rules read beside it.
  Give `PracticeController` your `DataSourceService`, and the lane's `GET {practice}/sources` lists each one you registered;
  `POST {practice}/source` imports its worked rules as copies, switched on, with a sample of what it answers now, or nothing
  when it can't be read just then. Opt-in: with no such source registered, nothing changes. `DataSourceService::tapcraftSources()`
  lists them, and `RuleCases::rules()` reads a set's rules from a rules folder.
- **The adopter kit checks a Tapcraft Source:** extend `TapcraftSourceContractTestCase`. It holds that the source names its
  provider, that its worked rules are a whole rules folder, that its sample key is one it accepts, and that its sample feeds every
  worked rule, so none drops out for want of data and every path a rule reads is there, a sub-rule behind a gate included.
- **The Practice Lane's sandbox:** give `PracticeController` a cache too (`FileCache`, or your Redis), and the demo's and each
  Tapcraft Source's worked rules open in a sandbox instead of being imported: read only, on a fresh read of the source, for this
  tab alone, its data the student's to change and run. *Reset sandbox* starts it fresh; *Transfer a copy* puts the rules and the
  data into the practice store, all or nothing: each rule replaces the copy already at its place in its set, never a duplicate,
  and a refusal or a failure puts everything back as it was. The OpenAPI spec lists the new routes (`sources`, `source` and the
  four `sandbox` routes) and their reasons. *Rules from* then opens on *Personal*: the
  practice store's rules, shared, and the student's own data. Without a cache, the lane imports as before. *The Practice Lane*, under *The sandbox*.

### Changed

- **Install 0.2 with `^0.2@beta`:** `composer require "hogansdesign/logictapcraft:^0.2@beta"`. A project that asks for `^0.1@beta`
  stays on 0.1 until you raise it: 0.2 changes what a data source can implement, so Composer never moves you across on its own.
- **The Practice Lane's Rule Editor opens folded when the lane holds no rules,** and open when it holds some; the empty lane's
  note says to open it to add a rule.
- **The README opens with the one sentence that says what Tapcraft is**, without the old tagline above it.
- **The docs say where your CSRF token goes:** Tapcraft has no CSRF layer of its own; pass yours in `fetchOptions` headers, and
  the editor and the Practice Lane send it with every request (*Integrating a Host*, the Practice Lane's options).
- **The Practice Lane's *Import the demo rules* is now *Rules from*:** a choice of the demo's and each Tapcraft Source's worked
  rules your host offers, by its provider, and *Import them*, at the left of its header; *Import a rule* sits at the far right. With no Tapcraft Source registered it offers the demo alone, as before;
  `demoLabel` names that choice.
- **The adopter kit's rule hits check records a page's run, and may now fail a recorder it passed:** `RuleHitsContractTestCase` gains `aPagesRunOfItsOwnSetsRulesIsRecorded`
  (a browser run of its own set's rules is recorded, never refused) and `withNoRunNothingIsCountedAndNoRecordingIsSaid`, and its
  `recording_since` must be the oldest run's time. A recorder that refused every page's run passed it before, and lost every hit
  the browser engine records.
- **The rule hits purge clears at most 1,000 runs at a time** (`RuleHitsInterface::PURGE_BATCH`, from 5,000), so a tap that
  pays for it after a shortened keep waits far less; a backlog clears over the next purges.
- **The log line for rules that could not be put back is now `LogicTapcraft practice could not put its rules back.`** (it was
  `… practice import could not take back its rules.`): a Transfer a copy writes it as well as an import. Update an alert that
  matches the old text.

### Fixed

- **The Tapcraft Source check passes a source whose `sample()` adds nothing** (`TapcraftSourceContractTestCase`): an empty
  sample is data too, and PHPUnit called the test risky, with no assertion made.
- **An import whose data would make the student's data source too large is refused, `422`, before any rule is saved.** It was
  answered `500` once every rule had been saved, and then taken back out.
- **The docs say what a Shelf's `timeout` bounds: each request a download makes**, never the whole download (`Tuning`, `Feed`,
  *Data Sources*). A feed of several requests takes as long as they do; set your timer's interval with that in mind.
- **`TapcraftSourceInterface::sampleKey()` is documented as what it is: a request the source accepts, one key or several.**
- **Run it never shows a result under a set or a sandbox the student has left while it ran**, and Run it is free again
  at once. With hits on, the page is told once that the host records no hits and sends no run again (the late warning
  joins the Log as it comes).
- **The Rule Hits report shows the window last chosen,** never a slower answer for an earlier one.
- **The Practice Lane's Rules from picker and the lane always agree:** a sandbox that opens after a later pick is
  left unshown, and a pick that opens none puts the picker back. *Reset sandbox* on the demo's sandbox, its rules
  unreadable, says so and gives its buttons back; a rule imported while a sandbox is open takes the lane to Personal,
  where it went.
- **A rule's criteria is measured as the store writes it:** within 65,535 bytes as typed but more as stored (a whole number
  written `1.0`, a line separator escaped) is refused, `422`, where MySQL refused it with a `500`.
- **A `readonly` reaction holds a `select`, a checkbox or a radio however its value is changed:** a tablet's own picker or
  a screen reader's adjust gesture could change one the mouse and keys could not; the change is now put back before your
  page hears of it.
- **The JS config's `endpoints.hits` holding `{` is refused in its own words** (`the one address every run is recorded at,
  with no {}`), no longer the tap rules' address's.
- **A practice rule has one owner in the file store, as in MySQL:** attaching a rule to one student's data source takes it from
  any other's. The file store listed it under both, so deleting either's data source left the two stores disagreeing.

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

[Unreleased]: https://github.com/HogansDesign/logictapcraft/compare/v0.2.0-beta.4...HEAD
[0.2.0-beta.4]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.4
[0.2.0-beta.3]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.3
[0.2.0-beta.2]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.2
[0.2.0-beta.1]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.1
[0.1.0-beta.5]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.5
[0.1.0-beta.4]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.4
[0.1.0-beta.3]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.3
[0.1.0-beta.2]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.2
