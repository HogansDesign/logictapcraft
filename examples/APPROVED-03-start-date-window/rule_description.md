# Approved: Start Date Within 10 Days

_An example._

## 1. Summary

| Change | Type · Area · Sequence · Target | Needs deployed first |
|---|---|---|
| NEW | STATUS · APPROVED · 3 · `["request.start"]` (`days_from_today_<=`) | None |

## 2. What it does

A time-off request can't move to Approved when its start date is more than 10 calendar days from today
(the UTC calendar date): leave further ahead is planned leave, booked through the leave calendar. A
missing start date is left to the start-date-required rule
(`APPROVED-04`, `exists`): this rule can't check a date that isn't there, so it drops out, blocking nothing.

## 3. Scenarios

| # | Given | When | Then |
|---|---|---|---|
| 1 | Start date 15 days from today | Selects Approved | Blocked: "The start date can't be more than 10 days from today…", with a link to the leave calendar |
| 2 | Start date exactly 10 days from today | Selects Approved | Not blocked by this rule |
| 3 | Start date today or in the past | Selects Approved | Not blocked by this rule |
| 4 | No start date | Selects Approved | Not blocked by this rule: it drops out (`field_missing`, or `field_blank` when empty), named in `engine_error`. `APPROVED-04` blocks it |
| 5 | Start date `2026-02-30` (invalid) | Selects Approved | Not blocked by this rule: the strict parse rejects the date, and the rule drops out (`field_not_a_date`), named in `engine_error` |

Each scenario runs as a case of its set, STATUS · APPROVED, in [`cases/STATUS/APPROVED.json`](../cases/STATUS/APPROVED.json):
on the whole set, in both engines.

## 4. Changes, and when to switch it on

| Field | From | To |
|---|---|---|
| n/a | | |

**Switch it on** after the scenarios pass.

## 5. DOM contract

None.
