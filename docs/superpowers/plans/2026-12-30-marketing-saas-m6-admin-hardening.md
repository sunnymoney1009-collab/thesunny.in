# Marketing SaaS M6: admin, hardening and launch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The owner can run every customer workspace from `/admin` without seeing content by default. Workspaces are deleted on request or after a long lapse, with a 30-day final copy. An automated two-member (A/B) security suite proves isolation, and the branch ends ready for a live deploy that waits for the owner's OK.

**Architecture:**
- A new `api/lib/mkt_wslife.php` owns workspace deletion, the 30-day trash, the purge and the lapse sweep. The existing daily `api/cron.php` calls it (the php container mounts `data/` and `mkt-media/`).
- A new `api/lib/mkt_wsadmin.php` holds the admin Marketing API. Every read of a member workspace goes through `mkt_ws_use($w)` and returns to workspace 0 in `finally`. It never opens a workspace whose file does not exist.
- The admin UI is a new "Marketing" tab in `site/js/admin.js`. The platform knobs move there from the owner's marketing Settings.
- The security suite is one PHP test file that loops over the live route tables, so a route added later is covered automatically.

**Tech Stack:** PHP 8.3 + SQLite (PDO), plain JS (`site/js/admin.js`, `site/js/mkt.js`; `build.js` generates HTML), Node for the E2E script.

**Spec:** `docs/superpowers/specs/2026-12-27-marketing-agent-multiuser-design.md`. Sections 6.8a (leaving and deletion), 6.9 (Super Admin), 6.11 (security tests), 6.12 step 4 (before each deploy), 6.13 (M6). Carry-over: `docs/superpowers/notes/` m1 ("M6 (security suite)", "Before launch"), m2 ("M6: admin, security suite and launch"), m5 ("Next: M6", "Tell the owner").

## Global Constraints

- Stack stays PHP 8.3, SQLite and plain JS. No intl, no new Composer or npm dependencies.
- **Repo is public:** no secrets, no real customer data, no private company names. The E2E script reads logins only from environment variables.
- **Owner workspace 0 must keep working exactly as today.** Every existing test stays green unchanged, except where a task below names the test it edits. Workspace 0 can never be suspended, deleted, swept or listed in the admin Marketing tab.
- Additive schema only: `add_column_once` / `CREATE TABLE IF NOT EXISTS`. The `mkt_workspaces.status` CHECK stays `('active','suspended','deleted')`; purge is a column, not a status.
- **The workspace id never comes from the browser for member routes** (it comes from `mkt_member_guard`). Admin routes take `w` from the request, but only after `require_admin()`.
- **Admin privacy (spec 6.9):** the admin list shows counts and statuses, never content. Content is shown only after a written reason (10 to 300 characters). That writes `audit('admin:<id>', 'mkt-content-view', "w<N>: <reason>")`, and the member then sees `Admin viewed your workspace on <date>` (IST date, `j M Y`).
- **Deletion (spec 6.8a):**
  - the final copy is kept 30 days in `TS_MKT_TRASH` (default `/var/www/data/mkt-trash`), as `w<N>/db/`, `w<N>/media/` and `w<N>/mydata/`; the trash is never web-served;
  - lapse: read-only with no purchased credits; the warning mail goes out at 180 days, and the workspace is deleted at 210 days;
  - purchased credits are per user and are never erased by a workspace deletion.
- Secrets never appear in replies, logs or the error view (`mkt_redact`).
- **Look and versions:**
  - the skeuomorphic walnut/brass desk look applies to every new screen;
  - bump `admin.js` from `V + '.1'` to `V + '.2'` and `mkt.js` from `V+'.10'` to `V+'.11'` in `build.js`;
  - never hand-edit generated HTML.
- **Tests:**
  - PHP: `sh tests/run.sh [filter]`. Exit code 1 is Windows noise; trust the pass/fail counts.
  - Node: `node --test tests/*.test.js`.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- No deploy, push or merge in any task. Task 8 is owner-gated and is not dispatched to a subagent.

## Review Focus

