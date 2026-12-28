# Sunny AI Marketing Agent: multi-user (SaaS) design

Date: 2026-12-27. Status: approach approved by the owner ("haa"). This document is also the requested
database migration plan and development report.

Builds on: `2026-12-26-marketing-agent-design.md` (Phase 1) and `2026-12-27-marketing-agent-phase2-design.md`
(Phase 2, auto-posting, LIVE 2026-12-27). Platform background: `2026-12-25-saas-platform-design.md`.

## 1. Intent

Today the marketing agent works for one person: Sunny Kumar, the owner of thesunny.in. The owner wants to sell it.
Every thesunny.in customer should get an independent marketing workspace, with:

- their own brand;
- their own website knowledge;
- their own My Data;
- their own Facebook, Instagram and YouTube connections;
- approval mails sent to them;
- AI usage paid from their own plan credits.

The owner's existing workspace keeps working exactly as it does today, and the owner stays Super Admin.

Success means:

- A customer signs up on thesunny.in, opens "AI Marketing Agent" and fills in their brand and website.
- They mail or type a command, get an approval mail, press APPROVE, and their own accounts post the content.
- No customer can ever see, approve, publish or download another customer's data.
- Every rupee of AI cost is covered by credits the customer bought or was granted.

## 2. Goals, non-goals, anti-goals

**Goals:** everything in the owner's pasted spec, sections 1–14. Section 15 below maps each of them to the existing
code or to a phase.

**Non-goals (this project):**

- No separate registration system. Customers use the existing thesunny.in account. That account already has
  signup with email OTP, optional mobile, password reset, sessions, login history, roles, plans, Razorpay, tickets,
  notifications, the audit log and the admin panel.
- No MySQL/Postgres server for the marketing data (see section 4, approach A).
- No posting to customer accounts before Meta/Google approve the app. Until then those pieces are "by hand":
  the customer downloads them and posts them.
- No automatic charging. Credits are only ever granted by an explicit purchase or by the admin.

**Anti-goals (would make it a failure even if it works):**

- One customer's brand, facts, files, tokens or mail ever reaching another customer.
- The AI inventing specifications, prices, offers, certifications or testimonials for any customer. The Phase 1
  rule applies per workspace, and facts come only from that workspace's own website and My Data.
- Anything being published without an APPROVE of that exact version.
- The owner's live Phase 1/2 workflow breaking or changing behaviour during the migration.
- thesunny.in paying AI bills that no customer covered.

## 3. Constraints

- Server: Oracle 137.23.55.233. Containers are thesunny-php (API), thesunny-web (nginx) and thesunny-mkt (worker).
  Mailcow fronts everything.
- Every server change needs the owner's OK.
- Stack stays as it is: PHP 8.3, SQLite and plain JS. The PHP and worker images have pdo_sqlite, mbstring, gd, zip,
  curl and openssl, but no intl. The worker also has chromium, ffmpeg and poppler-utils.
- The repo is public (sunnymoney1009-collab). No secrets go in it.
- The whole site and every new screen use the skeuomorphic walnut/brass desk look (cache-buster v21.x).
- Meta needs these for posting to other people's Pages and Instagram accounts:
  - Business Verification;
  - App Review with Advanced Access for `pages_show_list`, `pages_read_engagement`, `pages_manage_posts`,
    `instagram_basic`, `instagram_content_publish`, `business_management`, plus `read_insights` and
    `instagram_manage_insights` for insights.
  - Until then only people with a role on the Meta app can connect.
- Google needs OAuth app verification for the `youtube.upload` and `youtube.readonly` scopes.
  - The YouTube Data API quota is 10,000 units a day for the whole app, and one upload costs about 1,600 units.
    That is roughly 6 uploads a day across all customers, until Google grants a quota extension after an audit.
- Instructions arrive at one shared mailbox, marketing-agent@thesunny.in. Senders are identified from the mail and
  must not be spoofable.

## 4. Approaches

**A. One SQLite file per workspace, inside the existing thesunny.in account system (chosen).**

- Each workspace gets its own `marketing.sqlite`-shaped file. The current code is reused almost unchanged, because
  every function already works on "the" marketing DB; the request decides which file.
