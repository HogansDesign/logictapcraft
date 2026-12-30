<!-- audience: adopter · depth: start -->
<!-- summary: The JavaScript engine on a Node server: get it without PHP, a first decision, a new engine for each request -->
# Getting Started: Node.js

_Last updated: 2026-12-29 16:33:22 CST_

**Two engines, one verdict, and one of them already runs on your Node server.** Logic Tapcraft's JavaScript engine is plain ES modules
with no dependencies: the files a browser loads are the files Node runs, unchanged. You need no PHP, no build step, and nothing from the npm registry.

**It is how we test it.** Every shared case the JavaScript engine must pass, it passes in Node, and its whole answer is compared to the byte with
the PHP engine's ([how it is held](../concepts/two-engines.md#how-it-is-held)). Node helped carry both engines here.

---

## 1. Get it

In your app's folder, with `npm` and `git`:

```bash
npm install --ignore-scripts github:HogansDesign/logictapcraft
```

npm takes it straight from our public repository: the engine, the check for [your rule cases](../guides/testing-rules.md#cases-your-scenarios-run-end-to-end), and nothing
else. It brings no other package, and has no install script to run.

| | |
|---|---|
| **The version you get** | The newest release. Your `package-lock.json` keeps the exact commit, so nothing changes until you ask. For a certain one, add `#` and [its tag](https://github.com/HogansDesign/logictapcraft/tags) to the end |
| **It is not on the npm registry** | A package there under our name is not ours. Keep the `github:` in front |
| **Without npm** | `git clone --depth 1 https://github.com/HogansDesign/logictapcraft.git tapcraft`, and import from `./tapcraft/public/js/logictapcraft.js` |
| **With Composer already** | It is in `vendor/hogansdesign/logictapcraft/public/js/` |

## 2. Make a decision

Save this as `decide.mjs` in the same folder:

<!-- checked: decide.mjs -->
```javascript
import { createLogicTapcraft } from '@hogansdesign/logictapcraft';

// Your rules, from wherever you keep them: a file, a database. Here, one in memory.
const rules = [{
  active: 1, type: 'LENDER_SELECTED', area: 'SOLAR_APPLICATION', sequence: 1,
  target: ['loan.amount'], operator_name: 'num_<=', criteria: ['{{ lender.most_it_lends }}'],
  on_fail: 'RESTRICT', on_pass: 'CONTINUE', fail: 'More than this lender lends on one loan.',
  pass: 'Within what this lender lends.',
  reaction: [{ action: 'call', on_condition: 'on_fail', ids: ['tellManager'] }],
}];

// What a rule's call may set in motion, by name.
const handlers = new Map([
  ['tellManager', (reaction, data) => console.log(`  the manager is told: a loan of ${data.loan.amount}`)],
]);

// One request, one engine: nothing of one request is there for the next.
async function decide(type, area, data) {
  const logicTapcraft = createLogicTapcraft({
    rules: async (type, area) => rules.filter(r => r.type === type && r.area === area),
  });
  const result = await logicTapcraft.evaluate(type, area, data);
  for (const reaction of result.reactions.filter(r => r.action === 'call')) {
    for (const name of reaction.ids) {
      if (handlers.has(name)) handlers.get(name)(reaction, data);
      else console.error(`No handler is named ${name}`);
    }
  }
  return result;
}

for (const data of [
  { loan: { amount: 68000 }, lender: { most_it_lends: 60000 } },
  { loan: { amount: 42000 }, lender: { most_it_lends: 60000 } },
  { loan: { amount: 42000 } },
]) {
  const result = await decide('LENDER_SELECTED', 'SOLAR_APPLICATION', data);
  console.log(result.success ? 'goes through' : `stopped: ${result.conclusion_notice}`);
  if (result.engine_error) console.log(`  not checked: ${result.engine_error.dropped[0]?.message ?? result.engine_error.message}`);
}
```

Run it with `node decide.mjs`:

<!-- checked: output -->
```text
  the manager is told: a loan of 68000
stopped: More than this lender lends on one loan.
goes through
goes through
  not checked: This check cannot run because "lender.most_it_lends" is blank. Have it set, then try again.
```

The third request names no lender, so the rule could not run. It says so, and lets the work go on: check `engine_error` whatever the verdict, and
decide [where unchecked must mean no](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why). The engine also logs that
rule as an error on the console; pass a `logger` of your own to send it elsewhere ([the host adapter](../reference/js-engine.md#createlogictapcrafthost)).

## 3. On a server

| | |
|---|---|
| **Make a new engine for each request** | An engine keeps the data it was given and adds to it, which suits a page with one person on it. Shared by a server's requests, it would judge the third request above by the first one's lender. Making one costs next to nothing: `decide()` above is the whole pattern |
| **Run the calls yourself** | The PHP engine hands a rule's `call` to your handlers. The JavaScript engine lists it in `result.reactions` and stops there, so your code runs it, as `decide()` does ([reactions](../reference/reactions.md#call-host-handlers)) |
| **The page reactions stay on the page** | `hide`, `readonly`, `remove` and `script` need a page. With none, they are listed and never run |
| **No rule holds up the others** | Node does one thing at a time, so one slow `regex` could stall every request. Ours can't run away: patterns are matched by our own matcher, which looks over the text once for each piece of the pattern ([regex patterns](../reference/operators.md#regex-patterns)) |
| **Ask on the server for the answer that counts** | The same rules can run on your page too, but whoever uses the browser can change its answer |

What stays PHP: the Rule Editor's backend, the rule stores, rule hits' tables and the [Tapcraft Sources](../reference/data-sources.md#ready-to-tap-the-tapcraft-sources). On Node, your rules come from your
own function and your data is what you pass in.

## 4. How we run it: in a locked box

Packages taken over by someone else have made many Node developers careful, and rightly. We run this very page's example, in a container that can reach nothing,
before any change to what you receive goes in. Try Tapcraft the same way before you trust it:

```bash
docker run --rm --network none --read-only --cap-drop ALL --security-opt no-new-privileges --user node -v "$PWD:/app:ro" -w /app node:lts-alpine node --permission --allow-fs-read=/app decide.mjs
```

| What it says | What it means |
|---|---|
| `--network none` | It can call no one, and send nothing out |
| `--read-only`, `:ro` | It can change no file, yours or the container's |
| `--cap-drop ALL`, `no-new-privileges`, `--user node` | An ordinary user, who can't become more |
| `--permission --allow-fs-read=/app` | Node itself refuses to read outside your app's folder, write a file or start a program |

If the engine needed any of those, it would fail here. It prints what you saw above.

## Next

- [Be careful: this is real power](../concepts/real-power.md): read it before your first rule goes live
- [Rule authoring](../guides/rule-authoring.md) and the [operators](../reference/operators.md)
- [Testing rules](../guides/testing-rules.md#cases-your-scenarios-run-end-to-end): your scenarios as cases, run in Node by your CI
- [JavaScript engine](../reference/js-engine.md): every option and method
- [Come say hello](https://github.com/HogansDesign/logictapcraft/discussions), and tell us what you would run it for
