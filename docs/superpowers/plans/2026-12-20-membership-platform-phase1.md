# thesunny.in Membership Platform (Phase 1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Visitors see the project catalogue, sign up, get a 90-day trial, open demo projects on their subdomains (bill/tally/hrms/erp/tview.thesunny.in) while active, and the owner manages plans, users and manual payments from `/admin`.

**Architecture:** One small PHP app inside the existing `thesunny-php` container. A single front controller `api/index.php` routes `/api/*` JSON calls to handler functions in `api/lib/`. Data lives in SQLite at `/var/www/data/app.sqlite` (host `/opt/thesunny/data`, never in `www`). Pages stay static HTML built by `build.js` in the desk theme and talk to `/api/*` with `fetch`. Each demo subdomain's nginx server block uses `auth_request` to `/api/auth-check` (slug from Host) before serving anything; the session cookie is set for Domain=.thesunny.in.

**Tech Stack:** PHP 8.3 (prod container) / PHP 8.5 CLI locally, PDO SQLite, vanilla JS, Node `build.js`, nginx 1.27. No Composer, no frameworks. Tests: a plain PHP runner (`tests/run.php`) with an in-memory SQLite DB.

**Spec:** `D:\thesunny.in\docs\superpowers\specs\2026-12-20-projects-membership-design.md`

## Global Constraints

- Default trial length **90 days**; stored in `settings.trial_days`, editable in admin.
- Seed plans: **"Monthly" 49900 paise / 30 days** and **"Yearly" 499900 paise / 365 days**, both include all demo projects, active.
- Demo projects (kind `demo`), in order, with host: `gst-bill` "GST Bill" bill.thesunny.in, `tally-web` "Tally Web" tally.thesunny.in, `hrms` "HRMS & Payroll" hrms.thesunny.in, `endosmart-erp` "EndoSmart ERP" erp.thesunny.in, `tview` "TVIEW Receivables" tview.thesunny.in.
- Case-study projects (kind `case`, no access ever): `remote-portal`, `tally-backup`, `mail-migration`.
- **Never shown anywhere:** MarketLens, vicharblog PDF tools, Samanvay marketplace (remove CASE 06 marketplace card from `build.js`).
- No real company data in any demo; Phase 1 ships only a placeholder demo page per slug.
- Secrets (SQLite file, captcha key, session pepper, admin TOTP secret) outside `www`; never in frontend or chat.
- Passwords: `password_hash(PASSWORD_DEFAULT)`; sessions: cookie `ts_sess`, HttpOnly, Secure, SameSite=Lax, 30-day sliding expiry, stored hashed (sha256) in DB, cookie Domain=`.thesunny.in`.
- Every state-changing POST requires header `X-CSRF` equal to the session's csrf token (signup/login use the captcha instead, as no session exists yet).
- Mail via `postfix-mailcow:25`, From `info@thesunny.in`, UTF-8, same SMTP code as current `send.php`.
- Public pages English; keep the skeuomorphic desk look (`style.css` classes: `.paper`, `.leather`, `.brass`, `.key`, `.letter`).
- Each deploy: backup `/opt/thesunny` first, owner's go-ahead per server change (standing rule).
- Local test command (used in every task): `php -d extension_dir=C:/php/ext -d extension=pdo_sqlite -d extension=openssl -d extension=mbstring D:/thesunny.in/tests/run.php`

## Review Focus

- Email case and spaces: `" Sunny@Mail.com "` at signup and `sunny@mail.com` at login are the same account (normalize trim+lowercase everywhere) — test in Task 3.
- Expired trial while a demo tab is open: next request to the demo subdomain must be refused (403 → redirect to `/desk`), not cached — test in Task 4 (`auth-check` sets `Cache-Control: no-store`).
- Plan removed from a user / plan made inactive: a user on an **inactive** plan keeps access until `plan_ends` (they paid); a plan that no longer lists a slug blocks that slug — test in Task 4.
- Verify/reset links used twice or after expiry (24 h verify, 1 h reset) must fail with a clear message — test in Task 3.
- Admin extends trial for an already-expired user: new end = now + N days, not old end + N — test in Task 6.

