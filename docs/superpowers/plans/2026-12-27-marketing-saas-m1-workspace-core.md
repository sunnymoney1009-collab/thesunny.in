# Marketing Agent SaaS M1 — Workspace Core Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A thesunny.in member can open "AI Marketing Agent", fill in onboarding and see their own (empty) workspace
dashboard. Every marketing function runs against a chosen workspace. The owner's workspace 0 keeps working exactly
as before.

**Architecture:**
- A per-request "current workspace" (`mkt_ws_use(int)`) decides which SQLite file `mkt_db()` opens, the media and
  My Data roots, and the secrets key. Workspace 0 is the existing owner data, at the same paths.
- Members get their own route group `/api/mkt/my/*`. One guard function checks session, CSRF, project access and
  workspace ownership.
- `mkt.js` gains a member mode on a new page `/marketing-agent/dashboard/`.

**Tech Stack:** PHP 8.3 + SQLite (pdo_sqlite), plain JS, `build.js` static pages, PHP tests via `sh tests/run.sh`,
node tests via `node --test tests/*.test.js`.

**Spec:** `docs/superpowers/specs/2026-12-27-marketing-agent-multiuser-design.md` (this plan implements milestone
M1, sections 6.1, 6.2, 6.11 for M1 routes and 6.12. The brand fields of onboarding (logo, colours, tone, CTA and so on) come in M2 with the brand settings.)

## Global Constraints

- **Workspace 0 stays put.** It is the owner workspace and uses the existing paths unchanged: DB
  `getenv('TS_MKT_DB') ?: '/var/www/data/marketing.sqlite'`; media `getenv('TS_MKT_MEDIA') ?: '/var/www/mkt-media'`
  with URLs `MKT_MEDIA_URL . key . '/…'` (no prefix); My Data `getenv('TS_MKT_MYDATA') ?: '/var/www/data/mydata'`;
  key = sha256 of the key file.
- **Paths for workspace w > 0:**
  - DB: `<getenv('TS_MKT_WS_DIR') ?: '/var/www/data/mkt'>/w<w>.sqlite`
  - Media: `<media root>/w<w>`, with URL prefix `MKT_MEDIA_URL . 'w<w>/'`
  - My Data: `<mydata root>/w<w>`
  - Secrets key: `hash_hmac('sha256', 'mkt-ws-' . w, <workspace-0 key>, true)`
- **No fallback.** `mkt_db()` with no workspace chosen throws
  `RuntimeException('no marketing workspace selected')`. Nothing ever falls back to workspace 0 silently.
- **The workspace id never comes from the browser** except as `?ws=<id>`, and it must be one of the member's own
  non-deleted workspaces. Any other id gives 404 `{"ok":false,"msg":"Workspace not found."}`.
- **Additive schema only.** Use `CREATE TABLE IF NOT EXISTS` and guarded `ADD COLUMN`. Never drop or rewrite
  existing tables or rows.
- **Project slug** `marketing-agent`, kind `saas`, host `thesunny.in`, `published = 0` (the admin publishes it at
  launch), `trial_eligible = 1`.
- **Max workspaces per member in M1:** 1 (`mkt_ws_max_brands()` returns 1; M3 replaces it with the plan value).
- **Front-end:** render with DOM building/textContent only, no `innerHTML` with data. Use the existing desk classes
  (`glass panel`, `btn`, `admin-tabs`); the skeuomorphic look comes from the shared CSS.
- **Cache-buster:** `mkt.js?v=21.4` on both marketing pages.
- **Repo is public:** no secrets, no real customer data, no "Endolite".
- **Every existing PHP and node test stays green, unchanged** except where a task says to edit it.

## Review Focus

1. Owner flow unchanged: workspace 0 opens the same DB file and gives the same media URLs as before M1 (Task 1
   test `test_mkt_ws_zero_paths_unchanged`).
2. The long-running worker switching workspaces keeps no stale PDO from the previous workspace (Task 1 test
   `test_mkt_ws_switch_resets_pdo`).
3. A member's own *deleted* workspace id in `?ws=` must be 404, not opened (Task 2 test
   `test_member_guard_deleted_ws_404`).
