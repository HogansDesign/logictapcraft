<!-- audience: adopter · depth: guide -->
<!-- summary: The palette and its tokens: the look of every screen the package ships, and blending it into yours -->
# Theming

_Last updated: 2026-12-12 13:27:33 CST_

Every screen the package ships (the Rule Editor, the Practice Lane, the demo and its form) takes its
colours from one file, the package's `public/css/switchcraft-theme.css` (served at
`/switchcraft/css/switchcraft-theme.css`). It is starter code: link it as it is, set a few of its tokens to
match your own pages, or replace it. The engine reads none of it.

```text
switchcraft-theme.css
├── 1. the palette     the colours: charcoal, concrete, the sign's yellow, the signals (red, amber, green), blue, purple, six source colours
├── 2. the tokens      what each colour is for: --sc-text, --sc-surface, --sc-accent, --sc-stop, …   ◄ the stylesheets read only these
└── 3. the accents     the hazard stripe (--sc-hazard), the signal lamps (--sc-lamp-*) and the log's road signs (--sc-sign-*)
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
| Passed, stopped, warned | the signals: `--sc-go`, `--sc-stop`, `--sc-caution` |
| Information, a link | the guide sign's blue, `--sc-info` |
| Where a value comes from (the demo's form, page and sources, as pills, chips and field labels) | one source colour each, `--sc-source-1` … `-6` |

Every text colour on its background meets WCAG AA (4.5:1 or more) in both the light and the dark set.
Every token a stylesheet reads is the theme's, and the editor's and the demo's stylesheets hold no
colour of their own; the demo's sources use the source tokens too.

## The tokens

Set any of these on `:root`, or on an element that holds the screens, in a stylesheet linked after the
theme.

| Token | What it colours | Light |
|---|---|---|
| `--sc-page` | behind the cards | concrete `#f3f2ee` |
| `--sc-surface` | a card, a field, a modal | paper `#fdfcfa` |
| `--sc-surface-soft` | a panel inside one | concrete `#f3f2ee` |
| `--sc-surface-sunk` | code, a tag | concrete `#e9e7e1` |
| `--sc-text` · `--sc-muted` | text · secondary text | charcoal `#2b2d31` · `#62656b` |
| `--sc-border` · `--sc-border-strong` | lines · a line that should show | `#e0ded8` · `#b8b9b6` |
| `--sc-field-edge` | the edge of a field and an off switch's track: keep it at 3:1 or more on every surface, light and dark, so a control can be told from its background | `#808388` |
| `--sc-accent` · `--sc-on-accent` | the brand: the main button, focus, a moved rule's mark · text on it | yellow `#f2c94c` · charcoal |
| `--sc-accent-soft` · `--sc-accent-ink` | a soft accent background · text on it | `#fbf1d2` · `#5c4a12` |
| `--sc-strong` · `--sc-on-strong` | a dark mark: a step's number · text on it | charcoal · paper |
| `--sc-stop`, `-soft`, `-ink`, `--sc-on-stop` | a refusal, a restriction, a delete | red `#b23f33` |
| `--sc-caution`, `-soft`, `-ink` | a warning | amber `#8e5d0b` |
| `--sc-go`, `-soft`, `-ink` | passed, switched on | green `#2e7552` |
| `--sc-info`, `-soft`, `-ink` | information, a link | blue `#36689e` |
| `--sc-source-1` … `-6` | where a value comes from: one per source, quiet beside the signals | slate blue `#466a90`, slate `#5f6670`, sage `#3b7163`, heather `#6b6194`, clay `#9a5a42`, olive `#66703a` |
| `--sc-off` | switched off | `#b8b9b6` |
| `--sc-focus` | the focus ring | the accent |
| `--sc-backdrop` · `--sc-shadow` | behind a modal · a raised card | |
| `--sc-font` · `--sc-font-mono` · `--sc-radius` | the demo's font · code · corners | system fonts · 6px |

