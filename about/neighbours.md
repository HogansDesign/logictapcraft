<!-- audience: prospect · depth: guide -->
<!-- summary: A PHP rules engine, the same rules in browser and server: the families and tools you may weigh, and the differences -->
# SwitchCraft and Its Neighbours

_Last updated: 2026-12-14 22:16:55 CST_

If you are looking for a PHP rules engine, or for one set of rules that decides the same way in the
browser and on the server, these are the tools you are likely weighing. SwitchCraft sits where three
families meet: it is tapped like a hook, changed like a feature flag, and decides like a rules engine.
Facts about other projects are as of December 2026, each linked to its source.

## The families

| Family | Examples | What it shares with SwitchCraft | Where SwitchCraft differs |
|---|---|---|---|
| Rules engines and expression languages | [json-rules-engine](https://github.com/CacheControl/json-rules-engine), [JsonLogic](https://jsonlogic.com/), [Symfony ExpressionLanguage](https://symfony.com/doc/current/components/expression_language.html), [GoRules ZEN](https://github.com/gorules/zen), [Drools](https://kie.apache.org/drools/) | A decision held as configuration, changed without a release | They return a decision and leave the rest to code. SwitchCraft carries it on through reactions and handlers, reads its data through your data sources, and runs the same rules in browser and server |
| Feature flags and remote config | [OpenFeature](https://openfeature.dev/), [Unleash](https://www.getunleash.io/), [LaunchDarkly](https://launchdarkly.com/) | A point in code whose behaviour changes without a release | A flag picks between branches the code already has. SwitchCraft decides on the data at the point and can set new things in motion through handlers |
| Deployment and quality gates | [Azure Pipelines approvals and checks](https://learn.microsoft.com/azure/devops/pipelines/process/approvals), [SonarQube quality gates](https://docs.sonarsource.com/sonarqube-server/2025.4/quality-standards-administration/managing-quality-gates/introduction-to-quality-gates) | A run pauses at a point, checks kept outside the code decide pass or fail, and a check can call another system | They live in the delivery pipeline, between stages or on a build's metrics. SwitchCraft taps a path inside the running application, in browser and server |
| AI guardrails | [NeMo Guardrails](https://github.com/NVIDIA-NeMo/Guardrails) | Configurable rules at a point in a running path that block, allow or change what passes | They are built for a model's inputs and outputs. SwitchCraft can tap that prompt-and-response path, before the prompt and after the answer, and any other path; a model's answer can also be a data source it reads |
| Policy engines | [OPA](https://www.openpolicyagent.org/), [Cedar](https://www.cedarpolicy.com/) | The decision moved out of the code, asked for at a point | They decide who may do what. SwitchCraft decides no one's identity or permission ([who does what](../docs/concepts/overview.md#who-does-what)) |
| Hooks, events and middleware | Framework event listeners, plugin hooks, interceptors | A tap in a running path that can reach other systems | A hook runs code, which ships with a release. SwitchCraft's tap runs configuration |
| Workflow and automation | [Temporal](https://temporal.io/), [n8n](https://n8n.io/), [Zapier](https://zapier.com/) | Acting on other systems when something happens | They own the flow, its steps and its state. SwitchCraft owns one moment in your flow and keeps no state |

Side by side, by each family's usual shape (not measured per product):

| Family | Changes without a release | Decides on the data at the point | Acts after deciding | Same rules in browser and server | Owns the flow and its state |
|---|---|---|---|---|---|
| SwitchCraft | Yes | Yes | Yes, through your handlers | Yes | No |
| Rules engines | Yes | Yes | Partly (Drools runs actions) | Partly (JavaScript libraries) | No |
| Feature flags | Yes | Partly (user context) | No | Partly (client and server SDKs) | No |
| Deployment and quality gates | Yes | Partly (pipeline and build data) | Partly (calls a function or an API) | No | No |
| AI guardrails | Yes | Partly (model inputs and outputs) | Partly (block or rewrite) | No | No |
| Policy engines | Yes | Yes | No | Partly (OPA as WebAssembly) | No |
| Hooks and middleware | No | Yes | Yes | No | No |
| Workflow and automation | Yes | Yes | Yes | No | Yes |

## The tools people search for

| Tool | What it is | Choose it when | Where SwitchCraft differs |
|---|---|---|---|
| [Symfony ExpressionLanguage](https://symfony.com/doc/current/components/expression_language.html) (PHP) | An expression language: one expression, written as text, evaluated against variables | You write the expressions yourselves, and one value from one expression is the whole answer | A rule is a row in a fixed shape, refused when malformed. The answer is a verdict with every rule's result and the rule that decided. Nothing a rule names is called: [ExpressionLanguage can read PHP constants](https://symfony.com/doc/8.2/expression_language.html) unless you limit them |
| [JsonLogic](https://jsonlogic.com/) ([json-logic-js](https://github.com/jwadhams/json-logic-js), [json-logic-php](https://packagist.org/packages/jwadhams/json-logic-php)) | A JSON format for logic expressions, with independent ports in many languages | You need one expression format across many languages | Two ports, held to one set of cases, result for result. JsonLogic's ports pass from 42% to 100% of its own [compatibility suite](https://json-logic.github.io/compat-tables/); part of that gap is operators older ports never claimed ([two engines, one verdict](../docs/concepts/two-engines.md#why-it-matters)) |
| [json-rules-engine](https://github.com/CacheControl/json-rules-engine) (JavaScript) | A rules engine for Node: rules of conditions that emit events | Your rules live in a Node service | One package for PHP on the server and JavaScript in the browser, with a Rule Editor |
| [GoRules ZEN](https://github.com/gorules/zen) | A business rules engine written in Rust, with native bindings for Node.js, Python, Go, Java, Kotlin and .NET, decision tables and graphs, an open-source JDM editor, and the GoRules platform around it | You want decision tables or graphs, in one of its languages, from one native core | PHP with no native binary: the PHP engine is PHP, the browser's is JavaScript, both held to the shared cases. Rules are rows in sequence, not tables or graphs |
| [Drools](https://kie.apache.org/drools/) (Apache KIE) | A forward- and backward-chaining inference rule engine, a DMN decision engine, and more | Rules that fire on facts and fire one another, or DMN decision models | No chaining and no DMN: one pass over one snapshot, rules in sequence ([when not to use SwitchCraft](../docs/concepts/when-not-to-use.md)) |
| [ruler/ruler](https://packagist.org/packages/ruler/ruler), [hoa/ruler](https://packagist.org/packages/hoa/ruler) (PHP) | Rule libraries for PHP: conditions written in PHP, or in a small language | You want a condition evaluated inside your own code | hoa/ruler is marked abandoned on Packagist (its last release 2017); ruler/ruler's last release was in 2022. SwitchCraft's rules are configuration the people who own them change, with an editor and cases |
| [OPA](https://www.openpolicyagent.org/), [Cedar](https://www.cedarpolicy.com/) | Policy engines: who may do what | Authorization | SwitchCraft decides no one's identity or permission ([who does what](../docs/concepts/overview.md#who-does-what)) |

## What none of them answers for you

Whichever tool you choose, three questions are yours:

- **Who changes a rule, and who reviews it.** Changing a rule without a deploy is not changing it
  without review ([without a deploy, not without review](../docs/concepts/when-not-to-use.md#without-a-deploy-not-without-review)).
- **How a rule is tested before it is switched on.** SwitchCraft's answer is cases you write for your
  rules, run in both engines in your CI ([testing rules](../docs/guides/testing-rules.md)).
- **Whether the project will still be maintained.** SwitchCraft's promise is in
  [maintenance](maintenance.md).

And one most rule engines leave to you: **whether your rules are earning their keep.** SwitchCraft can record what
every rule does in your runtime, in either engine: the rules never met, those met hardest, those that keep saying no,
the sub-rules that miss, and what each costs ([rule hits](../docs/guides/rule-hits.md)).
