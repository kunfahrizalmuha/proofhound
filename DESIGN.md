---
version: alpha
name: Proofhound
description: An evidence tag clipped to every number, read on a laptop or phone late at night before a trade.

colors:
  # Dark is the default theme. Light theme values are listed under "Colors" below.
  primary: "#ecd9ac"        # tag paper: the one accent (primary action, focus, citation tags)
  on-primary: "#1c180e"
  canvas: "#0a100d"
  surface-1: "#101714"
  surface-2: "#19201d"
  hairline: "#2b322f"
  hairline-strong: "#636b67" # control borders, 3.5:1 on canvas
  ink: "#edf1ef"
  body: "#d3d9d6"
  muted: "#a2aaa6"
  tag-subtle: "#352d19"
  on-tag-subtle: "#f2e3bf"
  success: "#5ecd97"
  warning: "#fead56"
  error: "#fb605c"
  info: "#79bee6"
  up: "#5fce8c"
  down: "#f97165"

typography:
  display-lg:  { fontFamily: "Archivo", fontSize: 60px, fontWeight: 760, lineHeight: 1.02, letterSpacing: -0.02em, fontVariation: "wdth 82" }
  headline-lg: { fontFamily: "Archivo", fontSize: 28px, fontWeight: 720, lineHeight: 1.15, letterSpacing: -0.01em, fontVariation: "wdth 86" }
  headline-md: { fontFamily: "Archivo", fontSize: 20px, fontWeight: 680, lineHeight: 1.3, fontVariation: "wdth 90" }
  title-md:    { fontFamily: "Archivo", fontSize: 18px, fontWeight: 620, lineHeight: 1.33 }
  body-lg:     { fontFamily: "Archivo", fontSize: 18px, fontWeight: 400, lineHeight: 1.55 }
  body-md:     { fontFamily: "Archivo", fontSize: 16px, fontWeight: 400, lineHeight: 1.5 }
  body-sm:     { fontFamily: "Archivo", fontSize: 14px, fontWeight: 400, lineHeight: 1.43 }
  label-md:    { fontFamily: "Archivo", fontSize: 13px, fontWeight: 560, lineHeight: 1.23 }
  caption:     { fontFamily: "Archivo", fontSize: 12px, fontWeight: 450, lineHeight: 1.33 }
  number-md:   { fontFamily: "Archivo", fontSize: 14px, fontWeight: 520, lineHeight: 1.2, fontFeature: "tnum" }
  mono-sm:     { fontFamily: "Martian Mono", fontSize: 12px, fontWeight: 420, lineHeight: 1.4, fontVariation: "wdth 87" }

spacing:
  xs: 4px
  sm: 8px
  md: 16px
  lg: 24px
  xl: 32px
  2xl: 48px
  section: 96px

rounded:
  none: 0px
  sm: 4px
  md: 6px
  lg: 8px
  full: 9999px

components:
  button-primary:          { backgroundColor: "{colors.primary}", textColor: "{colors.on-primary}", typography: "{typography.label-md}", rounded: "{rounded.md}", padding: "0 16px", height: 44px }
  button-primary-hover:    { backgroundColor: "#e0cc9b" }
  button-primary-disabled: { backgroundColor: "{colors.surface-2}", textColor: "{colors.muted}" }
  button-secondary:        { backgroundColor: "transparent", textColor: "{colors.ink}", border: "1px solid {colors.hairline-strong}", rounded: "{rounded.md}" }
  input:                   { backgroundColor: "{colors.surface-1}", textColor: "{colors.ink}", border: "1px solid {colors.hairline-strong}", rounded: "{rounded.md}", padding: "0 14px", height: 52px }
  panel:                   { backgroundColor: "{colors.surface-1}", border: "1px solid {colors.hairline}", rounded: "{rounded.lg}", padding: "{spacing.lg}" }
  cite-tag:                { backgroundColor: "{colors.tag-subtle}", textColor: "{colors.on-tag-subtle}", typography: "{typography.mono-sm}", rounded: "{rounded.sm}" }
