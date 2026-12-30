# thesunny.in — back to the first-day "engineer's desk" look

Owner, 2026-12-27: "Skeuomorphism set ho thesunny.in apne pehle din jesa thaa ussss colour or Skeuomorphism set ke sath" — approved design ("haa").

## Intent
Bring back the first-day look (git 9c05947): walnut desk, brass plates and buttons, green leather, cork board
with pinned index cards, manila folders, analog gauges, CRT monitor, letter paper + wax seal, desk-lamp switch —
on today's site, so every newer page (desk, plans, signup/login, admin, projects, blog) keeps working. This
replaces the navy/blue look of 2026-12-25 and the v19 navy skeuo skin. Standing rule: all new pages use this look.

## Look
- Every page: walnut desk background; dark-wood header with a brass "SUNNY KUMAR" nameplate; menu = push-button
  keys with LED (green = current page); theme toggle = brass wall lamp switch (light = lamp on, warm glow;
  dark = lamp off, dimmer desk). Fonts: Playfair Display (headings, gold foil on wood), Special Elite (typewriter
  labels), Inter (body).
- Paper surfaces (cards, panels, forms, plans, blog, legal, admin): ivory paper with ink text.
- Leather (green, stitched): hero text panel, desk app tiles, cookie notice.
- Buttons: primary/CTA = brass; others = dark leather keys; all press in.
- Home: hero on leather + photo in brass frame with hanging ID badge; skills = analog gauges; services = index
  cards pinned on a cork board; software = manila folders; "How I work" = CRT terminal; closing CTA = envelope
  with wax seal. Services page cards on cork too. Section labels = brass plaques.
- Admin stays plain: paper + wood colours only, no heavy decoration.

## Must not change
All pages, links, ids, JS hooks, forms, login options and data; mobile layout; no-JS and reduced-motion
fallbacks; text contrast >= 4.5:1. No images added (CSS + existing fonts only).

## Approaches
1. **Desk skin over today's markup + home-page pieces back (chosen):** palette via the existing tokens, a desk
   layer in style.css, small markup changes in build.js for the home signature pieces. All features keep working.
2. Restore the first-day files: rejected — loses desk, plans, SSO, admin, blog and the projects catalogue.
3. Palette only, no signature pieces: rejected — the owner asked for the first-day look itself.
