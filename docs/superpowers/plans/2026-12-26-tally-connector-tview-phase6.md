# SaaS Phase 6a: Tally Connector + TVIEW real app (receivables.thesunny.in) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A customer opens TVIEW Receivables from My Dashboard and lands in their own private TVIEW at `receivables.thesunny.in`. They download a small Windows Tally Connector with their own revocable key. The connector reads Tally on their PC (`localhost:9000`) and pushes the data over HTTPS into their tenant, where TVIEW shows outstanding, ageing and follow-ups.

**Architecture:**
- Same pattern as Phase 4 (GST): one codebase, `demos/tview/app`, two modes. The demo is unchanged; a second PHP container runs with `TVIEW_MODE=real`.
- Real mode:
  - SSO-only login;
  - a per-tenant MariaDB database `t<id>_tv` with its own user `u<id>_tv`, provisioned lazily on the first SSO;
  - read-only after expiry, export, and noreply mail.
- The connector protocol already exists server-side in `includes/tally.php`:
  - the server builds every Tally XML request as jobs;
  - the agent only relays each request to Tally and posts the raw answer back.
- This plan adds what the demo lacks:
  - the sync endpoint `app/api/tally.php`, which authenticates by connector key, not session;
  - the PowerShell agent in `app/agent/`, written fresh.
- **Phase 6b (Tally Web on the synced data)** is a separate plan written after 6a is live. It needs 6a's synced tables.

**Tech Stack:**
- PHP 8.3 (image `thesunny-bill-php:1`, which has pdo_mysql and curl) and MariaDB 11.4.
- PowerShell 5.1 for the agent, the Windows default; no extra install for the customer.
- Local tests:
  - the PHP runner;
  - a throwaway MariaDB 12.3 on EILHO (`C:/Program Files/MariaDB 12.3/bin`), port **3318**;
  - `powershell.exe` and node for a fake Tally;
  - headless Chrome for E2E.

**Spec:** `docs/superpowers/specs/2026-12-25-saas-platform-design.md`. Section G is the "TVIEW + Tally Web" bullet; D, E and F bind as in Phases 4 and 5.

## Global Constraints

- Anti-goal: **one customer seeing or writing another customer's data.**
  - The web app takes the tenant only from the SSO session.
  - The sync endpoint takes the tenant only from the connector key. A key's tenant prefix is a lookup hint; the secret must then match an active `sync_keys` row inside that tenant's own DB (`hash_equals`).
- Anti-goal: **no Endolite data on Oracle or reachable by customers.**
  - Fixtures and fake Tally data are invented, e.g. "Sample Traders Pvt Ltd".
  - Never open real TVIEW config, `D:\TVIEW*`, `D:\HRMS`, or anything outside `D:\thesunny.in`.
  - The agent is written fresh. Do not copy any existing TviewSync agent from 114 or elsewhere.
- Anti-goal: **never store or route Endolite's Tally/114 backups via Oracle.** Customer tenant data is by design.
- Anti-goal: **customer data is never deleted automatically.** Expired means read-only plus export; delete only by the admin's double confirm, which the backup script carries out.
- Anti-goal: **do not break the live apps.**
  - The live apps are:
    - the `tview.thesunny.in` demo;
    - `gst.thesunny.in` and `hr.thesunny.in`;
    - the other demos;
    - Mailcow and MeshCentral.
  - Without `TVIEW_MODE=real`, `config/database.php` behaves exactly as today.
- Anti-goal: **no secrets in git, web root, frontend or chat.**
  - Secrets live in `/opt/thesunny/secret/` and are mounted read-only.
  - A connector key is shown only to its tenant owner, inside their app.
- Hostname: real app `receivables.thesunny.in`. The demo `tview.thesunny.in` is unchanged.
- Names:
  - db `t<tenantId>_tv`, user `u<tenantId>_tv`;
  - validate against `^t[0-9]{1,9}_tv$` and `^u[0-9]{1,9}_tv$` before any SQL;
  - project slug `tview`; sso_apps suffix `tv`.
- Tenant DB password: first 32 hex chars of `HMAC-SHA256(<db>, tv-master.key)`. It is never stored.
- SSO token, alive and grace values are as in Phase 4: 60 s single use; alive at most every **300 s**; **900 s** grace when central is unreachable.
- The connector key format is `<tenantId>.<48 lowercase hex>`. The secret part is `tally_new_key()` (24 random bytes).
- Connector rules:
  - HTTPS only. The server is `https://receivables.thesunny.in`; the agent refuses any non-https server.
  - Tally is read on `http://localhost:9000` by default (configurable port).
  - The agent never sends anything except the server's own job requests and Tally's raw answers.
- Upload limits:
  - the agent gzips every post;
  - nginx `client_max_body_size 64m` on `/api/tally.php` only;
  - the server stops inflating at **512 MB** and answers 413.
