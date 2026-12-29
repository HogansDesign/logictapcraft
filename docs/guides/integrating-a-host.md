<!-- audience: adopter · depth: start -->
<!-- summary: Wired areas, building the context, calling the engine, acting on and reporting the result -->
# Integrating a Host

_Last updated: 2026-12-28 20:38:33 CST_

This guide covers how a host application calls Logic Tapcraft at a checkpoint, and what it owes in return.

---

## 1. Declare your wired areas

**You choose the type and the area.** Neither is a fixed list: they're groupings your app uses to
ask for the Tap Rules that apply at a moment, `evaluate(type, area)`. Pick few, and pick them on
purpose, e.g. `STATUS · APPROVED` for a status change, `FORM_LOAD · SOLAR_APPLICATION` for a form.

Keep one table of every place you evaluate. Give it to your rule authors too. A rule
in any area that is not on it never runs.

*Example:*

| Type | Area | Called from | Gates something |
|---|---|---|---|
| `ACTION` | `FORM_LOAD` | the loan application, as it opens | no: reactions only |
| `ACTION` | `HOME_TAB_LOAD` | the Home tab | no |
| `ACTION` | `LENDER_SELECTED` | picking a lender, before the handoff | no: advisory |
| `STATUS` | `APPROVED` | status change to Approved | **yes** |
| `STATUS` | `MANAGER_REVIEW` | status change to Manager review | **yes** |
| `STATUS` | `READY_FOR_CLOSING` | status change to Ready for Closing | **yes** (RESTRICT only) |

If a status change is gated by hard-coded logic and not by the engine, say so in the table. That
way nobody writes rules for an area that will never be evaluated.

## 2. Build the context, then evaluate

```javascript
import { createLogicTapcraft, devLogger } from '/logictapcraft/js/logictapcraft.js';

const logicTapcraft = createLogicTapcraft({ transport: myBackendCall });   // once per page

async function logicTapcraftCheck(type, area) {
    try {
        // load() never rejects: a source with no record, or a backend that is down, is recorded as
        // unavailable, and only the rules that read it drop out (named in engine_error).
        await logicTapcraft.load('tenant_configuration', tenantId);
        await logicTapcraft.load('user_authorization', currentUser);

        // The form is given inline; it merges over the loaded sources.
        return await logicTapcraft.evaluate(type, area, { request: serializeForm('#loan_application') });
    } catch (err) {
        // Same shape as an engine failure, so the caller has exactly one test.
        return logicTapcraft.unevaluated(err?.message || 'LogicTapcraft check failed');
    }
}
```

**Load sources with `logicTapcraft.load()`**, never by fetching them yourself and passing `null` in: only
`load()` tells the engine a source could not be had. A source that can't be had (no record, the
backend down, data that is not JSON) takes out only the rules that read it, each an entry of
`engine_error.dropped` with the source, the reason, what it was loaded with and the paths it reads. Every other
rule still applies, a `RESTRICT` included: a vendor that is down costs the rules that depend on
it, never the user's work. Register a lazy source before `logicTapcraftCheck()`, and only while an active
rule in that area reads it.

### A page of your own, step by step

| Step | In your page |
|---|---|
| 1. Build the engine, once per page | `createLogicTapcraft({ config, transport: httpTransport(config) })`: rules and data from your backend; `document` is your page, the default. Keep it in the same scope as the page code it serves, so it reaches no further than you meant |
| 2. Know who the page is for | Your session's user id. The form never asks for it |
| 3. Read the form | Your form, serialized |
| 4. Load each source, keyed by what is already known | One `load()` per source, in order: `load('person', session.userId)` and `load('lender', form.lender)`, then whatever a record just loaded names, `load('battery', application.install.battery)` |
| 5. Your backend answers one record | The shipped `httpTransport` POSTs `{"foreign_key": …}` to `/data-source/{name}`, routed to `DataSourceController`; `DataSourceService` asks your registered `DataSourceInterface`, which looks the key up however it does (a query, an endpoint, a `FileDataSource` with `recordKey`) |
| 6. Evaluate | `logicTapcraft.evaluate(type, area, { page, request })`, at each checkpoint you declared (§1) |
| 7. Reactions act on your elements | Rules lock, show and hide your page's elements by their ids, in the `document` the engine was given |
| 8. Act on the answer | A `RESTRICT` stops it, a `WARN` is noted: §3 below |

**The key is the page's, never the rule's.** The page knows who is signed in, passes that to `load()`,
and the engine holds the one record that comes back as `person`. A rule writes
`{{ person.approves_up_to }}`, the field of that record; no rule names the key, and a reference never holds
another reference.

