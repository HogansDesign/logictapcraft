# Ready for Payroll: Tell the Office's Payroll System

_An example._

## 1. Summary

| Change | Type · Area · Sequence · Target | Needs deployed first |
|---|---|---|
| NEW | STATUS · READY_FOR_PAYROLL · 1 · `["office.payroll_webhook"]` (`exists`, LOG) | The `office` data source; the host's `notifyOfficePayroll` handler |

## 2. What it does

When a time-off request moves to Ready for Payroll, and the office's data names a payroll webhook, the
host's `notifyOfficePayroll` handler is handed the result and the data, after the verdict, and tells
the office's payroll system. An office with no webhook is not told. The move is never blocked.

**The shape:**
- An `exists` check on the office's webhook, which fails (`LOG`) when there is none.
- A `call` reaction that fires `on_pass`, naming the handler.

The engine reaches no other system itself. The handler is the host's own code, registered by name;
it makes the request (and retries, or queues it) as the host decides.

```text
 office data source          the rule                      the host
┌──────────────────────┐    ┌──────────────────────────┐    ┌──────────────────────────────┐
│ office.payroll_      │───▶│ exists? passes           │───▶│ notifyOfficePayroll(reaction,│───▶ the office's
│   webhook: "https:…" │    │ call notifyOfficePayroll │    │   data): makes the request   │     payroll system
└──────────────────────┘    └──────────────────────────┘    └──────────────────────────────┘
                              after the verdict, with a receipt in the PHP result
```

## 3. Scenarios

| # | Given | When | Then |
|---|---|---|---|
| 1 | The office names a payroll webhook | The request moves to Ready for Payroll | Not blocked; `notifyOfficePayroll` is called, after the verdict |
| 2 | The office's webhook is blank, or it names none | The request moves to Ready for Payroll | Not blocked; no call |
| 3 | The office's data fails to load | The request moves to Ready for Payroll | Not blocked; the rule drops out (`source_unavailable`), named in `engine_error`; no call |

Each scenario runs as a case of its set, STATUS · READY_FOR_PAYROLL, in
[`cases/STATUS/READY_FOR_PAYROLL.json`](../cases/STATUS/READY_FOR_PAYROLL.json), on the whole set, in
both engines. No real handler runs in a case: the call's receipt reads `501` (`Not Implemented`), and the
browser engine hands a call to no handler.

## 4. Changes, and when to switch it on

**Switch it on** after the scenarios pass and the handler is registered.