---

# Proofhound

## Overview
Reading this as: an operating tool for Solana traders, researchers and DAO treasurers, used in short bursts (a ticker
lands in a group chat, they check it before buying) and as a background watcher, in a precise and quiet language,
anchored to two real objects: the forensic evidence tag and the auditor's workpaper, where every figure carries a mark
that says where it was traced.

Mode: Persuade only on the home hero; everything else is Operate (reports, new tokens, wallet scans, receipts).
Polarity: dark by default (scene: a laptop or phone at night, next to a chart), with a composed light theme.
Density: balanced on the home page, dense in reports and tables.
Must never feel like: a casino, a neon trading terminal, a chatbot with a gradient, or a template dashboard.

Signature: the **evidence tag**. Every figure the agent writes carries a small tag-paper chip (`E7`) with a punched
hole on its left edge. Tapping it opens an evidence slip: label, value, endpoint, JSON path, fetch time and a link to
the raw response. The tag is the only place the accent appears inside prose.

Thesis: every number has a receipt. The category default this refuses: an AI chat bubble that states numbers with no
source.

## Colors
Strategy: Restrained. Tinted neutrals (hue 165, chroma 0.010, a whisper of green eyeshade) plus one accent, the tag
paper (#ecd9ac dark / graphite #1b2420 fill on light).

- `primary` appears only on: the one filled button per view, focus rings, citation tags, the current nav item bar.
- Status colors (success/warning/error/info) are never the accent hue. Warning (#fead56) is more saturated and more
  orange than tag paper, and always ships with an icon and a word (Pass, Caution, Fail, Unknown).
- Price direction uses `up`/`down` plus a sign and a triangle glyph. Zero change is `muted`.
- Light theme: canvas #f8fbf9, surface-1 #f1f5f3, surface-2 #e6ece9, hairline #d0d6d3, hairline-strong #7b827f,
  ink #131a17, body #2b322f, muted #555d59, primary fill #1b2420 / on-primary #f7f9f8, tag-subtle #f4e7c6 /
  on-tag-subtle #503c17, focus #845a0f, success #00774b, warning #a45e00, error #be222a, info #136b94,
  up #007840, down #c22826.
- Checked pairs (WCAG): dark ink/canvas 16.9, muted/surface-2 7.0, on-primary/primary 12.7, fail/surface-1 6.0,
  control border 3.5. Light muted/surface-2 5.7, warning/surface-1 4.6, control border 3.8.

## Typography
- Archivo (variable, wght 100-900, wdth 62-125, OFL), self-hosted latin subset, one file. Display and headings use
  the semi-condensed width (wdth 82-90), like a printed evidence label; body and UI use normal width.
- Martian Mono (variable, OFL) only for evidence IDs, addresses, signatures, hashes and JSON. Never for decoration.
- `font-variant-numeric: tabular-nums` on every table, figure, price and counter (Archivo ships `tnum`).
- Weights: 400 body, 560 labels, 620-760 headings. Body never under 16px; tables 14px; nothing under 12px.
- Scale ratio 1.2 in the product, fixed rem. Only the home h1 is fluid: clamp(2.25rem, 1.3rem + 3.4vw, 3.75rem).
- Prose measure 68ch max. `text-wrap: balance` on headings, `pretty` on paragraphs. Sentence case everywhere.

## Layout
- Container 1240px max for pages, 760px for report prose. Side gutter 16px phone, 24px tablet, 40px desktop.
- 12-column grid at >=1024px. Home hero splits 7/5 (ask form left, latest real report right). Reports split 8/4
  (memo left, scorecard and receipt right, sticky on desktop).
- Rhythm: label to field 8, field to field 16, group to group 32-48, section to section 96 desktop / 64 phone.
- Tables over cards: lists of pools, holdings and checks are rows with 1px dividers. Cards only for the hero report
  excerpt and the evidence slip.

## Elevation & Depth
Flat with hairlines. Panels are surface-1 plus a 1px hairline. Only overlays get shadow:
`0 16px 40px -8px rgb(0 0 0 / .55), 0 4px 10px -2px rgb(0 0 0 / .35)` (dark) and
`0 16px 40px -8px rgb(19 26 23 / .18), 0 4px 8px -2px rgb(19 26 23 / .08)` (light).

## Shapes
Sharp policy: 4px chips and tags, 6px buttons and inputs, 8px panels and overlays. Status dots only use `full`.
Icons: Lucide, 1.75 stroke, 16/20/24 sizes, `currentColor`.

## Components
- Buttons: one filled primary per view, secondary outlined, tertiary text link. Heights 44 (touch) / 36 (dense
  rows). Loading keeps the label width, swaps the leading icon for a spinner and names the operation.
- Ask field: 52px tall, 16px+ text so iOS never zooms, visible label, example queries as real buttons below it.
- Citation tag: inline-flex, mono 12px, tag-subtle background, 4px radius, a 4px punched hole drawn with a
  radial gradient on the left. Hover and focus raise it to the primary fill. Minimum hit area 24px via padding.
- Evidence slip: popover anchored to the tag on desktop, bottom sheet on phones. Esc and outside tap close it and
  focus returns to the tag.
- Check row: status word + icon + one-line reason + evidence tags. Never color alone.
- Live trace: an ordered list of real steps (resolve, fetch, cross-check, score, write, verify, anchor) with a
  spinner, elapsed time, then a check or a cross. It is a real sequence, so numbering is honest.
- Loading: a 2px top progress bar on every request, skeleton rows that match the final layout, and words that
  name the operation ("Fetching top holders from CoinGecko..." written with a real ellipsis character).
- Empty and error states name what happened and the next action.

## Do's and Don'ts
- Do put a citation tag on every number the agent writes, or do not print the number.
- Do show "Data by CoinGecko API" next to every block that shows CoinGecko data.
- Do show the fetch time and cache age of data.
- Don't use gradients, glow, glass, orbs or background grids.
- Don't use eyebrows above headings, one accented headline word, or decorative numbering.
- Don't show a status by color alone; never color zero change green.
- Don't invent stats, testimonials or logos. Counters on the home page come from the database.
- No em dashes in UI copy.

## Motion
- Tokens: fast 120ms, base 160ms, overlay 220ms, exit 140ms. Easing `cubic-bezier(.2,.8,.2,1)` for UI,
  `cubic-bezier(.16,1,.3,1)` for overlays arriving.
- Animate transform and opacity only. Spinners, the progress bar and skeleton shimmers (text lines and token logos
  that have not loaded yet) are the only loops, and they stop when the work ends or the picture arrives.
- Arrivals: pages cross-fade into each other (header and tab bar stay put), overlays pop in, the evidence slip
  slides up as a sheet on phones, new run steps rise in and settle their icon when done, rows a script fills
  in arrive 35ms apart the first time only. Taps press in slightly (scale .97 or less).
- The one authored moment: when a memo finishes, its citation tags appear in reading order (40ms apart, capped at
  320ms total).
- `prefers-reduced-motion: reduce`: no movement; tags appear at once; spinners become a static "working" glyph
  with the elapsed timer still counting.

## Responsive Behavior
- 375: single column, bottom tab bar (five main features, short names from docs/VOCABULARY.md) with safe-area padding, tables
  reflow to labelled rows, evidence slip becomes a bottom sheet, primary actions full width.
- 768: two columns where content pairs (scorecard beside checks), top nav returns, tab bar hides.
- 1024+: 12-column grid, report sidebar sticky, hero 7/5 split.
- 1440: content capped at 1240px; prose capped at 68ch.
