# SaaS Phase 5: HRMS real app Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A customer clicks "Open" on the HRMS card in My Dashboard. thesunny.in signs them straight into a real HRMS & Payroll at `hr.thesunny.in`, which runs in their own private Postgres database. That database is:
- provisioned on first use;
- backed up nightly and pulled weekly to EILHO;
- exportable;
- read-only (not deleted) after expiry.

**Architecture:**
- thesunny.in stays the identity centre. Phase 4 already built the `tenants` and `sso_grants` tables and the `/api/open`, `/api/sso/redeem`, `/alive` and `/provisioned` routes, and the nightly backup. Here they are generalised from one app (`gst-bill`) to two (`gst-bill`, `hrms`).
- The HRMS code under `demos/hrms` serves both the demo (unchanged) and the real app. The real app is a second container of the same image with `HRMS_MODE=real`. In real mode:
  - Every API request runs inside an AsyncLocalStorage tenant context, taken only from a signed JWT claim (`tid`).
  - `config/db.js` becomes a proxy that resolves to that tenant's own knex pool, connected as that tenant's own Postgres role. Because of this, the 52 modules that `require('config/db')` stay unchanged.
  - The first SSO provisions the database:
    1. role + database;
    2. migrations;
    3. permissions and roles seeds;
    4. neutral company defaults;
    5. the owner user.
  - Only SSO logins are accepted.
  - A read-only session blocks writes.
- The host backup script also dumps `t<id>_hr` databases from the new `thesunny-hr-db`.

**Tech Stack:**
- thesunny.in: PHP 8.3 + SQLite (`api/`).
- HRMS: Node 22 + Express 4 + knex 3 + pg 8, React/Vite client (`demos/hrms`).
- Database: Postgres 16 (`postgres:16-alpine` on Oracle; local `C:/Program Files/PostgreSQL/16/bin` binaries for a throwaway test cluster).
- Ops: bash host script, Mailcow nginx.

**Spec:** `docs/superpowers/specs/2026-12-25-saas-platform-design.md`. The sections that bind this plan are D (expiry → read-only + export), E (SSO), F (tenants, backups) and G (HRMS line: "Express middleware selects a pg pool per tenant (pool cache, max idle); Postgres database per tenant; knex migrations run on provisioning"). The Phase 4 plan `docs/superpowers/plans/2026-12-25-sso-tenants-phase4.md` (its Rulings P2–P8 and the R7 nonce cookie) is the precedent this plan follows.

## Global Constraints

- Anti-goal: **one customer seeing another customer's data**, whether by URL, token reuse, a pooled connection, an upload path or a backup.
  - The tenant comes only from the server-signed JWT (`tid`), never from a URL, query, body or header the client chooses.
  - Each tenant has its own Postgres role, and that role can connect to its own database only (`REVOKE CONNECT … FROM PUBLIC`).
  - With `HRMS_MODE=real`, any database access outside a tenant context throws. It must fail closed, never fall back to a default database.
- Anti-goal: **no Endolite data on Oracle or reachable by customers.**
  - Real tenants never run seeds `03_company.js`–`08_exit.js`: they contain an Endolite-named company and staff.
  - Never read or copy `D:\HRMS` (the live Endolite HRMS) or any file outside `D:\thesunny.in`.
- Anti-goal: **customer data is never deleted automatically.**
  - Expired → read-only + export.
  - Delete only via the Phase 4 admin double-confirm, then a final dump.
- Anti-goal: **do not break** the live HRMS demo (`hrms.thesunny.in`, `thesunny-hrms` + `thesunny-hrms-db`), GST real app, other demos, Mailcow, or MeshCentral. With `HRMS_MODE` unset the HRMS code behaves exactly as today.
- Anti-goal: **no passwords, keys or tokens** in git, the client bundle, or chat.
  - Secrets are files under `/opt/thesunny/secret/`, mounted read-only into `/run/secrets/`.
- Names:
  - project slug `hrms`; SSO suffix `hr`; real host `hr.thesunny.in`;
  - tenant database `t<tenantId>_hr`, role `u<tenantId>_hr`;
  - names must match `^t[0-9]{1,9}_hr$` / `^u[0-9]{1,9}_hr$` before use in any SQL.
