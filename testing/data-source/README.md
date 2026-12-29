# Test your data source

A data source is the one piece of code Logic Tapcraft asks you to write. This folder tells you whether Tapcraft can read yours.

| Here | What it is |
|---|---|
| `Example/` | One source to copy: `OrderSource`, its fixtures (two orders), its contract test and its unit test |
| `DataSourceContractTestCase` | The contract. Extend it, fill in five methods, and it says whether Tapcraft can read your source |
| `CallerTrustContractTestCase` | The same, for a source that checks who is asking |
| `ShelvedSourceContractTestCase` | The same, for a source that answers from the Shelf |
| `Support/` | Two helpers for your tests: a scratch folder, and a logger that keeps its lines |

Put your tests in your own project (`tests/LogicTapcraft/`, say), never here: an update replaces this folder.

Run the example, once PHPUnit is a dev dependency of your project (`composer require --dev phpunit/phpunit`):

```text
vendor/bin/phpunit -c vendor/hogansdesign/logictapcraft/testing/data-source/phpunit.xml.dist
```

The [guide](../../docs/guides/testing-your-implementation.md) goes through it step by step.
