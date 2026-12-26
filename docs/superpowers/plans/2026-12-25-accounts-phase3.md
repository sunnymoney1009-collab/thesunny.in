# thesunny.in Accounts, Dashboard v2 & Support (SaaS Phase 3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One thesunny.in account with mobile + 6-digit email OTP, sessions and login history, a per-project trial model (`trial_mode`), roles (Super Admin / Project Admin / Customer), "My Dashboard" v2 with notifications and support tickets, an audit log, admin reports, and a WhatsApp button.

**Architecture:** Everything stays in the existing PHP 8.3 + SQLite API (`api/lib/*.php`, routes in `api/lib/router.php`) and the static pages from `build.js`. New tables are added by `migrate()` with `CREATE TABLE IF NOT EXISTS` and guarded `ALTER TABLE ADD COLUMN`; existing users, sessions, plans and payments keep working unchanged. Access to a project is decided by one function `project_access()` that combines the account trial, the new `subscriptions` rows, and the paid plan. The dashboard gets its own script `site/js/desk.js`; the admin page grows new tabs and a limited "project admin" mode.

**Tech Stack:** PHP 8.3, SQLite (PDO), plain JS (no framework), `build.js` (Node 24), tests `sh tests/run.sh` (PHP, baseline 154) + `node --test tests/*.test.js` (baseline 48).

**Spec:** `docs/superpowers/specs/2026-12-25-saas-platform-design.md` — sections C, D, H, I (WhatsApp only) and Phase 3.

