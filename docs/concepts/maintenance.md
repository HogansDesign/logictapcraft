<!-- audience: adopter · depth: guide -->
<!-- summary: Which parts are maintained and which are starter code, yours once copied, and where to report an issue -->
# Maintenance

_Last updated: 2026-12-28 21:20:16 CST_

Logic Tapcraft is a small core and a set of starter code, given freely under the Apache-2.0 licence. This
page says which is which, and where to report an issue. What is promised of the core, and what is not
planned, is [What Is Promised](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/maintenance.md), in the Tapcraft repository on GitHub.

## The core and the starter code

| Part | What it is | Its place |
|---|---|---|
| **The core** | The PHP engine and its ready-made pieces (`src/`), the JavaScript engine (`public/js/`), and the rule contract they share | Maintained: [what is promised](https://github.com/HogansDesign/logictapcraft/blob/v0.2.0-beta.11/about/maintenance.md) |
| **Starter code** | The backend's pieces (`backend/`), the Rule Editor and the Practice Lane (`public/editor/`), the theme (`public/css/`), the MySQL schema file (`database/mysql/`), the demo and its page module (`public/demo/`), the templates (`templates/`), and the example data source with its tests (`testing/data-source/`) | Working samples, given freely, not a stable API, since hosting, databases and persistence are yours to decide. Take them, alter them, keep them: once copied, they are your code |

A new release may change the starter code. Your copy changes only when you choose to take the new one. The
screens start accessible, with ARIA where the HTML alone can't say it; keep that as you alter them
([accessibility](../guides/accessibility.md)).

## Reporting an issue

| What | Where |
|---|---|
| A security issue | Privately, never in a public issue: on GitHub, in the Tapcraft repository's **Security** tab, **Report a vulnerability**, or by email to security@hogansdesign.net |
| A bug | An issue in the Tapcraft repository on GitHub |
| A question | In [Tapcraft's Discussions](https://github.com/HogansDesign/logictapcraft/discussions) on GitHub, or by email to support@hogansdesign.net |
| An operator you'd like, or an idea | An issue |
| A fix or an improvement | A pull request, welcome: read as a proposal, a good one brought into Tapcraft by hand, since it is built elsewhere and released there one version at a time, with your commits signed off (`git commit -s`), and your name by it in that release's changelog unless you'd rather not. `CONTRIBUTING.md`, in the Tapcraft repository on GitHub, says a little more |
