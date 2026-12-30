<!-- audience: adopter · depth: start -->
<!-- summary: Install, both demos, a first rule, a rule on live public data, wiring it in, ready-made and starter code -->
# Getting Started: PHP

_Last updated: 2026-12-28 20:37:19 CST_

Logic Tapcraft installs with Composer. The core package carries both engines (PHP and JavaScript), the
demo, ready-made rule stores and controllers, and starter code you take and alter. It needs PHP 8.4 or later (support for 8.3 ends in 2027) and
nothing else: no PHP extension (`pdo_mysql` only for the MySQL rule store), web server, database or Node.
Rules are JSON, and your store holds them as you choose.

---

## 1. Install

In your project:

```bash
composer require "hogansdesign/logictapcraft:^0.2@beta"
```

Tapcraft is in beta, so the constraint says `@beta`: Composer installs only stable versions unless asked.

That is the core. The ready-made integrations (weather, recalls, exchange rates and more) are a second package, [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources),
which you add in [step 4](#4-let-a-rule-read-the-real-world).

## 2. Try it

| | Command | What you see |
|---|---|---|
| **Headless** | `vendor/bin/logictapcraft-demo` | Acme Solar, a solar installer, sends a loan application to a lender, 26 ways, and what Tapcraft says each time: stopped with everything to fix, or through. `--json` prints the engine's full result for each |
| **In a browser** | `php -S 127.0.0.1:8787 vendor/hogansdesign/logictapcraft/bin/demo-router.php`, then open `http://127.0.0.1:8787/logictapcraft/demo/` | The same loan application on a screen: pick a lender, see what is still needed, and open Behind the scenes for what each run processed |

Both read files alone, in `vendor/hogansdesign/logictapcraft/public/`. The Tap Rules are
`LTC_DEMO_LENDER_SELECTED · SOLAR_APPLICATION` (`demo/solar-application/rules.json`), read against four data sources: the
application, the lender, the battery bank and the person signed in. The data is JSON files, in `demo/data/`.

## 3. Evaluate your first rule

A rule names data by path (`source.field`); you hand the engine the data, and it answers with a
verdict. Save this as `try.php` beside `vendor/` and run `php try.php`:

<!-- checked: try.php -->
```php
<?php

require __DIR__ . '/vendor/autoload.php';

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\LogicTapcraftService;
use Psr\Log\NullLogger;

// One rule: a loan may not exceed the most the lender lends. Rules are configuration; here, an array.
$rules = [Rule::fromArray([
    'active' => 1, 'type' => 'LENDER_SELECTED', 'area' => 'SOLAR_APPLICATION', 'sequence' => 1,
    'target' => ['loan.amount'], 'operator_name' => 'num_<=', 'criteria' => ['{{ lender.most_it_lends }}'],
    'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'fail' => 'More than this lender lends on one loan.',
    'pass' => 'Within what this lender lends.',
])];

foreach ([42000, 68000] as $amount) {
    $data = ['loan' => ['amount' => $amount], 'lender' => ['most_it_lends' => 60000]];

    $logger = new NullLogger();
    $result = (new LogicTapcraftService(new EvaluationMethod($logger), $logger, $rules, $data))->runEvaluation();

    echo "$amount: ", $result['success'] ? 'goes through' : "stopped ({$result['conclusion_notice']})", PHP_EOL;
}
```

It prints:

<!-- checked: output -->
```text
42000: goes through
68000: stopped (More than this lender lends on one loan.)
```

`$result` is the [result shape](../reference/results-and-failure-semantics.md): `success` (the
verdict), `conclusion_notice`, `warnings`, `evaluations`, and `engine_error` when a rule couldn't run.
**Always check `engine_error` as well as the verdict:** it means a check didn't happen, never that
it passed. A rule that could not run never blocks, so that one broken rule, or a source that is down,
never stops everyone: `engine_error` can come with `success: true`
([where unchecked must mean no](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why)).

## 4. Let a rule read the real world

That rule read numbers you typed. This one reads what the US Centers for Disease Control and Prevention published this week: a visitor
checks in, and the rule asks whether there is more flu in the state than in the country. Add the free
[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources) (they need PHP's curl extension):

```bash
composer require "hogansdesign/logictapcraft-sources:^0.2@beta"
```

Save this as `try-live.php` beside `vendor/` and run `php try-live.php`:

<!-- checked: try-live.php -->
```php
<?php

require __DIR__ . '/vendor/autoload.php';

use LogicTapcraft\Models\Rule;
use LogicTapcraft\Services\DataSourceService;
use LogicTapcraft\Services\EvaluationMethod;
use LogicTapcraft\Services\LogicTapcraftService;
use LogicTapcraft\Sources\RespiratoryIllness\RespiratoryIllnessSource;
use Psr\Log\NullLogger;

$logger = new NullLogger();
$dataSources = new DataSourceService($logger);
$dataSources->register(new RespiratoryIllnessSource());

$rules = [Rule::fromArray([
    'active' => 1, 'type' => 'VISITOR', 'area' => 'CHECK_IN', 'sequence' => 1,
    'target' => ['illness.flu.percent'], 'operator_name' => 'num_<=', 'criteria' => ['{{ illness.flu.us }}'],
    'on_fail' => 'WARN', 'on_pass' => 'CONTINUE', 'warn' => 'More flu here than in the country. Offer a mask.',
    'pass' => 'No more flu here than in the country.', 'fail' => 'More flu here than in the country.',
])];

$data = ['illness' => $dataSources->load('illness', ['foreign_key' => 'Texas'])];   // your state, by its name
$result = (new LogicTapcraftService(new EvaluationMethod($logger), $logger, $rules, $data))->runEvaluation();

echo "Flu: {$data['illness']['flu']['percent']}% of emergency room visits, {$data['illness']['flu']['us']}% in the country", PHP_EOL;
echo isset($result['engine_error']) ? 'Not checked' : ($result['warnings'][0]['message'] ?? 'Nothing to warn about'), PHP_EOL;
```

For the week that ended December 12, 2026, it prints:

<!-- checked: live output -->
```text
Flu: 5% of emergency room visits, 3.4% in the country
More flu here than in the country. Offer a mask.
```

If the CDC can't be reached, `load()` throws a `DataSourceException` and the script stops there. In your app, `EvaluationController` catches it: the
rules that read that source drop out, and the others still decide.

Nothing about that rule is special: it names a path, as the first one did. Weather, drug shortages, car recalls, exchange rates and
the software flaws attackers are using are ready the same way:
[all of them, and what a rule reads in each](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources).

## 5. Wire it into your app

The order on the server is always the same: **load the data, fetch the Tap Rules, evaluate,
act on the answer.**

| You need | Use | Where |
|---|---|---|
| Public data, ready now: weather, recalls, exchange rates and more | The Tapcraft Sources: each named in your PHP configuration, and the backend sets it up; or registered with your own `DataSourceService`, as in step 4 | [PHP configuration › Tapcraft Sources](../reference/php-config.md#tapcraft-sources), [Data sources › ready to tap](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources) |
| Your data, fetched and cached | `DataSourceService` over your own `DataSourceInterface` sources, or `FileDataSource` for a folder of JSON or CSV, or one JSON file of records by key | [Data sources](../reference/data-sources.md) |
| Where the rules and the data files are, which parts are on, the cache and the log, per environment | The PHP configuration, from `templates/logictapcraft.config.php.dist` | [PHP configuration](../reference/php-config.md) |
| Rules from a store | `Repositories\RuleRepository` (MySQL over your PDO), `Repositories\JsonFileRuleRepository` (one JSON file), or your own: a `RuleSourceInterface` (one method, `tapRules()`) to evaluate, a `RuleRepositoryInterface` for the Rule Editor too; `Config\Services` builds the one your config names | [PHP engine › the rule stores](../reference/php-engine.md#the-rule-stores), [PHP configuration](../reference/php-config.md) |
| Everything the Rule Editor, the Practice Lane and the browser ask of your server | The backend: one small file to copy, `backend/index.php.dist`, that answers from your PHP configuration | [PHP configuration › switch it on](../reference/php-config.md#switch-it-on) |
| The whole flow behind an endpoint | `Controllers\EvaluationController` (`POST /evaluate`) | [HTTP API](../reference/http-api.md) |
| Tap Rules for the JS engine in the browser | `Controllers\TapRulesController` (`POST /tap-rules`), over `$services->tapRules($cache, $logger)` | [HTTP API › data](../reference/http-api.md#data) |
| The rule author deciding when a saved rule reaches production | The config's `ruleCache` on, your PSR-16 cache handed to `tapRules()` and `ruleCache()`: the Rule Editor's Deploy and Re-Deploy | [PHP configuration › the rule cache](../reference/php-config.md#the-rule-cache) |
| Your code run when a rule says so | Host handlers for `call` reactions, by name, given to `EvaluationController` as `reactionHandlers:`, its fifth argument (`LogicTapcraftService` takes them by the same name) | [Reactions › call](../reference/reactions.md#call-host-handlers) |
| What to do with the answer | `RESTRICT` stops, `WARN` informs, `LOG` records | [Integrating a host](../guides/integrating-a-host.md) |
| Your data source tested | A fixture, a contract test and a unit test, in your own PHPUnit suite, from an example to copy | [testing your implementation](../guides/testing-your-implementation.md) |

## 6. What's ready-made, and what's starter code

All of `src/` is the stable API, including these ready-made pieces. Use them as they are, or write
your own against the same interface:

| Class | What it is |
|---|---|
| `src/Repositories/RuleRepository.php` | The rule tables over your PDO (MySQL 8): implements `RuleRepositoryInterface` |
| `src/Repositories/JsonFileRuleRepository.php` | The same rows in one JSON file, for a host with no database |
| `src/Config/LogicTapcraftConfig.php`, `src/Config/Services.php` | The PHP configuration, checked; the stores it names, and the data-source service over your PSR-16 cache |
| `src/Controllers/EvaluationController.php` | `POST /evaluate`, framework-free |
| `src/Controllers/TapRulesController.php` | `POST /tap-rules`: one tap's rows for the browser, from the rule cache or the store |
| `src/Repositories/TapRulesCache.php` | The rule cache on your PSR-16 cache, deployed by the rule author ([PHP engine › the rule cache](../reference/php-engine.md#the-rule-cache)) |
| `src/Controllers/EditorController.php` | The Rule Editor's server side ([Rule Manager](../guides/rule-manager.md)) |
| `src/Controllers/RuleApiController.php` | Rule administration in the envelope: rules, one tap's rules, one rule, save, delete, the catalog, health ([HTTP API](../reference/http-api.md#rule-administration)) |
| `src/Controllers/PracticeController.php` | Every route of [the Practice Lane](../guides/practice-lane.md#the-practice-store), over the practice store and its data source |

**Starter code** ships as working examples to copy into your own app and change as you wish; it isn't
the stable API ([maintenance](../concepts/maintenance.md) says which is which; the core's promise is [what is promised](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/maintenance.md)):

| Starter | What it is |
|---|---|
| `database/mysql/logictapcraft_mysql_schema_create.sql` | Builds the rule tables, the operator catalog and the triggers that hold a rule to its operator's arguments ([rule schema › triggers](../reference/rule-schema.md#triggers-a-rule-held-to-its-operators-arguments)); no rules. Run it with the `mysql` client. **For a new, empty database only:** it drops the tables first. A database you already have is yours to change, so nothing here upgrades it: the `CHANGELOG` says what to take. |
| `backend/` | The server side that obeys your PHP configuration: `index.php.dist` is the file your web server points at, `FrontDoor` and `Routes` answer each address, `Stores` opens the stores and the cache it names (files, MySQL, Redis), `LogService` writes the log to files ([PHP configuration › the backend](../reference/php-config.md#the-backend)) |
| `public/editor/` | The Rule Editor page and the Practice Lane, built for a screen reader and the keyboard ([accessibility](../guides/accessibility.md)) |
| `public/css/` | The theme (its colour tokens) and the read-only field styles ([theming](../guides/theming.md)) |
| `templates/` | A blank rule definition and its description, the PHP and JS configuration samples, and the HTTP API as an OpenAPI 3.1 spec (`openapi.json`: [HTTP API](../reference/http-api.md)) |
| `public/demo/` | The demo and its page module, Acme Solar's loan application |
| `testing/data-source/` | The data source check: the contract your source is held to, and an example to copy with its fixture and tests ([testing your implementation](../guides/testing-your-implementation.md)) |

Tapcraft has no login: whom to trust is yours to decide. Each section of the starter code (the Rule Editor, the Practice Lane, rule
administration) asks an `AccessControlInterface` first: wire one to your own sign-in and ACL, or start
from the config's hard-coded `access` and `$services->access(…)` ([access](../reference/php-config.md#access)).

## Next

- [Be careful: this is real power](../concepts/real-power.md): read it before your first rule goes live
- [Getting Started: JavaScript](js.md): the same rules in the browser, with reactions
- [The sources ready to tap](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources), each with worked rules to start from
- [Rule authoring](../guides/rule-authoring.md) and the [operators](../reference/operators.md)
