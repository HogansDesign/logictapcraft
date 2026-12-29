<!-- audience: adopter · depth: guide -->
<!-- summary: What Tapcraft costs on your machine: deciding on your own rules and the file store, measured with PHP alone -->
# Measuring What It Costs

_Last updated: 2026-12-28 09:53:41 CST_

`vendor/bin/logictapcraft-benchmark` measures the PHP engine on your machine and prints a Markdown report. You need only
PHP: no database, no server, and nothing of your own wired in yet.

```text
vendor/bin/logictapcraft-benchmark                    deciding on sets of 1 to 999 copies of one rule, then the file store
vendor/bin/logictapcraft-benchmark decide rules/      deciding, on your own rules folder's cases
vendor/bin/logictapcraft-benchmark files              the file store and file data sources alone
vendor/bin/logictapcraft-benchmark --quick ...        shorter samples, for a rough look in seconds
vendor/bin/logictapcraft-benchmark ... > report.md    keep the report
```

It exits `0` with the report, `1` when a part cannot run (a rules folder out of form, no folder to keep the data in), and `2`
when it is asked wrongly. A full run takes under a minute.

## What it measures

| Part | What is timed | On what |
|---|---|---|
| `decide` | **Deciding:** the engine built over a tap's rules and their data, then the evaluation, as one request makes it. The rules and the data are already in hand: no I/O | With a rules folder named, its every case, a row for each set and one across every case. Then, always, sets of 1, 10, 100 and 999 copies of one rule (999 the most a set holds) (a gate and a limit, every copy passing, so every copy runs in full), for what a set's size alone costs |
| `files` | **Loading from files:** a tap's rules read from the file store (a new store each read, and one kept), one save into it, one record from a JSON data source (a new source each fetch, and one kept), and a CSV source parsed | Data built for the run in your system's temporary folder, then removed: 500 rules with 50 revisions each (about 10 MB), 20,000 JSON records (about 9 MB), 10,000 CSV rows |

`decide rules/` reads the same rules folder as [`logictapcraft-cases`](testing-rules.md#cases-your-scenarios-run-end-to-end):
your rules and the cases you already keep for them. Its numbers are your own rules on your own scenarios' data.

`files` needs more memory than PHP's usual 128 MB to decode its largest file. When your `memory_limit` is lower than
512M, it is raised for that part alone, and the report says so. It is put back when the run ends; when your process
still holds more than your limit then (PHP refuses a limit below what is in use), the limit stays at 512M and the
command says so on stderr.

## Reading the report

- **The machine and the method come first.** A number means nothing without them: the processor (where the system
  names it) and the system, the PHP version, whether opcache and Xdebug were on, and when it ran. Xdebug slows every
  number; the report warns when it is on.
- **Each call is timed on its own**, after a few untimed warm-up calls, and summarised by its **median** and its
  **95th percentile**. The median, because one call caught by the garbage collector or another process would drag an
  average. A set's row of cases is across its cases, each case by its own median, so **Runs** counts the cases.
- **Compare runs on the same machine, never across machines.** Read a change in one row against the rows around it:
  background work moves every row at once.

## What it leaves out

- **Your own data sources, your database and your network.** Those are your implementation's, and usually cost far
  more than deciding. Time them where they run, with your own data: [rule hits](rule-hits.md) do it for every
  evaluation your system makes, the PHP engine's run time counting your data sources.
- **The JavaScript engine.** It runs in the browser or in Node, which are yours to choose; the report is PHP alone.
  Rule hits time it too, in your users' browsers.
- **What a cache saves you.** A rule cache spares your store a read for each evaluation; how much that is worth depends
  on your store.
