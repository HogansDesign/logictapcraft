<!-- audience: adopter · depth: start -->
<!-- summary: Serve `public/`, a first rule in the browser, wire it into a page, the Rule Editor -->
# Getting Started: JavaScript

_Last updated: 2026-12-29 15:17:44 CST_

The JavaScript engine runs rules in the browser, with no round trip, and fires the rules'
**reactions** on the page (hide, remove, make read-only, run a script). It ships inside the Composer
package as plain ES modules: no npm install, no build step and no dependencies. Rules are JSON, and your
store holds them as you choose. On a server with no PHP, the same engine runs [on Node](node.md).

---

## 1. Install and see it run

Follow [Getting Started: PHP](php.md) §1–2: `composer require`, then the browser demo
(`php -S 127.0.0.1:8787 vendor/hogansdesign/logictapcraft/bin/demo-router.php`). The demo is the JS
engine at work: what it shows is on its own screen.

## 2. Serve the package's `public/` folder

Everything a browser loads is in `vendor/hogansdesign/logictapcraft/public/`. Serve it at `/logictapcraft/`,
as shown below the table:

| Path | What it is |
|---|---|
| `/logictapcraft/js/` | The engine (core): `logictapcraft.js` is the one entry point |
| `/logictapcraft/transport/` | `httpTransport.js`, the shipped transport: the engine's data-source requests sent to your backend ([JS engine › httpTransport](../reference/js-engine.md#httptransport)) |
| `/logictapcraft/css/` | The theme's colour tokens and the read-only field styles (starter code; [theming](../guides/theming.md)) |
| `/logictapcraft/editor/` | The Rule Editor (starter code), mounted in a page of yours |
| `/logictapcraft/testing/` | Checks you can run on your own: `checkBackend()` ([testing your implementation › Your backend](../guides/testing-your-implementation.md#your-backend-javascript)) and `checkCases()`, `ruleCases.js` ([testing rules › cases](../guides/testing-rules.md#cases-your-scenarios-run-end-to-end)) |
| `/logictapcraft/demo/` | The demo, and its screen, Acme Solar's loan application, as a page module (`solar-application/`) |

**To try it now, with PHP alone,** link the folder into a web folder of yours and serve that, from your project's root:

```bash
mkdir -p public
ln -s ../vendor/hogansdesign/logictapcraft/public public/logictapcraft
php -S 127.0.0.1:8080 -t public
```

Where a link won't do (Windows, or a deploy that drops them), copy the folder, and again after every update.

**In production,** an Apache alias, for example:
`Alias /logictapcraft/ /var/www/my-app/vendor/hogansdesign/logictapcraft/public/`

## 3. Evaluate a rule in the page

One module, one call. The host adapter says where rules come from; nothing is read from `window`. Save this as `public/page.html` and open
`http://127.0.0.1:8080/page.html`:

<!-- checked: page.html -->
```html
<script type="module">
  import { createLogicTapcraft } from '/logictapcraft/js/logictapcraft.js';

  // Your rules, from wherever you keep them. Here, one in memory.
  const rules = [{
    active: 1, type: 'LENDER_SELECTED', area: 'SOLAR_APPLICATION', sequence: 1,
    target: ['loan.amount'], operator_name: 'num_<=', criteria: ['{{ lender.most_it_lends }}'],
    on_fail: 'RESTRICT', on_pass: 'CONTINUE', fail: 'More than this lender lends on one loan.',
    pass: 'Within what this lender lends.',
  }];

  const logicTapcraft = createLogicTapcraft({
    rules: async (type, area) => rules.filter(r => r.type === type && r.area === area),
  });

  const result = await logicTapcraft.evaluate('LENDER_SELECTED', 'SOLAR_APPLICATION', {
    loan: { amount: 68000 }, lender: { most_it_lends: 60000 },
  });

  console.log(result.success ? 'goes through' : `stopped: ${result.conclusion_notice}`);
  if (result.engine_error) console.error(`Some checks could not run: ${result.engine_error.message}`, result.engine_error.dropped);
</script>
```

In the browser's console (F12, then Console) it logs:

<!-- checked: output -->
```text
stopped: More than this lender lends on one loan.
```

A rule that could not run never blocks, so that one broken rule, or a source that is down, never stops
everyone: `engine_error` can come with `success: true`, so check it whatever the verdict
([where unchecked must mean no](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why)).

**Ask again on the server before anything is saved or sent.** The user owns the browser, and can change the
data, the rules and the answer; the [PHP engine](php.md) on your server gives the answer that counts.

The result is the same shape the PHP
engine returns ([results](../reference/results-and-failure-semantics.md)): both engines reach the
same verdict on the same rules and data.

## 4. Wire it into your page

| You need | Use | Where |
|---|---|---|
| Rules from your backend | `createLogicTapcraft({ rules })`: an async `(type, area) => rows` that asks your backend, as §3's does from memory. Or `{ transport }`: the shipped `RuleManager` sends it `get_tap_rules` for each set; the shipped `httpTransport(config)` posts it to `endpoints.tapRules`, where the package's `TapRulesController` answers from your rule cache or your store ([RuleManager](../reference/js-engine.md#rulemanager)) | [JS engine](../reference/js-engine.md#createlogictapcrafthost) |
| Data from your backend | `endpoints.dataSource` in your `logictapcraft.config.js`, the shipped `httpTransport(config)` as `transport`, then `logicTapcraft.load(source, key)`, one per source, each key read from what is already known | [JS engine › httpTransport](../reference/js-engine.md#httptransport), [Data sources](../reference/data-sources.md), [a page of your own, step by step](../guides/integrating-a-host.md#a-page-of-your-own-step-by-step) |
| Public data, ready now: weather, recalls, exchange rates and more | The Tapcraft Sources, registered on your server; the page loads one as any other: `logicTapcraft.load('illness', 'Texas')` | [Data sources › ready to tap](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources), [try one](php.md#4-let-a-rule-read-the-real-world) |
| Show, hide or lock fields | Reactions on a rule; they act on the page (`document`) | [Reactions](../reference/reactions.md) |
| What to do with the answer | `RESTRICT` stops, `WARN` informs, `LOG` records | [Integrating a host](../guides/integrating-a-host.md) |
| Settings per environment | Copy the package's `templates/logictapcraft.config.js.dist` into your web root as `logictapcraft.config.js`, one per environment: its log levels (a sandbox with every level, production `[1, 2]`) and its `endpoints`, where your backend answers. Pass it: `createLogicTapcraft({ config })`. Page code then names no address | [JS engine › Logic Tapcraft configuration](../reference/js-engine.md#tapcraft-configuration) |

The `transport` is one function, `(payloadJson, onSuccess, onError, signal)`, that sends a request to your
backend; one with no answer within the config's `timeout` (10 seconds when left out) fails, and
`signal` is aborted so it can stop. For data sources and Tap Rules, the shipped `httpTransport(config)` is
one, reading `endpoints.dataSource` and `endpoints.tapRules`; a backend it does not fit takes your own: a `fetch()` wrapper, or your
framework's AJAX call.

## 5. Starter code: the Rule Editor

`public/editor/` is a working Rule Editor, with the Practice Lane beside it, mounted in a page of yours
for the people who own the rules. Take it and alter it as you wish; its colours are the theme's tokens,
set a few to match your app ([theming](../guides/theming.md)). Its server side is the package's
`Controllers\EditorController`, which asks your access control first (`AccessControlInterface`,
[access](../reference/php-config.md#access)): anyone it lets in can change rules. See
[Rule Manager](../guides/rule-manager.md) and
[integrating a host § 7](../guides/integrating-a-host.md#7-mount-the-rule-editor); to see it on your own machine in a few minutes, [switch it on](../reference/php-config.md#switch-it-on). It works with a screen reader
and the keyboard ([accessibility](../guides/accessibility.md)).

## Next

- [Be careful: this is real power](../concepts/real-power.md): read it before your first rule goes live
- [Rule authoring](../guides/rule-authoring.md) and the [operators](../reference/operators.md)
- [Getting Started: PHP](php.md): the same rules on the server, or [on Node](node.md)
