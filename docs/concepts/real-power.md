<!-- audience: adopter, author · depth: start -->
<!-- summary: How far a mistaken rule reaches, how a stopping rule lets work through, and the habits that prevent both -->
# Be Careful: This Is Real Power

_Last updated: 2026-12-28 20:28:31 CST_

Logic Tapcraft carries out your rules exactly as they are written, the mistaken ones too. One save can stop every
request, lock every screen or set off your own code, with no release in between. That is what it is for, and it is why
to read this page before your first rule goes live.

There are two ways to get hurt: a rule **does more** than you meant, or it **does nothing** and you believe it did.

## How far a mistake reaches

```text
 The rule may…           If it is wrong, it reaches…                         Switch it off, and…

 LOG                     █              your records                         it's over
 WARN                    ███            everyone at that step, told wrongly  it's over
 hide, readonly, remove  █████          any part of the page, Save included  it's over at the next reload
 RESTRICT                ███████        everyone at that step, stopped       they can go on
 ─────────────────────────── from here down, a rule runs code ───────────────────────────
 script                  ██████████     every browser that opens the page    what it did stays done
 call                    █████████████  your server, and all it can reach    the refund stays paid
```

**Whoever may write a `script` or a `call` can run code in your application.** Give that permission as you would give
access to your source code.

## How a stopping rule lets work through

One `RESTRICT` rule: *no loan goes to Closing on an appraisal more than 180 days old.* It is 15 November, and the
appraisal is from 1 March. Here it is eight ways, each run in both engines:

```text
                                                               Does anything tell you?
 As it was meant                               ■ STOPPED       yes, the person is told why
 ──────────────────────────────────────────────────────────────────────────────────────────────────
 The appraisal could not be had                ▶ goes through  engine_error names the rule
 LOG was chosen, not RESTRICT                  ▶ goes through  only a count in the result
 Switched off, the only rule there             ▶ goes through  only a line in the log
 The area is mistyped: APROVED                 ▶ goes through  only a line in the log, at most
 The comparison is backwards: <= for >=        ▶ goes through  NOTHING: "These Tap Rules Passed."
 The limit is mistyped: -1800 for -180         ▶ goes through  NOTHING: "These Tap Rules Passed."
 The source sent today's date, not knowing it  ▶ goes through  NOTHING: "These Tap Rules Passed."
```

**One stopped the loan. Seven let it through, and three of those left no sign that anything was wrong.** A pass means that no rule
stopped the work. It does not mean that every rule was checked.

**This is by design: the engine fails open.** A check that can't run lets the work go on, so one broken rule, or a service
that is down, never stops everyone. Saving a rule and getting into the editor fail closed. Where *unchecked* must mean
*no*, your own code closes the gate, with three tests on the answer: [what fails open, what fails closed, and why](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why).

## The cautions

### Rules that do more than you meant

| Be careful with | What can happen | Do this |
|---|---|---|
| **A `call` that can't be taken back** (a refund, an email, a loan funded) | It fires on its own rule's outcome, **even when another rule has stopped the work**, and again each time the tap is evaluated. The handler isn't told the verdict: its own rule is its gate ([why](../reference/reactions.md#call-host-handlers)) | Act in your own code once the answer is back and [every check was made](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why). If a handler must act, have it check for itself, and make it safe to run twice |
| **A `script`** | It runs in every user's browser with the page's full privileges. Nothing checks what it does | Let only IT write one, reviewed as code |
| **`WARN` as a rehearsal** | `WARN` holds back the stop, not the reactions: they fire all the same | Try a new check as `WARN` with no reactions, then add them |
| **One broad rule on a busy path** (every checkout, every deploy) | One mistake stops everyone at once | Write it switched off, try it, ship it as `WARN`, then make it `RESTRICT` |
| **Switching off a rule in a hurry** | With the rule cache on, it keeps running until you **Deploy**. A page already open keeps the rules it read | Know who can switch off and deploy, before you need them |

### Rules that do nothing, and look fine

| Be careful with | What can happen | Do this |
|---|---|---|
| **Data that isn't there** | The rule drops out, and a `RESTRICT` that dropped out blocks nothing | Add an `exists` `RESTRICT` for a field that may be missing or blank |
| **A source that is down** | Every rule that reads it drops out, **that `exists` rule too** | Where unchecked must mean stopped, [close the gate in your own code](../reference/results-and-failure-semantics.md#what-fails-open-what-fails-closed-and-why) |
| **A source that answers "none" when it means "I don't know"** | A failed download, a misspelled name and a true zero look the same, and the rule passes on all three | Have the source fail when it can't be sure, and answer `0` or `[]` only when it is |
| **A copy that has grown old** | The timer stopped, and the rules go on deciding on old facts | Add a rule that warns when the copy is stale |
| **A list of what you refuse** | A value spelled another way isn't on it, and passes: `11/26/2026`, or `2134` for the zip code `02134` | List what you allow where you can: a stranger is then stopped. Send dates and codes as text, in one form |
| **A rule that looks right** | A missing pair of braces makes a reference plain text, and the rule saves and passes | Watch it **stop** something before you trust it |

### Trust in the wrong place

| Be careful with | What can happen | Do this |
|---|---|---|
| **A verdict reached in the browser** | The user owns the browser, and can change the data, the rules and the answer | Ask again on the server before anything is saved or sent. That answer is the one that counts |
| **An id or a role the request supplies** | The rule judges whatever the sender claimed | Take who is asking from your own session, never from the form |
| **A rule as your access control** | Someone's access is taken away, and the rule goes on reading the old answer from a cache. When the source is down, the rule drops out and everyone is let in | Keep your own access control in front. A rule may add to it, never replace it |

## Before you switch a rule on

1. I gave it a case it must stop, **and saw it stop.**
2. I tried it with the field missing, with it blank, and with its source down.
3. My app reads `engine_error` as well as `success`, someone is told, and I chose whether *unchecked* means go or stop.
4. Nothing it sets off would do harm if it ran twice, or ran when another rule said no.
5. I know how to switch it off, and who can, today.

## Who holds the keys

Tapcraft asks your access control before it lets anyone in, and enforces nothing more: it can't tell a careful author
from a careless one. Keep the circle small. Let only IT write `script` and `call`, and have a second person read
any rule that can stop work. An author who is unsure asks IT, and can send the rule itself: [one way to do it](../reference/reactions.md#who-writes-reactions).

Decide these before the first rule, not after the first mistake:
[who does what](overview.md#who-does-what) · [who writes reactions](../reference/reactions.md#who-writes-reactions) ·
[access](../reference/php-config.md#access).

## Where each is explained

- [Results and failure semantics](../reference/results-and-failure-semantics.md#fail-open): why a check that can't run lets the work go on
- [Rule authoring › silent mistakes](../guides/rule-authoring.md#silent-mistakes): the ones that save without complaint
- [Reactions › `call`](../reference/reactions.md#call-host-handlers): what a handler is given
- [Delivering rules](../guides/delivering-rules.md): trying a rule, deploying it, undoing it
- [Data sources](../reference/data-sources.md#a-source-on-someone-elses-service): a source on someone else's service
