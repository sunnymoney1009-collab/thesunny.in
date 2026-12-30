# thesunny.in — Premium redesign + real multi-customer SaaS (all phases)

Date: 2026-12-25 · Status: draft for owner approval · Builds on `2026-12-20-projects-membership-design.md`
(everything live there stays; this doc only adds and changes).

## Intent / why
Sunny Kumar (I.T. Professional | Infrastructure & Full-Stack Developer) wants thesunny.in to be both his
premium portfolio and a real software business: a visitor explores the software, registers once, gets a
90-day free trial, uses the software **with their own business data**, and pays after the trial.
Today members only see shared fake-data demos; the owner chose **option B: each customer gets a real
account with private data**, delivered in all phases, built with **method 1: one app, one database per
customer** (owner, 2026-12-25: "B WITH ALL PHASE", "HA TAREEKA 1 SE KRO").

## Goals
1. New look for the whole site: navy blue, electric blue, white, subtle purple; glassmorphism + soft
   skeuomorphic 3D cards, smooth animation, dark and light themes, mobile-first. All existing pages and
   content kept.
2. Menu: HOME · ABOUT ME · SERVICES · ALL PROJECTS · MY DASHBOARD · EXPERIENCE · BLOG · CONTACT ·
   LOGIN / SIGN UP, plus the button "EXPLORE ALL SOFTWARE – START FREE 90-DAY TRIAL".
3. "Explore My Software" card dashboard + one details page per project (overview, features, benefits,
   screenshots, video, tech stack, FAQ, trial / sign-up / login buttons). Admin uploads logos and
   screenshots.
4. One account for everything: signup with name, email, mobile, password, confirm; 6-digit email OTP;
   login, forgot/reset, profile, logout, list and end own sessions; Google login (last phase).
5. 90-day trial: default one common trial for the account; admin setting switches to "separate trial per
   project, starting when the project is activated". Dashboard shows start date, end date, days left.
   Reminder mails before expiry (already live: 7 days, 1 day, expired).
6. **Real use:** activating a project creates that customer's own private database for it. "Open" on the
   dashboard signs the customer straight into the app (single sign-on), into their own data only.
7. User dashboard: welcome, profile, all software, active projects, recently opened, trial days,
   notifications, settings, support tickets.
8. Admin: users (activate/deactivate, extend/revoke trial, change plan), projects (add/edit, logo,
   screenshots, trial eligibility), subscriptions, login history, usage per project, support tickets,
   send notifications, simple reports. Roles: Super Admin, Project Admin, Customer.
9. Contact and support: contact form (exists), WhatsApp button, email support, tickets, per-project help,
   knowledge base. Blog on thesunny.in.
10. Security: hashing, CSRF, XSS escaping, prepared SQL, rate limits, HTTPS, secure cookies, roles,
    audit log, nightly backups per customer database, SEO.

## Non-goals
- SMS OTP for mobile (paid SMS gateway) — mobile is stored and shown, not verified. Can be added later.
- Turning the Endolite company systems into products: Business Email Hosting, Automated Tally Backup,
  Remote Access Portal stay **case study** cards. Inventory Management and Order & Dispatch Tracking are
  parts of EndoSmart ERP today, so they appear as ERP features / "coming soon", never as fake demos.
- Mobile apps, coupons, GST invoices for subscriptions.

## Anti-goals (failure even if it works)
- **One customer seeing another customer's data**, by URL, token reuse, a shared cache, or a backup.
- **Any Endolite data on Oracle or reachable by customers** (live ERP, HRMS on 114, TVIEW, Tally, Saral,
  backups). Real apps are fresh forks with empty databases, built from the debranded demo forks under
  `D:\thesunny.in\demos`, never from the live projects' config files.
- Customer data deleted automatically when a trial ends.
- Breaking the five live demos, the contact form, Mailcow mail, or MeshCentral on the same server.
- Passwords, keys, tokens in the web root, frontend, git, or chat.

## Constraints
- Oracle server 137.23.55.233 (ARM, 4 CPU, 23 GB RAM, ~114 GB free): Docker containers behind Mailcow
  nginx; upstreams via `resolver 127.0.0.11` + variables; new hostnames go into ADDITIONAL_SAN and need
  `docker compose up -d acme-mailcow`. DNS via Cloudflare API (token stays local).
