# Marketing SaaS M5: member connections and publishing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Members connect their own Facebook/Instagram and YouTube accounts and the agent posts their approved pieces there. Posting falls back to "post by hand" while the platform review is pending. YouTube uploads share a counted daily quota. Insights show on posted items. Privacy and data-deletion pages are live.

**Architecture:**
- The single Meta app and single Google app serve every workspace.
- Member OAuth state lives in a central `app.sqlite` table that records the workspace and session. The shared callback URL checks that table first and otherwise runs the unchanged owner path.
- Platform-wide keys and knobs are read from workspace 0 through `mkt_pf()` / `mkt_platform_secret()`. This also fixes the M4 gap where member AI jobs could not see the provider keys.
- Publishing, quota and insights run in the existing worker, per workspace.

**Tech Stack:** PHP 8.3 + SQLite (PDO), plain JS (`site/js/mkt.js`, `build.js` generates HTML).

**Spec:** `docs/superpowers/specs/2026-12-27-marketing-agent-multiuser-design.md`. Sections 6.7, 6.8 ("Which settings are shared"), 6.8a (Meta data-deletion callback), 6.11, 6.13 (M5 + "privacy policy and data-deletion pages (built in M5)"). Carry-over: `docs/superpowers/notes/2026-12-29-marketing-saas-m4-carryover.md` ("Next: M5", T4 deferred summary retry).

## Global Constraints

- Stack stays PHP 8.3, SQLite and plain JS. There is no intl extension. No new Composer or npm dependencies.
- **Repo is public:** no secrets, no real customer data, no private company names.
- **Owner workspace 0 must keep working exactly as today.** Every existing test stays green unchanged, except where a task below names the test it edits.
- Additive schema only: `CREATE TABLE IF NOT EXISTS` / `mkt_add_column`.
- Tokens stay encrypted with the workspace key (`mkt_secret_set`). No token, app secret or refresh token ever appears in a JSON reply, a log line, an event or a mail (`mkt_redact`).
- **The workspace id never comes from the browser** for member routes. It comes from `mkt_member_guard`. The OAuth callback takes it only from the server-side state row.
- **Every member POST checks CSRF** through `mkt_member_route(..., true)`. Read-only workspaces cannot connect or publish (`write = true`).
- **Spec copy, verbatim:**
  - the YouTube wait note is `YouTube daily limit, retries after 13:30 IST`;
  - review flag values are `pending` and `approved`;
  - an upload costs 1,600 units plus 50 per thumbnail;
  - the daily budget is 10,000 units;
  - the workspace 0 reserved share defaults to 3 uploads a day.
- Insights are fetched daily, for 30 days after posting.
- **Look and versions:**
  - the skeuomorphic walnut/brass desk look applies to every new screen;
  - bump cache-busters in `build.js` (`mkt.js` goes from `V+'.8'` to `V+'.9'`);
  - never hand-edit generated HTML.
- **Tests:**
  - PHP: `sh tests/run.sh [filter]`. Exit code 1 is Windows noise; trust the pass/fail counts.
  - Node: `node --test tests/*.test.js`.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- No deploy, push or merge in any task.

## Review Focus

1. **A browser holding both the owner admin session and a member session:** a member state must land in that member's workspace, and an owner state in workspace 0, whichever cookie is present. Tested in Task 2.
2. **A member disconnects (or the token dies) while rows are queued:** the rows go `skipped` "not connected" and stay retryable. Nothing posts with a removed token. Tested in Task 3.
3. **The review flag flips from `approved` back to `pending` after an approve:** rows already queued go `by_hand` at run time instead of posting. Tested in Task 3.
4. **The Pacific-day boundary for the YouTube counter,** including DST (8 Mar 2026 and 1 Nov 2026). A use at 13:00 IST and one at 14:00 IST fall on different PT days in winter. Tested in Task 4.
5. **A malformed or forged Meta `signed_request`** (bad base64, wrong HMAC, wrong algorithm, missing user_id) gets HTTP 400 and changes nothing. An unknown but valid user gets the normal reply with nothing erased. Tested in Task 6.

---

### Task 1: Platform keys and knobs for member workspaces (fixes an M4 gap)

**Why:**
- `worker/lib/providers.php` reads `mkt_secret_get('anthropic_key')`, `mkt_setting('text_provider')`, the model names and so on from the *current* workspace. A member job therefore finds no key and fails live. Tests never caught it because `MKT_AI_FAKE` replaces the providers.
- The publishers and OAuth have the same problem: they read `google_client_id`, `google_client_secret`, `meta_app_id`, `meta_app_secret`, `graph_version`, `ig_poll_secs` and `ig_poll_max` the same way.

**Files:**
- Modify: `api/lib/mkt_db.php`, `worker/lib/providers.php`, `worker/lib/pub_meta.php`, `worker/lib/pub_youtube.php`, `worker/lib/social_import.php`, `api/lib/mkt_connect.php`
- Test: `tests/test_mkt_platform_keys.php`

