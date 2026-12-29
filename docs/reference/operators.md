<!-- audience: adopter, author · depth: reference -->
<!-- summary: The catalog, criteria notation, text and data, ranges, sets, numbers, regex, dates, bounds -->
# Operators

_Last updated: 2026-12-28 23:44:21 CST_

The operator catalog is the engine's contract. Every rule is written against it, and that fixed
vocabulary is what lets someone review a rule by reading its configuration instead of code. Adding an
operator is a separate, vetted engine change, made in a new release of Logic Tapcraft.

**The sought value** is the resolved `target` (for a parent) or `depends` (for a sub-rule). Both read a
field alike: **a list of exactly one value, at any depth, reads as that value**, for every operator
(`[true]` and `[[true]]` are `true`, `["2026-12-31"]` is that date). **Several values are never one**: a
field, or a `{{ }}` reference read as one value, that holds a list of more than one drops its rule (or
sub-rule) out, naming it, never judged on its first. `exists` and `is_empty` take several values as
something; a set reads its own reference as a list ([sets](#sets)).

## A field not in the data, or holding nothing

**Every operator confirms it has a value to judge.** A field the rule reads must be in the data and
hold a value, not nothing and not an object; when it doesn't, the engine can't check the rule, so the rule **drops out of the set,
naming the field**. It neither passes nor fails: a `RESTRICT` so dropped does not block, a `WARN` does
not warn, it triggers no reactions and its sub-rules never run. The rest of the set still runs and
concludes as usual. A sub-rule whose `depends` can't be judged drops out alone, and its siblings still
run.

| The field | `engine_error.dropped` entry | Message |
|---|---|---|
| Not in the data (its source, or a field along its path, isn't there) | `reason: "field_missing"`, `context: { fields: ["d.amount"] }` | *This check cannot run because "d.amount" is not in the data.* |
| Holds nothing: `null`, `""`, blank text, `[]` or a list of only those (`[null]`, `[[]]`, `[""]`, at any depth). | `reason: "field_blank"`, `context: { fields: ["d.amount"] }` | *This check cannot run because "d.amount" is blank. Have it set, then try again.* |
| Holds several values: a list of more than one (`["A", "B"]`, `["A", null]`, `[[1], [2]]`), once a list of one is read as its value. Not for `exists` and `is_empty` | `reason: "field_several_values"`, `context: { fields: ["d.v"] }` | *This check cannot run because "d.v" holds several values, not one. Point the rule at one of them, or send one value.* |
| Holds an object (`{"make": "Ford"}`), or a list with one in it: a target that stops one step short of the value | `reason: "field_not_a_value"`, `context: { fields: ["d.address"] }` | *This check cannot run because "d.address" holds an object, not a value. Point the rule at a field inside it.* |

Nothing is ever read as `0`, `""`, `false` or 1 January 1970 in its place. A host that means "no"
sends `false`, and an amount of nothing is not an amount of `0`: send `0` when it is one.

**`exists` and `is_empty` are the two exceptions**: whether the field has a value is their question.
`exists` answers it always, failing (with its own message) on a field that is not in the data or holds
nothing, and passing on anything else (`0`, `false` and `"0"` included). `is_empty` answers it for a field
that is **in the data**, passing when it holds nothing and failing on anything else; a field that is not
in the data is unknown, never empty, so the rule drops out as for every other operator. Pair a check with an `exists` rule when the missing
value should block with words of its own; without one, the check drops out and `engine_error` says why.

| Value in the data | `exists` | `is_empty` | Every other operator |
|---|---|---|---|
| Not in the data | fails | drops out, `field_missing` | drops out, `field_missing` |
| `null`, `""`, `"  "`, `[]`, `[null]` | fails | passes | drops out, `field_blank` |
| `{"make": "Ford"}`, `[{"k": 1}]`, `{}` | passes | fails | drops out, `field_not_a_value` |
| `0`, `"0"`, `false` | passes | fails | judged as that value (`true` and `false` are **not numbers**: `num_*`, `between` and `outside` drop the rule, `field_not_a_number`; see [numbers](#numbers)) |

**Which of the two.** A check has three answers: yes, no and unknown (the rule drops out). A field not in
the data is a no to `exists` and unknown to `is_empty`. Only a fail blocks, and sub-rules run only under a parent that passes:

| To say | Write |
|---|---|
| It must be filled in | `exists`, `RESTRICT` |
| It must be left empty | `is_empty`, `RESTRICT` |
| When it is filled in, then … | An `exists` gate (`LOG`), the rest as its sub-rules |
| When it is empty, then … | An `is_empty` gate (`LOG`), the rest as its sub-rules |

An `exists` gate on a path that is not in the data fails without a word, so its sub-rules never run; an
`is_empty` gate drops out, and `engine_error` names the path.

## Text and data in criteria

A rule is a small language of its own. Its paths walk a JSON data source the way
JavaScript walks an object, `source.field.more`, and its criteria say two kinds of thing: a value the
author types, or a value read from the data. **Data is read with `{{ }}`**, the template convention
(Blade, Mustache); everything else is exactly what the author typed.

| Place | Written | Means |
|---|---|---|
| `target`, `depends` | `["request.start"]` | Always data: no braces needed |
| `criteria` | `["{{ lender.max_amount }}"]` | Data: the value at `lender.max_amount`. Spaces inside the braces are optional |
| `criteria` | `["LEASED"]`, `["a@b.com"]`, `["19.99"]`, `["v1.2"]` | Text the author typed, dots and all |
| `criteria` | `[180]` | The number 180 |

So, with `str_=` on the target `["d.email"]`:

| Criteria | Compares the value with |
|---|---|
| `["{{ lender.contact_email }}"]` | The email the lender's record holds |
| `["a@b.com"]` | The text `a@b.com` |
| `["d.email"]` | The text `d.email`: only `{{ }}` reads data |

A reference is **the whole entry**: `"v{{ d.major }}.0"` and two references in one entry are refused,
and so are unmatched braces. A numeric operator given a bare path (`["lender.max_amount"]`) is refused
with the braced form to write instead.

## Criteria notation

**Criteria is always JSON**, and both `Rule` classes refuse anything else when the rule is read, with
the same message:

| Written | Means |
|---|---|
| `[180]` | The number 180. For a numeric operator a number is a JSON number: `["180"]` is refused |
| `["{{ lender.max_amount }}"]` | A **data reference**: the value at `source.field` (letters, digits, `_`, `-`; one or more dots) |
| `["LEASED", "FINANCED"]`, `["a@b.com"]` | Text the author typed: not empty, no surrounding space, no `{{` or `}}`. `[""]`, `[" "]` and a bare `""` are refused: a field that holds nothing drops its rule before any comparison, so the empty text could never be compared |
| `["LEASED", 3, true, "19.99", "{{ lender.allowed }}"]` | `in_set` mixes all of them; a reference must hold a list with something in it, and adds its items ([sets](#sets)). `[]`, and `null` or `""` in the list, are refused. **A set is not type-safe**: every entry, and the value sought, is read as text, so `3`, `3.0` and a form's `"3"` all match, and `19.99` reads as `"19.99"`. A number in a set is `0`, or `0.000001` to `9007199254740991` either side of 0 ([numbers as text](#numbers-as-text)); a larger or smaller one is written as text |
| `null` | No criteria |

**Why a rule must be this exact:** PHP and JavaScript each have their own ideas about what `"180"`, `19.90`, `0`, `""` and
`null` amount to. Any wiggle room left in a rule would come out as one answer in the browser and another on the server. So
the author says exactly what is meant, a number or text, and gets the outcome they expect: Tapcraft never guesses.

A parent's `criteria` column holds that JSON as text (`'[180]'`, `'["{{ lender.allowed }}", "Z"]'`); a
sub-rule's criteria is the JSON value itself. Single quotes (`['lender.max']`), missing quotes
(`[lender.max]`), a trailing comma, smart quotes and bare text (`5`, `LEASED`) are all refused, and so
is a numeric bound typed as `""` or `null` (`[""]`, `[null]`, `[5, ""]`). **A reference that resolves
to nothing drops the rule out of the set**, never `""` and never text: see
[a reference that resolves to nothing](#a-reference-that-resolves-to-nothing). Both ports refuse the same
criteria, with the same message.

---

## Catalog

| Operator | Catalog type | Sought value | Criteria | Passes when | Field not in the data, or holding nothing |
|---|---|---|---|---|---|
| `exists` | BOOLEAN | one value | `null` (any criteria is refused) | the field holds something (not `null`, `""`, blank text, `[]` or a list of only those) | fails, with its own message |
| `is_empty` | BOOLEAN | one value | `null` (any criteria is refused) | the field is in the data and holds nothing (`null`, `""`, blank text, `[]` or a list of only those) | not in the data: drops out, naming the field. Holding nothing: passes |
| `is_true` | BOOLEAN | one value: a [boolean](#booleans) | `null` | `true`, `"true"`, `1`, `"1"` | drops out, naming the field |
| `is_false` | BOOLEAN | one value: a [boolean](#booleans) | `null` | `false`, `"false"`, `0`, `"0"` | drops out, naming the field |
| `regex` | STRING | one value, matched as its characters: text as it is, a number or a boolean as the text `str_*` reads (`212` is `"212"`, `19.99` is `"19.99"`, `true` is `"true"`) | `["pattern"]`: one pattern in the [shared syntax](#regex-patterns), typed or read from the data (`["{{ lender.code_pattern }}"]`, held to the same syntax when the rule is evaluated) | the **whole** value matches (`^(?:pattern)$`) | drops out, naming the field |
| `str_=` | STRING | one value | `["text"]` or `["{{ source.field }}"]` | the strings are equal (case-sensitive) | drops out, naming the field |
| `str_!=` | STRING | one value | as `str_=` | the strings are not equal | drops out, naming the field |
| `num_>` `num_>=` `num_<` `num_<=` `num_=` `num_!=` | NUMERIC | one value, **or** two `depends` compared with each other: a [number](#numbers) | `[180]` or `["{{ source.field }}"]`; `null` in the two-`depends` form | the comparison holds | drops out, naming the field |
| `in_set` | STRING | one value: text, a number or a boolean, read as text (`3`, `3.0` and `"3"` match) | a list of one entry or more: text, numbers, booleans and references. A reference must hold a list with something in it, and adds its items | the value is in the set, **compared as text** ([sets](#sets)) | not in the data, or holding nothing: drops out, naming the field |
| `not_in_set` | STRING | one value | as `in_set` | the value is not in the set | as `in_set` |
| `between` | NUMERIC | one value: a [number](#numbers) | `[lower, upper]`, each a number or a reference: [order is important](#ranges) | lower ≤ value ≤ upper: inclusive, a limit itself passes | drops out, naming the field |
| `outside` | NUMERIC | one value: a [number](#numbers) | as `between` | value < lower or value > upper: strict, a limit itself is inside | drops out, naming the field |
| `date_tolerance` | DATE | **two** dates | `[min]` or `[lower, upper]` days (numbers or references): [order is important](#ranges) | min ≤ \|date2 − date1\| (≤ upper) | drops out, naming each such field |
| `days_from_today_>=` | DATE | one date | `[days]`: a number or a reference (`["{{ lender.lead_days }}"]`) | days from today (UTC midnight) ≥ criteria | drops out, naming the field |
| `days_from_today_<=` | DATE | one date | `[days]`: a number or a reference | calendar days from today (UTC) ≤ criteria | drops out, naming the field |
| `day_of_month_<=` | DATE | one date | `[day]`: a number or a reference | day of month (UTC) ≤ criteria | drops out, naming the field |

**An operator is given exactly as many data paths as it reads**, in a parent's `target` or a sub-rule's
`depends`: two for `date_tolerance`, one or two for a `num_*` sub-rule (two are compared with each other,
with no criteria), one for every other operator. Any other count is refused when the rule is read
(*Invalid target value: ["d.n","d.m"] (exists reads one data path: ["source.field"])*), so a path is
never stored that the operator would leave unchecked.

`is_true` and `is_false` judge only a value that is there: a field holding `null` or `""` drops the
rule out (`field_blank`), never read as false. A source that failed to load is never read as `null`
either: load it with `logicTapcraft.load()` and the rules that read it drop out, while every other rule
still applies.

**"Today" is the UTC calendar date** for every date operator, in both ports, so the browser and the server
agree wherever each one is. There is no timezone setting: in the Americas "today" turns to tomorrow before the day is over ([dates](#dates)).

### Ranges

**Order is important.** A range is always a list, `[lower limit, upper limit]`, each limit a number or a
reference, for `between`, `outside` and `date_tolerance`'s `[lower, upper]` days. Both limits are in the
range, and an equal pair, `[5, 5]`, is a range of one. **Caution:** `between` is inclusive and passes on
a limit; `outside`, the exact opposite, is strict and fails on it: on `[1, 5]`, `1` and `5` are between, `0.999` and `5.001` outside. Rules in
one set whose ranges overlap are the author's to reconcile. A range is **never swapped**, because [nothing in a rule is guessed or repaired](../concepts/two-engines.md#a-malformed-rule-is-refused):

| The range | Is |
|---|---|
| `[1, 5]`, `[5, 5]`, `[1, "{{ lender.max }}"]` | read |
| `[5, 1]`, `[10, 5]` days, typed | refused when the rule is read: *the lower limit comes first: [lower, upper]* |
| `{"min": 1, "max": 5}` | refused when the rule is read: a range is a list, *[lower, upper], each a number or data reference* |
| `["{{ lender.min }}", "{{ lender.max }}"]` with `lender.min` above `lender.max` | read, then the rule (or sub-rule) drops out naming the references: `reason: "range_reversed"`, `context: { fields: ["lender.min", "lender.max"] }` |
| `[1, "{{ lender.max }}"]` with `lender.max` at `0` | drops out the same, naming `lender.max` |

| `engine_error.dropped` entry | Message |
|---|---|
| `reason: "range_reversed"`, `context: { fields: ["lender.min", "lender.max"] }` | *This check cannot run because "lender.min, lender.max" puts the lower limit above the upper. Send the range as [lower, upper].* |

### Booleans

`is_true` and `is_false` read a **boolean**: `true`, `false`, `1`, `0`, `"true"`, `"false"`, `"1"` or `"0"`,
the same in both ports. Anything else drops the rule (or sub-rule) out, naming the field, never failing both:

| Value | `is_true` | `is_false` |
|---|---|---|
| `true`, `1`, `"true"`, `"1"` | passes | fails |
| `false`, `0`, `"false"`, `"0"` | fails | passes |
| `"yes"`, `"TRUE"`, `" true"`, `"1.0"`, `2`, `-1` | drops out, `field_not_a_boolean` | drops out, `field_not_a_boolean` |

| `engine_error.dropped` entry | Message |
|---|---|
| `reason: "field_not_a_boolean"`, `context: { fields: ["d.v"] }` | *This check cannot run because "d.v" is not true or false. Send true, false, 1, 0, "true" or "false".* |

A field that holds words such as `"Yes"`, `"Y"` or `"True"` is not a boolean: compare it as text, with `str_=` for one spelling (`["Yes"]`) or `in_set` for several (`["Yes", "Y", "True"]`). Text compares exactly, case and all, so list every spelling the data sends.

### Sets

`in_set` and `not_in_set` take a **set**, and a set is a list with something in it. Each `{{ }}` reference
in the criteria must hold one, alone or among other members, and adds its items; anything else means **no
set was provided**, and the rule drops out, naming the reference.

**Why a list, even of one value:** a value is in the list or it isn't, with no gray area between. A lone `"LEASED"` where a
list belongs may be a short list or the wrong field, and Tapcraft never guesses which. An empty list, or a blank
field, gives it nothing to compare, so it answers neither yes nor no: the rule drops out and says so.

| A reference holds | Reads as |
|---|---|
| `["LEASED", "FINANCED"]` | two members |
| `[null, "LEASED"]` | one member: a blank among the items is none |
| `[]`, `[null]`, `[""]`, `null`, `""`, blank text | nothing: drops out, `blank_reference`, beside other members too. *This check cannot run because "lender.allowed" is blank. Have it set, then try again.* |
| `"LEASED"`, `3`, `true` | no set: drops out, `field_not_a_set`. *This check cannot run because "lender.allowed" is not a list. Send it as a list, even of one value.* |
| an object, or a list with one in it | drops out, `field_not_a_value` |
| a number outside the [text range](#numbers-as-text) | drops out, `field_number_out_of_range` |
| not in the data | drops out, `field_missing` |

**A blank is a blank everywhere.** A field that holds nothing drops the rule, as for every other operator, and is
never the text `"null"`. Whether a field or a list is filled in is `exists`' and `is_empty`'s question:

| Set | The field | `in_set` | `not_in_set` |
|---|---|---|---|
| `["A", "B"]` | `"A"` | passes | fails |
| `["A", "B"]` | `"C"` | fails | passes |
| any | `""`, `null`, `"  "`, `[]` | drops out, `field_blank` | drops out, `field_blank` |
| any | not in the data | drops out, `field_missing` | drops out, `field_missing` |
| a reference that holds `[]` | a value | drops out, `blank_reference` | drops out, `blank_reference` |

**Take care with a list of what is allowed.** When `["{{ person.may_approve }}"]` reads `[]`, *this person may approve
nothing*, the rule drops out, and a `RESTRICT` that dropped out blocks nothing. Where an empty list must stop the work, put
an `exists` `RESTRICT` on the list itself, `person.may_approve`, ahead of the check: it fails on `[]`.

### Numbers

`num_*`, `between` and `outside` read a number by **one grammar, the same in both ports**: a JSON number, or text
that, trimmed of space, tab, CR, LF, NUL and vertical tab (never a Unicode space), is an optional sign,
digits with an optional fraction (or a fraction alone) and an optional exponent, and is finite. A list
of exactly one value reads as that value, in a field and in a reference alike.

| Value | Read |
|---|---|
| `12`, `-0.5`, `"12"`, `" 12 "`, `"\t12\n"`, `"+5"`, `".5"`, `"5."`, `"1e3"`, `"1E-7"` | that number |
| `[12]`, `["12"]` | 12 |
| `true`, `false`, `"abc"`, `"5 days"`, `"1,000"`, `"1_000"`, `"1 2"` | not a number |
| `"0x1A"`, `"0b101"`, `"0o17"`, `"Infinity"`, `"NaN"`, `"1e999"` | not a number: no hex, binary, octal or infinity |
| `"12"` beside a no-break space, a byte-order mark, a line separator or a form feed | not a number |
| `[true]` | not a number |
| `[1, 2]` | several values: drops out, `field_several_values` |

A field holding anything that is not a number drops its rule (or sub-rule) out, naming the field. Both
`depends` of a two-`depends` comparison are read so:

| `engine_error.dropped` entry | Message |
|---|---|
| `reason: "field_not_a_number"`, `context: { fields: ["d.amount"] }` | *This check cannot run because "d.amount" is not a number. Write it as 1200 or -19.99.* |

A `{{ }}` bound is read by the same grammar ([bounds](#bounds-resolvebound)), the same in both ports.

### Numbers as text

`str_=`, `str_!=`, `in_set`, `not_in_set` and `regex` compare text, so a number they meet (a field that holds
one, a `{{ }}` reference that resolves to one, a number in a set) is written as text first, as
JavaScript writes it: `19.99`, `100.0` as `100`, `0.1 + 0.2` as `0.30000000000000004`. **Only a
number both ports write the same, with no exponent, is written:** `0`, or `0.000001` to
`9007199254740991` (2^53 − 1, the largest whole number JavaScript holds exactly), either side of 0.

| Number | As text |
|---|---|
| `0`, `-0`, `0.000001`, `0.000015`, `19.99`, `9007199254740991` | `0`, `0`, `0.000001`, `0.000015`, `19.99`, `9007199254740991` |
| `0.0000001`, `9007199254740992`, `1e21` | not written: the rule drops out |

A field, or a reference, that holds a number outside the range (or a list with one in it) drops its
rule (or sub-rule) out, naming it. A long identifier, such as an account number, is sent as text:

| `engine_error.dropped` entry | Message |
|---|---|
| `reason: "field_number_out_of_range"`, `context: { fields: ["d.account"] }` | *This check cannot run because "d.account" is a number too large or too small to compare as text. Send it as text.* |

**Text is never tidied up.** A form's `"2.50"` is the text `2.50`, which is not `2.5`, so it is not in the set `[2.5]` and
fails `str_=` against it. To compare amounts, use a numeric operator: `num_=` reads both as the same number.

Send any code that can start with a zero as text too, such as a zip code: cast to a number, `02134` is `2134` and
matches nothing, with no error to say so.

A number outside the range in a set's criteria is refused when the rule is read: *a number in a set is
0, or 0.000001 to 9007199254740991 either side of 0; write a larger or smaller one as text,
"9007199254740993"*. `num_*`, `between` and `outside` compare numbers, not text, and are not limited so.

### Regex patterns

A pattern is matched against the whole value, so `ABC|DEF` matches `ABC` and not `ABC-junk`.

> ⚠ **Limitation: only the regex syntax both engines share.** The PHP port matches with PCRE and the
> browser with JavaScript's engine, and the two read many patterns differently. So a pattern is held
> to the syntax they read alike, and a rule whose pattern uses anything else is **refused when it is
> read**, in both ports and in the Rule Editor, with a message naming what is outside.

**A pattern read from the data** (`["{{ lender.code_pattern }}"]`) is read as a text reference is (blank,
several values or an object drop the rule) and held to the same syntax, and the same guard, **when the
rule is evaluated**: one outside drops the rule (or sub-rule) out, naming the reference,
`reason: "field_not_a_pattern"`, *This check cannot run because "lender.code_pattern" is not a pattern in
the regex syntax both engines share.* The guard is the protection against a pattern that would take too
long to match: the browser's engine has no time limit, so a pattern a data source supplies is held to it
on every evaluation. A number is matched as its text.

| Shared (accepted) | Refused, for example |
|---|---|
| Any character as itself, `~` and `/` included | A lone `]`, `{` or `}`: write `\]`, `\{`, `\}` |
| `.`: any character but a line end (`\n`, `\r`, U+2028, U+2029) | |
| `\d` `\w` `\b` and `\D` `\W` `\B`: **ASCII** digits and letters only (`é` is not `\w`) | Any other escape: `\A`, `\z`, `\Z`, `\x41`, `\u00e9`, `\p{L}`, `\1`, `\~`, `\-` outside a class |
| `\s` `\S`: whitespace, a no-break space and the line separators included | |
| `\n` `\r` `\t`, and `\` before `^ $ \ . * + ? ( ) [ ] { } \| /` | |
| Classes `[A-Z]`, `[^0-9]`, `[\w.-]`, `[:;]`; `\d \w \s` and escaped symbols inside | `[]`, `[[:alpha:]]`, `[z-a]`, `[\d-z]`; `\D \W \S \b` inside a class |
| Groups `( )`, `(?: )`, lookaheads `(?= )`, `(?! )` | `(?<name> )`, lookbehinds `(?<= )` `(?<! )`, flags `(?i)` |
| `*` `+` `?` `{3}` `{2,}` `{2,5}`, each optionally lazy (`+?`); a count at most 65535 | `a++`, `{,3}`, `{5,2}`, `{65536}` (PCRE's limit), a count on `^`, `$`, `\b` or a lookahead |
| A repeated group with nothing variable inside: `(ab)+`, `(\d{3}-)+`; a variable group that does not repeat: `(\d+-)?` | A repeated group with a variable quantifier inside: `(a+)+`, `(a*)*`, `(\d+-)*`, `(.*a){20}` |
| Alternatives in a group that does not repeat: `(a\|b)`, `(cat\|dog)?`; one of several characters repeated as a class: `[ab]+` | A repeated group with alternatives inside, at any depth: `(a\|aa)+`, `(a\|b)*`, `(?:\w\|\d)+`, `(a\|b){2}`, `((a\|b)c)+` |
| Unbounded repeats kept apart: `\s*\d+`, `[a-z]*[0-9]*`, `.*\n*`, `\d{2,}\D+`; or by something between them with no character both can match: `\d+-\d+`, `[^@]*@.*`, `[^@]+@[^@]+\.[a-z]+`, `(ab)*c(ab)*` | Two unbounded repeats that can match the same text, nothing between them keeping them apart: `.*.*`, `\d*\d+`, `[a-z]+\w*`, `\S+.*`, `a*?a*`, `.*@.*`, `.*-.*x`, `a+[ab]a+`, `\d+[\d-]\d+`, `.*a?.*`; across groups: `(.*)(.*)`, `\d*(?:x\|\d+)`, `(.*)?.*`, `(ab)*(ab)*`, `.*(ab)*` |
| `^` `$` `\|` | Flags: matching is always case-sensitive |
| A pattern of at most 500 characters | A longer one |

A **repeated group with a variable quantifier inside** is refused because it can take a matcher
exponentially long, hanging a browser tab. A quantifier *repeats* when it is `*`, `+`, `{n,}` or a count
above 1 (`{2}`, `{1,5}`); `?`, `{0,1}` and `{1}` do not. It is *variable* when it is `*`, `+`, `?`,
`{n,}` or `{n,m}` with m above n; a fixed `{3}` is not. The check is on the group and everything
inside it, at any depth. So is a **repeated group with alternatives inside** (`|`, at any depth):
alternatives can overlap (`(a|aa)+`), and a failing match then tries every way of splitting the text
between them. For one of several characters, repeat a class instead: `[ab]+`, not `(a|b)+`.

**Two unbounded repeats that can match the same text, with nothing between them keeping them apart,**
are refused for the same reason: each takes a share of the text, and a match that fails tries every
share. `.*@.*\.[a-z]` on a long line of `@.` gives up in PHP and never finishes in a browser. A repeat is
a single character (a literal, an escape, `.`, a class) or a group, as every character the group can
match, repeated without bound (`*`, `+`, `{n,}`, lazy or not). Two that can match no character in
common, such as `\s*\d+`, are fine. So are two kept apart by something between them that holds no character
they both can match: in `[^@]*@.*` the first stops at the `@`, and in `[^@]+\.[a-z]+` the second stops at the
`.`. One character all three can match is enough to refuse it: in `a+[ab]a+` the middle can be an `a`, so on a long run
of `a` it could stand anywhere. Something that can be left out keeps nothing apart: `.*a?.*` is `.*.*`. The check sees through
groups: a group's first element follows what comes before the group, in each alternative, and what
follows the group follows the element each alternative ends with, so `(.*)(.*)` is `.*.*`. A lookahead
consumes no text, so `.*(?=x).*` is refused too.

The rule is deliberately strict: it refuses some patterns that would run fast, so that both engines reach
the same verdict on every pattern it lets through. To stop at a character, leave it out of the repeat
before it: `[^@]*@.*`, not `.*@.*`. Keep one unbounded repeat where one will do.

**A value is matched up to 10000 characters.** A longer one drops its rule (or sub-rule) out as
`evaluation_failed`, in both ports: `the value is 10001 characters, too long to match (at most 10000)`.
The match never runs, so it can never run long.

A match the engine **cannot finish** drops its rule (or sub-rule) out of the set as
`evaluation_failed`, naming the engine's own error: `the pattern could not be matched (Backtrack limit
exhausted)` when PCRE reaches its backtrack limit (`pcre.backtrack_limit`), and `(Internal error)` when the
pattern is too large for PCRE. PCRE writes a counted group out once for each count, so a large count of a group
(`(\d-){2000}`) can be too large; a count of 1000 of so short a group is not. It never fails the rule as
if the value had not matched. JavaScript has neither limit, so in the browser the same rule reaches a
verdict, slowly on some texts: a known difference between the ports, `regex-limits`.

Characters are counted, not bytes: `.{4}` matches `José` and four emoji alike.

### Dates

A date operator reads a date or a date-time with **no zone**, years 1000 to 9999. Tapcraft never
converts a time: it computes every date as UTC, so no zone or daylight-saving rule applies. What time a
value stands for is the data source's to decide. A source holding timestamps converts them to the
business's time and writes them in one of these forms; "today" is the UTC date of the host's `now`.

| Value | Read |
|---|---|
| `2026-11-15` | midnight that day |
| `2026-11-15 20:00:00`, `2026-11-15T20:00:00` | that moment |
| `2026-02-30`, `2026-11-15 24:00:00` | not a date: nothing rolls over |
| `2026-11-15T20:00:00Z`, `…-06:00`, `…20:00:00.000`, `2026-11-15 20:00` | not a date: no zone, no fractions, seconds required |
| `11/15/2026`, `2026-11`, `0026-12-01`, ` 2026-11-15` (padded), a number | not a date |

A field holding anything that is not a date drops its rule (or sub-rule) out, naming the field:

| `engine_error.dropped` entry | Message |
|---|---|
| `reason: "field_not_a_date"`, `context: { fields: ["d.date"] }` | *This check cannot run because "d.date" is not a date. Write it as 2026-11-15 or 2026-11-15 20:00:00.* |

`days_from_today_>=` and `days_from_today_<=` count calendar days: the date's day less today's, so
`2026-11-12 23:59:59` is 4 days from `2026-11-08`. `date_tolerance` counts the time between the two, in
days (10.5 for 10 days and 12 hours). `day_of_month_<=` reads the date's day. JavaScript's
`toISOString()` writes `2026-11-15T20:00:00.000Z`, which is not a date here: a JS source formats its
dates.

---

## Bounds: `resolveBound()`

A bound can be a literal (`30`, including `0`) or a data reference, usually a setting the host loads,
such as `"{{ settings.notice_days }}"`. A blank setting must never become a bound of `0` (JavaScript's
`Number('')` is `0`), or:

- `[30, ""]` becomes `[30, 0]`, which no date satisfies.
- A blank maximum makes every amount "exceed" it.

`between`, `outside`, `date_tolerance`, the `num_*` operators and the day operators (`days_from_today_>=`, `days_from_today_<=`,
`day_of_month_<=`) therefore resolve every bound through one resolver, the same in both engines
(`resolveBound()` in PHP, `paths.bound()` in JavaScript):

| Bound | Result |
|---|---|
| A literal (including `0`) | Used as written |
| A reference that resolves to a [number](#numbers) (`10`, `"10"`, `[10]`) | That number |
| A reference that resolves to nothing | Throws `LogicTapcraftUnreadableBound`: [the rule drops out](#a-reference-that-resolves-to-nothing), `blank_reference` |
| A reference that resolves to an object, or a list with one in it | The rule drops out naming the reference, `field_not_a_value`, `context: { fields: ["settings.notice_days"] }` |
| A reference that resolves to several values (`[1, 2]`, `[9, null]`) | The rule drops out naming the reference, `field_several_values`, `context: { fields: ["settings.notice_days"] }` |
| A reference that resolves to anything else that is not a number (`true`, `"0x10"`) | The rule drops out naming the reference, `field_not_a_number`, `context: { fields: ["settings.notice_days"] }` |

A literal bound of `0` or a negative number is a bound like any other: `num_= [0]` passes on `0`, and
`num_<= [0]` passes on `-1`.

### A reference that resolves to nothing

A `{{ }}` reference in the criteria (a bound, a text, a set's list) that resolves to
`null`, `""`, blank text, a list holding only those (`[]`, `[null]`, `[""]`, at any depth), or a field
not in the data (a set's drops as `field_missing`) throws `LogicTapcraftUnreadableBound` (`UnreadableBoundException` in PHP). A list with one
value in it (`["", "A"]`) is read. The rule **cannot be evaluated, and drops out of the set**:

| | |
|---|---|
| The rule | Is not in `evaluations`: it neither passes nor fails, so a `RESTRICT` does not block, a `WARN` does not warn, and it triggers no reactions |
| `engine_error` | An entry in `dropped`: the rule, `reason: "blank_reference"`, `context: { path: "settings.notice_days" }`, and the message *This check cannot run because "settings.notice_days" is blank. Have it set, then try again.* |
| A sub-rule's reference | Drops only that sub-rule (named by its own sequence, `5.1`); its parent and siblings still apply |
| An amount of `0` | Changes nothing: the rule drops out whatever it would have compared |
| A text reference | Is never read as `""`: `str_= ["{{ s.code }}"]` with `s.code` holding `[]` drops out rather than passing against `""` |
| A set's reference | Drops the rule on `[]` as on any blank, even beside a typed member: see [sets](#sets) |
| The rest of the set | Still restricts, warns and reacts |

A `{{ }}` reference in any operator's criteria that resolves to an **object**, or a list with one in it,
drops its rule (or sub-rule) out the same way, naming the reference: `reason: "field_not_a_value"`,
`context: { fields: ["lender.codes"] }`, *This check cannot run because "lender.codes" holds an object,
not a value. Point the rule at a field inside it.* It is never read as `[object Object]`.

This is the fail-open side of [results and failure semantics](results-and-failure-semantics.md): the
caller proceeds and reports `engine_error`, because the fix is in configuration, not on the record.

The two-field `num_*` form takes no criteria, so none of this is about it: its two fields are
[sought values](#a-field-not-in-the-data-or-holding-nothing).