- Isolation is physical: one customer's rows are not in another customer's file.
- Customers, plans, payments and admin come from the existing thesunny.in platform.
- This matches the owner's earlier platform rule "one DB per customer" (GST, HR and Receivables use the same rule).
- The owner's data stays in the current file and is not moved.

**B. One shared MySQL/Postgres with a `tenant_id` column on every table (what the pasted spec suggests).**

- Easier for cross-customer reports.
- But every query in about 15 library files must gain a tenant filter. One missed filter is a cross-customer leak.
- A new DB server would need to run and be backed up.
- The owner's data would have to be migrated into it, putting the live Phase 2 flow at risk.
- Rejected.

**C. A separate copy of the app per customer (container or subdomain per customer).**

- Strongest isolation.
- But it costs too much memory on one server, and the worker, OAuth callbacks and mail routing would have to be
  duplicated.
- Rejected.

The owner approved A, together with the outline in section 6.

## 5. Vocabulary

- **Workspace:** one brand's marketing space. A customer owns one workspace. Plans may allow more ("multiple
  brands", Business plan).
- **Owner workspace:** the existing one, id `0`. It uses the existing files, has no credit limits and is reachable
  only through the existing admin login.
- **Member:** a logged-in thesunny.in user (existing `users` table, session cookie `ts_s`).
- **Credits:** prepaid units that AI and publishing work spends. They are tracked per member.

## 6. Design

### 6.1 Workspaces and storage

- **New central table** in `app.sqlite`:
  `mkt_workspaces(id INTEGER PRIMARY KEY, user_id, name, status ('active','suspended','deleted'), created_at, deleted_at)`.
  - The owner workspace is the implicit id 0 with no row.
  - A plan setting `mkt_max_brands`, default 1, limits the rows per user.
- **Files for workspace `w` (w > 0):**
  - DB: `/var/www/data/mkt/w<w>.sqlite`
  - Media: `/var/www/mkt-media/w<w>/…`
  - My Data: `/var/www/data/mydata/w<w>/…`
  - Workspace 0 keeps the current paths (`marketing.sqlite`, `mkt-media/`, `data/mydata/`).
- **One function resolves the workspace for a request:** `mkt_ws_use(int $w)`, called once per request or job.
  - It sets which file `mkt_db()` opens, the media/My Data roots and the secrets key.
  - `mkt_db()` without a chosen workspace throws. This makes "forgot to pick a workspace" a crash, not a leak.
  - Switching workspace in one process resets the cached PDO.
  - Unit tests prove that the DB handle, the paths and the key change together.
- **Secrets** (OAuth tokens, per-workspace settings) are encrypted as today. The key is
  `hash_hmac('sha256', 'mkt-ws-' . w, mkt.key)` for w > 0 and the current key for w = 0, so a copied file is
  useless without the server key.
- **The workspace id never comes from the browser.** Member requests take it from the session user's workspace
  list, with a `?ws=` choice allowed only among their own ids. Approval links carry it, but the token must also
  match inside that workspace.

### 6.2 Customer access and screens

- **Catalogue entry.** `marketing-agent` becomes a `saas` project in the catalogue. Access follows the existing
  `project_access()` rules: trial or active, the 90-day trial setting and plans.
- **Owner page unchanged.** `/marketing-agent/` stays the owner's admin page (admin login + TOTP), workspace 0.
- **Member page.** `/marketing-agent/dashboard/` is the member page and needs a member session.
  - It reuses `site/js/mkt.js`, parameterised with an API base (`/api/mkt/` for the owner, `/api/mkt/my/` for
    members).
  - It hides owner-only sections: AI provider keys, global settings, and the Meta/Google app credentials.
- **First open (onboarding)**, required before the first campaign:
  - Business name, category, country and website URL.
  - Brand: logo, two colours, language, target audience, tone, contact email, CTA text, WhatsApp, description.
  - The pasted spec puts these fields on the thesunny.in signup form. My call is to ask them on first open,
    because that signup also serves GST, HR and Receivables customers who do not need them.
- **Dashboard tiles:** welcome, business name, website and its verification state, connected accounts, active
  campaigns, generated posts/videos, pending approvals, published items, credits left, plan and expiry.