- Mail from the real app:
  - `From: noreply@thesunny.in`, `Reply-To:` the owner's email;
  - SMTP `postfix-mailcow:25`;
  - **30 per day per tenant**.
- WhatsApp and SMS HTTP channels are **off in real mode**. The tenant-set URLs would be an SSRF from Oracle.
- Backups:
  - `/opt/thesunny/backups/tenants/<db>/…sql.gz`, mode 600, kept 14 days;
  - `ENGINES` default becomes `"gst hr tv"`;
  - the EILHO pull regex becomes `t[0-9]{1,9}_(gst|hr|tv)`.
- Every TVIEW POST keeps `csrf_check()`, except `api/tally.php`, which has no session and uses key auth.
- Dev-only env hooks: production defaults are unchanged, and they are never set in `deploy/`:
  - `TS_SSO_HOST_TV`
  - `TV_CENTRAL_URL`, `TV_DB_HOST`, `TV_DB_PORT`
  - `TV_SECRETS_DIR`, `TV_MAIL_FAKE_DIR`
- Tests stay green:
  - `sh tests/run.sh`
  - `node --test tests/*.test.js`
  - `sh tests/gst/run.sh`
  - `sh tests/hr/run.sh`
  - the new `sh tests/tv/run.sh`

## Rulings (planner)

- **T1 — one codebase, two modes**, as Phase 4 P1.
  - `config/database.php` checks `getenv('TVIEW_MODE') === 'real'`.
  - In real mode it defines `TVIEW_REAL` (not `TVIEW_DEMO`) and creates no PDO; `includes/tenant.php` supplies `$pdo`.
- **T2 — lazy provisioning by the app under a lock.**
  - It takes `GET_LOCK('tv_prov_<id>', 30)` on the provisioning connection.
  - Steps:
    1. create the db and user and grant;
    2. run `demos/tview/schema.sql`;
    3. create the owner user (role `admin`, unusable random password hash);
    4. create one empty company named `<profile name>'s Company`.
  - Then report to `/api/sso/provisioned`. On every SSO of a ready tenant, re-apply schema changes idempotently (Phase 5 lesson).
- **T3 — single-user tenants.** Real mode blocks:
  - `admin/users.php`, `admin/profile.php` and `admin/devices.php` with 403 "Managed by your thesunny.in account";
  - `login.php`, which redirects to `https://thesunny.in/login.html?next=https://receivables.thesunny.in/`.

  `admin/tally.php`, companies, settings, import and export stay usable.
