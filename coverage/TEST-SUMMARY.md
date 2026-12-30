# Test summary

**Release 0.2.0-beta.11**, built from commit `cc7de89ec1978126e53fa9a86bf5c15c5427dc05`, tested 2026-12-30 04:59 UTC.

| Suite | Tests | Result |
|---|---|---|
| PHP engine (PHPUnit) | 4,710 (46,663 assertions) | Every test passed: no failure, warning, deprecation, notice, risky test or skip |
| JavaScript engine (`node --test`) | 5,520 | Every test passed: none failed, skipped or left todo |

These are the package's own suites, run before every build; they do not ship with it. To test your
installation, run `vendor/bin/logictapcraft-demo`; to test a data source of yours: [testing your implementation](../docs/guides/testing-your-implementation.md).
