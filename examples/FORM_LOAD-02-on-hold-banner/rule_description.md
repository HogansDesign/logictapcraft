# Form Load: A Banner on a Record That Is on Hold

_A generic example._

## 1. Summary

| Change | Type · Area · Sequence · Target | Needs deployed first |
|---|---|---|
| NEW | ACTION · FORM_LOAD · 2 · `["record.status"]` (`in_set`, LOG gate) | The `record` data source with `status`, `hold_reason` and `hold_contact`; styles for `.logictapcraft-banner` |

## 2. What it does

When a record whose status is `ON_HOLD` is opened, a banner at the top of the form says it is on
hold, why, and whom to ask. Any other status shows nothing.

**The shape:**
- A status gate (`LOG`): on an ACTION area nobody tests the verdict, and `LOG` keeps that honest.
- A `script` reaction that fires `on_pass`. It reads the reason and the contact from `sources.record`
  and writes them with `textContent`, so text from the data is never read as HTML.

It changes no data. The script is in [`reaction-1.js`](reaction-1.js); it is stored base64 as the
reaction's one `ids` entry. Reactions are one-way: if the status changes while the form is open, the
banner stays until the page is reloaded.

## 3. Scenarios

| # | Given | When | Then |
|---|---|---|---|
| 1 | Status `ON_HOLD`, a reason and a contact | Opens the record | The banner shows the reason and the contact |
| 2 | As 1, no reason or contact in the data | Opens the record | The banner says "No reason was given." and names "your supervisor" |
| 3 | As 1, the reason holds `<b>` | Opens the record | `<b>` shows as typed, as text |
| 4 | As 1 | The host re-renders the form | The banner is put back, once |
| 5 | Status `OPEN` | Opens the record | No banner (the gate doesn't apply) |

Each scenario runs as a case of its set, ACTION · FORM_LOAD, in [`cases/ACTION/FORM_LOAD.json`](../cases/ACTION/FORM_LOAD.json):
on the whole set, in both engines, and on a page in the browser engine.

## 4. Changes, and when to switch it on

**Switch it on** after the scenarios pass.

## 5. DOM contract

| Element | Used by |
|---|---|
| `#record_form` | `reaction-1.js` (the banner goes at its top) |
| `#on-hold-banner`, `.logictapcraft-banner` | `reaction-1.js` (created) |
