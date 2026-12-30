<!-- audience: adopter · depth: reference -->
<!-- summary: `createLogicTapcraft`, its configuration and transport, `Rule`, `RuleManager`, `DataLoader`, rules from a file -->
# JavaScript Engine

_Last updated: 2026-12-29 15:42:48 CST_

The JavaScript engine implements the [evaluation model](../concepts/evaluation-model.md), as the PHP engine does: both
reach the same verdict on the same rules and data ([two engines](../concepts/two-engines.md)). It evaluates rules in the page, with no round trip, and dispatches reactions directly.

It runs [on a Node server](../getting-started/node.md) too, from the same files, with no page to react on.

Plain ES modules behind one entry point and a host adapter: no load order, no build
step, and nothing added to `window`. "Today" is the UTC calendar date; there is no timezone setting.

**Where it lives.** One copy, in the package's `public/js/`. A host serves that folder from its
installed package (`vendor/hogansdesign/logictapcraft/public/js/`), for example at `/logictapcraft/js/`. A page loads it with `<script type="module">`
and one import; the browser fetches the rest.

```text
public/js/
├── logictapcraft.js          the entry: createLogicTapcraft(host) → { evaluate, load, … }; re-exports Rule, devLogger, createDevLogger, createFileRuleSource
├── engine/                pure logic: no window, no DOM, no network          (PHP port)
│   ├── evaluate.js        a tap's rules → the result: sequence, sub-rules, isolation  Services/LogicTapcraftService
│   ├── conclusion.js      warnings, the verdict                                     LogicTapcraftService (summary)
│   ├── operators.js       the 21 operators                                          Services/EvaluationMethod
│   ├── values.js          nothing / number / list / date rules                      Services/Values
│   ├── paths.js           data paths and bounds                                     EvaluationMethod
│   ├── pattern.js         the regex syntax both ports share, and its matcher        Services/Pattern
│   └── errors.js          LogicTapcraftError and its kin (EngineError, UnreadableBound,   Exceptions/
│                          MissingField, BlankField), notAValue() … notAPattern(), failureDetail()
├── browser/               the only code that touches the page or the network
│   ├── reactions.js       readonly / hide / remove / script (call: listed, not run)
│   ├── RuleManager.js     Tap Rules from the host's backend, cached
│   ├── FileRuleSource.js  Tap Rules from a rule file, read-only (the demo's)       Repositories/FileRuleSource
│   ├── DataLoader.js      data sources from the host's backend, cached
│   └── timedTransport.js  the host's transport, bounded by the config's timeout
├── endpoints.js           the config's endpoints: where the host's backend answers (data, never fetched here)
├── Rule.js                the rule model
└── DevLogger.js           leveled console logging

public/transport/
└── httpTransport.js       the shipped transport: the DataLoader's requests to endpoints.dataSource, the RuleManager's Tap
                           Rules to endpoints.tapRules (outside the engine)

public/css/
├── logictapcraft-theme.css    starter: the palette and its tokens, read by the editor, the Practice Lane and the demo (theming guide)
└── logictapcraft.css          starter styles for a field a readonly reaction locked (.logictapcraft-readonly), light and dark

public/demo/
└── solar-application/     the demo's page module, Acme Solar's loan application, a tap as a lender is picked: mount(el, { data, now, logicTapcraft, onResult, onShowRules })
```

A page module is a host's page, not part of the engine: it calls `logicTapcraft.evaluate()` as any page does.

---

## createLogicTapcraft(host)

```js
import { createLogicTapcraft } from '/logictapcraft/js/logictapcraft.js';

const logicTapcraft = createLogicTapcraft({
    rules: async (type, area) => myRules(type, area),     // or: transport
});
const result = await logicTapcraft.evaluate('FORM_LOAD', 'SOLAR_APPLICATION', { request });
```

**The host adapter.** Everything an evaluation needs from its host comes in here, so nothing is picked up behind your back. Two defaults alone come from the page, and you can pass your own:
`document`, below, and `testEvaluation()`'s mock data.

