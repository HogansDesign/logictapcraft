<!-- audience: prospect · depth: guide -->
<!-- summary: A PHP rules engine, the same rules in browser and server: the families and tools you may weigh, and the differences -->
# Logic Tapcraft and Its Neighbours

_Last updated: 2026-12-29 21:37:10 CST_

If you are looking for a PHP rules engine, or for one set of rules that decides the same way in the
browser and on the server, these are the tools you are likely weighing. Logic Tapcraft sits where three
families meet: it is tapped like a hook, changed like a feature flag, and decides like a rules engine.
Facts about other projects are as of December 2026, each linked to its source.

## The families

| Family | Examples | What it shares with Tapcraft | Where Tapcraft differs |
|---|---|---|---|
| Rules engines and expression languages | [json-rules-engine](https://github.com/CacheControl/json-rules-engine), [JsonLogic](https://jsonlogic.com/), [Symfony ExpressionLanguage](https://symfony.com/doc/current/components/expression_language.html), [GoRules ZEN](https://github.com/gorules/zen), [Drools](https://kie.apache.org/drools/) | A decision held as configuration, changed without a release | Most return a decision, raise an event or run an action written in code. Tapcraft carries the decision on through reactions and handlers, reads its data through your data sources, and runs the same rules in browser and server |
| Feature flags and remote config | [OpenFeature](https://openfeature.dev/), [Unleash](https://www.getunleash.io/), [LaunchDarkly](https://launchdarkly.com/) | A point in code whose behaviour changes without a release | A flag picks between branches the code already has. Tapcraft decides on the data at the point and can set new things in motion through handlers |
| Deployment and quality gates | [Azure Pipelines approvals and checks](https://learn.microsoft.com/azure/devops/pipelines/process/approvals), [SonarQube quality gates](https://docs.sonarsource.com/sonarqube-server/2025.4/quality-standards-administration/managing-quality-gates/introduction-to-quality-gates) | A run pauses at a point, checks kept outside the code decide pass or fail, and a check can call another system | They live in the delivery pipeline, between stages or on a build's metrics. Tapcraft taps a path inside the running application, in browser and server |
| AI guardrails | [NeMo Guardrails](https://github.com/NVIDIA-NeMo/Guardrails) | Configurable rules at a point in a running path that block, allow or change what passes | They are built for a model's inputs and outputs. Tapcraft can tap that prompt-and-response path, before the prompt and after the answer, and any other path; a model's answer can also be a data source it reads |
| Policy engines | [OPA](https://www.openpolicyagent.org/), [Cedar](https://www.cedarpolicy.com/) | The decision moved out of the code, asked for at a point | They decide who may do what. Tapcraft decides no one's identity or permission ([who does what](../docs/concepts/overview.md#who-does-what)) |
| Hooks, events and middleware | Framework event listeners, plugin hooks, interceptors | A tap in a running path that can reach other systems | A hook runs code, which ships with a release. Tapcraft's tap runs configuration |
| Workflow and automation | [Temporal](https://temporal.io/), [n8n](https://n8n.io/), [Zapier](https://zapier.com/) | Acting on other systems when something happens | They own the flow, its steps and its state. Tapcraft owns one moment in your flow and keeps no state |

Side by side, by each family's usual shape (not measured per product):

| Family | Changes without a release | Decides on the data at the point | Acts after deciding | Same rules in browser and server | Owns the flow and its state |
|---|---|---|---|---|---|
| Tapcraft | Yes | Yes | Yes, through your handlers | Yes | No |
| Rules engines | Yes | Yes | Partly (events, or actions in code) | Partly (JavaScript libraries) | No |
| Feature flags | Yes | Partly (user context) | No | Partly (client and server SDKs) | No |
| Deployment and quality gates | Yes | Partly (pipeline and build data) | Partly (calls a function or an API) | No | No |
| AI guardrails | Yes | Partly (model inputs and outputs) | Partly (block or rewrite) | No | No |
| Policy engines | Yes | Yes | No | Partly (OPA as WebAssembly) | No |
| Hooks and middleware | No | Yes | Yes | No | No |
| Workflow and automation | Yes | Yes | Yes | No | Yes |

## The tools people search for

| Tool | What it is | Choose it when | Where Tapcraft differs |
|---|---|---|---|
| [Symfony ExpressionLanguage](https://symfony.com/doc/current/components/expression_language.html) (PHP) | An expression language: one expression, written as text, evaluated against variables | You write the expressions yourselves, and one value from one expression is the whole answer | A rule is a row in a fixed shape, refused when malformed. The answer is a verdict with every rule's result and the rule that decided. Nothing a rule names is called: [ExpressionLanguage can read PHP constants](https://symfony.com/doc/8.2/expression_language.html) unless you limit them |
| [JsonLogic](https://jsonlogic.com/) ([json-logic-js](https://github.com/jwadhams/json-logic-js), [json-logic-php](https://packagist.org/packages/jwadhams/json-logic-php)) | A JSON format for logic expressions, with independent ports in many languages | You need one expression format across many languages | Two ports, held to one set of cases, result for result. JsonLogic's ports pass from 42% to 100% of its own [compatibility suite](https://json-logic.github.io/compat-tables/); part of that gap is operators older ports never claimed ([two engines, one verdict](../docs/concepts/two-engines.md#why-it-matters)) |
| [json-rules-engine](https://github.com/CacheControl/json-rules-engine) (JavaScript) | A rules engine for Node and the browser: rules of conditions that emit events, over facts that can be functions calling an API or a database | Your server and your page are both JavaScript | PHP on the server and JavaScript in the browser or [on Node](../docs/getting-started/node.md), one verdict from both, with a Rule Editor (its backend is PHP) |
| [GoRules ZEN](https://github.com/gorules/zen) | A business rules engine written in Rust, with native bindings for Node.js, Python, Go, Java, Kotlin and .NET, decision tables and graphs, an open-source JDM editor, and the GoRules platform around it | You want decision tables or graphs, in one of its languages, from one native core | PHP with no native binary: the PHP engine is PHP, the browser's is JavaScript, both held to the shared cases. ZEN's own [browser build](https://www.npmjs.com/package/@gorules/zen-engine-wasm) calls itself experimental and evaluates expressions only. Rules are rows in sequence, not tables or graphs |
| [Drools](https://kie.apache.org/drools/) (Apache KIE) | A forward- and backward-chaining inference rule engine, a DMN decision engine, and more | Rules that fire on facts and fire one another, or DMN decision models | No chaining and no DMN: one pass over one snapshot, rules in sequence ([when not to use Tapcraft](../docs/concepts/when-not-to-use.md)) |
| [ruler/ruler](https://packagist.org/packages/ruler/ruler), [hoa/ruler](https://packagist.org/packages/hoa/ruler) (PHP) | Rule libraries for PHP: conditions written in PHP, or in a small language | You want a condition evaluated inside your own code | hoa/ruler is marked abandoned on Packagist (its last release 2017); ruler/ruler's last release was in 2022. Tapcraft's rules are configuration the people who own them change, with an editor and cases |
| [ols/php-ruler](https://github.com/olivier-ls/php-ruler), [phil/rules](https://github.com/parler-haut-interagir-librement/rules) (PHP) | Two new, strict evaluators, from June and November 2026, that show why a rule passed or failed: php-ruler reads an expression written as text, phil/rules a tree of conditions in JSON | You want one condition judged in PHP and explained, with *or* in it if you need it | They explain an answer as Tapcraft does. Their READMEs describe no engine for the browser and no editor for rule authors; Tapcraft has both |
| [leeovery/rules-engine](https://github.com/leeovery/rules-engine) (Laravel) | Named rule sets that answer with a value, kept as dated versions that never change | You are on Laravel 13, and need to run last year's decision again exactly as it was, or publish next April's rules today | Tapcraft needs no framework, and answers with a verdict and reactions. It keeps a rule's last 50 changes, not every version for good, and a rule takes no start date |
| [OPA](https://www.openpolicyagent.org/), [Cedar](https://www.cedarpolicy.com/) | Policy engines: who may do what | Authorization | Tapcraft decides no one's identity or permission ([who does what](../docs/concepts/overview.md#who-does-what)) |

## What people say goes wrong

Complaints people have made in public about rules engines, and where Tapcraft stands on each. Some are not solved here.

| What people say | Where Tapcraft stands |
|---|---|
| **Nobody can see why a rule failed.** json-rules-engine's users asked for it [in 2017](https://github.com/CacheControl/json-rules-engine/issues/34) and [in 2020](https://github.com/CacheControl/json-rules-engine/issues/192) | Every answer lists each rule's outcome and names the one that decided; a rule that could not be checked is named too ([results](../docs/reference/results-and-failure-semantics.md)) |
| **Is it still maintained?** Asked of [json-rules-engine](https://github.com/CacheControl/json-rules-engine/issues/315) and of [Microsoft's RulesEngine](https://github.com/microsoft/RulesEngine/issues/604). hoa/ruler, marked abandoned, was still installed about 37,000 times in a month | A fair question of Tapcraft too: it is new, in beta, and has one maintainer. What is promised is [written down](maintenance.md), and the licence lets you keep a copy of your own |
| **There is no editor.** Asked of Microsoft's RulesEngine [since 2020](https://github.com/microsoft/RulesEngine/issues/19) | The Rule Editor and the Practice Lane come with it, free, as starter code you adapt ([rule manager](../docs/guides/rule-manager.md)) |
| **The same rule decides differently in two places.** JsonLogic's ports pass from 42% to 100% of its compatibility suite | Two engines held to one set of cases, and every difference that is left is listed ([two engines, one verdict](../docs/concepts/two-engines.md)) |
| **Rules kept outside the app are hard to test with it.** [Ad Hoc](https://adhoc.team/2017/10/10/stop-your-business-rules-engines/), after its work on HealthCare.gov, put the rules back in code, under unit and integration tests | The engine runs inside your app, not as a service beside it, and your rules can have cases, run in both engines in your CI ([testing rules](../docs/guides/testing-rules.md#cases-your-scenarios-run-end-to-end)). Writing them is up to you |
| **Business people never do write the rules.** [Martin Fowler](https://martinfowler.com/bliki/RulesEngine.html) says it rarely works out | He is right about handing them all of it. Give a manager the few rules that are theirs, and let IT keep the rest: a store and an editor of their own, a place to practise, a name on every change, and a record of what each rule did. A developer still wires the data ([keep your rules in check](../docs/concepts/when-not-to-use.md#keep-your-rules-in-check)) |

## What none of them answers for you

Whichever tool you choose, three questions are yours:

- **Who changes a rule, and who reviews it.** Changing a rule without a deploy is not changing it
  without review ([without a deploy, not without review](../docs/concepts/when-not-to-use.md#without-a-deploy-not-without-review)).
- **How a rule is tested before it is switched on.** Tapcraft's answer is cases you write for your
  rules, run in both engines in your CI ([testing rules](../docs/guides/testing-rules.md)).
- **Whether the project will still be maintained.** Tapcraft's promise is in
  [maintenance](maintenance.md).

And one most rule engines leave to you: **whether your rules are earning their keep.** Tapcraft can record what
every rule does in your runtime, in either engine: the rules never met, those met hardest, those that keep saying no,
the sub-rules that miss, and what each costs ([rule hits](../docs/guides/rule-hits.md)).
