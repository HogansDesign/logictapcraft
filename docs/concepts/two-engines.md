<!-- audience: adopter, author · depth: guide -->
<!-- summary: How both engines reach the same verdict, the semantics they share, where they differ, why a bad rule is refused -->
# Two Engines, One Verdict

_Last updated: 2026-12-28 23:51:40 CST_

Logic Tapcraft has two engines, JavaScript in the browser and PHP on the server. On the same rule and the
same data they reach the same verdict, and on a rule that is wrong they refuse it in the same words. This
page states what they share, how that is held, where the languages make them differ, and why a malformed
rule is refused rather than repaired.

## Why it matters

Sharing one rule between a page and a server is a common reason to choose a rules engine, and where two
ports read values differently, the same rule decides differently in each. JsonLogic, the format most often
chosen for this, publishes a [compatibility suite](https://json-logic.github.io/compat-tables/) run
against its implementations. As generated on 2026-11-30, its reference JavaScript implementation passes
68.72% of it; most ports pass between 62% and 70%, and three pass more than 98%. Part of that gap is
operators older ports never claimed. The rest is values the format never pinned down: what nothing is,
what counts as true, when text becomes a number.

Tapcraft pins those down, once, for both engines. Parity is the goal wherever the languages allow it:
both engines meet at the lowest point they have in common, and a rule that needs more than that drops
out, named in `engine_error`, rather than decide differently in each. Where a language makes one engine
do what the other can't, it is [stated below](#where-the-engines-differ).

## What both engines read alike

| Question | The answer, in both |
|---|---|
| A field not in the data, or holding nothing | The rule drops out, naming the field; it neither passes nor fails. `exists` is the exception: whether there is a value is its question ([operators](../reference/operators.md#a-field-not-in-the-data-or-holding-nothing)) |
| A number | One grammar: a JSON number, or text that is a plain decimal number. No hex, no `Infinity`, no `"1,000"`; anything else drops the rule ([numbers](../reference/operators.md#numbers)) |
| True or false | `true`, `false`, `1`, `0`, `"true"`, `"false"`, `"1"`, `"0"`, and nothing else ([booleans](../reference/operators.md#booleans)) |
| A set | A list with something in it. Members compare as text, and a blank (`null`, `""`) is never one, nor the text `"null"` ([sets](../reference/operators.md#sets)) |
| A date | A date or a date-time with no zone, computed as UTC: no time zone or daylight-saving rule applies ([dates](../reference/operators.md#dates)) |
| A list of one value | That value |
| Order and verdict | Rules in sequence; a rule's sub-rules only when it holds; the first failed `RESTRICT` decides ([evaluation model](evaluation-model.md)) |

## How it is held

- **One shared set of cases.** Both engines run the same cases, each holding a tap's rules, their data and
  the whole result it must reach, compared to the byte. Each operator is checked against every shape of
  value it can meet. A release is built only when every case passes in both
  (`coverage/TEST-SUMMARY.md` in the package says what this copy passed).
- **One way to read a rule.** Both engines read each column of a rule by one contract: the same required
  fields, the same refusals, the same message.
- **Your own rules too.** Your rules' cases run in both engines in your CI
  ([testing rules](../guides/testing-rules.md#cases-your-scenarios-run-end-to-end)).
- **Where they differ, it is listed.** Every difference is a row [below](#where-the-engines-differ), never
  silent.

## Where the engines differ

Each difference has a **Key**, the name it goes by, and a kind:

- **`inherent`**: the language, or where the engine runs, decides. It stays, and is stated here so you can
  write around it.
- **`lagging`**: one engine has not caught up yet. It is closed in a later release, and the changelog
  says so.

| Key | Kind | JavaScript | PHP |
|---|---|---|---|
| `reactions` | `inherent` | Runs the page reactions (`readonly`, `hide`, `remove`, `script`); lists a `call` | Runs a `call` through the host's handlers; lists the page reactions ([reactions](../reference/reactions.md)) |
| `hits-times` | `inherent` | A run is timed from `evaluate()`, its data sources loaded before it by `load()`; times read from `performance.now()`, which a browser may coarsen | A run is timed from before its data sources load (`EvaluationController`, or your own caller); times read from `hrtime()`. Which rules are timed, the hits a result makes, and which runs are recorded (never a set the engine could not evaluate) are alike: only the numbers differ ([rule hits](../reference/php-config.md#rule-hits)) |
| `regex-limits` | `inherent` | No such limits: a match reaches a verdict, however long it takes | A match that reaches PCRE's backtrack limit, or a pattern too large for PCRE once its counts are written out (`(\d-){2000}`), drops its rule (`evaluation_failed`) |

How far parity goes before a difference is stated: `regex-limits` is what is left after both engines
refuse the pattern shapes that can run away (alternatives or a variable quantifier inside a repeated
group, two unbounded repeats nothing keeps apart: [regex patterns](../reference/operators.md#regex-patterns))
and match a value only up to 10000 characters. The guard is the strictest rule both engines keep alike;
what can still differ is a pattern it lets through that PCRE's limit stops on some long text, or that PCRE
cannot hold at all. A
pattern read from a data source is held to the same guard on every evaluation.

## A malformed rule is refused

A rule is configuration that can change without a code deploy, so both engines treat each rule as untrusted
input: read by one contract, and refused, visibly, when it is not what its column says. Nothing is
guessed, defaulted or repaired.

| When | What happens |
|---|---|
| A rule is saved | The Rule Editor checks its shape and refuses it, saying why ([rule manager](../guides/rule-manager.md)) |
| A rule is read for an evaluation | A rule an engine refuses drops out of the set, named in `engine_error`; the rest of the set still runs ([results](../reference/results-and-failure-semantics.md#engine_error)) |
| A value in the data is not what the operator reads | The rule drops out, naming the field and the reason; never judged on a guess |

Configuration that changes without a deploy is how two well-known outages began. CrowdStrike's 2024
outage came from rule-like content files a validator let through
([root cause analysis](https://crowdstrike.com/wp-content/uploads/2024/08/Channel-File-291-Incident-Root-Cause-Analysis-08.06.2024.pdf)).
Cloudflare's of November 2025 came from a generated feature file larger than a hard limit, after which it
chose to treat its own files "in the same way we would for user-generated input"
([Cloudflare](https://blog.cloudflare.com/18-november-2025-outage/)). Neither was a rules engine; both are
the failure Tapcraft's refusal is for, and its [fail open](../reference/results-and-failure-semantics.md#fail-open)
principle keeps one bad rule from stopping work.

**No rule is run as code**, with one exception by design: a `script` reaction is code, and IT decides who
may write one ([scripts](../reference/reactions.md#scripts)). The PHP engine never evaluates or includes
anything a rule names. Its only dependencies are two interface standards, `psr/log` and
`psr/simple-cache`; the JavaScript engine has none.