| Option | Default | What it is |
|---|---|---|
| `rules` | `RuleManager.getTapRules` over `transport` | `async (type, area) => rules`: rows or `Rule` objects. The engine reads each row through `Rule.fromObject()` as it reaches it; **a row it refuses drops out of the set alone**, named in `engine_error`. For rules kept in a file, pass `createFileRuleSource(read)` ([below](#rules-from-a-file)) |
| `transport` | none | `(payloadJson, onSuccess, onError, signal)`: the host's backend call, used by `RuleManager` and `DataLoader` (below), each request bounded by the config's [`timeout`](#tapcraft-configuration) |
| `logger` | `devLogger` | Anything with `debug`, `info`, `warn` and `error`, a class instance included: its methods are always called on the logger itself |
| `now` | `() => new Date()` | The current moment; "today" is its UTC calendar date |
| `document` | the current page, if any | The page reactions act on. With none (a server, a test), reactions are skipped and the verdict is unchanged |
| `config` | none | The host's [Logic Tapcraft configuration](#tapcraft-configuration) for this environment, read once and frozen |
| `clock` | `() => performance.now()` | Milliseconds, for the times [rule hits](#rule-hits) record: read once at the start of every `evaluate()`, and for each rule only when the config's `hits` is on |

| Method | Description |
|---|---|
| `evaluate(type, area, sources?)` | Async. Merges `sources` into the data sources, takes a copy of them all, each held to [JSON](data-sources.md#a-data-source-is-json), loads and evaluates the set against that copy, fires reactions, and resolves the [result](results-and-failure-semantics.md). **Never rejects** |
| `load(source, key, options?)` | Fetches a source through `DataLoader` and adds it under its name. Resolves its data, or `null` when it can't be had: the backend has none (`no_record`), refuses it (its `error_code`, e.g. `not_authorized`, with its `error` kept as the detail when the code is one of `SOURCE_REASONS`, else only with debug on: [the browser trusts a refusal by its reason](data-sources.md#backend-contract-for-loaders)), or the transport fails (`fetch_failed`, or the `reason` its error carries). **Never rejects** for that: the source is unavailable, and the rules that read it drop out of every evaluation, named in `engine_error`, until it is loaded or set ([a source that can't be had](data-sources.md#a-source-that-cant-be-had)). Only a source's newest answer is kept: a `load()` that answers after a newer `load()` of the same source, or after it was set, resolves its own answer and changes nothing (a DEBUG line says so). Criteria that JSON can't carry (`Infinity`, `NaN`, text that is not valid Unicode, a class instance) **reject** at once with a `LogicTapcraftError`, nothing asked, in the PHP port's words: `load.lender.big is Infinity, not a finite number.` |
| `setDataSources(obj)` / `addDataSource(key, value)` / `getDataSources()` | Merge named datasets / add or replace one (either makes an unavailable source available again; `addDataSource()`, as `load()`, refuses a name outside [the rule](data-sources.md): a letter first, a letter or a digit last, letters, digits, `_` and `-` between) / read them |
| `testEvaluation(type, area, datasets?, { rules }?)` | Evaluates against mock data (default `window.testApplication.datasets`; pass `undefined` to use it with options) with levels 1–5 and FOCUS on (DEBUG lines reach the logger only with the config's `debug: true`; with it off, an INFO line says so), logs the outcome and resolves the result. `rules` (rows or `Rule` objects) runs in place of the stored set, in sequence order; each row is read through `Rule`, an inactive one is skipped as in every evaluation, and anything but a list is `engine_error` |
| `unevaluated(reason)` | The `engine_error` result, for a caller that fails before evaluating (its own data loading), so it answers with the same shape |
| `ruleManager`, `dataLoader` | The shipped backend clients, when a `transport` was given (else `null`) |
| `getConfig()` | The configuration as read at instantiation, frozen; `{}` when none was given |

### Tapcraft configuration

One file per environment, as a PHP host keeps one `.env` per environment. The package ships the
sample, `templates/logictapcraft.config.js.dist`; the host copies it into its own web root as
`logictapcraft.config.js`, keeps each environment's copy out of git, and passes it in:

```js
import config from '/assets/logictapcraft.config.js';
import { httpTransport } from '/logictapcraft/transport/httpTransport.js';
const logicTapcraft = createLogicTapcraft({ config, rules, transport: httpTransport(config) });
```

It is the one place an environment's settings live: page code reads them from it and writes none,
so the same pages run in every environment.

| Key | Value | Left out |
|---|---|---|
| `logLevels` | The logger's levels switched on, as [`setLevel()`](#devlogger) takes them (numbers or names); `[]` switches logging off. A sandbox `[1, 2, 3, 4, 5]`, production `[1, 2]`: more in production slows pages and shows end users what the rules read | The logger's own default (`devLogger`: CRITICAL and ERROR) |
| `debug` | `true` or `false`: whether detail may show. Off: no DEBUG line reaches the logger, whatever `logLevels` says; every other line keeps its message and names, an error in what it logs is its name alone (`TypeError`, never its text or stack) and a context's `debug` key is removed (`engine/debugGate.js`); `engine_error` gives a foreign error's [fixed fallback](results-and-failure-semantics.md#engine_error). On: every line and every error's text, for an environment no one outside can see. The same rule as the PHP config's [debug](php-config.md#debug) | `false` |
| `hits` | `true` or `false`: each evaluation's run recorded through the `transport` ([rule hits](#rule-hits), below); `true` needs a `transport` | `false` |
| `timeout` | Milliseconds a backend request may take, a whole number above 0: Tap Rules or a data source with no answer by then fails as `fetch_failed` ([Transport](#httptransport), below) | `10000` |
| `endpoints` | Where the host's backend answers, each address `https://…`, `http://…` or a path on the page's own site (`/…`), no spaces. `dataSource`: where a data source is fetched, holding `{name}` once (the source's name, encoded), as `'https://api.example.com/data-source/{name}'`; read by [`httpTransport`](#httptransport). `tapRules`: where a tap's rules are fetched, one address with no `{}`, as `'https://api.example.com/tap-rules'`, answered by the backend's `TapRulesController` ([HTTP API](http-api.md#data)); read by `httpTransport`. `editor`: the address the Rule Editor's routes follow (`{editor}/rules`, `/operators`, `/save`, `/history`, `/delete`, `/deploy`, `/redeploy`, `/hits`), no `{}`, no trailing `/`; read by `LogicTapcraftEditor`. `practice`: [the Practice Lane](../guides/practice-lane.md)'s, the editor's routes over the practice store (`{practice}/rules`, `/operators`, `/save`, `/history`, `/delete`), its data source (`/data`, `/import`), Reset All (`/reset`), its Tapcraft Sources (`/sources`, `/source`), its sandbox (`/sandbox`, `/sandbox_data`, `/sandbox_evaluate`, `/sandbox_transfer`), Run it (`/evaluate`) and, with `hits` on, its runs (`/record_hits`), written as `editor` is; read by `PracticeLane`. `hits`: where each run is recorded when `hits` is on, one address with no `{}`, answered by the backend's `HitsController` ([HTTP API](http-api.md#data)); read by `httpTransport`. Any may be left out | No addresses: pass a `transport` and the editor's `endpoint` in code |

- **One engine to a page, or to a request.** It keeps the data sources it is given, and `evaluate()` adds to them. A server makes a new one for each request, so
  that no request is judged by another's data ([on a server](../getting-started/node.md#3-on-a-server)).
- **Read once.** `createLogicTapcraft()` applies it and freezes it; another configuration is another
  instance. The host's own code may still call `devLogger.setLevel()` at any time.
- **Strict.** Anything but an object, an unknown key, a level that isn't one, a `debug` that is not
  `true` or `false`, a `timeout` that is not a whole number above 0, `logLevels` on a `logger` with no `setLevel()`, or an address that isn't one throws from `createLogicTapcraft()`,
  naming it. Nothing is repaired; a key left out means what its *Left out* column says.
- **The engine sends nothing to an address.** `endpoints` are data: `createLogicTapcraft()` checks and
  keeps them (`getConfig().endpoints`), and only the transport the host passes in reaches a backend.
- **No timezone.** Dates carry no zone and are computed as UTC ([operators › Dates](operators.md#dates)).
- The PHP port has no counterpart for `logLevels`: its levels are the host's PSR-3 logger's. Its `debug` is the PHP config's, required there. Nor for `timeout`: a PHP source is called in the request, and its own time limit (an HTTP client's, a database's) is the source's, failing as `fetch_failed`.
- **Ours and foreign.** An error Tapcraft throws is a `LogicTapcraftError` (`engine/errors.js`; `Rule`'s refusals, the engine's own, the browser parts'): its text is shown whatever `debug` says. Any other is foreign.

**Transport.** One function: `transport(payloadJson, onSuccess, onError, signal)`. The payload is a
JSON string with an `action` field; `onSuccess` receives `{success, data}`; `onError` may receive a
jQuery-style `(jqXHR, textStatus, errorThrown)`. A host with rules in memory (the demo, a test)
passes `rules` and needs a transport only for `load()`.

**Every request is bounded by the config's `timeout`** (10 seconds when left out), so a backend that never answers can't freeze the page. With no answer by
then, the request fails as `fetch_failed`, in Tapcraft's own words (`The backend gave no answer within
10000 ms.`): a data source is unavailable and its rules drop out, a tap's rules are not evaluated, and
neither is cached, so the next call asks again. An answer that comes later is ignored. `signal`, an
`AbortSignal`, is aborted at that moment: a transport may stop its request then, or ignore it.

### httpTransport

`httpTransport(config, {init, fetch})` (`public/transport/httpTransport.js`) is the shipped transport
for data sources and Tap Rules, outside the engine. Each tap's rules the RuleManager fetches are a `POST` of
`{"type": …, "area": …}` as JSON to `endpoints.tapRules`, answered by your backend's `TapRulesController`
from its rule cache or its store: the engine never learns which, and a set that can't be loaded is
evaluated as `engine_error`, never as a rejection, so the page goes on. Each DataLoader request is a `POST` of
`{"foreign_key": …, …params}` as JSON to `endpoints.dataSource`, `{name}` the source's name; the
backend's `{success, data}` answer is handed back as it is, and an HTTP error, or a `200` whose body is
not JSON, as `{status, responseJSON}` (`null` for a body that is not JSON), which the DataLoader reads a
refusal from. `init` (a `fetch()`
`RequestInit`) goes with every request, for credentials or a token, its `headers` in any form `fetch()`
takes (an object, pairs, a `Headers`); the method, body and `Content-Type: application/json` stay the
transport's. When the engine's `timeout` runs out, the request is aborted; an `init.signal` of the
host's own stops it too. A run to record (`record_hits`) is a `POST` of the run, `{"type", "area", "result",
"elapsed_us", "rule_elapsed_us"}`, to `endpoints.hits`. A config with none of `endpoints.dataSource`,
`endpoints.tapRules` and `endpoints.hits` throws when the transport is made; a request whose endpoint the config
does not name (a tap's rules with no `tapRules`: pass `rules` instead) is refused without a request, as is any other
action: an `Error` whose `reason` is `no_endpoint`.

### Rule hits

With the config's `hits: true`, each evaluation is timed, from `evaluate()` to its result and each parent rule
with its sub-rules, in whole microseconds, and sent through the `transport` as a `record_hits` action: the result
exactly as returned (no time in it), `elapsed_us`, and `rule_elapsed_us`, each parent rule's sequence and its time.
The shipped `httpTransport` posts it, as JSON, to `endpoints.hits`, where your backend's `HitsController` reads it
into hits beside the PHP engine's runs, keeping none of the result ([PHP configuration › rule hits](php-config.md#rule-hits)).

| Rule | Detail |
|---|---|
| Fire and forget | The send never delays the result or changes it |
| A run that can't be recorded | A `WARN`, `Rule hits could not be recorded; the verdict stands.`, the PHP engine's words, and the next run is sent again |
| A backend whose hits are off | Its `404 HITS_OFF` is told once (a `WARN`, `reason: hits_off`); no run is sent again by that instance |
| A transport with nowhere to send it | An error whose `reason` is `no_endpoint` (the shipped `httpTransport`'s, when the config names no `endpoints.hits`) is told once (a `WARN`, `reason: no_endpoint`); no run is sent again by that instance. A transport of your own marks its refusal the same way |
| No Tap Rules, no run | A set that can't be loaded or evaluated at all is `engine_error` and is not sent, as `EvaluationController` records none |
| What a run is worth | Only what the page says it decided: a page is the visitor's, so a run it sends is recorded as sent, but only against rules of the set it names (`422` otherwise, nothing recorded) |

### Listing a source's paths

`listPaths(sourceName, data)`, from `/logictapcraft/js/engine/paths.js`, is an authoring aid, not part of an
evaluation: every path a rule can name in one source's data, with its value (`{path, value}`): each field
of an object and each item of a list by its index (`install.panels.0`), containers as well as what they
hold, in the data's order. A key a path cannot spell (a dot, a space, an accent, an empty key) is not
listed, nor anything under it; it is reported in `unnameable` as `{at, key}`.

```js
import { listPaths } from '/logictapcraft/js/engine/paths.js';
listPaths('person', await logicTapcraft.load('person', userId));
```

### Reactions on the page

The page reactions (`hide`, `remove`, `readonly`, `script`) run after the verdict, exactly the ones the
result lists. A `call` is the host's: listed in the result, never run on the page. They are one-way: a
host that re-evaluates the same screen restores it first ([reactions](reactions.md)). A `script` runs
through `new Function` there and nowhere else.

## Rule (class)

| Static | Values |
|---|---|
| `OPERATOR_ENUM` | See [operators](operators.md). Rule Manager's dropdown lists these, and the constructor refuses anything else |
| `ON_FAIL_ENUM` | `RESTRICT`, `WARN`, `LOG` |
| `ON_PASS_ENUM` | `CONTINUE`, `WARN` |

| Method | Description |
|---|---|
| `new Rule({...})` | Reads a row exactly as `Rule.php` does: `active`, `type`, `area`, `sequence`, `target`, `operator_name`, `on_fail`, `on_pass`, `pass` and `fail` are required, with no default (`warn` too, when `on_fail` or `on_pass` is `WARN`); `type` and `area` are free text with no surrounding whitespace of any kind; `active` is `1`/`0`/`true`/`false`/`"1"`/`"0"`; every refusal reads `Invalid <field> value: <json> (…)` |
| `Rule.fromObject(obj)` / `rule.toObject()` | Conversion |
| `rule.readPaths()` | Every data path the rule reads, as `{path, where, as}`: its `target`, then each `{{ }}` reference in its `criteria`, then for each sub-rule its `depends` and references, in the order written. `where` is text, the rule's sequence (`"3"`) or the sub-rule's (`"3.1"`); `as` is `target`, `depends` or `criteria`. Values written in the rule are left out. An authoring aid, with `listPaths()` |
| `Rule.normalizeJson(input, field, parent)` | Decodes stored JSON text and validates `target`, `sub_rule` and `reaction`. `parent` is the rule's sequence, needed for `sub_rule` alone: each sub-rule's sequence is held to it. `criteria` text is always JSON; text that isn't is refused |
| `Rule.criteriaProblem(operator, criteria, depends)` | The operator's criteria notation ([operators](operators.md#criteria-notation)), the same in `Rule.php`; also used by the editor's validator |
| `Rule.tagsProblem(tags)` | Why a rule's tags are refused, or `null`: `[index, why]`, the index `null` for the list itself. At most `Rule.MOST_TAGS` (20), each text of 1 to `Rule.TAG_MAX` (40) characters, no whitespace at either end (`EDGE_SPACE`), no line break or control character (`TAG_BREAK`), none twice compared without case (a regular expression's `iu`, Unicode simple case folding). The constructor refuses on it, and the Rule Editor checks a tag with it as it is added. `Rule::tagsProblem()` in `Rule.php` |
| `Rule.normalizeText(v, field)` | `pass`, `fail`, `warn`, `description`, `updated_by`: text or null only (anything else is refused); trimmed; blank or `'null'` (any case) becomes `null` |
| `Rule.message(v, field, required, why)` | A message as `normalizeText` reads it, refused when `required` and it reads as `null`: `pass` and `fail` always, `warn` when `on_fail` or `on_pass` is `WARN`, for a rule and a sub-rule alike. `Rule::message()` in `Rule.php` |
| `Rule.trimText(v)` | Trims exactly PHP's `trim()` set (space, tab, newline, carriage return, NUL, vertical tab), never Unicode spaces, so the ports read pasted text alike |
| `Rule.validateSubRule(sub, parent)` | `parent` is its rule's sequence (`5`, for a sub-rule `5.1`). An object with `active`, `sequence`, `depends` (non-empty strings), an `operator_name` from the catalog, `criteria`, `on_fail`, `on_pass` and `fail`; its `pass`, `fail` and `warn` read and required as a parent's are (`Rule.message`) and kept as read; its reactions held to the reaction structure |
| `Rule.validateReaction(r)` | An object with `action` and `on_condition` from their enums and `ids`, a non-empty array of non-blank strings; `readonly`, `hide` and `remove` need a `scope` from its enum, `script` and `call` take none; a `script` holds one entry, a `call` handler names (`HANDLER_NAME`), none twice. `Rule.php` refuses the same, with the same message |

## RuleManager

`createLogicTapcraft({ transport })` builds it as `logicTapcraft.ruleManager`; it is the default `rules`.

| Method | Backend action |
|---|---|
| `getTapRules(type, area)` | `get_tap_rules`, with `type` and `area` (the shipped `httpTransport` posts them to `endpoints.tapRules`). The backend answers `{ success: true, data: [rows] }`, the rules of that exact (type, area); `getTapRules` filters nothing itself, and the engine skips an inactive row. Resolves the rows as the backend sent them: the engine reads each through `Rule`. **Rejects on a failed load. Resolves `[]` for an area with no rules.** A `rules` function of your own must do the same: `[]` for a failed load would read as a clean pass |
| `getAllRules()` | `get_all_logictapcraft_rules`, a request [of your own backend](#rulemanager-your-own-backend), answered `{ success: true, data: [rows] }`. Resolves `[]` when the rules can't be loaded or a row is one `Rule` refuses, logging why; the failure is not cached, so the next call asks again |
| `updateRule(rule)` | Sends `{action: "upsert_logictapcraft_rule", data: rule}`, a request of your own backend too, answered `{ success: true }`, or `{ success: false, error }`, which rejects with that `error`. Clears the cache and resolves the answer |
| `deleteRule(id)` | Sends `{action: "delete_logictapcraft_rule", data: id}`, answered as `updateRule()` is. Clears the cache |
| `invalidateCache()` | Clears the page's tap-rules cache (each set is cached per type and area for the life of the page) |

### RuleManager: your own backend

`getAllRules()`, `updateRule()` and `deleteRule()` work only with a transport and a backend you write. The shipped `httpTransport` refuses their
requests, and no shipped controller answers them: through it, `getAllRules()` resolves `[]` and logs an ERROR, and the other two reject.
The Rule Editor uses none of them: it has [routes of its own](../guides/rule-manager.md#the-editor-as-shipped).

## DataLoader

`createLogicTapcraft({ transport })` builds it as `logicTapcraft.dataLoader`; `logicTapcraft.load()` uses it.

| Method | Description |
|---|---|
| `fetch(sourceName, key, {params, cache})` | Sends `{action: "fetch_requested_data_source", dataset_name, foreign_key, ...params}`. Cached per source, key and params for the life of the page; `cache: false` re-reads every time. **Resolves `null` when the backend answers `success:false`** with no `error_code`, or `no_record` (cached: no record is an answer); rejects, with the backend's `error_code` as `reason` and `error` as `detail`, when it answers another reason in a `200` or in an HTTP error's `responseJSON` (a `LogicTapcraftError` for a reason in `SOURCE_REASONS`, the package's `DataSourceException::REASONS`; a plain `Error` for any other, its text foreign), and when the transport fails (an HTTP error whose `responseJSON` holds an `error` and no `error_code`: a plain `Error`, `reason` `fetch_failed`, that text its `detail`). A rejection is not cached. `logicTapcraft.load()` turns either into an unavailable source. Criteria that JSON can't carry reject before the transport is asked (`JSON.stringify` would send `Infinity` as `null`): a `LogicTapcraftError`, `reason` `invalid_criteria`, in the words the PHP port's `POST /data-source` answers |
| `invalidateCache()` | Clears the data-source cache |

## Rules from a file

`createFileRuleSource(read)` is a read-only rule source over one rule file:
`{"rules": [...]}`, each rule as written (the form the demo's `rules.json` holds). `read` answers the file, parsed (a fetch, an import, rules held in memory), and is
asked for every tap's rules, so a file edited meanwhile is read as it now is. The source answers the rows of
a (type, area), matched exactly, in the file's order, each a copy; the engine orders the set and skips a
switched-off rule itself. The demo runs on it.

```js
import { createLogicTapcraft, createFileRuleSource } from '/logictapcraft/js/logictapcraft.js';

const rules = createFileRuleSource(async () => (await fetch('/rules/solar.json')).json());
const logicTapcraft = createLogicTapcraft({ rules, transport });
```

A file that is not one rejects the Tap Rules with the PHP port's words
(`Repositories\FileRuleSource`): `A rule file is a JSON object
whose "rules" is a list of rules.`, `A rule file's rules are objects: rules.1 is ["FORM_LOAD"].`, or, for a
file that escapes half a character anywhere (`"\ud800"`, which `JSON.parse` takes and PHP's parser
refuses), `A rule file's text is not valid Unicode: it holds half a character (a lone surrogate, as
\ud800).` Both
ports read a row alike, its objects kept: an object where a list belongs (`"reaction": {}`) is refused,
that row alone.

## DevLogger

| Level | Name | Use |
|---|---|---|
| 1 | CRITICAL 🛑 | Host-page failures |
| 2 | ERROR ⛔ | What went wrong: a rule that couldn't check, a rule dropped, `engine_error`, a value an operator refused (naming the rule). Names only, never data (as WARN and INFO) |
| 3 | WARN ⚠️ | Nothing failed, but something did nothing: a reaction's element not on the page, a run that could not be recorded |
| 4 | INFO ℹ️ | One `Tap Rules evaluated.` per run, the PHP port's line: the set, the verdict and its counts |
| 5 | DEBUG 🚧 | One line per rule and per sub-rule (what it read and decided), each rule dropped in full, caches, the whole result. Never on in production |
| 999 | FOCUS 🚦 | The developer's own `focus()` lines, added while working and never committed: no shipped script writes one |

Each line leads with its level's sign (`SIGNS`, exported): the theme's `--ltc-sign-*` tokens, which the
PHP port names too (`LogicTapcraft\Logging\LogSigns`). Reading a run with it, level by level, is in [DevLogger](../guides/dev-logger.md). `devLogger` is the default `logger`, a browser tool for rule authors and testers; a host can pass its own. The PHP port logs through PSR-3 instead.

| Member | What it does |
|---|---|
| `critical()` … `debug()`, `focus()` | Print at that level, when it is on: CRITICAL and ERROR through `console.error`, WARN through `console.warn`, the rest through `console.log` |
| `setLevel(...levels)` | Switches on exactly the levels given, by number or name (any case); none: logging off. Answers the levels on. A level that isn't one changes nothing and warns, listing the levels |
| `getLevel()` | The levels on, ascending |
| `capture(true)` / `capture(false)` | Start a fresh record of every line printed / stop, print the record once and answer it |
| `report()` | The record so far, a copy: `{ started, logs: [{ timestamp, level, args }] }`. Each argument is a JSON-safe copy taken when logged (an `Error` keeps name, message, stack, own fields and cause; a cycle reads `"[Circular]"`; a page element reads `"[INPUT#id]"`) |
| `isCapturing()`, `clearCaptures()` | Whether it is recording / empty the record |
| `levels` | The frozen level table |

`createDevLogger({ sink, clock, levels })` makes another one: `sink` is console-shaped (`log`, `warn`,
`error`), `clock` stamps recorded lines, `levels` is what starts on (default `[1, 2]`: what went wrong shows with no setup).
