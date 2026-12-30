<!-- audience: adopter · depth: guide -->
<!-- summary: Your data source tested: a fixture, a contract test and a unit test, with an example to copy -->
# Testing Your Implementation

_Last updated: 2026-12-29 14:34:33 CST_

**A data source is the one piece of code Logic Tapcraft asks you to write.** Three small files test it, and the package's
`testing/data-source/` holds an example of each to copy:

| File | It says | The example |
|---|---|---|
| A fixture | What your system answers: a record or two, as JSON | `Example/fixtures/order-1001.json` |
| A contract test | **Can Tapcraft read this source?** You fill in five methods; the checks come with the class you extend | `Example/OrderSourceContractTest.php` |
| A unit test | Does it answer what your rules expect? Only you know that | `Example/OrderSourceTest.php` |

Put yours in your own project (`tests/LogicTapcraft/`, say), never in the package's folder: an update replaces it. You need
PHPUnit (`composer require --dev phpunit/phpunit`; tested with 13.4). To see the example run where it is installed:

```text
vendor/bin/phpunit -c vendor/hogansdesign/logictapcraft/testing/data-source/phpunit.xml.dist
```

Your rules need no tests of their own. Should you want some, [cases](testing-rules.md#cases-your-scenarios-run-end-to-end) run them
with PHP alone.

## Your data sources

The contract test, whole:

```php
use LogicTapcraft\DataSources\DataSourceInterface;
use LogicTapcraft\Testing\DataSource\DataSourceContractTestCase;

final class OrderSourceContractTest extends DataSourceContractTestCase
{
    protected function source(): DataSourceInterface
    {
        return new OrderSource(__DIR__ . '/fixtures');   // as your host builds it, over your fixture
    }

    protected function answeredCriteria(): array
    {
        return ['foreign_key' => '1001'];
    }

    protected function otherAnsweredCriteria(): array
    {
        return ['foreign_key' => '1002'];
    }

    protected function noRecordCriteria(): array
    {
        return ['foreign_key' => '9999'];
    }

    protected function refusedCriteria(): array
    {
        return ['foreign_key' => '../1001'];
    }
}
```

| You give | | It checks |
|---|---|---|
| `source()` | required | Its name can lead a rule's path: not empty, no dot, no space at either end. `getCacheTTL()` is zero or more |
| `answeredCriteria()`: a request with a record | required | `validate()` accepts it; `DataSourceService::load()` answers it as JSON, holding the record; the cache key is the same each time it is asked |
| `otherAnsweredCriteria()`: another record | required | Its cache key differs, and so does its answer, by what it holds: the same record twice fails, however nested |
| `noRecordCriteria()`: a well-formed request with no record | required | `validate()` accepts it; `fetch()` throws `DataSourceException` with the reason `no_record`, and nothing of another kind |
| `refusedCriteria()`: a request `validate()` refuses | required | `validate()` answers a list of plain sentences, never an empty one |

**A source that checks its caller** extends `CallerTrustContractTestCase` instead: every check above,
and one more, for which it gives `untrustedSource()` too, the source built for a caller it does not
trust. `validate()` must throw `DataSourceException` with the reason `not_authorized` for that caller's
`answeredCriteria()`. `DataSourceService::load()` runs `validate()` on every request, before the cache,
so that is where a source establishes trust. A source that trusts every caller (a `FileDataSource`)
extends `DataSourceContractTestCase` alone.

**A source that answers from the Shelf** (
[a source on someone else's service](../reference/data-sources.md#a-source-on-someone-elses-service)) extends `ShelvedSourceContractTestCase`
instead. It gives the same four requests, and in place of `source()` the two pieces, which the check refreshes first:

| You give | | It checks |
|---|---|---|
| `shelvedSource($shelf)` | required | `keys()` is a list of texts, at least one, each once. With nothing on the Shelf, `fetch()` is `fetch_failed`, never `no_record`: the record may well exist. `getCacheTTL()` is `0`: the Shelf is its cache, and a second one would hide a copy's age |
| `feed()`: its feed, over an answer you recorded, so no test calls the provider | required | It answers JSON for every key |

**The Tapcraft Sources** (weather alerts, drug shortages, car recalls and their fellows) come in a package of their own,
[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources).

## Your backend (JavaScript)

Optional, for a host whose pages load data in the browser. The JS engine reaches your backend through your transport. `checkBackend()`, in the package's
`public/testing/backendContract.js` (served at `/logictapcraft/testing/`), holds what your backend answers
there to what the engine reads. It is a plain module: run it in a script of a page that reaches your backend, or from any test runner.
In the browser's console, which takes no `import … from`, write the first line as
`const { checkBackend, formatReport } = await import('/logictapcraft/testing/backendContract.js')`, with `transport` one the console can see.

```js
import { checkBackend, formatReport } from '/logictapcraft/testing/backendContract.js';

const report = await checkBackend({
    transport,                                                    // yours, as you pass it to createLogicTapcraft()
    source: { name: 'lender', answered: 'copperleaf', other: 'westmark', noRecord: 'nowhere', refused: '../copperleaf' },
    ruleStore: true,                                              // those rules are in your store; false: it serves no Tap Rules
});
console.log(formatReport(report));                                // ends BACKEND CONTRACT OK, or names what failed
```

| You give | | It checks |
|---|---|---|
| `transport` | required | Every request goes through it, as the engine sends it |
| `source.name`, `source.answered`: one of your sources, and a key it has a record for | required | `fetch_requested_data_source` answers `{success: true, data}`, the data JSON (no `NaN`, `undefined`, function or class instance) and holding the record, as the `DataLoader` reads it. A source your backend has not registered is refused `not_found` |
| `source.other`: another key with a record | required | Its answer differs |
| `source.noRecord`: a well-formed key with no record | required | Refused `{success: false}` with `error_code` `no_record` (or none), and the `DataLoader` resolves `null` |
| `source.refused`: a key your backend refuses (malformed, or not this caller's) | required | Refused with an `error_code` in `SOURCE_REASONS` and its `error`, a plain sentence; the `DataLoader` reads that reason |
| `source.params` | optional | Extra request fields, sent with every source request |
| `ruleStore: true`, once the rules of `public/testing/rule-store-check.json` (type `KIT`, area `STORE`) are in your store | required: `true` or `false` | `get_tap_rules` for `KIT` · `STORE` answers `{success: true, data}`, each row reading through `Rule.js` exactly as written (the switched-off rule may be left out), none extra; each probe (`kit`, `KIT `, `KÍT`, …) answers an empty set |
| `ruleStore: false`, for a backend that serves no Tap Rules | | `get_tap_rules` for `KIT` · `STORE` is refused (a `{success: false}` answer or an HTTP error), never answered |
| `read` | optional in a browser, required under Node | `() => that rules file, parsed`: how the rule store checks get `rule-store-check.json`. Left out, the check fetches it from beside `backendContract.js`, which a browser can and Node cannot (Node's `fetch` refuses a `file:` address) |
| `timeout` | optional | Milliseconds to wait for each answer (10000) |

**Under Node** (`node --test`, say), read that rules file from disk and pass it as `read`:

```js
import { readFile } from 'node:fs/promises';

const read = async () => JSON.parse(await readFile(
    'vendor/hogansdesign/logictapcraft/public/testing/rule-store-check.json', 'utf8'));
const report = await checkBackend({ transport, source, ruleStore: true, read });
```

An option not given, or a source key left out, is refused at once, naming it; nothing skips, and the
report is `ok` only when every check that ran passed. A refusal may come in a `200`'s body or in an
HTTP error's (`responseJSON`), as the `DataLoader` reads either. The package's own
`Controllers\DataSourceController`, reached through the shipped `httpTransport`, passes the source
checks, and its `Controllers\TapRulesController`, reached through `httpTransport` at `endpoints.tapRules`, the
rule store checks (`ruleStore: true`); through an `httpTransport` whose config names no `endpoints.tapRules`,
give `ruleStore: false`.
