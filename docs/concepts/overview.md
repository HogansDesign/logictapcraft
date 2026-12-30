<!-- audience: adopter, author · depth: start -->
<!-- summary: What Tapcraft is, its two packages, what it is for, what sets it apart, who does what, its principles, the two ports -->
# Logic Tapcraft — Overview

_Last updated: 2026-12-29 22:28:28 CST_

**Nothing stays the same. That's why we have a job.** Tap your code once, where something gets decided. From then on, what gets checked there is a list you can read, test, count and change.

**You bring the words. Tapcraft brings the structure.** Logic is logic, whatever language your software is written in. Tapcraft gives you
one way to write down what must be true, and turns it into control over your business.

**It comes as two packages:**

| | What it is |
|---|---|
| **[Logic Tapcraft](https://github.com/HogansDesign/logictapcraft)** | **The core.** The rules engine, in PHP and JavaScript, with its Rule Editor and Practice Lane |
| **[Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources)** | **Ready-made integrations.** Live public data your rules can read today: weather alerts, drug shortages, car recalls, exchange rates, respiratory illness, exploited software. Free, with no key. Use one as it is, extend it, or copy it to build your own ([see them all](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources)) |

The host asks once, at a point in its execution it chooses (`evaluate(type, area)`, with its
data): may this go on, may this be sent, is this record complete? The Tap Rules for that point answer.
Its rules run in sequence, a rule's sub-rules only when it holds, each reading the data the host
supplied; together they reach one verdict, block, warn or proceed, with the reactions that follow, on
the page or in a handler of the host's on the server, which can reach any system the host connects.

![The demo, Acme Solar's loan application: Luis, a sales agent, has just picked First Westmark Bank for Rosa Whitaker's $42,000 loan. Tapcraft's answer is up, under a purple badge, Logic Tapcraft stopped this: First Westmark Bank can't be picked yet, and the application still needs someone at the borrower's work to confirm the job, and a certified appraisal, each a link to its place on the page, with the rule that asks for it under it.](../images/demo-form.png)

*The demo that ships: the application is the app's, the list is the rules'. Everything still needed, at once, by that lender's own settings.*

**Why it exists.** What a point in a running process should accept changes more often than the code
around it: a discount for paying by ACH, but only in Texas, and next month Ohio. IT taps the point once; after that a rule is added, changed
or switched off as configuration, tried against cases first, and the code stays as it is. The core is one package (both engines, the Rule Editor, templates, samples and
documentation) that runs inside the host's own application, not a hosted service. Each tap does one bounded
job: [when not to use Logic Tapcraft](when-not-to-use.md).

> **About the examples.** The examples are illustrations, credited to no one: a deploy step, a data
> import, a checkout and, through most of these pages, the demo's loan application. They show how a host
> shapes its data for the engine. The engine knows nothing about any of them.

---

## What it is for

**You may already have one of these. Tap it, and its rules can change without touching the code.**

| You already have | Now a rule on it can ask | Ready to tap |
|---|---|---|
| A crew or delivery schedule | Is there severe weather in the counties we are going to? | [Weather alerts](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/weather-alerts.md) |
| A medication order | Is it in shortage, and does any maker still have it? | [Drug shortages](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/drug-shortages.md) |
| A vehicle check-out | Is there a recall that says not to drive this model? | [Car recalls](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/car-recalls.md) |
| An invoice to a customer abroad | What is this price in their currency today? | [Exchange rates](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/exchange-rates.md) |
| A visitor check-in | Is there more flu in our state than in the country? | [Respiratory illness](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/respiratory-illness.md) |
| A release checklist | Do we run software with a flaw attackers are using? | [Known exploited](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/known-exploited.md) |

Each of those answers comes from an official public service, free and with no key: the **Tapcraft Sources**, each with
worked rules to run and change. [What a rule reads in each](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources).

**Your own data works the same way.** Whatever your app can load, a rule can read: a customer's limit before a checkout, a change
record before a deploy, a moderation score before a model's answer is shown. Your developers tap the point once. After that,
the people who own the rule change it: a new limit, a new warning, a date it starts.

**So do your AI's answers, and your machine learning's.** You've already spent the money, on an AI subscription or on machine learning of
your own. Tapcraft is free, and it puts what you paid for to work: your AI or your machine learning rates and ranks, your rules decide what
happens next. Have a job write its scores, its ranks or its lists to a JSON file, and a `FileDataSource` hands them to your rules, one source
or several together ([data sources](../reference/data-sources.md)). A record the job has not reached yet has no score, and the rules that
read it drop out rather than block: [your app decides what happens then](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why).

## What it does

```text
 host page / service                      LogicTapcraft
┌────────────────────────┐   data     ┌─────────────────────────────┐
│ "user is moving this   │ ─────────▶ │ load the rules for          │
│  record to APPROVED"   │            │ (type, area), evaluate each │
│                        │ ◀───────── │ rule against the data,      │
│ block / warn / proceed │  verdict   │ fire reactions, conclude    │
└────────────────────────┘            └─────────────────────────────┘
```

- A **rule** checks one data path with an operator against some criteria, such as
  `request.start` `days_from_today_<=` `[10]`.
- A rule's **sub-rules** run only when the parent passes. This lets the parent act as a precondition
  for the sub-rules.
- A rule's **reactions** act on the page (make fields read-only, hide or remove elements, run a
  script) or call the host's handlers on the server, as each reaction's action says.
- The **verdict** tells the caller whether to block, which warnings to show, and whether any rule
  could not be evaluated.

Each evaluation of a tap is one synchronous pass over that data; rules affect one another only through it.

### Reaching other systems

The engine reaches no other system itself. A data source brings in what another system says (a row, a
permission, a model's answer); a rule checks it; once the verdict is settled, a `call` reaction hands
itself and the data to a handler the host registered by name, and the handler acts.

```text
 a data source              the Tap Rules                      the host's handler
┌───────────────────┐      ┌───────────────────────────┐      ┌─────────────────────────┐
│ office:           │ ───▶ │ exists office.closing_    │ ───▶ │ notifyOfficeClosing     │ ───▶ the office's
│  closing_webhook: │      │   webhook? passes         │      │   (reaction, data):     │      closing system
│  "https://…"      │      │ verdict settled, then     │      │ makes the request,      │
└───────────────────┘      │ call notifyOfficeClosing  │      │ queues or retries it    │
                           └───────────────────────────┘      └─────────────────────────┘
```

Only the PHP engine hands a call to a handler ([`call`](../reference/reactions.md#call-host-handlers)); in the
browser, a `script` reaction runs on the page and can make the request itself, to an address a data source
holds, never waited for ([scripts](../reference/reactions.md#scripts)).

## What sets it apart

| | |
|---|---|
| **The answer explains itself** | Every result lists each rule's outcome (`evaluations`) and names the rule that decided (`conclusion_by`); a rule that could not be evaluated is named in `engine_error`, never silent ([results](../reference/results-and-failure-semantics.md)). In the browser, the [DevLogger](../guides/dev-logger.md) shows the run step by step |
| **An editor and a place to practise** | The [Rule Editor](../guides/rule-manager.md), starter code the host takes and adapts, and the [Practice Lane](../guides/practice-lane.md), where an author imports a copy of a rule, runs it in both engines on data of their own, and exports it back |
| **Two engines, one verdict** | PHP on the server, JavaScript in the browser or [on Node](../getting-started/node.md), one package, reading every value alike and refusing a malformed rule in the same words ([two engines, one verdict](two-engines.md)) |

Rule authors edit bounded rules at the checkpoints IT has wired, on the data IT supplies. They do not
write arbitrary logic: that stays code.

## Who does what

Tapcraft is a package a codebase adopts, not the codebase. It decides nothing about where it runs
or whom to trust.

| Who | Does | Decides |
|---|---|---|
| **IT** (the adopter's developers) | Installs the package, loads the data the rules read, and calls `evaluate(type, area)` at the points it chooses: a save button, a status change, a form load. Wires its own sign-in and ACL into the starter code through `AccessControlInterface` ([access](../reference/php-config.md#access)). Tests its own pages for accessibility; the screens it takes start accessible ([accessibility](../guides/accessibility.md)) | Where and when Tap Rules are evaluated; who may author rules, and what they may write (scripts and calls included, and reactions, which reach any element of the page by its id) |
| **The rule author** | Writes, tries and switches on rules for the areas IT has wired. Each save records who last changed the rule and when (`updated_by`, `updated_at`) | What each checkpoint requires, within what IT allows |
| **Tapcraft** | Evaluates the Tap Rules it is asked for and answers with a verdict and the reactions it triggered. Its starter code asks the host's access control before each section (Rule Editor, Practice Lane, demo) does anything | Nothing about trust: it has no login, password, session or sandbox, decides no one's identity, and protects no host from its own authors. Its `ConfiguredAccessControl` is hard-coded, only to show where IT's ACL plugs in |

A rule for an area no code evaluates does nothing. Once IT has wired an area, a change to what it
requires is an add, remove or change of a rule, live when it is switched on, with no code change or
release. *Example:* the business asks that only one person may press **Save** on the email
distribution page. With that page's area wired, the author adds one rule that reads who is signed in,
with a reaction that locks the button for everyone else.

Each rule's history is kept by the shipped stores: its origin, the rule as first saved, and its last 50
revisions ([the history table](../reference/rule-schema.md#history-logictapcraft_rule_history)). An author rolls
a rule back in the Rule Editor: steps back through its versions and brings one back with a save
([rule manager › history](../guides/rule-manager.md#the-editor-as-shipped)). It is one rule's undo, not an
audit trail or an approval step: anything older, and a deleted rule's, is the adopter's to keep (back up the
rule table, and export what you want to keep, [delivering rules](../guides/delivering-rules.md)), and who
approves a change is the adopter's to decide.

## Design principles

| Principle | Meaning |
|---|---|
| **Fail open** | When the engine cannot evaluate, the user proceeds and the failure is reported. A broken checker never stops work by itself. Where unchecked must mean no, the host closes the gate: [what fails open, what fails closed, and why](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why) |
| **Silence is the defect** | An unchecked transition must never look the same as a checked one |
| **One bad rule disarms only itself** | A rule that can't be evaluated drops out of the set. The rest of the set still enforces |
| **Rules are configuration, switched on or off** | Software stands on code, configuration and data; a rule is configuration, stored in a database or in files, beside the host's code and reading the host's data. It is written through the Rule Editor's checks, never in SQL, and has no draft or approval state: switched off until it is ready, and off again if it misbehaves. With the rule cache on, a switch, like any save, reaches production when the author deploys the rule's set. See [delivering rules](../guides/delivering-rules.md) |
| **A fixed vocabulary** | Operators and data sources form a vetted contract, kept fixed so that anyone can review a rule by reading its configuration, not code. Needing a new one is a signal to rethink the check, not to grow the engine. See [extending the engine](../guides/extending-the-engine.md) |
| **Own data, own enumerations** | Rules compare the host's own data, or what its data sources bring, against values the host defines |

## Two engines, one contract

Tapcraft ships two engines that implement the same rule semantics:

| Port | Where it runs | Use |
|---|---|---|
| [JavaScript](../reference/js-engine.md) | In the browser | Real-time gates, warnings and UI reactions with no round trip |
| [PHP](../reference/php-engine.md) | Server side, behind the HTTP API | Rule CRUD, data-source fetches, and the evaluation that counts: whoever uses the browser can change its answer, so ask again here before anything is saved or sent. Clients with no browser ask here too |

The two ports reach the same verdict on the same rules and data. The contract between them is data,
not code: a rule's stored form ([rule schema](../reference/rule-schema.md)) and its cases
([testing rules](../guides/testing-rules.md)) read alike in both. Both refuse a malformed rule in the same
words, and both pass one shared set of cases before every release: [two engines, one verdict](two-engines.md).

**Take what you need.** Either port works on its own: the JS engine needs no PHP or database. The
MySQL rule store, the HTTP controllers and the Rule Editor are optional extras for a PHP host; nothing
in them runs or is served unless the host mounts it.

**Working in Python?** Your model's answers can be a data source, your code can ask over HTTP, and there is a contract for an engine of your own:
[Tapcraft and Python](../guides/python.md), [the engine contract](../reference/engine-contract.md).

## Next

- [Be careful: this is real power](real-power.md): read it before your first rule goes live
- [Evaluation model](evaluation-model.md): how a tap's rules reach a verdict
- [When not to use Tapcraft](when-not-to-use.md): the narrow job, and when logic belongs in code
- [Data sources ready to tap](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources): what your rules can read today
- [Glossary](glossary.md)
- [Rule authoring](../guides/rule-authoring.md)