- **API:** member routes live under `/api/mkt/my/*`. Each one checks the session, CSRF (existing `csrf` per session),
  project access and workspace ownership, in one guard function used by every route. A suspended workspace is read-only:
  the customer can view and download, but cannot generate or publish. With no active plan or trial (owner
  decision 2b), a member can still generate and publish while they have purchased credits, using the Free/trial
  plan limits. With no plan and no purchased credits, the workspace is read-only.

### 6.3 Brand settings and prompts

- **Brand fields** are stored in the workspace's `settings`:
  - `brand_name`, `brand_desc`, `brand_logo` (My Data file id);
  - `brand_color1` and `brand_color2` (hex);
  - `default_lang`, `audience`, `tone`;
  - `contact_email`, `website_url`, `cta_text`, `whatsapp`;
  - `brand_line` and `contact_line`, which are derived.
- **Prompts.** The prompts in `mkt_plan.php` that today name "Sunny Kumar", "thesunny.in" and "90-day free trial"
  become a template filled from these settings. Workspace 0 is seeded with values that reproduce today's prompts
  word for word, checked by a snapshot test.
- **Rendered output:**
  - posters and reels use the brand colours and logo in place of the fixed thesunny palette;
  - mail From stays `marketing-agent@thesunny.in`, with display name "<brand> via Sunny AI";
  - Reply-To is the workspace's contact email.
- **No cross-brand leaks.** A test generates for two workspaces and asserts that neither output, prompt or mail
  contains the other brand's name, domain or contact.

### 6.4 Website knowledge

- **Websites.** Each workspace may add websites, primary plus extra, up to the plan's `mkt_max_websites`. Each has
  an optional sitemap URL and optional product/service URLs.
- **Ownership check before any crawl.** The customer proves the site is theirs with either:
  - a `<meta name="thesunny-verify" content="<token>">` tag on the home page, or
  - a DNS TXT record `thesunny-verify=<token>`.

  Unverified sites are never fetched beyond the verification check, so customers cannot point the crawler at
  someone else's site.
- **Crawler.** `mkt_kb.php` drops `KB_ORIGIN` and crawls the workspace's verified origins:
  - Fetching: same origin only, http/https only, at most 5 redirects.
  - SSRF guard: DNS is resolved first, private, loopback, link-local and metadata IPs are rejected, and curl is
    pinned to the checked IP.
  - Limits: page cap per plan (default 100), 2 MB per page, `robots.txt` respected.
  - Kept: text, title, images and the page type (about, product, service, pricing, contact, blog, faq), guessed
    from the URL and headings.
  - The schedule is a weekly refresh, plus a "Refresh now" button limited to once an hour.
  - Workspace 0 keeps thesunny.in as its pre-verified site.
- **Facts.** The KB tables stay per workspace. The fact rules (`mkt_fact_flags`, style masking) are unchanged and
  read only the current workspace's KB and My Data.

### 6.5 My Data

- **What carries over.** Phase 2 My Data (notes, images, PDFs) stays and becomes per workspace (paths in 6.1).
- **New file types:**
  - TXT: read as UTF-8 text.
  - DOCX: text taken from `word/document.xml` via ZipArchive. No macros are run and nothing else from the zip is
    read.
  - MP4/MOV videos: up to 50 MB each in this project, stored and usable as reel/short source clips through the
    Phase 2 `media_fit`.
- **Categories on notes:** product, service, offer, business info, marketing instruction, brand guideline, FAQ,
  reference.
- **Actions:** upload, edit (notes), delete, search (FTS over notes and extracted text), preview (images, PDF first
  page, video poster, text) and download. Downloads go through a member-guarded PHP route; nginx stays 404 for
  `data/`.
- **Upload checks:** the server checks magic bytes, re-encodes images with gd, and enforces a per-file cap and the
  plan's `mkt_storage_mb` (default 500). Storage use is computed per workspace.

### 6.6 Email commands and approvals

- **Who sent it.** Inbound mail to marketing-agent@thesunny.in is routed by the From address:
  - Owner addresses (the existing setting) go to workspace 0, as today.
  - Otherwise the sender must be a member whose email is verified and whose workspace is active with access.
  - Mail must pass rspamd DKIM with a d= aligned to the From domain, or DMARC pass, read from Mailcow's
    `Authentication-Results`. Mail failing that is dropped with an event log line and no reply (no backscatter).
- **Several brands.** If the member owns more than one workspace, the subject line `[Brand name]` picks one. With
  no match it goes to the first workspace, and the confirmation mail names the workspace that was used.
