<!-- audience: adopter · depth: guide -->
<!-- summary: The palette and its tokens: the look of every screen the package ships, and blending it into yours -->
# Theming

_Last updated: 2026-12-18 18:08:22 CST_

Every screen the package ships (the Rule Editor, the Practice Lane, the demo and its form) takes its
colours from one file, the package's `public/css/logictapcraft-theme.css` (served at
`/logictapcraft/css/logictapcraft-theme.css`). It is starter code: link it as it is, set a few of its tokens to
match your own pages, or replace it. The engine reads none of it.

```text
logictapcraft-theme.css
├── 1. the palette     the colours: charcoal, concrete, the sign's yellow, the signals (red, amber, green), blue, purple, six source colours
├── 2. the tokens      what each colour is for: --ltc-text, --ltc-surface, --ltc-accent, --ltc-stop, …   ◄ the stylesheets read only these
└── 3. the accents     the hazard stripe (--ltc-hazard), the signal lamps (--ltc-lamp-*) and the log's road signs (--ltc-sign-*)
```

`editor.css` and `demo.css` import it, so linking either brings the theme with it. The demo's form
module (`modules/time-off-request/module.css`) reads the tokens where the page has them and falls back
to its own colours where it doesn't, as a form of yours would.

## The look

Traffic safety's, softened: charcoal and concrete rather than black and white, the sign's yellow a
little worn, the signals for what a rule decided, and quiet colours for where a value comes from. The
full black-and-yellow stripe is kept for the loudest places; everywhere else the stripe is soft.