- Existing stack stays: static pages from `build.js`, PHP 8.3 + SQLite API (`api/`), the apps' own
  stacks (GST Bill PHP + MariaDB, HRMS Node + Postgres 16, TVIEW PHP + MariaDB, Tally Web Node,
  ERP React + Firebase).
- Every server change needs the owner's OK; backup before each deploy; test on EILHO first
  (`sh tests/run.sh`).
- Public pages in English; member area may use Hinglish.

## Approaches considered (owner picked 1)
1. **One app per software, one database per customer (chosen).** Each real app runs once; on login the
   app picks the customer's own database. Strong isolation, small code change per app, per-customer
   backup/export/delete is trivial. Cost: a "tenant switch" layer in each app and a provisioning script.
2. One full container set per customer. No app code changes, but 300–800 MB RAM each fills the server
   at 20–30 customers and every update is repeated per copy. Rejected.
3. One shared database with customer_id on every table. Least RAM, but a big rewrite of every app and
   one missed filter leaks data between customers. Rejected.

## Design

### A. Redesign (static site)
- New design tokens in `site/css`: navy `#0B1B3F`, electric blue `#1E6BFF`, white `#FFFFFF`, purple
  `#7C5CFF` (accents), glass panels (`backdrop-filter: blur`), layered soft shadows; dark theme default
  follows the device, toggle saved in localStorage. Animations respect `prefers-reduced-motion`.
- Every existing page (home, about, services, projects, experience, contact, legal, login/signup/desk,
  plans, admin) re-skinned; text content kept. Home hero shows name, designation and the trial button.
- SEO: titles/descriptions per page, Open Graph card, sitemap with project and blog pages, JSON-LD
  Person + SoftwareApplication.

### B. Projects
- `projects` table gains: logo, screenshots (list), video URL, features, benefits, tech stack, FAQ,
  docs URL, `kind` (saas | demo | case | soon), trial-eligible flag, app host, demo host.
- `/projects.html` = "Explore My Software". `/p/<slug>` details page rendered from the table
  (server-side so it is indexable). Admin edits all of it and uploads images (stored outside the PHP
  code dir, served by nginx; type + size checked, re-encoded).
- Card buttons by kind: saas → Live Demo + Start free trial / Open; demo → Live Demo; case → Read case
  study; soon → greyed.
- Initial list: GST Billing, Tally Web, HRMS & Payroll, EndoSmart ERP (inventory + order/dispatch listed
  as its features), TVIEW Receivables → saas (as each phase lands; demo until then). Business Email
  Hosting, Automated Tally Backup, Remote Access Portal → case. Inventory, Order & Dispatch → soon
  unless shown inside the ERP card. No other projects (MarketLens, PDF tools, Samanvay stay excluded).

### C. Accounts (central identity on thesunny.in)
- Users table gains mobile, role (customer | project_admin | super_admin), google_sub. Existing users
  kept; existing admin login (password + TOTP) becomes the Super Admin.
- Signup → 6-digit email OTP (10 min, 5 tries, resend after 60 s) instead of the link; the old link keeps
  working for mails already sent.
- Sessions table already exists: add device/IP/last-seen, "log out other devices", login history
  (success + fail) visible to the user and admin.
- Google login (Phase 7): needs an OAuth client the owner creates in Google Cloud; links by verified email.

### D. Trial, plans, expiry
- Setting `trial_mode` = `account` (default: one 90-day trial from signup) or `project` (each project's
  90 days start on its activation). Stored per project in `subscriptions(user_id, project_slug,
  status trial|active|expired|revoked, starts, ends, plan_id)`.
- After expiry: app opens **read-only with export** (no new entries), banner with plans and "Contact
  admin". Data is never deleted automatically; admin can delete a customer's database by hand
  (confirm twice, final backup first).
- Plans as today (name, price, days, projects); Razorpay switch as today.

### E. Single sign-on into each app
- Customer clicks Open → thesunny.in creates a one-time token (random 32 bytes, stored hashed, 60 s,
  bound to user + project + tenant) → redirect to `https://<app-host>/sso?t=…`.
- The app calls `https://thesunny.in/api/sso/redeem` over the internal docker network with its own
  per-app secret, gets {user, email, name, tenant db, role, read_only}, marks the token used, and starts
  its own session pinned to that tenant. A second redeem of the same token fails.
