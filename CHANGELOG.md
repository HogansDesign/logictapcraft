# Changelog

Every change to this package an adopter would notice, newest first. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the versions follow
[Semantic Versioning](https://semver.org/spec/v2.0.0.html): below 1.0, any release may change what you
rely on, and says so here.

## [Unreleased]

## [0.2.0-beta.11] - 2026-12-29

### Added

- **Logic Tapcraft and Python,** a page for whoever trains models: make a model's answer a data source a rule can read, ask your rules from Python, or start an engine of your
  own from working code. With it, **the engine contract**: what an engine in any language must do, in what order, what it can reach over HTTP, and when it is done.
- **Rule Hits counts an engine of your own.** `POST /hits` takes the engine's name as `port` (`"python"`), and the report counts its runs beside PHP's and JavaScript's. A
  run with no `port` is the JavaScript engine's, as before. **With a database you already have,** let the column hold a name first:

  ```sql
  ALTER TABLE logictapcraft_rule_runs
    MODIFY `port` varchar(20) NOT NULL COMMENT 'The engine that decided: php, js, or the name an engine of your own goes by';
  ```

  Until you do, PHP's and JavaScript's runs are recorded as ever, and only another engine's is not (`503 HITS_UNAVAILABLE`).
- **The demo shows what a rule did, and what it didn't.** Everything a rule caused wears one purple badge, *Logic Tapcraft stopped this*, and nothing else does: the
  pop-up, the lender whose pick was stopped, Closing's list, the manager's dashboard. Each line of the pop-up names its rule and opens in place to what the rule
  read, compared and decided. To do the same on your own page, take `evaluation-notice.js` and its `.css`: `tapcraftBadge()` and `createRuleLines()` are new.
- **Don't take our word for it,** a section of the README and a page of its own on GitHub: what Tapcraft depends on, how it is tested, what we build it with,
  and how to check each yourself.
- **Getting Started: Node.js.** The JavaScript engine runs on a Node server as it is, with no PHP and nothing from the npm registry: how to get it, a first decision, why each
  request takes a new engine, how to run a rule's `call`, and how to try it in a container that can reach nothing.
- **Install on Node straight from GitHub:** `npm install --ignore-scripts github:HogansDesign/logictapcraft`, then `import` from `@hogansdesign/logictapcraft`. It brings the
  engine and the check for your rule cases (`@hogansdesign/logictapcraft/testing/ruleCases.js`), no other package, and no install script. It is still not on the npm registry.

### Changed

- **No `regex` pattern can run away, and both engines answer every one alike.** Both now match with a small matcher of our own in place of their language's. Before,
  some patterns we accepted could hold a browser page for minutes, and in PHP dropped their rule instead. Every pattern you could write before gives the same
  answer, but one PHP gave up on now reaches a verdict, so a `RESTRICT` that dropped out can block.
- **More patterns are accepted:** repeats that can match the same text, `.*@.*` or `\d*\d+`, were refused only because they might be slow. A repeated group with a variable
  quantifier or alternatives inside is still refused.
- **The README opens with why you might want this,** in place of what it is: the workaround that needs somewhere to live, the work sent on to the next desk, and how to tell whether
  any of it is helping.
- **The demo's first rule is one a form can't check by itself.** It asked for a phone number, which a box marked required does for free. Now a lender wants the borrower's job
  confirmed on solar over a price of its own: two of the three ask on the demo's $42,000, one doesn't, and the sales manager changes that price on the page.
- **The demo shows a rule a manager may be given.** How many days a deal may wait before the sales manager hears of it is a rule, and its number is the manager's to change, from one
  box on the dashboard. IT keeps the other seven.
- **Keep your rules in check,** a new section of *When Not to Use Logic Tapcraft*: which rules to delegate and which to keep, and what you have to hold them with, a store and an editor
  for managers alone among them.
- **The demo's form says it is one:** *DEMO* in its title, a soft caution stripe around it, and a status over the applicant's name.
- **`evaluation-notice.js` puts each message in a `.ltc-by-said` of its list item,** its rule beside it, and `ltc-notice-stopped` is gone: a pop-up's top edge is purple, not red. If you
  copied the file and style or read its `li`, look at those lines.

### Removed

- **`Run::PORTS`,** the list of the two engines that recorded. `Run::PORT` is the pattern an engine's name is held to. A recorder of your own that treats port `js` apart
  should now treat every port but `php` so: such a run was sent to you, not computed by you.
- **`Pattern::pcre()`,** which wrote a pattern for PHP's own matcher. Ask `Pattern::matches($pattern, $value)` instead.

## [0.2.0-beta.9] - 2026-12-29

### Added

- **The rule cases guide shows a whole cases file,** a rule that dropped out among its cases, so you can copy one and change it.
- **Behind the scenes, in the demo, has a fifth light: not checked.** A rule whose sub-rule dropped out was lit green, "satisfied", and a rule that dropped out
  itself said it "doesn't apply".

### Changed

- **An empty list, or a blank field, now drops an `in_set` or `not_in_set` rule out,** as a blank does for every operator but `exists` and `is_empty`. They
  used to judge one: a blank or an empty list failed `in_set` and passed `not_in_set`. **Look at your rules before you upgrade:** a `RESTRICT` with `in_set`
  that stopped the work on a blank, or on a list of what is allowed that came back `[]`, no longer does, since a rule that drops out blocks
  nothing. Add an `exists` `RESTRICT` on the field, or on the list, ahead of it. A parent or a `LOG` gate with `not_in_set` that passed on a blank drops out too, its
  sub-rules with it: a `RESTRICT` under it no longer stops the work. Ask `is_empty` in a rule of its own when a blank should open that gate.
- **A reference in a set that holds `null`, `""` or blank text drops its rule as `blank_reference`,** as every blank reference does; it was `field_not_a_set`. Change
  an alert or a rule case that names the old reason.
- **`[]`, `null` and `""` typed in a set are refused,** by the Rule Editor and the MySQL triggers alike, and a rule already stored with one drops out, named in
  `engine_error`. To ask whether a field is empty, use `is_empty`. A MySQL database already built refuses them too
  once you take these from `database/mysql/logictapcraft_mysql_schema_create.sql`, never the whole file, which drops your rules. In one `mysql` session, on each database
  that holds rules, your practice store's too:
  1. Run the file's own `SET SESSION sql_mode = …` and `SET NAMES …` lines first. Without them MySQL takes the backslashes out of the JSON in step 3, and refuses it.
  2. `DROP FUNCTION` `logictapcraft_is_kind` and `logictapcraft_criteria_problem`, then run the file's `CREATE FUNCTION` for each, between `DELIMITER $$` and `DELIMITER ;`.
  3. `UPDATE logictapcraft_operator SET arguments = '…' WHERE name = 'in_set'`, its text the last value of that operator's row in the file; the same for `not_in_set`.
- **More regex patterns are refused: two unbounded repeats with something between them that can match a character both can,** as in `a+[ab]a+` or `\d+[\d-]\d+`. On a long
  value PHP gave up on one, so its rule dropped out on the server while the browser judged it. A rule stored with one now drops out in both, named in `engine_error`: a
  `RESTRICT` with one no longer stops the work until you rewrite it. Say what the middle is without the repeats' own characters (`\d+-\d+`), or keep one repeat.
- **The Rule Editor's search sits higher, right under the title,** and the type and area filters sit on top of the list they narrow. In `editor.css`: if you
  keep a copy, take its `.ltc-toolbar` and `.ltc-search` lines.
- **`FrontDoor` hands your `tapcraftSources` function the log, after the stores and the cache.** `backend/index.php.dist` gives it to `TapcraftSources::of()`, so one
  source set up wrong no longer takes the others with it: the log names it, and the rest work. If you copied the file, copy that line again; the old one
  still runs, all or none.
- **The docs say why, where a choice might surprise you:** why a rule that can't run lets the work go on, why a rule that blocks doesn't stop the rest, why a sub-rule switched off shows as passed, why there is no *or* and how to ask for one thing or another without it, why to ask again on the server, why a page script is stored as base64, why a practice copy is named `_COPY`, why Rule Manager lists no rule until you look for one, why Rule Hits need a database, why a rule's history stops at 50 changes, why a number in a rule is never in quotes, and that "today", the UTC
  date, turns to tomorrow before the day is over in the Americas. Statements that were out of date are put right.
- **The docs say how to keep code with IT:** the reactions page shows a way for managers to write and try rules while only IT puts one live, and why a
  `call`'s handler isn't told the verdict.
- **The docs say plainly that you may add operators to a copy of your own,** and that one worth sharing is welcome as a pull request.
- **The README and the overview say what you bring and what Tapcraft brings,** and the overview says how your AI's or your machine learning's answers reach your rules.
- **The Practice Lane's page says why it runs both engines,** and what to look at when an answer isn't the one you expected.
- **The page that compares Tapcraft with its neighbours answers what people say goes wrong with rules engines,** and says which of it Tapcraft does not solve. It also
  weighs three newer PHP packages, `ols/php-ruler`, `phil/rules` and `leeovery/rules-engine`.
- **The reactions page says how a rule shows something your page keeps hidden,** and that a `show` reaction is yours for the asking.
- **Your name goes by what you bring:** `CONTRIBUTING.md` promises that when your pull request is brought into Tapcraft, that release's
  changelog names you on its line, unless you'd rather not be.
- **`RuleCases::result()` always answers a result, never null,** and `RuleCases::expectOf()` takes only one. The engine never throws on a case, so there
  was no null to look out for: a check for one in your own tests can go.

### Removed

- **`SET_OPERATORS`,** the constant of `LogicTapcraftService` and of `engine/evaluate.js`: a set is read as every other operator is, so nothing asks which they are.

### Fixed

- **Behind the scenes, in the demo, lights a rule by the worst of its failed sub-rules.** It took the first, so a `LOG` or a `WARN` that failed ahead of a `RESTRICT`
  lit a rule that stops the work grey or amber. Acme Solar's own rules never met it; rules of yours could.
- **A failure is explained and answered even when your log can't be:** with a logger of your own, a config file that can't be read is now named in PHP's own error log
  (yours is told only that a request failed), and a logger that throws no longer leaves an empty `500`.
- **A Tapcraft Source whose name you have already taken costs itself alone:** your log names it, and the ones after it work.
- **The demo lights a rule that passed with a warning amber,** says why when nothing could be checked at all, and its dashboard no longer says who can move a loan to Closing when that
  check couldn't run.
- **The Practice Lane says a Tapcraft Source it can't find may be one that could not be set up,** and to look in your log.
- **A Tapcraft Source your function leaves out keeps its name,** as when none could be built: a caller of `/evaluate` can't send data under it.
- **A key of your own on a sub-rule or a reaction that is a whole number (`"7"`) comes first in PHP's result, as it does in JavaScript's.** It came last. No
  verdict changes.
- **A Rule Hits card wraps a long name after an underscore,** not in the middle of a word.

## [0.2.0-beta.8] - 2026-12-27

### Changed

- **The backend answers `415` to a `POST` not labelled `Content-Type: application/json` at `/evaluate`, `/tap-rules` and `/data-source/{name}` too,** as the
  editor and the Practice Lane always have. `/evaluate` runs your `call` handlers, and another site can make a signed-in browser send a text one. The shipped
  transport labels its requests; a script of yours that asks these addresses must do the same.
- **`backend/index.php.dist` hands `FrontDoor` a function that reads your config, not what it holds.** If you copied the file, copy it again, or change its
  `config:` line to `static fn(): mixed => require …`: without it a mistake in the config still fails before Tapcraft can answer. The array is still taken.

### Fixed

- **A config file that is missing or holds a mistake is answered as any failure:** `500` as JSON, the file and the line in PHP's own error log. It was a page of
  PHP's with your folders in it, sometimes sent as `200`.
- **`Backend\Routes` works in a fresh project.** It makes the folders your config names, as `FrontDoor` did for it: called from a framework it failed with
  "The rule store's folder does not exist".
- **Someone who may not use the Rule Editor is refused before your database is opened,** and is told so while it is down.
- **A Tapcraft Source that cannot be set up keeps its name.** While it was missing, a caller of `/evaluate` could send data under it and a rule would read that as the
  source's. It is refused now, as when the source is there, and asking for the source is `502 fetch_failed`, not `404`.
- **A logger of your own handed to `FrontDoor` is given a failure's detail only with `debug` on,** as the log it writes itself.
- **Acme Solar's dashboard says when who can approve could not be checked, and why.** It said the agent could. With no lender picked, it counts only what is missing
  whichever lender is picked.
- The configuration page: the two samples for a framework run as written, five lines the log can hold are in its table, and where to look when the log says nothing.

## [0.2.0-beta.7] - 2026-12-27

### Added

- **A backend that obeys your PHP configuration, as starter code.** `backend/` holds what you had to write yourself: `Stores` opens the
  stores and the cache your config names (MySQL connected only when a rule is read, Redis with `predis/predis`, or files), and `LogService`
  writes the log to files. Use them where they are, or copy them.
- **The server side of the Rule Editor and the Practice Lane, ready to run.** Copy one small file, `backend/index.php.dist`, tell it who is signed in,
  and every address the two screens and the browser's engine ask is answered from your PHP configuration. Until you tell it, everyone is refused. [Switch it on](docs/reference/php-config.md#switch-it-on)
  has the few commands that show you the Rule Editor on your own machine, with PHP alone. Addresses
  of your own can sit beside them, and a fatal PHP error is answered as JSON and logged like any failure. In a framework, call `Backend\Routes` from a route of your own.
- **Four settings in the PHP configuration, each optional:** `cache` (files or Redis, whichever store your rules are in), `log` (the folder it is
  written to), `editor` (the Rule Editor, on or off) and `sources` (each Tapcraft Source you want, by its name with its settings, or `false`). The backend answers
  "not found" for a part that is off. A config
  you have now reads as it did.
- **Your own data beside a Tapcraft Source's, in the Practice Lane.** With a source picked in Quick Start, Run it has two editors, the source's and
  **Your DataSource Editor**, and runs on both together: where both hold a value yours is used, and it says so. Your own Tap Rules can be picked
  there too, so a rule you write can read a source's values and yours.
- **Reset All in the Practice Lane.** A student wipes their own slate clean: every practice rule of theirs and all their data, together, after
  being asked. No one else's change. It is `POST {practice}/reset`.
- **Keep the demo's data as well as its rules, in the Practice Lane.** Tick **Keep its data too** and Transfer a copy adds the demo's data to your
  own, every value you already had kept, so the rules run with nothing picked. It is `"data": true` on `POST {practice}/sandbox_transfer`, for
  the demo alone: a Tapcraft Source is always read fresh.
- **Run it's Tap Rules come under two headings while a source is open,** the source's and **Your own rules**, so rules you saved earlier never look
  like part of it.
- **Acme Solar in a browser, as starter code.** `/logictapcraft/demo/` is a loan application with one tap in it: pick a lender and a
  checklist says everything still needed, each line a link to its place on the page; switch Tapcraft off and nothing does. Each save of the application runs the
  rules too, for demonstration only: in production, run them where something is decided. **Behind the scenes**,
  under it, shows the rules, the values they read and the engine's log for the lender just picked. It runs on the demo's files alone
  (`public/demo/solar-application/`). It opens on its Loan tab, where lenders are compared and picking one is the next step. On a page of yours, `mountSolarDemo(root, { config, hits })`
  takes your LogicTapcraft configuration and your way to record each run.
- **Collapse all, in Behind the scenes.** A button above and below the rules closes every open rule; one above and below the engine's log closes
  every open Detail.
- **The demo's handoff, with Tapcraft on and off.** Acme Solar hands the application to Closing, who draw up the contract: on, whatever is missing stops it there; off, it
  goes, and comes back three days later with the same list.
- **Messages shown safely, to copy:** `evaluation-message.js` lets a rule's message hold a link, a little emphasis and a value of the data, and keeps an
  author's slip (an open tag, a script, a list where a name was meant) from spoiling the page.
- **A demo rule that reads who is signed in.** Acme Solar's staff directory is a data source, `person`: over what that person may approve, the rule
  stops and names who they report to. A pattern to copy: tap the user directory you already keep, and a change to a team changes the answer with no
  edit to a rule.
- **A dashboard for a sales manager, as starter code.** On Acme Solar, sign in as Morgan: the application waiting, whose it is to approve and
  to move to Closing answered live by the rules, and what holds the team's applications up most (sample numbers). It only reads: setting the rules is someone else's job
  (`public/demo/solar-application/dashboard.js`).
- **A demo rule for who may take a step.** At Acme Solar only the sales manager moves a loan to Closing before its certified appraisal is in: the staff
  directory lists what each person may move, and one `in_set` reads it, so a promotion there changes no rule.
- **A demo rule for "this, or else that".** Acme Solar's lenders want a certified appraisal first, or start on the county's tax appraisal while it is on its
  way, as each lender's setting says: one rule applies while the certified appraisal is blank, the next once it is not. A pattern to copy, since a rule can't
  say *or* across two fields.
- **Behind the scenes is a file of its own,** `public/demo/behind-the-scenes.js`: give it your page's `module.json`, its rules and each run, and it
  shows them the same way.
- **A pop-up that shows an evaluation, to copy and change:** `evaluation-notice.js` beside that page lists what stopped, what warned and what
  could not be checked, in your rules' own words. It is the demo's, not the engine's.

### Changed

- **The PHP configuration template starts with nothing to install:** the rules, the Practice Lane, the cache and the log are files under `storage/`,
  and MySQL and Redis are ready in comments. It started on MySQL, with the Practice Lane off. A config you already copied is untouched.
- **The package's tests are now one check, for the one thing you write: a data source.** It is in `testing/data-source/`, with an example to copy (a source,
  its fixtures, the check filled in and a unit test) and a `README.md`. **Change the `use` lines of your tests:** `DataSourceContractTestCase`,
  `CallerTrustContractTestCase` and `ShelvedSourceContractTestCase` are now under `LogicTapcraft\Testing\DataSource\`, and `Support\TestHelpers` and
  `Support\RecordingLogger` under `LogicTapcraft\Testing\DataSource\Support\`. Change the path too where a script names `testing/phpunit.xml.dist`: it is
  `testing/data-source/phpunit.xml.dist`.
- **`logictapcraft-benchmark` times rule cases when you name a rules folder.** With none named it times sets of 1 to 999 copies of one rule, and the
  file store, as before; it no longer times the package's own five rules, which said nothing of yours.
- **The examples in the editor's help and in a refusal's words are the demo's.** They read `["LEASED", "FINANCED"]` where they read
  `["SICK", "VACATION"]`; what is accepted and refused is the same. If a test of yours compares those texts, change the words there.
- **No sample speaks of time off, an office's policy or its closed days any more.** The docs and the messages that show how criteria
  is written read a loan and its lender: `{{ lender.max_amount }}`, where they said `{{ policy.max_days }}`. What is accepted and refused is the same.
  If a test of yours compares those messages, change the words there.
- **The docs' samples tell Acme Solar's story,** a loan application, in place of a time-off request.
- **Quick Start's demo is Acme Solar, on its own data.** It opens Rosa Whitaker's loan application with a lender picked, in place of the Time Off
  Request rules on guessed values. Rules of your own at the lane's `demo` option still get a guess for each value.
- **The terminal demo is Acme Solar, a solar installer's finance desk.** `vendor/bin/logictapcraft-demo` shows what happens when a lender is
  picked for a loan application: everything to fix at once, by that lender's own settings. Its rules, its data and the cases both
  engines are held to ship as files to copy (`public/demo/solar-application/`, `public/demo/data/`).
- **Every student has the Practice Lane to themselves.** Rules were shared: everyone saw, numbered and changed one set. Now each user's rules are
  their own, as their data already was, in the list, Run it, history and hits. A practice store of your own implements
  `StudentRulesInterface`, and a practice data store has `delete()` in place of `attachRule()`. `JsonFilePracticeDataRepository` no longer takes the
  rules, nor `PracticeDataRepository` a rule table's name.
- **A MySQL practice store needs its tables changed;** your rules' own database works as it is. Make the practice database again from the schema
  file, or keep its rules, each given to whoever saved it last:

  ```sql
  ALTER TABLE logictapcraft_rule
    DROP FOREIGN KEY logictapcraft_practice_data_owns,
    DROP COLUMN practice_data_id,
    ADD COLUMN student_email varchar(255) NOT NULL DEFAULT '',
    DROP KEY type_area_sequence,
    ADD UNIQUE KEY type_area_sequence (type, area, student_email, sequence),
    ADD KEY student_email (student_email);
  UPDATE logictapcraft_rule SET student_email = updated_by;
  ```

  In a file store, a practice rule saved before this has no student and shows in no one's lane: delete the file to start clean, or add each rule's
  `student_email`.
- **The Practice Lane's Import a rule is now Import a rule from JSON,** so the button says what it takes: one rule, as Export writes it.
- **The Practice Lane's Rules from is now Quick Start,** and can call each source by its full name: give the lane `sourceNames`, and a newcomer reads
  *US Centers for Disease Control and Prevention (CDC)*, not *CDC*. Without it, each goes by its provider as before.
- **Quick Start lists the common sources alone.** Each pick replaces the last, and your own rules and data stay beside it: there is
  no Personal choice to go back to. Transfer a copy and an import leave the source open.
- **Transfer a copy takes a Tapcraft Source's rules alone.** It also put the source's values into the student's own data, where the old copies would then be used in
  place of the source's fresh ones. The rules read the source's values while it is picked in Quick Start, and changes made to those values stay in
  the sandbox. `sandbox_transfer` no longer answers `data`, and `PracticeCopies::transfer()` takes data only when it is to be kept.
- **The DataSource Editor shows each value's name whole,** on a line of its own. Long names were cut off and looked alike.
- **The Practice Lane says what a pick in Quick Start is doing.** A line under the picker shows a spinner while a source is read, and says why when
  it can't be opened; both were small print in Run it, or nothing. The open sandbox says what data came with it, and the DataSource Editor names
  the sandbox it is on.
- **A Tapcraft Source picked with no copy to read is refreshed by the pick itself,** when you gave the lane a `refresh` address. **Refresh** is offered
  only if that fails. `openDataSource()` takes `of`, whose sandbox the data is.
- **Cancel in the Rule Editor asks before it drops unsaved changes,** as switching rules already did. With nothing changed it closes at once.

### Removed

- **The tests that check our code no longer ship:** the demo's, the Practice Lane's, and the checks of a rule store, its history, rule hits and a host's
  wiring (`RuleStoreContractTestCase`, `RuleRepositoryContractTestCase`, `RuleWriteConflictContractTestCase`, `RuleHistoryContractTestCase`,
  `RuleHitsContractTestCase`, `WiringContractTestCase`, `Support\InMemoryRuleRepository`). `RuleCasesTestCase` and `TapcraftSourceContractTestCase` ship with
  Tapcraft Sources. If a test of yours extends one of the others, keep your copy of it from `0.2.0-beta.6`.
- **`examples/`.** Its five rules were ours to test with. `vendor/bin/logictapcraft-cases <your rules folder>` works as before, and each Tapcraft Source ships
  a rules folder to copy (`fixtures/`).
- **The sample sources `OfficeScopedSource` and `OfficeClosureSource`.** The [data sources](docs/reference/data-sources.md) page shows both patterns. If your code uses
  either class from the package, copy it into your project first.
- **The Time Off Request demo.** `/logictapcraft/demo/` opens Acme Solar instead. Gone with it: `public/modules/`, its `index.json` included (a demo's
  screen is now in the demo's own folder, `public/demo/solar-application/`), `mountDemo()`
  (`public/demo/demo.js`), its data files, and the PHP classes `Demo\HeadlessDemo` and `Demo\RecurringScheduleSource`. If you mounted the form, use
  `mountSolarDemo()`, or keep your copy of its files from `0.2.0-beta.6`. The demo's data sources now come from `Demo\SolarDemo::sources()`.

### Fixed

- **`logictapcraft-cases --record` fails when a results file can't be written.** It said `recorded` and `RULE CASES OK` with nothing saved, in a read-only
  folder for one. It now names the file and exits 1, and `RuleCases::record()` answers `false`.
- **The Practice Lane's demo runs every check.** A list a rule's `in_set` or `not_in_set` names started as blank text, so
  the check always dropped out; it now starts as an empty list. A value you already hold is kept: remove its row in the DataSource Editor, then
  import the rules again.
- **The Practice Lane says what the demo's sandbox runs on:** a guess for each value its rules read, not the demo's own data.
- **A refused save's red notice goes once the rule is saved.** It stayed up beside "Rule 1 saved."

## [0.2.0-beta.6] - 2026-12-24

### Added

- **The adopter kit's rule hits check now tests rules that drop out.** A recorder of your own must count a rule that dropped out as
  dropped, never as failed, and name a sub-rule that dropped out as `DROPPED`. If yours doesn't, `RuleHitsContractTestCase` now says so.

### Changed

- **The adopter kit's rule store check asks for order in a check of its own.** `RuleRepositoryContractTestCase` gains
  `aTapsRulesComeInOrderNoneSwitchedOff`: `tapRules()` answers the switched-on rules in sequence order, and no other. It asks nothing new of a
  store that extends that class. If yours is a `RuleRepositoryInterface` but extends `RuleStoreContractTestCase`, it is no longer held to the
  order: extend `RuleRepositoryContractTestCase`.
- **With debug off, the engines no longer build each rule's DEBUG line only to drop it.** Nothing they log changes.

### Fixed

- **The links at the foot of this file lead only to versions published here.** One that never was led to a missing page.
- **Getting Started says where `call` handlers go:** `EvaluationController`'s fifth argument, `reactionHandlers:`, not its last, which is the
  rule hits recorder and refuses them.
- **The Rule Editor example no longer clears a cache on every save.** It called a method nothing has, so each save ended in a warning. Leave
  that line out if you copied it: Deploy and Re-Deploy are what reach the rule cache.
- **The rule hits example for a call of your own can no longer cost you the result.** It now skips a set the engine could not evaluate and
  catches a record that fails, as `EvaluationController` does. If you copied it, add both.
- **The console steps work as written.** They say to put your engine on `window` first, and use `await import(…)`, the one form a console takes.
- **The docs say how to try the JavaScript engine with PHP alone,** which `RuleManager` methods need a backend of your own, every option of
  the Rule Hits report and the stylesheets it needs, and the versions the adopter kit is tested with.
- **Writing a rule from "block when…" is explained in plain words,** with the time-off example, in place of logic symbols.
- **A client generated from `templates/openapi.json` reads and sends what the controllers do.** The spec required `warn` and `reaction` on
  every sub-rule, so a client failed on most rules' answers. It now lists all ten fields a save requires, and the limits: a sequence of 1 to
  999, a type of 64 characters, an area of 128, messages of 255, 50 reactions, 999 sub-rules. It also declares the answers it left out: a
  `400` from Deploy and Re-Deploy, a `500` from `/practice/record_hits`, `detail` on a `503` with debug on, and the `log` a refused Run it
  carries. Generate your client again.
- **The config sample and the JS config page name all eight of the Rule Editor's routes.** `{editor}/hits`, which the Rule Hits report asks,
  was missing.
- **A page reaction that throws no longer takes back the verdict.** When `readonly`, `hide` or `remove` met an element it couldn't act on,
  the browser's engine answered as if the Tap Rules could not be loaded, so a `RESTRICT` that had failed blocked nothing. It is now logged,
  and the other reactions still run.
- **On MySQL, one rule with a broken column no longer stops its whole tap.** A `sub_rule` or a `reaction` that was a number or text, written
  by SQL of your own, stopped every rule of its type and area. That rule alone now drops out, named in `engine_error`. The schema file
  refuses such a value from now on; a database already built can add the two checks, `logictapcraft_sub_rule_list` and
  `logictapcraft_reaction_list`, with `ALTER TABLE`.
- **A deadlock between two saves on MySQL is tried again, as the docs say.** The store threw PDO's "no active transaction" in its place, so
  the save failed.
- **A `regex` with a repeated group matches a long value in PHP as it does in the browser.** `([A-Z])+` over more than about 8,000
  characters dropped its rule on the server.
- **A pattern too large for PHP's regex engine is now a stated difference between the engines,** beside its backtrack limit: `(\d-){2000}`
  drops its rule on the server and is matched in the browser.
- **`POST /evaluate` says what is wrong with a rule file that isn't one,** in the browser's words. It said only that the Tap Rules could not
  be loaded.
- **A key of your own on a sub-rule or a reaction keeps its name in PHP's result when the name is a number.** `"7"` came back as `"0"`.
- **`POST /editor/history` refuses an id that `save` and `delete` refuse:** `0`, a negative number or `"007"` is a `400`.
- **The Rule Hits report puts rules that tie in the order the rules are listed in,** when a type or an area is a number too.
- **The README's install and demo commands run as you paste them on a Mac.** Its shell, zsh, took the comments beside them as part of the
  command, so Composer installed nothing.
- **A DEBUG line's `checked` reads the same in both engines.** The PHP engine wrote a limit of `0.00001` as `1.0e-5`.
- **The adopter kit's check of a Tapcraft Source names the worked rule that dropped out, and why.** It showed `?` for the rule and no field.
- **The PHP config page says how much memory the file store needs,** and when to raise `memory_limit` or keep the rules in MySQL.
- **The docs say what the code does in a dozen places they didn't.** Among them: the Rule Editor takes eight requests, not five, and is
  given the rule cache and the hits report; the demo's and the Practice Lane's tests run with `-c`, the package's own PHPUnit
  configuration; old rule hits are cleared 1,000 at a time; and the reserved sets are the demo's and the Tapcraft Sources' worked rules.
- **A rule opened while its own switch is still being saved no longer puts the old switch back.** The form held the rule as it was
  before, and its Save undid the switch. The rule now opens as soon as its switch is saved, and the Rule Editor says so.
- **An import the Rule Editor or the Practice Lane can't take always says why.** A sub-rule or a reaction that isn't an object, or a
  file that can't be read, did nothing and said nothing.
- **A sub-rule or a reaction with a key that starts with the NUL character is refused in the browser too,** as the server refuses it.
- **A range typed with limits past 9007199254740992 is judged alike in both engines.** The server could refuse as reversed two limits
  the browser reads as one number.
- **A locked radio group always keeps its choice.** A change a tablet or a screen reader made was put back with nothing chosen.
- **On MySQL, a sub-rule's `1` saved as `1.0` is kept in the rule's history,** as the file store keeps it. A database
  already built gets this when you re-create two things from the schema file: the procedure `logictapcraft_history_settle` and the trigger
  `logictapcraft_history_revision`. Never run the whole file for it: it deletes every rule. The adopter kit's history check tests for it.
- **Old rule hits that can't be cleared are no longer logged as a run that wasn't recorded.** The run is kept, `POST /hits` answers `200`,
  and a warning of its own says so. A recorder of yours can throw `Hits\PurgeFailedException` for the same.
- **The rule cache keeps nothing for good for each name it is asked for:** a set's token now runs out with the `ttl`.
- **Saving a rule where it stands, on MySQL, writes that rule alone.** Every rule after it was moved down and back.
- **A data source named like a part of every JavaScript object, `constructor` say, is no longer said to have been loaded** when a rule that
  reads it drops out in the browser and you never loaded it.
- **A Tapcraft Source the Practice Lane can't read is in your log, with its cause.** The lane said so on the page and logged nothing.
- **The Practice Lane offers Refresh only for a source that has a copy to refresh.** For one that asks its provider itself, such as the
  exchange rates, the button could only fail. The `503` now says which it is, in `refreshable` (in the OpenAPI spec too), and in that source's own words.
- **An import into the Practice Lane that fails part way leaves none of its values,** a first one too.
- **A tag typed in the Rule Editor without pressing Enter is no longer lost.** Leaving its box or saving adds it. One the rule would refuse
  stays in the box with the reason, and the rule isn't saved without it.
- **Editing a message that holds a line break keeps the break.** The Rule Editor's one-line box dropped it as the rule was opened, so
  the next change to that message saved it without.
- **The Rule Hits report says a window's totals once to a screen reader,** where it said them twice.
- **Import them, pressed twice, imports once;** and a sandbox's Reset and Transfer no longer stay switched off when a pick made during a
  reset fails.

## [0.2.0-beta.5] - 2026-12-23

### Changed

- The repository's own pull request check now also serves our private copy, where a release is tried first. Nothing you
  install or run changes.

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

[Unreleased]: https://github.com/HogansDesign/logictapcraft/compare/v0.2.0-beta.11...HEAD
[0.2.0-beta.11]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.11
[0.2.0-beta.9]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.9
[0.2.0-beta.6]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.6
[0.2.0-beta.4]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.4
[0.2.0-beta.3]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.3
[0.2.0-beta.1]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.2.0-beta.1
[0.1.0-beta.5]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.5
[0.1.0-beta.4]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.4
[0.1.0-beta.3]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.3
[0.1.0-beta.2]: https://github.com/HogansDesign/logictapcraft/releases/tag/v0.1.0-beta.2
