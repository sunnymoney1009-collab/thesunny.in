# thesunny.in Skeuomorphic Look Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every page of the main site looks like a set of real, physical objects, while keeping the brand colours, both themes, all content and all behaviour.

**Architecture:** Restyle `site/css/style.css` in place. New material tokens go in both themes; the existing component classes (`.btn`, `.card-3d`, `.form`, `.plan`, `.desk-card` and the others) get real-object styling. No HTML or JS hooks change. The cache-bust goes from `?v=18` to `?v=19`, and the site is deployed as a static tar to `/opt/thesunny/www`.

**Tech Stack:** Plain CSS (gradients only, no images); node:test (`tests/css.test.js`, `tests/site.test.js`); PHP test runner (`sh tests/run.sh`); headless Chrome for screenshots.

**Spec:** `docs/superpowers/specs/2026-12-27-skeuomorphic-site-design.md`

## Global Constraints

- Brand colours stay: navy #0B1B3F, electric blue #1E6BFF, purple #7C5CFF, white. Both the dark and the light theme stay.
- Dark theme feels like brushed metal or dark leather. Light theme feels like paper and wood. Textures are CSS gradients only, with no image or font downloads.
- Only the Inter font. These class-name words stay banned: `brass|leather|screw|plaque|folder|gauge|keycap|envelope-cta|wax` (see the test `old skeuomorphic classes gone`).
- No HTML id, class used by JS, link, form or button changes. JS files are untouched except the `?v=` bump.
- Text contrast (`--text`, `--text-soft` on `--bg`) is at least 4.5:1 in both themes.
- Keep the no-JS theme blocks identical to the dark/light blocks, the `@supports not (backdrop-filter…)` block, the reduced-motion and print rules, and the breakpoints 640/900/1100.
- Deploy only after a backup; never delete `/opt/thesunny/www` (it is bind-mounted, so extract over it).

## Review Focus

1. Long text on textured cards (blog, legal, project pages): the texture must not lower readability. Keep the texture alpha small and check `.prose` on the screenshots.
2. The phone menu drawer and the cookie notice now use solid materials: they must stay above content (z-index 50/60/70) and keep scrolling.
3. Disabled buttons (`.btn:disabled`, OTP resend) must not look pressable. Pin this with a css test (Task 2).
4. Admin tables and the many inputs in `.admin-panel` must stay compact: the sunken style must not grow their height past 38px. Pin this with a css test (Task 2).
5. Reduced motion: the press and lift transforms must stay off under `prefers-reduced-motion`. This is already tested; keep the rule covering `.plan` and `.desk-card`.

---

### Task 1: Material tokens in both themes

**Files:**
- Modify: `site/css/style.css` (the tokens section, lines 13–112: dark, light, no-JS dark, media light)
- Test: `tests/css.test.js`

**Interfaces:**
- Produces these custom properties, defined in all four theme blocks, for Task 2:
  - `--tex`: the surface grain, a background-image layer list;
  - `--bevel`: an inset light/dark edge, as a box-shadow list;
  - `--press`: the inset shadow of a pressed control;
  - `--sunken`: the inset shadow of a field cut into the surface;
  - `--metal`: the header/footer strip background;
  - `--key-blue`: the glossy primary key background.

- [ ] **Step 1: Write the failing test.** In `tests/css.test.js`, add to the existing test `semantic tokens defined in both themes` the keys `'--tex', '--bevel', '--press', '--sunken', '--metal', '--key-blue'`. Add a new test:
  ```js
  test('material tokens use no images', () => {
    for (const t of ['dark', 'light']) for (const k of ['--tex', '--metal', '--key-blue']) assert.doesNotMatch(vars(t)[k], /url\(/, `${t} ${k}`);
  });
  ```
- [ ] **Step 2: Check that it fails.** Run `node --test tests/css.test.js`. Expected: FAIL, `dark --tex`.
- [ ] **Step 3: Add the six tokens.**
  - Dark: brushed metal / dark leather. Use fine repeating-linear-gradient grain at alpha ≤ .04 over the navy surfaces.
  - Light: paper grain plus a warm wood tone. Paper fibre at alpha ≤ .035; `--metal` is a light wood or brushed-steel strip.
  - Copy the same values into the no-JS dark block and the media-light block, so the existing equality test stays green.
  - Raise `--shadow-1` and `--shadow-2` into real drop shadows: a tight contact shadow plus a soft long shadow.