- Each request in the app re-checks the session's tenant; the app never takes the tenant from the URL
  or a form field. Its own login page is hidden for real hosts (SSO only); the session ends when the
  thesunny.in session ends (app checks `/api/sso/alive` every 5 min).
- Hosts: real apps on new hostnames `gst.thesunny.in`, `tallyweb.thesunny.in`, `hr.thesunny.in`,
  `receivables.thesunny.in`, `erpapp.thesunny.in`; demo hosts (bill/tally/hrms/tview/erp) stay as they
  are (builder's call on names).

### F. Tenant provisioning
- `tenants(id, user_id, project_slug, db_name, status, created_at, size_mb, last_backup)`.
- On activation: create database `t<id>_<slug>` + its own DB user with rights to that database only,
  run the app's migrations, create the customer as the app's owner/admin user, set company name from
  the profile. Idempotent; failures shown to admin.
- Nightly: dump every tenant database (14 days kept on Oracle) + weekly copy pulled to EILHO (customer
  data only — never Endolite data). Customer can download an export from the dashboard.

### G. Per-app work (one phase each)
- **GST Bill:** fork of `demos/gst-bill`; config picks the PDO connection from the session tenant;
  MariaDB per tenant; email send works (from noreply@thesunny.in, reply-to customer); demo guard off.
- **HRMS:** fork of `demos/hrms`; Express middleware selects a pg pool per tenant (pool cache, max idle);
  Postgres database per tenant; knex migrations run on provisioning.
- **TVIEW + Tally Web:** customer's Tally stays on the customer's PC. A small Windows **Tally Connector**
  (PowerShell, like the 114 TVIEW sync) the customer installs with their own connector key; it reads
  Tally XML on their localhost:9000 and pushes data to their own tenant over HTTPS. TVIEW uses the
  synced data; Tally Web reads the synced cache (not a live tunnel). Key is per tenant, revocable.
- **EndoSmart ERP:** biggest change (Firebase). Gets its **own short design before its phase** —
  options then: one self-hosted Firebase-compatible backend per tenant vs. moving ERP data to Postgres.
  Until then ERP stays demo-only.

### H. Dashboard, support, notifications, admin
- `/desk` becomes "My Dashboard": cards per project (status, days left, Open / Activate / Upgrade),
  recently opened (from SSO log), notifications bell, tickets, profile, sessions.
- `tickets(id, user_id, project_slug, subject, status open|answered|closed, created)` + messages;
  new ticket and reply mail admin/customer. `notifications(user_id or all, text, link, read)`.
- Admin adds: tenants view (size, last backup, open as read-only support? — no: admin never opens
  customer data without the customer's request), usage per project, login history, tickets,
  broadcast notification, reports (signups/trials/paid per month, CSV export). Project Admin sees only
  the projects assigned to them (users of those projects, tickets, project page edit).
- `audit_log(actor, action, target, ip, at)` for every admin action and SSO grant.

### I. Content
- Blog: markdown files in `content/blog/` built by `build.js` into `/blog/` pages (no database).
- Knowledge base: markdown in `content/kb/<project>/`, linked from each project page and the help widget.
- WhatsApp floating button (owner's business number, set in admin settings).

## Phases (each: build on EILHO → tests → owner OK → backup → deploy → verify)
1. Redesign of all pages + new menu + SEO.
2. Projects catalogue + details pages + admin project editor with uploads.
3. Accounts: mobile, OTP, sessions/login history, roles, trial_mode, subscriptions table, dashboard
   v2, notifications, tickets, audit log, WhatsApp.
4. SSO + tenant provisioning + backups, proven end-to-end with **GST Bill** real app.
5. **HRMS** real app.
6. **Tally Connector + TVIEW** real app, then **Tally Web** on the synced data.
7. Blog, knowledge base, Google login.
8. **EndoSmart ERP** (after its own design).

## Left to the builder
Exact markup and animation, file layout, email wording, admin table look, test approach, pool sizes,
hostnames (proposed above), image size limits, connector packaging.

## Builder's calls (owner to correct)
- Expired customers get read-only + export, not a full lock.
- Admin cannot browse customer data; support is done by the customer sharing screens or exports.
- Mobile is not OTP-verified (no SMS cost).
- Inventory and Order & Dispatch are shown as ERP features, not separate products.
- Dark theme default follows the visitor's device.
- Real apps get new hostnames; demo hostnames unchanged.