**Interfaces:**
- Produces:
  - `mkt_key_for(int $w): string`. The current `mkt_key()` body, for a given workspace. `mkt_key()` becomes `mkt_key_for(mkt_ws_current())`.
  - `mkt_pf(string $k, ?string $default = null): ?string`. Returns `mkt_setting($k, $default)` when the current workspace is 0, else `mkt_platform_setting($k, $default)`.
  - `mkt_platform_secret(string $k): string`. Returns `mkt_secret_get($k)` when the workspace is 0. For w > 0 it reads `mkt_platform_setting('secret:'.$k)` and decrypts it with `mkt_key_for(0)`. Empty string when unset. Throws on a bad value, the same way as `mkt_secret_get`.
  - `mkt_platform_secret_isset(string $k): bool`.

- [ ] **Step 1: Write the failing tests** in `tests/test_mkt_platform_keys.php`. Use the file-backed ws0 DB pattern the M3 tests use for `mkt_platform_setting`.
  - `test_pf_reads_ws0_for_member`:
    1. In ws0, set `text_provider` = `gemini` and `mkt_secret_set('anthropic_key', 'k-test-1')`.
    2. Switch to `mkt_ws_use(5)`. Assert `mkt_pf('text_provider') === 'gemini'` and `mkt_platform_secret('anthropic_key') === 'k-test-1'`.
    3. Assert `mkt_setting('text_provider')` in ws5 is still null.
  - `test_pf_owner_unchanged`: in ws0, `mkt_pf` equals `mkt_setting` and `mkt_platform_secret` equals `mkt_secret_get`.
  - `test_member_secret_not_platform`: a secret set in ws5 is not returned by `mkt_platform_secret` in ws5. Platform secrets come only from ws0.
  - `test_worker_reads_platform_only`: a source scan of `worker/lib/providers.php`. Assert there is no `mkt_setting(` and no `mkt_secret_get(` / `mkt_secret_isset(` call left.
  - Also in `test_worker_reads_platform_only`: for `pub_meta.php`, `pub_youtube.php` and `social_import.php`, assert that each of the keys listed under "Why" above is read only through `mkt_pf` / `mkt_platform_secret`. Grep each key name with each reader.
  - `test_oauth_creds_member`: in ws5, `mkt_oauth_creds('google')` returns the ws0 client id and secret.
- [ ] **Step 2:** Run `sh tests/run.sh platform_keys`. Expected: FAIL (undefined function).
- [ ] **Step 3: Implement.**
  - Swap every read listed above for `mkt_pf` / `mkt_platform_secret` / `mkt_platform_secret_isset`.
  - Workspace-owned items keep `mkt_setting` / `mkt_secret_get`: `meta_page_token`, `meta_user_token`, `google_refresh_token`, `conn:*` and `meta_page_choice`.
  - In `pub_youtube.php` this split applies to `yt_clean` and `yt_access_token`: the refresh token stays per workspace, and the client secret comes from the platform.
- [ ] **Step 4:** Run `sh tests/run.sh` (full suite). Expected: all pass (905 + new).
- [ ] **Step 5: Commit.** Message: `fix: member workspaces read provider keys and app credentials from the platform (ws0)`.

---

### Task 2: Member OAuth connect, connections API and connection details

**Files:**
- Create: `api/lib/mkt_connect_member.php` (load it where `mkt_connect.php` is loaded, in both the web container and the worker)
- Modify:
  - `api/lib/db.php` (the app table);
  - `api/lib/mkt_connect.php` (the callback dispatch, plus connection details on connect);
  - `api/lib/mkt_member.php` (routes).
- Test: `tests/test_mkt_member_connect.php`

**Interfaces:**
- Consumes: from Task 1, `mkt_pf`, `mkt_platform_secret`, and `mkt_oauth_creds` (now platform-aware). Also `mkt_member_route`, `mkt_user_limits`, `mkt_ws_user`.
- Produces:
  - **App table** (in `db.php` migrations): `mkt_oauth_states(hash TEXT PRIMARY KEY, w INTEGER NOT NULL, user_id INTEGER NOT NULL, p TEXT NOT NULL, sid_hash TEXT NOT NULL, exp INTEGER NOT NULL)`.
  - **App table:** `mkt_meta_users(fb_user_id TEXT NOT NULL, w INTEGER NOT NULL, PRIMARY KEY (fb_user_id, w))`. It is written on every successful Meta connect, owner included, and Task 6 reads it.
  - `mkt_review_state(string $p): string`. Returns `'approved'` only when `mkt_platform_setting("mkt_{$p}_review")` is exactly `approved`; anything else returns `'pending'`. `$p` is `meta` or `google`.
  - `const MKT_REVIEW_PENDING = ['meta' => 'Posting to your own Facebook and Instagram opens after Meta approves thesunny.in. Until then, approved pieces are ready to post by hand.', 'google' => 'Posting to your own YouTube opens after Google approves thesunny.in. Until then, approved pieces are ready to post by hand.'];`
  - `mkt_member_social_used(): int`. The number of connected platforms in the current workspace, 0 to 2.
  - **Routes:**
    - `POST /api/mkt/my/oauth-start {p}` returns `{ok:true, url}`.
    - `GET /api/mkt/my/connections`.
    - `POST /api/mkt/my/disconnect {p}`.
    - `POST /api/mkt/my/meta-page {page_id}`.
  - `mkt_member_oauth_callback(string $p, string $code, string $state, string $member_sid_hash): array`. It returns the same shape as `mkt_oauth_callback`, plus `'member' => bool`.
  - **Connection details** saved by `mkt_meta_connect` / `mkt_google_connect` into the `conn:<p>` ids, for the owner too (additive):
    - `picture`: an https URL or '';
    - `expires_at`: int, 0 = does not expire;
    - `granted`: list of strings;
    - `fb_user_id`: Meta only.
  - `const MKT_REQUIRED_SCOPES`. Meta = the `MKT_META_SCOPES` list. Google = the `MKT_GOOGLE_SCOPES` list.
  - `mkt_meta_scopes(): string`. Returns `MKT_META_SCOPES`, plus `,read_insights,instagram_manage_insights` when `mkt_pf('mkt_meta_insight_scopes')` is `1` (default `0`). The owner start and the member start both use it.

