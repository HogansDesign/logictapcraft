<!-- audience: adopter, author · depth: guide -->
<!-- summary: The narrow job Tapcraft does, when logic belongs in code instead, and the tools it is not -->
# When Not to Use Logic Tapcraft

_Last updated: 2026-12-29 21:37:10 CST_

Logic Tapcraft does one narrow job. Most logic belongs in code, reviewed and released with the code around
it. This page states the job, the test for whether a check is a rule, and the tools Tapcraft is not.

## The job

One bounded decision at a point the host has tapped. The host asks once, with the data it has
(`evaluate(type, area)`); the rules of that set run in sequence over that one snapshot; the set
answers block, warn or proceed, with every rule's result in the answer.

| Tapcraft does | It does not |
|---|---|
| One synchronous pass over one snapshot of data | Keep state from one call to the next, or wait for anything |
| Rules in sequence; a sub-rule only when its parent holds | Chain inside a tap: no rule reads another rule's result. Across taps, rules affect each other only through your data: a handler writes what another tap's data source reads (one tap counts page views, others read the count). The engine remembers nothing |
| Compare a value with a fixed set of [operators](../reference/operators.md) | Loop, compute or call: a value to compute is the host's ([a derived key](../guides/extending-the-engine.md#adding-a-derived-key)) |
| Answer with reactions as data; the host's own handlers act on them ([`call`](../reference/reactions.md#call-host-handlers)) | Reach another system by itself |
| Refuse a malformed rule, visibly, in the same words in both ports | Repair a rule, or guess what it meant |

## Code or rule?

**If the logic needs a loop, state across calls, or another rule's result, it is code, not a rule.**

| The logic | Put it in |
|---|---|
| Changes about as often as the code around it | Code |
| Needs a loop, a calculation, or something remembered from an earlier call | Code |
| Depends on the outcome of another decision | Code |
| Is a check no existing operator expresses | Code ([before you extend](../guides/extending-the-engine.md#before-you-extend)) |
| Is one check a business owner changes often, at a point the host already evaluates, on data the host already supplies | A rule |

What a single rule may and may not do is in [rule authoring](../guides/rule-authoring.md#1-does-it-belong-in-a-rule);
which conditions a rule can express is in [the evaluation model](evaluation-model.md#what-a-rule-can-and-cannot-express).

## What Tapcraft is not

| If you need | Use | Why not Tapcraft |
|---|---|---|
| Steps, waits, retries, long-running state | A workflow or orchestration engine | Tapcraft judges one moment and moves nothing: the host owns the workflow and asks at its checkpoints |
| Gradual rollout, percentages, kill switches for code | A feature-flag service | Flags release code; rules state a business requirement at a checkpoint |
| Who may do what | Your access control, or a policy engine | Tapcraft decides no one's identity or permission ([who does what](overview.md#who-does-what)). It [fails open](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why): a check that can't run lets the work go on. A reaction that locks a field in the browser is interface, not a security boundary |
| Predictions, scores, learned behaviour | A model | Rules are written and fixed. A [data source](../reference/data-sources.md) may hand a model's answer to a rule to check |
| Pricing, tax tables, calculations | Code, or a lookup table | No rule computes a value |
| Business users building applications | A no-code platform | Authors change bounded rules at areas IT has wired; IT writes the data sources and the handlers |

The tools by name, and when each is the better choice: [Logic Tapcraft and its neighbours](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/neighbours.md).

## Without a deploy, not without review

The person who owns a rule can change it without a code deploy. That does not mean without review,
tests or rollback. A rule that went wrong is rolled back in the Rule Editor, from its saved versions
([rule manager](../guides/rule-manager.md#the-editor-as-shipped)). A rule is written switched off and tried in
the Practice Lane before it is switched on ([delivering rules](../guides/delivering-rules.md)); exported, it can
be kept with cases run in CI in both engines ([testing rules](../guides/testing-rules.md)). Who reviews a change
is yours to decide.

## The case against rules engines

The case is well made, and it applies here too:

| The case | What Tapcraft does about it |
|---|---|
| That business people will write the rules themselves "rarely works out in practice" ([Fowler](https://martinfowler.com/bliki/RulesEngine.html)) | Don't hand them all of it. IT decides which rules exist and keeps the ones that can do harm; a manager is given the few that are theirs ([below](#keep-your-rules-in-check)) |
| Moving logic out of code moves it away from the tools that keep code correct ([Soft Coding](https://thedailywtf.com/articles/Soft_Coding), [the configuration complexity clock](http://mikehadlow.blogspot.com/2012/05/configuration-complexity-clock.html)) | Rules can be kept as files, reviewed, and tested as cases, as code is |
| Chained rules are hard to reason about and debug ([Fowler](https://martinfowler.com/bliki/RulesEngine.html)) | No chaining inside a tap: rules run in sequence, and each result names the rule that decided |

Where those answers do not fit a case, the case against is right about it: write the code.

## Keep your rules in check

Martin Fowler's warning is worth taking seriously, and we did. Rules get out of hand when nobody decided who may change which. Deciding is
the work of the IT manager and the developers, before the first rule is written. These are the tools for it:

| He advises | What you have to do it with |
|---|---|
| Keep the rules "within a narrow context" | A rule runs only at its own tap, a type and an area you wired. Tags, and a list that opens on what you search for, keep them findable |
| "Limit or even eliminate chaining" | There is none inside a tap |
| Be able to look down the list and see that each rule makes sense | Each rule says in plain words what it checks and why it exists, and the result names the one that decided |
| Feel the pain of a bad change early | A malformed rule is refused as it is saved. A new one starts switched off, and is tried in the Practice Lane, away from the live rules |
| Test, and with production data | Rules kept as files have cases, run in both engines in your CI. [Rule Hits](../guides/rule-hits.md) shows what each did on your real traffic: never met, met hardest, blocking most |

**Who may change what is yours to set.** Some rules are safe to delegate, and some are not:

| | IT keeps it | A manager is given it |
|---|---|---|
| For example | A lender wants the borrower's job confirmed over a certain price | Tell me when a deal has waited more than 3 days |
| If it is wrong | A loan goes out and comes back | The manager hears of too many deals, or too few |
| Who knows the right answer | IT, from the lender's requirements | The manager: it is how they run the team |

- **Give managers a store of their own.** Each Rule Editor is handed its rule store and the access section it asks for (`section`), so IT's
  rules and a manager's can be two editors over two stores. Whoever may use one is refused at the other. Your app then asks both, each at its tap.
- **Or let them propose.** A manager changes a copy in the [Practice Lane](../guides/practice-lane.md), tries it and exports it; IT checks it and brings it in.
- **Every change has a name on it.** Each rule keeps its saved versions, who saved each and when, and an earlier one can be brought back.
- **What it does not do:** inside one editor there are no levels. Whoever may use it can change every rule in that store, its reactions and scripts
  included, but for the [reserved sets](../reference/php-config.md#reserved-sets). Keep apart what must be kept apart.
