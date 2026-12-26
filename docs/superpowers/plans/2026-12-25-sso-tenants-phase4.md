# SaaS Phase 4: SSO + Tenant Provisioning + Backups (GST Bill real app) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A customer clicks "Open" on My Dashboard, thesunny.in signs them straight into a real GST Bill at `gst.thesunny.in`, inside their own private MariaDB database, which is provisioned on first use, backed up nightly, exportable, and read-only (not deleted) after expiry.

**Architecture:**
- thesunny.in (PHP + SQLite) stays the identity centre. It issues one-time SSO tokens, answers redeem/alive/provisioned calls from apps, and keeps a `tenants` table.
- The GST Bill code under `demos/gst-bill/app` serves both the demo (unchanged) and the real app. The real app runs as a second container with `GST_MODE=real`. In real mode it:
  - accepts only SSO logins;
  - connects per request to the session's tenant database with that tenant's own DB user;
  - provisions the tenant database lazily and idempotently on the first SSO;
  - blocks writes when the session is read-only.
- A host cron script on Oracle dumps every tenant database nightly, keeps 14 days, reports sizes to thesunny.in, and carries out admin-requested deletions after a final dump.

**Tech Stack:**
- thesunny.in: PHP 8.3 + SQLite (`api/`), vanilla JS (`site/js`).
- Real app: GST Bill PHP 8.3 + MariaDB 11.4 (container image `thesunny-bill-php:1`, which already has pdo_mysql).
- Ops: bash host script; nginx (thesunny-web) and Mailcow nginx.
- Local tests: the existing PHP runner, `node --test`, a local MariaDB 12.3 on EILHO (`C:/Program Files/MariaDB 12.3/bin`), and headless Chrome for E2E.

**Spec:** `docs/superpowers/specs/2026-12-25-saas-platform-design.md`. The sections that bind this plan are D (expiry → read-only + export), E (SSO), F (tenants, backups) and G (GST Bill), plus the H lines on tenants view and audit.

## Global Constraints

- Anti-goal: **one customer seeing another customer's data** by URL, token reuse, a shared cache, or a backup.
  - The app never takes the tenant from the URL or a form field; it comes only from the session set by SSO redeem.
  - Every tenant has its own DB user with rights on its own database only.