---

## File Structure

```
D:\thesunny.in\
  api\index.php            front controller: route table, JSON out, error handling
  api\send.php             existing contact form (refactored to use lib\captcha.php + lib\mailer.php)
  api\lib\db.php           db(), migrate(), seed(), setting()
  api\lib\http.php         json_out(), body(), client_ip(), now()
  api\lib\captcha.php      captcha_new(), captcha_check()        (moved out of send.php)
  api\lib\mailer.php       mail_send(), smtp_send()              (moved out of send.php)
  api\lib\auth.php         signup, verify, login, logout, forgot, reset, current_user, sessions, csrf, rate limit
  api\lib\access.php       user_status(), allowed(), auth_check()
  api\lib\member.php       me(), catalogue(), plans_public()
  api\lib\admin.php        admin login + TOTP, plans CRUD, users, payments, settings
  api\lib\totp.php         totp_now(), totp_verify(), base32 helpers
  api\cron.php             daily reminders
  api\tools\admin-create.php   CLI: create admin user + print otpauth URI (run once on server)
  tests\run.php            tiny runner: loads tests\*_test.php, functions named test_*
  tests\helpers.php        fresh_db(), fake mailer capture, assert_eq(), assert_true()
  tests\*_test.php         one file per lib file
  build.js                 + signup/login/verify/forgot/reset/desk/plans/admin pages, catalogue, header key
  site\js\account.js       page logic for the account pages (fetch /api/*)
  site\js\admin.js         admin page logic
  site\app\<slug>\index.html   Phase 1 placeholder demo pages
  deploy\nginx.conf        /api/ route, /app/ auth_request, /admin noindex
  deploy\docker-compose.yml  + ./data and ./secret mounts
```

---

### Task 1: Test harness, git, database schema + seed

**Files:**
- Create: `tests/run.php`, `tests/helpers.php`, `tests/db_test.php`, `api/lib/db.php`, `api/lib/http.php`, `.gitignore`

