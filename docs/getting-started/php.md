<!-- audience: adopter · depth: start -->
<!-- summary: Install, both demos, a first rule on the server, wiring it in, what's ready-made and what's starter code -->
# Getting Started: PHP

_Last updated: 2026-12-20 10:30:01 CST_

Logic Tapcraft installs with Composer. The one package carries both engines (PHP and JavaScript), the
demo, ready-made rule stores and controllers, and starter code you take and alter. It needs PHP 8.4 or later and
nothing else: no PHP extension (`pdo_mysql` only for the MySQL rule store), web server, database or Node.
Rules are JSON, and your store holds them as you choose.

---

## 1. Install

In your project:

```bash
composer require "hogansdesign/logictapcraft:^0.1@beta"
```

Tapcraft is in beta, so the constraint says `@beta`: Composer installs only stable versions unless asked.

## 2. Try it

| | Command | What you see |
|---|---|---|
| **Headless** | `vendor/bin/logictapcraft-demo` | Five time-off requests and what Tapcraft says about each: stopped, or through with warnings. `--json` prints the engine's full result for each |
| **In a browser** | `php -S 127.0.0.1:8787 vendor/hogansdesign/logictapcraft/bin/demo-router.php`, then open `http://127.0.0.1:8787/logictapcraft/demo/` | The same rules on a live form you fill in, with what each run processed |

Both read the same files (`vendor/hogansdesign/logictapcraft/public/demo/`): the Tap Rules
`LTC_DEMO_FORM_LOAD · TIME_OFF_REQUEST`, and three outside sources (an HR system, office policies and a
holiday schedule) as JSON files.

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

// One rule: a request may not exceed the office's limit. Rules are configuration; here, an array.
$rules = [Rule::fromArray([
    'active' => 1, 'type' => 'FORM_LOAD', 'area' => 'TIME_OFF_REQUEST', 'sequence' => 1,
    'target' => ['request.days'], 'operator_name' => 'num_<=', 'criteria' => ['{{ policy.max_days }}'],
    'on_fail' => 'RESTRICT', 'on_pass' => 'CONTINUE', 'fail' => 'More days at once than your office allows.',
    'pass' => 'Within what your office allows.',
])];

foreach ([6, 12] as $days) {
    $data = ['request' => ['days' => $days], 'policy' => ['max_days' => 10]];

    $logger = new NullLogger();
    $result = (new LogicTapcraftService(new EvaluationMethod($logger), $logger, $rules, $data))->runEvaluation();

    echo "$days days: ", $result['success'] ? 'goes through' : "stopped ({$result['conclusion_notice']})", PHP_EOL;
}
```

It prints:

<!-- checked: output -->
```text
6 days: goes through
12 days: stopped (More days at once than your office allows.)
```

`$result` is the [result shape](../reference/results-and-failure-semantics.md): `success` (the
verdict), `conclusion_notice`, `warnings`, `evaluations`, and `engine_error` when a rule couldn't run.
**Always check `engine_error` as well as the verdict:** it means a check didn't happen, never that
it passed. A rule that could not run never blocks, so `engine_error` can come with `success: true`.

## 4. Wire it into your app

The order on the server is always the same: **load the data, fetch the Tap Rules, evaluate,
act on the answer.**

| You need | Use | Where |
|---|---|---|
| Your data, fetched and cached | `DataSourceService` over your own `DataSourceInterface` sources, or `FileDataSource` for a folder of JSON or CSV, or one JSON file of records by key | [Data sources](../reference/data-sources.md) |
| Where the rules and the data files are, per environment | The PHP configuration, from `templates/logictapcraft.config.php.dist` | [PHP configuration](../reference/php-config.md) |
| Rules from a store | `Repositories\RuleRepository` (MySQL over your PDO), `Repositories\JsonFileRuleRepository` (one JSON file), or your own: a `RuleSourceInterface` (one method, `tapRules()`) to evaluate, a `RuleRepositoryInterface` for the Rule Editor too; `Config\Services` builds the one your config names | [PHP engine › the rule stores](../reference/php-engine.md#the-rule-stores), [PHP configuration](../reference/php-config.md) |
| The whole flow behind an endpoint | `Controllers\EvaluationController` (`POST /evaluate`) | [HTTP API](../reference/http-api.md) |
| Tap Rules for the JS engine in the browser | `Controllers\TapRulesController` (`POST /tap-rules`), over `$services->tapRules($cache, $logger)` | [HTTP API › data](../reference/http-api.md#data) |
| The rule author deciding when a saved rule reaches production | The config's `ruleCache` on, your PSR-16 cache handed to `tapRules()` and `ruleCache()`: the Rule Editor's Deploy and Re-Deploy | [PHP configuration › the rule cache](../reference/php-config.md#the-rule-cache) |
| Your code run when a rule says so | Host handlers for `call` reactions, by name, given to `EvaluationController` as its last argument (`LogicTapcraftService` takes them as `reactionHandlers`) | [Reactions › call](../reference/reactions.md#call-host-handlers) |
| What to do with the answer | `RESTRICT` stops, `WARN` informs, `LOG` records | [Integrating a host](../guides/integrating-a-host.md) |
| Your own code checked | The adopter kit, in your own PHPUnit suite: your data sources, rule store and wiring held to what the engine reads them by, and your rules' cases run in your CI | the package's `testing/README.md`; [testing your implementation](../guides/testing-your-implementation.md) |

## 5. What's ready-made, and what's starter code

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
the stable API ([maintenance](../concepts/maintenance.md) says which is which; the core's promise is [what is promised](https://github.com/HogansDesign/logictapcraft/blob/v0.1.0-beta.5/about/maintenance.md)):

| Starter | What it is |
|---|---|
| `database/mysql/logictapcraft_mysql_schema_create.sql` | Builds the rule tables, the operator catalog and the triggers that hold a rule to its operator's arguments ([rule schema › triggers](../reference/rule-schema.md#triggers-a-rule-held-to-its-operators-arguments)); no rules. Run it with the `mysql` client. **For a new, empty database only:** it drops the tables first. |
| `public/editor/` | The Rule Editor page and the Practice Lane, built for a screen reader and the keyboard ([accessibility](../guides/accessibility.md)) |
| `public/css/` | The theme (its colour tokens) and the read-only field styles ([theming](../guides/theming.md)) |
| `examples/` | Worked rule folders, laid out as a rules folder: each set's cases and recorded results beside them |
| `templates/` | A blank rule definition and its description, the PHP and JS configuration samples, and the HTTP API as an OpenAPI 3.1 spec (`openapi.json`: [HTTP API](../reference/http-api.md)) |
| `public/demo/`, `public/modules/` | The demo and its page module, the Time Off Request form |
| `testing/` | The shipped tests and the adopter kit: checks you run on your own code, and the tests of the demo and the Practice Lane ([testing rules](../guides/testing-your-implementation.md)) |

Tapcraft has no login. Each section of the starter code (the Rule Editor, the Practice Lane, rule
administration) asks an `AccessControlInterface` first: wire one to your own sign-in and ACL, or start
from the config's hard-coded `access` and `$services->access(…)` ([access](../reference/php-config.md#access)).

## Next

- [Be careful: this is real power](../concepts/real-power.md): read it before your first rule goes live
- [Getting Started: JavaScript](js.md): the same rules in the browser, with reactions
- [Rule authoring](../guides/rule-authoring.md) and the [operators](../reference/operators.md)
