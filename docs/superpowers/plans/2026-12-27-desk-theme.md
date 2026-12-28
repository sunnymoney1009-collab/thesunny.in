# Desk Theme Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans. Steps use checkbox (`- [ ]`) syntax.

**Goal:** thesunny.in looks like the first-day engineer's desk again on every current page.
**Architecture:** walnut/paper/brass values in the existing theme tokens; a "desk layer" appended to
`site/css/style.css` (paper-scoped variables, brass/leather/cork/folder/gauge/CRT/envelope/switch pieces);
home-page markup pieces in `build.js`; `?v=20`; static deploy to `/opt/thesunny/www`.
**Tech Stack:** CSS, node build.js, node:test, PHP test runner, headless Chrome screenshots.
**Spec:** `docs/superpowers/specs/2026-12-27-desk-theme-design.md`

## Global Constraints
- First-day colours: walnut #4a2d17/#5d3a1f/#3a2211, brass #c9a24a (hi #f3dd9a, lo #6f5419), leather #1f3d2b/#2a5139,
  paper #f6eedb/#efe3c6, ink #2b2118, wax #8f1d22, LED green #5dff8a.
- Fonts: Playfair Display, Special Elite, Inter (files already in site/fonts). No new images.
- No change to ids, JS hooks, nav items, CTA text, forms or page list. Contrast >= 4.5 (tested).

## Review Focus
1. Text colour on paper vs. on wood: every paper surface must switch to ink text (blog, legal, desk, admin, plans).
2. Phone drawer, cookie notice and lamp dim overlay must not cover or block clicks.
3. Admin tables/forms readable and compact on paper.
4. Gauges with no JS / reduced motion show the right value.
5. Light (lamp on) and dark (lamp off) both readable.

### Task 1: Tokens + desk layer (style.css, tests/css.test.js)
- [ ] Tests first: replace `old skeuomorphic classes gone` and the Inter-only font test with: Playfair + Special
  Elite @font-face present; `.cork`, `.dial`, `.needle`, `.crt`, `.envelope`, `.wax-seal`, `.lamp-dim` rules exist;
  paper surfaces set `--text:` ink inside `.card,.card-3d,.glass`. Run → FAIL.
- [ ] Walnut/paper/brass values in the four theme blocks; desk layer appended. Run css tests → PASS.
### Task 2: Home pieces + shell (build.js, tests/site.test.js)
- [ ] Tests: home has `.dial` x4, `.cork`, `.crt`, `.envelope`, `.id-badge`; head preloads playfair.woff2; theme-color #3a2211. FAIL.
- [ ] Markup in build.js; `V='20'`; rebuild; update `?v=` tests. All suites PASS.
### Task 3: Screenshots (local, both themes, phone + desktop) and fixes; final review.
### Task 4: Deploy with backup `/root/thesunny-www-20261227-desk.tgz`; live checks; memory update.
