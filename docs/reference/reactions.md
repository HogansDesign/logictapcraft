<!-- audience: adopter, author · depth: reference -->
<!-- summary: `readonly`, `hide`, `remove`, `script` and `call`: who writes them, their structure, limits -->
# Reactions

_Last updated: 2026-12-28 21:14:41 CST_

A reaction is what a rule's outcome does beyond the verdict: attached to a parent rule or a sub-rule,
triggered when the outcome its `on_condition` names happens. **A reaction never decides a verdict; it
reacts to one.** The verdict is settled first and nothing a reaction does changes it: that is why they
are called reactions. **One structure, both ports. The action says where a reaction runs:**

| Action | Runs on | JS engine (the page) | PHP engine (the server) |
|---|---|---|---|
| `readonly`, `hide`, `remove` | the page | Acts on the page passed to `createLogicTapcraft()` as `document` (none: listed, not acted on) | Listed in the result, nothing more |
| `script` | the page | Runs its one script (base64 in `ids`) | Listed in the result, nothing more |
| `call` | the host | Listed in the result, nothing more | Hands the reaction to the host's handlers that `ids` names, and lists a receipt for each: see [host handlers](#call-host-handlers) |
| When | | Once the verdict is reached, inside `evaluate()`, so they have fired when the result comes back | The same, inside `runEvaluation()` |

**Both ports list the reactions that were triggered** in the result's `reactions`, in order (a parent's,
then its sub-rules'), each the reaction as stored plus `sequence`: the rule's (`3`) or the sub-rule's own (`3.1`).
**A rule that dropped out triggers nothing**, and a sub-rule's reactions trigger only when its parent
passed (sub-rules run only then). Page code never calls a reaction handler.

**A rule may hold both kinds**, and one rule usually runs in both ports: in the browser as the user
works the screen, on the server on what is submitted. Each port runs its own side at its own moment.
**The browser's check is an early warning; the server's is the final word.** The user may change a
value between the two: an amount of 5,000 passes as typed, then 50,000 fails on submit. A `call`
handler acts on its rule's outcome on the server and the data it was sent, never on what the page showed.

**A row never says which port it is for.** The adopter decides that by grouping: its own type and area
for a set that runs in only one port, a separate table with its own editor, or no database at all.
Logic Tapcraft facilitates the adopter's architecture; it never gates it.

## Who writes reactions

`readonly`, `hide` and `remove` are within any rule author's reach. **`script` and `call` are code:** a
script runs in the user's browser with the page's privileges, and a call runs the host's server code.
They are for an advanced implementation, and need the rule author and IT working together.