- **T4 — the connector key is stored as TVIEW stores it** (plaintext `sync_keys.sync_key`, inside the tenant's private DB).
  - The download needs it to build `config.json`, and Regenerate/Delete revoke it, as the spec requires.
  - The agent zip shows the full key `<tid>.<secret>`; the DB keeps the secret part.
  - Cost: a leaked tenant dump lets someone push fake Tally data into that one tenant until the key is regenerated.
- **T5 — central decides whether the tenant may sync.**
  - New central route `POST /api/sso/tenant-state` `{slug, tenant_id}` with X-SSO-Key returns `{ok:true, alive:bool, read_only:bool}`.
  - `alive` is false when the owner's access is revoked/locked/none, or the tenant is deleted or delete_requested.
  - The endpoint caches the answer per tenant for 300 s in the tenant setting `ts_state` as JSON `{at, alive, read_only}`. When central is unreachable, the last answer holds for 900 s.
  - Sync is refused with 403 when `!alive` or `read_only`. Read-only means no writes, sync included.
- **T6 — failed key auth is throttled.**
  - The limit is **10 failures per IP per 15 min**, using a file in `app/storage/tally-auth/` named by sha1(ip).
  - Over the limit, answer 429 before touching any DB.
- **T7 — export** = `next=export` via SSO. It returns `tview-<tid>-YYYYmmdd.sql`, a PHP-streamed dump of the tenant's own tables (`SHOW CREATE TABLE` plus batched INSERTs).
  - The CSV exports in `admin/export.php` stay.
  - Export works when read-only.
- **T8 — repo hygiene.** Remove the real-site `X-Origin-Verify` `<RequireAny>` block from `demos/tview/app/.htaccess` (nginx ignores `.htaccess`). Rotating it on the real Endolite site is the owner's step, outside this plan.

## Review Focus

1. **Key crossing tenants.** Tenant A's secret with tenant B's id prefix, a bare secret without a prefix, an inactive key, a regenerated old key, and an empty or non-hex key must all get 401 and write nothing in any tenant. Ten bad tries from one IP then give 429.
2. **Hostile upload.** All of these must give 4xx with no PHP fatal and no file left in `storage/`:
   - a gzip bomb that inflates past 512 MB;
   - non-gzip garbage;
   - XML carrying a `<!DOCTYPE … SYSTEM "file:///etc/passwd">` entity;
   - a post with an unknown `type`.

   The XXE file content must never appear in the DB.
3. **Central changes.** Revoking the owner, expiry (read-only) or a delete request makes sync answer 403 within 300 s. The web session ends or turns read-only as in Phase 4.
4. **Demo safety.** With `TVIEW_MODE` unset:
   - the demo login, demo guard and the nightly seed work as today;
   - `api/tally.php` answers 404 in demo mode;
   - `seed.php` refuses to run when `TVIEW_MODE=real`.
5. **Agent on a customer PC.**
   - Tally closed or the port wrong → a clear log line and exit code 2, nothing posted.
   - Server unreachable → retry next run.
   - A Tally answer containing non-ASCII names (₹, Hindi) arrives byte-exact (UTF-8).
   - The scheduled task runs without admin rights for the current user.

---

### Task 1: Central support for TVIEW tenants

**Files:**
- Modify:
  - `api/lib/sso.php` (`sso_apps`, the name regex, new `sso_tenant_state`)
  - `api/lib/router.php` (route)
  - `api/tools/tenant-report.php` (accept `_tv`)
- Test: the existing PHP tests under `tests/` that cover sso and tenant-report (extend them), run by `sh tests/run.sh`.

**Interfaces:**
- `sso_apps()['tview'] = ['suffix' => 'tv', 'host' => 'receivables.thesunny.in', 'path' => '/sso.php', 'base' => $base('TS_SSO_HOST_TV', 'https://receivables.thesunny.in')]`
- The tenant db regex becomes `^t[0-9]{1,9}_(gst|hr|tv)$`.
- `sso_tenant_state(array $b): array`:
  - takes body `{slug, tenant_id}` and the X-SSO-Key of that slug;
  - returns `{ok:true, alive:bool, read_only:bool}`;
  - a bad key gives 403 like `sso_alive`;
  - an unknown tenant gives `{ok:true, alive:false, read_only:false}`.
- Route: `'POST /api/sso/tenant-state' => fn() => sso_tenant_state($in())`.

- [ ] **Step 1: Write failing tests:**
  - `test_sso_apps_has_tview_tv_suffix`
  - `test_tenant_state_active_trial_alive_rw`
  - `test_tenant_state_expired_read_only`
  - `test_tenant_state_revoked_not_alive`
  - `test_tenant_state_delete_requested_not_alive`
  - `test_tenant_state_wrong_app_key_403` (the gst key for the tview slug)
  - `test_tenant_report_accepts_tv_db`
- [ ] **Step 2: Run** `sh tests/run.sh`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.** Reuse the access-state logic `sso_alive` already uses; do not duplicate the P6 table.
- [ ] **Step 4: Run** `sh tests/run.sh` and `node --test tests/*.test.js`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "central: tview SSO app, tenant-state route for the Tally connector"`

### Task 2: TVIEW real mode config, tenant DB, provisioning, local MariaDB harness

**Files:**
- Modify:
  - `demos/tview/app/config/database.php` (mode switch)
  - `demos/tview/app/includes/bootstrap.php` (real-mode `$pdo`)
  - `demos/tview/seed.php` (refuse real)
  - `demos/tview/app/.htaccess` (Ruling T8)
- Create:
  - `demos/tview/app/includes/tenant.php`
  - `tests/tv/run.sh`, which works like `tests/gst/run.sh`:
    - a throwaway datadir on port 3318 with a random root pass in `<scratch>/root.pass`;
    - it creates `tv_prov` like the deploy init script;
    - it stops only its own mariadbd PID;
  - `tests/tv/run.php`, `tests/tv/helpers.php`, `tests/tv/tenant_test.php`
- Read for pattern (ours, safe to copy): `demos/gst-bill/app/inc/tenant.php`, `tests/gst/run.sh`, `tests/gst/run.php`.

**Interfaces:**
- Real-mode config values, available as `$GLOBALS['TV_CONFIG']`:
  - `db_host`: `getenv('TV_DB_HOST') ?: 'thesunny-tv-db'`
  - `db_port`: `(int)(getenv('TV_DB_PORT') ?: 3306)`
  - `secrets`: `getenv('TV_SECRETS_DIR') ?: '/run/secrets'`
  - `central`: `getenv('TV_CENTRAL_URL') ?: 'http://thesunny-web'`
  - `central_host`: `'thesunny.in'`
  - `slug`: `'tview'`
  - `host`: `'receivables.thesunny.in'`
- Secrets:

  | File | Content |
  |---|---|
  | `tv-master.key` | at least 32 chars |
  | `tv-prov.pass` | password of MariaDB user `tv_prov`: `ALL ON \`t%\`.* WITH GRANT OPTION`, `CREATE USER` |
  | `sso.key` | same bytes as central `sso-tview.key` |

- `includes/tenant.php` produces:
  - `tv_names(int $tid): array` → `['db' => "t{$tid}_tv", 'user' => "u{$tid}_tv"]`; throws when $tid < 1.
  - `tv_password(string $db): string`
  - `tv_pdo(int $tid): PDO`, with the same PDO options as the demo plus `SET time_zone='+05:30'`.
  - `tv_provision(int $tid, array $owner): void`
    - `$owner = {email, name}`;
    - idempotent, under the lock in Ruling T2.
  - `tv_migrate(PDO $pdo): void`, which applies `schema.sql` idempotently: CREATE TABLE IF NOT EXISTS.
- The demo branch of `config/database.php` stays byte-for-byte the same in behaviour (`TVIEW_DEMO` defined, demo DSN).

- [ ] **Step 1: Write failing tests** in `tests/tv/tenant_test.php`:
  - `test_names_and_password_stable`
  - `test_provision_creates_db_user_schema_owner_company`
  - `test_provision_twice_is_idempotent` (one admin user, one company)
  - `test_provision_resumes_after_partial` (db exists, no tables)
  - `test_tenant_user_cannot_use_other_tenant_db`
  - `test_demo_config_unchanged_without_env`
  - `test_seed_refuses_real_mode`
  - `test_htaccess_has_no_origin_verify`
- [ ] **Step 2: Run** `sh tests/tv/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/tv/run.sh` and `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "tview: real mode config, per-tenant MariaDB + provisioning, local tests"`

### Task 3: TVIEW SSO login, session gate, read-only, export, mail

**Files:**
- Create:
  - `demos/tview/app/sso.php`
  - `demos/tview/app/includes/central.php`
  - `demos/tview/app/includes/real.php`
  - `demos/tview/app/includes/smtp.php`
  - `demos/tview/app/includes/sqlexport.php`
- Modify:
  - `includes/bootstrap.php` (real gate)
  - `includes/auth.php` (session user from the tenant DB)
  - `login.php`, `logout.php`
  - `includes/header.php` (banner)
  - `includes/messaging.php`: real-mode email via `tv_smtp_send`; `channel_ready('whatsapp'|'sms')` returns false in real mode.
- Read for pattern: `demos/gst-bill/app/inc/{real,central,smtp}.php`, `demos/gst-bill/app/sso.php`.
- Test: `tests/tv/sso_test.php`, `tests/tv/readonly_test.php`

**Interfaces:**
- `tv_central(string $path, array $body): ?array`:
  - POST JSON with header `Host: thesunny.in` and `X-SSO-Key`, 5 s timeout;
  - returns null on a network error;
  - tests replace it via `$GLOBALS['TV_CENTRAL_FAKE']`.
- `sso.php?t=…[&next=export]` follows Phase 4 Task 6:
  1. redeem;
  2. provision or migrate;
  3. report provisioned;
  4. `session_regenerate_id(true)`;
  5. set the session to `{user_id, user_role:'admin', tenant_id, grant_id, read_only, alive_ok_at, alive_checked_at}`;
  6. redirect to `sqlexport` when `next=export`, else to `admin/dashboard.php`.
  - On failure, answer 503 "We could not prepare your workspace. Please try again in a minute."
- Real gate:
  - It applies to every request except `sso.php` and `api/tally.php`.
  - No `tenant_id` in the session → redirect to `https://thesunny.in/desk.html`.
  - Alive every 300 s: `alive:false` ends the session; null keeps the 900 s grace; `alive:true` refreshes `read_only`.
- Read-only:
  - every POST except `logout.php` gives 403 with the exact text "Your free trial has ended. Your data is safe and read-only. Choose a plan on thesunny.in to keep working.";
  - the same text shows as a banner with links to `https://thesunny.in/plans.html` and `https://thesunny.in/desk.html#support`.
- `tv_sql_export(PDO $pdo, $out): void` streams a dump to a stream resource.
- `tv_smtp_send(string $to, string $subject, string $body, string $replyTo): bool`:
  - with `TV_MAIL_FAKE_DIR` set, it writes a file instead;
  - the 31st mail in a day returns false with the message "Daily mail limit reached (30)".
- Never choose the DB from GET/POST.

- [ ] **Step 1: Write failing tests:**
  - `test_sso_redeem_pins_session_and_provisions`
  - `test_sso_bad_token_no_session`
  - `test_second_tenant_sees_only_own_customers`
  - `test_query_param_tenant_ignored`
  - `test_alive_false_ends_session`
  - `test_alive_grace_900`
  - `test_blocked_pages_real_mode` (users, profile, devices)
  - `test_demo_login_unchanged`
  - `test_read_only_blocks_post_allows_get`
  - `test_read_only_banner`
  - `test_export_dump_contains_only_own_tables` (can be loaded into an empty db)
  - `test_mail_from_noreply_reply_to_owner`
  - `test_mail_daily_cap_30`
  - `test_whatsapp_sms_off_in_real_mode`
- [ ] **Step 2: Run** `sh tests/tv/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/tv/run.sh` and `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "tview: SSO login, tenant-pinned session, read-only, export, noreply mail"`

### Task 4: Connector sync endpoint and key management

**Files:**
- Create:
  - `demos/tview/app/api/tally.php`
  - `demos/tview/app/includes/connector.php`
  - `tests/tv/fixtures/` (invented Tally XML answers: companies list, company info, groups/ledgers masters, a daybook with 3 sales and 1 receipt, one with `₹` and Hindi names)
- Modify:
  - `demos/tview/app/admin/tally.php`: in real mode, the key column shows `<tid>.<secret>` and the zip `config.json` gets `{server:"https://receivables.thesunny.in", key:"<tid>.<secret>", tally_port:9000}`; the demo stays blocked.
  - `includes/tally.php`: `tally_body_file()` gains gzip inflate with a cap. Do not change any handler's parsing.
- Test: `tests/tv/connector_test.php`

**Interfaces:**
- Request: `POST /api/tally.php?action=start` or `POST /api/tally.php?action=post&type=<post>&params=<url-encoded json>`.
  - Headers: `X-Connector-Key: <tid>.<secret>` and `Content-Encoding: gzip` (the body is gzip of Tally's raw answer).
  - Responses are JSON:
    - `start` → `{ok:true, jobs:[…]}` (from `tally_start_jobs()`);
    - `post` → the handler's array, e.g. `{jobs:[…], message}` for `hello`, plus `ok:true`.
  - Allowed `type` values:
    - `hello`
    - `company_info`
    - `masters`
    - `probe`
    - `seller_gstin`
    - `vouchers`
    - `inventory`
    - `finish`

    Anything else gives 400. `finish` takes `params.errors` (int, from the agent).
- `connector_auth(string $header): array`:
  1. Throttle check (Ruling T6).
  2. Parse `^([0-9]{1,9})\.([0-9a-f]{48})$`.
  3. Get the tenant state via `tv_central('/api/sso/tenant-state', …)` with the cache in Ruling T5.
  4. Open `tv_pdo($tid)`.
  5. Find the active key with `hash_equals`; update `last_seen`/`last_host`.

  It returns `['pdo' => PDO, 'tid' => int, 'key' => array]`, or answers 401, 403 or 429 and exits.
  - A tenant whose db does not exist yet gets 401, not 500.
- Status codes:
  - demo mode: the whole endpoint gives 404;
  - non-POST gives 405;
  - an inflated body over 512 MB gives 413;
  - gzip that does not decode gives 400.

- [ ] **Step 1: Write failing tests:**
  - `test_start_returns_companies_job`
  - `test_full_cycle_from_fixtures_creates_company_customers_invoices`
  - `test_utf8_names_byte_exact`
  - `test_key_other_tenant_prefix_401_no_write`
  - `test_inactive_and_regenerated_key_401`
  - `test_malformed_key_401`
  - `test_ten_failures_then_429`
  - `test_read_only_tenant_403`
  - `test_revoked_tenant_403`
  - `test_central_down_uses_cache_until_900`
  - `test_gzip_bomb_413_no_storage_leftover`
  - `test_bad_gzip_400`
  - `test_xxe_entity_not_expanded`
  - `test_unknown_type_400`
  - `test_demo_mode_404`
  - `test_admin_zip_config_has_https_server_and_prefixed_key`
- [ ] **Step 2: Run** `sh tests/tv/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/tv/run.sh` and `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "tview: connector sync endpoint with per-tenant key auth, gzip cap, throttle"`

### Task 5: Tally Connector agent (Windows, PowerShell)

**Files:**
- Create in `demos/tview/app/agent/`:
  - `tally-sync.ps1`
  - `config.json` (template: `{"server":"https://receivables.thesunny.in","key":"","tally_port":9000}`)
  - `install.bat`: registers a per-user Scheduled Task "thesunny Tally Connector", every 15 min, no admin rights.
  - `sync-now.bat`, `test.bat` (checks Tally and the server), `uninstall.bat`
  - `run-hidden.vbs`
  - `README.txt` (plain English steps)
- Create:
  - `tests/tv/fake-tally-tv.js`: a node HTTP server on a given port. It answers a POSTed request by matching it to a fixture in `tests/tv/fixtures/`, with an empty ENVELOPE when unknown.
  - `tests/tv/agent_test.sh`: starts `php -S` (real mode, test env), fake Tally and a tenant with a key. It runs the agent once and asserts on the DB.

**Interfaces:**
- `tally-sync.ps1 [-ConfigPath <path>] [-Once] [-Test]`. The loop:
  1. POST `start`.
  2. For each job: if `request` is non-empty, POST it to `http://localhost:<tally_port>` (UTF-8 bytes) and read the raw bytes back.
  3. gzip the bytes; POST them to `action=post&type=<job.post>&params=<json>`; append any returned `jobs`.
  4. Count errors per company. Pass `errors` in the `finish` params.
- Limits: 2000 jobs per run, and 10 min per Tally request.
- Logging: `agent.log` next to the script, last 1 MB kept. The log never contains the key; mask it as `<tid>.****`.
- Exit codes:
  - 0: ok;
  - 1: server error or refusal (401/403/429 logged with the server's message);
  - 2: Tally unreachable;
  - 3: bad config (empty key or non-https server).
- The test-only `-Server` override accepts `http://127.0.0.1` only when env `TV_AGENT_TEST=1` is set. It is never in the zip config.

- [ ] **Step 1: Write failing tests** in `tests/tv/agent_test.sh`:
  - `agent_syncs_fixtures_into_tenant`
  - `agent_refuses_http_server` (exit 3)
  - `agent_tally_down_exit_2_nothing_posted`
  - `agent_log_masks_key`
  - `agent_401_exit_1`
- [ ] **Step 2: Run** `sh tests/tv/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement** with Windows PowerShell 5.1-compatible syntax only: no `??`, no `&&`, and `Invoke-WebRequest -UseBasicParsing` or `System.Net.HttpWebRequest` for byte-exact bodies.
- [ ] **Step 4: Run** `sh tests/tv/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "tview: Windows Tally Connector agent (PowerShell) + fake Tally tests"`

### Task 6: Ops files: containers, nginx, backups, pull

**Files:**
- Modify:
  - `deploy/docker-compose.yml`. Add `tv-php` and `tv-db`:
    - `tv-php`: image `thesunny-bill-php:1`, container `thesunny-tv-php`, env `TVIEW_MODE=real`. Mounts:
      - `./tview:/var/www/tview-root:ro`
      - `./tv-storage:/var/www/tview-root/app/storage`
      - secrets `tv-master.key`, `tv-prov.pass`, and `sso-tview.key` as `sso.key`

      Networks `mailcow` + `tv`.
    - `tv-db`: `mariadb:11.4`, container `thesunny-tv-db`, root pass file, `./tv-db:/var/lib/mysql`, `./tv-db-init:/docker-entrypoint-initdb.d:ro`, network `tv` only.
    - `thesunny-php`: add mount `./secret/sso-tview.key:/run/secrets/sso-tview.key:ro`.
  - `deploy/nginx.conf`: new server `listen 8092` for receivables.thesunny.in.
    - root `/var/www/tview-root/app`, with the same deny rules as the tview demo server plus `/agent/`, `/includes/`, `/config/`, `/storage/`;
    - `fastcgi_pass` via resolver + variable to `thesunny-tv-php:9000`;
    - `location = /api/tally.php { client_max_body_size 64m; fastcgi_read_timeout 900s; … }` (900 s everywhere: nginx, Mailcow, `set_time_limit(900)`, the agent);
    - no auth_request.
  - `deploy/tools/tenant-backup.sh`: engine `tv` (dump via `docker exec thesunny-tv-db mariadb-dump`, the same as gst); `ENGINES` default `"gst hr tv"`.
  - `deploy/tools/tenant-pull-export.sh` and `tools/pull-tenant-backups.sh`: regex `t[0-9]{1,9}_(gst|hr|tv)`.
- Create:
  - `deploy/tv-db-init/01-prov.sh`: creates `tv_prov` from `/run/secrets/tv-prov.pass`.
  - `deploy/thesunny-tv.conf` (Mailcow): server `receivables.thesunny.in`, TLS like `thesunny-gst.conf`, proxy to `thesunny-web:8092` via resolver + variable, `client_max_body_size 64m`, `proxy_read_timeout 900s`.
  - `deploy/tv-php.ini` (`post_max_size = 64M`), mounted on tv-php only as `/usr/local/etc/php/conf.d/zz-tv.ini:ro`.
- Test: `tests/deploy.test.js` (extend) and `tests/gst/backup_script_test.sh` (extend for `tv`, or add `tests/tv/backup_script_test.sh`).
  - Assert: `TVIEW_MODE` set only on tv-php; no dev env hook in `deploy/`; tv-db is on network `tv` only; `/api/sso/` 404 still present; the tv engine dumps `t1_tv` and skips `endolite`.

- [ ] **Step 1: Write the failing tests.**
- [ ] **Step 2: Run** `node --test tests/deploy.test.js` and `sh tests/tv/run.sh`. Expected: FAIL.
- [ ] **Step 3: Write the files.** Check `nginx -t` in docker if available; otherwise list it as a deploy pre-flight step.
- [ ] **Step 4: Run** all suites. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "ops: tview real containers, nginx (receivables), tv backups + pull"`

### Task 7: Local end-to-end

**Files:**
- Create: `tests/e2e-phase6.js`, modelled on `tests/e2e-phase5.js`: local central + tv `php -S` + local MariaDB + fake Tally + headless Chrome.

Flow:
1. Sign up and verify the OTP (fake mail dir).
2. On the desk, open TVIEW Receivables and land on the dashboard showing "<name>'s Company". The page must not contain Endolite, Saral or Seema.
3. Tally page: create a key, download the zip, and check that its `config.json` has the https server and a `<tid>.` key.
4. Run the agent with `TV_AGENT_TEST=1 -Server http://127.0.0.1:<port>` against the fake Tally. The Customers page then lists the fixture customers and the outstanding total matches the fixtures.
5. Regenerate the key. The old agent now gets 401 (exit 1).
6. Expire the user on central. After the alive window (test hook), the banner shows and the next sync gives 403.
7. Export downloads SQL.

- [ ] **Step 1: Write the test.** **Step 2: Run** `node tests/e2e-phase6.js`. Expected: FAIL until the steps work. **Step 3: Fix only real defects** found, each with its own unit test in `tests/tv/`. **Step 4: Run** every suite. Expected: all green. **Step 5: Commit:** `git commit -m "tests: phase 6a end-to-end (connector → TVIEW real)"`

## Deploy (only after the owner's OK; backup first)

Note: the demo (`tview.thesunny.in`, thesunny-tview-php) runs the code in `/opt/thesunny/tview`. It starts running the new code the moment step 3 copies it, so the demo checks of step 3 run right after the copy.

1. **Drift check.**
   - The Oracle `deploy/` files match the repo before the change.
   - `SELECT kind, app_host FROM projects WHERE slug='tview'` on the central DB (`data/app.sqlite`) returns `demo|NULL` (the sqlite3 CLI prints `demo|`).
   - After the `api/` copy of step 3, a tview activation on the desk creates a pending tenant row. This is harmless: the app stays inert while `app_host` is NULL.
2. **Backup:**
   - `/root/thesunny-<date>-phase6.tgz` (with `secret/` and the Mailcow confs, mode 600);
   - `data/app-pre-phase6.sqlite`;
   - `.bak-<date>-phase6` copies of `mailcow.conf`, `docker-compose.yml`, `nginx.conf` and `tools/*`;
   - a `tview.old-phase6` dir (a copy of `/opt/thesunny/tview`) and an `api.old-phase6` dir.
3. **Upload the code** (from EILHO; everything owned by root unless noted):
   - `demos/tview/` → `/opt/thesunny/tview`;
   - `api/` → `/opt/thesunny/api`;
   - `deploy/docker-compose.yml` and `deploy/nginx.conf` → `/opt/thesunny/` (files only; nothing is recreated or reloaded yet);
   - `deploy/tv-php.ini` → `/opt/thesunny/tv-php.ini` (644);
   - `deploy/tv-db-init/` → `/opt/thesunny/tv-db-init/` (root, 644);
   - `deploy/tools/tenant-backup.sh` and `deploy/tools/tenant-pull-export.sh` → staged next to `/opt/thesunny/tools/` (root, 700), installed only in step 11;
   - `deploy/thesunny-tv.conf` → staged on the server only (e.g. `/root/stage-phase6/`), not installed in Mailcow yet.

   Then, at once, the demo checks (the demo now runs the new code):
   - `tview.thesunny.in` login gives 200 and the demo guard still blocks `tally.php`;
   - the demo `/api/tally.php` gives 404. `tview.thesunny.in` sits behind the membership `auth_request`, so check it internally: `docker exec thesunny-web wget -q -S -O- --post-data=x --header='Host: tview.thesunny.in' http://127.0.0.1:8083/api/tally.php` (or POST with a member session) must answer 404;
   - a manual demo seed run in thesunny-tview-php (`docker exec thesunny-tview-php php /var/www/tview-root/seed.php`) gives rc 0.

   If any of these fails: restore `tview.old-phase6` (see Rollback) before going on.
4. **DNS:** A record `receivables.thesunny.in` → 137.23.55.233, grey cloud, ttl 300, with the local Cloudflare token. The grey cloud is required: the connector's failed-key throttle trusts `X-Real-IP $remote_addr` from Mailcow, which must be the client's own address.
5. **Certificate:** Mailcow `ADDITIONAL_SAN += receivables.thesunny.in`. Restart acme and check that the cert lists it.
6. **Secrets.** Create them on the server and never print them. ALL of them, and the storage dir, must exist BEFORE any `docker compose up` or recreate: a missing file makes docker create a directory at that path, also inside the live thesunny-php.

   | File (`/opt/thesunny/secret/`) | Owner | Mode | Notes |
   |---|---|---|---|
   | `tv-db-root.pass` | 999:999 | 400 | |
   | `tv-prov.pass` | 999:82 | 440 | `openssl rand -hex 32`; read by tv-db (999) and tv-php (82) |
   | `tv-master.key` | root:82 | 440 | at least 32 chars |
   | `sso-tview.key` | root:82 | 440 | at least 32 chars; one file, mounted into both thesunny-php and tv-php |

   `/opt/thesunny/tv-storage` is 82:82, mode 700. Check with `ls -l` (sizes and modes only) that every file is a regular file.
7. **Rollback point:** tag the current `thesunny-bill-php:1` as `:pre-phase6`.
8. **Start tv-db:**
   - `docker compose up -d --no-deps tv-db`.
   - `SHOW GRANTS FOR tv_prov` (as root over the socket in thesunny-tv-db): exactly ALL PRIVILEGES on the `t%` databases WITH GRANT OPTION, plus `CREATE USER` on `*.*`, and no `SUPER`.
   - If `01-prov.sh` fails, the half-initialised datadir will not run the init again: stop tv-db, empty `/opt/thesunny/tv-db` (there are no tenants yet), fix the secret, then start it again.
9. **Recreate PHP and reload nginx:**
   - `docker compose up -d --no-deps tv-php`, then `docker compose up -d --no-deps php` (its new `sso-tview.key` mount).
   - `nginx.conf` is a single-file bind mount: a reload keeps the old file. Test the new file in a throwaway `nginx:1.27-alpine` container on the Mailcow network (`nginx -t`), then `docker compose up -d --no-deps --force-recreate web` (found on the 2026-12-27 deploy: reload alone gave 502 on receivables).
   - `docker exec thesunny-tv-php php /var/www/tview-root/seed.php` must exit 1 with "Refusing".
   - Repeat the demo checks of step 3.
10. **Mailcow:** install the staged `thesunny-tv.conf`, run `nginx -t` in Mailcow's nginx, then reload. Public checks:
    - `receivables.thesunny.in/` gives 302 to the desk;
    - `curl -X POST https://receivables.thesunny.in/api/tally.php` with no key gives 401 (a GET gives 405). Every 401 counts toward the 10-per-15-minutes throttle of this IP, so keep these checks few;
    - these all give 404: `/agent/README.txt`, `/includes/tenant.php`, `/config/database.php`, `/storage/`, `/.htaccess`, `/api/other.php`;
    - `/sso.php` with no `t` gives a 400 page;
    - http → https gives 301;
    - `thesunny.in/api/sso/tenant-state` gives 404.
11. **Backups:**
    - Install the backup script only now, after the containers are up (otherwise the nightly run fails tv): `tools/tenant-backup.sh` and `tools/tenant-pull-export.sh` on Oracle (root, 700). Run it with `ENGINES=tv`: smoke rc=0.
    - Update `tools/pull-tenant-backups.sh` on EILHO.
12. **Central switch:** set `tview` to `kind=saas`, `app_host=receivables.thesunny.in`, audited as admin:deploy.
13. **Live test.** This is the only time the agent posts real-looking data, and the data is the invented fixtures.
    - On EILHO, sign up a test user and download the zip from the live app.
    - Before running that agent, edit its `config.json` `tally_port` to the fake-Tally port (e.g. 19000) and start the local fake Tally on it. Confirm with `test.bat` that the answer is the fixture and that no real Tally answers on that port. The default 9000 could reach a real Tally on EILHO and push its data to Oracle.
    - Use `sync-now.bat` (or `tally-sync.ps1 -Once`) only. Never run `install.bat`; if it was run, run `uninstall.bat` at once.
    - Check: data visible, export, backup dump. Do one pull and confirm a `t<id>_tv` dump arrives on EILHO.
    - Run the regenerate → 401 check last.
    - Then remove the test tenant via the delete request and the test user rows, as in Phase 5.
14. **Final health:** all hosts 200/302 as before, and the container count is +2. After the first nightly backup run, `stat` one tv dump to confirm mode 600.

Rollback:
- set `tview` back to `kind=demo`, `app_host` NULL;
- stop tv-php and tv-db;
- remove `thesunny-tv.conf` from Mailcow, run `nginx -t`, then reload;
- restore `docker-compose.yml` (and `nginx.conf`) from the `.bak` copies, then recreate thesunny-web (`docker compose up -d --no-deps --force-recreate web`; a reload keeps the old single-file mount);
- then `docker compose up -d --no-deps php`, to drop the `sso-tview.key` mount;
- restore `tools/*` from the `.bak-<date>-phase6` copies (otherwise the nightly backup fails the tv engine once tv-db is stopped);
- restore `tview.old-phase6` to `/opt/thesunny/tview` if the demo is affected;
- restoring `api/` from `api.old-phase6` is optional: the tview SSO app stays inert while `app_host` is NULL.
