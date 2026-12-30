<!-- audience: adopter · depth: reference -->
<!-- summary: Building an engine in another language: its job, what it can reach, the order of its checks, when it is done -->
# The Engine Contract

_Last updated: 2026-12-29 18:09:18 CST_

Logic Tapcraft comes with two engines, PHP and JavaScript. This page is for whoever wants another, in the language they work in: what an
engine must do, in no language's terms. Build from this page and from your own cases rather than by translating one of ours line by line. **A translation
brings the first language's habits along,** and the second reads them differently without a word: what counts as a digit, whether true
is a number, how a number is written.

What each value means is [operators](operators.md), what comes back is [results](results-and-failure-semantics.md), and how a rule is stored is [the rule schema](rule-schema.md).
[Logic Tapcraft and Python](../guides/python.md#3-build-an-engine) has a start on one, in code.

An engine you build is yours. This contract is ours to keep: our own two engines are held to it, and a change to it is named in the changelog.

## The job

```text
the Tap Rules, as stored ─┐
the data, by source name ─┼─→  engine  ─→  one result, as JSON
the sources it couldn't get, and why ─┤         └─→  its log
the time now ─────────────┘
```

| An engine does | An engine never does |
|---|---|
| Reads each stored rule, and refuses a malformed one | Guesses, defaults or repairs |
| Judges the rules against the data and reaches one verdict | Throws to its caller, or changes what it was handed |
| Lists the reactions the outcomes triggered, and carries out those it can reach where it runs | Runs anything a rule names as code, a page's `script` reaction apart |
| Says what it could not check, in the result and in its log | Lets an unchecked rule look like a checked one |
| Takes "today" from the time it is given, as the UTC date | Reads a time zone, a locale or any other setting of its host to decide |

## What it can reach

**An engine is only the part that decides.** The Rule Manager, the Practice Lane, Rule Hits and the rule stores stay in PHP, installed by Composer, and
serve any engine that can send JSON. With [the backend](php-config.md#switch-it-on) on, yours has:

| It needs | It asks | It gets |
|---|---|---|
| A tap's rules | `POST /tap-rules` with `{"type", "area"}` | The active rules, each as stored |
| A data source | `POST /data-source/{name}` with its criteria | Its data, or why it can't be had. Every source the host registered: ready-made, a Tapcraft Source, or one you wrote |
| A second opinion | `POST /evaluate` | The PHP engine's whole answer to the same question |
| Its runs counted, if you like | `POST /hits` | A place in [Rule Hits](#its-runs-in-rule-hits) |

The answers and refusals are in [the HTTP API](http-api.md#data). An engine that keeps its rules in [a file](js-engine.md#rules-from-a-file), and is handed its data, needs none of them.

Two contracts, then, and only the first is needed: **an engine evaluates**, and what it does with a rule is this page. **It may also report**, and Rule Hits then counts its work
beside ours.

## Its runs in Rule Hits

Optional. Your engine reports each run it finished, and [Rule Hits](../guides/rule-hits.md) shows which rules it met, which blocked and which cost the most.

**It needs** the rules it judged to be the ones in Tapcraft's MySQL store, read through `POST /tap-rules`, because each hit is kept against its rule's `id`; and
[rule hits switched on](../guides/rule-hits.md#switch-it-on).

```json
{
  "port": "python",
  "type": "MODEL",
  "area": "RELEASE",
  "result": { "success": true, "conclusion_by": null, "evaluations": [] },
  "elapsed_us": 1250,
  "rule_elapsed_us": { "1": 40, "2": 300 }
}
```

| Send | |
|---|---|
| `port` | Your engine's name: a lower-case letter, then lower-case letters, digits, `_` or `-`, at most 20 characters. `php` is refused, since that engine records its own; left out, the run is the JavaScript engine's |
| `result` | The whole result, as it was returned. It is read for what each rule did, and never kept |
| `elapsed_us` | The whole evaluation, in whole microseconds |
| `rule_elapsed_us` | Each rule's `sequence`, and its time with its sub-rules. Every rule in the result needs one, a dropped one too |

- **Never change a verdict for it.** A run that can't be recorded is a line in your log, and the work goes on. A `404 HITS_OFF` means stop sending.
- **Send no run for a set you could not evaluate at all.**
- A run that names a rule outside its own `type` and `area` is refused, and nothing of it is kept.

## The order

The order is part of the standard: a rule with two things wrong must name the same one in every engine, and the log and
`engine_error` must tell the story in the same sequence.

**The set**

1. Hold each source's data to JSON. One that isn't becomes a source that couldn't be had; the rest go on. Data that arrived as JSON
   text can still fail: a number too large to be finite is not a number JSON can carry.
2. Put the rules in order by `sequence`, reading nothing else yet. Equal ones keep the order given; one that can't be read goes last.
3. Take each rule in turn, as below. One that can't be judged drops out alone.
4. When every rule was inactive, or there were none, log that the set is empty. That is a pass, not an error.
5. Gather the warnings, list the triggered reactions, count what failed without blocking, and conclude on the first failed
   `RESTRICT`: a rule before its own sub-rules, they before the next rule.
6. Only then carry out reactions. Nothing they do changes the verdict.

**A rule**

| Step | Question | If not, the rule drops out as |
|---|---|---|
| 1 | Is it switched on? Asked before the rest of the row is read | *(skipped: not a drop, and not in the result)* |
| 2 | Is every column what it must be? | `row_refused` |
| 3 | Could every source it reads be had? Its fields' sources first, then its references' | `source_unavailable` |
| 4 | Is each field in the data? | `field_missing` |
| 5 | Does each hold something? | `field_blank` |
| 6 | Is each a value, not an object? | `field_not_a_value` |
| 7 | Is each one value, not several? | `field_several_values` |
| 8 | Is each the kind its operator reads? | `field_not_a_boolean`, `field_not_a_number`, `field_number_out_of_range` (text), `field_not_a_date` |
| 9 | Can each `{{ }}` reference be used? Left to right, as below | the reference's own reason |
| 10 | The operator decides | |

- **A step looks at every field before it answers,** and names all that fail it together. The next step is never reached.
- **`exists` skips steps 4 to 8, `is_empty` steps 5 to 8:** there, those are the question.
- **A sub-rule** takes the same steps from 3, in its own sequence order, only when its rule passed. An inactive one is listed as passed and
  inactive, with nothing read.

**A reference**, each check in this order:

| Read as | Checks |
|---|---|
| A number (a limit, a count of days) | blank → object → several → not a number. Then, for a range, the lower limit above the upper: `range_reversed` |
| Text, a pattern | blank → object → several → a number out of text range. Then, for a pattern, outside the shared syntax: `field_not_a_pattern` |
| A set | missing → blank → object → not a list → a number out of text range |

A blank reference is `blank_reference`; so is a missing one, a set's apart (`field_missing`).

## Where languages part

Each of these has a plain answer here, and nearly every language has a different one built in. Write these by hand; never lean on the language's own.

| Subject | The standard | The trap |
|---|---|---|
| True and false | Never numbers, and never equal to `1` or `0`, except where `is_true` and `is_false` read them | Languages where true equals 1 |
| Digits, letters, spaces | ASCII, wherever a number, a date, a path or `\d`, `\w` is read. `\s` alone knows more | Matchers that take other alphabets' digits |
| The end of a text | The very end | An end mark that also matches before a last line break |
| Text to number | [One grammar](operators.md#numbers): no separators, hex or infinity | Readers that take `1_000` or `Infinity` |
| Numbers | Double precision, whole ones too | Whole numbers of any size, which compare exactly or raise an error where a double rounds |
| Number to text | The fewest digits that read back the same, no exponent, no `.0`; only [inside the range](operators.md#numbers-as-text) | `100.0`, `1e-05` |
| Trimming | Space, tab, CR, LF, NUL and vertical tab, only | Trims that take every Unicode space |
| Length | Characters (code points), never bytes | |
| Lists and objects | `[]` and `{}` are different things, all the way through | Languages that hold both alike |
| Key order | As given, whole-number keys first, ascending | |
| Dates | [Two forms](operators.md#dates), as UTC, refused unless they write back the same | Date readers that roll over or take a zone |
| Patterns | A matcher of our own that never goes back, over [the shared syntax](operators.md#regex-patterns) | The language's own regular expressions |

## The log

Every engine tells the same story: the same line, at the same level, in the same order, its details under the same names.
The first four are what an alert watches for, so their words are the same everywhere.

| When | Level |
|---|---|
| The whole set could not be evaluated: `LogicTapcraft could not evaluate: proceeding UNCHECKED.` | ERROR |
| Nothing ran: `LogicTapcraft Tap Rules are EMPTY: nothing was enforced.` … | ERROR |
| A rule or a sub-rule dropped out: its number, the reason and the names, **never the data** | ERROR |
| A source's data is not JSON | ERROR |
| An operator was handed what it can't read (no evaluation gets there) | ERROR |
| The same drop in full, data included | DEBUG |
| A rule or a sub-rule was judged: what was checked, what it read, what it decided | DEBUG |
| An inactive rule or sub-rule was passed over | DEBUG |

DEBUG is off unless the host turns it on. An error that isn't Tapcraft's own shows its text only then, in the result too.

## When it is done

Our two engines are held to each other by one set of cases, each answer compared whole. Hold yours to ours the same way: keep
[rules and cases](../guides/testing-rules.md#cases-your-scenarios-run-end-to-end), record the PHP engine's results, and run yours over them. It is done when, on cases that try every operator:

- **the whole result is the same,** every key in its order and every word, with a number compared as a number (`5.0` is `5`)
- every way a rule can drop out has a case, and names the same reason
- every rule our engines refuse is refused, in the same words
- it answers the same whatever time zone it runs in, and leaves the rules and the data as it found them
- what it can't do, it says: such a rule drops out, named in `engine_error`, and never passes in silence
- **what differs is written down,** as [we do for ours](../concepts/two-engines.md#where-the-engines-differ)