| Where | What |
|---|---|
| The main button | the accent (yellow) with charcoal text |
| Keyboard focus | a ring of the accent, edged in the text colour, so it shows on any background |
| The demo's intro | a thin band of the soft stripe beneath it |
| A modal | the soft stripe along its top edge |
| **Save and replace?** (the Practice Lane's loudest caution) | red, its left edge the hazard stripe |
| A verdict (Run it, the demo) | a signal lamp before it: green for passed, red for stopped, amber for a warning, off (grey) for nothing to say |
| Passed, stopped, warned | the signals: `--ltc-go`, `--ltc-stop`, `--ltc-caution` |
| Information, a link | the guide sign's blue, `--ltc-info` |
| Where a value comes from (the demo's form, page and sources, as pills, chips and field labels) | one source colour each, `--ltc-source-1` … `-6` |

Every text colour on its background meets WCAG AA (4.5:1 or more) in both the light and the dark set.
Every token a stylesheet reads is the theme's, and the editor's and the demo's stylesheets hold no
colour of their own; the demo's sources use the source tokens too.

## The tokens

Set any of these on `:root`, or on an element that holds the screens, in a stylesheet linked after the
theme.

| Token | What it colours | Light |
|---|---|---|
| `--ltc-page` | behind the cards | concrete `#f3f2ee` |
| `--ltc-surface` | a card, a field, a modal | paper `#fdfcfa` |
| `--ltc-surface-soft` | a panel inside one | concrete `#f3f2ee` |
| `--ltc-surface-sunk` | code, a tag | concrete `#e9e7e1` |
| `--ltc-text` · `--ltc-muted` | text · secondary text | charcoal `#2b2d31` · `#62656b` |
| `--ltc-border` · `--ltc-border-strong` | lines · a line that should show | `#e0ded8` · `#b8b9b6` |
| `--ltc-field-edge` | the edge of a field and an off switch's track: keep it at 3:1 or more on every surface, light and dark, so a control can be told from its background | `#808388` |
| `--ltc-accent` · `--ltc-on-accent` | the brand: the main button, focus, a moved rule's mark · text on it | yellow `#f2c94c` · charcoal |
| `--ltc-accent-soft` · `--ltc-accent-ink` | a soft accent background · text on it | `#fbf1d2` · `#5c4a12` |
| `--ltc-strong` · `--ltc-on-strong` | a dark mark: a step's number · text on it | charcoal · paper |
| `--ltc-stop`, `-soft`, `-ink`, `--ltc-on-stop` | a refusal, a restriction, a delete | red `#b23f33` |
| `--ltc-caution`, `-soft`, `-ink` | a warning | amber `#8e5d0b` |
| `--ltc-go`, `-soft`, `-ink` | passed, switched on | green `#2e7552` |
| `--ltc-info`, `-soft`, `-ink` | information, a link | blue `#36689e` |
| `--ltc-source-1` … `-6` | where a value comes from: one per source, quiet beside the signals | slate blue `#466a90`, slate `#5f6670`, sage `#3b7163`, heather `#6b6194`, clay `#9a5a42`, olive `#66703a` |
| `--ltc-off` | switched off | `#b8b9b6` |
| `--ltc-focus` | the focus ring | the accent |
| `--ltc-backdrop` · `--ltc-shadow` | behind a modal · a raised card | |
| `--ltc-font` · `--ltc-font-mono` · `--ltc-radius` | the demo's font · code · corners | system fonts · 6px |

The editor and the Practice Lane use the host page's font; the demo, a page of its own, uses
`--ltc-font`. Every font size is in `rem`, so the screens grow with the reader's own text size and zoom; keep
any size you add in `rem` too ([accessibility](accessibility.md)).

| Accent token | What it does | Default |
|---|---|---|
| `--ltc-hazard-size` | how tall the full stripe is (the loudest caution, and a host's own `.ltc-hazard`); `0` takes it away | `6px` |
| `--ltc-hazard-a` · `--ltc-hazard-b` | the full stripe's two colours | yellow · charcoal |
| `--ltc-hazard` | the full stripe itself (any CSS image) | a 45° repeating gradient of a and b |
| `--ltc-hazard-soft-size` | how tall the soft stripe is (under the demo's intro, a modal's top); `0` takes it away | `3px` |
| `--ltc-hazard-soft` | the soft stripe itself | the soft accent and the border colour |
| `--ltc-lamp-stop` · `-caution` · `-go` · `-off` | the lit lamps' colours | brighter than the signals, as a lamp is |
| `--ltc-lamp-glow` | how far a lit lamp glows; `0` takes the glow off | `4px` |
| `--ltc-sign-critical` · `-error` · `-warn` · `-info` · `-debug` · `-focus` | the road sign each log level leads with, in the Practice Lane's Log and in the engine's own lines | 🛑 stop · ⛔ no entry · ⚠️ warning · ℹ️ information · 🚧 work zone · 🚦 signal |

Three classes carry the accents into a page of yours: `.ltc-hazard` and `.ltc-hazard-soft` are a band of
each stripe, and
`.ltc-lamp` with `.ltc-lamp-stop`, `.ltc-lamp-caution`, `.ltc-lamp-go` or `.ltc-lamp-off` is a lamp.

The signs are the log's, not only the screens': the JS engine's DevLogger prints them
([DevLogger](dev-logger.md#levels)) and the PHP port names them (`LogicTapcraft\Logging\LogSigns`), each held to
these tokens by a test. Changing one is a change to all three, in the same release.

## Dark

The theme is light unless the page says dark on an element above the screens: `data-theme="dark"`,
or Bootstrap's `data-bs-theme="dark"`. The screens follow the page they sit in, never the browser's
setting alone, so a light page never holds a dark editor. The dark set keeps the yellow and the
stripe, darkens the surfaces, and lightens the signals to read on them.

```html
<html data-theme="dark">
```

The read-only field styles (`logictapcraft.css`, for the fields a `readonly` reaction locks) are a file of
their own with their own variables ([reactions › read-only](../reference/reactions.md)); they sit in
your forms, not in these screens.

## Blending in

Most hosts need only the accent and the stripe. A blue brand, no stripe:

```css
:root {
    --ltc-accent: #0d6efd;
    --ltc-on-accent: #fff;
    --ltc-focus: #0d6efd;
    --ltc-hazard-size: 0;
    --ltc-hazard-soft-size: 0;
    --ltc-lamp-glow: 0;
}
```

On a Bootstrap page, point the tokens at Bootstrap's own variables and the screens follow its theme,
dark mode included:

```css
:root, [data-bs-theme] {
    --ltc-page: var(--bs-body-bg);
    --ltc-surface: var(--bs-body-bg);
    --ltc-surface-soft: var(--bs-tertiary-bg);
    --ltc-surface-sunk: var(--bs-secondary-bg);
    --ltc-text: var(--bs-body-color);
    --ltc-muted: var(--bs-secondary-color);
    --ltc-border: var(--bs-border-color);
    --ltc-accent: var(--bs-primary);
    --ltc-on-accent: #fff;
    --ltc-stop: var(--bs-danger);
    --ltc-caution: var(--bs-warning-text-emphasis);
    --ltc-go: var(--bs-success);
    --ltc-info: var(--bs-info-text-emphasis);
    --ltc-hazard-size: 0;
    --ltc-hazard-soft-size: 0;
}
```

To change the look more than the tokens allow, copy `logictapcraft-theme.css` (and `editor.css` or
`demo.css`) into your own assets and change them there: they are starter code.
