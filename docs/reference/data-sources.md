<!-- audience: adopter, author · depth: reference -->
<!-- summary: The sources ready to tap, a source is JSON, one that can't be had, paths, kinds, the loader's backend contract -->
# Data Sources

_Last updated: 2026-12-28 19:08:35 CST_

Rules read data through dot-notation paths into named **data sources**. The host registers those
sources before it evaluates. The engine itself fetches nothing on its own initiative: it reads what
was registered, plus anything a loader fetched at the host's request.

**A source's name** starts with a letter, ends with a letter or a digit, and holds only letters, digits,
`_` and `-` between: `lender`, `user_authorization`, `lender-settings`, `d`. Such a name reads the same as a
key of the data in PHP and in JavaScript. PHP's `DataSourceService::register()` and JS's `load()` and
`addDataSource()` refuse any other, in the same words: *Invalid data source name: "x_": it starts with a
letter, ends with a letter or a digit, and holds only letters, digits, _ and - between.*

---

## Ready to tap: the Tapcraft Sources

These sources are written for you, each reading an official public service, with no key and no fee. Each name leads to its page: every
path a rule can read, rules to start from, how to wire it in, and what to know before you rely on it.

| Source | A rule reads | Which is | Published by | Its worked rules |
|---|---|---|---|---|
| [Weather alerts](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/weather-alerts.md) | `weather.TX.Travis.severe` | The severe alerts in effect in a county | US National Weather Service | `LTC_NWS_ALERTS · APPROVAL` |
| [Drug shortages](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/drug-shortages.md) | `shortages.Lorazepam_Injection.current` | The packages of a medicine in shortage now | US Food and Drug Administration | `LTC_FDA_SHORTAGES · ORDER` |
| [Car recalls](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/car-recalls.md) | `recalls.Ford_F_150_2021.do_not_drive` | A model's recalls that say not to drive it | US National Highway Traffic Safety Administration | `LTC_NHTSA_RECALLS · CHECK_OUT` |
| [Known exploited](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/known-exploited.md) | `exploited.php.affecting` | The flaws attackers are using that affect your version | US Cybersecurity and Infrastructure Security Agency | `LTC_CISA_EXPLOITED · REVIEW` |
| [Exchange rates](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/exchange-rates.md) | `rates.MXN` | What your currency is worth in another today | European Central Bank | `LTC_ECB_RATES · INVOICE` |
| [Respiratory illness](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/respiratory-illness.md) | `illness.flu.percent` | The share of a state's emergency room visits that are flu | US Centers for Disease Control and Prevention | `LTC_CDC_ILLNESS · CHECK_IN` |

They come in one package of their own, [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources):

```bash
composer require "hogansdesign/logictapcraft-sources:^0.2@beta"
```