- [ ] **Step 4: Check that it passes.** Run `node --test tests/css.test.js`. Expected: all PASS, including both contrast tests.
- [ ] **Step 5: Commit.** `git commit -m "skeuo: material tokens in both themes" -- site/css/style.css tests/css.test.js`

### Task 2: Components as real objects

**Files:**
- Modify: `site/css/style.css`. This covers surfaces, buttons, small pieces, forms, header/nav, footer, cookie, page pieces, desk/plans/admin and reduced motion.
- Test: `tests/css.test.js`

**Interfaces:**
- Consumes: `--tex`, `--bevel`, `--press`, `--sunken`, `--metal`, `--key-blue` from Task 1.
- Produces: no new class names. The look changes only through the existing selectors.

- [ ] **Step 1: Write the failing tests** in `tests/css.test.js`. `rule(sel)` returns the declarations of the first rule whose selector list equals `sel`; add this small helper next to `block` if one does not exist.
  ```js
  test('buttons press in', () => { assert.match(rule('.btn:active'), /var\(--press\)/); assert.match(rule('.btn'), /var\(--bevel\)/); });
  test('disabled buttons do not look pressable', () => assert.match(rule('.btn:disabled,.btn[aria-disabled="true"]'), /box-shadow:\s*none/));
  test('cards are textured objects', () => { assert.match(rule('.card-3d'), /var\(--tex\)/); assert.match(rule('.card'), /var\(--tex\)/); });
  test('fields are sunken', () => assert.match(rule('.form input,.form select,.form textarea'), /var\(--sunken\)/));
  test('admin inputs stay compact', () => assert.match(rule('.admin-panel input:not([type="checkbox"]),.admin-panel select'), /min-height:38px/));
  test('header and footer are solid material', () => { for (const s of ['.site-header', '.site-footer']) { assert.match(rule(s), /var\(--metal\)/); assert.doesNotMatch(rule(s), /backdrop-filter/); } });
  test('plan is a ticket', () => assert.match(css, /\.plan::(before|after)\{[^}]*radial-gradient/));
  test('desk card is an app tile', () => assert.match(rule('.desk-card'), /var\(--bevel\)/));
  test('reduced motion covers plan and desk card', () => assert.match(css, /prefers-reduced-motion: reduce\)\{[\s\S]*?\.plan[\s\S]*?\.desk-card[^{]*\{[^}]*transform:none/));
  ```
- [ ] **Step 2: Check that it fails.** Run `node --test tests/css.test.js`. Expected: FAIL, `buttons press in`.
- [ ] **Step 3: Restyle the components.** Spec mapping:
  - **Buttons** (`.btn`, `-primary`, `-cta`, `-ghost`, `.theme-toggle`, `.drawer-btn`, `.admin-tabs .btn.active`):
    - raised, lit from the top, with `--bevel`;
    - `:active` uses `--press` and `translateY(2px)`;
    - primary/CTA use `--key-blue` (a glossy key, with a blue→purple CTA);
    - `:disabled` gets `box-shadow:none`.
  - **Cards** (`.card`, `.card-3d`, `.panel`, `.band`, `.hero-photo`, `.faq-item`, `.shot`): `--tex` over the surface, `--bevel` edge, the real drop shadow; hover lifts, active presses.
  - **Fields** (`.form` fields, `#ticket-form`/`#reply-form` fields, `.admin-panel` fields):
    - `--sunken`;
    - checkboxes and radios in `.form`/`.proj-form` become toggle switches with `appearance:none` and a knob drawn by `::before`, but only for `[type=checkbox]` inside `label.chk` and `.form`, keeping native semantics and keyboard focus;
    - admin keeps native boxes.
  - **Header/footer/cookie/nav drawer**: solid `--metal` with a stitched or bevelled bottom/top edge, no backdrop-filter. `.glass` becomes a solid `--tex` surface; keep the `@supports` block.
  - **Small pieces**:
    - `.badge`/`.chip`/`.eyebrow` look like enamel pins (domed gradient, rim);
    - `.meter` looks like a glass tube (inner shine);
    - `.timeline` looks like a rail with rivet dots;
    - `.step-n` and `.brand-mark` look like domed buttons.
  - **Plans**: `.plan` is a price ticket: side notches via `::before`/`::after` radial-gradient masks, and a dashed perforation above `.plan > .btn`. `.plan-price` is printed ink.
  - **Desk**: `.desk-card` is a glossy app tile (`--bevel`, top gloss, radius 18px). `.desk-ticket`, `.tmsg` and `.desk-msg.mine` are paper slips.
  - **Reduced motion**: extend the existing rule's selector list with `.plan:hover,.desk-card:hover`, and so on.
