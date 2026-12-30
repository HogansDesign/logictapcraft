<!-- audience: prospect · depth: guide -->
<!-- summary: What Tapcraft's maintainer promises of the core, what is not planned, and the help on offer -->
# What Is Promised

_Last updated: 2026-12-29 18:09:18 CST_

Logic Tapcraft is a small core and a set of starter code, given freely under the Apache-2.0 licence. The core is the
two engines and the rule contract they share; the starter code is the Rule Editor, the Practice Lane, the theme,
the demo and the samples, yours to take and alter ([maintenance](../docs/concepts/maintenance.md) says which is which).
This page is what is promised of it, and what is not.

## What is promised

- **The core keeps working as its languages move on:** new versions of PHP, and changes to the
  JavaScript language, and the browsers and the Node that run it. Pull requests that help are welcome.
- **A change that could break your code is named.** Every release's changes are in the package's
  `CHANGELOG.md`; one that could break what you rely on says so, and what to do.
- **The engine contract is kept.** Build an engine in another language to [the contract](../docs/reference/engine-contract.md), and it can read the
  same rules and data sources and, if you like, have its runs counted in Rule Hits. A change to the contract is named like any other.
- **No dependencies but the languages.** PHP, and two interface standards, `psr/log` and
  `psr/simple-cache`; the JavaScript engine needs nothing. Nothing in Tapcraft depends on your
  framework, or makes your stack depend on it.
- **Node only if you want it.** The JavaScript engine [runs on a Node server](../docs/getting-started/node.md) as it is. Three more things run on it, with nothing to install beside it: your rule cases in
  JavaScript and the check of your backend, if your CI runs them, and the JavaScript tests of Tapcraft Sources. Nothing else does.

## What is not planned

- **Growing the package.** Tapcraft does one narrow job ([when not to use it](../docs/concepts/when-not-to-use.md)), and
  the core is meant to stay small: a well-isolated piece that sits inside your stack without crossing it.
- **A third engine.** PHP and JavaScript are the two we keep, and keep in step. For any other language there is
  [a contract to build to](../docs/reference/engine-contract.md), and the engine you build is yours.
- **A setting to plug in operators.** The operators that ship are a fixed set, so that anyone can review a rule by reading its
  configuration instead of code. **The code is yours, though:** in your own copy, add as many as you like, to both engines, and keep
  that copy up yourself. If one would serve everyone, send a pull request: it will be read, and brought in if it is worth sharing. Or
  ask for one, as an issue in Tapcraft's repository on GitHub; none is promised.
- **A `show` reaction, until someone asks.** A rule can hide an element of your page by its id, and no built-in reaction shows one
  again; today a [script](../docs/reference/reactions.md#scripts) does it. It could easily be added, and nobody has asked: if you
  would use it, say so in an issue, or send a pull request, and it will be read.

## Not left alone

Tapcraft is given freely, and it is kept. Its maintainer is glad to help you put it to work: wiring it
into your host, teaching your rule authors the craft of writing and trying rules, and finding how to state a check with
the shipped operators and your own data sources. Ask at inquire@hogansdesign.net, or in
[Tapcraft's Discussions](https://github.com/HogansDesign/logictapcraft/discussions) on GitHub.
