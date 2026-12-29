# Test summary

**Release 0.2.0-beta.9**, built from commit `600f604f2f9bbc9415930cd95a98cfb4ed747afa`, tested 2026-12-29 06:05 UTC.

| Suite | Tests | Result |
|---|---|---|
| PHP engine (PHPUnit) | 4,470 (46,280 assertions) | Every test passed: no failure, warning, deprecation, notice, risky test or skip |
| JavaScript engine (`node --test`) | 5,263 | Every test passed: none failed, skipped or left todo |

These are the package's own suites, run before every build; they do not ship with it. To test your
installation, run `vendor/bin/logictapcraft-demo`; to test a data source of yours: [testing your implementation](../docs/guides/testing-your-implementation.md).