**Rules:**
1. **oauth-start:**
   - It is refused while the review is pending: HTTP 409 `{ok:false, review:'pending', msg: MKT_REVIEW_PENDING[$p]}`.
   - It is refused when `p` is not yet connected and `mkt_member_social_used() >= mkt_max_social`: 403, msg `Your plan allows N social account(s). Disconnect one or upgrade your plan.`.
   - Refused when the platform app credentials are missing: 409 `Posting is not set up yet. Please try again later.`.
   - Rate limit: 10 per hour per user (`rate_count` / `rate_hit`), else 429.
   - It deletes expired rows and inserts `hash = sha256(state)`, `w` from the guard, the user id, `p`, `sid_hash = sha256(ts_s cookie value)` and `exp = now + MKT_OAUTH_TTL`. The redirect URL is the shared `MKT_OAUTH_BASE . $p . '/callback'`.
2. **Callback dispatch,** at the very top of `mkt_oauth_callback_route`, before any `current_admin()` check:
   - Look the state up in `mkt_oauth_states`.
   - If a row is found, run the member path and return its redirect.
   - Otherwise run the existing owner code byte-for-byte unchanged.
3. **Member path,** in this order:
   1. The state row is single-use: DELETE it, and require rowCount 1.
   2. `p` must match, the row must not be expired, and `member_session()` must be present. The session user id must equal the row's `user_id`, and `sha256(ts_s)` must equal `sid_hash`.
   3. The workspace must still belong to that user and be active and not read-only (`mkt_member_read_only`).
   4. `mkt_ws_use(w)`, then the existing exchange (`mkt_meta_connect` / `mkt_google_connect`), `mkt_conn_note`, and `job_add('social_import', ['platform' => $p])`.
   5. Finally `mkt_ws_use(0)`.
   - On provider `error`, redirect to `/marketing-agent/dashboard/#connections?connect_error=denied`.
   - On success, redirect to `/marketing-agent/dashboard/#connections?connected=<p>`.
   - On any failure, redirect to `...#connections?connect_error=<code>`.
   - Every failure is logged with `mkt_event` in the workspace when one was resolved, and with no secrets.
4. **`GET connections`** returns for each platform:
   - `connected`, `label`, `picture`, `expires_at`, `last_ok`, `last_error`;
   - `granted`, plus `missing` = `MKT_REQUIRED_SCOPES[$p]` minus `granted`;
   - for Meta, the `pages` list of `{id, name}` and the chosen `page_id`;
   - `review` (`mkt_review_state`);
   - `limit {used, max}`, and `app_ready` (bool).
   - It never returns the `ids.fb_user_id` value or any token.
5. **disconnect** calls `mkt_conn_clear($p)`. For Meta it also deletes this workspace's rows from `mkt_meta_users`. `meta-page` calls `mkt_meta_choose_page`.
6. **Connection details gathered on connect:**
   - Meta:
     - `expires_at = now + t2.expires_in`, when present;
     - `granted` from `GET /me/permissions`, the entries with status granted, sent with the user token;
     - `fb_user_id` from `GET /me?fields=id`;
     - `picture` from the page field `picture{url}` (add it to the accounts `fields`).
   - Google:
     - `granted` = the token response `scope` split on spaces;
     - `picture` = `snippet.thumbnails.default.url`;
     - `expires_at = 0`.
   - A failed detail call never fails the connect. The detail is simply left empty.

- [ ] **Step 1: Write the failing tests.** Fake HTTP the way the existing OAuth tests do.
  - `test_member_start_pending_review_409`: the flag is unset, so start returns 409 with `review:'pending'` and the exact `MKT_REVIEW_PENDING['meta']` text.
  - `test_member_start_ok_writes_state`: with `mkt_meta_review=approved`, start returns a facebook.com URL. Its state hashes to a row with this w and user, and the URL contains `redirect_uri=https%3A%2F%2Fthesunny.in%2Fapi%2Fmkt%2Foauth%2Fmeta%2Fcallback`.
  - `test_member_start_social_limit`:
    - with `mkt_max_social = 1` and google connected, a meta start returns 403;
    - a google reconnect is still allowed.
  - `test_member_start_csrf_and_read_only`: no CSRF gives 403. A suspended workspace gives 403, and no state row is written.
  - `test_member_callback_stores_in_own_ws`:
    - member A completes. The tokens land in A's workspace (read `mkt_secret_get('meta_page_token')` there), and ws0 `conn:meta` is unchanged.
    - a `social_import` job is queued in A's workspace;
    - the redirect contains `#connections?connected=meta`.
  - `test_member_callback_other_session_refused`: B's session plus A's state gives `bad_state`. The row is consumed, and nothing is stored in A or B.
  - `test_member_callback_reused_and_expired`: the second use fails, and an expired row fails.
  - `test_member_callback_ws_suspended_between`: refused, and nothing is stored.
  - `test_callback_dual_session` (Review Focus 1): with both an admin cookie and a member cookie, a member state goes to the member workspace, and an owner state still goes to ws0.
  - `test_connections_shape_no_secrets`:
    - the reply JSON contains no token string and no `fb_user_id` value;
    - `missing` lists `instagram_content_publish` when it was not granted.
  - `test_disconnect_clears_meta_users`.
  - `test_owner_connect_details_additive`: an owner Meta connect stores `picture`, `expires_at`, `granted` and `fb_user_id` in ids, and writes `mkt_meta_users(…, 0)`. The existing owner OAuth tests stay green.