1. **The worker writes to a workspace while it is being deleted.** `mkt_db()` re-creates an empty `w<N>.sqlite` on open. The purge must also remove a stray re-created `data/mkt/w<N>.sqlite`, and a deleted workspace must never be listed by `mkt_worker_workspaces()`. Tested in Task 1.
2. **The admin opens a deleted or missing workspace:** 404, and no new file is created in `data/mkt/`. Tested in Task 3.
3. **Lapse flip-flop:** a member renews at day 200, so `lapsed_at` and the warning are cleared. If they lapse again, the clock restarts from zero. A suspended workspace is never lapse-swept. Tested in Task 1.
4. **The typed delete confirmation** is trimmed and matched case-sensitively. A different case or another workspace's name changes nothing. Tested in Task 2 (member) and Task 3 (admin).
5. **One unreadable workspace DB** (corrupt file) shows `stats: null` with an error on its row. The rest of the admin list still returns 200. Tested in Task 3.

---

### Task 1: Workspace deletion, 30-day trash, purge and the lapse sweep

**Files:**
- Create: `api/lib/mkt_wslife.php`
- Modify: `api/lib/db.php` (columns), `api/boot.php` (require), `api/cron.php`, `worker/run.php` or the worker require list (so the worker can load the file, if it loads `api/lib` by list)
- Test: `tests/mkt_wslife_test.php`

**Interfaces:**
- Consumes: `mkt_ws_use`, `mkt_ws_dir`, `mkt_ws_media_root`, `mkt_ws_mydata_root`, `mkt_member_read_only(int $uid, int $w)`, `mkt_open_hold_jobs(int $w)`, `mkt_job_unhold(int $w, int $jobId, string $why)`, `mail_send`, `audit`.
- Produces:
  - columns on `mkt_workspaces`: `lapsed_at INTEGER`, `lapse_warned_at INTEGER`, `purged_at INTEGER`;
  - `mkt_ws_trash_dir(): string`;
  - `mkt_ws_delete(int $w, string $actor, string $why): array`. Returns `['ok' => true]`, or `['ok' => false, 'msg' => 'Already deleted.']` / `'Workspace not found.'`, and throws `InvalidArgumentException` for w ≤ 0;
  - `mkt_ws_purge_due(?int $now = null): int` (the number purged);
  - `mkt_ws_lapse_sweep(?int $now = null): array` → `['marked' => int, 'cleared' => int, 'warned' => int, 'deleted' => int]`.

- [ ] **Step 1: Write the failing tests** in `tests/mkt_wslife_test.php`. Use temp dirs for `TS_MKT_WS_DIR`, `TS_MKT_MEDIA`, `TS_MKT_MYDATA` and `TS_MKT_TRASH`, and clean them in `finally`.
  - `test_delete_moves_files_to_trash`:
    1. A member workspace w has a DB file, a media file under `w<N>/` and a My Data file.
    2. After `mkt_ws_delete($w, 'admin:1', 'test')`, the row is `deleted` with `deleted_at` set.
    3. None of the three source paths exist; `trash/w<N>/db/w<N>.sqlite`, `trash/w<N>/media/…` and `trash/w<N>/mydata/…` exist.
    4. An `audit_log` row has action `mkt-ws-delete` and target `w<N>: test`.
  - `test_delete_ws0_refused`: `mkt_ws_delete(0, …)` throws `InvalidArgumentException`, and no file under the ws0 paths moved.
  - `test_delete_twice`: the second call returns `Already deleted.`.
  - `test_delete_clears_meta_and_states`: the `mkt_meta_users` and `mkt_oauth_states` rows for w are gone, and rows for another workspace stay.
  - `test_delete_returns_open_holds`: an open hold for a job in w is returned (the member balance is back to its value before the hold). Purchased credits and ledger rows stay.
  - `test_deleted_ws_not_in_worker_list`: `mkt_worker_workspaces()` does not contain w.
  - `test_purge_after_30_days`:
    1. `mkt_ws_purge_due(deleted_at + 30*86400 - 1)` returns 0 and the trash stays.
    2. At `+ 30*86400`, it returns 1, `trash/w<N>` is gone and `purged_at` is set.
    3. A stray re-created `data/mkt/w<N>.sqlite` (with `-wal`/`-shm`) is removed too.
    4. A second run returns 0.
  - `test_lapse_marks_and_clears`:
    1. A member whose plan ended with 0 purchased credits gets `lapsed_at = now` (`marked` 1).
    2. After `mkt_test_plan`, the next sweep clears `lapsed_at` and `lapse_warned_at` (`cleared` 1).
  - `test_lapse_warns_at_180_once`: with `lapsed_at = now - 180*86400`, one mail goes to the member with the subject `Your AI Marketing Agent workspace will be deleted in 30 days`. The body names the workspace, the deletion date (IST) and `https://thesunny.in/plans.html`. A second sweep sends nothing.
  - `test_lapse_deletes_at_210`: with `lapsed_at = now - 210*86400` and the warning sent, the workspace is deleted (`deleted` 1) and its files are in the trash.
  - `test_lapse_skips_suspended_and_ws0`: a suspended lapsed workspace is not marked; workspace 0 is never touched.
  - `test_cron_calls_lifecycle`: a source check that `api/cron.php` calls `mkt_ws_lapse_sweep(` and `mkt_ws_purge_due(`, each inside its own `try`.