4. An entry point that forgets `mkt_ws_use` must crash, not read the owner DB. The owner routes, the act routes and
   the worker must all still select workspace 0 (Task 1 test `test_mkt_db_throws_without_workspace` and Task 2 test
   `test_owner_routes_select_ws0`).
5. Odd website URLs at onboarding: no scheme, IP literal, `localhost`, a path, upper case or a trailing dot must be
   normalised or rejected predictably (Task 3 test `test_onboard_website_normalise`).

---

### Task 1: Workspace selection in the marketing storage layer

**Files:**
- Create: `api/lib/mkt_ws.php`
- Modify: `api/lib/mkt_db.php` (`mkt_db()`, `mkt_key()`)
- Modify: `api/lib/mkt_admin.php` (`mkt_admin_media_root()`, `mkt_media_url()`)
- Modify: `api/lib/mkt_mydata.php` (`mydata_root()`)
- Modify: `worker/lib/render.php` (`mkt_media_root()`)
- Modify: `worker/run.php` (call `mkt_ws_use(0)` before the boot `mkt_db()`)
- Modify: `tests/helpers.php` (`reset_test_state()`)
- Test: `tests/mkt_ws_test.php`

**Interfaces:**
- Produces, in `api/lib/mkt_ws.php`:
  - `mkt_ws_use(int $w): void`. Throws `InvalidArgumentException` for `$w < 0`. When `$w` differs from the
    current workspace it drops the cached PDO (`$GLOBALS['TS_MKT_PDO']`) and sets `$GLOBALS['TS_MKT_WS']`.
  - `mkt_ws_current(): int`. Throws `RuntimeException('no marketing workspace selected')` when none is set.
  - `mkt_ws_dir(): string`
  - `mkt_ws_db_path(): string`. For w > 0 it creates the directory with mode 0750.
  - `mkt_ws_media_root(): string`
  - `mkt_ws_media_url_base(): string`
  - `mkt_ws_mydata_root(): string`
- Changed: `mkt_db()` opens `mkt_ws_db_path()`. `mkt_key()` derives the key per the Global Constraints.
  `mkt_admin_media_root()`, worker `mkt_media_root()` and `mydata_root()` return the `mkt_ws_*` roots.
  `mkt_media_url()` uses `mkt_ws_media_url_base()`.

- [ ] **Step 1: Write the failing tests** in `tests/mkt_ws_test.php`:

```php
function test_mkt_db_throws_without_workspace() {
  unset($GLOBALS['TS_MKT_WS'], $GLOBALS['TS_MKT_PDO']);
  try { mkt_db(); throw new Exception('no throw'); } catch (RuntimeException $e) { assert_eq('no marketing workspace selected', $e->getMessage()); }
}
function test_mkt_ws_zero_paths_unchanged() {
  mkt_ws_use(0);
  assert_eq(':memory:', mkt_ws_db_path());                      // TS_MKT_DB from helpers
  putenv('TS_MKT_MEDIA=/m'); putenv('TS_MKT_MYDATA=/d');
  assert_eq('/m', mkt_ws_media_root()); assert_eq('/d', mkt_ws_mydata_root());
  assert_eq(MKT_MEDIA_URL . 'abcdefgh12/x.png', mkt_media_url('abcdefgh12', 'x.png'));
  putenv('TS_MKT_MEDIA'); putenv('TS_MKT_MYDATA');
}
function test_mkt_ws_paths_switch_together() {
  mkt_ws_use(3);
  assert_eq(mkt_ws_dir() . '/w3.sqlite', mkt_ws_db_path());
  assert_true(is_dir(mkt_ws_dir()), 'ws dir created');
  putenv('TS_MKT_MEDIA=/m'); putenv('TS_MKT_MYDATA=/d');
  assert_eq('/m/w3', mkt_ws_media_root()); assert_eq('/d/w3', mkt_ws_mydata_root());
  assert_eq(MKT_MEDIA_URL . 'w3/abcdefgh12/x.png', mkt_media_url('abcdefgh12', 'x.png'));
  putenv('TS_MKT_MEDIA'); putenv('TS_MKT_MYDATA');
}
function test_mkt_ws_switch_resets_pdo() {
  mkt_ws_use(1); mkt_setting_set('brand_name', 'A');
  mkt_ws_use(2); assert_eq(null, mkt_setting('brand_name'));
  mkt_ws_use(1); assert_eq('A', mkt_setting('brand_name'));
}
function test_mkt_ws_key_differs_per_workspace() {
  mkt_ws_use(1); mkt_secret_set('meta_token', 'tok-A');
  $row = mkt_db()->query("SELECT value FROM settings WHERE key = 'secret:meta_token'")->fetchColumn();
  mkt_ws_use(2); mkt_setting_set('secret:meta_token', $row);
  try { mkt_secret_get('meta_token'); throw new Exception('decrypted with wrong key'); } catch (RuntimeException $e) {}
  mkt_ws_use(0); assert_eq('', mkt_secret_get('meta_token'));
}
function test_mkt_ws_use_rejects_negative() {
  try { mkt_ws_use(-1); throw new Exception('accepted -1'); } catch (InvalidArgumentException $e) {}
}
```

