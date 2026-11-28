# UI preview harness

Local tooling for working on the interface without a PHP/MySQL stack.
Nothing here is part of the installed product — delete the folder before
packaging if that matters.

## Run it

```sh
node server.js          # serves the whole project on :8787
```

Then open:

| URL | What it shows |
|---|---|
| `/tools/ui-preview/index.html` | admin shell + main dashboard |
| `/tools/ui-preview/users.html` | admin shell + customer list |
| `/tools/ui-preview/portal.html` | customer portal (rebuilt from the real files) |
| `/tools/ui-preview/portal-dark.html` | the same, dark |
| `/tools/ui-preview/login.html` | customer login |
| `/tools/ui-preview/cashdesk.html` | cashdesk (rebuilt from the real files) |
| `/tools/ui-preview/cashdesk-login.html` | cashdesk login |
| `/tools/ui-preview/mobile.html` | 420px phone frame |

## Scripts

| Script | What it does |
|---|---|
| `token-map.js` | the shared legacy-hex → `--ds-*` semantic map |
| `sweep-tokens.js` | rewrites the hard-coded colours in page `<style>` blocks to tokens. `--dry` to preview the count. |
| `sweep-inline.js` | the same for inline `style="…"` attributes — the last place colour was written straight into markup |
| `sweep-legacy-vars.js` | maps the old slate palette (`var(--border-color)`, `var(--text-muted)`…) onto the design system |
| `verify-sweep.js` | every token a page references must exist; no broken style blocks |
| `verify-inline.js` | compares against a backup: nothing outside a style attribute or a `<style>` block may have changed |
| `verify-php.js` | compares swept files against a backup: PHP tags and markup must be untouched |
| `audit-remaining.js` | what is still hard-coded, and where the theme layer overrides a page's own rule |
| `audit-ink.js` | rules that pair inverted ink with a light-able surface (a sweep hazard) |
| `tokenise-portal.js` | the customer portal stylesheet → tokens |
| `tokenise-portal-php.js` | the portal's PHP-level stylesheets → tokens |
| `diff-finance.js` | the two copies of each finance page, compared |
| `port-finance-nav.js` | moves the finance sub-navigation into the live finance pages |
| `resolve-theme.js` | resolves a surface's colours in both themes, without a browser |
| `check-dark-literals.js` | literal colours a surface still carries, and whether they sit on a permanently-dark background |
| `check-wiring.js` | every configurable switch traced to the place that honours it |
| `check-php-structure.js` | PHP tag / if-endif / brace balance for hand-edited files |
| `check-proration.js` | the plan-change proration formula driven through its edge cases |
| `make-preview.js` | renders any admin page as static HTML with the real stylesheets |
| `make-portal-preview.js` | rebuilds the portal preview from the real source files |
| `make-cashdesk-preview.js` | rebuilds the cashdesk preview from the real source files |
| `contact-sheet.js` | many pages side by side, for checking a whole area at once |
| `analyze-hex.js` / `analyze-palettes.js` / `analyze-rgba.js` | where the hard-coded colours are and what they mean |

## A note on the previews

A page's body is often built inside PHP, so a preview shows the static
markup with the PHP expressions stubbed out. It is enough to judge colour,
spacing and hierarchy — not enough to judge data-dependent behaviour.