**Our advice: let only IT write `script` and `call` reactions,** and guard the editor so that other
authors can't. Who may author what is IT's decision, never the engine's
([who does what](../concepts/overview.md#who-does-what)). Tapcraft takes the "great power, great responsibility" approach and enforces none of
this. The caution is real: a script written by someone who doesn't fully understand it is costly to
find and to clean up.

**One way to do it: managers work the levers, IT keeps the code.** The Rule Editor has no setting that hides reactions
from some of its authors, so separate the two by [section](php-config.md#access):

1. Give your managers `practice` and only IT `rules`. A manager writes and tries a rule in the
   [Practice Lane](../guides/practice-lane.md), where nothing they save is live and a reaction is listed, never run.
2. The manager **exports** the rule and sends IT the file: *what do you think of this one?*
3. IT reads it, its reactions first, and **imports** it in Rule Manager, where it comes in switched off until IT saves it switched on.

Need something finer? [Ask](../concepts/maintenance.md#reporting-an-issue).

---

## Actions

| Action | Effect | Scope | `ids` |
|---|---|---|---|
| `readonly` | Locks a field and adds the `logictapcraft-readonly` class: see [read-only](#read-only) | `self`, `parent`, `closest_li` | element ids |
| `hide` | `display: none` | `self`, `parent`, `closest_li` | element ids |
| `remove` | Removes the element | `self`, `parent`, `closest_li` | element ids |
| `script` | Runs a script on the page: see [scripts](#scripts) | none | exactly one base64 script |
| `call` | Calls host handlers by name: see [host handlers](#call-host-handlers) | none | handler names |

**Scope picks what an element reaction acts on**, from each element its `ids` names:

| Scope | Acts on |
|---|---|
| `self` | The element itself |
| `parent` | Its parent element |
| `closest_li` | The nearest `<li>` holding it, itself included |

**An id is looked up on the whole page** (`document.getElementById`), not only in the form being
evaluated: a rule can lock, hide or remove any element of the page that has that id. Who may write
rules is the adopter's to decide ([who does what](../concepts/overview.md#who-does-what)).

An id with no element on the page, or an element with no parent or no enclosing `<li>`, is a WARN in the
logger, and the reaction does nothing there.

### Read-only

`readonly` locks the element its scope picks when that is a field, or else every `input`, `select` and
`textarea` inside it.

| Field | Locked by |
|---|---|
| `textarea`; `input` of type `text`, `search`, `url`, `tel`, `email`, `password`, `number`, `date`, `month`, `week`, `time`, `datetime-local` | The browser's own `readOnly` |
| `select`; `input` of type `checkbox`, `radio` | Blocking the mouse on it and every key but **Tab**: it still takes the focus, so a keyboard or a screen reader can reach it and read its value. A change that comes some other way (a tablet's own picker, a screen reader's adjust gesture, a script) is put back before your page's listeners hear of it: what it held when it was locked. The locked radios of one group are put back together |
| `input` of type `hidden` | Left alone: nobody types in it |
| Any other (`file`, `range`, `color`, a button) | Nothing: a WARN names the field and its type |

Every field it locks is also marked `aria-readonly="true"` ([accessibility](../guides/accessibility.md)), so a screen reader says it can't be changed (a
`select` or a box is otherwise silent about why it refuses). A field already marked `logictapcraft-readonly` is
left as it is, so a rule that fires again on the same screen adds nothing to it. A container holding no field
is a WARN.

When `hide` or `remove` takes away the element holding the focus (or one around it), the focus first moves to
the nearest control before it on the page, or else after it, so a keyboard or a screen reader keeps its place.
A reaction changes the page without a word, so saying what appeared or went away is your page's. After each
evaluation, compare which of your elements show with what showed before, and write the change, in your own
words, into a live region that is on the page from the start (`<p class="visually-hidden" role="status">`): "The
Relationship field is shown." Say nothing on the first run, which only sets the page up.

### The structure, held by both `Rule` classes

| Key | Rule |
|---|---|
| `action` | `readonly`, `hide`, `remove`, `script` or `call` |
| `scope` | `readonly`, `hide` and `remove` only, and required there: `self`, `parent` or `closest_li`. A `script` or `call` with a `scope` key is refused |
| `on_condition` | `on_pass` or `on_fail` |
| `ids` | **A non-empty array of non-blank strings.** Element ids for `readonly`, `hide` and `remove`. For `script`, exactly one entry: the script, base64. For `call`, handler names: each a letter or `_`, then letters, digits, `_` and `.` (`flagForReview`, `closing.recalc`), none twice in one reaction |
| Other keys | The adopter's, kept as they are |
| The column | An array of reaction objects, or one bare object (read as a list of one), or null |

Anything else is refused with the same message in both ports, for example:

| Reaction | Refused with |
|---|---|
| `{"action": "show", …}` | `Invalid reaction.action value: "show"` |
| `{"action": "hide", "scope": "child", …}` | `Invalid reaction.scope value: "child"` |
| `{"action": "script", "scope": "self", …}` | `A script reaction takes no scope: scope is for readonly, hide and remove.` |
| `{"action": "script", "ids": ["d2lu", "ZG93"], …}` | `A script reaction's ids hold exactly one base64 script.` |
| `{"action": "call", "ids": ["../notify.php"], …}` | `Invalid handler name in a call reaction: "../notify.php" (a letter or _, then letters, digits, _ and .)` |
| `{"action": "call", "ids": ["notify", "notify"], …}` | `A call reaction names a handler twice: "notify"` |

### `call`: host handlers

```php
$handlers = [
    'flagForReview' => function (array $reaction, array $data): void { /* switch a path, set a flag … */ },
];
$result = (new LogicTapcraftService($methods, $logger, $rules, $data, $handlers))->runEvaluation();
```

```json
{"action": "call", "on_condition": "on_fail", "ids": ["flagForReview"]}
```

`EvaluationController` takes the same list: `new EvaluationController($rules, $dataSources, $logger,
$now, $handlers)`.

**Fire and forget.** Each triggered `call` hands the reaction (as listed in the result) and the data
sources to every handler its `ids` names, in order, after the verdict is settled. The engine waits for
nothing a handler goes on to do, and nothing a handler does changes the verdict, `success` or
`engine_error`. What the result does say is whether each hand-off happened: the `call` carries one
receipt per name in `handled`.

**A `call` follows its own rule's outcome, not the verdict.** A rule's `on_pass` call fires even when another rule
restricts, or one of its own sub-rules does, and fires again each time the tap is evaluated. The handler is given the reaction and the data, never the
verdict, because the rule that carries the `call` is its gate: check there everything that must be true before it fires.
What the handler does then is yours: Tapcraft only makes the call, as your code might raise an event. What must happen only when the work may go on belongs in your own code, after the result comes back; what a
handler does must be safe to do twice ([be careful](../concepts/real-power.md)).

**The data is shared, read it only.** Every handler of a run is handed the same data sources, the ones
the rules were judged on. An array is a copy, but an object in it (a JSON object read as `stdClass`) is
the same object for every handler: one that changes it changes what the handlers after it read. Read
the data; keep what a handler works out in its own variables.

```json
{"action": "call", "on_condition": "on_fail", "ids": ["notifyManager", "flagForReview"], "sequence": 3,
 "handled": [
   {"name": "notifyManager", "status": 200, "ok": true,  "message": "notifyManager Handler Reached"},
   {"name": "flagForReview", "status": 501, "ok": false, "message": "Not Implemented"}
 ]}
```

| Hand-off | `status` | `ok` | `message` | Also |
|---|---|---|---|---|
| The handler took it | `200` | `true` | `<name> Handler Reached` | |
| No handler has that name | `501` | `false` | `Not Implemented` | A warning in the log |
| The handler threw | `500` | `false` | `Handler Failed` | An error in the log, with what it threw; never in the result |

**Reaching another system** is a `call` and a handler of the host's: the rule reads what the other
system needs (a webhook address in a data source), the call names the handler, and the handler makes the
request. The [overview](../concepts/overview.md#reaching-other-systems) draws it. From the page, a `script` makes the request itself: see [scripts](#scripts).

**No handler is built in:** every name is the host's, and a name the host registers nothing for is
answered `501`. Only the PHP port hands a call to a handler, so only its result carries receipts.

**The engine never includes, requires or evals anything:** a name is looked up in the host's own
list, never read as a path, and what a handler does (include a file it chose, queue a job, alter a
variable) is the host's code.

**Page reactions are one-way.** `hide` never un-hides and `readonly` never unlocks. A screen that is
re-evaluated as the user types (the demo's form) is restored by the host first, then the rules decide
again. A rule that should *show* something is written as a `hide` on the opposite condition. For something your
page keeps hidden from the start, a [script](#scripts) shows it by its id. There is no `show` action because nobody
has asked for one: if you would use it, ask in an issue in Tapcraft's repository on GitHub, or send a pull request.

**Locked fields must look locked**, in every theme the host has. The package ships starter styles
for `.logictapcraft-readonly`, `public/css/logictapcraft.css` (served at `/logictapcraft/css/logictapcraft.css`): an
`input`, `select` or `textarea` it locked is greyed with a not-allowed cursor, a box or a choice faded;
light by default, dark when the browser prefers it (unless the page says `data-theme="light"`) and when
the page says `data-theme="dark"` or `data-bs-theme="dark"`. Its colours are the variables
`--logictapcraft-readonly-bg`, `-text` and `-border`. Link it, set the variables, or style the class yourself.

## When a reaction fails

The verdict is reached before any reaction runs, so none can take it back. An element `readonly`, `hide` or `remove`
cannot act on (one your own code has replaced with something that throws) is logged as an error, `A page reaction
failed; the verdict stands.` `{ action, id, err }`, and the elements and reactions after it still run. A script that
throws is [logged the same way](#scripts), and a `call` whose handler throws is on the server's log.

## Scripts

| Fact | Detail |
|---|---|
| Storage | `ids` holds one entry, the script source **base64-encoded**, so its quotes, backslashes and line breaks pass through JavaScript, JSON, PHP and MySQL with nothing to escape. The engine decodes it with `atob()` and runs it with `new Function('sources', script)` |
| Encoding | **ASCII only:** `atob` reads each byte as one character, so an accent or an emoji encoded as UTF-8 comes back garbled. Write one as an escape (`\u00e9`). Stored text that is not base64 is never run as it stands: the reaction is skipped and logged as an error (`'script' reaction: the script is not base64; it was not run.`) |
| Language | Modern JavaScript, as the browsers the host supports run it |
| Checked | Both `Rule` classes hold `ids` to one entry. Rule Manager refuses to save a script that does not parse: it compiles it as the engine will and never calls it, and shows the browser's syntax error at the script field. The server checks that it is base64 of ASCII. Nothing checks what the script does |
| At run time | A script that throws (a syntax error included, for one saved around Rule Manager) is logged as `'script' reaction: the script failed`; the verdict and the other reactions stand |
| Responsibility | **The script is the adopter's code.** What it does, whether it works and its security are its author's to lint, review and test. Tapcraft runs it as given when its rule's outcome triggers it, and promises nothing more |
| Authoring | Written in Rule Manager's script editor. Delivered for review as `reaction-{n}.js` beside `rule_definition.json`, whose `ids` names the file |
| Shape | A self-invoking function with no parameters. It reads the rule's data through `sources`, a copy of the data sources the engine provides, and reaches the host through the page, as any page script does |

### Mechanics every script needs

```javascript
(() => {
    // 1. Run-once guard: evaluation can run many times per page.
    if (window._myReactionBound) return;
    window._myReactionBound = true;

    // 2. Re-apply after re-renders: the host may rebuild the DOM.
    const apply = () => { /* lock / relabel / bind */ };
    new MutationObserver(apply).observe(document.body, { childList: true, subtree: true });

    // 3. React to tab changes where the target lives on a tab.
    window.addEventListener('hashchange', apply);

    apply();
})();
```

Per-element guards (`el.dataset.bound = "1"`) prevent double binding when the observer fires again.

**Text from data or from a user is written as text** (`textContent`, never HTML). Built into HTML, it would run as markup for
whoever sees it next.

**A script can reach your server, or any other system, from the page.** It reads the address from a data source
in `sources`, so moving the endpoint is a change to data, not to a rule, and sends the request with `fetch`, the
page's own request. It never awaits the answer: the evaluation has already returned its verdict, and nothing the
endpoint does reaches it. Check the address before you post to it, and post once however often the rules run.

### Limits

- **A reaction changes data only when that change *is* the rule's purpose, and the rule's
  description says so.** *Example:* a rule that sends a changed order back for approval clears its
  approval, because sending it back is the rule's purpose. General data entry, defaults and clean-up
  belong in the host application.
- **Use `script` deliberately.** A script changes the page out of sight of the host's code, so a
  bug it causes is reported against the host. Use one only when it is the rule's purpose, and
  document it for its author, their peers and anyone affected.
- **A reaction depends on the host's DOM.** Write down the ids, classes and `data-*` attributes it
  relies on (its **DOM contract**) in the rule's description. Whoever changes that markup checks the
  contract.
- **Security.** `new Function()` runs the script with the page's privileges: no sandbox, no
  filtering. Who may author scripts and calls is the host's to decide, by guarding the editor's
  mount ([who writes reactions](#who-writes-reactions)).
- **Content-Security-Policy.** A page whose policy omits `'unsafe-eval'` from `script-src` blocks
  `new Function`, so its scripts cannot run (each is logged as `'script' reaction: the script failed`), and
  Rule Manager mounted under such a policy cannot check a script's syntax. The policy is the host's.
