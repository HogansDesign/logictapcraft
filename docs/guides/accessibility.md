<!-- audience: adopter, author · depth: guide -->
<!-- summary: What the shipped screens do for a screen reader and a keyboard, the few settings that keep it so, and what stays yours -->
# Accessibility

_Last updated: 2026-12-24 13:03:49 CST_

The screens the package ships (the Rule Editor, the Practice Lane, the Rule Hits report, the demo and its form) are built and tested
against WCAG 2.2 AA: every control is named for a screen reader (ARIA where the HTML alone can't say it), the
keyboard reaches everything and keeps its place when a screen redraws, what changes is said through live
regions, focus shows, colours keep their contrast, text follows the reader's own size, and motion stops when the
system asks. Each screen's page says what it does in its own row or paragraph:
[Rule Manager](rule-manager.md#the-editor-as-shipped), [the Practice Lane](practice-lane.md),
[reactions](../reference/reactions.md#read-only); the demo says what it shows a screen reader as it runs.

## What keeps it so

| When you… | Keep |
|---|---|
| Mount the editor, the lane or the [Rule Hits report](rule-hits.md#the-report) as your page's main content | `heading: 1`, so its title is the page's heading ([Rule Manager › Options](rule-manager.md#the-editor-as-shipped), [the Practice Lane](practice-lane.md#mounting-it)) |
| Set the theme's tokens | text at 4.5:1 on its background, and `--ltc-field-edge` at 3:1 ([theming](theming.md)) |
| Use reactions that show or hide part of your page | a live region that says what changed, in your words ([reactions](../reference/reactions.md#read-only)) |
| Alter the starter code | every control's name, the live regions and the focus handling it already has |
| Write a rule's messages | plain words: a screen reader reads them aloud as written ([writing rules](rule-authoring.md)) |

## What stays yours

The package gives you screens that start accessible; it does not make your site accessible, and it takes on no
responsibility for whether it is. Conformance is judged page by page, as you deploy them: your host page, your
theme, the starter code as you alter it, the words your rules show, any `script` reaction, and your own
pages' reactions are yours to test, with a screen reader and a keyboard, at 200% zoom, before you rely on them.
