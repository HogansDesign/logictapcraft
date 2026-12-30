<!-- audience: adopter · depth: reference -->
<!-- summary: Structure, the rule stores and the rule cache, `DataSourceInterface`, exceptions, server-side evaluation -->
# PHP Engine

_Last updated: 2026-12-29 15:42:48 CST_
The PHP port serves three jobs:
- rule CRUD for Rule Manager;
- data-source fetches for the JS `DataLoader`;
- **server-side evaluation**, for clients that have no browser (scheduled jobs, other services).

It reaches the same verdict as the JS engine on the same rules and data, wherever the two languages allow;
where they don't, the difference is stated ([two engines › where the engines differ](../concepts/two-engines.md#where-the-engines-differ)).
It runs `call` reactions through the host's handlers.

---

## Structure

The package's `src/` (namespace `LogicTapcraft\`, PSR-4), with the JS semantics.

| Class | What it does |
|---|---|
| `Services/LogicTapcraftService` | Final. One tap's rules: `runEvaluation()` returns the [result shape](results-and-failure-semantics.md#result-shape) as an array and never throws. Its `unavailable` argument (source name → `DataSourceException::unavailable()`) names the sources that could not be had; a source handed to it that is not [JSON](data-sources.md#a-data-source-is-json) joins them. The rules that read one drop out, each named in `engine_error`, and the rest still apply ([a source that can't be had](data-sources.md#a-source-that-cant-be-had)); `engineUnevaluated($reason)` builds the `engine_error` result for a host that fails before evaluating |
| `Services/EvaluationMethod` | Final. The 21 operators ([operators](operators.md)), each writing one ERROR line when it can't read what it was given, the same as the JS engine's, naming the rule. Its constructor takes the logger and an optional `DateTimeImmutable $now` for the date operators; "today" is the UTC calendar date |
| `Services/Pattern` | The regex syntax both ports share, and the matcher both use in place of their language's own ([regex patterns](operators.md#regex-patterns)) |
| `Services/Values` | Logic Tapcraft's value rules: how a value reads as a number, text, nothing or a date, and set membership. Both ports follow them |
| `Models/Rule` | The rule row, mirroring `Rule.js`: free-text `type` and `area`, JSON columns normalized, sub-rules and reactions validated |
| `Controllers/DataSourceController` | One data source's data for a host to mount at `POST /data-source/{name}` (`handle($name, $body)`), for the JS `DataLoader`: `DataSourceService::load()`, answered in the envelope. A refusal is only a `DataSourceException`'s message, reason (`DataSourceException::REASONS`) and `httpStatus()`; anything else is `fetch_failed`, its cause only in the log |
| `Controllers/EvaluationController` | Server-side evaluation for a host to mount at `POST /evaluate` (`handle()`): one tap's rules, one conclusion. It validates the request, loads its `load` sources, reads the active Tap Rules for (type, area) from a `RuleSourceInterface` (`tapRules()`: any `RuleRepositoryInterface`, or a `FileRuleSource`), hands its rows to the engine as stored, and answers the envelope. Given the raw request body, so an empty `{}` in `data_sources` stays an object. Its optional `$now` is the clock for every evaluation it answers: leave it out (the current UTC time, read at each evaluation) unless the controller lives no longer than that day, as in a test |
| `Controllers/TapRulesController` | One tap's rows for a host to mount at `POST /tap-rules` (`handle($body)`, `{"type": …, "area": …}`), for the JS engine in the browser through the shipped `httpTransport` (`endpoints.tapRules`): read from the source it is given (`$services->tapRules(…)`: [the rule cache](#the-rule-cache) when it is on, else the store), answered in the envelope, `[]` for a set with no rules. A body that is not two texts is `422 VALIDATION_ERROR`; a store that can't be read is `503 RULES_UNAVAILABLE`, its cause only in the log |
| `Repositories/TapRulesCache` | [The rule cache](#the-rule-cache): a `RuleSourceInterface` in front of your store on your PSR-16 cache, built by `$services->ruleCache(…)` when the config's [`ruleCache`](php-config.md#the-rule-cache) is on |
| `Services/DataSourceService` | The registry of data sources: validated, cached by every input, JSON out (cached or fresh) |
| `Services/JsonData` | What a data source must be: `problem($value, $path)` names the first value JSON cannot carry, or answers `null` ([a data source is JSON](data-sources.md#a-data-source-is-json)) |
| `Exceptions/LogicTapcraftException`, `Exceptions/InvalidRule`, `Exceptions/CacheKeyException` | The interface every exception Tapcraft throws implements: its message is Tapcraft's own, shown in an answer whatever `debug` says (the log gives its class alone with debug off); any other `Throwable` is foreign, its text shown only with debug on ([debug](php-config.md#debug)). A row that is not a valid rule, refused by `Models/Rule` with the message both ports share. A cache key `MemoryCache` and `FileCache` do not accept (PSR-16's invalid-argument exception) |
| `Exceptions/LogicTapcraftEngineError`, `Exceptions/UnreadableBoundException`, `Exceptions/MissingFieldException`, `Exceptions/BlankFieldException`, `Exceptions/DataSourceException` | A rule the engine can't evaluate (it drops out, an entry of `engine_error.dropped` with the exception's `reason` and `context`); a criteria reference that resolves to nothing (the rule drops out, `blank_reference`, its `path`); a field the rule reads that is not in the data (`field_missing`) or holds nothing (`field_blank`); a data source that can't answer |
| `DataSources/DataSourceInterface`, `MemoryCache`, `FileCache`, `FileDataSource` | The data-source contract, a one-request PSR-16 cache, one [kept as files](php-config.md#a-cache-kept-as-files) in a folder you name, and a ready-made file-backed source |
| `DataSources/Common/` | For a source on a service outside your organization: `ShelvedSource` and `Feed`, the two interfaces you implement, `ShelvedSourceBase`, which a `ShelvedSource` of yours extends to write only what is its own, and `Refresher`, `Shelf`, `Breaker` and `Tuning`, which keep its copies in your cache ([data sources](data-sources.md#a-source-on-someone-elses-service)). It makes no outside call: your feed does |
| `Access/AccessControlInterface`, `Access/ConfiguredAccessControl`, `Access/Gate` | Starter code: who is acting and which shipped section they may use (`demo`, `practice`, `rules`), the seam for a host's own ACL; the config-driven one that shows how; the `403` each section answers (`NO_USER`, `USER_TOO_LONG`, `NOT_ALLOWED`) ([PHP configuration › access](php-config.md#access)) |
| `Logging/DebugGate` | The config's [debug](php-config.md#debug) in front of your logger, built by `Services::logger($yours)`: with it off, no DEBUG line and no foreign exception's text reaches your logger. `gate($logger)` is how every class that logs takes its logger |
| `Logging/LogSigns` | The road sign each log level leads with, the DevLogger's and the theme's: `tag($level)` and `sign($level)`, for a host's log formatter |
| `Config/LogicTapcraftConfig`, `Config/Services` | The PHP configuration, checked, and what it names, built: the rule store, the data-source service and folder ([PHP configuration](php-config.md)) |

The engine logs through PSR-3: every class takes a `Psr\Log\LoggerInterface`, so you pass the logger you
already run. Every message is fixed text, and what varies is in the context. Hand every controller and
class `$services->logger($yours)`; what it writes with [debug](php-config.md#debug) off and on, and every
line, are in [PHP configuration](php-config.md#the-log-lines). Its dependencies are two interface-only
standards, `psr/log` (PSR-3) and `psr/simple-cache` (PSR-16). Host plumbing (the database connection, the
cache, the file log) is yours, or the starter pieces in [`backend/`](php-config.md#the-backend).

All of `src/` but `src/Access/` is the stable API; that and the starter code outside it are yours to change
([Getting Started: PHP § 6](../getting-started/php.md#6-whats-ready-made-and-whats-starter-code)). The rule
stores are [below](#the-rule-stores); the Rule Editor's server side is
[Rule Manager](../guides/rule-manager.md#the-editor-as-shipped), rule administration
[HTTP API](http-api.md#rule-administration), and the Practice Lane's routes
[the practice store](../guides/practice-lane.md#the-practice-store).

```text
src/
├── Controllers/                EvaluationController (evaluate), DataSourceController (data-source),
│                               TapRulesController (tap-rules), HitsController (hits: a page's run recorded),
│                               EditorController (rules, operators, save, history, delete, deploy, redeploy, hits),
│                               RuleApiController (rules, rule, operators, health), PracticeController (the
│                               Practice Lane's routes), PracticeDataController (its data source: data, import, reset),
│                               PracticeSourcesController (the Tapcraft Sources: sources, source),
│                               PracticeSandboxController (the sandbox: sandbox, sandbox_data, sandbox_evaluate,
│                               sandbox_transfer)
├── Services/
│   ├── LogicTapcraftService      one tap's rules: evaluate → conclude
│   ├── EvaluationMethod        the operators, resolveBound(), paths
│   ├── DataSourceService       registry of DataSourceInterface implementations + caching
│   ├── Pattern, Values         the shared regex syntax; the value rules (mirror engine/pattern.js, engine/values.js)
│   └── JsonData                what a data source must be: JSON (mirrors jsonCopy() in engine/values.js)
├── Models/Rule                 enums, the row read and refused
├── Repositories/               RuleSourceInterface (a tap's rules, for evaluation), FileRuleSource (one rule file, read-only: the demo's),
│                               TapRulesCache (the rule cache, on the host's PSR-16 cache),
│                               RuleRepositoryInterface (where an editor's rules are kept), RuleRepository (MySQL over PDO),
│                               JsonFileRuleRepository (one JSON file), ArrayRuleRepository (their placement rules);
│                               WriteConflictException (a write another one met: the one failure to try again);
│                               RuleHistoryInterface (each rule's origin and last 50 revisions: both stores keep it);
│                               StudentRulesInterface (a practice store, each student's rules apart: both stores are one),
│                               StudentRules (one student's view of a file store);
│                               PracticeDataRepositoryInterface, PracticeDataRepository (MySQL), JsonFilePracticeDataRepository,
│                               PracticeData (the Practice Lane's data source)
├── Config/                     LogicTapcraftConfig (the PHP configuration), Services (what it names, built)
├── Hits/                       RuleHitsInterface (where each run is recorded), Run (one evaluation as recorded: its verdict,
│                               its times, a Hit per parent rule read once from the result, which it never keeps), Hit, RuleHitRepository (MySQL),
│                               NoRuleHits (records nothing); PurgeFailedException (the run kept, the old ones not cleared); RuleHitsReportInterface (what the hits say over the last days:
│                               the Rule Editor's report), RuleHitRepository its MySQL answer; StudentHitsInterface (the hits on one student's
│                               practice rules)
├── Access/                     AccessControlInterface (the host's ACL plugs in here), ConfiguredAccessControl (starter), Gate
├── Editor/                     RuleSaver (a rule saved or deleted as the Rule Editor does it: every controller that writes
│                               rules calls it), RuleRefused (its refusal: status, message, code, field errors),
│                               RuleValidator (the save-time checks), ReservedSets (the LTC_ sets closed to authors),
│                               PracticeCopies (the Practice Lane's import and Transfer a copy, each all or nothing)
├── Logging/DebugGate           the config's debug in front of the host's logger (Services::logger())
├── Logging/LogSigns            each log level's road sign (the theme's, the DevLogger's)
├── Logging/RunLog              what one run logged, kept to be answered with it (the Practice Lane's Run it)
├── Cases/                      RuleCases, RuleCasesCommand (bin/logictapcraft-cases)
├── Benchmark/                  what Tapcraft costs on your machine (bin/logictapcraft-benchmark)
├── DataSources/                DataSourceInterface, FileDataSource, MemoryCache, FileCache
│   └── Common/                 ShelvedSource, Feed (you implement); ShelvedSourceBase (you extend); Refresher, Shelf, Breaker, Tuning
├── Demo/                       SolarDemo (bin/logictapcraft-demo; the demo's sources()); DemoServer (browser demo)
└── Exceptions/                 LogicTapcraftException (the interface), InvalidRule, LogicTapcraftEngineError,
                                UnreadableBoundException, MissingFieldException, BlankFieldException,
                                DataSourceException, CacheKeyException
```

### The rule stores

Two interfaces, one inside the other. An evaluation reads; an editor reads and writes.

```php
interface RuleSourceInterface            // what EvaluationController takes
{
    public function tapRules(string $type, string $area): array;  // the rows of (type, area), as stored
}

interface RuleRepositoryInterface extends RuleSourceInterface   // what the editor's controllers take
{
    public function all(): array;
    public function tapRules(string $type, string $area): array;  // narrowed: the active rows, in sequence order
    public function find(int $id): ?array;
    public function save(array $rule, string $updatedBy): array;
    public function delete(int $id, string $updatedBy, ?Closure $refuse = null): ?array;   // $refuse asked of the rule held, in the unit
    public function counts(): array;                                // ['rules' => int, 'active' => int]
    public function highestSequence(string $type, string $area): int;
    public function sequenceTaken(string $type, string $area, int $sequence, ?int $exceptId = null): bool;
    public function place(array $rule, string $updatedBy, bool $makeRoom): array;
    public function operators(): array;
}
```

**A host that only evaluates implements `tapRules()` alone.** `FileRuleSource` is one. Both engines
order a set by sequence and skip a switched-off rule themselves, so a `RuleSourceInterface` may answer
its rows in any order, switched-off ones included.

`RuleRepositoryInterface` is what `EditorController`, `RuleApiController`, `PracticeController` and
`PracticeDataController` take. Rules cross it in editor form: `target`, `sub_rule` and `reaction` as
decoded arrays, `criteria` as its stored text, the operator by name. The implementation converts to and
from its stored row.

To write rules from a controller of your own, as the Rule Editor writes them, use `Editor\RuleSaver`, as
`EditorController`, `RuleApiController` and the Practice Lane's import do: `save($rule, $asObjects, $user,
$makeRoom)` and `delete($id, $user)` answer what the editor's save and delete answer, and refuse with
`Editor\RuleRefused` (its `status`, message, `errorCode` and field `errors`; `body()` is the editor's answer).
`RuleSaver::id($id)` reads a rule id as they all do: a whole number of 1 or more, as a number or its digits (at
most 18), else `null`.
It asks no access control: ask yours first, once a request (`Access\Gate::check()`), as the shipped controllers do.

| Method | Its job |
|---|---|
| `all()` | Every rule, ordered by type, area, sequence: type and area byte by byte, as MySQL's binary collation orders them (`"10"` before `"9"`, never compared as numbers; `RuleRepository::inSetOrder()`, which orders `place()`'s and `delete()`'s moves too) |
| `tapRules()` | The active rules of (type, area), in sequence order |
| `find($id)` | One rule, or `null` |
| `save($rule, $updatedBy)` | Inserts a rule with no id (or id `0`) at the end of its set, or updates the rule with its id where it is, and returns the saved rule. Refuses an unknown operator, an id that does not exist, and, before anything is written, whatever would leave a gap: a new rule at any sequence but the end of its set, a new rule in a set that already holds 999 (`Rule::MOST_RULES`), an update that changes its rule's type, area or sequence, sub-rules not numbered 1 … n under it (`Repositories/Numbering`, both stores' one copy of the checks and their words). Moves nothing: placing is `place()`'s job |
| `delete($id, $updatedBy, $refuse)` | Removes the rule and numbers its set 1 … n again, all at once, and returns every rule it moved (as `place()`'s `shifted`); `null` when there was none. `$refuse` (optional) is asked with the rule as the store holds it, in the same unit, once nothing else can change it; a throw from it refuses the delete, nothing written, thrown on as it came. `RuleSaver` makes its checks there |
| `counts()` | `['rules' => n, 'active' => n]`: how many rules the store holds, and how many are switched on, counted by the store (`GET /health` reports them) |
| `highestSequence($type, $area)` | The end of the set: its highest sequence, switched-off rules counted; `0` for a set with no rule (the Practice Lane's import adds each rule after it) |
| `sequenceTaken(…)` | Whether another rule (not `$exceptId`) holds (type, area, sequence) |
| `place($rule, $updatedBy, $makeRoom)` | Saves the rule into its set, keeping the set numbered 1 … n (below); refuses, before anything is written, sub-rules not numbered 1 … n under it, and a rule joining a set that already holds 999 (a new one, or one moved in from another set: `"<type> · <area> already holds 999 rules, the most a tap may have: a rule can join it only once one leaves."`); the set's own rules still move |
| `operators()` | The operator catalog: `name`, `type`, `description` |

**`place()`.** A set is numbered 1 … n with no gap, and stays so:

| Case | Where the rule lands | `placed` |
|---|---|---|
| Its (type, area) and sequence are unchanged | Where it was, counted among the rest as they stand | `null` |
| `$makeRoom` (the editor's move) | At the place typed, counted in the closed-up set; every rule from there moves one place later | `null` |
| Not `$makeRoom`, the place typed is the end | At the end | `null` |
| Not `$makeRoom`, the place typed is held | At the end | `'taken'` |
| The place typed is past the end | At the end | `'past_end'` |

- The rule is lifted out of the place it held first; its old set, when it moves to another, closes up.
- Every rule whose place changed records `$updatedBy` and the time (one put back where it was, as by a save in place, records nothing), and its sub-rules are renamed with it (`5.1`
  under rule `7` is `7.1`), as the placed rule's own are.
- **All at once:** either every move and the save are stored, or none is.
- **One write at a time per set:** `RuleRepository` locks the set (both sets, for a move between two) before
  it numbers it, and reads it as committed, so a second connection writing into the same set waits and
  then numbers the set as the first left it. `save()` and `delete()` do the same.
- **A conflict is the one failure to try again.** Two first saves into a set with no rule yet can still
  collide in MySQL (a duplicate place, a deadlock, a lock wait run out): `RuleRepository` rolls the write back
  and throws `Repositories\WriteConflictException`, MySQL's error its previous, and the Rule Editor places the
  rule once more. Any other failure, a commit whose answer was lost among them, is thrown as it came and never
  retried: the rule may be stored, and a second write would add it twice. A store of your own throws
  `WriteConflictException` for the same case, and only for it.
- It returns `{rule, shifted, placed}`: the saved rule; every other rule whose sequence changed, each
  `{id, type, area, from, to}`; and why the rule's sequence is not the one typed, or `null`.

`RuleRepository` (MySQL) and `JsonFileRuleRepository` (one JSON file, its rules
`ArrayRuleRepository`'s) both implement it, and their tests hold the two to the same numbering.
`RuleRepository` and `PracticeDataRepository` set `PDO::ERRMODE_EXCEPTION` on the connection they are
handed, since their transactions rely on a failed statement throwing: give them a connection of their own
if the rest of your code expects another error mode. Each takes its table names after the connection,
for tables of your own naming: `new RuleRepository($pdo, ruleTable: 'logictapcraft_rule', operatorTable:
'logictapcraft_operator', historyTable: 'logictapcraft_rule_history')`, `new PracticeDataRepository($pdo, dataTable:
'logictapcraft_practice_data')`, those names the defaults. A name of anything but
letters, digits and `_` is refused when the repository is built (`Invalid table name: …`). The schema file's
triggers, functions and procedures name the tables too: rename a table there as well, or history and the
triggers' checks read the default names.

### The rule cache

With the config's [`ruleCache`](php-config.md#the-rule-cache) on, every tap's rules an evaluation reads comes from
your PSR-16 cache first, and **the rule author decides when a saved rule reaches the evaluations**. A save
changes the store and never the cache, so evaluations go on reading the set as it was kept until the author
deploys it in the Rule Editor, or its `ttl` runs out, whichever comes first.

| Event | What the evaluations read next |
|---|---|
| A save or delete (the Rule Editor, the rule API) | The set as it was kept: nothing changes yet |
| **Deploy** (the Rule Editor, on a rule) | Its whole set (type and area) as saved: the set gets a new token in the cache, so the copy kept before is never read again |
| **Re-Deploy** (the Rule Editor, at the top) | Every set as saved |
| The set's `ttl` runs out, or the cache drops it | The set as saved, kept again for `ttl` |
| A rule file a release delivers, or a write outside the editor (SQL, a script) | The set as it was kept, until Re-Deploy or the `ttl` |

The store (MySQL or the rules file) stays the only copy of every rule; the cache holds disposable copies
of Tap Rules. A set the cache does not hold (never read, run out, dropped by the cache) is read from the
store, so the `ttl` is the longest a saved rule waits when no one deploys it.

```php
$services = new Services(LogicTapcraftConfig::fromArray(require __DIR__ . '/logictapcraft.config.php'), pdo: $connect);
$cache = $yourPsr16Cache;                          // shared by every server that evaluates: Redis, Memcached; on one machine, a FileCache
$sets = $services->tapRules($cache, $logger);      // the rule cache when the config switches it on, else the store

$evaluation = new EvaluationController($sets, $dataSources, $services->logger($logger));
$tapRules = new TapRulesController($sets, $services->logger($logger));           // POST /tap-rules, for the browser
$editor = new EditorController($services->rules(), $access, $services->logger($logger),
    reserved: $services->reserved(), ruleCache: $services->ruleCache($cache, $logger));   // Deploy, Re-Deploy
```

- **The cache must outlive a request and be shared by every server that evaluates.** A Deploy forgets a
  set in the cache it is given; a server with a cache of its own would go on reading its copy. A
  `MemoryCache` is refused.
- **Deploy and Re-Deploy forget nothing else you keep in the same cache.** Every set's key holds a
  generation (`ltc_rules_generation`) and the set's own token (`ltc_rules_set_…`): Re-Deploy writes a new
  generation, Deploy the set a new token, and the copies kept under the old ones run out by their `ttl`. PSR-16
  deletes no key by its prefix, and `clear()` would empty the whole cache.
- **A Deploy is never undone by an evaluation in flight.** One that read the store just before the Deploy
  keeps what it read under the old token, where no evaluation looks.
- **A cache that fails never fails an evaluation.** The set is read from the store, and a WARNING logged.
  A Deploy the cache cannot make answers `503 RULE_CACHE_FAILED`: nothing is reported deployed.
- **Rows are kept exactly as the store answered them** (`serialize()`, read back allowing `stdClass`
  alone), so an empty object (`{}`) in a sub-rule or a reaction never comes back as `[]`.
- **Off, there is no Deploy:** every evaluation reads the store, and a saved rule is read by the next one.
  The editor's change hook (`onChange`) is still called after every save and delete, for a host's own
  follow-up.

### DataSourceInterface

```php
interface DataSourceInterface
{
    public function getName(): string;
    public function fetch(array $criteria = []): array;     // JSON; throws only DataSourceException
    public function getCacheKey(array $criteria): string;   // must include every input
    public function getCacheTTL(): int;
    public function validate(array $criteria): array;       // error strings; may throw DataSourceException::notAuthorized
}
```

**The source is responsible for what it answers**, with whatever helpers and objects of its own it
needs. It either answers the data source, as JSON, or throws `DataSourceException` saying why not:

| Method | Its job | Runs |
|---|---|---|
| `validate()` | Establish trust and check the request: may this caller have this record, and is the request well formed? Refuse with `notAuthorized` (or another factory), or return the request's problems as sentences (`invalid_criteria`). The host gives the source what it needs to decide (the current user, a tenant) when it builds it | On **every** request, before the cache and before `fetch()`: an answer cached for one caller is never served to another the source refuses |
| `fetch()` | Reach the system behind it (a database, an API, a file) and convert what it answers to [JSON](data-sources.md#a-data-source-is-json) | Only for an accepted request with no cached answer |

`DataSourceException` is the only exception either may throw, from the factory for its case:

| Case | Factory | `reason` | `httpStatus()` |
|---|---|---|---|
| The source does not trust this request (from `validate()`) | `notAuthorized($name, $why)` | `not_authorized` | 403 |
| Nothing exists for this request (no file, no record) | `noRecord($name, $why)` | `no_record` | 404 |
| The system answered something that can't be made JSON (a bad CSV row, a file that won't parse) | `invalidDataFormat($name, $why)` | `invalid_data_format` | 502 |
| The system behind it failed (a connection, a timeout) | `fetchFailed($name, $cause)` | `fetch_failed` | 502 |

`$why` is shown to the caller, so it is a plain sentence with nothing internal in it; a cause that may
hold internals goes to `fetchFailed`, which keeps it on `getPrevious()` and in the log, off the message.
Any of its methods (`validate()`, `getCacheTTL()`, `getCacheKey()`, `fetch()`) that throws anything else
breaks the contract: `load()` refuses it as `fetch_failed` and logs the breach, naming the method (`Data
source broke its contract: fetch() threw something other than a DataSourceException.`), with the context `{source, exception}`: the exception that was thrown, whole, which is its class alone with [debug](php-config.md#debug) off).

One class per source, registered by name with **`Services/DataSourceService`**, the one way a source's
data is consumed:

| `DataSourceService` | |
|---|---|
| `register($source)` | Adds a source under its `getName()`; a name registers once, and is a letter first, a letter or a digit last, letters, digits, `_` and `-` between (`DataSourceService::NAME`; [data sources](data-sources.md)) |
| `load($name, $criteria)` | Asks the source to validate the request (`validate()`, every time; refused before the cache and any fetch), answers from the cache when `getCacheTTL()` > 0 (a cache that throws is a miss), fetches otherwise, and refuses an answer, fresh or cached, that is not [JSON](data-sources.md#a-data-source-is-json) (`JsonData`). Throws `DataSourceException` |
| `has($name)`, `names()` | What's registered |

The cache is any **PSR-16** cache (`Psr\SimpleCache\CacheInterface`), so a host passes the one it
already runs. Two are built in: **`DataSources/FileCache`** keeps its entries as files in a folder you name
([a cache kept as files](php-config.md#a-cache-kept-as-files)), and **`DataSources/MemoryCache`** lasts one request. A key either does not
accept (PSR-16's 1 to 64 of `A-Z a-z 0-9 _ .`; among `getMultiple()`'s or `deleteMultiple()`'s keys,
anything that is not text too) is refused with `Exceptions/CacheKeyException` (`CacheKeyException::legal()`
is that check, for a cache of your own). `MemoryCache` keeps each value as a copy (serialized), as a cache outside
the request would: an object changed after `set()` or `get()` leaves what is kept as it was, and a value
that can't be serialized is not kept (`set()` answers `false`, and so does `setMultiple()` when any of its
values is not). `setMultiple()` and `deleteMultiple()` check every key before writing or deleting anything:
a refused key leaves the cache as it was. An
answer is kept under `DataSourceService::cacheKey()` ([PHP configuration › the data sources' cache](php-config.md#the-data-sources-cache)).
The cache only saves a fetch: a `get()` that throws is a miss, a `set()` that throws or answers `false` keeps
nothing, each a warning in the log, so a cache that is down never takes out a source that can still answer.
The package needs no cache library.

**`DataSources/FileDataSource`** is a ready-made source: a folder of JSON or CSV files (a header row,
then one record per row), the file chosen by the request, e.g.
`new FileDataSource('appraisal', '/srv/data/appraisals', 'appraisal-{application}.json')`. With a **record key**,
one JSON file is the whole source, its records by key (`{"diego": {…}, "priya": {…}}`), and the answer
is the record the request's key names:
`new FileDataSource('person', '/srv/data', 'person.json', recordKey: 'foreign_key')`. Its answers are
cached for 300 seconds (`getCacheTTL()`), so an edit to a file can take five minutes to show; pass `ttlSeconds` to keep them longer or shorter.

| A file of records | Answers |
|---|---|
| The key names a record that is an object or a list | That record |
| No record under the key | `no_record`: the rules that read the source drop out |
| The file is not a JSON object, or the record is a single value | `invalid_data_format` |
| A record key on a CSV pattern, or one that is not a criteria name | Refused when the source is made (`InvalidArgumentException`) |

A JSON file is read with its objects kept, as the browser reads the same file: an empty `{}` stays an
object (something, to `exists`) and `{"0": "a"}` an object, never the list `["a"]`; only the answer's own
top level is an array. Both ports read it so.

Each placeholder, and the record key, must be a plain name, so a request never reaches outside the
folder: `validate()` refuses any other, and `fetch()` and `getCacheKey()` refuse it themselves
(`invalid_criteria`), whoever calls them. A byte-order mark at the start of a file is not data. A CSV is
read record by record: a quoted cell keeps its commas, line breaks and doubled quotes (`""` is `"`); a
line ends at `\n`, `\r\n` or `\r`, and one that is empty or only spaces is skipped; a header that
names a column twice or leaves one unnamed (each column is a field a rule reads by its name, and one
would be lost), a row whose cell count is not the header's, or a quote that never closes, is
`invalid_data_format`, naming the column or the row (counted by record); every cell is text, kept as written. A host's own sources (an appraiser's
endpoint, a loan database) implement the interface; one on a service outside your organization implements
`DataSources/Common/ShelvedSource`, so a tap reads a copy and never waits
([data sources](data-sources.md#a-source-on-someone-elses-service)).

**`DataSources/TapcraftSourceInterface`** is a source that is also a **Tapcraft Source**: official and public, ready to tap now,
with its worked Tap Rules. Opt-in: it adds four methods to `DataSourceInterface`, and only the Practice Lane reads them
([a Tapcraft Source](../guides/practice-lane.md#a-tapcraft-source)).

| Method | Answers |
|---|---|
| `provider()` | Who publishes it, as an author picks one: `NHTSA` |
| `workedRules()` | Its worked rules: a rules folder, each rule a folder with its cases and results, as the rule-cases check reads one (`Cases/RuleCases`) |
| `sampleKey()` | What to ask it for, to make a sample: a request it accepts (`foreign_key`), one key or several. It throws a `DataSourceException` when it can't say just now (its key is read from a file that can't be read) |
| `sample($answer)` | Beside its answer, the other data its rules read, made from that answer: `{trip: {…}, recall: {…}}` |

`DataSourceService::tapcraftSources()` lists the ones registered, in that order.

### Exceptions

| Exception | Factories |
|---|---|
| `LogicTapcraftException` | Not a class: the interface every exception below implements, and `InvalidRule` (a row `Models\Rule` refuses, with the message both ports share). Its text is Tapcraft's own and is shown whatever the config's [debug](php-config.md#debug) says; any other Throwable is foreign, its text shown only with debug on (`LogicTapcraftService::failureDetail($e, $fallback, $debug)`, [engine_error](results-and-failure-semantics.md#engine_error)) |
| `DataSourceException` | The one exception of a data source and of `load()`. A source's: `notAuthorized`, `noRecord`, `invalidDataFormat`, `fetchFailed` (its message never repeats the cause, which stays on `getPrevious()` and in the log). `DataSourceService`'s own: `notFound`, `alreadyRegistered`, `invalidCriteria` (with the errors). Each carries a `reason` code; `unavailable($criteria)` gives what a rule that reads the source reports (its reason, what was wrong, the criteria); `httpStatus()` gives its HTTP status (403 `not_authorized`, 404 `not_found`/`no_record`, 422 `invalid_criteria`, 500 `already_registered`, 502 the rest) |
| `UnreadableBoundException` | A criteria reference resolved to nothing, so the rule (or sub-rule) **drops out of the set**, and `engine_error` names the field |
| `MissingFieldException` | A field the rule's target or depends names is not in the data; the rule (or sub-rule) **drops out**, `field_missing`, its `paths` as the context's `fields` |
| `BlankFieldException` | A field the rule's target or depends names holds nothing; the rule (or sub-rule) **drops out**, `field_blank`. A field that is not what its operator reads (an object, not a number, not a date, a number too large to write as text) drops it the same way, each with its own reason ([a field not in the data, or holding nothing](operators.md#a-field-not-in-the-data-or-holding-nothing)) |

## Server-side evaluation

The PHP port answers with data and does nothing else. The code that asked decides what the answer
means (refuse the save, hold the record, carry on).

```text
1. Load the data       DataSourceService::load('person', …), ::load('lender', …)     the systems of truth
2. Get the Tap Rules   the rules for one (type, area)                               rules depend on the data
3. Evaluate            new LogicTapcraftService(…, $rules, $data, unavailable: $why, loaded: $names)->runEvaluation()
                       $rules: Rule objects or stored rows; $why: the sources step 1 could not have;
                       $names: the sources step 1 answered, already held to JSON there, so not walked again
4. Act on the answer   success, conclusion_notice, warnings, reactions (LOG / RESTRICT / WARN, messages)
```

- **Each run can be recorded, by its caller.** Timed (`timed: true`), `LogicTapcraftService` times each parent rule
  with its sub-rules and gives the times back (`ruleElapsedUs()`); it records nothing itself. Its caller hands the
  recorder a `Hits\Run` once the result is computed (before it answers): the result (read into hits, never kept), its time from before
  step 1, and those times. `EvaluationController` does it for you (`hits:`). A record that fails is a `WARNING`; the
  result stands. A set the engine could not evaluate at all is no run ([PHP configuration › rule hits](php-config.md#rule-hits)).

- **Reactions are data, and `call` reaches the host's handlers.** The result lists every triggered
  reaction. A `call` is handed, fire and forget, to the handlers its `ids` names, passed to
  `LogicTapcraftService` (or `EvaluationController`) by the host, and carries a receipt per name: `200`
  reached, `501` no handler, `500` the handler threw. None is built in. No receipt
  changes the verdict ([reactions](reactions.md#call-host-handlers)). Page reactions (`readonly`,
  `hide`, `remove`, `script`) are listed, not acted on.
- **Nothing a rule names is ever run.** The PHP port never includes, requires, `exec`s or `eval`s
  anything in its rule handling; a handler is the host's own code, chosen by name. What a host can plug in is data: a `DataSourceInterface` (a CSV in a
  folder, an endpoint), loaded before any tap's rules are fetched.
- **An empty `{}` stays `{}`.** `EditorController` and `EvaluationController` take the request body as
  its raw JSON text, so an empty object stays one, inside a sub-rule or reaction an author saves and in
  the data an evaluation reads. A body decoded with `json_decode(…, true)` before it is handed over has
  already turned that `{}` into `[]`. `FileDataSource` reads a data file the same way, its objects kept,
  as the browser reads the same file.