- **Pipeline.** After that the Phase 1 pipeline runs inside the chosen workspace: brief, render, approval mail.
- **Approval mail and links:**
  - The mail goes only to that member's registered email, never to the From of a later mail.
  - Links become `act.html?w=<w>&t=<token>`. The token is looked up only in workspace `w`'s `act_tokens`. Tokens
    stay single-use and expiring, and are bound to that version, as today.
  - APPROVE publishes only that version's pieces to that workspace's connected accounts (Phase 2 rules unchanged).
  - Any edit creates a new version that needs a new approval (unchanged).
- **The same pipeline from the dashboard.** A "New campaign" form on the dashboard feeds the same pipeline as a
  mail command.

### 6.7 Social connections and publishing

- **One app per platform.** thesunny.in's single Meta app and single Google OAuth app serve all workspaces. The
  OAuth `state` row records the workspace and the session it started in, and the callback stores tokens in that
  workspace only.
- **Screens and behaviour as in Phase 2,** now per workspace: Connect, Disconnect, Reconnect, the account name and
  picture, token expiry, granted vs missing permissions.
- **Before approval.** An admin setting `mkt_meta_review` / `mkt_google_review` (values `pending` or `approved`)
  controls member access:
  - While pending, the member Connect button explains that posting opens after platform approval, and approved
    pieces become `by_hand` (download and post yourself).
  - Workspace 0 is unaffected.
- **YouTube quota.**
  - A central counter `mkt_quota(day_pt, units)` in `app.sqlite` is charged before each upload: 1,600 units, plus
    50 per thumbnail.
  - When the day's budget would be exceeded, the publication waits as `queued` with note "YouTube daily limit,
    retries after 13:30 IST" (Pacific midnight). The orphan sweep re-arms it next day.
  - Per-plan `mkt_yt_per_day` gives fairness.
  - Workspace 0 gets a reserved share (admin setting, default 3 uploads a day).
- **Insights,** where the permission was granted: likes, comments, views and reach per published item, fetched
  daily for 30 days after posting. They show on the Published list, and as a simple monthly report for plans with
  `mkt_analytics`.

### 6.8 Credits, plans and billing

- **Plans.** The existing `plans` table gains marketing limits, all editable in /admin:
  - `mkt_credits_month`, `mkt_max_brands`, `mkt_max_websites`, `mkt_max_social`;
  - `mkt_video_month`, `mkt_storage_mb`, `mkt_yt_per_day`, `mkt_analytics`.
- **Suggested seed plans, with every price and number editable by the admin and nothing hard-coded in the UI:**
  - Free/trial: 1 brand, 1 website, 1 social account, 100 credits, 2 videos.
  - Starter: 1, 1, 3, 1,000 credits, 10 videos.
  - Pro: 1, 2, 6, 3,000 credits, 30 videos, analytics.
  - Business: 3, 5, 15, 10,000 credits, 100 videos, analytics.
- **Ledger.** `credit_ledger(id, user_id, delta, kind ('grant','purchase','spend','refund','admin','expire'), ref,
  note, at)` in `app.sqlite`. The balance is the sum, and it is cached in `users.mkt_credits`, updated in the same
  transaction.
- **Monthly grant.** Credits are granted every 30 days from the plan start date (or trial start), not on the
  calendar month (my call).
  - Trial users get the Free/trial plan grant every 30 days for the whole trial, about 300 credits in 90 days
    (owner decision 1b).
  - "Free/trial" is a real `plans` row, flagged `is_trial_plan = 1`, and its limits apply automatically to
    users who are in trial and have no paid plan.
  - Unused monthly credits expire at the next grant. Purchased credits never expire, and stay usable after the
    plan ends (owner decision 2b).
  - Spend takes monthly credits first.
- **Conversion.** 1 credit = ₹0.10 of real provider cost × margin. Both are admin settings, default margin 2.0.
  - Every `ai_calls` row already records the provider cost. A spend line is written from it.
  - Rendering and publishing have fixed credit prices (admin settings): video render 20, image render 2,
    publish 1.
