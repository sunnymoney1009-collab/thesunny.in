# thesunny.in — Projects showcase + Signup, 90-day trial, Plans, Admin

Date: 2026-12-20 · Status: approved in chat (owner said "yes" to the design) · Site: https://thesunny.in (Oracle server, /opt/thesunny)

## Intent / why
Sunny wants to sell his own work as products. Visitors see every project on thesunny.in, sign up, try the
projects free for 90 days, and then pay for a plan. Sunny manages plans and users himself from an admin page.

## Goals
- Projects page lists all projects as cards (screenshot, what it does, status, "Try free" / "Case study").
- Signup / login with email verification; signup starts a 90-day free trial automatically.
- Logged-in member area ("My desk"): trial days left, current plan, buttons to open each project demo.
- Each demo is a **separate demo copy with sample data**, opened from thesunny.in only by members whose
  trial/plan is active and whose plan includes that project.
- Plans after trial (e.g. Monthly / Yearly), each with price, duration in days and included projects.
- Online payment via Razorpay (when keys exist); admin can also mark a payment manually (cash/UPI/bank).
- Admin page: plans (create / edit / disable), users (search, status, expiry, extend trial, change plan,
  block), payments list, settings (trial length default 90, Razorpay keys).
- Reminder emails from info@thesunny.in: trial/plan ends in 7 days and 1 day, and on expiry.

## Non-goals (this phase)
- Turning any project into a real multi-tenant product where a customer keeps their own live business data.
- Mobile apps, coupons, GST invoices for subscriptions (can come later).

## Anti-goals (failure even if it "works")
- **Any real company data reachable by a member.** Endolite systems (the LIVE EndoSmart ERP and its data, the LIVE HRMS/payroll on 114, TVIEW
  receivables, Tally backups, remote portal for 114) are shown only as case studies — never live access,
  never real data in a demo.
- Passwords, payment keys or session secrets in the web root, the frontend, or chat.
- Breaking the existing site look (skeuomorphic desk theme), speed or the contact form.

## Constraints
- Existing stack: static pages built by `D:\thesunny.in\build.js` + nginx container `thesunny-web` +
  php-fpm 8.3 container `thesunny-php` (has PDO, pdo_sqlite, curl, openssl). nginx has auth_request.
- Mail goes through internal postfix-mailcow:25 like `send.php`.
- Server changes need the owner's go-ahead per deploy (standing rule); backups before each deploy.
- Hinglish UI copy is fine for the member area, English for public pages (current site is English).

## Approaches considered
1. **PHP + SQLite inside the existing thesunny containers (chosen).** One small PHP app (`/api/*`) with a
   SQLite file in a non-public volume; pages stay static, the member area and admin are PHP-rendered or
   fetch JSON. Demos live under `https://thesunny.in/app/<slug>/` and nginx `auth_request` asks the PHP
   app "is this session allowed into <slug>?" before serving anything. Cheap, one server, no new services,
   fits what is already deployed.
2. Separate framework app (Laravel / Node + Postgres) on its own subdomain. More features out of the box,
   but a second stack to maintain and heavier for a handful of users. Rejected for now.
3. Hosted membership service (Memberstack / Firebase Auth + Stripe). Fast to start, but monthly fees,
   Razorpay/India fit is weaker and demos on our server still need a token check. Rejected.

## Design (as approved)
### Public
- `/projects.html` becomes the catalogue: cards for every project. Card types:
  - **Demo available** → "Try free for 90 days" (to signup, or straight to the demo if logged in).
  - **Case study only** (company-internal systems) → existing case-file text, no access button.
  - **Coming soon** → card greyed, "Notify me" can be a later addition.
- `/signup`, `/login`, `/verify?t=…`, `/forgot`, `/reset?t=…` pages in the same desk style.
- Header shows "Login" / "My desk" key.

### Member area `/desk`
- Shows name, trial or plan, days left (as a brass gauge), list of projects included with "Open demo".
- When expired: projects show locked; "Choose a plan" leads to `/plans` with Razorpay checkout.

### Access rule
`allowed(user, slug)` = user verified AND not blocked AND (now < trial_ends OR now < plan_ends)
AND slug is in the plan's projects (trial = all demo projects). Checked by `/api/auth-check` for nginx
`auth_request` on `/app/<slug>/`, and by the desk page.

### Admin `/admin` (owner only)
- Login with password + TOTP (2-step). Separate admin table; no admin link anywhere public.
- Plans: name, price (₹), duration days, included projects, active on/off, sort order.
- Users: list with search/filter (trial, active, expired, blocked), detail page: extend trial by N days,
  set plan and end date, block/unblock, resend verification.
- Payments: list (Razorpay id, amount, plan, user, date, status), add manual payment.
- Settings: default trial days (90), Razorpay key id/secret (stored server-side only), reminder on/off.