- Tenant role password = first 32 hex chars of `HMAC-SHA256(key = hr master key, msg = db name)`. It is never stored.
- Secrets, each a file of 65 bytes as in Phase 4:
  - `hr-db-root.pass` (postgres superuser, only inside thesunny-hr-db);
  - `hr-prov.pass` (role `hr_prov`);
  - `hr-master.key`;
  - `sso-hrms.key` (also mounted into thesunny-php, like `sso-gst-bill.key`);
  - `hr.env` (`JWT_ACCESS_SECRET`, `JWT_REFRESH_SECRET`, `ENCRYPTION_KEY`, each new and different from the demo's `hrms.env`).
- SSO is unchanged from Phase 4:
  - token 60 s, single use, nonce cookie `ts_sso_n`;
  - header `X-SSO-Key` to `http://thesunny-web/` with `Host: thesunny.in`;
  - alive at most every **300 s** per session, with grace **900 s** when thesunny.in is unreachable;
  - `alive:false` ends the session at once.
- Mail from the real app: `From: noreply@thesunny.in`, `Reply-To:` the owner's email, SMTP `postfix-mailcow:25`, at most **30 mails per tenant per day**.
- Backups:
  - `/opt/thesunny/backups/tenants/<db>/<db>-YYYYmmdd-HHMM.sql.gz`, mode 600, kept 14 days;
  - deleted tenants' final dumps kept 45 days;
  - a dump is kept only if pg_dump's `-- PostgreSQL database dump complete` is among its last 5 lines (Ruling R6: pg_dump ≥16.10 appends `--` and `\unrestrict <key>` after it).
- Dev-only env hooks are allowed only if the production default is unchanged, and are never set in `deploy/`:
  - `TS_SSO_HOST_HR`
  - `HR_CENTRAL_URL`
  - `HR_SECRETS_DIR`
  - `HR_PROV_HOST`
  - `HR_PROV_PORT`
  - `HR_MAIL_FAKE_DIR`
- Tests, all of which stay green:
  - `sh tests/run.sh`;
  - `node --test tests/*.test.js`;
  - `sh tests/gst/run.sh`;
  - the new `sh tests/hr/run.sh` (throwaway Postgres 16 cluster via `initdb` in a temp dir, port 55433, trust auth, removed at exit; it never touches an installed Postgres service).

## Rulings (planner)

- **H1 — one codebase, two modes.** `HRMS_MODE=real` switches behaviour, like P1 in Phase 4.
  - The real container uses the same image `thesunny-hrms:1` with a different env.
  - Cost: an HRMS change reaches both at the next deploy, so the tests run in both modes.
- **H2 — tenant from the token.**
  - Access and refresh JWTs gain `tid` (tenant id), `gid` (SSO grant id) and `ro` (read-only).
  - `src/tenant/scope.js` verifies the Bearer token, or the refresh cookie on `/auth/refresh`, `/auth/logout` and `/tenant/export`, then runs the rest of the request in `context.run({tenantId, grantId, readOnly}, next)`.
  - Because the JWT secrets are shared across tenants, `authenticate` must also check `payload.tid === context tenantId`.
  - Cost: none beyond a claim check.
- **H3 — pools.**
  - One knex per tenant, `pool {min: 0, max: 4, idleTimeoutMillis: 600000}`.
  - The cache holds at most 50 tenants; the least recently used is destroyed first.
  - Cost: a cold tenant pays one connect.
- **H4 — provisioning.**
  - Lazy, on the first SSO, under `pg_advisory_lock(tenantId)` on the `hr_prov` connection. Steps:
    1. `CREATE ROLE u<id>_hr LOGIN PASSWORD …` (PG16: then `GRANT u<id>_hr TO hr_prov WITH SET TRUE`, so `hr_prov` may own-assign);
    2. `CREATE DATABASE t<id>_hr OWNER u<id>_hr`;
    3. `REVOKE CONNECT, TEMP ON DATABASE t<id>_hr FROM PUBLIC`.
  - Then, connected as the tenant role:
    1. `knex.migrate.latest()`; `pg_trgm` is a trusted extension, so the owner can create it;
    2. seeds `01_permissions` and `02_roles`;
    3. `bootstrapTenant()`.
  - Each step is idempotent. Then report to `/api/sso/provisioned`.
  - Cost: the first Open takes a few seconds.
- **H5 — owner-only logins for now** (same as P5).
  - The owner is created as `is_super_admin`, with an unusable random bcrypt password.
  - Blocked in real mode:
    - `POST /auth/login`, `/auth/forgot-password`, `/auth/reset-password`, `/auth/change-password`, `/auth/2fa/*`;
    - writes to `/users` and `/roles`;
    - `/iclock` and `/biometric/agent`.
  - Employees can be added as records, but ESS staff logins come in a later phase. A tenant cannot be chosen at a login form without breaking the anti-goal.
  - Cost: no employee self-service yet. This is stated on the project page text by the owner later, not by this plan.
- **H6 — neutral defaults.** `src/tenant/bootstrap.js` creates:
  - the company (name = owner's name + "'s Company"; editable);
  - one branch "Head Office";
  - the statutory rows (PF/ESI/PT/tax/statutory_settings);
  - the settings;
  - the email templates;
  - default grade, department, designation, employment type and shift.

  It takes these from seed `03_company.js`, minus every company identity field (CIN/PAN/TAN/GSTIN/addresses/phone/email). The rows are copied into a data module `src/tenant/defaults.js`; the seed file is left unchanged.
  - Cost: statutory rates are seed-shaped. The company must check them before live payroll, as the seed's own comment says.
- **H7 — uploads per tenant.**
  - `<UPLOAD_DIR>/t<id>/` in real mode, via `uploadRoot()`. It replaces the module-level `UPLOAD_ROOT`/`ROOT` constants in `middleware/upload.js`, `employees/photo.routes.js` and `payroll/payslip.service.js`.
  - Demo mode keeps `<UPLOAD_DIR>` as is.
  - Nightly backup also writes `t<id>_hr-uploads-YYYYmmdd-HHMM.tar.gz` (mode 600, same retention).
  - Export is SQL only. Cost: uploaded documents are not in the customer's self-export, only in backups.
- **H8 — export.**
  - `GET /api/v1/tenant/export`, authorised by the refresh cookie (SameSite=Strict, a GET download, does not rotate the cookie).
  - It streams `pg_dump --no-owner --no-acl` of the session's own tenant, run as the tenant role, as `hrms-<YYYYmmdd>.sql`.
  - The image adds `postgresql16-client`.
  - SSO `next=export` redirects there. It works in read-only mode.
- **H9 — background job.** `settleDays` (biometric) does not run in real mode, because biometric devices are blocked there.
- **H10 — central is generalised, not forked.**
  - `sso_apps()` gains `hrms`.
  - The `^t[0-9]{1,9}_gst$` checks in `api/lib/sso.php` and `api/tools/tenant-report.php` become `^t[0-9]{1,9}_(gst|hr)$`.
  - Desk and pages already go by `sso_apps()`.

## Review Focus

1. **Cross-tenant by token.** An access token or refresh cookie minted for tenant A, presented while tenant B's context is somehow active, or edited to carry B's `tid`, gets 401: the signature fails, or `tid` mismatches. Tenant B's role cannot connect to `t<A>_hr`.
2. **No context = no database.** In real mode, a route or job that touches `knex` without a tenant context throws `NO_TENANT_CONTEXT` (500, logged). It never queries `hrms` or any default database.
3. **Pool after delete.** After the backup script drops `t<A>_hr`, a still-open session for A gets 401 or 503 (alive says deleted, or the connection fails). It never reaches another database. Re-opening later re-provisions an empty database.
4. **Central changes reach HRMS within 300 s.** Logout, block or revoke on thesunny.in ends the HRMS session. After expiry, writes give 403 `READ_ONLY` and GET still works.
5. **Demo safety.** With `HRMS_MODE` unset:
   - login, demo guard and `scripts/demo-reset.js` behave exactly as today;
   - `/sso` and `/api/v1/tenant/export` return 404;
   - `demo-reset.js` refuses when `HRMS_MODE=real`.

---

### Task 1: Central — HRMS as a second SSO app

**Files:**
- Modify: `api/lib/sso.php` (`sso_apps`, db-name regex), `api/tools/tenant-report.php` (regex), `api/lib/db.php` (no schema change; only if a GST-only literal is found)
- Test: `tests/sso_test.php`, `tests/tenants_test.php`

**Interfaces:**
- Produces: `sso_apps()['hrms'] === ['suffix' => 'hr', 'host' => 'hr.thesunny.in', 'base' => <TS_SSO_HOST_HR or https://hr.thesunny.in>]`. Key file `sso-hrms.key`.

- [ ] **Step 1: Failing tests:**
  - `test_hrms_tenant_db_name`: `tenant_ensure($uid, 'hrms')['db_name'] === "t{$id}_hr"`. The same user's `gst-bill` tenant is a separate row.
  - `test_open_hrms_url`: a trial user's `sso_open($u, 'hrms', '')['url']` starts with `https://hr.thesunny.in/sso?t=`. Note: no `.php`, because the HRMS route is `/sso`. Make the path part of the `sso_apps()` entry: `'path' => '/sso'` for hrms, `'/sso.php'` for gst-bill.
  - `test_redeem_hrms_key_isolated`: a `gst-bill` key cannot redeem an `hrms` token, and the reverse also fails.
  - `test_report_accepts_hr_db`: tenant-report `{"db":"t5_hr","size_mb":2,"backup_at":…}` updates tenant 5. `{"db":"t5_hrx"}` is ignored.
- [ ] **Step 2: Run** `sh tests/run.sh sso` and `sh tests/run.sh tenants`. Expected: FAIL.
- [ ] **Step 3: Implement** as in the Interfaces above. Existing gst-bill URLs stay byte-identical.
- [ ] **Step 4: Run** `sh tests/run.sh` and `node --test tests/*.test.js`. Expected: all PASS.
- [ ] **Step 5: Commit:** `git commit -m "sso: hrms as second SSO app (hr.thesunny.in, t<id>_hr)"`

### Task 2: HRMS test harness + tenant context and pools

**Files:**
- Create: `tests/hr/run.sh`, `tests/hr/helpers.js`, `demos/hrms/server/src/tenant/context.js`, `demos/hrms/server/src/tenant/pools.js`, `demos/hrms/server/src/tenant/secrets.js`
- Modify: `demos/hrms/server/src/config/db.js`
- Test: `tests/hr/context.test.js`

**Interfaces:**
- `context.js`: `run(store, fn)`, `current(): {tenantId, grantId, readOnly} | undefined`, `isReal(): boolean` (`process.env.HRMS_MODE === 'real'`).
- `secrets.js`: `readSecret(name): string`, reading from `(HR_SECRETS_DIR || '/run/secrets')/<name>`, trimmed. Empty or missing throws. `tenantPassword(dbName): string`.
- `pools.js`: `tenantKnex(tenantId): Knex` (validates names, H3 cache), `destroyTenant(tenantId): Promise<void>`, `destroyAll(): Promise<void>`. Connection host/port: `DB_HOST`/`DB_PORT`.
- `config/db.js`:
  - not real: exports the singleton exactly as today;
  - real: exports a `Proxy` over a function target, whose `apply`/`get` forward to `tenantKnex(current().tenantId)`, and which throws `ApiError(500, …, 'NO_TENANT_CONTEXT')` when there is no context.
- `run.sh`: `initdb -U postgres -A trust` into a mktemp dir, `pg_ctl -o "-p 55433" start`, then runs `deploy/hr-db-init/01-prov.sh`-equivalent SQL (Task 3 creates that file; until then the harness creates role `hr_prov` the same way), then `npm ci` in `demos/hrms/server` if `node_modules` is missing, then `node --test tests/hr/`, and stops and removes the cluster on exit (trap).

- [ ] **Step 1: Failing tests** (`tests/hr/context.test.js`, with two tenant DBs created by the helper as `hr_prov`):
  - `real mode: knex outside context throws NO_TENANT_CONTEXT`.
  - `queries in context A see only A`: insert a row in A's `settings` table; in context B, the same select returns 0 rows.
  - `role B cannot connect to t<A>_hr`: a pg client with B's credentials and database A gets `permission denied for database`.
  - `bad tenant id rejected`: `tenantKnex(0)` and `tenantKnex('1;drop')` throw.
  - `demo mode: db.js is the plain knex singleton` (a child process with `HRMS_MODE` unset: `typeof require('./src/config/db').raw === 'function'` and no context needed).
  - `pool cache evicts LRU over 50` (use a lowered cap via the exported `_setCap(n)` test hook).
- [ ] **Step 2: Run** `sh tests/hr/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/hr/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "hrms: tenant context, per-tenant pools, test cluster"`

### Task 3: Provisioning + neutral bootstrap

**Files:**
- Create: `demos/hrms/server/src/tenant/provision.js`, `demos/hrms/server/src/tenant/bootstrap.js`, `demos/hrms/server/src/tenant/defaults.js`, `deploy/hr-db-init/01-prov.sh`
- Modify: `demos/hrms/server/scripts/demo-reset.js` (refuse when `HRMS_MODE=real`), `tests/hr/run.sh` (use `01-prov.sh`)
- Test: `tests/hr/provision.test.js`

**Interfaces:**
- `provisionTenant(tenantId: number, owner: {email, name, mobile}): Promise<{ownerUserId: number}>`, per H4. The provisioning connection is `hr_prov` at `HR_PROV_HOST`/`HR_PROV_PORT` (default `DB_HOST`/`DB_PORT`), password `readSecret('hr-prov.pass')`.
- `bootstrapTenant(knex, owner): Promise<number>` (owner user id), per H6. It is idempotent: if a company exists it changes nothing, and it returns the existing super admin.
- `01-prov.sh` (docker-entrypoint-initdb.d): creates `hr_prov LOGIN CREATEDB CREATEROLE PASSWORD <from /run/secrets/hr-prov.pass>`. The password is read via a psql variable, never echoed. It also sets `ALTER ROLE hr_prov SET createrole_self_grant = 'set, inherit'`.

- [ ] **Step 1: Failing tests:**
  - `provision creates db, role, schema, owner`: afterwards `t<id>_hr` exists, `knex_migrations` is up to date, `permissions` count > 0, and a `users` row exists with the owner email, `is_super_admin = true` and `is_active = true`.
  - `provision twice is a no-op`: the second call returns the same owner id; there is 1 company and 1 super admin.
  - `provision resumes after partial failure`: create only role and database (simulate a crash after step 2), then call provision. It completes.
  - `two concurrent provisions of one tenant both succeed with one owner`.
  - `no Endolite data`: after provisioning, every text column of `companies`, `branches`, `users`, `employees` and `email_templates` is free of `/endolite/i`. Also `defaults.js` source contains no `endolite` (case-insensitive) and no 10-char PAN pattern `[A-Z]{5}[0-9]{4}[A-Z]`.
  - `PUBLIC cannot connect`: a third role gets `permission denied`.
  - `demo-reset refuses in real mode`: exit code 1.
- [ ] **Step 2: Run** `sh tests/hr/run.sh`. Expected: new tests FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/hr/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "hrms: lazy tenant provisioning with neutral defaults"`

### Task 4: SSO login, tenant-scoped tokens, alive, real-mode guards

**Files:**
- Create: `demos/hrms/server/src/tenant/central.js`, `demos/hrms/server/src/tenant/scope.js`, `demos/hrms/server/src/tenant/sso.routes.js`, `demos/hrms/server/src/middleware/realGuard.js`
- Modify: `src/utils/tokens.js` (claims `tid`, `gid`, `ro` when given), `src/modules/auth/auth.service.js` (`issueSession(user, req, extra)` passes the claims; `refresh` keeps them from the presented refresh token; in real mode, `refresh` also requires the presented `tid` to equal the context), `src/middleware/authenticate.js` (real: `payload.tid === current().tenantId`), `src/app.js` (mount order, below), `src/index.js` (skip `settleDays` in real mode; `destroyAll()` on shutdown), `src/modules/auth/auth.routes.js` (`GET /auth/mode`)
- Test: `tests/hr/sso.test.js`

**Interfaces:**
- `central.js`: `centralCall(path, body): Promise<object|null>`. It POSTs JSON to `(HR_CENTRAL_URL || 'http://thesunny-web') + path` with `Host: thesunny.in` and `X-SSO-Key: readSecret('sso-hrms.key')`, with a 5 s timeout. It returns null on network failure.
- `GET /sso?t=<token>` (real only, else 404):
  - redeem `{slug:'hrms', t, n: cookie ts_sso_n}`;
  - provision if `tenant.status !== 'ready'`, then report;
  - inside `context.run` for that tenant, find the owner (super admin, preferring the redeemed email);
  - `issueSession` with `{tid, gid: grant_id, ro: read_only}`;
  - set the refresh cookie exactly as `auth.controller` does;
  - 302 to `/` or, for `next=export`, to `/api/v1/tenant/export`.
  - Failure pages are plain HTML with a link to `https://thesunny.in/desk.html`, the same wording as GST `sso.php`.
- Mount order in `app.js`, real mode:
  1. helmet/cors/json/cookies;
  2. `GET /sso`;
  3. `scope`;
  4. `realGuard`;
  5. limiter;
  6. routes.

  The demo order is unchanged.
- `realGuard`:
  - H5 blocks give 403 `{success:false, code:'NOT_IN_REAL_MODE'}`;
  - read-only (`current().readOnly`) blocks every non-GET/HEAD except `/auth/refresh` and `/auth/logout`, with 403 code `READ_ONLY`;
  - alive: in-memory map `gid → {okAt, checkedAt, readOnly}`; check when `now - checkedAt >= 300`;
  - `alive:false` revokes the user's refresh tokens in that tenant and answers 401 code `SESSION_ENDED`;
  - unreachable: allowed while `now - okAt < 900`, then `SESSION_ENDED`;
  - a changed `read_only` applies to this request onwards.
- `GET /api/v1/auth/mode` → `{mode:'real'|'demo', loginUrl:'https://thesunny.in/login.html', deskUrl:'https://thesunny.in/desk.html'}`.

- [ ] **Step 1: Failing tests** (a fake central: a local `http.createServer` on a random port answering redeem/alive/provisioned from a test table; `HR_CENTRAL_URL` points at it):
  - `sso redeem → cookie → refresh gives access token with tid`.
  - `token of tenant A rejected when tid edited` (re-sign with a wrong key, 401) and `when presented for tenant B` (a token whose `tid` is A, with the context forced to B via a crafted refresh for B, gives 401).
  - `second /sso with same token fails` (central says no, 400 page, no cookie).
  - `alive false → next API call 401 SESSION_ENDED and refresh fails`.
  - `alive read_only → POST /employees 403 READ_ONLY, GET /employees 200`.
  - `central down: works until 900 s after last ok, then SESSION_ENDED` (inject the clock via the exported `_now` test hook).
  - `blocked in real mode`: `POST /auth/login`, `POST /auth/forgot-password`, `POST /users`, `GET /iclock/cdata` give 403.
  - `demo mode unchanged`: `GET /sso` 404, `POST /auth/login` reaches validation (400/401, not 403 NOT_IN_REAL_MODE).
- [ ] **Step 2: Run** `sh tests/hr/run.sh`. Expected: new tests FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/hr/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "hrms: SSO-only login, tenant-scoped tokens, alive + read-only guard"`

### Task 5: Uploads, mail and export per tenant

**Files:**
- Create: `demos/hrms/server/src/tenant/export.routes.js`, `demos/hrms/server/src/tenant/uploadRoot.js`
- Modify: `src/middleware/upload.js`, `src/modules/employees/photo.routes.js`, `src/modules/payroll/payslip.service.js` (use `uploadRoot()`), `src/modules/notifications/mail.service.js` (real mode: from/reply-to/cap), `src/config/env.js` (no new required vars), `demos/hrms/Dockerfile` (`apk add --no-cache postgresql16-client`)
- Test: `tests/hr/tenant_io.test.js`

**Interfaces:**
- `uploadRoot(): string`. Real mode: `path.join(env.upload.dir, 't' + tenantId)`, created on first use with mode 0700. Demo: `env.upload.dir`.
- Mail, real mode:
  - `from: 'noreply@thesunny.in'`, `replyTo`: the tenant owner's email (super admin);
  - at most 30 per tenant per day: an in-memory count keyed `tenantId:YYYY-MM-DD` (IST), a warn log over the cap, and `sendTemplate` returns false;
  - transport `postfix-mailcow:25`, no auth, unless `HR_MAIL_FAKE_DIR`, which writes `.eml` files for tests.
- `GET /api/v1/tenant/export` (real only): per H8, `Content-Disposition: attachment; filename="hrms-YYYYmmdd.sql"`. The child process gets `PGPASSWORD` in its env, never in argv.

- [ ] **Step 1: Failing tests:**
  - `upload lands under t<id>/ and B cannot fetch A's photo`: tenant A uploads an employee photo. `GET` of that photo path while authenticated as B gives 404.
  - `mail: from/reply-to and cap 30` (fake dir: 30 files after 31 sends; headers checked).
  - `export: contains a row made in A and nothing of B`; the SQL dump includes A's employee code and not B's.
  - `export works read-only`.
  - `export with no or invalid refresh cookie 401`.
  - `demo: uploadRoot() === UPLOAD_DIR`.
- [ ] **Step 2: Run** `sh tests/hr/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/hr/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "hrms: per-tenant uploads, mail limits, self-export"`

### Task 6: Client — real-mode UI

**Files:**
- Create: `demos/hrms/client/src/lib/mode.js`
- Modify: `client/src/pages/Login.jsx`, `ForgotPassword.jsx`, `ResetPassword.jsx`, `ChangePassword.jsx`, `Security.jsx` (real → `window.location.replace(loginUrl or deskUrl)`), `client/src/components/Sidebar.jsx` and `Topbar.jsx` (real: hide Users, Roles, User permissions, Security/2FA, Change password, Biometric machines/device pages; add "Back to thesunny.in" link and an "Export my data" link to `/api/v1/tenant/export`), `client/src/components/Layout.jsx` (read-only banner: "Your plan has ended. You can view and export your data. To keep working, choose a plan." with link `https://thesunny.in/desk.html`), `client/src/api/client.js` (on 401 `SESSION_ENDED` → `window.location.replace(deskUrl)`; on 403 `READ_ONLY` → toast with the banner text)
- Test: `tests/hr/client_build.test.js` (runs `npm ci && npm run build` in `client` once, then greps the bundle)

**Interfaces:**
- `getMode(): Promise<{mode, loginUrl, deskUrl}>`: cached; from `GET /api/v1/auth/mode`. The read-only state comes from `/auth/me`, so add `readOnly` to `publicUser` from the token's `ro` in real mode.

- [ ] **Step 1: Failing tests:** the built bundle (`client/dist/assets/*.js`) contains `auth/mode`, the banner sentence and `SESSION_ENDED`. Its count of `/endolite/i` matches is not higher than the count in master's client build, which is built once in a temporary `git worktree` of master and cached under the test temp dir.
- [ ] **Step 2: Run** `sh tests/hr/run.sh`. Expected: FAIL.
- [ ] **Step 3: Implement.** Demo-mode screens are unchanged.
- [ ] **Step 4: Run** `sh tests/hr/run.sh`. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "hrms client: SSO-only screens, read-only banner, export link"`

### Task 7: Deploy files, backups, pull

**Files:**
- Modify: `deploy/docker-compose.yml`, `deploy/tools/tenant-backup.sh`, `deploy/tools/tenant-pull-export.sh`, `tools/pull-tenant-backups.sh` (comment only if the regex lives server-side)
- Create: `deploy/thesunny-hr.conf` (Mailcow nginx), `deploy/hr-db-init/01-prov.sh` (from Task 3; keep it)
- Test: `tests/deploy.test.js`, `tests/gst/backup_script_test.sh` (extend, or add `tests/hr/backup_script_test.sh`)

**Interfaces:**
- Compose:
  - `hr` service: `image thesunny-hrms:1`, `container_name thesunny-hr`, `env_file ./secret/hr.env`.
    - env: `HRMS_MODE=real`, `NODE_ENV=production`, `DB_HOST=thesunny-hr-db`, `CLIENT_URL=https://hr.thesunny.in`, `SMTP_HOST=postfix-mailcow`, `SMTP_PORT=25`.
    - Secrets mounted read-only: `hr-prov.pass`, `hr-master.key`, `sso-hrms.key`.
    - Volume `./hr-uploads:/srv/server/uploads`; networks `[mailcow, hr]`; `mem_limit 512m`.
    - Override `DEMO_MODE=0`, because the Dockerfile sets `DEMO_MODE=1`. This also needs the guard to check `HRMS_MODE !== 'real'`, which Task 4 adds.
  - `hr-db` service: `postgres:16-alpine`, `container_name thesunny-hr-db`, `POSTGRES_PASSWORD_FILE=/run/secrets/hr-db-root.pass`, `./hr-db-init:/docker-entrypoint-initdb.d:ro`, `./hr-db:/var/lib/postgresql/data`, `mem_limit 512m`, network `hr` (`internal: true`).
  - `php` service gains the `sso-hrms.key` mount.
- `thesunny-hr.conf`: `server_name hr.thesunny.in`; 80 → 301 https. 443 uses the Mailcow cert, with `resolver 127.0.0.11` + `set $ts_hr thesunny-hr:4000; proxy_pass http://$ts_hr;`. There is no auth_request, and `location ^~ /api/sso/ { return 404; }` is not needed: the app has no such path.
- `tenant-backup.sh`: a second engine block for `^t[0-9]{1,9}_hr$`, reusing the trailer, retention, report and delete logic:
  - list: `psql -Atc "select datname from pg_database"` in thesunny-hr-db;
  - dump: `pg_dump -U postgres --no-owner` (password from the mounted secret inside the container, as Phase 4 does for MariaDB);
  - uploads: tar of `/opt/thesunny/hr-uploads/t<id>`;
  - delete: `DROP DATABASE … WITH (FORCE); DROP ROLE u<id>_hr`.
- `tenant-pull-export.sh`: the regexes accept `t[0-9]{1,9}_(gst|hr)` dirs and the files `…\.sql\.gz` and `t<id>_hr-uploads-…\.tar\.gz`.

- [ ] **Step 1: Failing tests:**
  - `deploy.test.js`: compose has `thesunny-hr` with `HRMS_MODE=real`, no dev hooks (`HR_CENTRAL_URL`, `HR_SECRETS_DIR`, `HR_PROV_HOST`, `HR_PROV_PORT`, `HR_MAIL_FAKE_DIR`, `TS_SSO_HOST_HR`), and `hr` network internal. `thesunny-hr.conf` uses resolver + variable. The `hrms` demo service is byte-identical to master.
  - Backup script test against the throwaway cluster:
    - dumps `t1_hr` with the trailer and mode 600;
    - ignores `hrms_demo` and `postgres`;
    - a truncated dump is discarded;
    - a `delete_requested` tenant is final-dumped to `deleted/` and then dropped.
  - The pull-export test accepts `t3_hr/t3_hr-20261226-0230.sql.gz` and rejects `t3_hrx/…`.
- [ ] **Step 2: Run** `node --test tests/deploy.test.js` and the backup test. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** all four suites. Expected: PASS.
- [ ] **Step 5: Commit:** `git commit -m "deploy: hr.thesunny.in real HRMS, hr-db, backups and pull for t<id>_hr"`

### Task 8: End-to-end on EILHO + Deploy section

**Files:**
- Create: `tests/e2e-phase5.js` (headless Chrome, same style as `tests/e2e-phase4.js`)
- Modify: this plan's Deploy section (below), only to fix any step the E2E shows wrong

- [ ] **Step 1: Write** `tests/e2e-phase5.js`. It starts:
  - the central PHP dev server (as e2e-phase4);
  - the throwaway Postgres;
  - the HRMS server in real mode on a local port, with `TS_SSO_HOST_HR` pointing at it.

  Then the flow:
  1. Sign up user A, OTP, then Open HRMS. A lands on the HRMS dashboard with the company name.
  2. A adds a department and an employee.
  3. Export downloads SQL containing the employee code.
  4. User B signs up and opens HRMS. B sees 0 employees.
  5. Set A's subscription to expired. Within one alive window (use a 5 s test interval via `HR_ALIVE_TEST_SEC`, a dev hook never set in deploy), A sees the read-only banner and "Add employee" fails with the READ_ONLY toast.
  6. A logs out on thesunny.in, and the HRMS session ends.
  7. There are no console errors.
- [ ] **Step 2: Run** `node tests/e2e-phase5.js`. Expected: all steps PASS. Also run `node tests/e2e-phase4.js` (GST still works).
- [ ] **Step 3: Commit:** `git commit -m "e2e: phase 5 HRMS real app"`

## Deploy (Oracle; only after owner OK, as Phase 4)

1. Drift check:
   - live compose, Mailcow confs and the `hrms` demo service against git;
   - the live `projects` row `hrms` has an **empty `app_host`** and `kind=demo` (admin Projects, read only). This is the go-live gate: member.php / pages.php show "Open" only for a non-empty `app_host`, so copying `api` in step 5 must not show "Open" for a not-yet-running hr.thesunny.in. If it is set, stop and ask the owner;
   - a backup to `/root/thesunny-YYYYmmdd-phase5.tgz` (incl. `secret/` and the Mailcow confs) and `data/app-pre-phase5.sqlite`.
2. DNS: A record `hr.thesunny.in` → 137.23.55.233 (grey cloud, ttl 300).
3. Mailcow:
   - `ADDITIONAL_SAN` += `hr.thesunny.in`;
   - `docker compose up -d acme-mailcow`;
   - check that the cert has hr via an SNI check.
4. Secrets (never printed). postgres-alpine runs as uid 70; node runs as uid 1000; php is group 82.

   | File | Owner | Mode | Used by |
   |---|---|---|---|
   | `hr-db-root.pass` | 70:70 | 400 | thesunny-hr-db |
   | `hr-prov.pass` | 70:1000 | 440 | hr-db init + thesunny-hr |
   | `hr-master.key` | root:1000 | 440 | thesunny-hr |
   | `sso-hrms.key` | root:82 | 440 | thesunny-php |
   | `hr/sso-hrms.key` (same bytes) | root:1000 | 440 | thesunny-hr |
   | `hr.env` | root:1000 | 440 | thesunny-hr (new JWT/ENCRYPTION secrets) |

   First create the folders (they do not exist yet; Docker would create a missing bind-mount source as root:root 755, and node, uid 1000, could then not write uploads):
   - `install -d -o root -g 1000 -m 750 /opt/thesunny/secret/hr` (holds the node-readable copy `hr/sso-hrms.key`);
   - `install -d -o 1000 -g 1000 -m 700 /opt/thesunny/hr-uploads` (bind-mounted to `/srv/server/uploads` in `thesunny-hr`).

   Verify that each container can read its own files, and that the demo `thesunny-hrms` container mounts none of them. Compose (Task 7) mounts `./secret/hr/sso-hrms.key` into `thesunny-hr`.
5. Copy and build:
   - api, www, the hrms source, compose, `hr-db-init/01-prov.sh` (644) and `tools/tenant-pull-export.sh` (root 700). **Not** `tools/tenant-backup.sh` yet: it is installed in step 6, once hr-db is up;
   - rollback tag first: `docker tag thesunny-hrms:1 thesunny-hrms:pre-phase5` (the demo's current image);
   - `docker compose build hrms`. The image is shared, so recreate `hrms` (demo) too, and check the demo login page afterwards.
6. `docker compose up -d hr-db hr php web`. Check (internal only; the public vhost comes in step 7):
   - `hr_prov` exists;
   - uploads are writable by node: `docker exec thesunny-hr sh -c 'touch /srv/server/uploads/.w && rm /srv/server/uploads/.w'` exits 0;
   - `/sso` without t → 400 page: `docker exec thesunny-web wget -S -qO- http://thesunny-hr:4000/sso` shows `HTTP/1.1 400` in the headers (busybox wget then exits 1; that is expected).

   Then, in this same step (hr-db is now up), install the backup script and smoke-run its hr engine with the default docker-exec commands:
   - copy `tools/tenant-backup.sh` to `/opt/thesunny/tools/` (root 700);
   - `ENGINES=hr /opt/thesunny/tools/tenant-backup.sh` exits 0 (no tenants yet: it lists the databases through `docker exec thesunny-hr-db` and dumps nothing). This is the first run of the nested `sh -c` quoting of `HR_DUMP`/`HR_SQL`; a failure here stops the deploy (go to Rollback).
7. Install the Mailcow `thesunny-hr.conf`, nginx -t, reload. Then the public checks:
   - `hr.thesunny.in` without a session → the SPA redirects to thesunny.in login;
   - `https://hr.thesunny.in/sso` without t → 400 page.
8. Central: projects `hrms` → `kind=saas`, `app_host=hr.thesunny.in` (audited as `admin:deploy`).
9. Live test with `info+p5test@thesunny.in`:
   - signup → Open HRMS → add an employee → export;
   - run the backup script once, then the pull;
   - delete via the admin double confirm → backup script run → DB and role dropped, folder removed;
   - remove the test user's rows (as Phase 4).
10. Final health:
    - all thesunny pages;
    - the 5 demos (hrms demo login works);
    - gst and hr 302/200;
    - mail and remote 200;
    - `/api/sso/alive` 404 publicly.
11. Rollback:
    - `docker compose stop hr hr-db`, remove `thesunny-hr.conf` (nginx -t, reload);
    - reset the project `hrms` to `kind=demo` with an empty `app_host`;
    - restore the tgz;
    - demo image: `docker tag thesunny-hrms:pre-phase5 thesunny-hrms:1`, then `docker compose up -d --force-recreate hrms` and check the demo login page.