- **Reserve, then settle.** Before a job that costs money, the worker reserves an estimate (a ledger row of kind
  `spend` with ref `job:<id>:hold`). After the job it settles to the actual figure, or refunds on failure that is
  not the customer's fault.
  - If the balance is below the estimate, the job does not start. The campaign shows "Out of credits", with a
    link to buy.
  - Workspace 0 is never metered, but its usage is still logged.
- **Buying.** Credit packs are a new kind of Razorpay order through the existing `pay.php`: same webhook,
  `pay_grant` grants credits. Online pay stays OFF until the owner turns it on; the admin can grant credits by hand.
  Nothing is ever charged without the member pressing Pay.
- **Usage page:**
  - for members: spend by kind (text, image, video, voice, publishing, storage) per month;
  - for admin: the same per member, plus real ₹ cost vs credits sold.

- **Credit-pack orders (my call).** Packs are recorded in a new `credit_orders` table, because `payments.plan_id`
  is NOT NULL and the payments table stays untouched. The webhook routes on the order's notes. The admin sets the
  pack sizes and prices. A pack gets the same receipt treatment as a plan payment.
- **Which settings are shared (my call).** Some settings are platform-wide and are read from workspace 0 through
  `mkt_platform_setting()`; a workspace > 0 never reads them through `mkt_setting()`:
  - the AI provider keys and provider choice;
  - `usd_inr`;
  - the Meta/Google app credentials;
  - the review flags.

  Other settings stay owner-only: `owner_emails`, and the ₹3,000 `budget_inr_month` cap, which keeps limiting
  workspace 0 only. Customers are limited by their credits. A separate admin setting `mkt_platform_cap_inr_month`
  (default ₹10,000) stops all customer AI work for the month if total real cost reaches it, so one customer's
  spend can never block the owner.

### 6.8a Leaving and deletion (my call)

- **Plan lapses with no purchased credits left:** the workspace becomes read-only. After 180 days in that state, a warning mail goes out. At 210 days the
  workspace is deleted, with a final copy kept 30 days.
- **Account closed or deletion asked:** the workspace is deleted at once, with a final copy kept 30 days, then
  purged. Purging covers the DB, media and My Data.
- **Meta data-deletion callback:** the Meta tokens and the imported social posts of the matching workspace are
  erased immediately. A status URL is returned, as Meta requires.
- **Media URLs** stay public, behind unguessable `media_key` paths, because Meta needs public URLs. The 6.11 test
  for media is "cannot be guessed or listed".

### 6.9 Super Admin

New "Marketing" tab in the existing `/admin`:

- **Workspaces list:** member, brand, plan, credits, storage, websites and their verification state, connections
  and their health, campaign/approval/published counts, last error, AI cost this month.
- **Actions:**
  - suspend or reactivate a workspace;
  - grant or deduct credits, with a required note;
  - delete a workspace, which keeps a final DB copy for 30 days (the same rule as the other tenants);
  - set the platform review flags, YouTube shares, credit prices and plan limits.
- **Privacy.** The admin sees counts and statuses, not content. "Open content" for support needs a written reason,
  is read-only, and writes an `audit_log` row (actor, workspace, reason, time). The member sees an "Admin viewed
  your workspace on <date>" notice.
- **Errors:** worker/job errors per workspace, the last 30 days, with secrets redacted (existing `mkt_redact`).
- **Support** uses the existing tickets with `project_slug = 'marketing-agent'`.

### 6.10 Worker

- **Jobs.** The single worker keeps one job table per workspace DB.
- **Each round:**
  - Read the active workspace ids from `app.sqlite`, plus 0.
  - Pick up to N jobs round-robin, at most 2 per workspace per round, so one busy customer cannot starve others.
  - Each job runs after `mkt_ws_use(w)`. Render work stays serial: one ffmpeg/chromium at a time.
- **IMAP** is read once and routed per 6.6.
- **Unchanged:** the reaper, the orphan sweep and the summary mails, now looped over workspaces.

### 6.11 Security tests (must pass before the member side goes live)

Automated tests use two members, A and B. For every member route, and for approval links, media URLs, My Data
download, OAuth callback and mail routing, member A trying B's ids must get 403/404, with no change made and nothing
leaked in the error.

The tests also check:

- CSRF on every POST;
- the rate limits (existing `rate` table): login, uploads 30/h, "Refresh now", new campaigns 20/day;
- the upload type and size checks;
- the SSRF guard (private IPs, redirects to private IPs, DNS rebinding through IP pinning);
- spoofed-From mail being dropped;
- a suspended workspace being read-only;
- out-of-credits blocking;
- the owner's workspace 0 regression suite (all existing Phase 1/2 tests stay green unchanged).

