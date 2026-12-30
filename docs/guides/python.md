<!-- audience: adopter · depth: guide -->
<!-- summary: Your model as a data source, asking Tapcraft from Python, and a start on an engine of your own -->
# Logic Tapcraft and Python

_Last updated: 2026-12-29 22:24:29 CST_

**Your model knows how likely. A rule says what to do about it.** How sure is sure enough, how old a score may be, who is told: those
change more often than a model does, and the people who own them are seldom the people who trained it. Kept as rules, they change
without touching your model, or your code.

Logic Tapcraft has no Python engine, and we don't plan one: we don't work in Python every day, and you should have one from somebody who does.
You may not need one. There are three ways in, the least work first:

| You want | Do this | You write |
|---|---|---|
| Rules to read what your Python works out | [Be a data source](#1-be-a-data-source) | One JSON file for each record |
| Your Python to ask before it goes on | [Ask over HTTP](#2-ask-over-http) | One function |
| The deciding done inside your Python | [Build an engine](#3-build-an-engine) | An engine, to [our contract](../reference/engine-contract.md) |

Everything here is the standard library alone, for Python 3.10 or later. The examples are starting points, yours to change.

---

## 1. Be a data source

A rule reads [JSON it is given](../reference/data-sources.md), and never asks what made it. So a model's answer is a data source like any other. Say yours looks at a photo of a
roof and says whether solar panels will fit. Save each answer as a file:

```python
import json
import os
from datetime import datetime, timezone
from pathlib import Path


def keep_score(folder: str, home: str, usable, confidence, model: str) -> None:
    """One home's score, as one JSON file Tapcraft can read."""
    record = {
        "usable": bool(usable),              # a NumPy bool or float is not JSON: make it Python's own
        "confidence": float(confidence),
        "model": model,
        "scored_at": datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S"),   # no zone, no fractions
    }
    text = json.dumps(record, allow_nan=False)      # Python would write NaN, which is not JSON: fail here instead
    path = Path(folder) / f"roof-{home}.json"
    draft = path.with_suffix(".tmp")
    draft.write_text(text, encoding="utf-8")
    os.replace(draft, path)                         # whole or not at all: no one reads half a score


if __name__ == "__main__":
    keep_score("scores", "okafor", usable=True, confidence=0.64, model="roof-2.3")
```

On the PHP side, one line makes every file in that folder readable, with no code of your own:

```php
$dataSources->register(new FileDataSource('roof_score', '/srv/scores', 'roof-{foreign_key}.json'));
```

Now anyone who writes rules can use it, in the Rule Editor:

| In words | Target | Operator | Criteria | on_fail |
|---|---|---|---|---|
| The model is sure enough | `["roof_score.confidence"]` | `num_>=` | `[0.8]` | `RESTRICT`: *The model isn't sure about this roof. Have someone look.* |
| The score is recent | `["roof_score.scored_at"]` | `days_from_today_>=` | `[-30]` | `WARN`: *This roof was scored over 30 days ago.* |

Changing `0.8` to `0.85` is now a rule's change, tried first in [the Practice Lane](practice-lane.md).

- **Send what you know, not what to do.** Give the confidence, never `"approved": true`: once the decision is in the data, no rule can change it.
- **Send the model's name with its answer,** so a rule can treat a new model with more care than an old one.
- **No score, no check.** A home with no file drops the rules that read it, and a rule that dropped out blocks nothing. Where no score must
  mean no, [close the step yourself](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why).
- **Scoring on request instead?** Put your model behind an address, and write [a source that calls it](../reference/data-sources.md#a-source-on-someone-elses-service).

## 2. Ask over HTTP

With [the backend](../reference/php-config.md#switch-it-on) on, anything that can send JSON can put a question to your rules. Here, may this
newly trained model be released?

```python
import json
from urllib.request import Request, urlopen

TAPCRAFT = "http://127.0.0.1:8080/tapcraft"        # where your PHP host answers


def ask(type_: str, area: str, data: dict, load: dict | None = None) -> dict:
    """One question, one conclusion. `data` is what you hold; `load` names sources the host fetches."""
    body = {"type": type_, "area": area, "data_sources": data, "load": load or {}}
    request = Request(f"{TAPCRAFT}/evaluate", json.dumps(body, allow_nan=False).encode(),
                      {"Content-Type": "application/json"})
    with urlopen(request, timeout=5) as response:
        return json.load(response)["data"]


def may_go_on(result: dict) -> bool:
    """For a step where unchecked must mean no: every rule was checked, there was one, and none said stop."""
    return result["success"] and "engine_error" not in result and result["evaluations"] != []


if __name__ == "__main__":
    result = ask("MODEL", "RELEASE",
                 {"candidate": {"recall": 0.91, "tested_rows": 1800}},
                 load={"roof_score": {"foreign_key": "okafor"}})
    print("go on" if may_go_on(result) else "stop", "|", result["conclusion_notice"])
    for entry in result.get("engine_error", {}).get("dropped", []):
        print("  not checked:", entry["message"])
```

You get [the whole result](../reference/results-and-failure-semantics.md#result-shape), the same one PHP and JavaScript get. `load` reaches every data source your host has registered: the
ready-made ones, [Tapcraft Sources](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources), and those you wrote.

- **Your host decides who may ask.** Tapcraft has no login, so the backend must be able to tell who your script is
  ([access](../reference/php-config.md#access)): a token of yours, say, sent as a header here and checked there.
- **Decide what no answer means.** `ask()` raises when the host can't be reached. Go on or stop, but choose it.

## 3. Build an engine

For when a request for each decision is too many, or your Python can't reach the host. You write only the deciding: the Rule Manager, Rule Hits
and the Practice Lane stay as they are, in PHP, and your engine reads the rules they keep.

**[The engine contract](../reference/engine-contract.md) says what to build:** the job, the order of the checks, and when it is done. What follows is a start on it, saved as `engine.py`. It
is small, and it is honest: whatever it can't do yet drops out of the evaluation and says so, as in ours.

**What it reaches for.** The rules, and any data source by name. This one asks a PHP host for both, and can report each run to
[Rule Hits](../reference/engine-contract.md#its-runs-in-rule-hits), if you want its work counted beside ours:

```python
import json
import logging
import math
import re
import time
from typing import Any, Protocol
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen


class Dropped(Exception):
    """A rule that can't be judged. It leaves the set alone, and says why."""

    def __init__(self, reason: str, message: str, context: dict | None = None):
        super().__init__(message)
        self.reason, self.context = reason, context or {}


class Unavailable(Exception):
    """A data source that can't be had, and Tapcraft's reason for it."""

    def __init__(self, reason: str, detail: str | None = None):
        super().__init__(reason)
        self.reason, self.detail = reason, detail


class Shelf(Protocol):
    """All an engine asks of the world outside it. Yours may read files, a database or a PHP host."""

    def tap_rules(self, type_: str, area: str) -> list[dict]: ...
    def load(self, source: str, criteria: dict) -> Any: ...      # raises Unavailable


class TapcraftHost:
    """The Shelf over a PHP host: its Rule Manager's rules, and every data source it registers."""

    def __init__(self, url: str):
        self.url = url

    def _post(self, path: str, body: dict) -> dict:
        request = Request(self.url + path, json.dumps(body, allow_nan=False).encode(), {"Content-Type": "application/json"})
        try:
            with urlopen(request, timeout=5) as response:
                return json.load(response)
        except HTTPError as refusal:            # a refusal carries its reason in the same envelope
            return json.load(refusal)

    def tap_rules(self, type_: str, area: str) -> list[dict]:
        answer = self._post("/tap-rules", {"type": type_, "area": area})
        if not answer["success"]:
            raise RuntimeError(answer["error"])
        return answer["data"]

    def load(self, source: str, criteria: dict) -> Any:
        try:
            answer = self._post(f"/data-source/{source}", criteria)
        except (URLError, TimeoutError, ValueError):
            raise Unavailable("fetch_failed") from None
        if not answer["success"]:
            raise Unavailable(answer["error_code"] or "no_record", answer.get("detail"))
        return answer["data"]

    def record(self, type_: str, area: str, result: dict, elapsed_us: int, rule_elapsed_us: dict[int, int]) -> None:
        """Optional: this run, counted in Rule Hits. It never changes a verdict, so it never raises."""
        try:
            answer = self._post("/hits", {"port": "python", "type": type_, "area": area, "result": result,
                                          "elapsed_us": elapsed_us, "rule_elapsed_us": rule_elapsed_us})
            why = answer["error"]
        except (OSError, ValueError) as failed:
            why = failed
        if why:
            logging.warning("Rule hits could not be recorded; the verdict stands. %s", why)
```

**How it reads a value.** Python's own readers are more generous than the contract, and that is where two engines part:

```python
NUMBER = re.compile(r"[+-]?([0-9]+\.?[0-9]*|\.[0-9]+)([eE][+-]?[0-9]+)?")      # [0-9], never \d: other alphabets have digits


def number(value: Any) -> float | None:
    """The one number grammar, or None. Not float(): it takes "1_000", "infinity" and True."""
    if isinstance(value, list) and len(value) == 1:
        return number(value[0])
    if isinstance(value, str):
        value = value.strip(" \t\r\n\0\x0b")
        if not NUMBER.fullmatch(value):                 # fullmatch: a $ would let a last line break through
            return None
    elif isinstance(value, bool) or not isinstance(value, (int, float)):
        return None                                     # bool first: in Python, True is an int
    try:
        read = float(value)
    except OverflowError:                               # a whole number no double can hold
        return None
    return read if math.isfinite(read) else None


def reference(entry: Any) -> str | None:
    found = re.fullmatch(r"\{\{[ \t\n\x0b\f\r]*([^{}]*?)[ \t\n\x0b\f\r]*\}\}", entry) if isinstance(entry, str) else None
    return found and found[1]


def is_blank(value: Any) -> bool:
    if isinstance(value, list):
        return all(is_blank(item) for item in value)
    return value is None or (isinstance(value, str) and value.strip(" \t\r\n\0\x0b") == "")
```

**How it judges a rule.**

```python
MISSING = object()


def read(data: Any, path: str) -> Any:
    for part in path.split("."):
        if isinstance(data, dict) and part in data:
            data = data[part]
        elif isinstance(data, list) and re.fullmatch(r"0|[1-9][0-9]*", part) and int(part) < len(data):
            data = data[int(part)]
        else:
            return MISSING
    return data


def limit(entry: Any, data: dict) -> float:
    """A number typed in the rule, or read by a {{ reference }}. TODO: refuse an object, and several values."""
    path = reference(entry)
    if path is None:
        return number(entry)
    value = read(data, path)
    if value is MISSING or is_blank(value):
        raise Dropped("blank_reference", f'This check cannot run because "{path}" is blank. Have it set, then try again.', {"path": path})
    if (found := number(value)) is None:
        raise Dropped("field_not_a_number", f'This check cannot run because "{path}" is not a number. Write it as 1200 or -19.99.', {"fields": [path]})
    return found


OPERATORS = {                       # 2 of the 21. One not here drops its rule and says so: never a guess
    "num_<=": lambda value, criteria, data: number(value) <= limit(criteria[0], data),
    "num_>=": lambda value, criteria, data: number(value) >= limit(criteria[0], data),
}


def judge(rule: dict, data: dict, unavailable: dict[str, Unavailable]) -> bool:
    """One rule. The order of these questions is part of the contract."""
    if rule["operator_name"] not in OPERATORS:
        raise Dropped("unsupported_operator", f'Unsupported operator: {rule["operator_name"]}', {"operator": rule["operator_name"]})
    if rule.get("sub_rule") or rule.get("reaction") or "WARN" in (rule["on_fail"], rule["on_pass"]):
        raise Dropped("evaluation_failed", "this engine does not carry out sub-rules, reactions or warnings yet")

    path, criteria = rule["target"][0], rule["criteria"]
    for name in dict.fromkeys(p.split(".")[0] for p in [path, *filter(None, map(reference, criteria))]):
        if name in unavailable:                                             # TODO: the message and context in full
            raise Dropped("source_unavailable", f'data source "{name}" is unavailable ({unavailable[name].reason})', {"source": name})

    value = read(data, path)
    if value is MISSING:
        raise Dropped("field_missing", f'This check cannot run because "{path}" is not in the data.', {"fields": [path]})
    if is_blank(value):
        raise Dropped("field_blank", f'This check cannot run because "{path}" is blank. Have it set, then try again.', {"fields": [path]})
    # TODO: an object (field_not_a_value), then several values (field_several_values)
    if number(value) is None:
        raise Dropped("field_not_a_number", f'This check cannot run because "{path}" is not a number. Write it as 1200 or -19.99.', {"fields": [path]})
    return OPERATORS[rule["operator_name"]](value, criteria, data)
```

**How it reaches a conclusion.**

```python
def decoded(row: dict) -> dict:
    """A stored row keeps these columns as JSON text. TODO: refuse a malformed column (row_refused)."""
    return row | {key: json.loads(row[key]) for key in ("target", "criteria", "sub_rule", "reaction") if isinstance(row.get(key), str)}


def evaluate(rows: list[dict], data: dict, unavailable: dict[str, Unavailable] | None = None, times: dict[int, int] | None = None) -> dict:
    """Every rule, every time, then one conclusion. TODO: a row whose active or sequence can't be read; the log.

    Hand it an empty `times` to have each rule's microseconds put there, for Rule Hits: never in the result.
    """
    evaluations, dropped = [], []
    for row in sorted((r for r in rows if r["active"] not in (0, "0")), key=lambda r: int(r["sequence"])):
        began = time.perf_counter_ns()
        try:
            rule = decoded(row)
            passed = judge(rule, data, unavailable or {})
        except Exception as why:
            ours = isinstance(why, Dropped)
            dropped.append({"rule": {"id": int(row.get("id", 0)), "sequence": int(row["sequence"])},
                            "reason": why.reason if ours else "evaluation_failed",
                            "message": str(why) if ours else "the rule could not be evaluated",
                            "context": why.context if ours else {}})
            continue
        finally:
            if times is not None:
                times[int(row["sequence"])] = (time.perf_counter_ns() - began) // 1000
        evaluations.append({"id": int(rule.get("id", 0)), "type": rule["type"], "area": rule["area"], "sequence": int(rule["sequence"]),
                            "passed": passed, "on_fail": rule["on_fail"], "on_pass": rule["on_pass"], "target": rule["target"],
                            "operator": rule["operator_name"], "criteria": rule["criteria"], "pass": rule["pass"], "fail": rule["fail"],
                            "warn": rule.get("warn") or None, "sub_rule": [], "reaction": None})
    stopped = next((e for e in evaluations if not e["passed"] and e["on_fail"] == "RESTRICT"), None)
    result = {
        "success": stopped is None,
        "conclusion_by": stopped["sequence"] if stopped else None,
        "conclusion_notice": stopped["fail"] if stopped else ("These Tap Rules Passed." if evaluations else None),
        "evaluations": evaluations,
        "warnings": [],
        "failed_without_blocking": {"warned": 0, "logged": sum(not e["passed"] and e["on_fail"] == "LOG" for e in evaluations)},
        "reactions": [],
    }
    if dropped:
        rules = "1 rule" if len(dropped) == 1 else f"{len(dropped)} rules"
        result["engine_error"] = {"message": f"{rules} dropped out of the evaluation", "dropped": dropped}
    return result
```

**And a decision, from start to finish:**

```python
import time

from engine import TapcraftHost, Unavailable, evaluate

host = TapcraftHost("http://127.0.0.1:8080/tapcraft")
began = time.perf_counter_ns()
data, unavailable, times = {"candidate": {"recall": 0.91, "tested_rows": 1800}}, {}, {}
for source, criteria in {"roof_score": {"foreign_key": "okafor"}}.items():
    try:
        data[source] = host.load(source, criteria)
    except Unavailable as why:
        unavailable[source] = why
result = evaluate(host.tap_rules("MODEL", "RELEASE"), data, unavailable, times)
print(result["success"], "|", result["conclusion_notice"])

# Optional: this run beside PHP's and JavaScript's in Rule Hits
host.record("MODEL", "RELEASE", result, (time.perf_counter_ns() - began) // 1000, times)
```

### Where Python will surprise you

| Python | Here |
|---|---|
| `True == 1`, and a `bool` is an `int` | True is never a number. Ask for `bool` first |
| `float("1_000")`, `float("infinity")` and `float("٣")` all work | None is a number |
| `\d`, `\w` and `str.strip()` know every alphabet and every space | ASCII only |
| `$` matches before a last line break | `fullmatch()` |
| `str(100.0)` is `"100.0"`, `str(0.00001)` is `"1e-05"` | As text they are `100` and `0.00001` |
| A whole number can be any size | Compare as a `float`; one too large for it is no number |
| `json` reads and writes `NaN` | It is not JSON. Write with `allow_nan=False`; read with `parse_constant` set to refuse it |
| `datetime.fromisoformat()` takes zones and fractions | [Two forms](../reference/operators.md#dates), and no zone |
| `re` can go back and try again, for minutes | [A smaller syntax](../reference/operators.md#regex-patterns), and a matcher that never goes back |

### Check yours against ours

This is how our own two engines were made to agree. Keep [a folder of rules and cases](testing-rules.md#cases-your-scenarios-run-end-to-end), record what the PHP engine answers with
`vendor/bin/logictapcraft-cases --record rules/`, then run yours over the same folder:

```python
import json
from pathlib import Path

from engine import evaluate

RULES = Path("rules")
rows = [json.loads(file.read_text("utf-8")) | {"active": 1} for file in RULES.glob("*/rule_definition.json")]
wrong = 0
for file in RULES.glob("cases/*/*.json"):
    type_, area = file.parent.name, file.stem
    tap = [row for row in rows if (row["type"], row["area"]) == (type_, area)]
    recorded = {case["name"]: case["result"] for case in json.loads((RULES / "results" / type_ / file.name).read_text("utf-8"))["cases"]}
    for case in json.loads(file.read_text("utf-8"))["cases"]:
        mine = json.dumps(evaluate(tap, case["data_sources"]))      # as text: in Python, True == 1
        if mine != json.dumps(recorded[case["name"]]):
            wrong += 1
            print(f"differs: {case['name']}\n  ours  {json.dumps(recorded[case['name']])}\n  yours {mine}")
print("the same" if wrong == 0 else f"{wrong} differ")
raise SystemExit(wrong > 0)
```

Write the awkward cases first: blanks, `true` where a number belongs, a list of one, a source that is missing. They are where engines differ.

## Tell us

If you put a model behind a rule, or start on an engine, we would like to see it: [Discussions](https://github.com/HogansDesign/logictapcraft/discussions).
