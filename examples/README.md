# Worked Examples

_Last updated: 2026-12-14 23:42:10 CST_

These are complete rule folders, written as illustrations, laid out as your rules folder is: the rule
folders, each set's cases in [`cases/`](cases/) and every case's recorded result in [`results/`](results/)
(see [delivering rules › testing your rules as files](../docs/guides/delivering-rules.md#testing-your-rules-as-files-optional)). The field names are illustrative: a
host supplies its own.

| Folder | Type · Area | Shows |
|---|---|---|
| [`APPROVED-03-start-date-window`](APPROVED-03-start-date-window/) | STATUS · APPROVED | A single unconditional requirement. A date operator that defers to a companion `exists` rule |
| [`FORM_LOAD-02-on-hold-banner`](FORM_LOAD-02-on-hold-banner/) | ACTION · FORM_LOAD | A status gate, then a `script` reaction that shows a banner from the record's data, written as text, and changes no data |
| [`FORM_LOAD-03-role-readonly-lock`](FORM_LOAD-03-role-readonly-lock/) | ACTION · FORM_LOAD | A status gate, then a role check through `user_authorization`, then a `readonly` reaction |
| [`REVIEW_OPEN-01-post-review-opened`](REVIEW_OPEN-01-post-review-opened/) | ACTION · REVIEW_OPEN | Reaching your server from the page: an `exists` check on the office's review log, then a `script` reaction that posts to the address the data names, checked first, once per request per page, never waiting for the answer |
| [`READY_FOR_PAYROLL-01-notify-office-payroll`](READY_FOR_PAYROLL-01-notify-office-payroll/) | STATUS · READY_FOR_PAYROLL | Reaching another system: an `exists` check on the office's payroll webhook, then a `call` reaction that hands the result and the data to the host's `notifyOfficePayroll` handler, after the verdict. The handler, the host's code, makes the request |

Every example ships with `"active": 0`, as a new rule should. Each set's cases run its rules' scenarios
on the whole set, each rule switched on: the verdict and the reactions in both engines. `ACTION ·
FORM_LOAD` holds two rules, so its cases show them together, the banner and the lock on one page. In
`STATUS · READY_FOR_PAYROLL`, no handler runs in a case: the call's receipt reads `501` (`Not Implemented`),
and the browser engine hands a call to no handler. In `ACTION · REVIEW_OPEN`, the PHP engine lists the script
and the browser engine runs it: the posts it makes are the case's `page`. A
case's `page` says what the reactions do to the page in the browser engine
([testing rules › cases](../docs/guides/testing-rules.md#cases-your-scenarios-run-end-to-end)).
The kit's `testing/Examples/ExampleRuleCasesTest.php` runs them: copy it for your own rules. A
`script` reaction's `rule_definition.json` stores its `reaction-<n>.js` base64, exactly, as Rule
Manager stores it.