## Global Constraints
- Signup fields: name, email, mobile, password, confirm password. Mobile is stored and shown, **never OTP-verified** (no SMS).
- Email OTP: 6 digits, valid 10 minutes, 5 wrong tries then that code is dead, resend allowed only after 60 seconds. The old `/verify.html?t=…` link keeps working for mails already sent.
- `trial_mode` setting = `account` (default: one trial from email confirmation, as today) or `project` (each project's trial starts on its activation). Trial length = existing setting `trial_days` (90).
- `subscriptions(user_id, project_slug, status trial|active|expired|revoked, starts, ends, plan_id)`, one row per user+project.
- Roles: users.role `customer` | `project_admin`. The existing `/admin` login (password + TOTP, `admin` table) **is** the Super Admin; no member account can become Super Admin.
- Project Admin sees only assigned projects: those projects' users, their tickets, and editing their project page text/media. Never plans, payments, settings, other projects, or audit.
- After expiry nothing is deleted; access is just closed (read-only in real apps comes in Phase 4).
- Admin never browses customer data. Support = tickets, email, WhatsApp.
- `audit_log(actor, action, target, ip, at)` for **every** admin and project-admin POST action.
- Tickets: `open | answered | closed`; new ticket and customer reply mail the admin inbox `info@thesunny.in` (reply-to = customer); admin reply mails the customer and adds a notification.
- Notifications: to one user or to all (`user_id NULL`); text ≤ 200; link empty, a site path (`/x`, never `//`), or `https://thesunny.in/…` / `https://<sub>.thesunny.in/…`.
- WhatsApp floating button only when the owner has set the number in admin Settings (digits, 10–15 after removing `+`, spaces, dashes); link `https://wa.me/<digits>`.
- Every value printed into HTML is escaped (`esc()` in JS, `h()` in PHP). No inline `<script>` (CSP `script-src 'self'`). Same look: classes from `site/css/style.css`, small additions allowed. Bump `V` in `build.js` to `17`.
- Prepared SQL only. Every member POST needs `require_csrf()`, every admin POST `require_admin(true)`, every project-admin POST `require_padmin(true)`.
- Public pages English; member area English (Hinglish allowed but not required).
- Server changes are not part of this plan (deploy is done after the owner's OK, with backup first).

## Rulings (planner)
- **R1 Super Admin = admin table.** `role` has only `customer|project_admin`. Cost if wrong: a later "promote member to super admin" needs a new column value.
- **R2 Project admins log in with their normal member account** (email + password) and open `/admin`, which shows a limited mode. No TOTP for them in Phase 3. Cost: weaker login for a scoped role; can add TOTP later.
- **R3 Paid plans stay on `users.plan_id/plan_ends`** (payments code unchanged); `user_set_plan` additionally upserts `subscriptions` rows `status='active'` for the plan's projects so reports and the dashboard see them. `project_access()` still reads the plan from `users`.
- **R4 Account mode needs no activation:** every trial-eligible project opens while `users.trial_ends > now`. Rows are only created by activation (project mode), plan grant, admin revoke/extend. Existing users need no data migration.
- **R5 Switching to project mode** gives users without a row a fresh per-project trial on activation (one per project, never a second). Admin Settings shows this as a hint. Cost: an expired account-mode user gets new trials after a switch — the owner's choice.
- **R6 "Users of a project"** (for project admins and usage) = users with a `subscriptions` row for it or a `usage` row for it.
- **R7 Usage** is recorded by `auth_check` (demo hosts) at most once per user+project per 5 minutes; "Recently opened" reads it. Phase 4 SSO will add to the same table.
- **R8 Mobile normalisation:** remove spaces, dashes, dots, brackets; exactly 10 digits starting 6–9 becomes `+91XXXXXXXXXX`; otherwise must match `^\+[0-9]{10,15}$`; else "Please give a valid mobile number."

## Review Focus
1. OTP guessing: after 5 wrong codes, even the right code must fail until a new code is sent; resend inside 60 s is refused. → Task 1 tests `otp_dies_after_5_wrong`, `otp_resend_waits_60s`.
2. One customer touching another's data by id: reading/replying/closing someone else's ticket, ending someone else's session, reading someone else's notification. → Task 2 `end_session_of_other_user_refused`, Task 4 `ticket_of_other_user_404`.
3. Project admin going outside the assignment: other project's users/tickets/page, or changing kind/hosts/published/trial flag. → Task 6 tests.
4. CSV export opened in Excel: a name like `=HYPERLINK("http://x")` must not become a formula. → Task 5 `csv_neutralises_formulas`.
5. Notification or ticket text with `<script>` / link `javascript:` or `//evil.com`: refused or shown as text. → Task 4 `notify_rejects_bad_link`, Task 8 node test that desk.js uses `esc(` for every interpolation.

---

## File Structure
- `api/lib/db.php` — modify: new tables/columns in `migrate()`.
- `api/lib/auth.php` — modify: signup (mobile, confirm), OTP, session meta, login history.
- `api/lib/profile.php` — create: profile, password change, sessions list/end, own login history, `device_label`.
- `api/lib/subs.php` — create: `trial_mode`, `project_access`, `project_activate`, subscription admin actions, `usage_touch`.
- `api/lib/access.php` — modify: `allowed()` → `project_access()`; `auth_check` records usage.
- `api/lib/support.php` — create: tickets + notifications.
- `api/lib/audit.php` — create: `audit`, `audit_list`.
- `api/lib/reports.php` — create: monthly report, users CSV, usage per project, login history (admin).
- `api/lib/padmin.php` — create: project-admin guard and scoped actions.
- `api/lib/admin.php`, `member.php`, `reminders.php`, `router.php`, `api/cron.php`, `api/lib/http.php` — modify.
- `build.js` — signup/verify/desk/admin markup, WhatsApp placeholder, `V = '17'`, desk loads `desk.js`.
- `site/js/account.js` (signup/verify/OTP), `site/js/desk.js` (new), `site/js/admin.js`, `site/js/main.js` (WhatsApp), `site/css/style.css`.
- Tests: `tests/otp_test.php`, `tests/profile_test.php`, `tests/subs_test.php`, `tests/support_test.php`, `tests/audit_test.php`, `tests/padmin_test.php`; additions to `tests/auth_test.php` helpers, `tests/site.test.js`.

---

### Task 1: Schema, signup with mobile, email OTP, login history

**Files:** Modify `api/lib/db.php`, `api/lib/auth.php`, `api/lib/router.php`, `tests/auth_test.php`. Create `tests/otp_test.php`.

**Interfaces:**
- Produces (schema, all in `migrate()`):
  - `users` + columns `mobile TEXT`, `role TEXT NOT NULL DEFAULT 'customer'` (values `customer|project_admin`, checked in code), `google_sub TEXT` (unused until Phase 7). Add each only if missing (`PRAGMA table_info`).
  - `sessions` + columns `ip TEXT`, `ua TEXT`, `created_at INTEGER`, `last_seen INTEGER`.
  - `otps(user_id INTEGER PRIMARY KEY, code_hash TEXT NOT NULL, expires INTEGER NOT NULL, tries INTEGER NOT NULL DEFAULT 0, sent_at INTEGER NOT NULL)`.
  - `login_history(id INTEGER PRIMARY KEY, user_id INTEGER, email TEXT NOT NULL, ok INTEGER NOT NULL, reason TEXT NOT NULL, ip TEXT, ua TEXT, at INTEGER NOT NULL)` + index `(user_id, at)`.
  - Also created here for later tasks: `subscriptions(id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, status TEXT NOT NULL CHECK (status IN ('trial','active','expired','revoked')), starts INTEGER NOT NULL, ends INTEGER NOT NULL, plan_id INTEGER, UNIQUE(user_id, project_slug))`, `usage(user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, day TEXT NOT NULL, hits INTEGER NOT NULL DEFAULT 0, last_at INTEGER NOT NULL, PRIMARY KEY(user_id, project_slug, day))`, `tickets(id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, project_slug TEXT, subject TEXT NOT NULL, status TEXT NOT NULL CHECK (status IN ('open','answered','closed')), created INTEGER NOT NULL, updated INTEGER NOT NULL)`, `ticket_msgs(id INTEGER PRIMARY KEY, ticket_id INTEGER NOT NULL, author TEXT NOT NULL CHECK (author IN ('user','admin','padmin')), author_id INTEGER NOT NULL, body TEXT NOT NULL, at INTEGER NOT NULL)`, `notifications(id INTEGER PRIMARY KEY, user_id INTEGER, text TEXT NOT NULL, link TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL)`, `notification_reads(user_id INTEGER NOT NULL, notification_id INTEGER NOT NULL, PRIMARY KEY(user_id, notification_id))`, `audit_log(id INTEGER PRIMARY KEY, actor TEXT NOT NULL, action TEXT NOT NULL, target TEXT NOT NULL DEFAULT '', ip TEXT, at INTEGER NOT NULL)`, `project_admins(user_id INTEGER NOT NULL, project_slug TEXT NOT NULL, PRIMARY KEY(user_id, project_slug))`.
  - Seed adds `trial_mode = 'account'` (INSERT OR IGNORE).
- `norm_mobile(string $m): ?string` — Ruling R8.
- `signup(array $in)` now needs `mobile` and `password2`; messages `Please give a valid mobile number.`, `Passwords do not match.`; on success sends the OTP mail (not the link) and returns `['ok'=>true,'otp'=>true,'email'=>…,'msg'=>'We sent a 6-digit code to your email.']`. Same answer for an existing unverified email (new code if 60 s passed). For an existing verified email: same answer, no mail (no enumeration).
- `otp_send(array $u): bool` — false (no mail) if the last code was sent < 60 s ago; else new random 6-digit code (`random_int`, zero-padded), stores `hash('sha256', $uid . ':' . $code)`, expires now+600, tries 0; mail subject `Your thesunny.in confirmation code`, body has the code and "valid for 10 minutes".
- `otp_verify(array $in): array` — input `email`, `code`. Wrong/expired/unknown → `['ok'=>false,'msg'=>'That code is not right or has expired.']`, increments tries; at tries ≥ 5 the code is refused even if right (`'Too many wrong codes. Send a new code.'`). Right → same effect as `verify_email` (verified_at, trial_ends), deletes the otp row, starts a member session, returns `['ok'=>true,'csrf'=>…,'msg'=>'Email confirmed. Your free trial has started.']`.
- `otp_resend(array $in): array` — input `email`; always `['ok'=>true,'msg'=>'If the email needs a code, a new one is on its way.']` unless the 60 s wait applies to an existing unverified user → `['ok'=>false,'msg'=>'Please wait a minute before asking for a new code.','wait'=>secondsLeft]`.
- `login()` for an unverified user: calls `otp_send`, returns `['ok'=>false,'otp'=>true,'msg'=>'Please confirm your email. We sent you a code.']`.
- `login_log(?int $uid, string $email, bool $ok, string $reason): void` — reasons `ok`, `bad_password`, `unknown`, `unverified`, `blocked`, `rate_limited`. Called on every login outcome.
- `session_start_for()` stores ip (`client_ip()`), ua (`$_SERVER['HTTP_USER_AGENT']`, ≤ 200 chars), created_at, last_seen. `current_session()` updates `last_seen` when it is ≥ 300 s old.
- Routes: `POST /api/otp/verify`, `POST /api/otp/resend`.

- [ ] **Step 1: Update test helper + write failing tests.** In `tests/auth_test.php` change `do_signup()` to send `mobile => '9876543210'`, `password2 => $pass`, and `signed_up_verified()` to verify with the OTP from the last mail (`last_otp()` reads `/\b(\d{6})\b/`). Keep existing tests passing. In `tests/otp_test.php`:

```php
function test_signup_needs_valid_mobile() { with_key(); $c = captcha_new(); $r = call('signup', ['name'=>'A B','email'=>'a@b.co','mobile'=>'12345','password'=>'secret123','password2'=>'secret123','captcha'=>cap_answer($c),'ctoken'=>$c['token']]); assert_eq('Please give a valid mobile number.', $r['msg']); }
function test_signup_passwords_must_match() { /* same call as above with a valid mobile and password2 'secret124' → $r */ assert_eq('Passwords do not match.', $r['msg']); }
function test_norm_mobile_forms() { assert_eq('+919876543210', norm_mobile('98765 43210')); assert_eq('+447911123456', norm_mobile('+44 7911-123456')); assert_eq(null, norm_mobile('5876543210')); assert_eq(null, norm_mobile('+12')); }
function test_signup_mails_6_digit_code() { $r = do_signup(); assert_eq(true, $r['otp']); assert_true(preg_match('/\b\d{6}\b/', end($GLOBALS['TS_MAIL_FAKE'])[2]) === 1); assert_eq('+919876543210', db()->query('SELECT mobile FROM users')->fetchColumn()); }
function test_otp_verify_starts_trial_and_session() { $GLOBALS['TS_NOW']=1800000000; do_signup(); $r = call('otp_verify', ['email'=>'sunny@mail.com','code'=>last_otp()]); assert_eq(true, $r['ok']); assert_true(!empty($GLOBALS['TS_COOKIE_OUT']['ts_sess'])); assert_eq(90*86400, (int)db()->query('SELECT trial_ends FROM users')->fetchColumn() - 1800000000); }
function test_otp_expires_after_10_min() { $GLOBALS['TS_NOW']=1800000000; do_signup(); $c = last_otp(); $GLOBALS['TS_NOW'] += 601; assert_eq(false, call('otp_verify', ['email'=>'sunny@mail.com','code'=>$c])['ok']); }
function test_otp_dies_after_5_wrong() { do_signup(); $c = last_otp(); $bad = $c === '000000' ? '111111' : '000000'; for ($i=0;$i<5;$i++) call('otp_verify', ['email'=>'sunny@mail.com','code'=>$bad]); assert_eq(false, call('otp_verify', ['email'=>'sunny@mail.com','code'=>$c])['ok']); }
function test_otp_resend_waits_60s() { $GLOBALS['TS_NOW']=1800000000; do_signup(); $n = count($GLOBALS['TS_MAIL_FAKE']); assert_eq(false, call('otp_resend', ['email'=>'sunny@mail.com'])['ok']); $GLOBALS['TS_NOW'] += 61; assert_eq(true, call('otp_resend', ['email'=>'sunny@mail.com'])['ok']); assert_eq($n+1, count($GLOBALS['TS_MAIL_FAKE'])); }
function test_old_code_dead_after_resend() { $GLOBALS['TS_NOW']=1800000000; do_signup(); $old = last_otp(); $GLOBALS['TS_NOW'] += 61; call('otp_resend', ['email'=>'sunny@mail.com']); if ($old !== last_otp()) assert_eq(false, call('otp_verify', ['email'=>'sunny@mail.com','code'=>$old])['ok']); }
function test_old_verify_link_still_works() { do_signup(); $t = token_issue('verify', (int)db()->query('SELECT id FROM users')->fetchColumn(), VERIFY_TTL); assert_eq(true, call('verify_email', $t)['ok']); }
function test_resend_unknown_email_same_answer_no_mail() { $n = count($GLOBALS['TS_MAIL_FAKE']); assert_eq(true, call('otp_resend', ['email'=>'nobody@x.co'])['ok']); assert_eq($n, count($GLOBALS['TS_MAIL_FAKE'])); }
function test_login_unverified_sends_code() { $GLOBALS['TS_NOW']=1800000000; do_signup(); $GLOBALS['TS_NOW'] += 61; $r = call('login', ['email'=>'sunny@mail.com','password'=>'secret123']); assert_eq(true, $r['otp']); }
function test_login_history_records_success_and_fail() { signed_up_verified(); call('login', ['email'=>'sunny@mail.com','password'=>'wrongpass']); call('login', ['email'=>'sunny@mail.com','password'=>'secret123']); assert_eq(['bad_password','ok'], db()->query('SELECT reason FROM login_history ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)); }
function test_migrate_adds_columns_to_old_users_table() { /* fresh :memory: DB with the pre-Phase-3 users + sessions DDL (copy from git show master:api/lib/db.php), one user row; migrate(); seed(); */ assert_eq('customer', db()->query('SELECT role FROM users')->fetchColumn()); }
```
(The two `/* */` bodies follow the line above them; the implementer writes the setup.)

- [ ] **Step 2: Run** `sh tests/run.sh otp` — Expected: FAIL (`norm_mobile` / `otp_verify` not defined).
- [ ] **Step 3: Implement** the Interfaces above in `db.php`, `auth.php`, `router.php`.
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all pass (154 old + new).
- [ ] **Step 5: Commit** `git add api tests && git commit -m "accounts: mobile, email OTP, session meta, login history"`

### Task 2: Profile, password change, sessions

**Files:** Create `api/lib/profile.php`, `tests/profile_test.php`. Modify `api/lib/router.php`.

**Interfaces:**
- Consumes: Task 1 session columns, `login_history`, `norm_mobile`.
- `profile_save(array $u, array $in): array` — `name` (2–80, newlines stripped), `mobile` (R8). Email cannot change.
- `password_change(array $u, array $in): array` — `current`, `password`, `password2`; wrong current → `'Current password is not right.'`; on success updates hash and deletes the user's **other** member sessions (keeps the current one).
- `sessions_mine(array $u): array` — list `[id (sessions rowid), device (device_label(ua)), ip, created_at, last_seen, current bool]`, member sessions only, not expired, newest first.
- `session_end(array $u, int $id): array` — deletes only if that rowid belongs to `$u` and `is_admin = 0`; otherwise `['ok'=>false,'msg'=>'Session not found.']`. Ending the current one logs out.
- `sessions_end_others(array $u): array` — deletes every member session of `$u` except the current.
- `logins_mine(array $u): array` — last 20 `login_history` rows for the user (`at, ok, reason, ip, device`).
- `device_label(string $ua): string` — `"<Browser> on <OS>"`; browsers checked in order Edge (`Edg/`), Chrome, Firefox, Safari, else `Browser`; OS Windows, Android, iPhone/iPad → `iOS`, Mac, Linux, else `Unknown`. Empty ua → `Unknown device`.
- Routes (member, POST with `require_csrf()`; 401 when logged out): `POST /api/profile`, `POST /api/password`, `GET /api/sessions`, `POST /api/session-end` (`id`), `POST /api/sessions-end-others`, `GET /api/logins`.

- [ ] **Step 1: Write failing tests** in `tests/profile_test.php`: `profile_save_updates_name_and_mobile`, `profile_save_rejects_bad_mobile`, `password_change_needs_current`, `password_change_keeps_current_session_ends_others` (two logins, change from the first → first still `current_user()`, second cookie gives null), `sessions_mine_lists_device` (`ua` 'Mozilla/5.0 (Windows NT 10.0) Chrome/120' → `Chrome on Windows`, `current` true), `end_session_of_other_user_refused` (user B's rowid from user A → ok false, B's session still valid), `end_others_keeps_current`, `logins_mine_only_own` (A sees none of B's rows), `device_label_cases` (Edge/Windows, Chrome/Android, Safari/iOS, Firefox/Linux, '' → `Unknown device`).
- [ ] **Step 2: Run** `sh tests/run.sh profile` — Expected: FAIL (undefined functions).
- [ ] **Step 3: Implement** `profile.php` + routes.
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "accounts: profile, password change, sessions and login history for members"`

### Task 3: Subscriptions, trial_mode, project access, usage

**Files:** Create `api/lib/subs.php`, `tests/subs_test.php`. Modify `api/lib/access.php`, `api/lib/admin.php` (`user_set_plan`, settings), `api/lib/member.php` (`me()`), `api/lib/reminders.php`, `api/cron.php`, `api/lib/router.php`.

**Interfaces:**
- Consumes: Task 1 tables.
- `trial_mode(): string` — `'project'` only when the setting is exactly that, else `'account'`.
- `project_access(array $u, string $slug): array` — `['state' => 'trial'|'active'|'expired'|'revoked'|'none'|'locked', 'ends' => ?int, 'days_left' => int, 'can_activate' => bool]`. Order: not a saas/demo project, unverified or blocked → `locked`; row status `revoked` → `revoked`; active plan whose `projects_json` has the slug → `active` (ends `plan_ends`); account mode → `trial` if `trial_ends > now`, else `expired`; project mode → row with `ends > now` → `trial`, row ended → `expired`, no row → `none` with `can_activate = trial_eligible`. `days_left` = ceil(seconds/86400), 0 when not open.
- `allowed(array $u, string $slug): bool` — now `in_array(project_access(...)['state'], ['trial','active'])`. Existing access tests must still pass unchanged (account mode default).
- `project_activate(array $u, string $slug): array` — project mode only (account mode → `['ok'=>true,'msg'=>'Already open with your account trial.']`, no row). Needs `trial_eligible = 1` and no existing row (a second trial is refused: `'The free trial for this project was already used.'`). Inserts `status trial, starts now, ends now + trial_days*86400`. Route `POST /api/activate` (`slug`, CSRF).
- Admin (all `require_admin(true)`): `sub_revoke(int $uid, string $slug)` (upsert status revoked), `sub_restore(int $uid, string $slug)` (revoked → `trial`; ends unchanged), `sub_extend(int $uid, string $slug, int $days)` (1–3650; ends = max(ends, now) + days; status `trial` unless `active`; creates the row if missing with starts now), `user_revoke_trial(int $uid)` (account mode trial: `trial_ends = now`). Routes `POST /api/admin/sub-revoke`, `sub-restore`, `sub-extend`, `user-revoke-trial`; `GET /api/admin/user?id=` → `['ok', 'user' (no pass_hash), 'subs', 'logins' (last 50), 'usage' (per project: days, hits, last_at)]`.
- `user_set_plan()` also upserts `subscriptions` rows `status 'active', starts now, ends plan_ends, plan_id` for each slug in the plan (R3).
- `usage_touch(int $uid, string $slug): void` — upsert today's (`date('Y-m-d', now())`) row; `hits + 1` only if `last_at <= now - 300`; always sets `last_at` when it counts. `auth_check` calls it when access is allowed.
- `recent_projects(int $uid, int $n = 5): array` — slugs by latest `last_at`.
- `me()` adds: `mobile`, `role`, `trial_mode`, `unread` (count, from Task 4 — return 0 until Task 4 adds `notifications_unread()`; Task 4 wires it), `recent` (slugs), and each project gains `access` (the array above), `trial_eligible`, `blurb`. `allowed` stays for `account.js`.
- Settings: `settings_get` adds `trial_mode`; `settings_save` accepts `trial_mode` `account|project` (anything else → `'Trial mode must be account or project.'`).
- Reminders: in project mode also mail per subscription row (`status trial`) with `mail_log.kind = "<7d|1d|expired>:<slug>:<ends>"`, subject `Your <Project title> trial ends in 7 days` / `… ends tomorrow` / `Your <Project title> trial has ended`. Account-mode behaviour unchanged.
- `cron.php`: `UPDATE subscriptions SET status='expired' WHERE status='trial' AND ends < now`; delete `login_history` older than 90 days.

- [ ] **Step 1: Write failing tests** in `tests/subs_test.php`: `account_mode_existing_trial_user_unchanged` (verified user, no rows → `trial`, `allowed` true), `account_mode_expired`, `project_mode_needs_activation` (state `none`, `can_activate` true, `allowed` false), `activate_gives_trial_days` (ends − now = 90×86400), `activate_twice_refused_after_expiry`, `activate_case_project_refused`, `revoked_beats_trial_and_plan`, `restore_after_revoke`, `extend_creates_or_extends_row`, `plan_gives_active_and_rows` (user_set_plan → state `active`, rows status active for plan slugs), `usage_touch_counts_once_per_5_min` (touch at t, t+100, t+301 → hits 2), `auth_check_records_usage`, `recent_projects_order`, `project_mode_reminder_per_project` (row ending in 7 days → one mail with project title; second run no mail), `settings_rejects_bad_trial_mode`, `admin_user_detail_has_no_pass_hash`.
- [ ] **Step 2: Run** `sh tests/run.sh subs` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all pass (old access/admin/reminders/pay tests unchanged).
- [ ] **Step 5: Commit** `git commit -m "subscriptions: trial_mode, per-project access, activation, usage"`

### Task 4: Support tickets and notifications

**Files:** Create `api/lib/support.php`, `tests/support_test.php`. Modify `api/lib/router.php`, `api/lib/member.php` (`unread`).

**Interfaces:**
- `ticket_create(array $u, array $in): array` — `subject` 3–120, `body` 2–4000, `project` empty or a published project slug; max 5 tickets per user per hour (`rate` key `ticket:<uid>`, msg `'Too many new tickets. Please wait a while.'`). Mails `info@thesunny.in`, subject `[Ticket #<id>] <subject>`, reply-to customer. Returns `['ok'=>true,'id'=>…]`.
- `tickets_mine(array $u): array` — own tickets newest first `[id, subject, project_slug, status, updated]`.
- `ticket_get(array $u, int $id): ?array` — own ticket with `msgs` (`author, body, at`; author names: `You` / `Support`), else null (route answers 404 `Ticket not found.`).
- `ticket_reply(array $u, int $id, string $body): array` — own ticket only; reopens (`open`), mails admin; max 30 messages per user per hour.
- `ticket_close(array $u, int $id): array` — own ticket only.
- Staff side (used by admin now, project admin in Task 6): `tickets_staff(?array $slugs, string $status = ''): array` (null = all; else only those project slugs), `ticket_get_staff(int $id, ?array $slugs): ?array` (includes customer name + email), `ticket_reply_staff(int $id, string $body, string $author, int $authorId, ?array $slugs): array` (status `answered`, mails the customer `Reply to your ticket #<id>` with a link `https://thesunny.in/desk.html#tickets`, adds a notification for the customer with link `/desk.html#tickets`), `ticket_status_staff(int $id, string $status, ?array $slugs): array`.
- `notify(?int $uid, string $text, string $link = ''): array` — text 1–200 (newlines stripped), link rule from Global Constraints (`notify_link_ok(string $l): bool`), else `['ok'=>false,'msg'=>'Link must be a thesunny.in address.']`.
- `notifications_mine(array $u): array` — `['ok', 'items' => last 30 of (own + broadcasts created at/after the user's created_at) with read bool, 'unread' => int]`. `notifications_read_all(array $u)`. `notifications_unread(array $u): int` used by `me()`.
- Routes, member (CSRF on POST): `GET /api/tickets`, `GET /api/ticket?id=`, `POST /api/ticket-new`, `POST /api/ticket-reply`, `POST /api/ticket-close`, `GET /api/notifications`, `POST /api/notifications-read`. Admin: `GET /api/admin/tickets?status=`, `GET /api/admin/ticket?id=`, `POST /api/admin/ticket-reply`, `POST /api/admin/ticket-status`, `POST /api/admin/notify` (`user_id` 0 = all, `text`, `link`).

- [ ] **Step 1: Write failing tests**: `ticket_create_mails_admin` (to `info@thesunny.in`, reply-to customer), `ticket_limits` (subject too short, 6th ticket in an hour refused), `ticket_of_other_user_404` (B's `ticket_get`/`ticket_reply`/`ticket_close` on A's id → null / ok false; A's ticket unchanged), `staff_reply_marks_answered_mails_and_notifies`, `customer_reply_reopens`, `staff_scope_hides_other_projects` (`tickets_staff(['hrms'])` excludes a gst-bill ticket, `ticket_get_staff` → null), `notify_rejects_bad_link` (`javascript:alert(1)`, `//evil.com`, `https://evil.com/`, `https://thesunny.in.evil.com/` refused; `/plans.html`, `https://bill.thesunny.in/x` ok), `broadcast_only_for_users_who_existed` (rule: a broadcast is visible when `notification.created >= user.created_at`; user A created before the broadcast sees it, user B created after does not), `read_all_clears_unread`, `me_has_unread_count`.
- [ ] **Step 2: Run** `sh tests/run.sh support` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "support: tickets and notifications"`

### Task 5: Audit log, roles, reports, CSV, settings, WhatsApp number

**Files:** Create `api/lib/audit.php`, `api/lib/reports.php`, `tests/audit_test.php`. Modify `api/lib/router.php`, `api/lib/admin.php`, `api/lib/http.php`, `api/lib/member.php`.

**Interfaces:**
- `audit(string $actor, string $action, string $target = ''): void` — actor `admin:<id>` / `padmin:<uid>`; ip from `client_ip()`; target ≤ 200.
- Router: admin POST routes are declared in one map `admin_post_routes(): array` (`'/api/admin/<path>' => [action, callable]`) that `routes()` turns into `POST` entries; every `POST /api/admin/*` route except `login` must come from it. Each entry goes through one wrapper `adm(string $action, callable $fn)` that runs `require_admin(true)`, calls `$fn`, and when the result has `ok === true` writes `audit('admin:<id>', $action, <target>)` where target = first present of body `id`, `user_id`, `slug`, `plan_id` as `key=value` (empty if none). Admin login success and failure are audited (`admin_login_ok` / `admin_login_fail`, actor `admin:<id>` or `admin:?`).
- `audit_list(): array` — last 500, newest first. Route `GET /api/admin/audit`.
- `user_set_role(int $uid, string $role, array $slugs): array` — role `customer|project_admin`; slugs must be saas/demo projects; replaces `project_admins` rows (customer → none). Route `POST /api/admin/user-role` (`id`, `role`, `projects[]`).
- `users_list` adds `mobile`, `role`, `last_login` (latest ok row in `login_history`).
- `report_monthly(): array` — last 12 calendar months (Asia/Kolkata, current month included, oldest first): `month 'YYYY-MM'`, `signups` (created_at), `verified` (verified_at = trials started), `paid` (payments status `paid`), `revenue_rupees`. Route `GET /api/admin/report`.
- `usage_by_project(): array` — per slug: `users` (distinct), `hits` and `active_7d` (distinct users with last_at in 7 days). Route `GET /api/admin/usage`.
- `logins_admin(array $q): array` — last 500 login_history rows (+ `email` filter `q`). Route `GET /api/admin/logins`.
- `users_csv(): string` — header `id,name,email,mobile,role,state,trial_ends,plan,plan_ends,created`; dates `Y-m-d`; every cell starting with `=`, `+`, `-`, `@`, tab or CR gets a leading `'`; RFC 4180 quoting. Route `GET /api/admin/users.csv` (admin only) sends it with `Content-Type: text/csv; charset=utf-8`, `Content-Disposition: attachment; filename="thesunny-users-<Y-m-d>.csv"`, `Cache-Control: no-store`, via new `text_out(string $body, string $type, array $headers): never` in `http.php` (throws `JsonOut`-like `TextOut` in tests).
- Settings: `whatsapp` (store digits only; empty allowed; invalid → `'WhatsApp number needs 10–15 digits.'`). `GET /api/site` → `['ok'=>true,'whatsapp'=>digits or '']` (public, no login).

- [ ] **Step 1: Write failing tests** in `tests/audit_test.php`: `every_admin_post_route_is_in_the_audited_map` (every `routes()` key starting `POST /api/admin/` except `POST /api/admin/login` has its path in `admin_post_routes()`), `admin_actions_write_audit_rows` (with an admin session + CSRF, succeed `plan-toggle`, `user-extend`, `user-block`, `settings`, `notify`, `user-role`, `sub-revoke` through `route()` → one audit row each with the right action and target, e.g. `user-block` body `id=3` → target `id=3`), `failed_action_not_audited`, `admin_login_fail_audited`, `user_role_assigns_projects` (and rejects slug `remote-portal`), `report_counts_per_month`, `csv_neutralises_formulas` (name `=HYPERLINK("http://x")` → cell starts `'=`; name with comma and quote is quoted), `csv_needs_admin` (401 without admin), `site_whatsapp_public` (setting `+91 98765-43210` → `919876543210`), `settings_rejects_short_whatsapp`.
- [ ] **Step 2: Run** `sh tests/run.sh audit` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "admin: audit log, roles, reports, CSV export, WhatsApp setting"`

### Task 6: Project admin (scoped)

**Files:** Create `api/lib/padmin.php`, `tests/padmin_test.php`. Modify `api/lib/router.php`.

**Interfaces:**
- Consumes: `project_admins` (Task 5), staff ticket functions (Task 4), `project_save`/`project_upload`/`project_image_delete` (Phase 2), `audit` (Task 5).
- `padmin_slugs(int $uid): array`.
- `require_padmin(bool $post = false): array` — current member user with `role = 'project_admin'`, verified, not blocked, ≥ 1 slug; else 403 `'Project admin access needed.'`; `$post` → `require_csrf()`. Returns `['user'=>…, 'slugs'=>[…]]`.
- `padmin_users(array $slugs): array` — users of those projects (R6): `id, name, email, mobile, created_at, projects (subset of $slugs), access state per project`. No pass_hash, no payments.
- `padmin_project_save(array $slugs, array $in): array` — slug must be in `$slugs` (else `'Not your project.'`); only `title, blurb, body, features, benefits, tech, faq, video_url, docs_url` come from `$in`; `kind, trial_eligible, app_host, host, published, sort` are copied from the current row; then calls `project_save`.
- Routes `/api/padmin/*`: `GET me` (`name`, `slugs`, `csrf`), `GET users`, `GET tickets`, `GET ticket?id=`, `POST ticket-reply`, `POST ticket-status`, `GET projects` (only own, admin shape), `POST project-save`, `POST project-upload` (slug checked before `project_upload`), `POST project-image-delete` (slug checked). Every POST audited as `padmin:<uid>` (same `target` rule as Task 5; reuse the wrapper with a different guard).

- [ ] **Step 1: Write failing tests**: `customer_gets_403`, `padmin_without_projects_403`, `blocked_padmin_403`, `padmin_sees_only_own_project_users`, `padmin_tickets_scoped` (other project's ticket id → 404 / ok false on reply), `padmin_save_other_project_refused`, `padmin_cannot_change_kind_hosts_flags` (send `kind=case, host=evil.com, published=0, trial_eligible=0` → row keeps its old values, text fields changed), `padmin_upload_other_project_refused`, `padmin_post_audited`, `padmin_cannot_reach_admin_routes` (member session with role project_admin → `GET /api/admin/users` 401).
- [ ] **Step 2: Run** `sh tests/run.sh padmin` — Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "roles: project admin scoped to assigned projects"`

### Task 7: Signup / verify pages with OTP, WhatsApp button

**Files:** Modify `build.js`, `site/js/account.js`, `site/js/main.js`, `site/css/style.css`, `tests/site.test.js`; regenerate `site/`.

**Interfaces:**
- Consumes: routes from Task 1 (`/api/signup`, `/api/otp/verify`, `/api/otp/resend`, `/api/login` `otp` flag) and Task 5 (`/api/site`).
- Signup form gains `<input id="f-mobile" name="mobile" type="tel" required autocomplete="tel" maxlength="20">` (label `Mobile number`) after email, and `<input id="f-pass2" name="password2" type="password" required minlength="8">` (label `Confirm password`). Client checks the two passwords match before sending (`Passwords do not match.`).
- After a signup reply with `otp: true`, or a login reply with `otp: true`, go to `/verify.html?email=<encoded email>`.
- `verify.html`: with `?t=` → old link flow (unchanged). Otherwise shows `<form id="otp-form">` (email prefilled from `?email=`, read-only when present; `code` input `inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"`), a `#otp-resend` button disabled with a countdown for 60 s after load/each resend, and on success redirects to `/desk.html`.
- WhatsApp: `main.js` calls `GET /api/site` once per page; when `whatsapp` is non-empty it appends `<a class="wa-float" href="https://wa.me/<digits>" target="_blank" rel="noopener" aria-label="Chat on WhatsApp">` with an inline SVG icon built by DOM methods (no innerHTML from data). Hidden in print; respects reduced motion; does not cover the cookie banner (bottom offset when `#cookie` is visible).
- `V = '17'`.

- [ ] **Step 1: Write failing node tests** in `tests/site.test.js`: signup page has `name="mobile"` and `name="password2"`; verify page has `id="otp-form"` and `id="otp-resend"`; every page references `?v=17`; `main.js` contains `wa.me/` and does not use `innerHTML` in the WhatsApp code (assert the function body between markers `// whatsapp start` / `// whatsapp end` has no `innerHTML`).
- [ ] **Step 2: Run** `node --test tests/*.test.js` — Expected: FAIL on the new tests.
- [ ] **Step 3: Implement** build.js markup, account.js flows, main.js button, CSS `.wa-float`, `.otp-*`; run `node build.js`.
- [ ] **Step 4: Run** `node --test tests/*.test.js && sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git add build.js site tests && git commit -m "signup with mobile + OTP page, WhatsApp button"`

### Task 8: My Dashboard v2

**Files:** Create `site/js/desk.js`. Modify `build.js` (desk markup; desk page loads `desk.js` after `account.js`), `site/js/account.js` (remove the old desk block), `site/css/style.css`, `tests/site.test.js`; regenerate `site/`.

**Interfaces:**
- Consumes: `/api/me` (Task 3 shape), `/api/activate`, `/api/notifications(-read)`, `/api/tickets`, `/api/ticket`, `/api/ticket-new`, `/api/ticket-reply`, `/api/ticket-close`, `/api/profile`, `/api/password`, `/api/sessions`, `/api/session-end`, `/api/sessions-end-others`, `/api/logins`, `/api/site`.
- Page sections (ids fixed for tests), in order, with an in-page sub-nav of anchor links: `#welcome` (hello + name, account access meter as today, plan line), `#software` (one card per project: title, blurb, state label `Free trial · N days left` / `Active plan · until <date>` / `Trial ended` / `Access revoked` / `Not started`; button by state: trial|active → `Open →` link `https://<host>/`; none + can_activate → `Start 90-day trial` (POST `/api/activate`, then reload); expired → `Upgrade →` `/plans.html`; revoked → `Contact support` → `#tickets`), `#recent` (recently opened titles linking to their hosts; "Nothing opened yet." when empty), `#notifications` (bell button with unread badge, list, "Mark all read"), `#tickets` (list, "New ticket" form with subject, project select (General + projects), message; thread view with replies and Close), `#profile` (name, mobile, email read-only; change password form with current, new, confirm), `#sessions` (device, IP, last seen, "This device" tag, End button; "Log out other devices"; last 20 logins with OK/failed), `#help` (email `info@thesunny.in`, WhatsApp link when set, link to `/projects.html`).
- Every value from the API is inserted with `esc()` or `textContent`. Redirect to `/login.html?next=/desk.html` on 401.
- Hash links (`/desk.html#tickets`) scroll to the section after data loads.

- [ ] **Step 1: Write failing node tests**: desk page contains each id `welcome, software, recent, notifications, tickets, profile, sessions, help` and loads `/js/desk.js?v=17`; `desk.js` exists; every `${…}` interpolation inside a template literal in `desk.js` is wrapped in `esc(` or is one of an explicit allow-list of numeric helpers (`days(`, `date(`) — the test extracts `${...}` with a regex and checks each; `account.js` no longer contains `desk-projects`.
- [ ] **Step 2: Run** `node --test tests/*.test.js` — Expected: FAIL.
- [ ] **Step 3: Implement** desk markup + `desk.js` + CSS; `node build.js`.
- [ ] **Step 4: Run** `node --test tests/*.test.js && sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "dashboard v2: software cards, activation, notifications, tickets, profile, sessions"`

### Task 9: Admin UI: new tabs + project-admin mode

**Files:** Modify `build.js` (admin tabs markup), `site/js/admin.js`, `site/css/style.css`, `tests/site.test.js`; regenerate `site/`.

**Interfaces:**
- Consumes: admin routes from Tasks 3–5, padmin routes from Task 6.
- Tabs (super admin): Users, Plans, Payments, Projects, **Tickets**, **Notify**, **Reports**, **Logins**, **Audit**, Settings, Log out.
  - Users: columns add Mobile, Role, Last login; row opens a detail view (`GET /api/admin/user`) with per-project subscriptions (Revoke / Restore / Extend days), account trial Extend / Revoke, plan change (existing), Block/Unblock (existing), Role select + project checkboxes (`user-role`), last 50 logins, usage. "Download CSV" link → `/api/admin/users.csv`.
  - Tickets: filter by status, thread view, reply, set status.
  - Notify: to all or one user (email lookup from the users list), text, optional link.
  - Reports: monthly table + usage-per-project table.
  - Logins: table with email filter. Audit: table.
  - Settings: add Trial mode select (hint: R5 text "Switching to per-project trial gives every customer a fresh trial on each project they activate.") and WhatsApp number.
- Project-admin mode: when `/api/admin/me` is 401 but `/api/padmin/me` is ok, hide the TOTP login form and show tabs **My projects** (Phase 2 project editor limited to text/media fields — kind, hosts, published, trial, order hidden; uploads use `/api/padmin/project-upload`), **Users**, **Tickets**; header line `Project admin: <names of projects>`. All admin.js API paths go through one `base` variable (`/api/admin/` or `/api/padmin/`).
- Everything escaped with the existing `esc()`.

- [ ] **Step 1: Write failing node tests**: admin page has `data-tab` buttons `tickets, notify, reports, logins, audit`; `admin.js` contains `/api/padmin/` and `users.csv`; the `${…}` escape check from Task 8 applied to `admin.js` (allow-list `day(`, `esc(`, plus existing numeric fields `.length`).
- [ ] **Step 2: Run** `node --test tests/*.test.js` — Expected: FAIL.
- [ ] **Step 3: Implement**; `node build.js`.
- [ ] **Step 4: Run** `node --test tests/*.test.js && sh tests/run.sh` — Expected: all pass.
- [ ] **Step 5: Commit** `git commit -m "admin: tickets, notify, reports, logins, audit tabs and project-admin mode"`

### Task 10: Local end-to-end check in a real browser (EILHO only)

**Files:** Create `tests/e2e-phase3.js` (Node + headless Chrome via the Chrome DevTools Protocol, same approach as the existing scratch E2E; no new npm dependency — use `node:child_process` + `WebSocket` from Node 24). Not run by `node --test` (name has no `.test.`).

**Interfaces:** starts `php -S 127.0.0.1:8798 tests/dev-router.php` with `TS_DB` = a temp file, `TS_COOKIE_DOMAIN=` (empty), `TS_MAIL_FAKE_DIR` = temp dir — add to `mail_send`: when env `TS_MAIL_FAKE_DIR` is set, write each mail as a `.txt` file there instead of SMTP (dev only; never set in deploy). Stops only the PID it started.

- [ ] **Step 1: Write the script** covering: signup (mobile + confirm) → OTP read from the mail dir → verify page → lands on desk; desk shows software cards and no console errors; create a ticket; admin logs in (script creates an admin row with a known TOTP secret in the temp DB) → replies to the ticket → customer sees notification badge 1 and the reply; admin sets trial mode `project` → customer card shows `Start 90-day trial` → activates → `Open →`; admin assigns customer as project admin for `gst-bill` → `/admin` shows project-admin mode with only GST Bill; Users CSV downloads with header row; "Log out other devices" leaves the current session working. Screenshots to the scratch dir.
- [ ] **Step 2: Run** `node tests/e2e-phase3.js` — Expected: prints `E2E OK` and exit 0; no `pageerror`/console error lines.
- [ ] **Step 3: Run the full suites** `sh tests/run.sh && node --test tests/*.test.js` — Expected: all pass.
- [ ] **Step 4: Commit** `git commit -m "e2e: phase 3 browser check (local only)"`

---

## After the plan (not tasks): deploy notes for the controller
- No container, nginx or Mailcow change is needed (all new endpoints are under `/api/`, already routed to `api/index.php`). Deploy = copy `api/` and `site/` as in Phase 2, then a www-data warm-up so `migrate()` adds the columns/tables once.
- Before deploy: `VACUUM INTO` snapshot + tar backup (same as Phase 2). Verify live: signup with `info+p3test@thesunny.in` → OTP mail → desk; ticket → admin reply; then delete the test user, its tickets/notifications and the test mails.
- The owner must enter the WhatsApp business number in admin Settings; until then no button shows.
