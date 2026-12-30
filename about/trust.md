<!-- audience: prospect · depth: guide -->
<!-- summary: What Tapcraft depends on, how it is tested, what we build it with, and how to check each for yourself -->
# Don't Take Our Word for It

_Last updated: 2026-12-29 23:02:11 CST_

Taking in Logic Tapcraft means trusting code written by someone who isn't on your payroll. This page is what that trust can rest
on: what comes in with it, how it is tested, what we build it with, and how you can check each one.

## What comes in with it

| Where | What it needs |
|---|---|
| Your server | PHP 8.4 or later, and two published PHP standards: `psr/log`, to use your own log, and `psr/simple-cache`, to use your own cache |
| Your users' browsers | Plain JavaScript: no library, and nothing to build |
| Your Node server, if you have one | The same JavaScript, and nothing else: no PHP and nothing from the npm registry ([try it in a container that can reach nothing](../docs/getting-started/node.md#4-how-we-run-it-in-a-locked-box)) |
| Yours to choose | MySQL or files for your rules; Redis for a cache. [Tapcraft Sources](https://github.com/HogansDesign/logictapcraft-sources), for live public data, is a package of its own and adds PHP's curl |

**There is no framework under it, on purpose.** Software built on a framework, which is built on another, moves when they move, and
one small upgrade below can cost you weeks of rework above. Tapcraft doesn't put you in that position, and it asks nothing of the
framework you already use.

**The core calls no one.** It has no telemetry and makes no request of its own to the outside; it reads the data sources you give it. We host nothing, so there
is no service of ours for your app to depend on.

**Check it:** ask Composer what came in.

```bash
composer show --tree hogansdesign/logictapcraft
```

## How it is tested

- **The two engines check each other.** The PHP engine and the JavaScript engine run one shared set of cases, and each whole result is
  compared to the byte. The places where the languages themselves differ are listed, each by name
  ([where the engines differ](../docs/concepts/two-engines.md#where-the-engines-differ)).
- **Rules are checked three ways.** Our test rules are read from MySQL, by PHP and by JavaScript, and all three must hold the same thing, type and text alike.
- **Every test passes, or nothing goes in.** A failure, a warning or a skipped test stops the change. The number of tests never goes
  down, and a change that would leave less than 95% of the lines tested is refused.

No one types these numbers: each release copies them from the record that the next change is held to, and a page that says otherwise is refused.

Measured at 0.2.0-beta.11, December 2026:

| | Tests | Lines run | Functions run |
|---|--:|--:|--:|
| The JavaScript | 5,520 | 100% | 100% |
| The PHP | 4,710 | 100% | 100% |

The JavaScript count includes the few tests of our own site and of Tapcraft Sources. A line that a test ran is not proof that it is right, which is why
the engines are also held to each other.

**Check it:** these tests stay with us, so that you don't install them. What you get is `coverage/TEST-SUMMARY.md` in the package, which says what your
copy passed, and three checks to run on your side: the demo (`vendor/bin/logictapcraft-demo`),
[your own rules' cases](../docs/guides/testing-rules.md#cases-your-scenarios-run-end-to-end), in both engines, and
[the check of a data source you write](../docs/guides/testing-your-implementation.md).

## What we build it with

This is everything we build and test with, at the version we run. **Of this list, all you need is PHP, or Node.**

| Software | Version |
|---|---|
| PHP | 8.5.14 |
| PHP, the oldest we support | 8.4.29 |
| Apache HTTP Server | 2.4.72 |
| MySQL | 8.4.13 |
| Redis | 8.12.2 |
| Node.js, for the tests | 26.15.1 |
| Traefik | 3.8.3 |
| Debian | 13.8 |
| Alpine Linux | 3.25.1 |
| OpenSSL | 3.5.10 |
| curl | 8.14.1 |
| Composer | 2.11.4 |
| Xdebug | 3.5.3 |
| PHPUnit | 13.4.6 |
| Mockery | 1.6.15 |
| jsdom | 31.0.0 |
| Predis | 3.8.2 |
| league/commonmark | 2.10.15 |

We hold this list to the catalog of flaws that attackers are known to be using, kept by the US Cybersecurity and Infrastructure Security Agency (CISA).
Tapcraft's own rules decide what it means: stop, have a person look, or clear. We print no result here, because the catalog changes
from one day to the next. And clear only ever means that nothing listed is known to affect that version, never that it is safe.

**Check yours the same way.** The catalog is real, public and free, and it comes ready to use in Tapcraft Sources, with the same rules we
use. List what you run, and it answers for each: [known exploited](https://github.com/HogansDesign/logictapcraft-sources/blob/main/docs/known-exploited.md). It is also
a working example to copy when you write a source of your own.

## If you find something

Report a security issue privately, through the **Security** tab of [Tapcraft's repository](https://github.com/HogansDesign/logictapcraft) or to
security@hogansdesign.net. What we promise from there on is [what is promised](maintenance.md).