The editor and the Practice Lane use the host page's font; the demo, a page of its own, uses
`--sc-font`. Every font size is in `rem`, so the screens grow with the reader's own text size and zoom; keep
any size you add in `rem` too ([accessibility](accessibility.md)).

| Accent token | What it does | Default |
|---|---|---|
| `--sc-hazard-size` | how tall the full stripe is (the loudest caution, and a host's own `.sc-hazard`); `0` takes it away | `6px` |
| `--sc-hazard-a` · `--sc-hazard-b` | the full stripe's two colours | yellow · charcoal |
| `--sc-hazard` | the full stripe itself (any CSS image) | a 45° repeating gradient of a and b |
| `--sc-hazard-soft-size` | how tall the soft stripe is (under the demo's intro, a modal's top); `0` takes it away | `3px` |
| `--sc-hazard-soft` | the soft stripe itself | the soft accent and the border colour |
| `--sc-lamp-stop` · `-caution` · `-go` · `-off` | the lit lamps' colours | brighter than the signals, as a lamp is |
| `--sc-lamp-glow` | how far a lit lamp glows; `0` takes the glow off | `4px` |
| `--sc-sign-critical` · `-error` · `-warn` · `-info` · `-debug` · `-focus` | the road sign each log level leads with, in the Practice Lane's Log and in the engine's own lines | 🛑 stop · ⛔ no entry · ⚠️ warning · ℹ️ information · 🚧 work zone · 🚦 signal |

Three classes carry the accents into a page of yours: `.sc-hazard` and `.sc-hazard-soft` are a band of
each stripe, and
`.sc-lamp` with `.sc-lamp-stop`, `.sc-lamp-caution`, `.sc-lamp-go` or `.sc-lamp-off` is a lamp.

The signs are the log's, not only the screens': the JS engine's DevLogger prints them
([DevLogger](dev-logger.md#levels)) and the PHP port names them (`SwitchCraft\Logging\LogSigns`), each held to
these tokens by a test. Changing one is a change to all three, in the same release.

## Dark

The theme is light unless the page says dark on an element above the screens: `data-theme="dark"`,
or Bootstrap's `data-bs-theme="dark"`. The screens follow the page they sit in, never the browser's
setting alone, so a light page never holds a dark editor. The dark set keeps the yellow and the
stripe, darkens the surfaces, and lightens the signals to read on them.

```html
<html data-theme="dark">
```

The read-only field styles (`switchcraft.css`, for the fields a `readonly` reaction locks) are a file of
their own with their own variables ([reactions › read-only](../reference/reactions.md)); they sit in
your forms, not in these screens.

## Blending in

Most hosts need only the accent and the stripe. A blue brand, no stripe:

```css
:root {
    --sc-accent: #0d6efd;
    --sc-on-accent: #fff;
    --sc-focus: #0d6efd;
    --sc-hazard-size: 0;
    --sc-hazard-soft-size: 0;
    --sc-lamp-glow: 0;
}
```

On a Bootstrap page, point the tokens at Bootstrap's own variables and the screens follow its theme,
dark mode included:

```css
:root, [data-bs-theme] {
    --sc-page: var(--bs-body-bg);
    --sc-surface: var(--bs-body-bg);
    --sc-surface-soft: var(--bs-tertiary-bg);
    --sc-surface-sunk: var(--bs-secondary-bg);
    --sc-text: var(--bs-body-color);
    --sc-muted: var(--bs-secondary-color);
    --sc-border: var(--bs-border-color);
    --sc-accent: var(--bs-primary);
    --sc-on-accent: #fff;
    --sc-stop: var(--bs-danger);
    --sc-caution: var(--bs-warning-text-emphasis);
    --sc-go: var(--bs-success);
    --sc-info: var(--bs-info-text-emphasis);
    --sc-hazard-size: 0;
    --sc-hazard-soft-size: 0;
}
```

To change the look more than the tokens allow, copy `switchcraft-theme.css` (and `editor.css` or
`demo.css`) into your own assets and change them there: they are starter code.
