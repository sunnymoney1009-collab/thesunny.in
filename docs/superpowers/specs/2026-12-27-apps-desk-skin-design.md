# Apps desk skin — design (short)

**Intent:** the owner wants every thesunny.in app to have the same first-day "engineer's desk" look as the main site: walnut, brass, leather, paper. Owner's choice (2026-12-27) is approach A: a skin stylesheet added on top of each app, with no app logic touched. GST Bill goes first, then TVIEW, HRMS, ERP and Tally Web, one at a time.

## Approaches
- **A (chosen): skin stylesheet per app.** `assets/desk.css` is linked after the app's own CSS. The same desk tokens are copied from site/css/style.css and kept equal by a test. It is fast and easy to roll back (remove one `<link>`), but it may need touch-ups in rare screens.
- B: a full per-app redesign. It looks best, but takes days per app and carries risk to the logic.
- C: inject the CSS at nginx level (sub_filter). It needs no app edits, but it is hidden, fragile with gzip, and hard to test. Rejected.

## GST Bill skin (demos/gst-bill/app)
- **Link:** `assets/desk.css?v=APP_VERSION` goes right after app.css in inc/layout.php, login.php and inc/real.php (2 pages). The invoice print/view pages (doc_view.php, view.php) do NOT get it, because invoices stay plain for printing and PDF. APP_VERSION is bumped.
- **Desk:** the body has the walnut grain (`--tex` over `--desk`). Light theme = lamp on (#5d3a1f), dark theme = lamp off (#3a2211). Panels stay paper in both themes, with `color-scheme: light`.
- **Paper:** cards, stats, top bar, dropdowns, auth card and suggestion lists use paper #f6eedb with ink text #2b2118, a soft paper border and a desk drop shadow. Inputs are sunken cream paper with a brass focus ring.
- **Brass:** primary buttons, the active nav item, the pager and the logo get the brass gradient with dark text #241903. All section accents (`body.sec-*`) become one brass/walnut family, so no blue, purple or pink is left.
- **Leather:**
  - Sidebar: dark wood/leather with brass headings.
  - Dashboard: the hello banner and the stat tiles become green leather with cream text. Quick-action and send buttons become leather keys.
- **Charts:** bars are brass; the current month is darker.
- **Text on wood:** the footer and any loose text directly on the desk become cream.
- **Print:** an `@media print` reset gives a white background with no shadows.
- **Fonts:** headings use Playfair (copied woff2), with a Georgia fallback. Data and tables keep the system font for readability.

## Checks
- **Node test** `tests/desk-apps.test.js`: the links are present and come after app.css, they are absent on the print pages, the tokens equal the site's, the print reset exists, the font file exists, and none of the old blue/purple accents are left in the skin's section mapping.
- **Existing tests:** the GST PHP suite (`sh tests/gst/run.sh`) stays green.
- **Screenshots:** the skin is injected into the live bill.thesunny.in demo through Chrome (no server change) for dashboard, list, editor, login, phone and dark theme. Fix anything unreadable.
- **Deploy:** back up first, as with the other apps (bill + gst share the code). Then run live checks.

## Left to the builder
The exact shadow and texture values, and the touch-ups found in screenshots.
