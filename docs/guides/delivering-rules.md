<!-- audience: adopter, author · depth: guide -->
<!-- summary: Changing rules safely: switched off until ready, tried in the Practice Lane, deployed when you say, kept by export -->
# Delivering Rules

_Last updated: 2026-12-28 20:38:33 CST_

Software stands on three legs: **code, configuration and data**, and if any one is wrong, the software is
broken. A rule is **configuration**, stored in a database or in files: never your code, never your data (it
reads your data through your data sources). It is written through the Rule Editor's checks (Rule Manager, or
the HTTP API's rule routes, which save as the editor does); no SQL writes a rule. A rule has no draft or
approval state: it is **switched on or off**, and that switch is how you change rules safely.

| Step | How |
|---|---|
| **Draft it switched off** | An inactive rule is never evaluated ([evaluation model](../concepts/evaluation-model.md#tap-rules)). Save it as often as you like until it is ready |
| **Try it** | Export it, import it into the [Practice Lane](practice-lane.md), and run it there on data of your own, in both engines |
| **Switch it on** | Save it switched on, then deploy it (next). If it misbehaves, switch it off again and deploy that too: with the rule cache on, a rule switched off keeps running until its set is deployed |
| **Deploy it** | With the rule cache on, nothing you save reaches production until you **Deploy** it, or its time runs out ([below](#you-decide-when-a-rule-is-deployed)). With it off, a save is live on the next evaluation |
| **Undo a change** | Step back through its [history](rule-manager.md#the-editor-as-shipped), bring an earlier version back with a save, and deploy it |
| **Keep a copy** | **Export** writes the rule as JSON, to keep wherever you keep things |

---

## You decide when a rule is deployed

With the rule cache on (your IT's choice, in the PHP configuration's
[`ruleCache`](../reference/php-config.md#the-rule-cache)), **you, the rule author, decide when a saved rule
reaches production.** Production reads every tap's rules from the cache; a save changes the stored rule and
leaves the cache alone, so the Tap Rules production reads stay exactly as they were until you deploy.

| In the Rule Editor | What production reads next |
|---|---|
| **Save** | Nothing changes yet: the set as it was last deployed |
| **Deploy** (on an open rule) | That rule's whole set (its type and area), every rule in it as saved |
| **Re-Deploy** (at the top of the editor) | Every tap's rules, as saved |
| No one deploys | The set as saved once its time in the cache runs out (the config's `ttl`; a day as shipped) |

- **A set is deployed whole,** because the cache keeps a tap's rules together. Every rule saved in it since it was last deployed goes with it, your
  colleague's included: look over the set before you press Deploy.
- **Unsaved changes are never deployed.** Save first; Deploy says so if the form still holds changes.
- **Rules delivered as files** (a release that puts a rule file in place) land in the store as a save
  does: production reads them after Re-Deploy, or once their time runs out. Press Re-Deploy as a
  release's last step to make them live at once.
- **The time limit is the backstop.** A set the cache no longer holds (its time run out, the cache restarted)
  is read as saved, so production is never more than the `ttl` behind what is stored.

With the rule cache off, there is no Deploy and no Re-Deploy: every evaluation reads the rules as saved.

## The tap is the safety gate

A rule only ever acts where IT evaluates its (type, area), and a rule that can't be judged never blocks
the work, so that one mistake never stops everyone:

- **A broken rule disarms only itself.** A rule the engine refuses, or one whose data source can't be
  had, drops out of the set; every other rule still applies, and the result's `engine_error` names it
  ([fail open](../reference/results-and-failure-semantics.md#fail-open)).
- **Both engines log it at ERROR** (`… was SKIPPED; the rest of the set still applies.`), so your
  monitoring sees it as soon as it happens ([the log lines](../reference/php-config.md#the-log-lines)).
- **Each sub-rule has its own switch.** Turn off the part that misbehaves and keep the rest.

What the Practice Lane can't try is a reaction's effect on your own pages and handlers: a `script` runs on
your page and a `call` runs your server's code. Try those on your own development host.

## Your rules are configuration you own

Once switched on, a rule changes how your application behaves, and nothing in your application's source
shows it. Treat the rules with the care you give your code.

| Duty | What it takes |
|---|---|
| **Back them up** | The stored rules are your configuration, and where you keep their source of truth is yours to decide. Logic Tapcraft keeps no copy beyond each rule's history (its first version and its last 50 revisions; none for a deleted rule). Back up the rule table, and export what you want to keep |
| **Know where each acts** | For every (type, area), the screens and calls that evaluate it, and for every reaction, the page elements it touches |
| **Describe every parent rule** | Its `description` says what the rule and each of its sub-rules check, and why ([rule schema](../reference/rule-schema.md)). One good description covers the whole rule |
| **Make the descriptions searchable** | Anyone who might report a bug can read them freely, before reporting it |
| **Ask "is a rule causing this?"** | A rule acts out of sight of the application's code. Every troubleshooting process checks the rules, and their definitions, before the code ([diagnostics](diagnostics.md)) |
| **Use `script` and `call` deliberately** | They are code: a script runs on the page, a call runs your server's handler. Use one only when it is the rule's purpose, let only IT write it, and document it for yourself, your peers and anyone affected ([who writes reactions](../reference/reactions.md#who-writes-reactions)) |

Who approves a change, and how, is yours to decide: Tapcraft records who last saved each rule and when,
and asks your access control before any save.

## Testing your rules as files (optional)

Exported rules can become tests. Save each export as `rule_definition.json` in a folder of its own, write
the set's scenarios as cases beside them, and run them in your CI in both engines, every result recorded so
a change to any rule shows in the diff you review:

```text
rules/
├── APPROVED-01-max-amount/rule_definition.json     one folder per rule: its export
├── cases/STATUS/APPROVED.json                    the set's cases
└── results/STATUS/APPROVED.json                  every case's whole result, recorded
```

How to write the cases and run them: [testing rules › cases](testing-rules.md#cases-your-scenarios-run-end-to-end).
It is a choice, never a requirement.

## Across environments

How rules travel between your environments is your process, and Tapcraft assumes none: a pipeline, a
database copy, rule files in a release, or by hand.

- **A rule is identified by Type · Area · Sequence · Target, never by row id.** Each environment has its
  own ids.
- **However a rule arrives, it is read the same way.** It is one row in the shape of the
  [delivered file](../reference/rule-schema.md#delivered-file-rule_definitionjson); both engines read it by
  one contract, and a malformed one drops out of its set, named in `engine_error`, rather than running.
- **By hand, the Rule Editor moves one rule:** export it from one environment and import it in the other.
  It comes in switched off, so nothing decides until you say so, and you switch it on when that environment is ready for it. No one re-types a rule.
- **A saved rule reaches an environment's evaluations once nothing cached stands in front of it.** The
  starter rule cache keeps a set until it is deployed or its time runs out
  ([above](#you-decide-when-a-rule-is-deployed)); with no cache, on the next evaluation; with a cache of your
  own, when you clear it. A page already open keeps the Tap Rules it read until it is loaded again.
- **To prove two environments run the same rules,** compare fingerprints, not row counts
  ([comparing environments](diagnostics.md#comparing-environments)).

## Retiring a rule

Switch it off, and deploy its set. Add to the top of its description why, and when, so the next reader knows it was retired on
purpose. Delete it only when you no longer want it or its history: only an inactive rule can be deleted,
and its history goes with it, so export it first if you want a copy.

## Operators and data sources are different

An operator or a data source is engine or host code, not a rule (see
[extending the engine](extending-the-engine.md)). Move a rule that uses a new one only to an environment
that already has that code: until then, a save there refuses an operator its catalog lacks, and a rule
reading a source the host can't give drops out, named in `engine_error`.