- [ ] **Step 2:** Run `sh tests/run.sh wslife`. Expected: FAIL (undefined function).
- [ ] **Step 3: Implement.** Rules the tests do not show:
  - Order inside `mkt_ws_delete`:
    1. In one `BEGIN IMMEDIATE`, set `status = 'deleted'` and `deleted_at`. The guard and the worker stop seeing the workspace from here.
    2. Return open holds (`mkt_job_unhold(..., 'workspace deleted')`).
    3. Delete the `mkt_meta_users` and `mkt_oauth_states` rows.
    4. Move the files, then write the audit row.
  - A failed move is logged (`error_log`, no secrets) and does not undo the deletion. `mkt_ws_purge_due` removes whatever is still at the source paths as well as the trash.
  - Moves use `rename`. Where `rename` fails (media is on another mount), copy the tree and then remove the source.
  - Make sure no workspace PDO for w stays cached: switch to workspace 0 before moving.
  - Mail through `mail_send`, plain text, from the normal site sender.
- [ ] **Step 4:** Run `sh tests/run.sh wslife`, then `sh tests/run.sh mkt_`. Expected: all pass, with no existing test changed.
- [ ] **Step 5: Commit** `feat: workspace deletion with a 30-day final copy, purge, and the 180/210-day lapse sweep`.

### Task 2: Member deletes their own workspace; "Admin viewed" notice

**Files:**
- Modify: `api/lib/mkt_member.php`
- Test: `tests/mkt_member_test.php` (new tests only)

**Interfaces:**
- Consumes: `mkt_ws_delete` (Task 1); the audit format `mkt-content-view` / `w<N>: <reason>` (Global Constraints).
- Produces:
  - `POST /api/mkt/my/workspace-delete`, body `{confirm}`, registered as `mkt_member_route('mkt_member_ws_delete', true, true, false)`. It needs CSRF, and a read-only member may still delete;
  - the overview reply gains `admin_viewed_at` (`int|null`): the `at` of the newest `mkt-content-view` audit row whose target starts with `w<N>:`.

- [ ] **Step 1: Write the failing tests:**
  - `test_member_ws_delete_needs_exact_name`:
    - a confirm with a different case, an empty string, or another member's workspace name → 422 `Type your workspace name exactly to delete it.`, and nothing changes;
    - `'  <name>  '` (trimmed) → ok, the workspace is `deleted`, and the next `GET /api/mkt/my/workspaces` lists none.
  - `test_member_ws_delete_read_only_allowed`: an expired member with no purchased credits can delete.
  - `test_member_ws_delete_csrf`: no `X-CSRF` → 403.
  - `test_member_ws_delete_rate`: the 6th try within 24 hours → 429.
  - `test_overview_admin_viewed_at`:
    - it is null with no audit row;
    - after `audit('admin:1', 'mkt-content-view', "w$w: support ticket 12")` it equals that row's `at`;
    - a row for another workspace (`w<w+10>: …`, and `w1` vs `w11`) does not count.
- [ ] **Step 2:** Run `sh tests/run.sh member_ws_delete`. Expected: FAIL.
- [ ] **Step 3: Implement.** Rate key `mkt-ws-delete:<uid>`, 5 a day. The audit actor is `user:<uid>`. Match the audit target with `LIKE 'w<N>:%'` built from the integer, never from the request.
- [ ] **Step 4:** Run `sh tests/run.sh member`. Expected: pass.
- [ ] **Step 5: Commit** `feat: member workspace delete with typed confirmation; admin-viewed notice on overview`.

### Task 3: Admin Marketing API

