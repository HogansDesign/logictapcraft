<!-- audience: adopter · depth: reference -->
<!-- summary: The Rule Editor's routes, the data and tap-rules endpoints, evaluation, rule administration, the OpenAPI spec -->
# HTTP API

_Last updated: 2026-12-29 18:08:04 CST_

This is the API the PHP port exposes. There are three groups:
- **the Rule Editor and data**, used by Rule Manager and the JS engine;
- **evaluation**, used by server-side clients;
- **rule administration**, for a host's own tools and scripts.

**Every route as an OpenAPI 3.1 spec:** the package's
[`templates/openapi.json`](../../templates/openapi.json). Import it into Postman, Insomnia or
Bruno for a ready collection, or generate a client from it. It is starter code: set its `servers` to your host, and
change a path where you mount a controller elsewhere. Its version is the package's.

The routes are the Rule Editor's (`Controllers\EditorController`), `POST /evaluate`
(`Controllers\EvaluationController`), `POST /data-source/{name}`
(`Controllers\DataSourceController`, over the host's `DataSourceService`), `POST /tap-rules`
(`Controllers\TapRulesController`, over where the host reads Tap Rules), `POST /hits` (`Controllers\HitsController`,
over the host's rule hits), rule administration (`Controllers\RuleApiController`) and
the Practice Lane's (`Controllers\PracticeController`, [the Practice Lane › the practice store](../guides/practice-lane.md#the-practice-store)).
A host mounts them at the paths it chooses, or lets [the backend](php-config.md#switch-it-on) answer them all, at the paths written here: it asks the access control for
evaluation, the data sources, the Tap Rules and the hits too, and answers `404` for a part [switched off](php-config.md#the-parts-on-or-off). It answers `415` to any `POST` not labelled `Content-Type: application/json` (`NOT_JSON`, in the envelope; the editor's and the lane's say it in `error`); mount the evaluation, data source or Tap Rules controller yourself and that check is your route's, as who is asking is. Logic Tapcraft has no login: each controller but evaluation, the
data sources, the Tap Rules and the hits (whose routes the host guards itself) asks the host's access control first (`AccessControlInterface`, [access](php-config.md#access)) and answers
`403` to a request with no user (`NO_USER`), a user longer than 255 characters (`USER_TOO_LONG`) or one the user may not make (`NOT_ALLOWED`).

**Rule Editor routes.** The package's `EditorController` serves them; a host chooses the prefix
(`/editor` here). The body is plain JSON, not the envelope below. **A POST is answered only when it is
labelled `Content-Type: application/json`** (a charset may follow): any other, or none, is `415`
before the body is read. Another site can make a browser send a `text/plain` POST without asking
first; one labelled JSON it cannot send without a CORS preflight, which the host's server refuses.

| Method · Path | Body | Answers |
|---|---|---|
| `GET /editor/rules` | | `200 {rules, operators, history, deploy, reserved}`: every rule in editor form (target, sub_rule and reaction decoded), the catalog, whether the store keeps each rule's history (`history`, `true` or `false`: the editor shows its History button only when it does), whether the controller was given the rule cache (`deploy`, `true` or `false`: the editor shows Deploy and Re-Deploy only when it was) and the reserved sets, `{prefix, editable}` ([reserved sets](php-config.md#reserved-sets)), for the editor's caution. The Practice Lane's store answers no `reserved` |
| `GET /editor/operators` | | `200 {operators}`: the catalog |
| `POST /editor/save` | `{"rule": {...}, "make_room"?: true}`; no `id` inserts, an `id` (a whole number of 1 or more, or its digits as text) updates | `200 {rule, renumbered, shifted}` (plus `warning` if the host's change hook failed). How the sequences number and move, with `make_room` (the editor's move) and without it, is [sequences](../guides/rule-manager.md#sequences). `shifted` lists every other rule moved, `{id, type, area, from, to}`; `renumbered` each change to the rule's own sequence or a sub-rule's, `{field, from, to, message}` (`[]` when none). `422 {error, errors}` with errors keyed by field path (`sub_rule.0.warn`), or by `rule` when `Rule` refuses the rule as it would be stored ([what a save checks](../guides/rule-manager.md#validation-on-save)); a missing sequence is a `422`, a place already used is not. `400` with no `rule` object (`Send {"rule": {...}}.`), or an `id` that isn't a whole number of 1 or more, at most 18 digits; `404` for an unknown id; `403` without the host's user or its grant (below). A rule in a reserved set, or one saved into it, is `422 {error, error_code: "RESERVED", errors}`, its reason under `rule`, `type` or `area`, unless the config opens them ([reserved sets](php-config.md#reserved-sets)) |
| `POST /editor/history` | `{"id": N}` | `200 {history}`: the rule's saved versions, oldest first, each `{id, kind, rule}`: `kind` is `origin` (the rule as first saved) or `revision`, `rule` the rule then, in editor form; the newest is the rule as it stands. A read: nothing changes, and a rule in a reserved set is read as any other. `404 {error, error_code: "NO_HISTORY"}` from a store that keeps none; `404` for an unknown id; `400` (`Send {"id": N}.`) with no `id`, or one that isn't a whole number of 1 or more, at most 18 digits; `403` without the host's user or its grant (below) |
| `POST /editor/delete` | `{"id": N}` | `200 {deleted, shifted}` (plus `warning` if the host's change hook failed): its (type, area) closes up, 1 … n with no gap; `403 {error, error_code: "RESERVED"}` for a rule in a reserved set; `409` while the rule is active (as the store holds it when it deletes: a rule another author switched on meanwhile is refused), so a rule in use is never deleted by a slip; `400` (`Send {"id": N}.`) with no `id`, or one that isn't a whole number of 1 or more, at most 18 digits (`0` and `007` are not); `404` for an unknown id, or one another author deleted first; `403` without the host's user or its grant (below). Every rule a save or a delete shifts records that user in `updated_by`, and the time |
| `POST /editor/deploy` | `{"type": …, "area": …}` | `200 {deployed: {type, area}}`: the rule cache forgets that tap's rules, so the tap's next evaluation reads what is saved ([the rule cache](php-config.md#the-rule-cache)). A reserved set may be deployed: it changes no rule. `400` (`Send {"type": …, "area": …}: the Tap Rules to deploy.`) unless both are text; `404 {error, error_code: "NO_RULE_CACHE"}` when the config's `ruleCache` is off; `503 {error, error_code: "RULE_CACHE_FAILED"}` when the cache could not forget it: nothing is deployed |
| `POST /editor/redeploy` | `{}` | `200 {redeployed: true}`: every tap's rules forgotten; `404 NO_RULE_CACHE` and `503 RULE_CACHE_FAILED` as Deploy's |
| `POST /editor/hits` | `{"days": N}` | `200 {hits}`: the store's [rule hits](../guides/rule-hits.md) over the last N days (1 to 3650): `days`, `runs`, `hits`, `recording_since`, and the views `never_met` (`{count, rules}`), `met_hardest`, `blocking_most`, `failing_sub_rules` and `slowest`, each at most 100 rules named as they stand now. A read. `400` (`Send {"days": N}: whole days, 1 to 3650.`); `404 {error, error_code: "NO_HITS"}` when the controller was given no report (the config has no `hits`); `503 {error, error_code: "HITS_FAILED"}` when it could not be read. The Practice Lane's store answers it too, at `/practice/hits`, when the config's `hits.practice` is on |
| any route, asked by a user the access control refuses | | `403 {error, error_code}`, before anything else is read: `NO_USER` with no user, `NOT_ALLOWED` (`The user "demo@logictapcraft.pkg" may not use the rules section.`) when the user may not use `rules` (`practice` for the Practice Lane's store) |
| a POST not labelled JSON | | `415 {error}`: `The editor accepts JSON only: send the request with Content-Type: application/json.` |
| a body that is not a JSON object (a list, a number, text, `null`, or not JSON) | | `400 {error}`: `The request body is not a JSON object.` |
| any other method or path | | `404 {error}`: `Unknown editor action: <method> <action>` |
| any failure | | `500` with a generic message; the details go to the host's PSR-3 logger. With the config's [debug](php-config.md#debug) on (the controller's logger is `$services->logger()`'s), the body adds `detail`, the failure's own text, as a `503 HITS_FAILED` and a `503 RULE_CACHE_FAILED` do |

**`target` is stored as one JSON list of paths.** The package's `RuleRepository` writes it with
`json_encode`, never by joining strings: two targets joined with `"."` would read back as one path.

The data and evaluation routes answer in one envelope:

```json
{ "success": true, "data": { }, "error": null, "error_code": null }
```

---

## Data

| Method · Path | Purpose | Notes |
|---|---|---|
| `POST /data-source/{name}` | Fetch a data source | The body is the request's criteria, as the source reads them (the JS engine sends `{"foreign_key": "copperleaf"}`, and any more the page gives), answered by `DataSourceController::handle($name, $body)` through `DataSourceService` over the sources the host registers. `200` with `data`; `403 not_authorized` (the source's `validate()` does not trust the request); `404 not_found` / `no_record`; `422 invalid_criteria` (a body that is not a JSON object among them, and criteria holding what JSON can't carry: `1e400` reads as infinity, `The request to "lender" is not valid: criteria.big is Infinity, not a finite number.`); `502 fetch_failed` / `invalid_data_format` (`DataSourceException::httpStatus()`). A refusal's `error` is only ever a `DataSourceException`'s message and its `error_code` one of `DataSourceException::REASONS`; it adds `detail`, what was wrong in the refusal's own words (the source's reason for `not_authorized`, the problems for `invalid_criteria` and `invalid_data_format`) or `null`, which a rule that reads the source reports in `engine_error` in either engine; anything else that fails is `502 fetch_failed` with fixed text, the cause only in the log |
| `POST /tap-rules` | Fetch a tap's rules, for the JS engine in the browser | The body is `{"type": …, "area": …}`, answered by `TapRulesController::handle($body)` from the source the host gives it (`$services->tapRules(…)`: the rule cache when the config's [`ruleCache`](php-config.md#the-rule-cache) is on, else the store; the browser never knows which). `200` with `data` the active rules of that exact (type, area), each row as stored, `[]` for a set with no rules; `422 VALIDATION_ERROR` unless both are text; `503 RULES_UNAVAILABLE` when the store can't be read, its cause only in the log. The shipped `httpTransport` sends the engine's Tap Rules here (`endpoints.tapRules`) |
| `POST /hits` | Record one run of the JS engine, or of [an engine of your own](engine-contract.md#its-runs-in-rule-hits) | The body is the run, `{"type", "area", "result", "elapsed_us", "rule_elapsed_us"}`, with `"port"`, your engine's name, when it isn't the JS engine's, answered by `HitsController::handle($body, $contentType)` over the recorder the host gives it (`$services->ruleHits()`): read into a run of port `js`, or of the `port` it names (never `php`), and its hits, the result itself never kept ([rule hits](php-config.md#rule-hits)). `200` with `data` `{"hits": n}`; `404 HITS_OFF` when the config has no `hits` (the page then stops sending); `415 NOT_JSON` unless labelled `application/json`; `422 VALIDATION_ERROR`, naming what is wrong, for a body that is not a run, a set the engine could not evaluate, or a run naming a rule outside its set (`Invalid run: rule 8 is not a rule of its set, FORM_LOAD · SOLAR_APPLICATION: nothing was recorded`); `503 HITS_UNAVAILABLE` when the record fails, its cause only in the log. The shipped `httpTransport` sends here (`endpoints.hits`) when the JS config's `hits` is on |

Anything other than the engine (a script, a test, a headless browser) asks the same route the same way:
one source at a time, each by its own key. A source keyed by another's field is asked after it, with
that field's value (an application's `lender`, then `lender` by that name).

## Evaluation

The evaluation group is one endpoint, `POST /evaluate`: one question, one conclusion. There is no
`/validate`: a rule is validated where it enters the store.

### `POST /evaluate`

```json
{
  "type": "STATUS",
  "area": "APPROVED",
  "data_sources": {
    "request": { "start": "2026-11-12", "payment_type": "LEASED" }
  },
  "load": { "lender": { "lender": "copperleaf", "region": "north" } }
}
```

**Built** (the server-side flow), answered by the package's `Controllers\EvaluationController` (a host mounts it, or writes its own):

1. Each entry in `load` (source name → criteria) is fetched through `DataSourceService::load()`. One
   that can't be had is left out, and only the rules that read it drop out.
   `data_sources` are registered as they are given, with an empty `{}` kept as an object (the
   controller reads the body as its raw JSON text). A source in both is a `VALIDATION_ERROR`, and so is a
   `data_sources` name the host has registered: a registered source is had only through `load`, its
   `validate()` first, never sent by the caller. `data_sources` carries what is being checked (the form's
   own fields, as `request` above).
2. The **active** rules for (type, area) are read from the rule store, in sequence order.
3. The rules are evaluated. The response `data` is exactly the
   [result shape](results-and-failure-semantics.md), including `engine_error`.

Each evaluation writes one line to the host's info log: the message `Tap Rules evaluated.`, with the
context `{type, area, success, conclusion_by, rules, warnings}` (and `engine_error`, its message, when
there is one). The type and area are the caller's text, so they go in the context as sent, never in the
message: a placeholder or line break of their own is never part of a message.

| Condition | Response |
|---|---|
| A body that isn't a JSON object, a missing `type` or `area`, a malformed `data_sources` / `load` (criteria holding what JSON can't carry among them: `load.lender.big is Infinity, not a finite number.`, no source asked), or a `data_sources` name the host has registered | `422`, `success: false`, `error_code: VALIDATION_ERROR` |
| No active rules | `200`, `success: true`, result with `conclusion_notice: null` |
| A `load` source can't answer (no record, down, refused, not JSON) | `200`: the rules that read it drop out, each named in `engine_error` with the source, its reason, the criteria and the paths it reads; the rest of the set still decides ([why nothing is blocked](results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why)). The cause (a failed fetch's error) goes to the host's logger, never to the caller |
| The rule store fails | `200`, `success: true`, result with `engine_error` (`conclusion_by: "engine"`): nothing was checked, never a verdict, and the work goes on ([why](results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why)). `engine_error` says which step failed in the engine's own words; a cause from outside the engine (a database error, a failed fetch) goes to the host's logger, never to the caller |
| A rule the engine can't read or evaluate (a stored row `Rule` refuses, a criteria reference that resolves to nothing) | `200`: that rule drops out and is reported in `engine_error`, with its refusal message or the field it names; the rest of the set still decides |

The Practice Lane's [Run it](../guides/practice-lane.md#run-it) posts the same body (with `data_sources`
only, and `log_levels`, the levels of the PHP engine's lines to answer with: `CRITICAL`, `ERROR`, `WARN`, `INFO`,
`DEBUG`, each once; `CRITICAL` to `INFO` when absent, `422` for any other value; Run it asks for all five) to `{practice}/evaluate`: an
`EvaluationController` the host builds over the practice store, with no data source of its own. Its answer adds
`log`, what the PHP engine logged on the run (`{level, message, context}` each, exactly as the host's logger got
it: with the config's debug off, no `DEBUG` line and an error its class alone), and `debug`, whether it is on; a `422` for a body it can't evaluate has both too. With the JS
config's `hits` on, Run it's browser engine sends its run to `{practice}/record_hits`, answered as `POST /hits` is but
recorded in the practice store's hits (`$services->practiceHits()`, so `404 HITS_OFF` while the config's `hits.practice`
is off), and `405` to any method but `POST`. Those routes, its saved data source and its imports are all the package's
`PracticeController` ([the practice store](../guides/practice-lane.md#the-practice-store)).

One request asks one question, (type, area) over its data, and gets one conclusion, so there is no batch
route: to evaluate several taps or several records, ask once for each.

## Rule administration

`Controllers\RuleApiController`, mounted where the host chooses (at the root here). Every answer is the
envelope above. **A save and a delete are the Rule Editor's own** (`Editor\RuleSaver`, as `EditorController` saves): the same checks
([validation on save](../guides/rule-manager.md#validation-on-save)), the same numbering of each set
1 … n, the access control's user in `updated_by` (there is no fallback) and the same change hook. Every
route asks for the `rules` section first, once a request.

```php
$api = new RuleApiController($services->rules(), $services->access(fn() => $currentUser->email), $services->logger($logger), reserved: $services->reserved());
[$status, $body] = $api->handle($_SERVER['REQUEST_METHOD'], $path, file_get_contents('php://input'), $_SERVER['CONTENT_TYPE'] ?? null, $_GET);
```

| Method · Path | `data` on success | Notes |
|---|---|---|
| `GET /rules` | every rule, in editor form, ordered by type, area and sequence | |
| `GET /rules?type={type}&area={area}` | one tap's rules: its **active** rules, in sequence order | Matched exactly (`status` is not `STATUS`). An empty set is `success: true`, `data: []`. Only one of the two given, or either empty, is `422 VALIDATION_ERROR` |
| `GET /rule/{id}` | the rule | `404 NOT_FOUND`; an id that is not a whole number of 1 or more is `400 BAD_REQUEST` |
| `POST /rule` | `{rule, shifted, renumbered}`, as the editor's save | The body is the rule itself, labelled `application/json` (`415 NOT_JSON` otherwise). No `id` inserts, an `id` updates. A place already taken sends the rule to the end of its set: the API never makes room. A refused rule is `422 VALIDATION_ERROR` with `data.errors` keyed by field, as the editor shows them; one in a reserved set, or saved into one, `422 RESERVED` |
| `DELETE /rule/{id}` | `{deleted: its id, shifted}`, and `warning` as the editor's delete | `403 RESERVED` for a rule in a reserved set; `409 RULE_ACTIVE` while the rule is active: switch it off first. Its set closes up |
| `GET /operators` | the operator catalog | |
| `GET /health` | `{status: "ok", rules, active}` | The store answers, and how many rules it holds and how many are on |

| `error_code` | Status | When |
|---|---|---|
| `VALIDATION_ERROR` | 422 | the rule is refused, or a tap's rules are half named |
| `BAD_REQUEST` | 400 | an id that isn't one; a body that isn't a JSON object |
| `NOT_JSON` | 415 | a `POST` not labelled `application/json` |
| `NO_USER` | 403 | any request when the host supplied no user (blank, or only spaces) |
| `USER_TOO_LONG` | 403 | any request when the host supplied a user longer than 255 characters, more than `updated_by` keeps |
| `NOT_ALLOWED` | 403 | any request from a user the access control does not let use the `rules` section |
| `NOT_FOUND` | 404 | no such rule; no such route |
| `RULE_ACTIVE` | 409 | a delete of an active rule |
| `RESERVED` | 422, 403 | a save into a reserved set or of a rule in one (`422`, `data.errors`), or its delete (`403`): its type or area starts the reserved prefix, `LTC_` unless your config says otherwise ([reserved sets](php-config.md#reserved-sets)) |
| `FAILED` | 500 | anything else: a generic message; the details go to the host's PSR-3 logger |

The `RULE_ACTIVE` and `RESERVED` checks are made again inside the store's delete, of the rule as the store holds it
at that moment (`RuleRepositoryInterface::delete()`'s check): a rule another author switches on, or moves into a
reserved set, while it is being deleted is refused, never deleted.

A save or a delete here leaves [the rule cache](php-config.md#the-rule-cache) alone, as the editor's does: the
evaluations read it once the author deploys its set in the Rule Editor, or its `ttl` runs out. The
controller's optional change hook (`onChange`) is called after every save and delete, for a host's own
follow-up.