- [ ] **Step 4: Check that it passes.** Run `node --test tests/*.test.js`. Expected: all PASS.
- [ ] **Step 5: Commit.** `git commit -m "skeuo: real-object buttons, cards, fields, header, plans, desk" -- site/css/style.css tests/css.test.js`

### Task 3: Cache-bust, screenshots, full suites

**Files:**
- Modify: `build.js` (`const V = '19'`), every `site/**/*.html` with `?v=18`, `api/tpl/shell.html` (regenerated by build.js), and `tests/site.test.js` (`?v=19`, and the stale check `?v=18`).
- Create (scratch only): a headless-Chrome screenshot script in the session scratchpad.

- [ ] **Step 1: Update the tests first.** In `tests/site.test.js`, change `?v=18` → `?v=19` and the stale check `?v=17` → `?v=18`, including `/js/desk.js?v=19`. Run `node --test tests/site.test.js`. Expected: FAIL.
- [ ] **Step 2: Bump and rebuild.** Set `V = '19'` and run `node build.js`. Then replace any remaining `?v=18` in `site/` (for example blog pages from `tools/md.js`). Run `node --test tests/*.test.js` and `sh tests/run.sh`. Expected: all PASS, with the same counts as before plus the new css tests.
- [ ] **Step 3: Take screenshots.**
  - Serve locally with `php -S 127.0.0.1:<port> tests/dev-router.php` from the repo root, as e2e does.
  - Shoot home, services, plans, login, signup, a blog post, desk and admin login, in dark and light, at 390×844 and 1280×900.
  - Check each one: the real-object look is visible; text is readable on the textures; nothing overlaps; the phone drawer opens above the content; there is no sideways scroll at 390.
  - Fix anything found in `style.css`, then rerun the suites.
- [ ] **Step 4: Commit.** `git commit -m "skeuo: cache-bust v19" -- build.js site api/tpl/shell.html tests/site.test.js`

### Task 4: Deploy (owner already approved the design; backup first)

- [ ] **Step 1: Backup on Oracle.** Run `sudo tar czf /root/thesunny-www-20261227-skeuo.tgz -C /opt/thesunny/www .` (mode 600). Also back up `api/tpl/shell.html` if it changed: `cp -p /opt/thesunny/api/tpl/shell.html{,.bak-20261227-skeuo}`.
- [ ] **Step 2: Upload.**
  - Run `tar czf deploy/site.tgz -C site .`, scp it, and extract it over `/opt/thesunny/www`; never remove the directory.
  - Copy `api/tpl/shell.html` to `/opt/thesunny/api/tpl/`.
- [ ] **Step 3: Live check.**
  - Pages: thesunny.in, /plans.html, /login.html, /projects, one `/p/<slug>`, the blog index, /desk.html (redirects to login) and /admin.html return 200 and load `style.css?v=19`.
  - Headless screenshots of home and plans, dark and light, on the live site.
  - The apps (gst, hr, receivables, bill, tview) are unchanged and answer as before.
- [ ] **Step 4: Rollback, if needed.** Extract `/root/thesunny-www-20261227-skeuo.tgz` over `/opt/thesunny/www` and restore `shell.html` from its `.bak`.
- [ ] **Step 5: Record the outcome.** Update memory `thesunny-skeuomorphism.md` (scope decided: main site done, apps later) and the `thesunny-membership.md` LIVE line.
