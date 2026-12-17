<!-- audience: adopter · depth: start -->
<!-- summary: Serve `public/`, a first rule in the browser, wire it into a page, the Rule Editor -->
# Getting Started: JavaScript

_Last updated: 2026-12-15 19:41:47 CST_

The JavaScript engine runs rules in the browser, with no round trip, and fires the rules'
**reactions** on the page (hide, remove, make read-only, run a script). It ships inside the Composer
package as plain ES modules: no npm install, no build step and no dependencies. Rules are JSON, and your
store holds them as you choose.

---

## 1. Install and see it run

Follow [Getting Started: PHP](php.md) §1–2: `composer require`, then the browser demo
(`php -S 127.0.0.1:8787 vendor/hogansdesign/switchcraft/bin/demo-router.php`). The demo is the JS
engine at work: what it shows is on its own screen.

## 2. Serve the package's `public/` folder

Everything a browser loads is in `vendor/hogansdesign/switchcraft/public/`. Serve it at `/switchcraft/`
with an alias or a copy step:

| Path | What it is |
|---|---|
| `/switchcraft/js/` | The engine (core): `switchcraft.js` is the one entry point |
| `/switchcraft/transport/` | `httpTransport.js`, the shipped transport: the engine's data-source requests sent to your backend ([JS engine › httpTransport](../reference/js-engine.md#httptransport)) |
| `/switchcraft/css/` | The theme's colour tokens and the read-only field styles (starter code; [theming](../guides/theming.md)) |
| `/switchcraft/editor/` | The Rule Editor (starter code), mounted in a page of yours |
| `/switchcraft/testing/` | The adopter kit's checks: `checkBackend()` ([testing your implementation › Your backend](../guides/testing-your-implementation.md#your-backend-javascript)) and `checkCases()`, `ruleCases.js` ([testing rules › cases](../guides/testing-rules.md#cases-your-scenarios-run-end-to-end)) |
| `/switchcraft/demo/`, `/switchcraft/modules/` | The demo, and its Time Off Request form as a page module |

An Apache alias, for example:
`Alias /switchcraft/ /var/www/my-app/vendor/hogansdesign/switchcraft/public/`

## 3. Evaluate a rule in the page

One module, one call. The host adapter says where rules come from; nothing is read from `window`.

<!-- checked: page.html -->
```html
<script type="module">
  import { createSwitchCraft } from '/switchcraft/js/switchcraft.js';

  // Your rules, from wherever you keep them. Here, one in memory.
  const rules = [{
    active: 1, type: 'FORM_LOAD', area: 'TIME_OFF_REQUEST', sequence: 1,
    target: ['request.days'], operator_name: 'num_<=', criteria: ['{{ policy.max_days }}'],
    on_fail: 'RESTRICT', on_pass: 'CONTINUE', fail: 'More days at once than your office allows.',
    pass: 'Within what your office allows.',
  }];

  const switchCraft = createSwitchCraft({
    rules: async (type, area) => rules.filter(r => r.type === type && r.area === area),
  });

  const result = await switchCraft.evaluate('FORM_LOAD', 'TIME_OFF_REQUEST', {
    request: { days: 12 }, policy: { max_days: 10 },
  });

  console.log(result.success ? 'goes through' : `stopped: ${result.conclusion_notice}`);
  if (result.engine_error) console.error(`Some checks could not run: ${result.engine_error.message}`, result.engine_error.dropped);
</script>
```

It logs:

<!-- checked: output -->
```text
stopped: More days at once than your office allows.
```

A rule that could not run never blocks: `engine_error` can come with `success: true`, so check it
whatever the verdict. The result is the same shape the PHP
engine returns ([results](../reference/results-and-failure-semantics.md)): both engines reach the
same verdict on the same rules and data.

## 4. Wire it into your page

| You need | Use | Where |
|---|---|---|
| Rules from your backend | `createSwitchCraft({ rules })`: an async `(type, area) => rows` that asks your backend, as §3's does from memory. Or `{ transport }`: the shipped `RuleManager` sends it `get_rule_set` for each set; the shipped `httpTransport(config)` posts it to `endpoints.ruleSet`, where the package's `RuleSetController` answers from your rule cache or your store ([RuleManager](../reference/js-engine.md#rulemanager)) | [JS engine](../reference/js-engine.md#createswitchcrafthost) |
| Data from your backend | `endpoints.dataSource` in your `switchcraft.config.js`, the shipped `httpTransport(config)` as `transport`, then `switchCraft.load(source, key)`, one per source, each key read from what is already known | [JS engine › httpTransport](../reference/js-engine.md#httptransport), [Data sources](../reference/data-sources.md), [the demo's form, step by step](../guides/integrating-a-host.md#the-demos-form-wired-the-same-way) |
| Show, hide or lock fields | Reactions on a rule; they act on the page (`document`) | [Reactions](../reference/reactions.md) |
| What to do with the answer | `RESTRICT` stops, `WARN` informs, `LOG` records | [Integrating a host](../guides/integrating-a-host.md) |
| Settings per environment | Copy the package's `templates/switchcraft.config.js.dist` into your web root as `switchcraft.config.js`, one per environment: its log levels (a sandbox with every level, production `[1, 2]`) and its `endpoints`, where your backend answers. Pass it: `createSwitchCraft({ config })`. Page code then names no address | [JS engine › SwitchCraft configuration](../reference/js-engine.md#switchcraft-configuration) |

The `transport` is one function, `(payloadJson, onSuccess, onError, signal)`, that sends a request to your
backend; one with no answer within the config's `timeout` (10 seconds when left out) fails, and
`signal` is aborted so it can stop. For data sources and rule sets, the shipped `httpTransport(config)` is
one, reading `endpoints.dataSource` and `endpoints.ruleSet`; a backend it does not fit takes your own: a `fetch()` wrapper, or your
framework's AJAX call.

## 5. Starter code: the Rule Editor

`public/editor/` is a working Rule Editor, with the Practice Lane beside it, mounted in a page of yours
for the people who own the rules. Take it and alter it as you wish; its colours are the theme's tokens,
set a few to match your app ([theming](../guides/theming.md)). Its server side is the package's
`Controllers\EditorController`, which asks your access control first (`AccessControlInterface`,
[access](../reference/php-config.md#access)): anyone it lets in can change rules. See
[Rule Manager](../guides/rule-manager.md) and
[integrating a host § 7](../guides/integrating-a-host.md#7-mount-the-rule-editor). It works with a screen reader
and the keyboard ([accessibility](../guides/accessibility.md)).

## Next

- [Rule authoring](../guides/rule-authoring.md) and the [operators](../reference/operators.md)
- [Getting Started: PHP](php.md): the same rules on the server