**Files:**
- Create: `api/lib/mkt_wsadmin.php`
- Modify: `api/lib/router.php` (routes), `api/boot.php` (require), `api/lib/mkt_admin.php` (extract the platform validation)
- Test: `tests/mkt_wsadmin_test.php`

**Interfaces:**
- Consumes: `mkt_ws_delete` (Task 1), `mkt_campaigns()`, `mkt_campaign(int)`, `mkt_conn(string)`, `mkt_balance(int)`, `mkt_user_plan(int)`, `mkt_redact`, `audit`, `current_admin()`.
- Produces:
  - `mkt_platform_validate(array $in): array`. It returns `['ok' => true, 'set' => [k => v]]` or `['ok' => false, 'msg' => …]`, for the keys `mkt_meta_review`, `mkt_google_review`, `mkt_yt_units_day`, `mkt_yt_owner_share` and `mkt_meta_insight_scopes`, with the exact rules now in `mkt_settings_save`. `mkt_settings_save` calls it, so its behaviour and messages are unchanged.
  - GET routes, each with `require_admin()`:
    - `/api/admin/mkt-workspaces` (query `state` = `''` for active and suspended, or `deleted`);
    - `/api/admin/mkt-ws-errors?w=`;
    - `/api/admin/mkt-platform`;
    - `/api/admin/mkt-content-campaign?w=&id=`.
  - POST routes in `admin_post_routes()` (guarded and audited by `adm()`):
    - `/api/admin/mkt-ws-status` `{w, status}`;
    - `/api/admin/mkt-ws-delete` `{w, confirm}`;
    - `/api/admin/mkt-content-open` `{w, reason}`;
    - `/api/admin/mkt-platform` `{…keys}`.
  - Workspace list row: `{w, name, status, user_id, email, plan, credits, storage_mb, websites, websites_verified, meta: {connected, last_error}, google: {connected, last_error}, campaigns, pending, published, last_error, ai_inr_month, deleted_at, stats}`. `stats` is false when the workspace DB could not be read; then the counts are null and `error` says `Could not read this workspace.`.

- [ ] **Step 1: Write the failing tests** in `tests/mkt_wsadmin_test.php`. Log in as admin the way `mkt_admin_test.php` does.
  - `test_ws_list_counts_not_content`:
    1. Two members with workspaces and one campaign each, whose captions contain `CAPTION-MARK`.
    2. The list has both rows with correct `campaigns`, `credits` and `plan`.
    3. `json_encode` of the reply does not contain `CAPTION-MARK`, any brand description, or any token.
    4. Workspace 0 is not listed.
  - `test_ws_list_corrupt_db_row`: a member DB file that is overwritten with junk bytes gives `stats: false` and the error text, and the other row is complete.
  - `test_ws_list_no_file_created`: listing a deleted workspace (`state=deleted`) whose file is gone creates no file in `TS_MKT_WS_DIR`.
  - `test_ws_status_suspend_reactivate`:
    - suspend → the member is read-only (a write POST → 403), and the worker list excludes it;
    - reactivate → writable again;
    - `status` other than `active` / `suspended` → error;
    - w = 0 → `Workspace not found.`.
  - `test_ws_delete_admin_confirm`: a wrong name or different case → `Type the workspace name exactly to delete it.`, and nothing changes. The exact name → deleted, and the files are in the trash.
  - `test_content_open_needs_reason`:
    - a reason of 9 characters → error;
    - a 10-character reason → returns that workspace's campaigns and writes an audit row `mkt-content-view`, `w<N>: <reason>`;
    - workspace 0 or a deleted workspace → 404.
  - `test_content_campaign_needs_recent_open`:
    - `mkt-content-campaign` with no `mkt-content-view` audit row by this admin for this workspace in the last 3600 s → 403 `Open the content with a reason first.`;
    - after content-open → 200 with the campaign;
    - the campaign id of another workspace → 404.
  - `test_ws_errors_redacted`: a failed job whose error contains a fake key `sk-ant-TESTSECRET123` is listed without the key. Rows older than 30 days are not listed.
  - `test_platform_get_save`:
    - the GET returns the five keys from ws0;
    - the POST saves valid values into ws0 settings;
    - invalid values return the same messages as `mkt_settings_save`;
    - a member workspace's own settings are not touched.
  - `test_admin_mkt_routes_need_admin`: with a member session and no admin cookie, every new route → 401 or 403.
  - `test_owner_settings_save_unchanged`: the existing `mkt_settings_save` tests still pass (run `sh tests/run.sh mkt_admin`).