### Data (SQLite)
users(id, name, email unique, pass_hash, verified_at, trial_ends, plan_id, plan_ends, blocked, created_at),
plans(id, name, price_paise, days, projects_json, active, sort), projects(slug, title, kind demo|case|soon,
blurb, image, demo_path), payments(id, user_id, plan_id, amount_paise, method razorpay|manual, ref,
status, created_at), tokens(purpose verify|reset, user_id, hash, expires), admin(id, user, pass_hash,
totp_secret), settings(key, value), mail_log(user_id, kind, sent_at).

### Security
- password_hash (argon2id/bcrypt), sessions in HttpOnly+Secure+SameSite=Lax cookie, CSRF token on forms,
  login rate-limit per IP+email, signup protected by the same HMAC maths captcha as the contact form.
- Razorpay: order created server-side, payment confirmed only by signature check + webhook.
- SQLite file and secrets outside `www`, mounted into the php container only.
- Privacy Policy and Terms updated for accounts, trials and payments (refund line).

### Reminders
A daily cron (host crontab → `docker exec thesunny-php php /var/www/api/cron.php`) sends the 7-day,
1-day and expired mails once each (mail_log prevents repeats).

## Phases
1. **Platform:** catalogue, signup/login/verify/reset, desk, trial logic, plans page, admin
   (plans/users/payments/settings), manual payments, reminders, legal text. One placeholder demo to prove
   the `/app/<slug>/` gate.
2. **Razorpay** checkout + webhook (needs owner's Razorpay keys).
3. **Demo copies, one project at a time**, in the order the owner picks: copy the app, strip real data,
   load sample data, mount under `/app/<slug>/`, reset demo data nightly.

## Left to the builder
File layout inside `/opt/thesunny` and `D:\thesunny.in`, page markup within the existing theme, exact
email wording, admin table styling, test approach.

## Owner decisions (2026-12-20)
- **Excluded from thesunny.in entirely (owner: "remove kre"):** MarketLens stock screener
  (market.vicharblog.com), vicharblog PDF editor/tools, Samanvay marketplace. Not shown, no card.
- **Demo projects, in order:** 1) GST Bill (bill.vicharblog.com), 2) Tally Web (browser access to Tally data),
  3) HRMS & Payroll (owner added 2026-12-20). HRMS demo = separate copy of D:\HRMS (React+Express+Postgres)
  with a fresh empty Postgres and generated fake employees/attendance/payroll; must never connect to the
  live HRMS DB on server 114 or import any Saral PayPack data.
  4) EndoSmart ERP (owner added 2026-12-20). ERP demo = separate build of the React+Firebase app pointed at a
  NEW, separate Firebase project (or self-hosted emulator) with generated fake orders/inventory/staff; must
  never use the live EndoSmart Firebase project, its Supabase mirror, Cloudinary accounts or backups.
  Tally Web reads a live Tally over XML port 9000; its demo needs a fake Tally XML responder with sample
  company data (builder's call how), never a real Tally.
- **Case study only (no access):** TVIEW receivables, Remote access portal,
  Automated Tally backup, Company mail server move.

## Builder's calls (owner to correct if wrong)
- Plan prices not given yet: seed two editable plans — "Monthly" ₹499 / 30 days and "Yearly" ₹4,999 /
  365 days, both include all demo projects. Owner changes them in admin anytime.
- Razorpay not confirmed: Phase 1 ships with manual payments in admin; Razorpay (Phase 2) when keys come.

## Change 2026-12-20 (owner): every project on its own subdomain, on Oracle, with new databases
- Demos move from `/app/<slug>/` to subdomains, all on the Oracle server, each with a brand-new database
  (no old data): `bill.thesunny.in` (gst-bill), `tally.thesunny.in` (tally-web), `hrms.thesunny.in` (hrms),
  `erp.thesunny.in` (endosmart-erp), `tview.thesunny.in` (tview — moved from case study to demo).
- Case study only now: Remote access portal, Automated Tally backup, Company mail server move.
- Access: thesunny.in session cookie `ts_sess` with Domain=.thesunny.in; each subdomain's nginx asks
  `/api/auth-check` (by Host) before serving; refused → https://thesunny.in/login.html or /desk.html.
- Inside each app, members use one shared demo login per project, shown on their desk; demo data is
  re-seeded nightly. Per-user private copies are out of scope.
- ERP database: **option A (owner: "plan tik h")** — ERP frontend hosted on Oracle at erp.thesunny.in, data in a
  NEW separate Firebase project (free tier), never the EndoSmart production project.
- TVIEW and Tally Web demos use fake Tally data only; nothing from server 114 / real Tally ever reaches Oracle.
- DNS via Cloudflare API (grey-cloud A records to 137.23.55.233); TLS by adding the subdomains to Mailcow
  ADDITIONAL_SAN; each app in its own container(s) on the mailcow docker network, proxied from Mailcow nginx.
