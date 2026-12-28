# thesunny.in — skeuomorphic ("asli cheez jaisa") look

Owner request, 2026-12-27: "Skeuomorphism (asli cheez jaisa) puri web site and aage jo bhi add ho sb
Skeuomorphism hi ho." The owner approved the design below ("haa").

## Intent
Every part of thesunny.in should look and feel like a real, physical object: buttons that stick out and
press in, cards like real card or paper, form fields cut into the surface. It should feel premium and
trustworthy. This is a **standing rule**: every page or feature added later uses the same look.

## Scope
- **Now:** every page of the main site, which all share `site/css/style.css`. That covers the home,
  about, services, experience, projects, the `/p/<slug>` pages, plans, contact, blog, legal, login,
  signup, verify, forgot, reset, desk, admin and marketing-agent pages, plus `api/tpl/shell.html`
  through build.js.
- **Later (not in this change):** the apps (gst, hr, receivables/TVIEW, bill, erp, tally-web) each have
  their own styles. Each one will be a separate change.

## Look (as approved)
- **Brand colours stay:** navy #0B1B3F, electric blue #1E6BFF, purple #7C5CFF, white. Both the dark and
  light themes stay.
- **Materials:**
  - Dark theme: brushed metal / dark leather feel (fine grain texture, stitched or bevelled edges).
  - Light theme: paper and wood feel (paper grain, warm light).
  - Textures are pure CSS gradients, with no image downloads, so speed is kept.
- **Buttons:** raised, with light from the top. On click they press in (inset shadow, move down). Primary
  and CTA buttons look like glossy physical keys in brand blue/purple.
- **Cards:** real card or paper with a slight texture, a bevelled bright edge and a real drop shadow.
  Hover lifts the card, click presses it.
- **Form fields:** sunken into the surface (inset shadow). Checkboxes and radios look like real
  toggles/knobs.
- **Plans:** each plan looks like a price-tag/ticket (notched edge, perforated line).
- **Desk:** app cards look like shiny app-icon tiles.
- **Header and footer:** solid material panels (a metal/leather strip), not see-through glass.
  `.glass` stays as a class name but becomes a solid material surface.
- **Small pieces:** badges/chips become little enamel pins/labels, meters become real gauges with a
  glass tube, and the timeline becomes a rail with rivets.

## Must not change
- Every page, link, form, button, login option and id. JS hooks are unchanged.
- The mobile-first layout and breakpoints (640/900/1100), no-JS fallbacks, reduced motion and print.
- Text contrast of at least 4.5:1 in both themes. This is already tested.
- Only the Inter font.
- The old desk-theme class names stay banned (`brass|leather|screw|plaque|folder|gauge|keycap|envelope-cta|wax`).
  New class names must avoid these words. Materials are done through existing classes and tokens.

## Approaches
1. **Restyle `style.css` in place: tokens plus components (chosen).** One file and one cache-bust. Every
   page, and every future page built from these classes, gets the look automatically.
2. Put a separate `skeuo.css` on top. Rejected: two sources of truth, and new work could miss it.
3. Bring back the old walnut/brass desk theme from git. Rejected: it drops the brand colours the owner
   chose on 2026-12-25 and approved again now.

## Left to the builder
Exact gradients and shadows; texture strength (subtle, readable first); how far the plan-ticket notch
goes using only CSS; the `?v=` bump; and the screenshots to check both themes on phone and desktop.

## Done when
- `node --test tests/*.test.js` and `sh tests/run.sh` are green, with css tests updated for any new tokens.
- Screenshots of home, plans, login, desk and admin in dark and light at 390px and 1280px look like real
  objects, and nothing is broken or unreadable.
- Deployed to Oracle (`/opt/thesunny/www`) with a backup first. Live pages check out.