### 6.12 Migration plan (owner data)

1. **Nothing moves.** The owner's `marketing.sqlite`, `mkt-media/`, `data/mydata/`, connections, prompts and
   history stay where they are as workspace 0.
2. **Additive schema changes only,** each `ALTER TABLE ... ADD COLUMN` or `CREATE TABLE IF NOT EXISTS`:
   - in `app.sqlite`: `mkt_workspaces`, `credit_ledger`, `mkt_quota`, plan columns, `users.mkt_credits`;
   - in each workspace DB: website, brand and My Data categories.
3. **Seed workspace 0.** Its brand settings are filled from today's constants (brand line, contact line, CTA,
   thesunny.in as a verified site), so the prompt snapshot stays the same.
4. **Before each deploy:** a rollback tarball plus copies of `app.sqlite` and `marketing.sqlite`, and the Phase 2
   checks (no `sent` versions mid-flight, no `posting` rows).
5. **Rollback** is restoring the code. The extra tables and columns are ignored by the old code.

### 6.13 Delivery phases (each deployable, owner workspace re-tested after each)

- **M1, workspace core:** `mkt_workspaces`, `mkt_ws_use`, per-workspace paths and key, member API guard, catalogue
  entry, member dashboard shell with onboarding, isolation tests. The owner workspace is untouched in behaviour.
- **M2, brand, website and My Data:** brand settings and prompt templating with the snapshot test, website
  verification with crawler and SSRF guard, My Data types, categories, search, preview and download.
- **M3, credits:** plan columns, ledger, reserve/settle in the worker, usage pages, admin grants, Razorpay credit
  packs (online pay stays OFF until the owner turns it on).
- **M4, member campaigns and mail:** dashboard "New campaign", mail routing with DKIM/DMARC, per-workspace
  approval links and mails, worker round-robin.
- **M5, member connections and publishing:** per-workspace OAuth, review flags with the by_hand fallback,
  YouTube quota counter, insights.
- **M6, admin and hardening:** Marketing tab, privacy-logged content view, error views, the full A/B security
  suite, live deploy with E2E on two test member accounts.

The owner's own tasks run in parallel; we prepare everything they need:

- privacy policy and data-deletion pages on thesunny.in (built in M5);
- Meta Business Verification and App Review screencast;
- Google OAuth verification;
- the YouTube quota extension form.

### 6.14 What is left to the builder

- Exact file split inside `api/lib/mkt_*` and new `api/lib/mkt_ws.php` / `mkt_credits.php`.
- Page-type guessing heuristics in the crawler.
- UI layout inside the desk style.
- Exact credit estimates per job kind, starting from the costs in `ai_calls`.
- Error wording.

## 7. Report: the pasted spec vs this design

| Pasted spec section | Where it lands |
|---|---|
| 1 Registration and login | Existing thesunny.in accounts (email OTP, mobile, reset, sessions, history). Business fields at onboarding (6.2) |
| 2 User dashboard | `/marketing-agent/dashboard/` (6.2) |
| 3 Website integration | 6.4, with an ownership check added |
| 4 Social connections | 6.7. Platform approvals are the owner's external tasks |
| 5 Brand settings | 6.3 |
| 6 My Data | 6.5 |
| 7 Content generation | Phase 1/2 generator, per workspace and brand-templated (6.3, 6.6) |
| 8 Email agent | 6.6 |
| 9 Approvals | Phase 1/2 tokens, workspace-bound (6.6) |
| 10 Subscriptions and credits | 6.8 on the existing plans and Razorpay |
| 11 Admin panel | 6.9 plus the existing /admin users, tickets, audit and reports |
| 12 Database | Approach A. Spec tables map to `app.sqlite` (users, plans, subscriptions, credit_ledger, tickets, notifications, audit_log, mkt_workspaces) and per-workspace DBs (campaigns, versions, pieces, act_tokens, publications, kb_pages, mydata_*, settings, ai_calls, events) |
| 13 Security | 6.11 |
| 14 Owner migration | 6.12 |
| 15 Phases | 6.13 (M1–M6) |