- [ ] **Step 2:** Run `sh tests/run.sh member_connect`. Expected: FAIL.
- [ ] **Step 3: Implement** per the rules above.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit.** Message: `feat: member OAuth connect into their own workspace, connections API, connection details`.

---

### Task 3: Member publishing with review flags, sweeps and retry

**Files:**
- Modify:
  - `api/lib/mkt_publish.php`, `api/lib/mkt_act.php`, `api/lib/mkt_email.php`, `api/lib/mkt_member.php`;
  - `worker/lib/dispatch.php`, `worker/lib/pub_run.php`, `worker/run.php`.
- Test: `tests/test_mkt_member_publish.php`. Edit `test_member_job_kind_guard` (M2): it uses `publish` as its refused example, so switch it to `notify_fail`.

**Interfaces:**
- Consumes: from Task 2, `mkt_review_state`; also `pub_*`, `mkt_job_reserve` (publish is already metered at `mkt_price_publish` = 1), `send_publish_summary`, `send_notice` (M4 routes w > 0 to the member address).
- Produces:
  - `const MKT_PUB_MEMBER_REVIEW = 'Post by hand: posting to your own accounts opens after platform approval';`. It replaces `MKT_PUB_MEMBER_HAND`; keep the old constant name as an alias for old rows.
  - `const MKT_PUB_NO_CREDITS_NOTE = 'Out of credits: buy credits, then press Retry';`.
  - `MKT_MEMBER_JOB_KINDS` gains `publish`, `social_import` and `insights` (Task 5 uses it). `notify_fail` stays refused.
  - Route `POST /api/mkt/my/pub-retry {id}` calls `pub_retry`. It returns `{ok:false, msg}` with 409 when the row is not retryable. The row id is looked up only in the guard's workspace.

**Rules:**
1. **`pub_enqueue` for w > 0:** for each piece, take the platform from `pub_target_platform` of its mapped target.
   - When `mkt_review_state(platform) === 'approved'`: exactly the owner branch, which queues the row and runs `job_add('publish')`.
   - Otherwise: insert the row as `by_hand` with `MKT_PUB_MEMBER_REVIEW`.
   - Unmapped formats behave as they do for the owner.
2. **`pub_run` for w > 0:** right after a successful claim, if `mkt_review_state(platform) !== 'approved'`, call `pub_by_hand($id, MKT_PUB_MEMBER_REVIEW)` and stop (Review Focus 3). Workspace 0 never checks the flag.
3. **Member approve in `mkt_act.php`:** send the summary right away only when `pub_campaign_final(cid)` is true (all rows by_hand). Otherwise `pub_after` sends it as for the owner.
4. **`send_publish_summary` for w > 0:**
   - The heading is `Posted` when at least one row is `posted`, else `Ready to post by hand`.
   - The first line is `Posting finished for X.` when any row is posted, else the M4 by-hand line.
   - Rows still go only to the member address (M4).
