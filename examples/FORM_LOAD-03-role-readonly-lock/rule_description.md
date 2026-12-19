# Form Load: Payroll Fields Read-Only for Managers at Ready for Payroll

_An example._

## 1. Summary

| Change | Type · Area · Sequence · Target | Needs deployed first |
|---|---|---|
| NEW | ACTION · FORM_LOAD · 3 · `["request.status"]` (`in_set`, LOG gate) | The `user_authorization` data source |

## 2. What it does

When a time-off request at Ready for Payroll is opened by a user in the `manager` role, the payroll
fields are read-only: payroll staff own them from here. They are greyed out (`logictapcraft-readonly`) and can't be changed. Other roles, and
other statuses, see no change.

**The shape:**
- A status gate (`LOG`).
- A role sub-rule. Its criteria entry `user_authorization.roles.manager` is a **data path**
  that `in_set` resolves to the list of the role's members.
- A `readonly` reaction that fires `on_pass`.

The sub-rule uses `LOG`, not `RESTRICT`. On an ACTION area nobody tests the verdict, and `LOG` keeps
that honest.

## 3. Scenarios

| # | Given | When | Then |
|---|---|---|---|
| 1 | Ready for Payroll, user is a manager | Opens the request | The listed payroll fields are read-only |
| 2 | Ready for Payroll, user is in payroll | Opens the request | The fields are editable |
| 3 | Paid, user is a manager | Opens the request | The fields are editable (the gate doesn't apply) |
| 4 | The authorization matrix fails to load | Opens the request | The role check drops out (`source_unavailable`), named in `engine_error`, which the host reports (console and toast); the fields stay editable |

Each scenario runs as a case of its set, ACTION · FORM_LOAD, in [`cases/ACTION/FORM_LOAD.json`](../cases/ACTION/FORM_LOAD.json):
on the whole set, in both engines, and on a page in the browser engine.

## 4. Changes, and when to switch it on

**Switch it on** after the scenarios pass.

## 5. DOM contract

| Element | Used by |
|---|---|
| `#payroll_entered_date`, `#payroll_hours`, `#payroll_hours_paid`, `#payroll_start_date`, `#payroll_paid_date`, `#payroll_cost_center`, `#payroll_deduction` | `readonly` reaction |