- [ ] **Step 2:** Run `sh tests/run.sh wsadmin`. Expected: FAIL.
- [ ] **Step 3: Implement.** Rules the tests do not show:
  - Never call `mkt_ws_use($w)` for a workspace whose DB file does not exist. Check `is_file(mkt_ws_dir() . "/w$w.sqlite")` first.
  - Wrap every per-workspace read in `try { … } finally { mkt_ws_use(0); }`.
  - Storage is the byte size of the media and My Data folders in MB, one decimal.
  - `ai_inr_month` is the sum of the ledger `real_inr` with `ws = w` since the start of the IST month.
  - `last_error` is the newest failed job's error, redacted and cut to 160 characters.
  - The errors view lists failed jobs and failed `ai_calls` from the last 30 days, newest first, at most 100 rows.
- [ ] **Step 4:** Run `sh tests/run.sh wsadmin`, then the full `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit** `feat: admin Marketing API (workspaces list, suspend, delete, errors, privacy-logged content view, platform settings)`.

### Task 4: The A/B security suite (spec 6.11)

**Files:**
- Create: `tests/mkt_security_ab_test.php`
- Modify: production code only where a test fails, one fix per finding, named in the report
- Test: the same file

**Interfaces:**
- Consumes: `routes()`, `mkt_member_get_routes()`, `mkt_member_post_routes()`, `mkt_test_member`, `mkt_test_plan`, `mkt_capture`, `act_describe` / `act_do`, Task 2 and Task 3 routes.
- Produces: `mkt_ab_setup(): array`. It returns `['a' => member, 'b' => member, 'wa' => int, 'wb' => int, 'ids_b' => [key => int]]`. Five filler rows are inserted in B's tables first, so B's ids (campaign, version, piece, publication, job, website, My Data file and note) are all larger than any id in A. B's text fields contain `B-SECRET-MARK`.

- [ ] **Step 1: Write the tests.** Each one runs as A unless it says otherwise.
  - `test_ab_get_routes_with_b_ids`:
    1. For every key of `mkt_member_get_routes()`, call it with `$_GET` set to every id key the route reads (`id`, `campaign_id`, `version_id`, `piece_id`, `file_id`, `site_id`, plus any other key found in the handler), all set to B's ids.
    2. The status is 404, or 200 with no row of B.
    3. `json_encode` of the reply never contains `B-SECRET-MARK`.
    4. With `ws` = B's workspace id, every route gives 404.
  - `test_ab_post_routes_with_b_ids`:
    1. For every key of `mkt_member_post_routes()` (with fake providers and no network), send B's ids.
    2. A SHA-256 over B's DB table contents is the same before and after.
    3. B's media, My Data folders and credit balance are unchanged.
    4. No reply contains the marker.
    
    Routes that start a payment or OAuth run in their test mode, and the exclusions are listed in the test by exact route key.
  - `test_ab_csrf_every_post`: every member POST without `X-CSRF` → 403. The message equals the existing CSRF message (assert it once from `require_csrf`).
  - `test_ab_admin_routes_refuse_members`: every `GET /api/admin/*` and `POST /api/admin/*` route as member A (no admin cookie) → 401 or 403.
  - `test_ab_act_link_cross_ws`: B's act token sent through the router as `POST /api/mkt/act` and `GET /api/mkt/act`, with `w` = A's id → the not-valid state, and B's version is unchanged. With `w` = B's id, GET describes it.
  - `test_ab_mydata_download_cross`: B's My Data file id through `mydata-file` as A → 404, with no file bytes in the output buffer.
  - `test_ab_media_not_listable`: `deploy/nginx.conf` `location ^~ /mkt-media/` has `autoindex off` and the `music/` and hidden-file 404 rule. Every `media_key` created by `mkt_ab_setup` matches `/^[a-f0-9]{32,}$/`.
  - `test_ab_oauth_state_cross`: B's member OAuth state redeemed with A's session → refused, and nothing is stored in either workspace.
  - `test_ab_mail_spoof_dropped`: an inbound mail `From` B with a failing DKIM/DMARC result creates no command in B or A. Reuse the M4 routing helper.
  - `test_ab_suspended_read_only`: with A suspended through the Task 3 route, every member POST with `write = true` → 403, and the GET overview → 200.
  - `test_ab_project_state_none_403`: a member with no marketing trial or plan → 403 `Please start the AI Marketing Agent trial first.` on the overview.
  - `test_ab_rate_limits`: uploads 31st in an hour → 429; a second KB refresh within an hour → 429; the 21st campaign in a day → the existing daily-limit message.
  - `test_ab_website_handlers` (M2 carry-over):
    - `website-add` with a newline-separated `urls` list over 20 links keeps 20;
    - a site id from B → 404;
    - a site with `verified_at` NULL shows as not verified in the overview.
- [ ] **Step 2:** Run `sh tests/run.sh ab_`. Each failure is a real isolation or hardening bug. Fix it in the production code with the smallest change, and list every fix in the report: the route, what leaked or changed, and the fix.
- [ ] **Step 3:** Run the full `sh tests/run.sh`. Expected: all pass. The owner regression is the existing suite, unchanged.
- [ ] **Step 4: Commit** the tests and fixes. Make one commit per fix if there are fixes, then `test: A/B member isolation and hardening suite (spec 6.11)`.

### Task 5: Launch gaps in the member dashboard and website verify

**Files:**
- Modify: `site/js/mkt.js`, `site/js/desk.js` (or wherever the desk card links are built), `api/lib/mkt_sites.php`
- Test: `tests/mkt_member_ui.test.js`, `tests/mkt_sites_test.php` (new tests only)

**Interfaces:**
- Consumes: the overview reply (`need: 'onboarding'` with 409), `GET /api/me`.
- Produces: no new API.

- [ ] **Step 1: Write the failing tests:**
  - **Node (vm smoke, the pattern already in `mkt_member_ui.test.js`):**
    - when `/api/me` throws (network error), the page shows `Could not reach thesunny.in. Check your connection and reload.`, not the login note;
    - when overview returns 409 `{need: 'onboarding'}`, the onboarding form is shown;
    - when an API call returns 401 after the app is shown, the app is hidden and only the login note shows;
    - the category list in `mkt.js` equals `MKT_CATEGORIES`, parsed from `api/lib/mkt_member.php`.
  - **Node:** for an `expired` marketing access, the desk card links to `/marketing-agent/dashboard/`, not to the plans page (spec 6.2: read-only view and download).
  - **PHP** `test_verify_dns_before_redirect_message`: a site whose home page redirects off-host, but whose DNS TXT matches, is verified. With no TXT, the reply is still the existing redirect message.
- [ ] **Step 2:** Run them. Expected: FAIL.
- [ ] **Step 3: Implement** the smallest changes that pass.
- [ ] **Step 4:** Run `node --test tests/*.test.js` and `sh tests/run.sh sites`. Expected: pass.
- [ ] **Step 5: Commit** `fix: member dashboard launch gaps (network error, onboarding 409, session loss, expired desk link); verify tries DNS first`.

### Task 6: Admin Marketing tab and member UI

**Files:**
- Modify: `build.js`, `site/js/admin.js`, `site/js/mkt.js`, `site/css/*` (only if a new class is needed)
- Test: `tests/site.test.js`, `tests/mkt_member_ui.test.js`, a new `tests/admin_mkt_ui.test.js`

**Interfaces:**
- Consumes: the Task 2 and Task 3 routes.
- Produces: UI only.

- [ ] **Step 1: Write the failing tests:**
  - `site.test.js`:
    - `admin.html` has `data-tab="marketing"` (between Reports and Logins) and loads `admin.js?v=<V>.2`;
    - both marketing pages load `mkt.js?v=<V>.11`.
  - `admin_mkt_ui.test.js` (vm smoke with a stubbed `fetch`):
    - the Marketing tab renders a row per workspace with the counts;
    - Suspend posts `mkt-ws-status`;
    - Delete asks `confirm()`, then a `prompt()` for the name, and posts nothing when the name differs;
    - "Open content" posts nothing when the reason is under 10 characters;
    - the Platform block saves the five keys through `mkt-platform`.
  - `mkt_member_ui.test.js`:
    - the owner Settings no longer render the Platform block, and show the line `Platform settings for all customers are in Admin → Marketing.`;
    - the member overview shows `Admin viewed your workspace on 30 Dec 2026` when `admin_viewed_at` is set, and nothing when it is null;
    - the member "Delete this workspace" control posts `workspace-delete` only when the typed name matches.
- [ ] **Step 2:** Run `node --test tests/*.test.js`. Expected: the new tests FAIL.
- [ ] **Step 3: Implement.**
  - Admin tab: filters (Active and suspended / Deleted), the table, and row actions. The actions are Suspend/Reactivate, Credits (opens the existing user detail, whose credit form already requires a note), Errors, Open content and Delete. Below the table goes the Platform block.
  - Content view: read-only campaign list and detail. It has no edit, approve or download buttons.
  - Member: the notice line on the Overview, and a "Delete this workspace" block at the bottom of the Overview tab. Its text says the final copy is kept 30 days and that purchased credits stay on the account.
  - All of it in the desk look.
- [ ] **Step 4:** Run `node --test tests/*.test.js` and the full `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit** `feat: admin Marketing tab, platform settings moved to admin, member delete and admin-viewed notice`.

### Task 7: Deploy guide M6 and the live two-member E2E script

**Files:**
- Modify: `deploy/mkt/README.md` (new "M6 and launch" section)
- Create: `tests/e2e-mkt.js`, `tests/e2e_mkt.test.js`

**Interfaces:**
- Produces:
  - `node tests/e2e-mkt.js` reads `E2E_BASE` (default `https://thesunny.in`), `E2E_A_EMAIL`, `E2E_A_PASS`, `E2E_B_EMAIL` and `E2E_B_PASS`. It exits 2 with a usage line when any is missing.
  - The script logs both members in and reads each one's workspace, campaigns and My Data list. As A, it tries B's `ws` id and B's first campaign, My Data file and site ids, and expects 404. It then tries one write POST (`brand`) with B's `ws` and expects 404, and checks that B's brand is unchanged. It prints one PASS/FAIL line per check and exits non-zero on any FAIL.
  - It writes nothing else and creates no campaign.
- [ ] **Step 1: Write `tests/e2e_mkt.test.js`:**
  - running the script with no env exits 2 and prints `usage`;
  - the pure helper `crossChecks(a, b)` (exported when `require`d) builds the expected list of checks from two fixture overviews;
  - the file contains no `@` address and no password literal.
- [ ] **Step 2:** Run it. Expected: FAIL.
- [ ] **Step 3: Implement the script, and write the README section.** The section is the exact order the owner runs:
  1. Backups: the rollback tarball, `app.sqlite`, `marketing.sqlite` and `data/mkt/`.
  2. The Phase 2 checks: no `sent` versions mid-flight, no `posting` rows.
  3. Sync `api/`, rebuild the worker, and copy `nginx.conf` (from M5), then `nginx -t` and a web restart.
  4. `mkdir -p data/mkt-trash` with owner `www-data` and mode 0750, and a check that nginx cannot serve it.
  5. Run the cron once by hand.
  6. Add the two test member emails to `mkt_beta_emails`; the project stays unpublished.
  7. Run `tests/e2e-mkt.js` against live, then check the owner flow once.
  8. The rollback steps.
- [ ] **Step 4:** Run `node --test tests/*.test.js`. Expected: pass.
- [ ] **Step 5: Commit** `docs: M6 deploy guide; live two-member E2E isolation script`.

### Task 8: Live deploy (OWNER-GATED, not dispatched)

The controller stops here and asks the owner. Nothing in this task runs without an explicit OK in the chat. With the OK, it follows the Task 7 README section on Oracle. It reports each step's output, runs the E2E script with two test accounts the owner creates, and runs the owner regression check. Publishing the project to all customers (`projects.published = 1`) is a separate decision the owner makes after the E2E passes.

---

## Plan-level rulings (to confirm with the owner)
- **Account closure:** thesunny.in has no account-closure feature today. Workspaces are therefore deleted by three triggers: the member's own Delete, the admin's Delete, and the 210-day lapse. A future account-closure feature calls `mkt_ws_delete`.
- **Platform knobs move:** the review flags, the YouTube units, the owner share and the insight scopes move to Admin → Marketing in the UI. The owner marketing Settings API keeps accepting them, so no existing test changes.
- **The content view** is campaigns only (list and detail, read-only). My Data, brand text and website pages stay hidden even then.
- **A suspended workspace** keeps its files and is skipped by the worker and the lapse sweep. Only Delete removes data.
- **Purge** removes the trash copy after exactly 30 days. Ledger rows stay forever (money records).
