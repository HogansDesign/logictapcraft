# Testing

Everything here is for testing, and optional: Logic Tapcraft runs, and installs, without it. Nothing in
the package's `src/`, `bin/` or `public/` uses this folder.

| What | Where | Needs |
|---|---|---|
| The adopter kit: test cases that hold your own data sources, rule store and its history, rule hits, wiring and rules to what Tapcraft reads them by | `*ContractTestCase.php`, `RuleCasesTestCase.php` (`LogicTapcraft\Testing\`) | PHPUnit |
| The kit's worked examples: the package's own pieces held to it | `Examples/` | PHPUnit |
| The demo's and the Practice Lane's own tests, and what they share | `Demo/`, `Practice/`, `Support/` | PHPUnit |
| The demo's and the Practice Lane's own JS tests, on a jsdom page | `js/` | Node and jsdom |

To check your rules' cases you need none of it: `vendor/bin/logictapcraft-cases rules/` runs with PHP alone.

**Run the shipped tests**, once PHPUnit is a dev dependency of your project
(`composer require --dev phpunit/phpunit`):

```text
vendor/bin/phpunit -c vendor/hogansdesign/logictapcraft/testing/phpunit.xml.dist
```

Its suites are `logictapcraft` (the kit's worked examples), `demo` and `practice`; run one with
`--testsuite`. The JS tests, once jsdom is a dev dependency of your project (`npm install --save-dev jsdom`):

```text
node --test vendor/hogansdesign/logictapcraft/testing/js/
```

They are tested with PHPUnit 13.4, and with jsdom 31 on Node 26.

**Your own tests** extend the kit's test cases in your own PHPUnit suite. The
[testing guide](../docs/guides/testing-your-implementation.md) says how, check by check.