5. **A credit or platform-cap stop on a `publish` job** (in `mkt_run_job`'s reserve-stop branch, kind `publish`) calls `pub_stop($pub_id, MKT_PUB_NO_CREDITS_NOTE or the stop message for a cap stop, $err)`. That makes the row `failed`, retryable and never re-armed by the orphan sweep. Send no out-of-credits mail for publish stops.
6. **Worker loop:**
   - In `mkt_worker_round`, for each w > 0 after the kb schedule, call `pub_sweep($force)` and `mkt_social_schedule()`. Each call is guarded and logged like the kb schedule. Pass `$force` down from `run.php`'s 300-second cadence: add a `bool $sweep = false` parameter to `mkt_worker_round`.
   - Owner calls in `run.php` stay as they are. This closes M4 deferred T4 ("member summary mail never retried").
7. **The reconnect mail** for a member goes through `send_notice`, so it goes to the member address with member wording: "Reconnect it on your dashboard under Connections". Choose the wording by `mkt_ws_current() > 0`; the owner text stays unchanged.

- [ ] **Step 1: Write the failing tests.**
  - `test_member_approve_pending_all_by_hand`: no flag, so approve makes every row by_hand with `MKT_PUB_MEMBER_REVIEW`, queues no publish job, and sends the summary at once with the heading "Ready to post by hand".
  - `test_member_approve_approved_queues`: `mkt_meta_review=approved`, Google pending. IG/FB rows are queued with publish jobs, YT rows are by_hand, and no summary is sent yet.
  - `test_member_pub_run_posts_to_own_account`:
    1. Fake `meta_publish` and assert it is called in the member workspace with a member page token.
    2. The row becomes posted.
    3. The summary goes to the member address with the heading "Posted".
  - `test_member_pub_run_flag_flipped`: the flag is set to pending after queueing, so the row becomes by_hand at run time and the publisher is never called.
  - `test_member_disconnect_queued_skips` (Review Focus 2): the row becomes skipped "not connected" and the retry works after reconnect.
  - `test_member_publish_out_of_credits`: zero balance, so the row is failed with `MKT_PUB_NO_CREDITS_NOTE`. An orphan sweep leaves it failed, and `pub-retry` re-queues it.
  - `test_member_pub_retry_other_ws_404`: A cannot retry B's row id.
  - `test_member_round_sweeps_and_social_schedule`: a member campaign that is final with no summary gets its summary from a forced round. A connected member workspace gets one `social_import` per ISO week.
  - `test_member_reconnect_mail_to_member`: a member auth error mails the member address with "Connections". The owner reconnect text is unchanged.
  - `test_owner_publish_unchanged`: the existing owner publish tests stay green (just run them).
- [ ] **Step 2:** Run `sh tests/run.sh member_publish`. Expected: FAIL.
- [ ] **Step 3: Implement** per the rules above.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit.** Message: `feat: member publishing to own accounts behind review flags; member sweeps, social import, publish retry`.

---

### Task 4: YouTube daily quota counter

**Files:**
- Create: `api/lib/mkt_quota.php` (loaded by the web container and the worker)
- Modify: `api/lib/db.php` (the table), `worker/lib/pub_run.php`
- Test: `tests/test_mkt_quota.php`

**Interfaces:**
- Consumes: `mkt_pf` / `mkt_platform_setting` (Task 1), `mkt_ws_user`, `mkt_user_limits`, the app write handle used by `mkt_credit_tx`.
- Produces:
  - **App table:** `mkt_quota(day_pt TEXT NOT NULL, w INTEGER NOT NULL, units INTEGER NOT NULL DEFAULT 0, uploads INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day_pt, w))`.
  - `const MKT_YT_UPLOAD_UNITS = 1600; const MKT_YT_THUMB_UNITS = 50; const MKT_YT_QUOTA_NOTE = 'YouTube daily limit, retries after 13:30 IST';`.
  - `mkt_pt_day(int $t): string`. Returns `Y-m-d` in `America/Los_Angeles`.
  - `mkt_pt_next_midnight(int $t): int`. The Unix time of the next Los Angeles midnight after `$t`.
  - `mkt_quota_take(int $w, int $units): bool`. One immediate transaction on the app DB:
    - The budget is `(int)mkt_platform_setting('mkt_yt_units_day', '10000')`.
    - The reserve is `(int)mkt_platform_setting('mkt_yt_owner_share', '3') * (MKT_YT_UPLOAD_UNITS + MKT_YT_THUMB_UNITS)`.
    - For w = 0: allowed when today's total + units <= budget.
    - For w > 0: allowed when today's total + units <= budget − max(0, reserve − ws0 units today). The per-plan cap must also pass: `mkt_yt_per_day` of the workspace owner, where 0 means no own cap, so only the shared budget applies. The cap check is that member uploads today < per_day.
    - On success it adds the units and one upload, then returns true. Otherwise it changes nothing and returns false.

**Rules:**
- In `pub_run`, for a `yt_` target, call `mkt_quota_take(w, MKT_YT_UPLOAD_UNITS + (has thumbnail ? MKT_YT_THUMB_UNITS : 0))` before `pub_claim`. "Has thumbnail" is the same file check `yt_files` uses.
- **When the quota is refused,** the row stays `queued` with note `MKT_YT_QUOTA_NOTE`, set with a direct UPDATE that leaves the status alone. Then `job_add('publish', ['pub_id' => id], mkt_pt_next_midnight(now()) + 60)`.
- **The orphan sweep must not re-arm a row that has a future publish job.** Check what `pub_sweep_orphans` does today. If it would re-arm such a row, make it skip queued rows whose note is `MKT_YT_QUOTA_NOTE` and that were updated within the current PT day.
- Units already taken are not refunded when the upload later fails. Google counts the attempt too.
- Workspace 0 is counted but limited only by the total budget.

- [ ] **Step 1: Write the failing tests.**
  - `test_pt_day_dst` (Review Focus 4):
    - `mkt_pt_day` of 2026-01-15 13:00 IST is 2026-01-14, and 14:00 IST is 2026-01-15;
    - across the 8 Mar 2026 and 1 Nov 2026 switch days, `mkt_pt_next_midnight` returns a Los Angeles midnight (assert the formatted time is `00:00`).
  - `test_quota_member_reserve`: budget 10000, owner share 3, so the reserve is 4950. Members can take units up to 5050 total; the next 1650 is refused while ws0 has used 0. After ws0 uses 4950, members still cannot pass 5050.
  - `test_quota_owner_full_budget`: ws0 can take up to 10000.
  - `test_quota_plan_cap`: with `mkt_yt_per_day = 1` the second member upload that day is refused; with 0 it is not refused by the plan.
  - `test_pub_run_quota_wait`: on refusal the row is still `queued` with the exact note, one publish job is queued at the next PT midnight + 60, the publisher is not called, and a forced `pub_sweep` does not add a second job.
  - `test_quota_new_day_resets`.
- [ ] **Step 2:** Run `sh tests/run.sh quota`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit.** Message: `feat: shared YouTube daily quota with owner reserve and per-plan cap`.

---

### Task 5: Insights and the monthly report

**Files:**
- Create: `worker/lib/insights.php`
- Modify:
  - `api/lib/mkt_db.php` (columns);
  - `worker/lib/dispatch.php` (the `insights` kind and its schedule);
  - `api/lib/mkt_publish.php` (`pub_rows` returns the numbers);
  - `api/lib/mkt_member.php` (report route).
- Test: `tests/test_mkt_insights.php`

**Interfaces:**
- Consumes: `mkt_pf('graph_version')` through `mkt_graph_version`, workspace tokens, `yt_access_token`, `PubAuthError`, `mkt_conn_note`, `mkt_user_limits`.
- Produces:
  - Columns on `publications`: `likes`, `comments`, `views`, `reach` (INTEGER NULL) and `insights_at` (INTEGER NULL).
  - `insights_run(): int`. Updates the rows in the current workspace with status `posted`, a non-empty `remote_id` and `posted_at >= now − 30*86400`. Returns the rows updated. It never throws on API trouble. A `PubAuthError` calls `mkt_conn_note(p, false, …)` and skips that platform. Any other error is logged per row.
  - `mkt_insights_schedule(): bool`. Queues `insights` once per IST day from 04:00, through the setting `insights_date`, the same pattern as `mkt_kb_schedule`. Called for ws0 in `run.php`, and for each w > 0 in `mkt_worker_round`.
  - Dispatch case `insights` calls `mkt_call('insights_run')` and logs the count. It is not metered.
  - Route `GET /api/mkt/my/report?month=YYYY-MM` (defaults to the current IST month):
    - When `mkt_user_limits(uid)['mkt_analytics']` is 0: 403 `{ok:false, need:'plan', msg:'Monthly reports come with the Pro and Business plans.'}`.
    - Otherwise `{ok:true, month, totals:{posted, likes, comments, views, reach}, by_platform:{facebook:{…}, instagram:{…}, youtube:{…}}}`, counted over rows posted in that IST month.
  - `mkt_member_campaign` publication rows include `likes`, `comments`, `views` and `reach`.

**Fetch rules (one call per row unless noted):**
- **Facebook** `fb_*` targets: `GET /{remote_id}?fields=likes.summary(true).limit(0),comments.summary(true).limit(0)` with the page token. Use the summary `total_count` values.
- **Instagram** `ig_*` targets:
  - `GET /{remote_id}?fields=like_count,comments_count` with the page token;
  - then `GET /{remote_id}/insights?metric=reach,views`, where an error is ignored and leaves reach and views NULL.
- **YouTube** `yt_*` targets: `GET youtube/v3/videos?part=statistics&id=<up to 50 ids>`, which maps `viewCount`, `likeCount` and `commentCount`.
- Fields that are missing stay NULL; never write 0 for "unknown". Set `insights_at = now` on every row that got an answer.

- [ ] **Step 1: Write the failing tests** (fake `mkt_http`).
  - `test_insights_fb_ig_yt_update`: one row of each kind gets the expected numbers. An IG insights 400 leaves reach NULL and keeps likes.
  - `test_insights_window`: a row posted 31 days ago is not fetched, and a non-posted row is not fetched.
  - `test_insights_auth_error_notes_conn`: the error is noted on `conn:meta`, the job does not throw, and YouTube rows still update.
  - `test_insights_schedule_once_per_day` for ws0 and for a member workspace.
  - `test_member_report_needs_analytics`: 403 with `need:'plan'` on trial. With `mkt_analytics = 1`, the totals and per-platform sums are right for the month.
  - `test_member_job_kinds_include_insights`.
- [ ] **Step 2:** Run `sh tests/run.sh insights`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: all pass.
- [ ] **Step 5: Commit.** Message: `feat: daily insights for 30 days after posting, member monthly report`.

---

### Task 6: Privacy policy, data-deletion page and the Meta data-deletion callback

**Files:**
- Create: `api/lib/mkt_deletion.php`
- Modify:
  - `api/lib/db.php` (the table);
  - `api/lib/mkt_admin.php` (open routes, next to the OAuth routes);
  - `build.js` (privacy section, new `data-deletion` page in `LEGAL`).
- Test: `tests/test_mkt_deletion.php`, plus a node check in `tests/build.test.js` (or the existing build test file).

**Interfaces:**
- Consumes: `mkt_platform_secret('meta_app_secret')` (Task 1), `mkt_meta_users` (Task 2), `mkt_conn_clear`.
- Produces:
  - **App table:** `mkt_deletions(code TEXT PRIMARY KEY, at INTEGER NOT NULL, workspaces INTEGER NOT NULL, status TEXT NOT NULL)`.
  - `mkt_meta_parse_signed(string $sr, string $secret): ?array`:
    - Splits on the first `.` and base64url-decodes both parts.
    - Requires the payload `algorithm` to be `HMAC-SHA256` (case-insensitive) and `hash_equals(hash_hmac('sha256', $payload_b64, $secret, true), $sig)`.
    - Requires a non-empty string `user_id`.
    - Returns the payload array, or null.
  - `mkt_meta_data_deletion(string $fb_user_id): array`:
    1. For each `w` in `mkt_meta_users` with that id: `mkt_ws_use(w)`, `mkt_conn_clear('meta')`, `DELETE FROM social_posts WHERE platform IN ('facebook','instagram')`, and `mkt_event('privacy', 'Meta data deletion request: Facebook/Instagram connection and imported posts erased')`.
    2. Delete those index rows, then `mkt_ws_use(0)`.
    3. Insert `mkt_deletions(code = 16 random hex bytes, now, count, 'done')`.
    4. Return `['url' => 'https://thesunny.in/data-deletion.html?code=' . $code, 'confirmation_code' => $code]`.
  - Open route `POST /api/mkt/meta/data-deletion` (form field `signed_request`):
    - 400 `{error:'bad request'}` when parsing fails or the app secret is unset;
    - else 200 with the JSON above.
    - Rate limit: 60 per hour per IP.
  - Open route `GET /api/mkt/deletion-status?code=` (32 hex characters) returns `{ok:true, status:'done', at}`, or 404 `{ok:false}`. Rate limit: 30 per hour per IP.
  - **The `social_posts.platform` values:** use the values `worker/lib/social_import.php` writes for Facebook and Instagram. Check them, and if they differ from `facebook`/`instagram`, use the real ones.

**Page copy (build.js), plain words, desk look:**
- **Privacy Policy gains a section "AI Marketing Agent and your social accounts".** It covers:
  - What it reads and stores: Page/Instagram/YouTube account name and picture, tokens (encrypted), past posts' captions and counts for style, and the posted items' likes/comments/views/reach.
  - Why: to post the pieces you approve and to show results.
  - That nothing is sold or shared, and that AI providers get only the text needed to write your posts.
  - How to remove access: Disconnect on the dashboard, Facebook Settings › Business Integrations, Google Account › Third-party access.
  - A link to the data-deletion page.
  - This sentence verbatim: `thesunny.in's use and transfer of information received from Google APIs to any other app will adhere to the <a href="https://developers.google.com/terms/api-services-user-data-policy">Google API Services User Data Policy</a>, including the Limited Use requirements.`
- **New page `data-deletion.html`, "Delete your data".** It covers:
  - how to erase marketing data: Disconnect, delete files in My Data, or write to info@thesunny.in for a full workspace deletion;
  - what the Facebook removal does;
  - a small status box. With `?code=`, it fetches `/api/mkt/deletion-status` and shows "Your deletion request <code> was completed on <date>", or "We could not find that request".
  - The status box JS lives in an existing site JS file or a new small `site/js/deletion.js` with its own cache-buster.

- [ ] **Step 1: Write the failing tests.**
  - `test_signed_request_valid`: build a valid one with a test secret, and the parse returns the user_id.
  - `test_signed_request_forged` (Review Focus 5): bad base64, wrong HMAC, `algorithm` = `none`, a missing user_id and no dot each return null. The route gives 400 and nothing changes.
  - `test_deletion_erases_only_matching_ws`:
    1. Workspaces 0, 3 and 4 are Meta-connected; the user id is mapped to 3 only.
    2. After the call, ws3 `conn:meta` is not connected, its meta tokens are '' and its FB/IG social_posts are gone, while its YouTube social_posts remain.
    3. ws0 and ws4 are untouched.
    4. A `mkt_deletions` row exists, and the status route returns done.
  - `test_deletion_unknown_user`: 200 with a code, workspaces 0, and nothing erased.
  - `test_status_bad_code_404`.
  - **The node test:**
    - the built `site/data-deletion.html` exists;
    - `privacy.html` contains the exact Limited Use sentence and a link to `/data-deletion.html`;
    - neither page contains a private company name.
- [ ] **Step 2:** Run `sh tests/run.sh deletion` and `node --test tests/*.test.js`. Expected: FAIL.
- [ ] **Step 3: Implement,** then run `node build.js`.
- [ ] **Step 4:** Run the full PHP and node suites. Expected: all pass.
- [ ] **Step 5: Commit.** Message: `feat: privacy section, data-deletion page and Meta data-deletion callback`.

---

### Task 7: Dashboard: member Connections tab, publications and report; owner platform settings; README M5

**Files:**
- Modify:
  - `site/js/mkt.js`, `build.js` (cache-busters, any new markup);
  - `api/lib/mkt_admin.php` (owner settings keys);
  - `deploy/mkt/README.md` (M5 section).
- Test: `tests/mkt_dashboard.test.js` (or the existing mkt JS test file), plus owner settings in `tests/test_mkt_admin*.php`.

**Interfaces:**
- Consumes: the Task 2 routes (`connections`, `oauth-start`, `disconnect`, `meta-page`), `pub-retry` (Task 3), `report` (Task 5), and publication fields from `campaign` (Task 3/5).
- Produces:
  - Owner settings (ws0 `settings`, which members read through `mkt_platform_setting`):
    - `mkt_meta_review` / `mkt_google_review`: `pending` | `approved`, default `pending`;
    - `mkt_yt_units_day`: 1000–1000000, default 10000;
    - `mkt_yt_owner_share`: 0–6, default 3;
    - `mkt_meta_insight_scopes`: `0` | `1`, default `0`.
  - They are added to `MKT_SETTING_DEFAULTS` and validated in `mkt_settings_save` with clear messages.

**UI rules:**
1. **Member tab "Connections"** (hash `#connections`, desk card style like the other member tabs). It has one card each for Facebook & Instagram and YouTube:
   - picture, label, and "Connected"/"Not connected";
   - token expiry: "Login renews by <date>" when `expires_at > 0`, or "Does not expire";
   - last error;
   - the permissions list with ✓ granted and ✗ missing;
   - Connect/Reconnect, which POSTs `oauth-start` and then sets `location.href = url`;
   - Disconnect, with a confirm;
   - for Meta, a Page `<select>` when there is more than one page, which POSTs `meta-page`.
   - When `review === 'pending'`: the button is disabled, and the exact `MKT_REVIEW_PENDING` text from the 409 (or the connections reply) is shown.
   - The plan limit line: "Social accounts: used of max".
   - On load, `#connections?connected=meta` shows a "Connected" notice and `connect_error=<code>` shows a plain message. Then clear the query from the hash with `history.replaceState`.
   - `readOnly` disables every button.
2. **Campaign detail:** each publication row shows its status label, note, permalink (rel noopener) and the likes/comments/views/reach numbers when they are not null. It also shows a Retry button for `failed`/`skipped` rows. When the note starts with "May have posted", Retry asks for a confirm first.
3. **Overview "Results this month":**
   - With the report (`ok`): the totals, plus a month picker covering the last 6 months.
   - With `need:'plan'`: one line, "Monthly reports come with the Pro and Business plans.", plus a link to `/plans.html`.
4. **The owner Settings page gains a "Platform (all customers)" block** with the five fields above.
5. **The owner Settings connection cards** show the new `picture` / `expires_at` / `granted` details when present. This change is additive.
6. **Bump cache-busters:** `mkt.js` to `V+'.9'`, plus any new JS file. `mkt-act.js` stays unchanged unless it was touched.
7. **README `deploy/mkt/README.md`, M5 section:**
   - Rebuild the worker with the `api/lib` sync. Copy the web files, then run `node build.js` output (privacy and data-deletion pages).
   - No nginx or Mailcow change is needed. The new routes are under `/api/`; confirm `/api/mkt/meta/data-deletion` accepts POST from outside.
   - **In the Meta app dashboard:**
     - Privacy Policy URL = `https://thesunny.in/privacy.html`;
     - User data deletion: Data Deletion Callback URL `https://thesunny.in/api/mkt/meta/data-deletion`.
   - In the Google consent screen: the privacy policy URL.
   - Redirect URIs are unchanged.
   - **Review flags stay `pending` until Meta/Google approve.** Turn on `mkt_meta_insight_scopes` only after the insight permissions are approved.
   - **Live checks:**
     1. a member Connect while the review is pending shows the text;
     2. after the owner sets `approved` on a test member who has a Meta app role: connect, approve a campaign, and the pieces post to the member's own Page;
     3. a YouTube quota wait note appears when `mkt_yt_units_day` is set low;
     4. the Meta deletion callback test from the Meta dashboard returns a code, and the status page shows it;
     5. the owner flow is tested once more.

- [ ] **Step 1: Write the failing tests.**
  - JS tests: run the render functions the existing mkt JS tests already use, against a fake `api`.
    - `connections_pending_disables_connect`: the exact pending text is shown.
    - `connections_shows_missing_permissions`.
    - `connections_hash_connected_notice`.
    - `campaign_pub_rows_show_insights_and_retry`.
    - `report_needs_plan_line`.
  - PHP tests:
    - `test_owner_platform_settings_save`: valid values are saved, and out-of-range or unknown values give clear failures.
    - `test_owner_settings_get_includes_platform`.
- [ ] **Step 2:** Run the node and PHP tests. Expected: FAIL.
- [ ] **Step 3: Implement,** then run `node build.js`.
- [ ] **Step 4:** Run the full PHP and node suites. Expected: all pass.
- [ ] **Step 5: Commit.** Message: `feat: member Connections tab, publication results and report, owner platform settings, README M5`.

---

## Rulings in this plan (confirm with the owner)

1. **A "social account" for `mkt_max_social` counts connected platforms** (Meta login = 1, YouTube = 1). The Free/trial plan's 1 therefore means Meta *or* YouTube. Cost if wrong: one count function.
2. **While the review is pending, members cannot press Connect at all.** People with a role on the Meta app are not singled out. Cost if wrong: testing needs the owner to set `approved` temporarily for a test member's ws (it is platform-wide).
3. **`mkt_yt_per_day = 0` means "no own cap"**; only the shared budget applies. Cost if wrong: one comparison.
4. **Insight scopes are not requested** until the owner turns on `mkt_meta_insight_scopes`, so the owner's Meta login does not change. Likes and comments work with the current scopes. Reach and views need the extra scopes. Cost if wrong: one setting.
5. **Insights also run for the owner workspace** (additive, read-only Graph/YouTube calls once a day). Cost if wrong: one schedule call.
6. **Account closure → workspace deletion** (spec 6.8a) stays for M6, together with the admin delete action.