- Anti-goal: **no Endolite data on Oracle or reachable by customers.**
  - The real app is the debranded demo code with an empty database per tenant.
  - Never read or copy live project config files (TVIEW config/*.php, ERP functions/index.js, anything outside `D:\thesunny.in`).
- Anti-goal: **customer data is never deleted automatically when a trial ends.**
  - Expired → read-only + export.
  - Delete happens only when the admin confirms twice; the backup script then takes a final dump before dropping.
- Anti-goal: **do not break** the five live demos (bill/tally/hrms/erp/tview hosts stay exactly as they are), the contact form, Mailcow mail, or MeshCentral.
  - The GST demo keeps `config.php` demo behaviour whenever `GST_MODE` is not `real`.
- Anti-goal: **no passwords, keys or tokens** in the web root, frontend, git or chat.
  - Secrets live in files under `/opt/thesunny/secret/`, mounted read-only.
  - The repo holds only code that reads them.
- SSO token:
  - random 32 bytes, base64url, stored only as sha256;
  - valid **60 s**;
  - single use;
  - bound to user + project + tenant + the thesunny.in session that asked for it.
- App → thesunny.in calls go over the internal docker network to `http://thesunny-web/` with header `Host: thesunny.in`.
  - Each app sends its own per-app secret in header `X-SSO-Key`; compare with `hash_equals`.
  - All three server-to-server routes live under `/api/sso/`, and Mailcow nginx returns 404 for `/api/sso/` from the internet.
- The app checks `/api/sso/alive` at most every **300 s** per session.
- Real app hostname: `gst.thesunny.in`. Demo hostname `bill.thesunny.in` is unchanged.
- Tenant database and user naming:
  - database name `t<tenantId>_gst`, e.g. `t7_gst`;
  - DB user `u<tenantId>_gst`;
  - the names must match `^t[0-9]{1,9}_gst$` / `^u[0-9]{1,9}_gst$` before use in any SQL (identifiers cannot be bound).
- Mail from the real app: `From: noreply@thesunny.in`, `Reply-To:` the customer's email, sent over SMTP to `postfix-mailcow:25`, like `api/lib/mailer.php`.
- Backups:
  - Path: `/opt/thesunny/backups/tenants/<db>/<db>-YYYYmmdd-HHMM.sql.gz`, mode 600.
  - Retention: **14 days** on Oracle.
  - The weekly pull to EILHO copies customer tenant dumps only.
- Public pages stay in English.
- Every route that changes data keeps CSRF (thesunny.in: `require_csrf()`; GST app: `check_csrf()`).
- Every admin POST goes through `admin_post_routes()` (audited).
- SSO grants are audited as `audit('user:<id>', 'sso-grant', '<slug>')`.
- Dev-only env hooks are allowed only if the production default is unchanged, and are never set in `deploy/`:
  - `TS_SSO_KEY_DIR`
  - `GST_CENTRAL_URL`
  - `GST_DB_HOST`
  - `GST_DB_PORT`
  - `GST_SECRETS_DIR`
  - `GST_MAIL_FAKE_DIR`
- Tests: `sh tests/run.sh` (PHP, thesunny.in), `node --test tests/*.test.js`, and the new `sh tests/gst/run.sh` (GST real mode against local MariaDB). All stay green.

## Rulings (planner)

- **P1 — one codebase, two modes.**
  - The spec says "fork of demos/gst-bill". The plan keeps one copy, `demos/gst-bill/app`, and `config.php` switches on `getenv('GST_MODE') === 'real'`.
  - Why: two copies of 8,000 lines drift; the demo guard is already config-driven.
  - Cost: a GST code change reaches both demo and real at the next deploy, so real-mode tests must cover both modes.
- **P2 — lazy provisioning by the app.**
  - thesunny.in creates the `tenants` row (status `pending`) on activation (project mode) or on the first Open (account mode).
  - On the first SSO redeem, the app provisions the database:
    1. Create the database and its user.
    2. Grant that user rights on its own database.
    3. Run the schema and `migrate()`.
    4. Create the owner user and the company from the profile name.
  - The app then reports `ready` or `failed: <error>` to `/api/sso/provisioned`.
  - Why: thesunny-php then needs no MariaDB rights or RPC into other containers.
  - Cost: the first Open is slower by a few seconds.
- **P3 — the tenant DB password is never stored.**
  - Password = first 32 hex chars of `hash_hmac('sha256', <db_name>, <gst master key>)`.
  - Only the real-app container has the master key.
  - Cost: rotating the master key needs an `ALTER USER` for every tenant (tool not built now).
- **P4 — alive check grace.**
  - If thesunny.in is unreachable, the app keeps the session up to **900 s** after the last successful alive, then ends it.
  - `alive:false` ends it at once.
  - Cost: a central outage over 15 min logs customers out of GST Bill.
- **P5 — single-user tenants for now.**
  - In real mode these are blocked:
    - `users.php` and `profile.php`: identity and password belong to thesunny.in;
    - `login.php`: redirects to thesunny.in login;
    - `install.php`, `backups.php`, `cron_backup.php`: server-level pages.
  - Cost: customers cannot add staff logins until a later phase.
- **P6 — access states.**

  | Project access state | Open allowed? | `read_only` |
  |---|---|---|
  | `trial`, `active` | yes | false |
  | `expired` | yes | true |
  | `revoked`, `locked` | no | — |
  | not activated (project mode) | no; activate first | — |

  `alive` re-reads the state each time, so a change takes effect within 300 s.
- **P7 — admin delete is a request.**
  - The admin's double confirm (second step: type the db name) sets status `delete_requested`.
  - The nightly host script dumps to `backups/tenants/deleted/`, drops the DB and user, then reports `deleted`.
  - Re-opening a deleted tenant later re-provisions an empty database under the same id.
- **P8 — export.** Dashboard "Export my data" goes through SSO with `next=export`. The app then sends `backup.php` (company SQL of their own tenant DB). Export also works in read-only mode.

## Review Focus

1. **Token misuse.** A token redeemed twice, after 60 s, with another app's key, or with no key must all fail. The second redeem must fail even when two redeems race.
2. **Tenant isolation.** A session for tenant A that edits its cookie or sends `?tenant=`/`company` parameters can never reach tenant B's database. Tenant B's DB user cannot `USE t<A>_gst`.
3. **Central changes.** If the customer logs out, ends sessions, is blocked or revoked on thesunny.in, the GST session ends within 300 s. An expired customer becomes read-only, and their data is still there.
4. **Provisioning failure.** If provisioning fails partway (database created but the schema fails), a retry finishes it and does not create duplicates. The admin Tenants tab shows the error text.
5. **Demo safety.** With `GST_MODE` unset, the demo behaves exactly as today. `seed.php` refuses to run when `GST_MODE=real`.

---

### Task 1: Central tenants + SSO grants + Open

**Files:**
- Create: `api/lib/sso.php`
- Modify: `api/lib/db.php` (migration), `api/lib/router.php`, `api/lib/subs.php` (`project_activate` ensures a tenant)
- Test: `tests/sso_test.php`

**Interfaces:**
- Consumes: `project_access(array $u, string $slug): array` (state, ends, days_left, can_activate), `current_session()`, `require_csrf()`, `member_or_401()`, `audit()`, `usage_touch()`.
- Produces:
  - `sso_apps(): array` → `['gst-bill' => ['suffix' => 'gst', 'host' => 'gst.thesunny.in']]`
  - `tenant_ensure(int $uid, string $slug): array` → tenant row `{id, user_id, project_slug, db_name, status, error, created_at, ready_at, size_mb, last_backup}`
  - `sso_open(array $u, string $slug, string $next): array` → `{ok, url}` or `{ok:false, msg}`
  - tables `tenants`, `sso_grants`

- [ ] **Step 1: Write the failing tests** in `tests/sso_test.php`:
  - `test_tenant_ensure_creates_once_with_db_name`: two calls give the same id; `db_name === "t{$id}_gst"`; status `pending`.
  - `test_open_returns_app_url_with_token`: a verified trial user gets `url` starting `https://gst.thesunny.in/sso.php?t=`. The token is 43 base64url chars. The `sso_grants` row stores `sha256(token)`, never the token, with `expires = now+60`, user id, slug, tenant id and `session_hash` = the current session's `id_hash`.
  - `test_open_refuses_revoked_and_unknown_slug`: a revoked user gets `ok:false`. Slug `tally-web` (no SSO app) gets `ok:false`.
  - `test_open_expired_is_allowed`: an expired user gets ok. The grant has `read_only = 1`.
  - `test_open_project_mode_needs_activation`: `trial_mode=project` and not activated gives `ok:false` with msg `Please activate this project first.`
  - `test_open_next_only_export_or_empty`: `next=../evil` is stored as `''`; `next=export` is kept.
  - `test_project_activate_creates_tenant`: in project mode, activating `gst-bill` creates the tenant row.
  - `test_open_writes_audit`: an audit row has actor `user:<id>`, action `sso-grant`, target `gst-bill`.
- [ ] **Step 2: Run** `sh tests/run.sh sso`. Expected: FAIL (functions undefined).
- [ ] **Step 3: Implement.**
  - Migration: `tenants` with `UNIQUE(user_id, project_slug)`, and `sso_grants(id, token_hash UNIQUE, user_id, project_slug, tenant_id, session_hash, read_only, next, expires, used_at, created_at, ip)`. Use guarded `CREATE TABLE IF NOT EXISTS`.
  - `sso_open` maps access state per Ruling P6.
  - Route: `POST /api/open` (member, CSRF), body `{slug, next}`.
  - In `project_activate`, call `tenant_ensure` only for slugs in `sso_apps()`.
- [ ] **Step 4: Run** `sh tests/run.sh sso`, then `sh tests/run.sh`. Expected: all PASS.
- [ ] **Step 5: Commit:** `git commit -m "sso: tenants, one-time grants, POST /api/open"`

### Task 2: Central redeem / alive / provisioned

**Files:**
- Modify: `api/lib/sso.php`, `api/lib/router.php`
- Test: `tests/sso_test.php`

**Interfaces:**
- Consumes: Task 1 tables and functions.
- Produces (all `POST`, JSON body, header `X-SSO-Key`; key file `(getenv('TS_SSO_KEY_DIR') ?: '/run/secrets') . "/sso-<slug>.key"`, min 32 chars; a missing or short key file gives 503):
  - `POST /api/sso/redeem {slug, t}` → `{ok:true, grant_id, next, read_only, user:{id,email,name,mobile}, tenant:{id, db, status}}`
  - `POST /api/sso/alive {slug, grant_id}` → `{ok:true, alive:bool, read_only:bool}`
  - `POST /api/sso/provisioned {slug, tenant_id, ok:bool, error}` → `{ok:true}`
  - `sso_key_ok(string $slug): bool`

- [ ] **Step 1: Write the failing tests:**
  - `test_redeem_once_then_fails`: the first redeem returns user/tenant; a second redeem of the same token returns 400 `{ok:false}`.
  - `test_redeem_expired_token_fails`: with `expires` moved to `now-1`, redeem fails.
  - `test_redeem_wrong_or_missing_key_401`: another slug's key or no header gives 401. The token is still unused afterwards.
  - `test_redeem_slug_must_match_grant`: a valid key for slug X with a token granted for slug Y fails.
  - `test_redeem_is_atomic`: the used mark is `UPDATE … SET used_at=? WHERE id=? AND used_at IS NULL AND expires>=?`, and redeem succeeds only when rowCount is 1. Test by marking used in between.
  - `test_redeem_touches_usage`: a `usage` row exists for user + slug.
  - `test_alive_false_after_logout_block_revoke`: alive is true at first. It is false after the session row is deleted, false for a blocked user, and false for a revoked subscription. It is `read_only:true` after expiry.
  - `test_provisioned_sets_status_and_error`: ok sets `ready` and `ready_at`. Failure sets `failed` with error cut to 500 chars. An unknown tenant_id, or one whose slug does not match, gives 404.
- [ ] **Step 2: Run** `sh tests/run.sh sso`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.**
  - Key read via `sso_key_ok`.
  - Alive looks up the grant → `session_hash` must still exist in `sessions`, not expired, `is_admin=0`. Then the user must not be blocked and the state must follow P6.
  - Rate limit: none needed (key-guarded); log failures with `error_log`.
- [ ] **Step 4: Run** `sh tests/run.sh`. Expected: all PASS.
- [ ] **Step 5: Commit:** `git commit -m "sso: redeem, alive, provisioned (per-app key)"`

### Task 3: Tenants admin + backup report tool

**Files:**
- Modify: `api/lib/sso.php` (or create `api/lib/tenants.php`), `api/lib/router.php` (admin GET), `api/lib/audit.php` (`admin_post_routes()` entry)
- Create: `api/tools/tenant-report.php`
- Test: `tests/tenants_test.php`

**Interfaces:**
- Produces:
  - `GET /api/admin/tenants` → `{ok, tenants:[{id, email, project_slug, db_name, status, error, size_mb, last_backup, created_at}]}`
  - admin POST `/api/admin/tenant-delete {id, confirm}` → `{ok}`; `confirm` must equal the tenant's `db_name`; sets `delete_requested`; audited `tenant-delete`.
  - CLI `php api/tools/tenant-report.php --pending-deletes` prints one db_name per line (status `delete_requested`).
  - CLI `php api/tools/tenant-report.php` with stdin JSON lines `{"db":"t7_gst","size_mb":1.2,"backup_at":1798200000}` or `{"db":"t7_gst","deleted":true}` updates rows. It ignores names not matching `^t[0-9]{1,9}_gst$` and prints a count.
  - The tool refuses to run unless `PHP_SAPI === 'cli'`.

- [ ] **Step 1: Write the failing tests:**
  - `test_admin_tenants_lists_without_data`: the list has the fields above and no password or key fields.
  - `test_tenant_delete_needs_exact_db_name`: a wrong `confirm` gives `ok:false` and the status is unchanged. The right one gives `delete_requested` and an audit row.
  - `test_report_updates_size_backup_and_deleted`.
  - `test_report_ignores_bad_names`.
  - `test_sso_open_after_deleted_reprovisions`: a deleted tenant gets status `pending` again on Open, with the same id.
- [ ] **Step 2: Run** `sh tests/run.sh tenant`. Expected: FAIL.
- [ ] **Step 3: Implement.** Call the tool through functions in the lib (e.g. `tenant_report_line(array $j): bool`), so the tests drive the functions directly.
- [ ] **Step 4: Run** `sh tests/run.sh`. Expected: all PASS.
- [ ] **Step 5: Commit:** `git commit -m "tenants: admin view, delete request, backup report tool"`

### Task 4: Dashboard + admin UI for apps and tenants

**Files:**
- Modify:
  - `site/js/desk.js`
  - `site/js/admin.js`
  - `api/lib/member.php` (`me()` projects: add `app_host`, `sso` bool, `tenant_status`)
  - `api/lib/pages.php` ("Open app" button on project pages links to `/desk.html`, not straight to the app host)
  - `build.js` only if a new markup id is needed
- Test: `tests/site.test.js` (+ PHP test `test_me_lists_app_host_and_tenant_status` in `tests/sso_test.php`)

**Interfaces:**
- Consumes: `POST /api/open` (Task 1), `GET /api/admin/tenants` and `/api/admin/tenant-delete` (Task 3).
- Produces: UI only.

- [ ] **Step 1: Write failing tests.**
  - PHP `test_me_lists_app_host_and_tenant_status`.
  - Node: a desk.js card for `sso:true` renders the buttons "Open my app" and "Export my data", plus "Live demo" when `host` is set. They post to `/api/open` (static check, like the existing desk tests). `checkInterpolations` passes.
  - Node: admin.js has a Tenants tab whose delete asks twice: a `confirm()`, then a `prompt()` that must equal the db name.
- [ ] **Step 2: Run** `node --test tests/*.test.js` and `sh tests/run.sh me_lists`. Expected: FAIL.
- [ ] **Step 3: Implement.**
  - "Open my app" calls `guarded()` → POST `/api/open` → `location.href = res.url`. While the tenant is `pending`, it shows "Preparing your private database… (first time only)".
  - A `failed` tenant shows "Setup failed — we have been told. Please try again later or raise a ticket."
  - Expired: the button label is "Open (read-only)".
- [ ] **Step 4: Run** both suites. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "desk/admin: open real app, export, tenants tab"`

### Task 5: GST real mode, config + local MariaDB harness + provisioning

**Files:**
- Modify: `demos/gst-bill/app/config.php` (mode switch)
- Create:
  - `demos/gst-bill/app/inc/tenant.php`
  - `tests/gst/run.sh`, which starts a throwaway local MariaDB:
    - `mariadb-install-db.exe --datadir=<scratch> --password=<random>` (password written to `<scratch>/root.pass`), then `mariadbd --datadir=<scratch> --port=3317 --console` in the background;
    - it runs `tests/gst/run.php`, then stops only the mariadbd PID it started;
  - `tests/gst/run.php`
  - `tests/gst/tenant_test.php`

**Interfaces:**
- `config.php` returns real mode when `getenv('GST_MODE') === 'real'`:
  - `{mode:'real', demo:false, db_host: getenv('GST_DB_HOST') ?: 'thesunny-gst-db', db_port: (int)(getenv('GST_DB_PORT') ?: 3306), secrets: getenv('GST_SECRETS_DIR') ?: '/run/secrets', central: getenv('GST_CENTRAL_URL') ?: 'http://thesunny-web', central_host: 'thesunny.in', slug: 'gst-bill', debug: false}`
  - Otherwise it returns exactly today's demo array.
- Secrets (real mode):
  - `<secrets>/gst-master.key` (≥32 chars)
  - `<secrets>/gst-prov.pass`: password of MariaDB user `gst_prov`, which holds `ALL ON \`t%\`.* WITH GRANT OPTION` and `CREATE USER`
  - `<secrets>/sso.key`: same content as thesunny.in's `sso-gst-bill.key`
- Produces in `inc/tenant.php`:
  - `tenant_names(int $tenantId): array` → `['db' => "t{$id}_gst", 'user' => "u{$id}_gst"]`; throws on id < 1.
  - `tenant_password(string $db): string`: 32 hex chars, HMAC per Ruling P3.
  - `tenant_pdo(int $tenantId): PDO`: connects as the tenant user to its own db.
  - `tenant_provision(int $tenantId, array $owner): void`, where `$owner = {email, name, mobile}`. Idempotent:
    1. `CREATE DATABASE IF NOT EXISTS`
    2. `CREATE USER IF NOT EXISTS … IDENTIFIED BY`, then `ALTER USER` to the same password
    3. `GRANT ALL ON \`db\`.* TO user`
    4. run `inc/schema.php`, then `migrate()` with `db()` pointed at the tenant
    5. if there is no admin user: insert an admin with this email and an unusable random password hash, then `create_company(<owner name>'s business, …)`
  - Names are validated against the Global Constraints regexes before interpolation.

- [ ] **Step 1: Write the failing tests** in `tests/gst/tenant_test.php`:
  - `test_names_and_password_stable`
  - `test_provision_creates_db_user_schema_owner_company`
  - `test_provision_twice_is_idempotent`: one admin user, one company.
  - `test_provision_resumes_after_partial`: create the db only, then provision, and it completes.
  - `test_tenant_user_cannot_use_other_tenant_db`: as `u1_gst`, `USE t2_gst` throws.
  - `test_demo_config_unchanged_without_env`: `config.php` without `GST_MODE` equals today's demo array.
- [ ] **Step 2: Run** `sh tests/gst/run.sh`. Expected: FAIL (tenant.php missing).
- [ ] **Step 3: Implement** `inc/tenant.php` and the config switch. `db()` in `inc/bootstrap.php` uses `tenant_pdo($_SESSION['tenant_id'])` in real mode (Task 6 sets the session; provisioning sets a global override while running).
- [ ] **Step 4: Run** `sh tests/gst/run.sh`. Expected: PASS. Also run `sh tests/run.sh`, which must be unaffected.
- [ ] **Step 5: Commit:** `git commit -m "gst: real mode config, per-tenant DB + provisioning, local MariaDB tests"`

### Task 6: GST SSO login, session pin, alive, blocked pages

**Files:**
- Create: `demos/gst-bill/app/sso.php`, `demos/gst-bill/app/inc/central.php`
- Modify:
  - `inc/bootstrap.php` (real-mode gate)
  - `logout.php`
  - `login.php`
  - `inc/demo.php`, or a new `inc/real.php` for the blocked list
  - `demos/gst-bill/seed.php` (refuses real mode)
- Test: `tests/gst/sso_test.php`

**Interfaces:**
- `central_call(string $path, array $body): ?array`
  - POSTs JSON to `<central><path>` with `Host: <central_host>`, `X-SSO-Key`, 5 s timeout. Returns the decoded array, or null on network error.
  - Tests replace it via `$GLOBALS['GST_CENTRAL_FAKE'] = fn($path, $body) => [...]`.
- `sso.php?t=<token>`:
  1. Call `central_call('/api/sso/redeem', {slug, t})`.
  2. If the tenant status is not `ready`, run `tenant_provision`, then `central_call('/api/sso/provisioned', …)`. On an exception, report `ok:false` with the message, and show "We could not prepare your workspace. Please try again in a minute." (HTTP 503).
  3. `session_regenerate_id(true)`. Set `$_SESSION` = `{uid: <owner user id in tenant db>, tenant_id, grant_id, read_only, alive_ok_at: time()}`.
  4. Redirect to `backup.php` when `next=export`, else to `dashboard.php`.
- Real-mode gate, on every request except `sso.php`:
  - No `tenant_id` in the session → redirect to `https://thesunny.in/desk.html`.
  - When `time() - alive_checked_at >= 300`, call alive:
    - `alive:false` → destroy the session and redirect to `https://thesunny.in/login.html`;
    - null → keep the session if `time() - alive_ok_at < 900`, else end it;
    - `alive:true` → refresh `read_only`.
- `logout.php` (real mode): destroys the app session and redirects to `https://thesunny.in/desk.html`.
- `login.php` (real mode): redirects to `https://thesunny.in/login.html?next=https://gst.thesunny.in/`.
- Blocked in real mode (Ruling P5): `users.php`, `profile.php`, `install.php`, `backups.php`, `cron_backup.php`, answered with 403 and the page "Managed by your thesunny.in account".
- Never read a tenant or company id from GET/POST to choose the database.

- [ ] **Step 1: Write the failing tests** (they drive the scripts through a small request helper with the fake central):
  - `test_sso_redeem_starts_pinned_session_and_provisions`
  - `test_sso_bad_token_shows_error_no_session`
  - `test_second_tenant_sees_only_own_data`: tenant 1 inserts a party; a session for tenant 2 lists none.
  - `test_query_param_tenant_is_ignored`
  - `test_alive_false_ends_session`
  - `test_alive_network_error_grace_900`
  - `test_blocked_pages_in_real_mode`
  - `test_demo_mode_login_unchanged`
  - `test_seed_refuses_real_mode`
- [ ] **Step 2: Run** `sh tests/gst/run.sh`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/gst/run.sh` and `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "gst: SSO login, tenant-pinned session, alive check, real-mode page guards"`

### Task 7: GST read-only after expiry, export, mail

**Files:**
- Modify: `inc/bootstrap.php` or `inc/real.php` (read-only guard + banner), `inc/layout.php` (banner), `inc/share.php` (real-mode mail)
- Create: `demos/gst-bill/app/inc/smtp.php`
- Test: `tests/gst/readonly_test.php`

**Interfaces:**
- When `$_SESSION['read_only']`:
  - Any POST except `logout.php` gives 403, with "Your free trial has ended. Your data is safe and read-only. Choose a plan on thesunny.in to keep working."
  - Every page shows the same text as a banner, with links to `https://thesunny.in/plans.html` and `https://thesunny.in/desk.html#support`.
- `backup.php` (GET) works in read-only mode and outputs their own company SQL.
- `share_send_email` in real mode uses `smtp_send_mail(string $to, string $subject, string $html, string $replyTo): bool`:
  - SMTP to `postfix-mailcow:25`, `From: noreply@thesunny.in`, `Reply-To` = the tenant owner's email.
  - With `GST_MAIL_FAKE_DIR` it writes a file instead, like the central `TS_MAIL_FAKE_DIR`.

- [ ] **Step 1: Write the failing tests:**
  - `test_read_only_blocks_post_allows_get`
  - `test_read_only_export_works`
  - `test_banner_shown_read_only`
  - `test_real_mail_from_noreply_reply_to_owner` (fake dir)
  - `test_demo_mail_still_blocked`
- [ ] **Step 2: Run** `sh tests/gst/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** all three suites. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "gst: read-only after expiry, export, mail via thesunny.in SMTP"`

### Task 8: Ops files: containers, nginx, backup script, EILHO pull

**Files:**
- Modify:
  - `deploy/docker-compose.yml`. Add `gst-php` and `gst-db`:
    - `gst-php`: image `thesunny-bill-php:1`, env `GST_MODE=real`, mounts `./bill:/var/www/bill-root:ro`, secrets `gst-master.key`, `gst-prov.pass`, `sso-gst-bill.key` (as `sso.key`), networks `mailcow` + `gst`.
    - `gst-db`: `mariadb:11.4`, root pass file, `./gst-db:/var/lib/mysql`, `./gst-db-init:/docker-entrypoint-initdb.d:ro`, network `gst` only.
    - `thesunny-php`: add mount `./secret/sso-gst-bill.key:/run/secrets/sso-gst-bill.key:ro`.
  - `deploy/nginx.conf`. New server `listen 8090` for gst.thesunny.in:
    - root `/var/www/bill-root/app`, with the same deny rules as the bill server (dotfiles, `/inc/`, `config.php`);
    - `fastcgi_pass` via `resolver 127.0.0.11` + variable to `thesunny-gst-php:9000`;
    - no auth_request.
- Create:
  - `deploy/gst-db-init/01-prov.sh`: creates `gst_prov` from `/run/secrets/gst-prov.pass` with the grants in Task 5.
  - `deploy/thesunny-gst.conf` (Mailcow): server `gst.thesunny.in`, TLS like `thesunny-demos.conf`, `proxy_pass` to `thesunny-web:8090` via resolver + variable, `client_max_body_size 12m`.
  - Change to `deploy/thesunny.conf`: `location ^~ /api/sso/ { return 404; }` in the thesunny.in server.
  - `deploy/tools/tenant-backup.sh`:
    1. List DBs matching `^t[0-9]+_gst$`.
    2. `mariadb-dump --single-transaction` each, gzip, chmod 600, into the backup path.
    3. Prune after 14 days.
    4. Size from `information_schema`.
    5. Pipe JSON lines to `tenant-report.php`.
    6. Then, for each `--pending-deletes` db: final dump to `backups/tenants/deleted/`, `DROP DATABASE`, `DROP USER`, report `deleted`.

    The commands come from the env vars `DUMP`, `SQL` and `REPORT`, whose defaults are the docker exec forms, so the script is testable locally. `set -euo pipefail`. Any failure of one db does not stop the others, and the exit code is non-zero if any db failed.
  - `tools/pull-tenant-backups.sh` (EILHO): scp the last 7 days of `/opt/thesunny/backups/tenants/` (not `deleted/` older than 30 days) to `D:/thesunny-tenant-backups/`. Never any other path.
- Test: `tests/gst/backup_script_test.sh`, run from `tests/gst/run.sh` against the local MariaDB:
  - two tenant DBs are dumped, and a non-matching DB `endolite` is not;
  - a file older than 14 days is pruned;
  - a delete request drops only that DB after its final dump exists.

- [ ] **Step 1: Write the failing script test.**
- [ ] **Step 2: Run** `sh tests/gst/run.sh`. Expected: FAIL (script missing).
- [ ] **Step 3: Write the files.** Then check the nginx config with `docker run --rm -v …nginx.conf… nginx:1.27-alpine nginx -t`, if docker is available. If not, list it as a deploy pre-flight step (as in Phase 2).
- [ ] **Step 4: Run** all suites. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "ops: gst real containers, nginx, tenant backups, EILHO pull"`

### Task 9: Local end-to-end

**Files:**
- Create: `tests/e2e-phase4.js`. It starts:
  - thesunny.in on `php -S` with `TS_SSO_KEY_DIR`, `TS_MAIL_FAKE_DIR`, `TS_CAPTCHA_KEY`;
  - GST real on a second `php -S` with `GST_MODE=real`, `GST_DB_*` = local MariaDB, `GST_SECRETS_DIR`, `GST_CENTRAL_URL` = the first server;
  - headless Chrome (pattern of `tests/e2e-phase3.js`).

  Desk's Open must navigate to the local GST URL. Use `sso_apps()` host override via env `TS_SSO_HOST_GST` (dev only, production default unchanged).

- [ ] **Step 1: Write the E2E checks:**
  1. Signup + OTP → desk.
  2. "Open my app" → GST dashboard with the company named after the user.
  3. Create a party.
  4. Second customer → Open → sees no party.
  5. Reuse of the first SSO URL → error page.
  6. Log out on thesunny.in, then a GST request after a forced alive (set `alive_checked_at` old) → lands on thesunny.in login.
  7. Admin marks the first customer expired → Open (read-only) → banner, and a POST is refused.
  8. "Export my data" downloads a `.sql`.
  9. Admin Tenants tab lists both with `ready`.
  10. Screenshots go to the scratch dir.
- [ ] **Step 2: Run** `node tests/e2e-phase4.js`. Expected: `E2E OK (<n> checks)`.
- [ ] **Step 3: Commit:** `git commit -m "e2e: phase 4 SSO + tenants (local only)"`

---

## Deploy (only after the owner's OK; backup first)

1. **Backup:**
   - tar of `www api docker-compose.yml nginx.conf php.ini data bill`;
   - `VACUUM INTO app-pre-phase4.sqlite`;
   - copy of the Mailcow `thesunny*.conf` files.
2. **DNS and certificate:**
   - Cloudflare API (token stays local): A record `gst.thesunny.in` → 137.23.55.233, set as in the existing demo records.
   - Add to Mailcow `ADDITIONAL_SAN`, then `docker compose up -d acme-mailcow` and wait for the cert.
3. **Secrets:** generate in `/opt/thesunny/secret/` with `openssl rand -hex 32 > <file>`. Never print them.
   - Create all four **before any `docker compose up`**. A bind-mounted file that does not exist is created by docker as an empty directory. If that happened: `docker compose down`, `rmdir` those directories, create the files, then go on.
   - Owners and modes (uid 999 = mysql in gst-db, uid/gid 82 = www-data in the PHP containers):

     | File | Readable by | Suggested |
     |---|---|---|
     | `gst-db-root.pass` | uid 999 only | `chown 999:999`, `chmod 400` |
     | `gst-prov.pass` | uid 999 (gst-db) + uid 82 (gst-php) | `chown 999:82`, `chmod 440` |
     | `gst-master.key` | uid 82 in gst-php | `chown root:82`, `chmod 440` |
     | `sso-gst-bill.key` | uid 82 in php and gst-php | `chown root:82`, `chmod 440` |

   - Verify without printing (each prints only `ok`). Run these after the containers are up in step 4, or before that with `docker run --rm -u <uid> -v <file>:/f:ro alpine sh -c 'cat /f >/dev/null && echo ok'`:
     - `docker exec -u www-data thesunny-gst-php sh -c 'for f in gst-prov.pass gst-master.key sso.key; do cat /run/secrets/$f >/dev/null || exit 1; done; echo ok'`
     - `docker exec -u www-data thesunny-php sh -c 'cat /run/secrets/sso-gst-bill.key >/dev/null && echo ok'`
     - `docker exec -u mysql thesunny-gst-db sh -c 'cat /run/secrets/gst-db-root.pass /run/secrets/gst-prov.pass >/dev/null && echo ok'`
     - Negative check: `docker run --rm -u 82 -v /opt/thesunny/secret/gst-db-root.pass:/f:ro alpine cat /f >/dev/null` must fail.
4. **Copy code:** copy `api/`, `site/`, `bill/app` code, the compose file, `nginx.conf`, `gst-db-init`.
   - Copy `deploy/tools/tenant-backup.sh` to `/opt/thesunny/tools/`, `chown root:root`, `chmod 700`.
   - Then run the pre-flight checks below, `docker compose up -d gst-db gst-php php web`, and `nginx -t`.

   **Pre-flight checklist (before telling any customer):**
   - [ ] `docker image inspect thesunny-bill-php:1` succeeds before `compose up` (gst-php uses that image, it is not built).
   - [ ] `docker exec thesunny-web nginx -t` and `nginx -t` in Mailcow's nginx container both pass, before each reload.
   - [ ] gst-db first init: `docker logs thesunny-gst-db` shows `01-prov` ran without error. Init scripts run only on an empty datadir: if `01-prov` failed, `docker compose stop gst-db`, wipe `./gst-db` (safe only now, while it holds no customer data), and start again.
   - [ ] Escaped grant on MariaDB 11.4: provision a test tenant (the step 8 test user's Open). `SHOW GRANTS FOR 'u<id>_gst'@'%'` shows ``ON `t<id>\_gst`.*``, and that user cannot `USE` another tenant's database.
   - [ ] `docker exec -i -u www-data thesunny-php php /var/www/api/tools/tenant-report.php --pending-deletes` exits 0 (prints nothing when no deletes are pending).
   - [ ] Run `/opt/thesunny/tools/tenant-backup.sh` once by hand. It exits 0, and the dumps are mode 600 under `/opt/thesunny/backups/tenants/`.
   - [ ] Send one invoice email from the real app to an outside mailbox. Check that Mailcow relays mail from the gst-php container, and that the received headers show DKIM and SPF pass for `noreply@thesunny.in`.
   - [ ] Check the live `projects.app_host` values in admin Projects. Only `gst-bill` gets the desk "Open app". Any other non-empty `app_host` becomes a direct "Open app" link on the public pages.
   - [ ] EILHO pull: `ubuntu` needs non-interactive `sudo find` and `sudo tar`. Check with `ssh ... 'sudo -n find /opt/thesunny/backups/tenants -maxdepth 0'`. If that fails, add a sudoers drop-in: `ubuntu ALL=(root) NOPASSWD: /usr/bin/find, /usr/bin/tar`. Both commands are root-equivalent under sudo.
5. **Mailcow:**
   - add `thesunny-gst.conf` and the `/api/sso/` block;
   - `nginx -t`, then reload;
   - create the alias `noreply@thesunny.in` → `info@thesunny.in` so bounces land.
6. **Project row:** the owner, or I with the OK, sets in admin Projects `gst-bill`: kind `saas`, app_host `gst.thesunny.in`.
7. **Host cron:** root crontab `30 2 * * * /opt/thesunny/tools/tenant-backup.sh >> /var/log/thesunny-tenant-backup.log 2>&1`. The script was already run by hand once in the step 4 pre-flight.
8. **Live verify:**
   - `info+p4test@thesunny.in`: signup → Open → create a party → export → `/api/sso/redeem` from the internet gives 404;
   - the bill demo still works;
   - the backup file exists.

   Then delete the test tenant (admin delete → run the script) and the test user.
9. **EILHO weekly pull:** registering a Windows scheduled task for `tools/pull-tenant-backups.sh` needs the owner's OK.
