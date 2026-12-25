<!-- audience: prospect · depth: guide -->
<!-- summary: What a decision costs, measured: both engines on sets of 1 to 999 rules, each store, and your own runtime -->
# What It Costs

_Last updated: 2026-12-24 13:03:49 CST_

What Logic Tapcraft costs to run, measured on one laptop with the package's own benchmark. These are our numbers on our
machine: yours will differ, and the package lets you measure them on yours, on demand and in your own runtime, every
day (below).

## In short

- **A typical evaluation decides in well under a millisecond.** A set of 10 rules takes about 0.2 ms in PHP and 0.13 ms in
  JavaScript; a single rule about 0.02 ms in either.
- **Size costs in a straight line.** About 20 µs a rule in PHP and 12 µs in JavaScript, from 10 rules to 999, the most a set holds.
- **Reading the rules costs about as much as deciding them.** One MySQL read of a set takes 0.1 to 0.3 ms; your own
  data sources usually cost more than both.

## What the time buys

Tapcraft is not the fastest way to evaluate a condition, and does not try to be. An expression evaluated by a
compiled or native engine can take a microsecond. Each Tapcraft decision does more than that, every time:

| Every decision… | So that… |
|---|---|
| Reads each rule row again and checks it against the rule contract, refusing a malformed one | A broken rule is named and left out, never misread |
| Checks each field a rule reads before any operator runs: there, holding a value, of the kind the operator judges | No verdict is ever reached on missing or wrong data |
| Returns every rule's outcome, its message and the rule that decided, and names any rule that could not run | The answer explains itself, in the result and the logs |
| Reaches the same verdict in PHP and JavaScript, held to one shared set of cases | The browser and the server never disagree |

## Deciding

The rules and the data already in hand, no I/O: the engine built over the Tap Rules and their data, then the
evaluation, as one request makes it. The sets are copies of one rule with a sub-rule (a gate and a limit), every copy
run in full. The test cases are the engine's own regression cases, 979 on the day measured, from one operator to sets of dozens of rules.

| What is decided | PHP median | PHP p95 | JavaScript median | JavaScript p95 |
|---|--:|--:|--:|--:|
| A set of 1 rule | 23.5 µs | 24.9 µs | 21.2 µs | 46.1 µs |
| A set of 10 rules | 203 µs | 207 µs | 130 µs | 246 µs |
| A set of 100 rules | 2.01 ms | 2.03 ms | 1.19 ms | 1.30 ms |
| A set of 999 rules | 20.5 ms | 21.7 ms | 11.7 ms | 15.5 ms |
| The engine's test cases, each by its median | 110 µs | 827 µs | 74.1 µs | 417 µs |

### With rule hits on

The same sets, with [rule hits](#measure-it-yourself) switched on: every parent rule timed and the run built for
recording, handed to a recorder that keeps nothing (PHP) or a transport that answers at once (JavaScript). What it
adds is the clock and the run, never the write: in your system the record is a database write on the server (PHP),
or a request the browser sends without waiting for it (JavaScript).

| What is decided, hits on | PHP median | Added | JavaScript median | Added |
|---|--:|--:|--:|--:|
| A set of 1 rule | 26.2 µs | +2.7 µs (11%) | 30.1 µs | +8.9 µs (42%) |
| A set of 10 rules | 222 µs | +19 µs (9%) | 146 µs | +16 µs (12%) |
| A set of 100 rules | 2.12 ms | +0.12 ms (6%) | 1.42 ms | +0.23 ms (19%) |
| A set of 999 rules | 21.7 ms | +1.2 ms (6%) | 14.8 ms | +3.1 ms (26%) |

In PHP the clock costs about a tenth of a small set's time, and less of a large one's. In JavaScript it costs more, because the run is also written as JSON for the
request that carries it: about 3 µs a rule.

## Reading the rules

A tap's rules read as an evaluation reads them, from the stores the package ships starter code for.

| Read | Median | p95 |
|---|--:|--:|
| MySQL: a set of 1 rule | 104 µs | 131 µs |
| MySQL: a set of 39 rules | 319 µs | 343 µs |
| Redis rule cache: a set of 39 rules | 356 µs | 377 µs |
| File store: a set of 10 from a 10 MB file, the store kept between reads | 6.6 ms | 7.3 ms |
| File store: the same, a new store each read | 69.6 ms | 69.8 ms |

On a database on the same machine, the cache is not faster: what it saves is a query on your database for every
evaluation. The file store suits a small rule file; a 10 MB file of 500 rules and 50 revisions each is its worst case.

## How it was measured

| | |
|---|---|
| Machine | An Apple M1 Pro laptop, 10 cores, macOS: every part in Docker containers, inside Docker Desktop's Linux virtual machine |
| PHP | 8.5, opcache off, Xdebug off |
| JavaScript | Node 26 |
| MySQL and Redis | MySQL 8.4 and Redis on the same machine |
| Method | Each call timed on its own after warm-up calls; the median and the 95th percentile. One run each: deciding 2026-12-16, reading 2026-12-14 |

Nothing here was tuned for speed. Deciding is work for the processor alone, which a virtual machine slows only a
little; PHP's opcache and its JIT were off, and a server with them on would likely decide faster. Reading is where
this setup costs most: the file store's files sat in a folder shared from macOS into the virtual machine, which is
slow, and MySQL and Redis were reached over Docker's network. On a server, with the files on its own disk and the
database tuned, expect the reads to be faster than these. Compare numbers from the same machine, never across
machines.

## Measure it yourself

Two ways, both in the package:

| | What it measures | When |
|---|---|---|
| **The benchmark** | `vendor/bin/logictapcraft-benchmark`, with PHP alone: deciding on your own rules and your own scenarios' data, and the file store, in the same kind of report as this page, your machine and method first ([*Measuring What It Costs*](../docs/guides/measuring-cost.md)) | Before you adopt, and whenever you want a number on demand |
| **Rule hits** | Every evaluation your system makes, in either engine, recorded with its time and each rule's: what Tapcraft costs on your traffic, and, beside it, what your own implementation costs around it (the PHP engine's run time counts your data sources). The same records say which rules are never met, met hardest, blocking most, and slowest ([*Rule Hits*](../docs/guides/rule-hits.md)) | All the time, once you switch it on |

The first is a benchmark of Tapcraft. The second is a benchmark of Tapcraft **in your system**: it keeps
measuring after you adopt, on the data your users send, and shows where the time goes, ours or yours.