**Interfaces:**
- Produces: `db(): PDO` (path from env `TS_DB`, default `/var/www/data/app.sqlite`; tests set `TS_DB=:memory:`), `migrate(PDO $db): void` (idempotent, `CREATE TABLE IF NOT EXISTS` for every table in the spec's Data section, plus `sessions(id_hash, user_id, csrf, expires, is_admin)` and `rate(key, ts)`), `seed(PDO $db): void` (inserts plans/projects/settings only when empty), `setting(string $key, ?string $default=null): ?string`, `now(): int` (overridable via global `$GLOBALS['TS_NOW']` for tests), `json_out(array $data, int $code=200): never`, `body(): array` (POST form or JSON), `client_ip(): string` (X-Real-IP then REMOTE_ADDR).
- `fresh_db(): PDO` in helpers = new `:memory:` DB, migrated + seeded, stored as the global used by `db()`.

- [ ] **Step 1:** `git init` in `D:\thesunny.in`; `.gitignore`: `deploy/site.tgz`, `*.bak-*`, `data/`, `secret/`. Commit current state as baseline.
- [ ] **Step 2: Write failing tests** in `tests/db_test.php`:
  - `test_seed_has_two_plans()`: `SELECT name, price_paise, days FROM plans ORDER BY sort` == `[['Monthly',49900,30],['Yearly',499900,365]]`.
  - `test_seed_projects()`: demo slugs in sort order == `['gst-bill','tally-web','hrms','endosmart-erp','tview']`; case slugs == `['remote-portal','tally-backup','mail-migration']`; no row whose title matches `/MarketLens|PDF|Samanvay/i`.
  - `test_trial_days_setting()`: `setting('trial_days') === '90'`.
  - `test_migrate_twice_is_safe()`: calling `migrate()` + `seed()` again keeps plan count 2.
- [ ] **Step 3:** Run test command → FAIL (`db.php` missing).
- [ ] **Step 4:** Implement `tests/run.php` (require helpers + every `*_test.php`, call each `test_*` with a `fresh_db()`, print `PASS/FAIL name: message`, exit 1 on any fail), `helpers.php`, `db.php`, `http.php`.
- [ ] **Step 5:** Run → all PASS.
- [ ] **Step 6:** Commit `"membership: db schema, seed, test runner"`.

### Task 2: Move captcha + mailer out of send.php (no behaviour change)

**Files:**
- Create: `api/lib/captcha.php`, `api/lib/mailer.php`, `tests/captcha_test.php`
- Modify: `api/send.php`

**Interfaces:**
- Produces: `captcha_new(): array{q:string, token:string}`, `captcha_check(string $answer, string $token): bool` (HMAC as today, key file from env `TS_CAPTCHA_KEY` default `/run/secrets/captcha.key`, one-use via `rate` table key `cap:<nonce>` instead of `/tmp` files), `mail_send(string $to, string $subject, string $textBody, ?string $replyTo=null): bool` (uses `smtp_send`; when global `$GLOBALS['TS_MAIL_FAKE']` is an array, appends `[to,subject,body]` to it and returns true).
- Consumes: `db()`, `now()` from Task 1.

- [ ] **Step 1: Failing tests:** `test_captcha_right_answer()` (parse `"a + b"` from q, check passes), `test_captcha_wrong_answer()` false, `test_captcha_single_use()` second check false, `test_captcha_expired()` (set `TS_NOW` +1801 s) false, `test_mail_fake_capture()` one entry with the subject.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement both libs; `send.php` now `require`s them, keeps its JSON messages and `newcap` flag exactly.
- [ ] **Step 4:** Run → PASS. Also `php -l api/send.php`.
- [ ] **Step 5:** Commit `"refactor: captcha + mailer libs shared by contact form"`.

### Task 3: Accounts — signup, verify, login, logout, forgot, reset, sessions, CSRF

**Files:**
- Create: `api/lib/auth.php`, `tests/auth_test.php`

**Interfaces:**
- Consumes: Tasks 1–2.
- Produces:
  - `norm_email(string $e): string` (trim + lowercase)
  - `signup(array $in): array` — in: name, email, password (min 8), captcha, ctoken. Creates user with `trial_ends = now() + trial_days*86400` **only when verified** (trial starts at verify time), sends verify mail with link `https://thesunny.in/verify.html?t=<token>`. Returns `['ok'=>true]` or `['ok'=>false,'msg'=>...]`. Duplicate email → same `ok:true` response (no account enumeration) and no second user.
  - `verify_email(string $t): array` — 24 h token, single use; sets `verified_at`, starts trial.
  - `login(array $in): array{ok, csrf?}` — sets cookie `ts_sess`; unverified → `msg` "Please verify your email first."; 5 failed tries per email+IP in 15 min → `msg` "Too many tries. Wait 15 minutes."
  - `logout(): array`, `current_user(): ?array`, `require_csrf(): void` (403 json if header `X-CSRF` mismatch)
  - `forgot(array $in): array` (always ok; mails 1 h reset link `https://thesunny.in/reset.html?t=<token>` if user exists), `reset_password(array $in): array` (t, password).
  - Tokens stored as sha256 hash in `tokens`.
- In tests, cookies are captured via global `$GLOBALS['TS_COOKIE_OUT']` instead of `setcookie` when set.

- [ ] **Step 1: Failing tests:**
  - `test_signup_then_verify_starts_90_day_trial()`: after verify, `trial_ends - now() == 90*86400`.
  - `test_email_normalized()`: signup `" Sunny@Mail.com "`, login `sunny@mail.com` succeeds.
  - `test_duplicate_signup_no_second_user()`: count users == 1, both responses ok.
  - `test_login_unverified_refused()`, `test_wrong_password_rate_limited()` (6th try returns the "Too many tries" msg).
  - `test_verify_token_single_use()` and `test_verify_token_expired()` (TS_NOW + 86401).
  - `test_reset_token_expires_after_1h()`, `test_reset_changes_password()`.
  - `test_csrf_required()`: `require_csrf()` with wrong header throws/returns 403 marker.
  - `test_signup_bad_captcha_refused()`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3:** Implement `auth.php`.
- [ ] **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `"membership: accounts, sessions, csrf"`.

### Task 4: Access rule, auth-check, subdomain gate

**Files:**
- Create: `api/lib/access.php`, `tests/access_test.php`, `demo-placeholder/index.html` (one "Demo coming soon" paper card page, served by every demo subdomain until its real app lands in Phase 3)
- Modify: `deploy/nginx.conf`

**Interfaces:**
- Consumes: `current_user()`.
- Produces:
  - `user_status(array $u): array{state:'trial'|'active'|'expired'|'blocked'|'unverified', ends:int|null, days_left:int}`
  - `allowed(array $u, string $slug): bool` — rule from spec: verified, not blocked, (now < trial_ends → all `demo` slugs) or (now < plan_ends and slug in that plan's `projects_json`, plan active or not). `case`/unknown slugs always false.
  - `host_slug(string $host): ?string` — map bill→gst-bill, tally→tally-web, hrms→hrms, erp→endosmart-erp, tview→tview (first label of `*.thesunny.in`, anything else null).
  - `auth_check(string $host): never` — slug via `host_slug`; 204 when allowed, 401 when no session, 403 otherwise; header `Cache-Control: no-store`.
- nginx (one server block per demo host inside Mailcow nginx custom conf, proxied to container `thesunny-demos`):
  ```
  location / { auth_request /_auth; error_page 401 = @login; error_page 403 = @desk; proxy_pass http://<app-or-placeholder>; }
  location = /_auth { internal; include fastcgi_params; fastcgi_param SCRIPT_FILENAME /var/www/api/index.php;
    fastcgi_param REQUEST_URI /api/auth-check; fastcgi_param HTTP_HOST $host; fastcgi_pass thesunny-php:9000; }
  location @login { return 302 https://thesunny.in/login.html?next=https://$host$request_uri; }
  location @desk  { return 302 https://thesunny.in/desk.html?locked=$host; }
  ```

- [ ] **Step 1: Failing tests:** `test_trial_user_allowed_all_demos()` (all 5 slugs), `test_host_slug_map()` (`bill.thesunny.in`→`gst-bill`, `evil.com`→null, `mail.thesunny.in`→null), `test_case_slug_never_allowed()` (`remote-portal`), `test_expired_trial_refused()`, `test_paid_plan_allows_listed_slug_only()` (plan with `["gst-bill"]` → hrms false), `test_inactive_plan_still_valid_until_plan_ends()`, `test_blocked_user_refused()`, `test_auth_check_no_store_header()`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `"membership: access rule + /app gate"`.

### Task 5: Front controller, member API, account pages, catalogue

**Files:**
- Create: `api/index.php`, `api/lib/member.php`, `tests/member_test.php`, `site/js/account.js`
- Modify: `build.js` (pages + catalogue + header key), `site/css/style.css` (desk/plan card styles)

**Interfaces:**
- Consumes: Tasks 1–4.
- Produces routes (all JSON; POST ones except signup/login/forgot/reset/verify need CSRF):
  `POST /api/captcha`, `POST /api/signup`, `POST /api/verify`, `POST /api/login`, `POST /api/logout`, `POST /api/forgot`, `POST /api/reset`, `GET /api/me`, `GET /api/catalogue`, `GET /api/plans`, `GET /api/auth-check` (internal).
  - `me(): array{name,email,status:{state,ends,days_left},plan:?{name,ends},projects:[{slug,title,allowed}],csrf}` (401 when logged out)
  - `catalogue(): array` — all `demo` + `case` projects with kind, title, blurb, image
  - `plans_public(): array` — active plans: name, price_rupees, days, project titles
- Pages built by `build.js` (all in theme, `noindex` except catalogue): `signup.html`, `login.html`, `verify.html`, `forgot.html`, `reset.html`, `desk.html` (brass gauge for days left, project keys "Open demo" / locked), `plans.html` (plan cards; button text "Pay by UPI / bank — contact me" linking to `/contact.html?topic=plan` in Phase 1).
- `projects.html`: five demo cards first ("Try free for 90 days" → `/signup.html`, or `https://<host>/` when `GET /api/me` says logged in), then case files; **remove CASE 06 marketplace**.
- Header nav gains a `Login` key that `account.js` swaps to `My desk` when logged in.

- [ ] **Step 1: Failing tests:** `test_me_logged_out_401()`, `test_me_shows_days_left()` (verified user, `days_left` == 90), `test_catalogue_has_no_excluded_projects()`, `test_plans_public_rupees()` (Monthly → 499).
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement `index.php`, `member.php`, pages, `account.js`. **Step 4:** Run → PASS; `node build.js` succeeds; local preview shows pages without overflow at 390 px (existing `cdp-shot.js`).
- [ ] **Step 5:** Commit `"membership: member api + account pages + catalogue"`.

### Task 6: Admin — login with TOTP, plans, users, payments, settings

**Files:**
- Create: `api/lib/totp.php`, `api/lib/admin.php`, `api/tools/admin-create.php`, `tests/totp_test.php`, `tests/admin_test.php`, `site/js/admin.js`
- Modify: `api/index.php` (admin routes), `build.js` (`admin.html`, `noindex`, not linked anywhere)

**Interfaces:**
- Produces:
  - `totp_now(string $b32secret, ?int $t=null): string` (RFC 6238, SHA1, 6 digits, 30 s), `totp_verify(string $b32, string $code, int $window=1): bool`, `b32_random(int $bytes=20): string`
  - `admin_login(array $in): array` (user, password, code) → session row with `is_admin=1`; 5 fails/15 min lock; `require_admin(): void`
  - `plans_list(): array`, `plan_save(array $in): array` (id optional; name, price_rupees, days ≥1, projects[] ⊆ demo slugs, active, sort), `plan_toggle(int $id): array`
  - `users_list(array $q): array` (search email/name, filter state), `user_extend_trial(int $id, int $days): array` (new end = max(now, trial_ends) + days), `user_set_plan(int $id, int $planId, ?int $ends=null): array` (default ends = now + plan.days), `user_block(int $id, bool $on): array`, `user_resend_verify(int $id): array`
  - `payments_list(): array`, `payment_add_manual(array $in): array` (user_id, plan_id, amount_rupees, ref) → also calls `user_set_plan`
  - `settings_get(): array`, `settings_save(array $in): array` (trial_days 1–365, reminders on/off)
- Routes under `/api/admin/*`, all `require_admin()` + CSRF except `POST /api/admin/login`.
- `admin-create.php` CLI: `php api/tools/admin-create.php <user>` prompts password, prints `otpauth://totp/thesunny.in:<user>?secret=...&issuer=thesunny.in` for Google Authenticator. Secret written only to DB.

- [ ] **Step 1: Failing tests:** `test_totp_rfc6238_vector()` (secret `GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ`, t=59 → `287082`), `test_admin_needs_code()`, `test_member_session_cannot_call_admin()`, `test_plan_save_rejects_case_slug()`, `test_extend_trial_on_expired_user_counts_from_now()`, `test_manual_payment_sets_plan()`, `test_settings_trial_days_bounds()` (0 and 366 refused).
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement + `admin.html` (tabs: Plans, Users, Payments, Settings; brass/paper styling). **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `"membership: admin with 2-step login"`.

### Task 7: Reminder emails (daily cron)

**Files:**
- Create: `api/cron.php`, `api/lib/reminders.php`, `tests/reminders_test.php`

**Interfaces:**
- Produces: `reminders_run(): array{sent:int}` — for each verified, not-blocked user, using the later of trial_ends / plan_ends: send kind `7d` when 6–7 days left, `1d` when ≤1 day left, `expired` within 1 day after end; each kind once per end date (`mail_log(user_id, kind, sent_at)` + end timestamp in kind key, e.g. `7d:1797759748`). Skipped when setting `reminders` = `off`.
- Mail texts (English, short): subject `Your thesunny.in trial ends in 7 days` / `…ends tomorrow` / `Your thesunny.in access has ended`, body with link `https://thesunny.in/plans.html`.

- [ ] **Step 1: Failing tests:** `test_7_day_mail_once()` (run twice → 1 mail), `test_1_day_and_expired()`, `test_reminders_off()`, `test_new_plan_end_resets_reminders()`.
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Run → PASS.
- [ ] **Step 5:** Commit `"membership: reminder emails"`.

### Task 8: Legal text, sitemap, deploy, live checks

**Files:**
- Modify: `build.js` (privacy: accounts, trial, payments, data kept until account deletion on request; terms: trial 90 days, plans, manual payment, refunds "within 7 days of payment if the demo access was not used", demo data resets), sitemap adds `plans` only (account/admin pages are noindex and stay out), `deploy/docker-compose.yml` (php volumes `./data:/var/www/data`, env `TS_DB=/var/www/data/app.sqlite`), `deploy/nginx.conf` (`location /api/ { fastcgi → index.php }`, keep `/send.php`, add `X-Robots-Tag noindex` for `/admin.html`, `/desk.html`, account pages)

- [ ] **Step 1:** Full local test run → all PASS; `node build.js`; local preview + mobile audit (390 px) + contrast audit (`cdp-audit.js`) show no new issues.
- [ ] **Step 2:** Ask owner for deploy go-ahead. Then on server: backup `/opt/thesunny` to `/root/thesunny-backup-<date>-membership.tgz`; create `/opt/thesunny/data` owned by uid 82 (www-data in alpine), mode 750; copy files; `docker compose up -d`; `nginx -t` + reload; run `php /var/www/api/cron.php` once (expect `sent:0`).
- [ ] **Step 2b:** Cloudflare: A records bill/tally/hrms/erp/tview → 137.23.55.233 (grey cloud). Mailcow: append the 5 hosts to ADDITIONAL_SAN (backup mailcow.conf first), `docker compose up -d acme-mailcow`, wait for the cert; add `data/conf/nginx/thesunny-demos.conf` server blocks (443, Mailcow cert, auth_request, placeholder upstream). Check each host serves the placeholder only when logged in.
- [ ] **Step 3:** Host crontab: `15 9 * * * docker exec thesunny-php php /var/www/api/cron.php >> /var/log/thesunny-cron.log 2>&1` (09:15 IST server time).
- [ ] **Step 4:** Owner runs `admin-create.php` over SSH session I open (password typed by owner, never in chat); scans QR/URI into Google Authenticator.
- [ ] **Step 5: Live checks (headless Chrome, host-resolver to 137.23.55.233):** signup with a test address `@thesunny.in` → verify mail arrives in Mailcow → login → `/desk.html` shows 90 days → `https://bill.thesunny.in/` 200 → `/app`-style refusal for an expired test user → logout → `bill.thesunny.in` redirects to thesunny.in login. Contact form still delivers. Then delete the test user from admin.
- [ ] **Step 6:** Commit `"membership: phase 1 live"`; update memory note.

---

Phases 2 (Razorpay) and 3 (real demo copies: GST Bill, Tally Web with fake Tally XML responder, HRMS with fresh Postgres + fake data, EndoSmart ERP on a separate Firebase project + fake data) get their own plans after Phase 1 is live.
