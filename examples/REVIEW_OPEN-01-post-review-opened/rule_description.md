# Review Open: Tell the Office's Review Log, from the Page

_An example._

## 1. Summary

| Change | Type · Area · Sequence · Target | Needs deployed first |
|---|---|---|
| NEW | ACTION · REVIEW_OPEN · 1 · `["office.review_log_endpoint"]` (`exists`, LOG) | The `office` data source with `review_log_endpoint`; the `request` data source with `id`; the endpoint itself, which is the host's |

## 2. What it does

When a manager opens a time-off request for review, and the office's data names a review log, the page
posts `{"event": "review_opened", "request_id": …}` to it. An office with no review log is not told.
Nothing is ever blocked.

**The shape:**
- An `exists` check on the office's review log, which fails (`LOG`) when there is none.
- A `script` reaction that fires `on_pass`. It reads the address from `sources.office` and the request
  from `sources.request`, and sends the post with `fetch`.

The script is in [`reaction-1.js`](reaction-1.js); it is stored base64 as the reaction's one `ids` entry.

**The address is data, and the request goes from the page.** The rule set says where to post, so moving
the review log is a change to the office's data, not to any code. The post is the page's own request,
with the page's own credentials, so the endpoint is reached the way any script on that page reaches it.

**Fire and forget.** The script sends the post and returns. It never waits for the answer, so nothing the
endpoint does, or fails to do, reaches the evaluation: the verdict and the other reactions stand. A post
that fails is a warning in the browser's console.

**What the script guards:**
- **Where it posts.** Only an `https://` address or a path on the page's own site (`/…`). Any other
  address is a warning in the console, and nothing is posted.
- **How often.** The rules may run many times on one page (as the manager works the screen). The script
  posts once per request and address, however often it runs.

The endpoint is the host's code. It decides what a post means, and what to do with one it has already had.

```text
 office data source              the rule                        the page
┌─────────────────────────┐    ┌───────────────────────────┐    ┌────────────────────────────┐
│ office.review_log_      │───▶│ exists? passes            │───▶│ reaction-1.js: fetch(POST) │───▶ the office's
│   endpoint: "https:…"   │    │ script reaction (on_pass) │    │   never awaited            │     review log
└─────────────────────────┘    └───────────────────────────┘    └────────────────────────────┘
```

## 3. Scenarios

| # | Given | When | Then |
|---|---|---|---|
| 1 | The office names an `https://` review log | The manager opens the request | One post to the review log, with the request's id |
| 2 | As 1 | The rules run again on the same page | Still one post |
| 3 | The office names a path on this site (`/…`) | The manager opens the request | One post to that path |
| 4 | The office names an `http://` address | The manager opens the request | No post; a warning in the console |
| 5 | The office's review log is blank, or it names none | The manager opens the request | No reaction, no post |
| 6 | The office's data fails to load | The manager opens the request | The rule drops out (`source_unavailable`), named in `engine_error`; no post |

Each scenario runs as a case of its set, ACTION · REVIEW_OPEN, in
[`cases/ACTION/REVIEW_OPEN.json`](../cases/ACTION/REVIEW_OPEN.json): on the whole set, in both engines,
and on a page in the browser engine. The PHP engine lists the script and never runs it.

## 4. Changes, and when to switch it on

**Switch it on** after the scenarios pass and the endpoint answers.

## 5. DOM contract

None: the script changes nothing on the page.