```javascript
import { createLogicTapcraft } from '/logictapcraft/js/logictapcraft.js';
import { httpTransport } from '/logictapcraft/transport/httpTransport.js';
import config from '/assets/logictapcraft.config.js';

const logicTapcraft = createLogicTapcraft({ config, transport: httpTransport(config) });

async function lenderPicked(applicationId, lenderId, userId) {
    const application = await logicTapcraft.load('application', applicationId);
    await logicTapcraft.load('lender', lenderId);
    await logicTapcraft.load('battery', application?.install.battery ?? '');
    await logicTapcraft.load('person', userId);
    return logicTapcraft.evaluate('LENDER_SELECTED', 'SOLAR_APPLICATION', { page: { user: userId, lender: lenderId } });
}
```

The demo's tap is this one. In a terminal (`vendor/bin/logictapcraft-demo`) it loads the same four sources in the same order
(`src/Demo/SolarDemo.php`); in a browser its page reads its own files and hands the engine the records with `evaluate()`, since it has no backend to ask.

## 3. Act on the result: verdict first, then report

```javascript
const result = await logicTapcraftCheck('STATUS', 'APPROVED');

if (!result.success) {
    revertStatusControl();
    showBlocked(result.conclusion_notice);           // the rule's own message
}
result.warnings.forEach(w => showWarning(w.message)); // "Ignore and proceed" is allowed

if (result.engine_error) {                           // independent of the verdict — never `else`
    const nothingRan = result.evaluations.length === 0;
    const { message, dropped } = result.engine_error;
    devLogger.error(`LogicTapcraft: ${message}`, { dropped });   // one line; each rule dropped beside it
    writeRecordNote([
        nothingRan ? 'The rules could not run for this transition.' : 'Some rules could not run; the others were applied.',
        ...dropped.map(d => `Rule ${d.rule.sequence ?? '?'}: ${d.message}`),   // a sub-rule by its own sequence, 5.1
    ].join('\n'));
    toastError('Some checks could not run. Please tell an administrator.');
}
```

| Call site | Tests the verdict | Reports `engine_error` | Writes a record note |
|---|---|---|---|
| A `STATUS` gate | ✔ | ✔ | ✔ |
| `ACTION` (page load, advisory) | — | ✔ (console and toast) | — (a page load is not a transition) |

The full contract is in [results and failure semantics](../reference/results-and-failure-semantics.md).

## 4. Render messages

- **Text, never HTML:** a rule's messages (`pass`, `fail`, `warn`, and every message a result carries) and its
  `description` are plain text, stored exactly as the author typed them, markup included. Show them as text:
  `textContent` or a text node in the browser, `htmlspecialchars()` in a PHP page, never `innerHTML` or a string
  of HTML. The Rule Editor and the Practice Lane do. To let your authors use a link, a little emphasis or a
  value of the data, show messages through a filter that makes each allowed tag anew, as the package's
  `public/demo/solar-application/evaluation-message.js` does: starter code to copy, never the engine's.
- **`|#anchor` suffix:** strip it from the text and render it as a link to that tab or section. Build the link
  through the DOM from the anchor alone (`a.href = '#' + id`, the rest of the message its text), never as a
  string of HTML.