**Opt-in:** a source is never read, offered or fetched until IT registers it. Once it is, a rule author tries its worked rules in the
Practice Lane, on what it answers now, and takes a copy to change ([a Tapcraft Source](../guides/practice-lane.md#a-tapcraft-source)).
Use one as it is, or copy it to start [a source of your own](#a-source-on-someone-elses-service).

<!-- audience: adopter -->
## A data source is JSON

Every source a rule reads must be JSON, in both ports, wherever it comes from. Anything else is
refused before any rule reads it, naming the value. Nothing is converted: a date object is not read as
its text, and `NaN` is not read as 0.

Logic Tapcraft reads and answers JSON only. XML, SOAP and other markup are not supported, and will not
be: a source whose system answers in another form converts it to JSON in its `fetch()`.

![The Practice Lane's DataSource Editor on the respiratory illness source. On the left, one value per row with its type, such as illness.state, Texas, Text, and illness.flu.percent, 6.3, Number. On the right, the JSON those rows build: an illness record holding state, week_ending and is_reported, and a record each for flu, covid and rsv.](../images/data-source.png)

*A data source, both ways: the paths a rule reads on the left, the JSON they come from on the right. Shape yours like this and a rule can read it. This is the [Practice Lane's](../guides/practice-lane.md) DataSource Editor.*

| Accepted | Refused (the message's `<path> is ...`) |
|---|---|
| `null`, `true`, `false` | `undefined`, a function, a `bigint` or a symbol (JS): `is undefined, not a JSON value`, `is a function, ...` |
| A finite number | `NaN`, `Infinity`, `-Infinity` (`NAN`, `INF` in PHP): `is NaN, not a finite number` |
| Text that is valid Unicode | Text that is not UTF-8 (PHP: a latin1 database driver, a CSV saved by Excel) or holds half a character (JS): `is text that is not valid Unicode`; a key the same: `has a key that is not valid Unicode`. A key that starts with the NUL character (`"\u0000a"`): `has a key that starts with NUL` |
| A list, and an object: a plain object (JS); an array with keys or a `stdClass` (PHP) | An object of any class (`Date`, `Map`, `DateTimeImmutable`, a closure): `is an object of class Date, not a JSON value` |
| Lists and objects nested up to 100 levels, the source itself level 1 | Deeper, or a cycle (JS): `is nested deeper than 100 levels` |

The path is written as a rule names it (`request.items.1.amount`); the first value refused is the
one named.

| Where it is checked | A source that is not JSON |
|---|---|
| PHP `DataSourceService::load()`, on every answer, fresh or from the cache | Throws `DataSourceException` (`invalid_data_format`): `The data source "lender" answered in the wrong form: a data source is JSON, and lender.code is text that is not valid Unicode`. Nothing is cached; `POST /evaluate` evaluates without it ([below](#a-source-that-cant-be-had)) |
| PHP `LogicTapcraftService`, for data handed to it directly | The source is left out, and the rules that read it drop out (`source_unavailable`), each with the message `data source "request" is unavailable (invalid_data_format: request.amount is NaN, not a finite number); it reads "request.amount"` |
| JS `evaluate()`, for every source set (`setDataSources()`, `addDataSource()`, `load()`, its `sources` argument) | The same, the same message |

<!-- /audience -->
## Know what your rules read

A rule is only as good as what it reads. Before writing one, know each data source it touches: its paths, and what each holds on
a quiet day. Open the source and read it (the Practice Lane's DataSource Editor shows every path a rule can name), then write the
rule against those paths, never against a guess: a path that is not there drops the rule out, and a dropped `RESTRICT` blocks
nothing.

**Keep a source to what its rules read.** One that answers far more than its rules need is split:

- **Ask for less.** Name what you need, as the weather source names its counties: a county you don't name is not in its answer.
- **Or register its parts as sources of their own** (`weather_central`, `weather_coast`), each read by its own path.

More parts ask more care of the rules: each rule names the part it reads, and a part that can't be had drops only the rules that
read it. The Practice Lane keeps at most 65,535 bytes of a sandbox's data, as JSON: a source bigger than that opens no sandbox there.

<!-- audience: adopter -->
## A source that can't be had

**The source answers for its data.** Whatever implements `DataSourceInterface` establishes trust and
checks the request in `validate()`, which runs on every request before any cache, and turns its system's
answer into JSON in `fetch()`. It either answers the data source or throws `DataSourceException` saying
why not ([PHP engine › DataSourceInterface](php-engine.md#datasourceinterface)). `load()` checks only
that the answer is JSON. A source you register is had only that way: `POST /evaluate` refuses a request
whose `data_sources` names it, so a caller can never send its data in place of `validate()` and `fetch()`
([HTTP API › POST /evaluate](http-api.md#post-evaluate)). The data source check holds a source of yours to all of this
([testing your implementation](../guides/testing-your-implementation.md#your-data-sources)), and your backend's
answers to the engine ([your backend](../guides/testing-your-implementation.md#your-backend-javascript)).

A source is a dependency of the rules that read it, never of the run. When it can't be had, those
rules (or sub-rules) drop out of the set, and every other rule still applies, a `RESTRICT` included:
a third party that is down costs the rules that depend on it, never the user's work.

| Why | PHP (`POST /evaluate`, `load`) | JS (`logicTapcraft.load()`) | Reason |
|---|---|---|---|
| The source does not trust the request | `notAuthorized`, from the source's `validate()` | The backend answers `error_code: "not_authorized"` | `not_authorized`, with the source's sentence |
| Nothing exists for the key | `noRecord` | The backend answers `success: false` (with no `error_code`, or `no_record`) | `no_record` |
| The system behind it failed | `fetchFailed` (the cause stays in the log) | The backend answers `error_code: "fetch_failed"`, the transport errors, or no answer comes within the config's `timeout` | `fetch_failed`, or the `reason` the error carries |
| The backend refuses with a reason of its own | — | The backend answers an `error_code` that is not one of `DataSourceException`'s | that `error_code`, its text only with debug on |
| Not JSON | `invalidDataFormat` | `evaluate()` finds it so | `invalid_data_format`, with the value |
| The request is refused, or names no source | `invalidCriteria` (with its errors), `notFound` | — | `invalid_criteria`, `not_found` |

Each rule that drops out is an entry of `engine_error.dropped` ([the shape](results-and-failure-semantics.md#engine_error))
with as much as the engine knows: `reason: "source_unavailable"`, a `context` of `{ source: "lender",
source_reason: "no_record", detail: null, criteria: { foreign_key: "northshore" }, reads:
["lender.max_amount"] }`, and the message *data source "lender" is unavailable (no_record; loaded with
{"foreign_key":"northshore"}); it reads "lender.max_amount"*. What it was loaded with reads the same in both
ports, written as JavaScript writes JSON: `5.0` is `5`, text as it is (a line separator too), keys that
are array indexes first, and a number past what both write as text `<number out of range>`. A rule reads a source through its `target`, a sub-rule's `depends`, and any
`{{ }}` reference in its criteria. In JS the source stays unavailable to every evaluation until it is
loaded or set again. A failed fetch is not cached, so the next `load()` asks again; a `no_record` answer
is an answer, cached for the life of the page as any other (pass `{cache: false}` to ask every time). In
PHP, `noRecord` is thrown and nothing thrown is cached, so the next request asks again.

`evaluate()` (JS) reads a copy of the data taken as it begins. Data set while it waits for its rules,
or a change the page makes to its own objects meanwhile, is read by the next evaluation, never this one.

<!-- /audience -->
## How paths resolve

```javascript
logicTapcraft.setDataSources({
    request:  { amount: 3, start: "2026-11-12" },
    person:   { years: 4, team: "north" }
});
// target ["request.amount"] → 3
// target ["request.missing_key"] → not in the data: the rule drops out, naming it
```

| Rule | Detail |
|---|---|
| A path not in the data drops its rule out, naming it (`field_missing`) | So does a field that is there and holds nothing (`null`, `""`, blank text, `[]`): `field_blank`, or holds an object: `field_not_a_value`. Only `exists` answers all of these; `is_empty` answers any field that is there. See [operators](operators.md#a-field-not-in-the-data-or-holding-nothing) |
| A number is a JSON number, or its text: `12`, `"12"`, `" 12 "`, `"1e3"` | Not hex, binary, octal, `Infinity`, a thousands comma or a Unicode space; anything else a `num_*`, `between` or `outside` rule reads drops it, `field_not_a_number`. See [operators › Numbers](operators.md#numbers) |
| A long identifier is text: `"9007199254740993"`, not `9007199254740993` | A number a `str_*`, set or `regex` rule reads is written as text only from `0.000001` to `9007199254740991` either side of 0; outside it the rule drops, `field_number_out_of_range`. See [operators › Numbers as text](operators.md#numbers-as-text) |
| A date is text with no zone: `2026-11-15` or `2026-11-15 20:00:00` | Tapcraft converts no time. A source holding timestamps converts them to the business's time and writes them so; anything else a date operator reads drops its rule, `field_not_a_date`. See [operators › Dates](operators.md#dates) |
| A path reads only the data's own fields and list items | `items.0` is a list's first item; an index is `0` or a number with no leading zero, so `items.01` is a missing path, as are `items.length` and `form.constructor`, in both ports |
| `setDataSources(obj)` **merges** | Sources registered earlier (for example, lazily loaded ones) survive a later base setup. Each must be JSON |
| `addDataSource(key, value)` | Adds or replaces one source |
| `getDataSources()` | Returns the merged context, for debugging and for reaction scripts |
| A source that loaded as `null` | Every path under it is not in the data: each rule that reads it drops out, `field_missing` (an `is_empty` too), and an `exists` on it fails. Load sources with `load()`, which records a source it could not fetch as unavailable and names why: only the rules that read it drop out |

## Kinds of source

| Kind | Fetched by | Cached | Example |
|---|---|---|---|
| **Base** | The host, on every evaluation | — | `request`: the serialized form |
| **Loader** | `logicTapcraft.load(name, key, {params})`, or `logicTapcraft.dataLoader.fetch()`, through the backend | Per source, key and params, for the life of the page | `lender` (lender + region → merged settings); `user_authorization` (current user → roles/groups/titles matrix) |
| **Lazy** | The call site, only while an active rule in that area reads it | Usually not (`{cache: false}`) | `borrower_documents` (a paystub on file); `closing_entries` (`fee_paid`) |
| **Shelved** | A timer, through a feed, into your own cache; the tap reads that copy | On the server, by its own tuning. In JS, load it with `{cache: false}`: the page would keep the first answer, its age hidden | `appraisal`: the day each home was appraised, as the appraiser publishes it ([below](#a-source-on-someone-elses-service)) |
| **Alias** | The same loader registered under a second key | As the loader | `second_lender`: `lender` for a second one, to compare |
| **Composite** | Built at the call site | — | `status_change = { from, to, scope }`, with `scope = "LEASED:APPROVED"` |
| **Derived keys** | Computed onto a base source, never saved | — | `borrower.months_at_address`, `loan.balance_after` |

**Registering an existing loader's data under a new key is not a new data source.** It is the same
loader, with your own data in the same shape, so it needs only a row in the host's source list.
Any other new source is a vetted change, made by whoever runs the host.

**Derived keys exist to keep rules expressible.** When a rule would need to parse or combine values,
the host computes a plain value instead, such as an enum, a count, or months. Then an existing
operator can test it. Keep each derivation's definition in **one shared module**, so that the
rule and any other validation that uses it change together.

### Example: user authorization matrix

```json
{
  "current_user_email": "pat@example.com",
  "users":  { "pat@example.com": { "role": ["manager"], "group": ["east"], "title": ["senior"] } },
  "roles":  { "manager": ["pat@example.com", "..."] },
  "groups": { "east": ["..."] },
  "titles": { "senior": ["..."] }
}
```

Names are lower-cased and their spaces become underscores. "Is the current user a manager?" is a
sub-rule: `depends ["user_authorization.current_user_email"]`, `in_set`,
`criteria ["{{ user_authorization.roles.manager }}"]`. The criteria entry reads the member list
from the data.

<!-- audience: adopter -->
## A source on someone else's service

A rule can read what another organization publishes (an appraiser's reports, a weather service, a
regulator's list) as it reads your own data. A tap should not have to wait on that service, nor fail because it is
down, so most split the work: **a timer downloads, a tap only reads.**

**Look first at [the Tapcraft Sources](#ready-to-tap-the-tapcraft-sources):** the one you need may be written. This section is how to write your own.

**The short way, when one person can wait once:** a plain `DataSourceInterface` whose `fetch()` makes the call and whose
`getCacheTTL()` says how long the answer is good for. The first to ask waits, and your `DataSourceService`'s cache answers everyone
after. The exchange rates and the respiratory illness are written so, each in one class. Its price: when the copy runs out while the provider is down, there is none,
and each tap waits out the timeout. When that matters, use the timer, below.

```text
[ timer ]  Refresher ─ Breaker ─ your Feed ─→ the provider
               │  the answer, checked as JSON
               ▼
            Shelf  (a cache: files in a folder of yours, or your own)
               ▲
[ tap ]     your source ─→ the rules
```

**The source is a known structure, decided beforehand.** The feed turns the provider's answer into it, so a rule
names the same paths whatever the provider's form is, and when there is nothing to say too: an empty list or a blank, never a missing field.

```text
appraisal   { updated_at: "2026-11-15 12:00:00", is_stale: false, date: "2026-10-01" }

target  appraisal.date       days_from_today_>=  [-180]   RESTRICT
target  appraisal.is_stale   is_false                     WARN
```

The pieces are in `LogicTapcraft\DataSources\Common`, and `FileCache` beside it in `LogicTapcraft\DataSources`. You write two small classes, and the rest is ready-made:

| Piece | | Its job |
|---|---|---|
| `ShelvedSource` | you write it | A `DataSourceInterface` that answers from the Shelf, names its `keys()` (what to download) and its `tuning()` |
| `ShelvedSourceBase` | ready-made, to extend | What every such source does alike, written once: `tuning()` from five constants of your class (`FRESH_FOR`, `KEEP_FOR`, `TIMEOUT`, `BREAK_AFTER`, `BREAK_FOR`), the cache key, no cache in front of the Shelf, and `fromShelf()`, which reads each part of your answer's copies and puts `updated_at` (the oldest copy's time) and `is_stale` beside them; a copy not kept fails the whole answer, `fetch_failed`. Extend it, and write `getName()`, `keys()`, `validate()`, `shelf()` (the Shelf it reads: a refresh fills that very one) and a `fetch()` that hands `fromShelf()` what each part reads. Every Tapcraft Source extends it |
| `Feed` | you write it | `download($key, $timeout)`: calls the provider with your own HTTP client, and answers the source's structure, or throws a `RuntimeException`. Never part of an answer in place of the whole |
| `Refresher` | ready-made | Downloads each key, checks the answer is [JSON](#a-data-source-is-json), and only then replaces the copy. A failure is logged and leaves the last good copy |
| `FileCache` | ready-made | The cache, kept as files in a folder you name: no server to run. Any PSR-16 cache of yours (Redis, say) takes its place |
| `Shelf` | ready-made | The dated copies in that cache, each read as fresh, stale or gone. `forget($source, $key)` deletes one; the next refresh puts it back |
| `Breaker` | ready-made | After so many failures in a row, leaves the provider alone for a while |
| `Tuning` | ready-made | `freshFor`, `keepFor`, `timeout`, `breakFor` in seconds, and `breakAfter`, a count. `timeout` bounds each request a download makes, not the whole download: a feed of several requests (a page, then a record per item) takes as long as its requests do |

```php
$cache = new FileCache('/var/lib/your-app/cache');              // a folder your app and the timer both write to
$shelf = new Shelf($cache);
$source = new AppraisalSource($shelf, ['whitaker', 'okafor']);

// in your timer's script
(new Refresher($shelf, new Breaker($cache), $logger))->refresh($source, new AppraiserFeed($http));
// ['whitaker' => 'refreshed', 'okafor' => 'failed']; 'resting' while the Breaker is open

// in your app
$dataSources->register($source);
```

| The copy is | The source answers |
|---|---|
| Younger than `freshFor` | It, `is_stale: false` |
| Older, and younger than `keepFor` | It, `is_stale: true`: add a rule that reads `is_stale` when that matters |
| Older still, or never downloaded | `fetch_failed`: the rules that read it drop out, and a `RESTRICT` so dropped blocks nothing ([above](#a-source-that-cant-be-had)) |

- **The cache must outlive a request and be shared** by the app and the timer. `FileCache` is, on one machine; with several
  servers, give them one disk or a cache they share (Redis, Memcached). `MemoryCache` is neither.
- **The folder is yours to choose and make.** Keep it where your web server never serves it, and let only your app and its
  timer write there: whoever can write there can change what your rules read ([more](php-config.md#a-cache-kept-as-files)).
- **Run the timer on one machine,** more often than `freshFor`. Two at once only download twice.
- **The provider's terms are yours to read,** and so is what its data is fit for.

Extend `ShelvedSourceBase` and write only your own parts; Tapcraft Sources' are whole ones to read
([Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources)). Hold yours to the
[data source check](../guides/testing-your-implementation.md#your-data-sources).

<!-- /audience -->
<!-- audience: adopter -->
## Backend contract for loaders

One contract, both sides:

```text
JS:  logicTapcraft.load('appraisal', 'whitaker')
       → the host's transport: {action: "fetch_requested_data_source", dataset_name, foreign_key, ...params}
         (the shipped httpTransport POSTs it to the config's endpoints.dataSource, {name} = appraisal)
       → the host's backend: POST /data-source/appraisal  {"foreign_key": "whitaker"}
PHP:     → DataSourceService::load('appraisal', ['foreign_key' => 'whitaker'])
           → the registered DataSourceInterface for "appraisal" (an appraiser's endpoint, a CSV folder, a file of records)
           → validated, cached by every input, plain JSON back: {success, data}
```

- The backend answers `{success, data}`. A refusal is `{success: false, error, error_code}`, with the
  `DataSourceException`'s message and reason, in the body of a `200` or of the HTTP status
  `httpStatus()` gives (the `DataLoader` reads it from either, `jqXHR.responseJSON` for an HTTP error).
  An answer that is no envelope (a body that is not JSON, a `200` included; `null`; an object without
  `success`) is no answer: the source fails as `fetch_failed`, never as `no_record`.
  `Controllers\DataSourceController` answers it so: route `POST /data-source/{name}` to its
  `handle($name, $body)`. Its refusal is only ever a `DataSourceException`'s; anything else that fails
  is answered `fetch_failed` with that factory's fixed text, the cause only in the log.
- **The browser trusts a refusal by its reason.** An `error_code` in `DataSourceException::REASONS`
  (`not_found`, `already_registered`, `invalid_criteria`, `fetch_failed`, `invalid_data_format`,
  `not_authorized`, `no_record`; the JS `SOURCE_REASONS`) is Tapcraft's own, its text written to be
  shown: the envelope's `detail` (what was wrong, or `null`, as `DataSourceController` sends it) is the
  source's `detail` in `engine_error`, the same the PHP engine reports; an envelope with no `detail` gives
  its `error` instead. Any other `error_code` is your
  backend's own: its text is kept only with the config's [debug](php-config.md#debug) on, as any
  foreign error's is. A backend that answers a known reason with text of its own is trusted as
  written: answer through `DataSourceController` and it never does.
  `logicTapcraft.load()` records the source as unavailable with that reason (and detail); with no
  `error_code`, or `no_record`, it is `no_record`. An HTTP error whose body holds an `error` and no
  `error_code` is `fetch_failed`, its text your backend's own: kept as the detail only with debug on.
- The engine has no per-source code. A host registers each source with its `DataSourceService`, a
  `FileDataSource` for a folder of JSON or CSV files (or one JSON file of records by key), or its own `DataSourceInterface` implementation
  (see [PHP engine › DataSourceInterface](php-engine.md#datasourceinterface)).
- Both caches key on every input: the browser's (source, key and params) and the service's
  (`getCacheKey()`). A cache of your own that holds rules is yours to clear when a rule is saved;
  the shipped [rule cache](php-config.md#the-rule-cache) waits for the author's Deploy.
- PHP evaluations read data through the same service, so both engines see the same answer.
- **A rule reads what the registered source answers, never what is behind it.** Where the data lives
  (a folder, a bucket, a system's endpoint) is the integration's business: move it, and change the
  registration, never a rule. An integration may also reshape what it fetches, such as a file of
  every appraisal a home has had, answered as the newest one's `date`; the rules then name `date`.
  Before writing a rule against a source, look at what it answers: `listPaths()` in the JS engine lists
  every path a rule can name in it ([listing a source's paths](js-engine.md#listing-a-sources-paths)).

<!-- /audience -->
## Data-path hazards

- **Rules reference fields by name, as strings.** A code search does not find them, especially when
  rules are stored encoded. Renaming a field, or adding a key whose name starts with an existing key's
  name, can silently change what a rule reads. Before renaming anything, search the rules with
  [diagnostics](../guides/diagnostics.md).
- **Compare against value domains you control.** A source whose values are formatted by an external
  provider puts that provider's formatting inside the rule.
