<!-- audience: prospect · depth: guide -->
<!-- summary: What Tapcraft's maintainer promises of the core, what is not planned, and the help on offer -->
# What Is Promised

_Last updated: 2026-12-23 14:19:00 CST_

Logic Tapcraft is a small core and a set of starter code, given freely under the Apache-2.0 licence. The core is the
two engines and the rule contract they share; the starter code is the Rule Editor, the Practice Lane, the theme,
the demo and the samples, yours to take and alter ([maintenance](../docs/concepts/maintenance.md) says which is which).
This page is what is promised of it, and what is not.

## What is promised

- **The core keeps working as its languages move on:** new versions of PHP, and changes to the
  JavaScript language and the browsers that run it. Pull requests that help are welcome.
- **A change that could break your code is named.** Every release's changes are in the package's
  `CHANGELOG.md`; one that could break what you rely on says so, and what to do.
- **No dependencies but the languages.** PHP, and two interface standards, `psr/log` and
  `psr/simple-cache`; the JavaScript engine needs nothing. Nothing in Tapcraft depends on your
  framework, or makes your stack depend on it.
- **Node only if you want it.** The shipped JavaScript tests need Node and jsdom, which are yours to add,
  best in a container, if you run them or alter the samples they test. Nothing else does.

## What is not planned

- **Growing the package.** Tapcraft does one narrow job ([when not to use it](../docs/concepts/when-not-to-use.md)), and
  the core is meant to stay small: a well-isolated piece that sits inside your stack without crossing it.
- **Operators of your own.** The operators are the package's: the engine takes none from outside it, and
  none is promised. If your rules need one it lacks, ask for it, as an issue in Tapcraft's
  repository on GitHub.

## Not left alone

Tapcraft is given freely, and it is kept. Its maintainer is glad to help you put it to work: wiring it
into your host, teaching your rule authors the craft of writing and trying rules, and finding how to state a check with
the shipped operators and your own data sources. Ask at inquire@hogansdesign.net, or in
[Tapcraft's Discussions](https://github.com/HogansDesign/logictapcraft/discussions) on GitHub.