- **A browser's answer is a courtesy:** the user can change it, so ask again on the server before anything is saved or
  sent ([be careful](../concepts/real-power.md#trust-in-the-wrong-place)).
- **Warnings:** offer "Ignore and proceed". **Restrictions** offer no bypass.
- **Said, not only shown:** put a message where a screen reader hears it (a live region, or beside the field it is
  about), and keep its words plain ([accessibility](accessibility.md)).
- **Layering:** Rules run *before* field-level form validation and alongside it. They are not a
  replacement. A business rule that must fire in both places lives in one shared module that both
  call.

## 5. Ship the styles

Locked fields must look locked in every theme: link the package's starter styles,
`<link rel="stylesheet" href="/logictapcraft/css/logictapcraft.css">`, and set its variables to fit, or style
`.logictapcraft-readonly` yourself. See [reactions › page reactions](../reference/reactions.md).

## 6. Keep the contract with reaction scripts

A `script` reaction uses your page's globals and DOM. Keep the ids, classes and `data-*` attributes
that scripts rely on stable. When you must change one, search the rules first
(see [diagnostics](diagnostics.md)).

## 7. Mount the Rule Editor

The editor ships in the package. Tapcraft has no login: every request asks **your access control**
first (`AccessControlInterface`, [access](../reference/php-config.md#access)), and anyone it lets use the `rules` section
can change rules and author page scripts. Wire it to your own sign-in and ACL. Let only IT write `script`
and `call` reactions, because both run code ([who writes reactions](../reference/reactions.md#who-writes-reactions)). Give it
`heading: 1` where it is the page's main content ([accessibility](accessibility.md)).

**Server side, ready-made.** [The backend](../reference/php-config.md#switch-it-on) answers every address below from your PHP configuration: copy one
small file, and tell it who is signed in. Or route them yourself, as here.

**Server side, by hand.** Route eight requests to the package's `EditorController`, from any framework. It reads
and writes through any `RuleRepositoryInterface`; the package's `RuleRepository` is the MySQL one.

```php
use LogicTapcraft\Controllers\EditorController;
use LogicTapcraft\Repositories\RuleRepository;

$controller = new EditorController(
    new RuleRepository($pdo),                     // your connection to the logictapcraft tables
    $access,                                         // your AccessControlInterface; its user() is written to updated_by
                                                     // (starter: $services->access(fn(): string => $currentUser->email))
    $services->logger($psrLogger),                   // every save and delete, and failed requests, behind the
                                                     // config's debug (a NullLogger to log nothing)
    reserved: $services->reserved(),                 // the LTC_ sets closed to authors, or as your config says
    ruleCache: $services->ruleCache($cache, $psrLogger),   // $stores->cache('rules'), or your PSR-16 cache, for Deploy and Re-Deploy; null when
                                                     // your config's ruleCache is off, and the editor offers neither
    hitsReport: $services->ruleHitsReport(),         // for the Rule Hits report; null when your config has no hits
);

// GET  {prefix}/rules    GET  {prefix}/operators    POST {prefix}/save    POST {prefix}/history    POST {prefix}/delete
// POST {prefix}/deploy   POST {prefix}/redeploy    POST {prefix}/hits
// history reads a rule's saved versions for the editor's History, where your store keeps them (RuleHistoryInterface).
// A user your access control does not let use the rules section is answered 403, before anything else.
// A save into a reserved set (a type or area that starts LTC_), or of a rule in one, is 422, its delete
// 403, both RESERVED, unless your config opens them (php-config › Reserved sets).
// A body that is not a JSON object is answered 400, an unknown route 404.
// Pass the body as its raw JSON text: the controller decodes it so an empty {} stays an object. A body
// already decoded with json_decode(..., true) works too, but its empty {} has become [].
// Pass the request's Content-Type as sent: a POST not labelled application/json is answered 415,
// since another site can make a browser send any other kind without asking first.
[$status, $body] = $controller->handle($method, $action, $rawBody, $_SERVER['CONTENT_TYPE'] ?? null);
http_response_code($status);
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');   // an answer may quote what was asked (an unknown route): JSON, never read as a page
echo json_encode($body);
```

**Page.** Serve `vendor/hogansdesign/logictapcraft/public/` to the browser (an alias or a copy step)
and mount the editor:

```html
<link rel="stylesheet" href="/logictapcraft/editor/editor.css">
<div id="logictapcraft-editor"></div>
<script type="module">
  import config from '/assets/logictapcraft.config.js';   // endpoints.editor: '/admin/logictapcraft', this environment's
  import { LogicTapcraftEditor } from '/logictapcraft/editor/editor.js';
  new LogicTapcraftEditor(document.getElementById('logictapcraft-editor'), { config }).mount();
</script>
```

The editor's routes follow the config's `endpoints.editor`, so the address is set once per
environment ([Tapcraft configuration](../reference/js-engine.md#tapcraft-configuration)). An
`endpoint` passed in code is used in its place.

For [the Practice Lane](practice-lane.md), a page of its own, route a second address,
`{practice}/{action}`, to the package's `PracticeController`, built over the practice store and its data
source (`$services->practice()`, `$services->practiceData()`), name it `endpoints.practice`, and mount
`PracticeLane` on that page ([mounting it](practice-lane.md#mounting-it); every route it answers is in
[the practice store](practice-lane.md#the-practice-store)). A config with no `practice` store has no
Practice Lane: answer its address `404`, as the backend does.

```php
$practice = new PracticeController($services->practice(), $services->practiceData(), $access, $services->logger($logger),   // asks for the practice section
    null, $dataSources, $cache);   // optional: your DataSourceService, for the Tapcraft Sources; a cache, for the sandbox
[$status, $body] = $practice->handle($_SERVER['REQUEST_METHOD'], $action, file_get_contents('php://input'), $_SERVER['CONTENT_TYPE'] ?? null);
```

Its last three arguments are optional: a rule-hits recorder for its runs (`$services->practiceHits()`), your `DataSourceService`
(so the lane offers [the Tapcraft Sources](practice-lane.md#a-tapcraft-source) you registered), and a PSR-16 cache that outlives a
request (so their worked rules open in [a sandbox](practice-lane.md#the-sandbox) rather than being imported). Leave them out and
the lane records no runs, and imports the demo's worked rules as copies.

For a host's own tools, `RuleApiController` answers rule administration in the envelope
([HTTP API › rule administration](../reference/http-api.md#rule-administration)).

`fetchOptions` (a `fetch()` `RequestInit`) adds to every request the editor sends, for example
`{ credentials: 'include', headers: { 'X-CSRF-Token': token } }`. Its headers are merged with the
editor's: `Content-Type` and `Accept` stay `application/json`, and the method and body are the
editor's. **Tapcraft has no CSRF layer of its own:** pass your CSRF token in `fetchOptions` headers, and the editor and the
Practice Lane send it with every request, for your backend to check.

The styles are scoped under `.ltc-editor`, and every colour is a token of the package's theme
(`--ltc-accent`, `--ltc-surface`, `--ltc-stop`, …), which `editor.css` imports: set a few to match your own
look ([theming](theming.md)).