- [ ] **Step 2: Run them and check they fail**

  Run: `sh tests/run.sh mkt_ws`
  Expected: FAIL (`mkt_ws_use` undefined).

- [ ] **Step 3: Implement `api/lib/mkt_ws.php` and the changes listed under Interfaces**

  - Update `reset_test_state()` in `tests/helpers.php`:
    - unset `TS_MKT_WS` too;
    - set `TS_MKT_WS_DIR` to a fresh temp dir per test, under the `fresh_uploads()` root (e.g. `<root>/mkt`), so
      it is removed with that root;
    - then call `mkt_ws_use(0)`, so existing tests run on workspace 0 as before.
  - `mkt_db()` keeps its cache in `$GLOBALS['TS_MKT_PDO']`. It runs `mkt_migrate()` on every new workspace file.

- [ ] **Step 4: Run the new tests, then the full suites**

  Run: `sh tests/run.sh mkt_ws`, then `sh tests/run.sh`, then `node --test tests/*.test.js`
  Expected: all PASS; the PHP count is the old count + 6.

- [ ] **Step 5: Commit**

```bash
git add api/lib/mkt_ws.php api/lib/mkt_db.php api/lib/mkt_admin.php api/lib/mkt_mydata.php worker/lib/render.php worker/run.php tests/helpers.php tests/mkt_ws_test.php
git commit -m "mkt: per-request workspace selects DB, media, My Data and key (workspace 0 unchanged)"
```

### Task 2: Workspace registry, catalogue entry and member guard

**Files:**
- Modify: `api/lib/db.php`. In `migrate()`, create the table:

  ```sql
  CREATE TABLE IF NOT EXISTS mkt_workspaces (
    id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','deleted')),
    created_at INTEGER NOT NULL,
    deleted_at INTEGER
  )
  ```

  with index `(user_id)`. Also in `migrate()`, insert the `marketing-agent` project row if it is missing (values in
  Global Constraints; title `AI Marketing Agent`, blurb `Posts, reels and videos from your website, approved by
  you by email.`, sort 20).
- Create: `api/lib/mkt_member.php`
- Modify: `api/lib/router.php`. Owner `mkt_*` routes, the two `/api/mkt/act` routes and the
  `mkt_open_get_routes()` handlers call `mkt_ws_use(0)` first. Member routes are registered through
  `mkt_member_route()`.
- Test: `tests/mkt_member_test.php`

**Interfaces:**
- Consumes: `mkt_ws_use()` (Task 1); `member_or_401()`, `require_csrf()`, `project_access()`, `json_out()`,
  `audit()` (existing).
