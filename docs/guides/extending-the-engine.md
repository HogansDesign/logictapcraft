<!-- audience: adopter · depth: guide -->
<!-- summary: Adding a data source or a derived key, and when not to extend -->
# Extending the Engine

_Last updated: 2026-12-28 20:40:46 CST_

The operator catalog and the data-source registry are the engine's contract. This page explains
**how** to extend them. **Whether** to extend them is decided first, in a separate, vetted change,
before any rule that wants the extension is written. An extension is never a step inside delivering
something else.

---

## Before you extend

- **A check the existing operators can't express is evidence it isn't a rule.** It is not a
  requirement for a new operator.
- **Compare only against value domains you define and control.** Reading someone else's format is business logic, and
  belongs in the host: turn it into a value of your own first.
- **Look upstream first.** A value stored as a plain enum is comparable with `in_set` as it is. The
  same value stored as a composed string is not, and composing it is what took the rule's ability to
  read it away.
- **Growing the surface to satisfy one rule moves complexity out of the rule and into the engine**,
  where nobody reviewing the rule will see it.
- **The operators that ship are a fixed set,** with no setting to plug in another. What a host extends without touching the engine is
  the data the rules read: a data source, or a derived key. The code is yours, though: in a copy of your own, add any operator you
  like, to both engines, and keep that copy up yourself. One worth sharing with everyone is welcome as a pull request, or ask for it
  as an issue ([what is not planned](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/maintenance.md#what-is-not-planned)).

## Adding a data source

| # | Change | Where |
|---|---|---|
| 1 | A folder of JSON or CSV files, or one JSON file of records by key: register a `FileDataSource` (no code). A file of records is read on every fetch and decoded again only when its bytes change, so a large set of records reads faster as one file per record, named by the pattern (`person-{foreign_key}.json`). Anything else: implement `DataSourceInterface` (`getName`; `validate`, where the source establishes trust on every request and may throw `notAuthorized`; `fetch`, `getCacheKey` with every input that changes the answer, or one request is given another's, `getCacheTTL`). `fetch` converts what its system answers to [JSON](../reference/data-sources.md#a-data-source-is-json) (text in UTF-8, no objects of a class, no `NAN`; `load()` refuses anything else) and throws only `DataSourceException`, from the [factory for its case](../reference/php-engine.md#datasourceinterface) | host |
| | A service outside your organization: a `ShelvedSource` and its `Feed`, kept fresh by a timer, so a tap never waits on it ([a source on someone else's service](../reference/data-sources.md#a-source-on-someone-elses-service)) | host |
| 2 | Register it with the host's `DataSourceService`. The backend's `POST /data-source/{name}` (`DataSourceController`) then answers it for the JS `DataLoader`, and PHP evaluations read it the same way (the JS `DataLoader` is generic: no engine change) | host backend |
| 3 | Add a row to the host's source list (name, key, loaded by, cached) | [data sources](../reference/data-sources.md) |
| | Optional: make it a **Tapcraft Source** (`TapcraftSourceInterface`): its worked rules, the key to ask it for a sample and the `sample()` they read beside it, so the Practice Lane offers them; copy one of Tapcraft Sources' to start | [a Tapcraft Source](practice-lane.md#a-tapcraft-source) |
| 4 | Make the call site register the source with `logicTapcraft.load()`, lazily if it is used rarely. A source that can't be had takes out only the rules that read it | host |

Once a source exists, rule authors can write rules against it with dot paths.

**Not a new data source:** registering an existing loader's output under a second key, such as the
settings of a second lender, to compare, as `second_lender`.

## Adding a derived key

A derived key is a value computed by the host onto a base source, such as a count, a month total, or
an enum. It is not an engine change. It needs:
- a single definition in a shared module, so the rule and any other check that uses it change together;
- a row in the host's derived-keys table.

The rule's threshold moves together with the definition.
