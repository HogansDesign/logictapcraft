<!-- audience: adopter · depth: reference -->
<!-- summary: The PHP configuration: its keys, debug, access, the rule store, the rule cache, rule hits, the data sources' cache -->
# PHP Configuration

_Last updated: 2026-12-24 13:03:49 CST_
The PHP side's settings for one environment: where the rules are kept and where the data-source files
are. What caches the data sources' answers is your own [PSR-16](https://www.php-fig.org/psr/psr-16/)
cache, handed to `dataSources()`. It is the counterpart of the JS engine's
[`logictapcraft.config.js`](js-engine.md#tapcraft-configuration). Keep one copy per environment, out of
git, started from the package's
[`templates/logictapcraft.config.php.dist`](../../templates/logictapcraft.config.php.dist).

```php
use LogicTapcraft\Config\LogicTapcraftConfig;
use LogicTapcraft\Config\Services;
use LogicTapcraft\DataSources\FileDataSource;

$config = LogicTapcraftConfig::fromArray(require __DIR__ . '/logictapcraft.config.php');   // your app reads the file
$connectMysql = fn(array $s): PDO => new PDO($s['dsn'], $s['user'], $s['password']);
$services = new Services($config, pdo: $connectMysql);   // the connector only when a store is in MySQL

$rules = $services->rules();                       // a RuleRepositoryInterface
$data = $services->dataSources($logger, $cache);   // a DataSourceService on your PSR-16 cache (none: one for the request)
$data->register(new FileDataSource('policy', $services->dataSourceFolder(), 'policy.json', recordKey: 'foreign_key'));
```

The package includes no file of yours: your app `require`s its config and hands the array over.

---

## The keys

| Key | Holds | Left out |
|---|---|---|
| `rules` | `['store' => 'files', 'file' => '/path/rules.json']` or `['store' => 'mysql', 'dsn' => 'mysql:…', 'user' => '…', 'password' => '…']` | refused |
| `dataSources` | `['folder' => '/path']`: where the data-source files are | refused |
| `debug` | `true` or `false`: whether this environment may show detail, a foreign exception's own message (a database's, a cache's, a handler's), its trace, what a rule read. `true` only where no one outside can see. The template ships `false` ([below](#debug)) | refused |
| `practice` | The Practice Lane's store, shaped as `rules`: `['store' => 'files', …]` or `['store' => 'mysql', …]`, its own file or database, never the rules' ([the Practice Lane](../guides/practice-lane.md)); one that is the rules store is refused (below). Its data source lives beside it: the `logictapcraft_practice_data` table of that database, or `<file>.data.json` beside its file | no Practice Lane |
| `access` | The starter access control's levels, users and sections ([below](#access)) | no `access()`: pass your own `AccessControlInterface` |
| `reserved` | `['prefix' => 'LTC_', 'editable' => false]`, both settings: the reserved sets ([below](#reserved-sets)) | `LTC_`, closed to authors |
| `ruleCache` | `['enabled' => true, 'ttl' => 86400]`, both settings: Tap Rules read from your cache first, deployed by the rule author ([below](#the-rule-cache)). The template ships it off, a day's `ttl` ready | off: every evaluation reads the store |
| `hits` | `['keepDays' => 90, 'php' => true, 'practice' => false]`, all three settings: each evaluation recorded, a run and a hit per parent rule, in MySQL beside the rules ([below](#rule-hits)). The template ships it closed in a comment | nothing recorded |

| Setting | Kind |
|---|---|
| `file`, `folder` | A path: text, not blank |
| `dsn` | A PDO DSN that starts `mysql:` |
| `user` | Text, not blank |
| `password` | Text, which may be empty; read it from the environment (`getenv()`), never write it in the file. A refusal never shows it |

Keep every `file` and `folder` outside your web root, as the template's `storage/` beside the config:
a file the web server serves hands out your rules or your data to anyone who asks for it.

Read `user` and `password` with a bare `getenv()`: a variable that is not set is `false`, which is refused naming the setting. A fallback such as `?: ''` would turn a missing variable into a blank one.

**The template** keeps the MySQL store open, its user and password read from `LOGICTAPCRAFT_DB_USER` and `LOGICTAPCRAFT_DB_PASSWORD`, and the files store in a `/* … */` comment: for a host that keeps no database, put the MySQL store's array in a comment and open the files one. Keep one `rules` key open, since a second would replace the first.

**Strict.** An unknown key, a store that isn't one (`'Files'` is not `'files'`), a setting missing or
of the wrong kind, or a store whose PHP extension isn't loaded (`mysql` needs `pdo_mysql`) is refused
with an `InvalidArgumentException` naming it. Nothing is defaulted.

**A practice store is never the rules store.** The Practice Lane's store is a scratch space its authors change
and empty freely, so `fromArray()` refuses a `practice` that is the `rules` store: `Invalid LogicTapcraft config
practice: it is the rules store (…)`. One store is:

| Store | The same when | Still apart |
|---|---|---|
| `files` | The same path, read as one: `.` and `..` resolved, repeated slashes as one, the folder's symlinks followed when it exists; or the practice store's data file (`<file>.data.json`) is the rules file | Another name, or a name in another case |
| `mysql` | The same database, read from the DSN: `host` in any case, `port` (3306 when not given), `unix_socket`, `dbname`, in any order and with any spacing; the user, password and charset aside | Another `dbname` (in any case), host or port |

A host's other names (`localhost` and `127.0.0.1`, a DNS alias) are not caught: give the practice store
its own database by name.

`describe()` says where each store lives, for a page that shows it: `['rules' => 'files: /srv/rules.json',
'dataSources' => 'files in /srv/data', 'practice' => null]`, or `'MySQL: mysql:host=db;dbname=app'` for a
MySQL store; `practice` is `null` when the config names none.

## Debug

`debug` is required, `true` or `false` and nothing else (`1`, `'false'` and `null` are refused), so
every environment states it. A host reads it as `$config->debug`, or alone with
`LogicTapcraftConfig::debugSetting($array)` for a part built before the stores or without their secrets (a
logger, a site that reads only `access`).

Tapcraft reads it through `$services->logger($yours)`: your PSR-3 logger behind
`Logging\DebugGate`. Hand that to every controller: each requires a logger (a PSR-3 `NullLogger` logs
nothing), and `dataSources()` logs through it already:

| | Off (the template) | On |
|---|---|---|
| CRITICAL, ERROR, WARNING, NOTICE, INFO | Every line, its fixed text and names: a type, an area, a source, a reason code, a count, the class of any exception, Tapcraft's own included (`PDOException`, `InvalidRule`): an answer carries our own text, the log never does | The same lines, decorated: the exception whole (its message, trace and cause), the context's `debug` key (a cache key) |
| DEBUG | None | Every line: what a rule read, its criteria, what a source was asked with |
| Answers | `engine_error` gives a foreign exception's [fixed fallback](results-and-failure-semantics.md#engine_error); a 500's body its fixed text | `engine_error` may carry its text, and so may the `detail` of a 500 from the Rule Editor's and the Practice Lane's controllers (the rule API's 500 never does) |

Among the INFO lines, every rule saved or deleted through the editor, the Practice Lane or the rule API is
one line, `LogicTapcraft rule saved.` or `LogicTapcraft rule deleted.`, with `section`, `id`, `type`, `area`,
`sequence` and `user` (who did it).

### The log lines

Every line's text is fixed; what varies is in its PSR-3 context. With `debug` off an `exception` is its
class alone, as text (`"PDOException"`): a logger that reads `exception` as a Throwable gets a string there,
so read it as either. A `debug` key is dropped; DEBUG lines are written only with it on.

| Level | Line | Context | When |
|---|---|---|---|
| ERROR | `LogicTapcraft could not evaluate: proceeding UNCHECKED.` | `type`, `area`, `message`, `exception` | Nothing was checked: the rule store failed, or a throw past the rules. Alert on `UNCHECKED` |
| ERROR | `LogicTapcraft Tap Rules are EMPTY: nothing was enforced. The area has no rules, or all are inactive.` | `type`, `area` | A set with no active rules |
| ERROR | `Rule could not be evaluated and was SKIPPED; the rest of the set still applies.`, `Rule could not be read and was SKIPPED; …`, `sub_rule could not be evaluated and was SKIPPED; its siblings still apply.` | `rule` (`id`, `sequence`), `reason`, `context` | A rule or sub-rule dropped out, as in `engine_error.dropped` |
| ERROR | An operator's own line, `<operator>() - …` (`num_<=() - Left operand is not a number`) | `rule` | An operator could not compare what it read |
| ERROR | `A data source could not be loaded; the rules that read it drop out.` | `type`, `area`, `source`, `reason` | `POST /evaluate` could not load a source |
| ERROR | `A data source is not JSON: the rules that read it drop out; the rest of the set still applies.` | `source`, `problem` | A source holds a value JSON cannot carry |
| ERROR | `A data source could not be read; it is answered fetch_failed.` | `source`, `exception` | `POST /data-source/{name}`: the source failed |
| ERROR | `A data source request failed outside its source; it is answered fetch_failed.` | `source`, `exception` | `POST /data-source/{name}`: anything else failed |
| ERROR | `Data source broke its contract: validate() threw something other than a DataSourceException.` (or `getCacheTTL()`, `getCacheKey()`, `fetch()`) | `source`, `exception` | Your source threw a foreign exception; answered `fetch_failed` |
| ERROR | `A data source could not be refreshed; its last copy stands.` | `source`, `key`, `exception` or `reason` | The `Refresher`: your feed threw, answered what is not JSON, or the cache kept nothing |
| ERROR | `A call reaction handler failed; the verdict stands.` | `type`, `area`, `handler`, `sequence`, `exception` | Your handler threw |
| ERROR | `LogicTapcraft editor request failed`, `LogicTapcraft practice request failed`, `LogicTapcraft practice data request failed`, `LogicTapcraft practice Tapcraft Source request failed`, `LogicTapcraft practice sandbox request failed`, `LogicTapcraft rule API request failed` | `method`, `action` (the API: `path`), `exception`; the editor's adds `section` and `user`, the practice data's `user` | A request answered 500 |
| ERROR | `LogicTapcraft practice could not put its rules back.` | `user`, `ids`, `exception` | An import or a Transfer a copy failed part-way, and putting its rules back failed too: the rules `ids` may be left in the practice store. Logged beside the failure answered |
| ERROR | `A Tapcraft Source could not be read for the Practice Lane.` | `source`, `reason`, `exception` | A pick or an import of its worked rules: answered `503`, nothing opened or imported |
| ERROR | `The rule hits could not be read for the report.` | `section`, `days`, `user`, `exception` | The Rule Hits report: your hits store failed; answered `503 HITS_FAILED` |
| WARNING | `No handler is registered for a triggered call reaction; it did nothing.` | `type`, `area`, `handler`, `sequence` | A call names a handler you did not register |
| WARNING | `Data source cache could not be read; the source is asked instead.` | `source`, `exception`, `debug` (`key`) | Your PSR-16 cache failed on read: one line, though its write may fail too |
| WARNING | `Data source cache could not keep the answer; the next request asks the source again.` | `source`, `exception` or `reason`, `debug` (`key`) | Your cache refused a write |
| WARNING | `A failed refresh could not be counted: the cache is down.` | `source`, `key`, `exception` | The `Refresher`, beside its ERROR line: the Breaker could not count the failure |
| WARNING | `LogicTapcraft editor save failed; it is tried once more.` | `section`, `type`, `area`, `sequence`, `user`, `exception` | Another save reached the set at the same moment and nothing was stored (the store threw `WriteConflictException`); placed once more. Any other failure is never retried |
| ERROR | `A tap's rules could not be read for the browser.` | `type`, `area`, `exception` | `POST /tap-rules`: the store failed; answered `503 RULES_UNAVAILABLE` |
| ERROR | `The rule cache could not forget what was deployed.` | `section`, `type`, `area`, `user`, `exception` | A Deploy or Re-Deploy the cache could not make; answered `503 RULE_CACHE_FAILED` |
| WARNING | `The rule cache could not be read; the Tap Rules are read from the store.` | `type`, `area`, `exception` | Your cache failed on read; the evaluation goes on |
| WARNING | `The rule cache could not keep a tap's rules; the next evaluation reads the store again.` | `type`, `area`, `exception` | Your cache refused a write |
| WARNING | `The rule cache held something unreadable for a tap's rules; they are read from the store again.` | `type`, `area` | Not a set Tapcraft kept; replaced |
| WARNING | `Rule hits could not be recorded; the verdict stands.` | `type`, `area`, `exception`; `POST /evaluate` adds `message`, a page's run `port` | The recorder failed; the result is answered as it would have been |
| WARNING | `Old rule hits could not be cleared; the run was recorded, and the next purge tries again.` | `type`, `area`, `exception`; a page's run adds `port` | The run is kept; only the clean-up failed |
| WARNING | `LogicTapcraft editor change hook failed` | `section`, `event`, `id`, `exception` | Your change hook threw; the save stands |
| INFO | `Tap Rules evaluated.` | `type`, `area`, `success`, `conclusion_by`, `rules`, `warnings`, `engine_error` | Every `POST /evaluate` whose Tap Rules could be read; one whose store failed writes the `UNCHECKED` line in its place |
| INFO | `LogicTapcraft rule saved.`, `LogicTapcraft rule deleted.` | `section`, `id`, `type`, `area`, `sequence`, `user` | Every rule saved or deleted through the editor, the Practice Lane or the rule API |
| INFO | `LogicTapcraft Tap Rules deployed.`, `LogicTapcraft Tap Rules all deployed.` | `section`, `user`; Deploy's `type`, `area` | Every Deploy and Re-Deploy |
| DEBUG | `Tap Rules read from the rule cache.`, `Tap Rules read from the store and kept in the rule cache.` | `type`, `area`, `rules`; the second `ttl` | Each tap's rules read with the rule cache on |
| DEBUG | `Rule evaluated:`, `sub_rule evaluated:` | `rule`, `operator`, `target` or `depends`, `read`, `criteria`, `passed`, `checked` (the check in words: `request.days num_<= [10]`), `references` (the value behind each `{{ }}` reference) when its criteria hold one, and `message` (the text its outcome shows: its `warn` on a `WARN` branch, else its `pass` or `fail`) | Each rule and sub-rule that ran |
| DEBUG | `Rule is inactive and was skipped: an inactive rule never runs.`, `sub_rule is inactive: presented as a pass, never evaluated.` | `rule` | Each one switched off |
| DEBUG | `The rule dropped, in full:` | the `engine_error.dropped` entry | Beside each SKIPPED line |
| DEBUG | `A data source could not be loaded: what it was asked with.` | `type`, `area`, `source`, `criteria`, `detail`, `exception` | Beside its ERROR line |
| DEBUG | `regex() - The pattern is outside the shared regex syntax:` | `outside`, `pattern`, `rule` | A pattern only PCRE reads |

The JavaScript engine writes the same lines where it has the same event, in the same words ([the
DevLogger](../guides/dev-logger.md#reading-a-run)).

The engine and the controllers know the switch from the logger they are handed (`DebugGate::on()`): a
logger handed in directly, not through `logger()`, is debug off, and each puts it behind a gate with
debug off (`DebugGate::gate()`), so no DEBUG line and no foreign exception's text reaches it. An exception Tapcraft throws
implements `Exceptions\LogicTapcraftException` (a stored rule `Models\Rule` refuses is an `InvalidRule`): an answer shows its text
whatever `debug` says, and the log gives its class alone unless `debug` is on, since its text may quote
the values it refused. Your logger decides where the lines go; with `debug` off nothing it is handed
holds a foreign exception's text. Your own log can follow the same switch, writing no debug file at
all while it is off.

## Access

Tapcraft has no login, password or session, and never decides who someone is. Every section of the
shipped starter code asks an `Access\AccessControlInterface` first, and refuses with `403` otherwise:

| Section | Asked by |
|---|---|
| `demo` (`AccessControlInterface::DEMO`) | your demo's server side, if you mount one |
| `practice` (`::PRACTICE`) | `PracticeController`, `PracticeDataController`, `PracticeSourcesController`, `PracticeSandboxController`: [the Practice Lane](../guides/practice-lane.md) |
| `rules` (`::RULES`) | `EditorController`, `RuleApiController`: [Rule Manager](../guides/rule-manager.md) and [rule administration](http-api.md#rule-administration) |

| Method | Answers |
|---|---|
| `user()` | who is acting on this request: your signed-in user, as text, read from your own sign-in (Tapcraft decides no one's identity); `''` when there is none, and a section answers 403 `NO_USER` for it, or for only spaces, and 403 `USER_TOO_LONG` for one longer than 255 characters (what `updated_by` keeps). It is what a save records in `updated_by`, and is never checked for a form: an email address, a login or an id. One that throws is answered as any failure, 500, the cause in your log |
| `allows($user, $section)` | whether that user may use that section. A user or a section it does not know is refused |

**Implement it over your own ACL** (your roles table, your directory, your framework's gates) and pass it
to the controllers. Ask the same for sections of your own (your admin pages, your tools).

The package's `Access\ConfiguredAccessControl` is starter code, hard-coded from the config's `access` key
only to show how and where yours plugs in; `$services->access(fn(): string => $currentUser->email)` builds
it, acting as whoever the function answers on each request. Built directly (`new
ConfiguredAccessControl($settings, $who)`), it checks its settings the same way, so a level that is not
in `levels` is refused when it is built, never read as a level. The template ships three levels:

```php
'access' => [
    'levels' => ['DEMO', 'PRACTICE', 'ADMIN'],            // lowest first; each includes those before it
    'users' => [
        'demo@logictapcraft.pkg' => 'DEMO',
        'student@logictapcraft.pkg' => 'PRACTICE',
        'admin@logictapcraft.pkg' => 'ADMIN',
    ],
    'sections' => ['demo' => 'DEMO', 'practice' => 'PRACTICE', 'rules' => 'ADMIN'],
],
```

| Setting | Holds | Checked |
|---|---|---|
| `levels` | the level names, lowest first: a user granted one may use every section that asks for it or a lower one | a list of names, not blank, none twice |
| `users` | each user's one level | each a user (text, no surrounding space) => a listed level |
| `sections` | the level each section asks for | each a section name => a listed level |

A refusal is `{error, error_code}`: `NO_USER` (`The host did not supply the current user (updated_by).`)
when `user()` is `''`, `USER_TOO_LONG` (`The host supplied a user of 300 characters; at most 255 are kept (updated_by).`)
when it is longer than 255 characters, `NOT_ALLOWED` (`The user "student@logictapcraft.pkg" may not use the rules section.`)
otherwise. `LogicTapcraftConfig::accessSettings($config['access'])` checks the `access` value alone, for a page that gates
by the same settings without the rest of the config. `EvaluationController` asks nothing: where Tap Rules
are evaluated is yours to choose.

## Reserved sets

A rule whose type **or** area starts the reserved prefix is in one of Tapcraft's own sets of Tap Rules: the demo's
(`LTC_DEMO_FORM_LOAD · TIME_OFF_REQUEST`), or a Tapcraft Source's worked rules (`LTC_NWS_ALERTS · APPROVAL`). Name your own sets without it. The Practice Lane's store names no
reserved sets: a copy imported there (`LTC_DEMO_FORM_LOAD_COPY`) is the author's to change.

| Setting | Kind | What it does |
|---|---|---|
| `prefix` | text with no spaces; `LTC_` as shipped | What a reserved type or area starts with, matched exactly: `ltc_demo` and `SCORE` are not reserved |
| `editable` | `true` or `false`; `false` as shipped | `false`: the Rule Editor and the rule API (the `rules` section) refuse to save a rule into a reserved set, change one or delete one (`error_code: RESERVED`), so a shipped demo is never changed or deleted by a slip. `true`: your authors may edit them like any other |

Only those two controllers are held to it, through the `ReservedSets` you hand them (`$services->reserved()`;
one built without it keeps `LTC_` closed). The Practice Lane writes to its own store, and your own code
that saves through a repository writes any rule.

```php
$controller = new EditorController($services->rules(), $access, $services->logger($logger), reserved: $services->reserved());
```

## What `Services` builds

| Asked for | Builds |
|---|---|
| `rules()` | `Repositories\JsonFileRuleRepository` on the file (`files`), or `Repositories\RuleRepository` on the PDO your `pdo` connector answers (`mysql`); once |
| `practice()` | the practice store, built as `rules()` builds the rules' (a MySQL one through the same `pdo` connector, handed the practice store's settings); once. Refused when the config names no `practice` |
| `practiceData()` | the Practice Lane's data sources (one per user, `find($student)`, `save($data, $student)`, `attachRule($student, $ruleId)`), beside the practice store: `Repositories\PracticeDataRepository` on a connection of its own, your connector handed the practice store's settings (`mysql`), or `Repositories\JsonFilePracticeDataRepository` on `<file>.data.json` beside its file (`files`, `JsonFilePracticeDataRepository::besideRules()`), given the practice store's rules; once. A student is any UTF-8 text but blank, of at most 255 characters (the `student_email` column's width, `PracticeData::studentProblem()`); `attachRule()` refuses a rule the practice store does not hold (`Rule N is not in the practice store: only a rule the store holds is attached to a data source.`), never a quiet no-op. Refused when the config names no `practice` |
| `dataSources($logger, $cache)` | a `DataSourceService` with no sources (you register yours) on your PSR-16 cache, or with none on a `DataSources\MemoryCache` for the request |
| `dataSourceFolder()` | the folder as it is on disk; refused when it isn't one |
| `access($who)` | `Access\ConfiguredAccessControl` on the config's `access`, acting as whoever `$who` answers ([access](#access)); refused when the config names no `access` |
| `reserved()` | `Editor\ReservedSets` on the config's `reserved`, or `LTC_`, closed, when it names none ([reserved sets](#reserved-sets)): pass it to `EditorController` and `RuleApiController` |
| `ruleCache($cache, $logger)` | `Repositories\TapRulesCache` over `rules()` on your PSR-16 cache when the config's `ruleCache` is on, else `null` ([the rule cache](#the-rule-cache)): pass it to `EditorController` for Deploy and Re-Deploy. A `MemoryCache` is refused |
| `tapRules($cache, $logger)` | where evaluations read Tap Rules: `ruleCache(…)` when on, else `rules()`. Pass it to `EvaluationController` and `TapRulesController` |
| `ruleHits()` | `Hits\RuleHitRepository` in the rules store's database, keeping `hits.keepDays`, when the config has `hits`, else `null`; once ([rule hits](#rule-hits)) |
| `phpHits()` | `ruleHits()` when `hits.php` is on, else `null`: pass it to `EvaluationController` as `hits:` |
| `practiceHits()` | `Hits\RuleHitRepository` in the practice store's database when `hits.practice` is on, else `null`; once: pass it to `PracticeController` |
| `ruleHitsReport()`, `practiceHitsReport()` | each store's recorder as its report (`Hits\RuleHitsReportInterface`), or `null`: pass it to that store's `EditorController` as `hitsReport:` (`PracticeController` passes its own) |

A request that never reads a rule opens nothing. **The package opens no connection of its own.** The
`pdo` connector is your function (`$connectMysql` above): it is handed a store's settings and answers
the connection. Each MySQL repository asks it once, when first used: `rules()`, `practice()` and
`practiceData()` each hold a connection of their own, so the Practice Lane on MySQL opens two, one for its
rules and one for its data sources, both with the practice store's settings. Each hit recorder holds one more, so
a record never shares a transaction with a rule's save.

A config that names `mysql` with no connector is refused when the rules are first asked for; a
connector that answers something other than a `PDO` is refused too.

## The rule store as a file

For a host with no database. Two kinds, for two jobs:

| Class | Holds | For |
|---|---|---|
| `Repositories\FileRuleSource` | one rule file (`{"rules": [...]}`, each rule as written), read-only | evaluation: rules delivered as files, the demo ([PHP engine](php-engine.md)) |
| `Repositories\JsonFileRuleRepository` (`rules.store = 'files'`) | the stored rows, ids and all, written whole on each save | an editor's store: Rule Manager and the Practice Lane on a host that keeps no database |

`JsonFileRuleRepository` keeps every rule in one JSON file, as the rows the `logictapcraft_rule` table would
hold, in the same stored form: written by `RuleRepository::toRow()` and read by `fromRow()`, so a rule
reads the same from the file as from MySQL ([rule schema](rule-schema.md)).

```json
{
  "about": "A LogicTapcraft rule store: …",
  "next_id": 8,
  "rows": [
    { "id": 1, "active": 1, "type": "FORM_LOAD", "area": "TIME_OFF_REQUEST", "sequence": 1,
      "target": "[\"page.title\"]", "operator_id": 11, "criteria": "[\"Time Off Request\"]",
      "sub_rule": "[{…}]", "on_fail": "LOG", "on_pass": "CONTINUE", "reaction": null,
      "pass": "…", "fail": "…", "warn": null, "description": "…",
      "updated_by": "…", "updated_at": "2026-11-22 18:00:00", "created_at": "2026-11-22 18:00:00" }
  ]
}
```

| | |
|---|---|
| Operators | By id, from the package's `database/operators.json`: the schema file's catalog, row for row (a test holds them equal). An id the catalog lacks reads as `operator_name` null, as MySQL's `LEFT JOIN` reads it |
| The file | Its folder must exist; the file is created by the first save. Reading writes nothing |
| Placement | As `RuleRepository` in MySQL: a (type, area, sequence) used once, `place()` and `delete()` numbering a set 1 … n, `save()` refusing what would leave a gap, a moved rule's sub-rules renamed with it |
| Writers | Each call holds a lock on `<file>.lock` (shared to read, exclusive to write; the operating system's `flock`, held only while the call runs and released when its process ends, however it ends, so a lock is never left stale and there is nothing to clear; the `.lock` file itself holds nothing, and deleting it is safe whenever no call is running) and reads the file whole, its history only for `history()` or a write (every other read answers from the rules alone); a call that writes replaces it whole (a new file renamed over the old), so a reader never sees half a write |
| Memory | A store keeps what it last read or wrote, keyed by a hash of the file's bytes, and decodes the file again only when those bytes change (another store, another process, a hand edit): saving many rules in a row through one store decodes the file once. Each call hands out its own copy, so changing a rule you were given changes nothing the store keeps. Decoding takes more memory than the file: at its peak about 8 times the file's size to read it, and 12 to save (measured on PHP 8.5: 69 MB and 94 MB for 10,000 rules, 8 MB; 287 MB to save 500 rules with 50 revisions each, 23 MB). Past about 10 MB a save can need more than PHP's usual 128 MB `memory_limit`: raise it, or keep the rules in MySQL |
| Failure | A call that throws writes nothing: a `place()` refused after it shifted the set keeps none of it. A file that is not a store, an id held twice or past `next_id`, or a row that is not what its column says is refused, naming it (a history entry by `history()` and a write, the calls that read it); nothing is repaired |
| Ids | Never given out twice: `next_id` only grows |

Edit the file through the repository (Rule Manager), not by hand.

## The rule cache

The rule author decides when a saved rule reaches the evaluations. With `ruleCache` on, every tap's rules
an evaluation reads (`POST /evaluate`, and the browser's through `POST /tap-rules`) comes from your PSR-16
cache first; a save changes the store and never the cache. The evaluations read what is saved when the
author deploys it in the Rule Editor (**Deploy**, a rule's whole set; **Re-Deploy**, every set) or when the
set's `ttl` runs out, whichever comes first.

```php
'ruleCache' => [
    'enabled' => true,
    'ttl' => 86400,      // a day: the longest a saved rule waits when no one deploys it
],
```

| Setting | Kind | What it does |
|---|---|---|
| `enabled` | `true` or `false` | On, evaluations read through the cache and the Rule Editor shows Deploy and Re-Deploy. Off, every evaluation reads the store and the buttons are gone |
| `ttl` | whole seconds, 1 or more | How long a set is kept before it is read from the store again |

Hand `$services->tapRules($cache, $logger)` to `EvaluationController` and `TapRulesController`, and
`$services->ruleCache($cache, $logger)` to `EditorController` ([PHP engine › the rule
cache](php-engine.md#the-rule-cache)). The cache must outlive a request and be shared by every server that
evaluates (Redis, Memcached, or on one machine a [`FileCache`](#a-cache-kept-as-files)); a `MemoryCache` is refused. Tap Rules are kept under `ltc_rules_`, a
generation, the set's token and a hash of the type and area; Re-Deploy writes a new generation
(`ltc_rules_generation`), and Deploy writes the set a new token (`ltc_rules_set_` and the hash), so nothing else you
keep in the same cache is touched. Each is a few bytes: the generation is kept with no `ttl`, a set's token for the `ttl`, so a
name asked for once leaves nothing behind.

**Right after a Deploy or Re-Deploy** (or a `ttl` running out), each evaluation in flight that finds its set
missing reads it from the store once and keeps it: one read of one set per evaluation, until one is kept. The
old set is never served meanwhile, so the next evaluation reads what is saved, as Deploy promises. An
evaluation that read the store just before a Deploy keeps what it read under the set's old token, where no
evaluation looks: it never serves the old rules after the Deploy. Servers starting with an empty cache settle on
the one generation, and the one token for each set, that the cache keeps.

**Rules delivered as files.** A rule file a release puts in place, or a write made outside the editor
(SQL, a script), lands in the store the same way a save does: the evaluations read it after Re-Deploy, or
within the `ttl`. Press Re-Deploy as the release's last step to make it live at once.

## Rule hits

Which rules are never met, which are met hardest, which keep deciding the set, and what each costs: with `hits`
on, every evaluation is recorded, as a run (its verdict, its time; never its result) and a hit per parent rule (passed, failed or
dropped out, whether it decided the set, the first of its sub-rules that did not pass, its own time), in the
tables the schema file builds beside the rules ([rule schema › rule hits](rule-schema.md#rule-hits-logictapcraft_rule_runs-and-logictapcraft_rule_hits)).

```php
'hits' => [
    'keepDays' => 90,     // a run is kept this long, then cleared by the recorder: 1 to 3650
    'php' => true,        // the PHP engine records its evaluations
    'practice' => false,  // the Practice Lane records its runs too, in its own store's database
],
```

```php
$evaluation = new EvaluationController($sets, $dataSources, $services->logger($logger), hits: $services->phpHits());
// or your own call: the engine times, you record
//     $engine = new LogicTapcraftService(…, where: ['type' => $type, 'area' => $area], timed: true);
//     $result = $engine->runEvaluation();
//     if ($result['conclusion_by'] !== 'engine') {      // the engine could not evaluate the set: no run
//         try {
//             $services->phpHits()?->record(new Run($type, $area, 'php', $result, $elapsedUs, $engine->ruleElapsedUs()));
//         } catch (Throwable $e) {                       // a record that fails never costs you the result
//             $logger->warning('Rule hits could not be recorded; the verdict stands.', ['type' => $type, 'area' => $area, 'exception' => $e]);
//         }
//     }
```

`EvaluationController` holds that guard and that `try` for you. In a call of your own they are yours: `record()` and `Run` throw.

| Rule | Detail |
|---|---|
| MySQL only | Refused when `rules` is files (`the rules store is files`), and `practice` on unless the practice store is MySQL. A recorder of your own can implement `Hits\RuleHitsInterface` |
| Never changes a verdict | Through `EvaluationController`, a record that fails (the database down or full, the tables missing) is a `WARNING`, `Rule hits could not be recorded; the verdict stands.`, and the result is returned as it would have been |
| A clean-up that fails | The run is kept, and a `WARNING` of its own says so: `Old rule hits could not be cleared; the run was recorded, and the next purge tries again.` |
| Timed, never in the result | The run from before its data sources load (`EvaluationController` times it; your own call times it from then) and each parent rule with its sub-rules (`timed: true`, read back by `ruleElapsedUs()`), in microseconds. Off, nothing is timed. The engine records nothing itself: its caller records once the result is computed, before it answers (within the request's time). A set it could not evaluate at all is no run |
| What is kept | A run's set, engine, verdict, deciding sequence and time, and a hit per parent rule: never the result, its data or its messages ([Rule Hits › what is kept](../guides/rule-hits.md#what-is-kept-and-for-how-long)) |
| Self-pruning | Runs older than `keepDays` are cleared on one record in 100 (`RuleHitsInterface::PURGE_EVERY`, by run id: a MySQL whose `auto_increment_increment` is not 1 clears on reports alone) and before each report, at most 1,000 at a time (`PURGE_BATCH`), their hits with them. The report's connection needs `DELETE` |
| Only its own set's rules | A page's run (port `js`) whose hits name a rule outside its `type` and `area` (or no rule) is refused, `InvalidArgumentException`, nothing of it written. The PHP engine's own runs are not asked |
| One connection more | Each recorder opens its own connection the first time it records |
| The report | `new EditorController(…, hitsReport: $services->ruleHitsReport())`: `POST {editor}/hits` answers it, and the starter `LogicTapcraftHitsReport` draws it ([Rule Hits](../guides/rule-hits.md)) |
| The browser's runs | With the JS config's `hits: true`, each run of the JS engine is sent to `POST /hits`: mount `new HitsController($services->ruleHits(), $services->logger($logger))` there, handed the body and its `Content-Type` ([JS engine › rule hits](js-engine.md#rule-hits)). `ruleHits()` records whatever `hits.php` says: each engine has its own switch |

## The data sources' cache

`DataSourceService` takes any PSR-16 cache (`Psr\SimpleCache\CacheInterface`): the one your app
already runs (Redis, APCu), or one of the package's: [`FileCache`](#a-cache-kept-as-files), kept in a folder you name, or
`MemoryCache`, which lasts for one request. Each
answer is kept for its source's `getCacheTTL()` in seconds, under `logictapcraft_source_` and 40 hex
digits (a hash of the source's name and its `getCacheKey()`), a key every PSR-16 cache must accept.
What a cache hands back is checked as JSON, as a fresh answer is
([data sources](data-sources.md#a-data-source-is-json)). A cache that fails is never an error: a `get()` that
throws (the server is down, a PSR-16 `CacheException`, a corrupt entry) is a miss and the source is asked; a
`set()` that throws or answers `false` keeps nothing and the answer is returned. Each is a `warning` in the log.

A [shelved source](data-sources.md#a-source-on-someone-elses-service) keeps its own copies in the cache you give its
`Shelf`, under `logictapcraft_shelf_`, and its `Breaker`'s counts under `logictapcraft_breaker_`, each with 40 hex digits.
That cache is not optional: with it down, the source is `fetch_failed`.

### A cache kept as files

`DataSources\FileCache` is a PSR-16 cache that needs no server and no PHP extension: each entry is a file in a folder you
name. Hand it wherever Tapcraft takes a cache: the data sources', a `Shelf`, the rule cache.

```php
$cache = new LogicTapcraft\DataSources\FileCache('/var/lib/your-app/cache');
```

| | |
|---|---|
| The folder | Anywhere you like. You make it; one that doesn't exist is refused. Keep it out of what your web server serves, and let only your app and its timer write there: **whoever can write there can change what your rules read** |
| Who shares it | Every process on the machine that names the folder. Several servers need a disk they share, or another cache |
| Who writes | If your timer runs as another user than your app, both must be able to write to the folder, and read and write each other's files |
| How long | Each entry's own TTL, in seconds; with none, until it is deleted. One that ran out is a miss, and its file is removed |
| What it keeps | `null`, text, numbers, `true` and `false`, arrays and `stdClass`, nested up to 200 levels. Anything else is not kept: `set()` answers `false`, as it does when the disk refuses |
| While it is written | A reader finds the old entry or the new one, never half of one. A damaged file is a miss |
| `clear()` | Deletes every entry, whoever wrote it, and no other file in the folder |