- Produces, in `api/lib/mkt_member.php`:
  - `mkt_ws_list(int $uid): array`. Returns the member's non-deleted workspaces as `[{id:int, name, status,
    created_at:int}]`, ordered by id.
  - `mkt_ws_max_brands(int $uid): int`. Returns 1.
  - `mkt_ws_create(int $uid, string $name): int`. Throws `DomainException('limit')` when the count is already at
    the max.
  - `mkt_member_guard(bool $post, bool $need_ws = true): array`. Returns `['user' => array, 'ws' => ?int,
    'read_only' => bool, 'access' => array]`, and checks in this order:
    1. `member_or_401()`.
    2. If `$post`: `require_csrf()`.
    3. `project_access($u, 'marketing-agent')`. A state outside trial/active/expired gives 403
       `{"ok":false,"msg":"Please start the AI Marketing Agent trial first."}`.
    4. Workspace: from `?ws=` (must be own and non-deleted, else 404), otherwise the first own workspace. With none
       and `$need_ws`: 409 `{"ok":false,"need":"onboarding"}`.
    5. `read_only` = status suspended OR access state expired.
    6. `mkt_ws_use(ws)` when ws is not null.
  - `mkt_member_route(callable $fn, bool $post, bool $need_ws = true, bool $write = true): callable`. Wraps the
    guard. A POST with `$write` on a read-only workspace gives 403
    `{"ok":false,"msg":"Your workspace is read-only. Renew your plan to continue."}`.
  - `mkt_member_get_routes(): array` and `mkt_member_post_routes(): array`, with path ⇒ handler. Both are filled
    in Task 3; in this task they are empty arrays.

- [ ] **Step 1: Write the failing tests** in `tests/mkt_member_test.php`. Use helper
  `mkt_test_member(string $email): array`, which creates a verified member in trial with a session cookie and
  CSRF set (reuse the style of `member_test.php`).

```php
function test_project_row_seeded_hidden() {
  $p = db()->query("SELECT kind, host, published, trial_eligible FROM projects WHERE slug = 'marketing-agent'")->fetch();
  assert_eq(['kind' => 'saas', 'host' => 'thesunny.in', 'published' => 0, 'trial_eligible' => 1], array_map(fn($v) => is_numeric($v) ? (int)$v : $v, $p));
}
function test_ws_create_limit_one() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co');
  try { mkt_ws_create($a['id'], 'A2'); throw new Exception('no limit'); } catch (DomainException $e) { assert_eq('limit', $e->getMessage()); }
}
function test_member_guard_other_users_ws_404() {
  $a = mkt_test_member('a@x.in'); $wa = mkt_ws_create($a['id'], 'A Co');
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B Co');
  $_GET['ws'] = (string)$wa;
  [$code, $body] = mkt_capture(fn() => mkt_member_guard(false));   // helper: runs, catches json_out, returns [status, array]
  assert_eq(404, $code); assert_eq('Workspace not found.', $body['msg']);
}
function test_member_guard_deleted_ws_404() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A Co');
  db()->prepare("UPDATE mkt_workspaces SET status = 'deleted', deleted_at = ? WHERE id = ?")->execute([now(), $w]);
  $_GET['ws'] = (string)$w;
  assert_eq(404, mkt_capture(fn() => mkt_member_guard(false))[0]);
}
function test_member_guard_no_ws_needs_onboarding() {
  mkt_test_member('a@x.in');
  [$code, $body] = mkt_capture(fn() => mkt_member_guard(false));
  assert_eq(409, $code); assert_eq('onboarding', $body['need']);
}
function test_member_guard_selects_own_ws_and_isolates() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A Co');
  $g = mkt_member_guard(false); assert_eq($w, $g['ws']); assert_eq($w, mkt_ws_current());
  mkt_setting_set('brand_name', 'A Co'); mkt_ws_use(0); assert_eq(null, mkt_setting('brand_name'));
}
function test_member_guard_post_needs_csrf() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co'); unset($GLOBALS['TS_HEADERS_IN']['X-CSRF']);
  assert_eq(403, mkt_capture(fn() => mkt_member_guard(true))[0]);
}
function test_member_guard_expired_is_read_only() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co');
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  $GLOBALS['TS_HEADERS_IN']['X-CSRF'] = $a['csrf'];
  $route = mkt_member_route(fn() => ['ok' => true], true);
  [$code, $body] = mkt_capture($route);
  assert_eq(403, $code); assert_eq('Your workspace is read-only. Renew your plan to continue.', $body['msg']);
}
function test_owner_routes_select_ws0() {
  unset($GLOBALS['TS_MKT_WS']);
  $r = routes()['GET /api/mkt/act'];
  $_GET['t'] = 'nope'; $r();                    // must not throw "no marketing workspace selected"
  assert_eq(0, mkt_ws_current());
}
```

- [ ] **Step 2: Run them and check they fail**

  Run: `sh tests/run.sh mkt_member`
  Expected: FAIL (`mkt_test_member` / `mkt_ws_create` undefined).

- [ ] **Step 3: Implement the migration, `api/lib/mkt_member.php` and the router wrapping**

  Test helpers `mkt_test_member()` and `mkt_capture()` go in `tests/helpers.php`. `mkt_capture` relies on
  whatever mechanism `json_out` already uses under `$GLOBALS['TS_TEST']` to stop a request; read `json_out` first.

- [ ] **Step 4: Run the new tests and the full suites**

  Run: `sh tests/run.sh`, then `node --test tests/*.test.js`
  Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add api/lib/db.php api/lib/mkt_member.php api/lib/router.php tests/helpers.php tests/mkt_member_test.php
git commit -m "mkt: workspace registry, marketing-agent project row, member guard; owner routes pin workspace 0"
```

### Task 3: Member routes — workspaces, onboarding, overview

**Files:**
- Modify: `api/lib/mkt_member.php`
- Test: `tests/mkt_member_test.php` (add tests)

**Interfaces:**
- Consumes: Task 2 guard and registry; `mkt_overview()` (existing); `rate_count()`, `rate_hit()` (existing).
- Produces the routes. All are registered through `mkt_member_route()`; POSTs use `$post = true`.
  - `GET /api/mkt/my/workspaces` (`$need_ws = false`) returns
    `{ok, workspaces:[{id,name,status}], max:int, access:{state, ends, days_left}}`.
  - `POST /api/mkt/my/onboard` (`$need_ws = false`) takes body `{business_name, category, country, website_url}`.
    - It creates the workspace (name = business_name) and calls `mkt_ws_use(new)`.
    - It stores settings `brand_name`, `business_category`, `country` and `website_url` (normalised), logs event
      `onboard`, and writes audit `('user:<id>', 'mkt-ws-create', 'w<id>')`.
    - It returns `{ok:true, ws:<id>}`.
    - Rate limit: 5 per day per user, key `mkt-onboard:<uid>`.
  - `GET /api/mkt/my/overview` returns
    `{ok, ws:{id,name}, business:{name, category, country, website, website_verified:false}, connections:{meta:bool, google:bool}, campaigns:int, posts:int, videos:int, pending:int, posted_month:int, credits:null, access:{state, ends, days_left}, read_only:bool}`.
    - `posts` = `mkt_overview().pieces - videos`.
    - `connections` are true when the workspace has a stored Meta or Google token, i.e. the same keys the owner
      connections card checks; reuse its helper.
- Produces the constant `MKT_CATEGORIES`, the exact list:
  `['Retail', 'Manufacturing', 'Healthcare', 'Education', 'Software & IT', 'Food & Restaurant', 'Real Estate', 'Services', 'NGO', 'Other']`.
- Produces `mkt_norm_website(string $raw): ?string`, which returns the origin `scheme://host/` or null. Rules:
  - trim the input and lower-case the host;
  - add `https://` when there is no scheme;
  - only http and https are allowed;
  - drop the path, query and fragment, and any trailing dot on the host;
  - reject IP literals, `localhost` and hosts with no dot;
  - at most 200 characters.
- Onboarding validation messages, exact:
  - `Business name must be 2 to 80 characters.`
  - `Please choose a business category.`
  - `Please enter your country.` (2 to 56 characters: letters, spaces, `.`, `-`)
  - `Please enter a valid website address, like https://example.com.`
  - `You already have a workspace.` (DomainException `limit`)

- [ ] **Step 1: Write the failing tests**

```php
function test_onboard_website_normalise() {
  assert_eq('https://abc.com/', mkt_norm_website('ABC.com/about?x=1#y'));
  assert_eq('http://abc.co.in/', mkt_norm_website(' http://abc.co.in. '));
  foreach (['ftp://abc.com', 'https://127.0.0.1', 'http://[::1]/', 'https://localhost', 'intranet', '', str_repeat('a', 200) . '.com'] as $bad)
    assert_eq(null, mkt_norm_website($bad), $bad);
}
function test_onboard_creates_ws_with_settings() {
  $a = mkt_test_member('a@x.in');
  $r = mkt_call('POST /api/mkt/my/onboard', ['business_name' => 'ABC Technologies', 'category' => 'Software & IT', 'country' => 'India', 'website_url' => 'abc.com']);
  assert_true($r['ok']); mkt_ws_use($r['ws']);
  assert_eq('ABC Technologies', mkt_setting('brand_name')); assert_eq('https://abc.com/', mkt_setting('website_url'));
  mkt_ws_use(0); assert_eq(null, mkt_setting('brand_name'));
}
function test_onboard_validation_and_limit() {
  mkt_test_member('a@x.in');
  assert_eq('Please choose a business category.', mkt_call('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Spam', 'country' => 'India', 'website_url' => 'abc.com'])['msg']);
  assert_true(mkt_call('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'])['ok']);
  assert_eq('You already have a workspace.', mkt_call('POST /api/mkt/my/onboard', ['business_name' => 'AB2', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abd.com'])['msg']);
}
function test_overview_only_own_counts() {
  $a = mkt_test_member('a@x.in'); $wa = mkt_ws_create($a['id'], 'A'); mkt_ws_use($wa);
  mkt_db()->exec("INSERT INTO campaigns (name, created_at) VALUES ('a1', 1)");
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B');   // mkt_test_member switches the session to b
  $o = mkt_call('GET /api/mkt/my/overview');
  assert_eq('B', $o['ws']['name']); assert_eq(0, $o['campaigns']);
}
function test_workspaces_lists_only_own() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A');
  $b = mkt_test_member('b@x.in');
  assert_eq([], mkt_call('GET /api/mkt/my/workspaces')['workspaces']);
}
```

  `mkt_call(string $route, array $body = []): array` is a helper in `tests/helpers.php`. It runs `routes()[$route]`
  with the body set the way the existing route tests do, sets the current member's CSRF header, and returns the
  decoded result, including `json_out` results.

- [ ] **Step 2: Run them and check they fail**

  Run: `sh tests/run.sh mkt_member`
  Expected: the new tests FAIL.

- [ ] **Step 3: Implement the routes, `MKT_CATEGORIES`, `mkt_norm_website()` and `mkt_call()`**

- [ ] **Step 4: Run the full suites**

  Run: `sh tests/run.sh`, then `node --test tests/*.test.js`
  Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add api/lib/mkt_member.php tests/helpers.php tests/mkt_member_test.php
git commit -m "mkt: member routes for workspaces, onboarding and overview"
```

### Task 4: Member dashboard page, desk "Open" link, deploy notes

**Files:**
- Modify: `build.js`. Add `pages['marketing-agent/dashboard/index']`, same shell as `marketing-agent/index`:
  - title `AI Marketing Agent — thesunny.in`, noindex, no analytics attributes, `no-referrer` meta;
  - `#mkt-app` with `data-mode="member"`, `#mkt-login` text `Please <a href="/login.html">log in</a> first, then
    open this page again.`;
  - `mkt.js?v=21.4`.

  Bump the owner page to `mkt.js?v=21.4` too.
- Modify: `site/js/mkt.js`:
  - `const member = app.dataset.mode === 'member'`, base `member ? '/api/mkt/my/' : '/api/mkt/'`.
  - Member init: `GET /api/me` (401 → show `#mkt-login`), csrf from it, then `GET workspaces`.
  - No workspace: render the onboarding form. Fields: business name, category `<select>` from a JS copy of
    `MKT_CATEGORIES`, country (default `India`), website. Submit to `onboard`, then reload.
  - Otherwise render a member tab set with only `overview`. Tiles: Business, Website (with "Not verified yet"),
    Connected accounts, Campaigns, Posts, Videos, Pending approval, Posted this month, Credits ("Coming soon"),
    Plan (state + days left). Show a read-only notice when `read_only`.
  - Owner mode is unchanged.
- Modify: `site/js/desk.js` (`cardAction`, `recentKey`): when `p.open_url` is set, use it as the href of the
  "Open →" link and of the recent key, in place of `https://<host>/`.
- Modify: `api/lib/member.php` (`me()`): every project gets
  `'open_url' => $p['slug'] === 'marketing-agent' ? '/marketing-agent/dashboard/' : null`.
- Modify: `deploy/nginx.conf` and `deploy/thesunny.conf`: the music/dot block becomes
  `location ~ ^/mkt-media/(w[0-9]+/)?(music/|.*/\.) { return 404; }`, so per-workspace music folders are private
  too.
- Modify: `deploy/mkt/README.md`, adding an "M1 (multi-user core)" section:
  - no new containers;
  - `/var/www/data/mkt/` is created on demand by thesunny-php (uid 82);
  - sync `api/`, `www/`, `mkt-src/worker/`, nginx.conf (cp) + web restart, Mailcow conf reload;
  - the project stays hidden (`published = 0`) until the admin publishes it;
  - before deploying, back up `app.sqlite` and `marketing.sqlite`.
- Test: `tests/site.test.js`, `tests/deploy.test.js`, `tests/member_test.php` (add tests)

**Interfaces:**
- Consumes: Task 3 routes and response shapes; `me()` (existing).

- [ ] **Step 1: Write the failing tests**

```js
// tests/site.test.js
test('member marketing dashboard page', () => {
  const h = read('marketing-agent/dashboard/index.html');
  assert.match(h, /<meta name="robots" content="noindex, nofollow">/);
  assert.match(h, /data-mode="member"/);
  assert.match(h, /\/js\/mkt\.js\?v=21\.4"/);
  assert.match(read('marketing-agent/index.html'), /\/js\/mkt\.js\?v=21\.4"/);
  const js = read('js/mkt.js');
  for (const s of ["'/api/mkt/my/'", "'onboard'", "'workspaces'", 'Not verified yet', 'Software & IT']) assert.ok(js.includes(s), s);
  assert.doesNotMatch(js, /innerHTML/);
  assert.ok(read('js/desk.js').includes('open_url'));
});
// tests/deploy.test.js
test('nginx + Mailcow: per-workspace music and dot paths under /mkt-media are 404', () => {
  for (const f of ['nginx.conf', 'thesunny.conf']) assert.ok(read(f).includes('^/mkt-media/(w[0-9]+/)?(music/|.*/\\.)'), f);
});
```

```php
// tests/member_test.php
function test_me_has_open_url_for_marketing_agent() {
  db()->exec("UPDATE projects SET published = 1 WHERE slug = 'marketing-agent'");
  $u = mkt_test_member('a@x.in'); $m = me();
  $p = array_values(array_filter($m['projects'], fn($p) => $p['slug'] === 'marketing-agent'))[0];
  assert_eq('/marketing-agent/dashboard/', $p['open_url']);
}
```

  If `deploy.test.js` checks `thesunny.conf` with a different reader than `read`, follow that file's pattern.

- [ ] **Step 2: Run them and check they fail**

  Run: `node --test tests/site.test.js tests/deploy.test.js` and `sh tests/run.sh member`
  Expected: the new tests FAIL.

- [ ] **Step 3: Implement the page, JS, desk link, `me()` field, nginx rules and README section; run `node build.js`**

- [ ] **Step 4: Run the full suites**

  Run: `node build.js && sh tests/run.sh && node --test tests/*.test.js`
  Expected: all PASS.

- [ ] **Step 5: Commit**

```bash
git add build.js site/ api/lib/member.php deploy/nginx.conf deploy/thesunny.conf deploy/mkt/README.md tests/site.test.js tests/deploy.test.js tests/member_test.php
git commit -m "mkt: member dashboard with onboarding, desk Open link, per-workspace media privacy (M1)"
```
