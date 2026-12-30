# Marketing Agent Phase 2 (auto-publish + content sources) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After the owner APPROVEs a campaign version, the worker posts every postable piece to his Facebook Page, Instagram Business account and YouTube channel through the official APIs. Content can be planned from three selectable sources: website, old social posts (style only) and the owner's own "My Data".

**Architecture:**
- Same split as Phase 1:
  - Shared libs in `api/lib/mkt_*.php` are loaded by both the PHP web container and the worker.
  - The web side handles OAuth connect, the dashboard and queueing.
  - The worker (`worker/lib/*.php`) does every social-API publish and import call, plus media fitting.
- New tables live in `marketing.sqlite`.
- All HTTP to Meta/Google goes through one function with a test fake.
- Approval stays the only trigger: `act_do('approve')` queues `publish` jobs inside its transaction.

**Tech Stack:**
- PHP 8.3, SQLite (PDO), curl.
- ffmpeg/ffprobe (worker), poppler-utils `pdftotext` (worker).
- Meta Graph API, YouTube Data API v3, OAuth 2.0.
- Vanilla JS dashboard (`site/js/mkt.js`), `build.js`.

**Spec:** `docs/superpowers/specs/2026-12-27-marketing-agent-phase2-design.md`. It includes the section "Calls made after the builder check", which is binding. Phase 1 spec: `docs/superpowers/specs/2026-12-26-marketing-agent-design.md`.

## Global Constraints

**Approval and posting:**
- Nothing is posted without an APPROVE of that exact version. Publication rows are created only inside `act_do`'s approve branch, which is the path for both the mail link and the dashboard decide. An email reply never approves.
- Post immediately on APPROVE. Phase 1 `slot_at` stays informational only.
- Idempotency: there is one publication row per `(piece_id, target)` (UNIQUE). A retry, a second approve or a worker restart never posts twice. For Instagram, the container id is stored before `media_publish`. A retry reuses the container, and after an unconfirmed publish it checks recent media before publishing again.
- At publish time, re-check that the version is still current and `approved`, the campaign is not `rejected`/`cancelled`, and the row is not `posted`. If any check fails, set status `skipped`.
- Row statuses: `queued`, `posting`, `posted`, `failed`, `skipped`, `cancelled`, `by_hand`. A campaign is "final" when every row is posted, failed, skipped, cancelled or by_hand.
- Failure policy:
  - 3 tries per row, backoff 60·tries s.
  - A rate or daily-limit error does not use up a try. The row is re-queued after the window (IG: when `content_publishing_limit` frees, else +1 h).
  - An expired or revoked token sets the row to `failed` and sends one "reconnect X in Settings" mail per platform per day.
- Summary mail: sent once, when the campaign becomes final. A row posted later after a Retry sends a short "now posted" mail.
- Facts (offers, prices, features, certifications) come only from website/app data and active manual notes. Old posts are STYLE only. Captions sent to the model are masked: numbers, prices, %, dates and offer words become `▢`. After generation, every number or ₹/Rs amount in new copy that is not found in FACTS is flagged as "check this" in the approval mail and the dashboard.
- Expired manual notes (`valid_until` < now) are never used as facts.

**Platforms:**
- Format → target map:
  - `ig_post` → ig image
  - `ig_carousel` → ig carousel
  - `ig_reel` → ig reels
  - `ig_story` → ig story
  - `fb_post` → fb photo
  - `fb_reel` → fb reel
  - `fb_story` → fb story
  - `yt_short` → yt upload
  - `yt_video` → yt upload + thumbnail from `files.yt_thumb`
  - Anything else (incl. `banner`, `yt_community`) → `by_hand`
- A format the platform refuses (e.g. an endpoint unavailable in dev mode) → `by_hand` with the reason. Other rows continue.
- A platform that is not connected → rows `skipped` with "not connected". Each platform is independent.
- YouTube uploads may be forced private by Google until the audit passes. The posted mail and the dashboard say so.

**Accounts and secrets:**
- OAuth only, never passwords.
- Tokens, App Secret, client secret and refresh token are stored with `mkt_secret_set`. They never appear in logs, mails, API responses or git. The repo is public.
- Callback URLs, exact:
  - `https://thesunny.in/api/mkt/oauth/meta/callback`
  - `https://thesunny.in/api/mkt/oauth/google/callback`
- The callbacks need the admin session plus a single-use `state` bound to that session, with a 10-minute TTL.
- Meta scopes: `pages_show_list,pages_read_engagement,pages_manage_posts,instagram_basic,instagram_content_publish,business_management`. Google scopes: `https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly` with `access_type=offline&prompt=consent`.
- Graph version comes from setting `graph_version`, default `v24.0`. Builder: confirm the current version when the live test runs.

**My Data and old posts:**
- My Data images and PDFs are stored privately in `/var/www/data/mydata/` (never under `/mkt-media/`). An image is copied into a campaign's media folder only when a piece uses it. PDFs are never public: only the extracted text goes into `kb_pages` with source `manual`.
- Upload limits: images (jpg/png/webp) 10 MB, PDF 10 MB.
- Source selection: settings `src_site`, `src_social`, `src_manual` (`'1'`/`'0'`, default `'1'`). A command mail may narrow them. The brief stores `sources` (subset of `site`, `social`, `manual`). The approval mail lists them as "Sources: website, old posts (style), my data".
- Old-post import: the last 100 per platform, after connect and weekly (Mon 03:00 IST). Ranking is within each platform: engagement ÷ that platform's median.

**Process:**
- Test runner: `sh tests/run.sh <filter>`, where the filter matches test function names. Node tests: `node --test tests/*.test.js`. Known flaky: sso `test_redeem_wrong_or_missing_nonce_fails_and_token_stays_unused`.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. No push.

## Review Focus

1. Approve clicked twice (mail link + dashboard), or the worker restarted mid-publish. Expected: still exactly one post per piece per platform (Task 3, Task 5 tests).
2. A campaign approved, then a new command or reply creates v2 while v1 rows are still queued. Expected: v1 rows still post, because v1 was approved and stays current until v2 exists. Once v2 is current, unposted v1 rows are `skipped` (Task 3 test `test_pub_skips_when_newer_version_exists`).
3. A token revoked in Facebook settings between approve and publish. Expected: rows `failed`, one reconnect mail, and Retry works after reconnecting (Task 5/7 tests).
4. An old post said "₹999 offer" and the new caption repeats ₹999 while the website lacks it. Expected: the masked caption never shows ₹999 to the model, and if it still appears it is flagged "check this" (Task 10 tests).
5. A My Data image uploaded and then deleted before a campaign that used it is approved. Expected: the campaign keeps its own copy in its media folder and posting does not 404 (Task 8 test `test_mydata_image_copied_into_campaign`).

---

### Task 1: Schema, HTTP transport, connection store

**Files:**
- Modify: `api/lib/mkt_db.php` (new tables via `mkt_migrate`)
- Create: `api/lib/mkt_http.php`
- Create: `api/lib/mkt_connect.php` (connection state helpers only; OAuth comes in Task 2)
- Test: `tests/mkt_social_test.php`

**Interfaces:**
- Produces:
  - Tables:
    - `publications(id, piece_id, version_id, campaign_id, target TEXT, status TEXT DEFAULT 'queued', tries INT DEFAULT 0, container_id TEXT, remote_id TEXT, permalink TEXT, note TEXT, error TEXT, created_at INT, posted_at INT, updated_at INT, UNIQUE(piece_id, target))`
    - `social_posts(id, platform TEXT, remote_id TEXT, kind TEXT, caption TEXT, hashtags TEXT, permalink TEXT, posted_at INT, likes INT, comments INT, views INT, score REAL DEFAULT 0, fetched_at INT, UNIQUE(platform, remote_id))`
    - `mydata_notes(id, title TEXT, body TEXT, valid_until INT NULL, active INT DEFAULT 1, created_at INT, updated_at INT)`
    - `mydata_files(id, kind TEXT CHECK(kind IN ('image','pdf')), name TEXT, path TEXT, bytes INT, text_status TEXT DEFAULT 'none', created_at INT)`
    - Column `campaigns.publish_summary_at INT`.
  - `mkt_http(string $method, string $url, array $headers = [], $body = null, int $timeout = 60): array` returns `['status' => int, 'headers' => array<lowercase name, string>, 'body' => string, 'json' => ?array]`. When `$GLOBALS['MKT_HTTP_FAKE']` is a callable, the call is delegated to it with the same args. Errors never include header values (`Authorization`, `file_url`) in exception messages.
  - `mkt_conn(string $p): array` for `$p` in `meta`/`google`. Returns `['connected' => bool, 'label' => string, 'last_ok' => int, 'last_error' => string, 'ids' => array]`. Stored in setting `conn:<p>` (JSON, no secrets). Tokens are in secrets `meta_page_token`, `meta_user_token`, `google_refresh_token`.
  - `mkt_conn_set(string $p, array $ids, string $label): void`
  - `mkt_conn_clear(string $p): void` (also clears that platform's token secrets)
  - `mkt_conn_note(string $p, bool $ok, string $err = ''): void` (keeps the error ≤300 chars with tokens stripped by `mkt_redact`)
  - `mkt_redact(string $s): string` masks `EAA[A-Za-z0-9]+`, `ya29\.[\w-]+`, `1//[\w-]+`, `sk-[\w-]+`, `AIza[\w-]+` and `access_token=[^&\s]+` as `[redacted]`.

- [ ] **Step 1: Write failing tests** in `tests/mkt_social_test.php`:
  - `test_social_tables_exist`: insert into each new table. The second insert of the same `(piece_id,target)` throws a PDOException UNIQUE error.
  - `test_http_fake_used_and_no_secret_in_errors`: a fake returning status 500 means `mkt_http` returns status 500. A real call to `http://127.0.0.1:9/` with header `Authorization: Bearer SECRET123` throws a RuntimeException whose message has no `SECRET123`.
  - `test_conn_store_roundtrip`: after `mkt_conn_set('meta', ['page_id'=>'1','ig_id'=>'2'], 'Page X / @x')`, `mkt_conn('meta')['connected'] === true`. After `mkt_conn_clear('meta')`, the result is false and `mkt_secret_isset('meta_page_token') === false`.
  - `test_redact_masks_tokens`: `mkt_redact('x EAAabc123 y access_token=zzz&b=1 ya29.a-b 1//0g-x')` contains none of `EAAabc123`, `zzz`, `ya29.a-b`, `1//0g-x`.
- [ ] **Step 2: Run** `sh tests/run.sh social_` and `sh tests/run.sh http_fake`. Expected: FAIL (undefined functions / no table).
- [ ] **Step 3: Implement.** Use curl with `CURLOPT_FOLLOWLOCATION=false`. For a body: an array is form-encoded unless the header `Content-Type: application/json` is set. A string is sent raw. An array with `@file` is not supported; uploads pass a string body or a stream (see Task 6).
- [ ] **Step 4: Run** the same filters. Expected: PASS. Then run `sh tests/run.sh mkt` to check that no Phase 1 regression appears.
- [ ] **Step 5: Commit** `mkt: phase 2 schema, http transport, connection store`.

### Task 2: OAuth connect (Meta + Google), web side

**Files:**
- Modify: `api/lib/mkt_connect.php`
- Modify: `api/lib/mkt_admin.php` (routes)
- Test: `tests/mkt_connect_test.php`

**Interfaces:**
- Consumes: Task 1 `mkt_http`, `mkt_conn_*`, `mkt_secret_set/get`.
- Produces:
  - `mkt_oauth_start(string $p): array` returns `['ok'=>true,'url'=>string]`, or a fail if app credentials are missing (Meta: secrets `meta_app_id` setting + `meta_app_secret` secret; Google: setting `google_client_id` + secret `google_client_secret`). It stores the state as `oauth_state:<sha256(state)>` = JSON {p, sid_hash, exp = now()+600}.
  - `mkt_oauth_callback(string $p, string $code, string $state, string $sid_hash): array` returns `['ok'=>bool,'msg'=>string]`. The state is single-use, must match `$p` and `$sid_hash`, and must not be expired.
    - Meta: code → short token → long-lived user token (`fb_exchange_token`) → `GET /me/accounts?fields=id,name,access_token,instagram_business_account{id,username}`. Choose the Page: if exactly one, use it. If several, take the first and store all in `ids.pages` (setting `meta_page_choice` picks one, see the Task 11 dropdown). Store `meta_page_token` and `meta_user_token`. `ids = {page_id, page_name, ig_id?, ig_username?, pages:[{id,name}]}`.
    - Google: code → `POST https://oauth2.googleapis.com/token`. It needs a `refresh_token`, else fail "Google did not return a refresh token: remove the app's access in your Google account and connect again". Then `GET https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true` → `ids = {channel_id, channel_title}`.
    - Both end with `mkt_conn_note($p, true)` and queue a `social_import` job `['platform' => 'meta'|'google']` (Task 9 consumes it).
  - Routes:
    - GET `/api/mkt/oauth/meta/start` and `/api/mkt/oauth/google/start` (admin) → 302 to the provider.
    - GET `/api/mkt/oauth/meta/callback` and `/api/mkt/oauth/google/callback` (admin session; not CSRF, because the state is the CSRF guard) → 302 to `/marketing-agent/#settings?connected=<p>` or `?connect_error=<short code>`.
    - GET `/api/mkt/connections` → `{meta: mkt_conn(...), google: mkt_conn(...), app_set: {meta: bool, google: bool}}`.
    - POST `/api/mkt/connection-save` with `{meta_app_id?, meta_app_secret?, google_client_id?, google_client_secret?, meta_page_choice?}` (secrets write-only).
    - POST `/api/mkt/disconnect` with `{p}`.
  - Redirect handling: look at how `router.php` / `json_out` emit responses. Add a small `mkt_redirect(string $url): never` that sends `Location` and exits. In tests, `$GLOBALS['TS_TEST']` makes it return `['_redirect'=>url]` instead.

- [ ] **Step 1: Failing tests** in `tests/mkt_connect_test.php`, with `MKT_HTTP_FAKE` returning canned JSON by URL substring:
  - `test_oauth_start_needs_app_credentials`
  - `test_oauth_start_url_has_scopes_state_redirect`: the URL contains `pages_manage_posts`, `instagram_content_publish`, `redirect_uri=https%3A%2F%2Fthesunny.in%2Fapi%2Fmkt%2Foauth%2Fmeta%2Fcallback` and `state=`. The Google one contains `access_type=offline` and `youtube.upload`.
  - `test_oauth_callback_rejects_bad_state` covers: unknown state; wrong p; another session; expired (TS_NOW + 601); a reused state (2nd call fails). No HTTP call is made in any of these.
  - `test_meta_callback_stores_page_and_ig`: `mkt_conn('meta')['ids']['ig_id'] === '1789'`, `mkt_secret_get('meta_page_token') === 'PAGETOKEN'`, a `social_import` job is queued, and the JSON of `mkt_conn` contains no `PAGETOKEN`.
  - `test_google_callback_requires_refresh_token`
  - `test_connections_route_never_returns_secrets`: the response JSON contains none of the stored secret values.
  - `test_mkt_routes_require_admin` (existing) still passes with the new routes. Its count assertion is `>= 19`, so it is unchanged.
- [ ] **Step 2: Run** `sh tests/run.sh oauth_ ; sh tests/run.sh meta_callback ; sh tests/run.sh google_callback ; sh tests/run.sh connections_route`. Expected: FAIL.
- [ ] **Step 3: Implement** the functions and routes. The session id hash comes from the admin cookie the same way `current_admin()` reads it (look at `current_session` in `api/lib/auth.php` or `admin.php`).
- [ ] **Step 4: Run** the same filters plus `sh tests/run.sh mktadm`. Expected: PASS.
- [ ] **Step 5: Commit** `mkt: OAuth connect for Meta and Google`.

### Task 3: Publication rows: enqueue on approve, state rules, cancel, retry

**Files:**
- Create: `api/lib/mkt_publish.php`
- Modify: `api/lib/mkt_act.php` (approve branch + confirmation text)
- Test: `tests/mkt_publish_test.php`

**Interfaces:**
- Consumes: Task 1 tables. Phase 1 `act_do`, `job_add`, `mkt_tx`.
- Produces:
  - `const MKT_PUB_TARGETS = ['ig_post'=>'ig_image','ig_carousel'=>'ig_carousel','ig_reel'=>'ig_reel','ig_story'=>'ig_story','fb_post'=>'fb_photo','fb_reel'=>'fb_reel','fb_story'=>'fb_story','yt_short'=>'yt_upload','yt_video'=>'yt_upload'];`
  - `function pub_target_platform(string $target): string` returns `'meta'` for `ig_*`/`fb_*` and `'google'` for `yt_*`.
  - `pub_enqueue(int $version_id): int`. Called inside `act_do`'s transaction after the version is set approved. It inserts one row per piece (`INSERT OR IGNORE`). An unmapped format gets status `by_hand` with note "Post by hand: no API for this format". A mapped one gets `queued`, plus `job_add('publish', ['pub_id'=>id])`. Returns the queued count.
  - `pub_check(int $pub_id): ?string` returns null if the row may post, else the skip reason. Reasons: `'version not current'`, `'version not approved'`, `'campaign rejected'`, `'campaign cancelled'`, `'already posted'`, `'cancelled'`.
  - `pub_claim(int $pub_id): ?array`. In `BEGIN IMMEDIATE`, it runs `pub_check`. If there is a reason, it sets `skipped` + note and returns null. If the status is `queued`/`failed`, it sets `posting` and returns the row joined with piece (`format`, `caption`, `hashtags`, `cta`, `files_json`, `script_json`) and campaign (`media_key`, `name`).
  - `pub_done(int $pub_id, string $remote_id, string $permalink, string $note = ''): void` sets status `posted`.
  - `pub_fail(int $pub_id, string $err, bool $count_try = true, int $retry_in = 0): string` returns the new status. tries+1 if counted. When tries < 3 or the try is not counted, it sets `queued` and calls `job_add('publish', ..., now()+($retry_in ?: 60*tries))`; otherwise `failed`. The error goes through `mkt_redact`.
  - `pub_by_hand(int $pub_id, string $reason): void`
  - `pub_skip(int $pub_id, string $reason): void`
  - `pub_cancel(int $pub_id): array`: only `queued` rows can be cancelled.
  - `pub_retry(int $pub_id): array`: only `failed` rows. It resets tries to 0, sets `queued` and calls `job_add`.
  - `pub_campaign_final(int $campaign_id): bool`
  - `pub_rows(int $campaign_id): array` returns the rows with piece format, for the dashboard and the summary.
  - `act_do` approve confirmation texts become: mail `"Approved: $tag. Posting to your connected accounts now; you will get a mail with the links."`, page message `"Approved. Posting now: you will get a mail with the links."`.

- [ ] **Step 1: Failing tests** in `tests/mkt_publish_test.php`. Reuse the Phase 1 helpers for a sent version with pieces of formats ig_post, ig_reel, yt_short, fb_post plus one `banner`.
  - `test_pub_enqueue_on_mail_approve`: `act_do(approve token)` creates 4 `queued` rows, 1 `by_hand` and 4 publish jobs.
  - `test_pub_enqueue_on_dashboard_approve`: same via `mkt_decide`.
  - `test_pub_reject_or_changes_create_no_rows`
  - `test_pub_double_approve_is_idempotent`: call `pub_enqueue($vid)` again, then still 5 rows and 4 jobs.
  - `test_pub_claim_skips_when_campaign_rejected`: approve, set the campaign `rejected`, then `pub_claim` returns null with status `skipped` and note `campaign rejected`.
  - `test_pub_skips_when_newer_version_exists`: approve v1, insert v2 and set `current_version = 2`, then the claim of a v1 row gives `skipped` / `version not current`.
  - `test_pub_claim_never_reposts`: `pub_done`, then `pub_claim` returns null and the status stays `posted` (not `skipped`).
  - `test_pub_fail_retry_policy`: 3 counted failures give `failed`. A not-counted failure (rate limit) keeps `queued` with tries unchanged and a job `run_at = now()+3600` when `$retry_in = 3600`.
  - `test_pub_cancel_and_retry_rules`: `cancel` on a `posted` row fails and on a `queued` row succeeds. `retry` on a `queued` row fails and on a `failed` row succeeds.
  - `test_pub_campaign_final`: false while any row is queued or posting, true when all are terminal.
- [ ] **Step 2: Run** `sh tests/run.sh pub_`. Expected: FAIL.
- [ ] **Step 3: Implement.** `pub_enqueue` uses the same PDO inside the caller's open transaction. Do not BEGIN again.
- [ ] **Step 4: Run** `sh tests/run.sh pub_`, `sh tests/run.sh act` and `sh tests/run.sh mktadm`. Expected: PASS. Update the Phase 1 assertions on the old "Nothing is published in Phase 1" texts.
- [ ] **Step 5: Commit** `mkt: publication rows queued on approve`.

### Task 4: Media fit per target (worker)

**Files:**
- Create: `worker/lib/media_fit.php`
- Modify: `worker/Dockerfile` (add `poppler-utils` for Task 8 now, to avoid a second rebuild)
- Test: `tests/mkt_media_fit_test.php`, plus a container check in `worker/tests/render_test.php`

**Interfaces:**
- Consumes: Phase 1 `mkt_media_root()`, `mkt_run()` (MKT_RUN_FAKE hook), ffprobe at `getenv('MKT_FFPROBE') ?: 'ffprobe'`.
- Produces:
  - `const MKT_TARGET_SPECS`. For each target: `kind` (image|video), `ratio` [w,h] with tolerance 0.02, `max_s`, `min_s`, `max_bytes`.
    - `ig_image` 1:1 … 4:5 accepted, as is; jpg required.
    - `ig_carousel` slides 4:5 jpg.
    - `ig_story` 9:16 jpg or mp4 ≤60 s.
    - `ig_reel` 9:16 mp4 3–90 s.
    - `fb_photo` jpg/png.
    - `fb_reel` 9:16 mp4 3–90 s.
    - `fb_story` 9:16 jpg or mp4 ≤60 s.
    - `yt_upload` mp4. A Short is 9:16 ≤60 s; a video is 16:9.
    - All video: H.264 + AAC, yuv420p, ≤30 fps, ≤ 1 GB.
  - `media_probe(string $abs): array` returns `['w','h','dur','vcodec','acodec','pix','fps','bytes']`.
  - `media_fit(string $target, string $rel): string` returns the media-relative path of a compliant file. It is the same path if already OK; otherwise it creates `"<dir>/<name>.<target>.<ext>"`: PNG→JPG for IG, or a re-encode `-c:v libx264 -pix_fmt yuv420p -r 30 -c:a aac -b:a 128k -movflags +faststart`, with crop/pad to ratio. It throws `MediaException` with a human reason when the file cannot be fitted (e.g. too long).

- [ ] **Step 1: Failing tests** with MKT_RUN_FAKE returning canned ffprobe JSON:
  - `test_media_fit_keeps_compliant_file`: the returned path is unchanged and there was no ffmpeg call.
  - `test_media_fit_png_to_jpg_for_instagram`: the fake records an ffmpeg (or GD) conversion call and the returned path ends `.ig_image.jpg`.
  - `test_media_fit_reencodes_wrong_codec`: hevc input leads to an ffmpeg call containing `libx264` and `yuv420p`.
  - `test_media_fit_rejects_too_long_reel`: dur 120 for `ig_reel` throws `MediaException` with a message containing `90`.
- [ ] **Step 2: Run** `sh tests/run.sh media_fit`. Expected: FAIL.
- [ ] **Step 3: Implement.** Add `test_media_fit_real_reel` to `worker/tests/render_test.php`: render a 15 s reel as in the existing test, then `media_fit('ig_reel', …)` returns the same path. This proves Phase 1 output is compliant. The container test runs in Task 12.
- [ ] **Step 4: Run** `sh tests/run.sh media_fit`. Expected: PASS.
- [ ] **Step 5: Commit** `worker: fit media to each platform's spec`.

### Task 5: Meta publisher (Facebook Page + Instagram)

**Files:**
- Create: `worker/lib/pub_meta.php`
- Test: `tests/mkt_pub_meta_test.php`

**Interfaces:**
- Consumes: Task 1 `mkt_http`, `mkt_conn`, secrets. Task 3 `pub_*`. Task 4 `media_fit`. `MKT_MEDIA_URL`.
- Produces:
  - `meta_publish(array $row): array` returns `['remote_id'=>string,'permalink'=>string,'note'=>string]`. It throws:
    - `PubRateLimit` (carries `retry_in`);
    - `PubAuthError` (token expired or revoked: Graph error code 190, or 10/200-range permission errors on the token);
    - `PubUnsupported` (the endpoint is not available or not permitted for this format, which becomes `by_hand`);
    - `RuntimeException` (other).
  - Endpoints. Base is `https://graph.facebook.com/<graph_version>`. Public file URL = `MKT_MEDIA_URL . <media_key>/... relative path` (as Phase 1 builds them).
    - **fb_photo:** `POST /{page_id}/photos` with `url`, `caption` = caption + "\n\n" + hashtags, `published=true` → `id`/`post_id`. Permalink: `GET /{post_id}?fields=permalink_url`.
    - **fb_reel:**
      1. `POST /{page_id}/video_reels` `upload_phase=start` → `video_id`, `upload_url`.
      2. `POST {upload_url}` with headers `Authorization: OAuth <page token>` and `file_url: <public mp4 url>`.
      3. `POST /{page_id}/video_reels` `upload_phase=finish&video_id&video_state=PUBLISHED&description=…`.
      4. Permalink `https://www.facebook.com/reel/{video_id}`.
    - **fb_story:**
      - image: `POST /{page_id}/photos` `url, published=false` → `photo_id`, then `POST /{page_id}/photo_stories` `photo_id`.
      - video: `/{page_id}/video_stories` start / upload (file_url) / finish.
    - **ig_image / ig_reel / ig_story / ig_carousel:**
      1. Create the container on `POST /{ig_id}/media`:
         - image: `image_url, caption`
         - reel: `media_type=REELS, video_url, caption, share_to_feed=true`
         - story: `media_type=STORIES` + `image_url` or `video_url`
         - carousel: first a child per slide (`image_url, is_carousel_item=true`), then `media_type=CAROUSEL, children=<comma ids>, caption`
      2. Store the container id with `UPDATE publications SET container_id`.
      3. Poll `GET /{container}?fields=status_code` every 5 s up to 5 min (setting `ig_poll_max`) until `FINISHED`. `ERROR` means RuntimeException.
      4. `POST /{ig_id}/media_publish` `creation_id`.
      5. Permalink: `GET /{media_id}?fields=permalink`.
      - Before publishing, `GET /{ig_id}/content_publishing_limit?fields=quota_usage,config`. When `quota_usage >= config.quota_total`, throw `PubRateLimit(3600)`.
      - Resume: when the row already has a `container_id` and `remote_id` is empty, skip creation. Before calling `media_publish` on a retry, `GET /{ig_id}/media?fields=id,caption,timestamp&limit=5`. If an item has the same caption and a timestamp after `row.updated_at - 600`, treat it as published (no second post).
  - Page token from secret `meta_page_token`. Ids from `mkt_conn('meta')['ids']`.

- [ ] **Step 1: Failing tests**, all with `MKT_HTTP_FAKE` recording calls:
  - `test_meta_fb_photo_posts_once_and_returns_permalink`
  - `test_meta_fb_reel_three_phase_upload_uses_file_url_header`
  - `test_meta_ig_reel_container_poll_publish`: the fake returns IN_PROGRESS twice then FINISHED. The poll interval comes from setting `ig_poll_secs` (`0` in tests).
  - `test_meta_ig_carousel_children_then_parent`
  - `test_meta_ig_retry_reuses_container`: the row has container_id `C1`, so there is no new `/media` POST and the publish uses `creation_id=C1`.
  - `test_meta_ig_retry_detects_already_published`: the fake lists recent media with the same caption, so there is no `media_publish` call and the returned remote_id is that media id.
  - `test_meta_rate_limit_throws_retry`: quota full → `PubRateLimit` with `retry_in=3600`.
  - `test_meta_auth_error_code_190`: → `PubAuthError`.
  - `test_meta_unsupported_endpoint`: an error code for a missing permission or unsupported call on stories → `PubUnsupported`.
  - `test_meta_no_token_in_exceptions`: the exception message never contains the page token.
- [ ] **Step 2: Run** `sh tests/run.sh meta_`. Expected: FAIL.
- [ ] **Step 3: Implement.** Map Graph errors by `error.code` / `error_subcode`:
  - 190 → auth;
  - 4, 17, 32, 613, and 9 with subcode 2207042 → rate limit;
  - 10, 200–299 → unsupported when the token is otherwise valid, else auth;
  - else runtime.
  Keep the mapping in one function `meta_error_kind(array $err): string` with its own unit test `test_meta_error_kind_table`.
- [ ] **Step 4: Run** `sh tests/run.sh meta_`. Expected: PASS.
- [ ] **Step 5: Commit** `worker: Meta publisher (Facebook Page, Instagram)`.

### Task 6: YouTube publisher

**Files:**
- Create: `worker/lib/pub_youtube.php`
- Test: `tests/mkt_pub_youtube_test.php`

**Interfaces:**
- Consumes: Task 1, 3, 4.
- Produces:
  - `yt_access_token(): string`. It refreshes via `POST https://oauth2.googleapis.com/token` (grant_type=refresh_token) and caches in memory until expiry −60 s. `invalid_grant` → `PubAuthError`.
  - `yt_publish(array $row): array`. Same return and exceptions as `meta_publish`.
    - Title: the first line of the caption, ≤100 chars. A `yt_short` gets ` #Shorts` appended if absent.
    - Description: caption + hashtags + cta, ≤5000. Tags: hashtags without `#`, ≤15.
    - `privacyStatus` from setting `yt_privacy` (default `public`), `selfDeclaredMadeForKids=false`, category 28 (Science & Technology), editable via setting `yt_category`.
    - Resumable upload:
      1. `POST https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status` (JSON metadata; headers `X-Upload-Content-Type: video/mp4`, `X-Upload-Content-Length`) → `Location`.
      2. `PUT <Location>` with the file bytes. The body is the file contents read into memory; files are under 200 MB in practice. Store the Location URL in `container_id`, so a retry first sends `PUT <Location>` with `Content-Range: bytes */<size>` to ask the status, and a 200/201 means it is already uploaded.
    - Thumbnail when `files.yt_thumb` exists: `POST https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId=…`. A 403 is tolerated (the channel is not verified for custom thumbnails) and goes into the note.
    - Response `status.privacyStatus`: if it is `private` while `public` was asked, note `"YouTube kept this private until Google's audit; publish it in YouTube Studio"`.
    - Permalink: `https://youtu.be/<id>`, or `https://youtube.com/shorts/<id>` for shorts.
    - quotaExceeded → `PubRateLimit` until the next Pacific midnight (approximate with +6 h, re-checked).

- [ ] **Step 1: Failing tests**, all with a fake:
  - `test_yt_refresh_token_flow_and_cache`: 2 publishes give 1 token call.
  - `test_yt_short_title_gets_shorts_tag`
  - `test_yt_resumable_upload_stores_location_and_resumes`
  - `test_yt_private_forced_note`
  - `test_yt_thumbnail_403_tolerated`
  - `test_yt_invalid_grant_is_auth_error`
  - `test_yt_quota_exceeded_is_rate_limit`
  - `test_yt_no_token_in_exceptions`
- [ ] **Step 2: Run** `sh tests/run.sh yt_`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh yt_`. Expected: PASS.
- [ ] **Step 5: Commit** `worker: YouTube publisher`.

### Task 7: Publish job, summary and failure mails

**Files:**
- Modify: `worker/lib/dispatch.php` (job kinds `publish`, `social_import`, `mydata_pdf`, plus a weekly import schedule hook)
- Create: `worker/lib/pub_run.php`
- Modify: `api/lib/mkt_email.php`
- Test: `tests/mkt_pub_run_test.php`

**Interfaces:**
- Consumes: Tasks 3–6.
- Produces:
  - `pub_run(int $pub_id): void`.
    1. `pub_claim`. Null → return.
    2. Platform not connected → `pub_skip('not connected')`.
    3. `media_fit` for each file. A MediaException → `pub_fail(…, count_try: false)` then set `failed` with the reason.
    4. Call `meta_publish` or `yt_publish`.
    5. Map exceptions:
       - PubRateLimit → `pub_fail(err, false, retry_in)`;
       - PubAuthError → `pub_fail(err, true)` + `mkt_conn_note(p,false,err)` + reconnect mail (at most one per platform per IST day, setting `reconnect_mail:<p>` = date);
       - PubUnsupported → `pub_by_hand(reason)`;
       - other → `pub_fail(err)`.
    6. On success → `pub_done` + `mkt_conn_note(p, true)`.
    7. Finally `pub_after(campaign_id, pub_id)`.
  - `pub_after(int $campaign_id, int $pub_id): void`. If `pub_campaign_final` and `campaigns.publish_summary_at` IS NULL → `send_publish_summary`. If the summary was already sent and this row just became `posted` → `send_publish_late`.
  - `send_publish_summary(int $campaign_id): void`: subject `"AI Marketing Agent – Posted: <name> [MA-<cid>v<n>]"`. A text + HTML list of each row: target label, status, permalink, note. It ends with the "post by hand" items and their download links. It sets `publish_summary_at`.
  - `send_publish_late(int $pub_id): void`: subject `"AI Marketing Agent – Now posted: <name>"`.
  - `send_reconnect(string $p, string $err): void`: subject `"AI Marketing Agent – reconnect <Facebook/Instagram|YouTube> in Settings"`.
  - The worker's `publish` jobs run through `pub_run`, so the generic `mkt_run_job` 3-try logic must not double-count. A `publish` job always completes as `done` at the job level, because `pub_run` manages its own row retries by queueing new jobs.

- [ ] **Step 1: Failing tests**, with fake publishers via `MKT_HTTP_FAKE`:
  - `test_pub_run_posts_and_sends_one_summary`: 2 rows go to posted and exactly 1 summary mail lists both permalinks.
  - `test_pub_run_not_connected_skips`
  - `test_pub_run_auth_error_sends_one_reconnect_mail_per_day`: 2 failures on the same day give 1 mail.
  - `test_pub_run_unsupported_becomes_by_hand_and_summary_lists_it`
  - `test_pub_run_late_success_after_retry_sends_now_posted`
  - `test_publish_job_kind_dispatches`: `mkt_dispatch(['kind'=>'publish','payload'=>['pub_id'=>X]])` calls `pub_run`.
  - `test_unknown_job_still_throws`: from Phase 1, still true.
  - `test_no_publish_without_approve_grep`: a grep-style test that `graph.facebook.com` and `googleapis.com/upload` appear only in `worker/lib/pub_meta.php`, `worker/lib/pub_youtube.php`, `worker/lib/social_import.php` and `api/lib/mkt_connect.php`. It replaces the Phase 1 "no publish host" grep test; update that test.
- [ ] **Step 2: Run** `sh tests/run.sh pub_run ; sh tests/run.sh publish_job ; sh tests/run.sh no_publish`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same filters, then `sh tests/run.sh mkt`. Expected: PASS.
- [ ] **Step 5: Commit** `worker: publish job, summary and reconnect mails`.

### Task 8: My Data (notes, private images, PDFs)

**Files:**
- Create: `api/lib/mkt_mydata.php`
- Modify: `api/lib/mkt_admin.php` (routes)
- Modify: `worker/lib/render.php` (accept `mydata:<id>` visuals)
- Modify: `deploy/nginx.conf` and `deploy/thesunny.conf` (12 MB body for `/api/mkt/mydata-upload`; PHP_VALUE 10M/12M)
- Test: `tests/mkt_mydata_test.php`

**Interfaces:**
- Produces:
  - Routes (admin):
    - GET `/api/mkt/mydata` → `{notes:[...], files:[...]}`
    - POST `/api/mkt/mydata-note` `{id?, title, body, valid_until?: 'YYYY-MM-DD'|null, active}`
    - POST `/api/mkt/mydata-note-delete` `{id}`
    - POST `/api/mkt/mydata-upload` (multipart `file`)
    - POST `/api/mkt/mydata-file-delete` `{id}`
  - `mydata_root(): string` = `getenv('TS_MKT_MYDATA') ?: '/var/www/data/mydata'`, created 0750.
  - Note limits: title ≤120, body ≤4000. `valid_until` is stored as 23:59:59 IST of that date.
  - Saving a note upserts `kb_pages` url `manual:note:<id>` with source `manual`. A deleted, inactive or expired note is removed from `kb_pages` (on save, and by `mydata_expire()` called from `kb_refresh` nightly).
  - Upload: the MIME is sniffed with finfo (jpeg/png/webp/pdf only). Size ≤10 MB, stored as `<random32>.<ext>`.
    - An image becomes a `mydata_files` row kind `image`.
    - A PDF becomes kind `pdf` with `text_status='queued'` and a `mydata_pdf` job `{file_id}`.
  - Worker `mydata_pdf(int $file_id)` runs `pdftotext -layout -l 30 <file> -` via `mkt_run`, caps at 100k chars, and upserts `kb_pages` url `manual:pdf:<id>` (title = file name, source `manual`). It sets `text_status` to `done`/`failed`.
  - Visuals: `mkt_context` lists `VISUALS: mydata:<id> — <name>` for images. In `render_bg`, `mydata:<id>` copies the private file into the campaign media folder (`<media_key>/v<n>/.src/`) and uses it. A deleted file falls back to an AI background, logged.

- [ ] **Step 1: Failing tests:**
  - `test_mydata_note_crud_and_kb_manual`
  - `test_mydata_expired_note_removed_from_kb`
  - `test_mydata_upload_rejects_other_types_and_size`
  - `test_mydata_files_stored_outside_media` (the path does not start with the media root)
  - `test_mydata_pdf_job_indexes_text` (MKT_RUN_FAKE returns text)
  - `test_mydata_image_copied_into_campaign` (delete the source after rendering; the campaign copy still exists)
  - `test_mydata_routes_require_admin` (covered by the existing route test; check the count)
- [ ] **Step 2: Run** `sh tests/run.sh mydata`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `sh tests/run.sh mydata ; sh tests/run.sh mktadm`. Expected: PASS.
- [ ] **Step 5: Commit** `mkt: My Data notes, private images and PDFs`.

### Task 9: Old-posts import (style source)

**Files:**
- Create: `worker/lib/social_import.php`
- Modify: `worker/lib/dispatch.php` (schedule hook: `mkt_social_schedule()` queues `social_import` for each connected platform every Monday from 03:00 IST, setting `social_import_week`)
- Test: `tests/mkt_social_import_test.php`

**Interfaces:**
- Produces:
  - `social_import(string $p): int`, the number of upserted posts.
    - `meta`:
      - FB `GET /{page_id}/posts?fields=id,message,created_time,permalink_url,reactions.summary(true).limit(0),comments.summary(true).limit(0)&limit=100`
      - IG `GET /{ig_id}/media?fields=id,caption,media_type,timestamp,permalink,like_count,comments_count&limit=100`
    - `google`: the channel's uploads playlist (`channels?part=contentDetails&mine=true`) → `playlistItems?part=contentDetails&maxResults=50` (2 pages) → `videos?part=snippet,statistics&id=…`.
    - Upsert into `social_posts` with `platform` in `facebook|instagram|youtube` and hashtags extracted.
    - Score = (likes + 2·comments + views/100) ÷ that platform's median of the same, recomputed after each import.
  - `mkt_mask_facts(string $s): string` replaces digits-with-units, ₹/Rs/INR amounts, percentages, dates and the words `off|discount|offer|free|sale|cashback|deal` (case-insensitive) with `▢`. Hashtags stay.
  - `social_style_block(int $n = 8): string` returns the top posts per platform (by score, last 365 days), masked: `"- [instagram] <masked caption ≤300>  #tags"`. Then `"RECENT TOPICS (do not repeat): …"` from the last 30 days' masked first lines.

- [ ] **Step 1: Failing tests:**
  - `test_social_import_meta_upserts_and_scores` (fake responses for FB and IG; re-import does not duplicate)
  - `test_social_import_youtube_pages_through_uploads`
  - `test_mask_facts_hides_prices_and_offers`: `"Flat 20% off, ₹999 only till 31 Dec! #GST"` becomes a string with no `20`, `999`, `31`, `off` (case-insensitive) and still `#GST`.
  - `test_style_block_ranks_within_platform`
  - `test_social_schedule_weekly_once`
- [ ] **Step 2: Run** `sh tests/run.sh social_import ; sh tests/run.sh mask_facts ; sh tests/run.sh style_block ; sh tests/run.sh social_schedule`. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the same filters. Expected: PASS.
- [ ] **Step 5: Commit** `worker: import old social posts as a style source`.

### Task 10: Planning with selectable sources, fact rule, "check this" flags

**Files:**
- Modify: `api/lib/mkt_plan.php` (brief schema `sources`, `mkt_context` split, system prompt, number check)
- Modify: `api/lib/mkt_email.php` (approval mail: sources line + flags)
- Modify: `api/lib/mkt_admin.php` (settings defaults `src_site`, `src_social`, `src_manual` = `'1'`; campaign view returns flags + sources)
- Modify: `api/lib/mkt_db.php` (column `pieces.flags_json TEXT NOT NULL DEFAULT '[]'`)
- Test: `tests/mkt_sources_test.php`

**Interfaces:**
- Consumes: Task 8 (`kb_pages` source manual, `mydata` visuals) and Task 9 (`social_style_block`, `mkt_mask_facts`).
- Produces:
  - Brief schema: adds `sources: array of enum site|social|manual`. `make_brief` intersects the AI's answer with the enabled settings. If the result is empty, it falls back to the enabled settings. If those are empty too, it uses `['site']`.
  - `mkt_context(string $search, ?int $exclude, array $sources)`:
    - **FACTS:** `kb_search` restricted to `source IN ('site','app')` when `site` is selected, plus `source = 'manual'` when `manual` is selected. The manual notes come from active, unexpired notes only.
    - **STYLE:** `social_style_block()` only when `social` is selected.
    - The section headers are exactly `FACTS (the only source of facts):` and `STYLE (old posts: tone, hashtags, what worked — never facts; ▢ marks hidden numbers/offers):`.
    - `kb_search` gains an optional `array $sources` filter.
  - The system prompt adds one rule line: `"Prices, offers, discounts, dates, features and certifications may come only from FACTS. Never take them from STYLE."`
  - `mkt_fact_flags(string $text, string $facts): array` returns the numbers / ₹ amounts / % in `$text` (normalised, e.g. `₹999`, `20%`, `2026`) that do not occur in `$facts`. Called after `plan_campaign` and `revise` for each piece (caption + hashtags + cta + on-screen texts). Stored in `pieces.flags_json`.
  - Approval mail: under the title, `Sources: website, old posts (style), my data`, using only those selected. Under each piece with flags: `⚠ Check this: ₹999, 20% (not found in your website or My Data)`. The dashboard shows the same (Task 11).

- [ ] **Step 1: Failing tests:**
  - `test_sources_default_all_and_brief_narrowing`: settings all on and AI brief sources `['manual']` give a stored brief with `['manual']`. With `src_manual=0`, the AI's `['manual']` falls back to `['site','social']`.
  - `test_context_facts_and_style_split` (with social posts present, the STYLE header appears only when `social` is selected; a manual note appears under FACTS only when `manual` is selected)
  - `test_context_excludes_expired_note`
  - `test_style_never_shows_unmasked_price` (a social post caption with `₹999` does not appear in the context as `999`)
  - `test_fact_flags_detects_unknown_numbers`: text `"Only ₹999, 20% off in 2026"` with facts containing `2026` gives `['₹999','20%']`.
  - `test_approval_mail_shows_sources_and_flags`
- [ ] **Step 2: Run** `sh tests/run.sh sources_ ; sh tests/run.sh context_ ; sh tests/run.sh style_never ; sh tests/run.sh fact_flags ; sh tests/run.sh approval_mail_shows`. Expected: FAIL.
- [ ] **Step 3: Implement.** Keep the Phase 1 `mkt_context` callers working by giving `$sources` the default `['site','manual']`.
- [ ] **Step 4: Run** the same filters, then `sh tests/run.sh mkt`. Expected: PASS.
- [ ] **Step 5: Commit** `mkt: selectable sources, fact rule, check-this flags`.

### Task 11: Dashboard UI

**Files:**
- Modify: `site/js/mkt.js`
- Modify: `build.js` (mkt.js cache-buster `?v=' + V + '.2'`)
- Modify: `api/lib/mkt_admin.php` (overview `posted_month`; campaign view includes `pub_rows` and `flags`; routes `pub-retry`, `pub-cancel`)
- Test: `tests/mkt_admin_test.php`, `tests/site.test.js`

**Interfaces:**
- Consumes: Tasks 2, 3, 8, 10 routes and data.
- Produces (UI):
  - **Settings → "Connections" card**, above the API keys:
    - Meta App ID (text), App Secret (write-only), "Connect Facebook / Instagram" button (`location.href='/api/mkt/oauth/meta/start'`).
    - Status "Connected: Page X · @ig_user · last post ok <time> / last error <text>", Disconnect.
    - A Page dropdown when `ids.pages.length > 1`, which saves `meta_page_choice`.
    - The same for Google: client id, client secret, "Connect YouTube", channel title.
    - The redirect URLs are shown read-only with a Copy button.
    - A help line: "YouTube: set the OAuth consent screen to 'In production', otherwise the connection stops after 7 days."
  - **Settings → "Content sources"**: 3 checkboxes (Website, Old posts – style only, My Data).
  - **"My Data" tab** (between "Website Data" and "Music"):
    - notes table (title, valid until, active, Edit, Delete) plus an add/edit form;
    - files table (name, kind, text status, Delete) plus an upload input (accept `image/jpeg,image/png,image/webp,application/pdf`).
  - **Campaign view:**
    - per piece, a "Posting" line: status chip, permalink link, note, a Retry button (failed rows) and Cancel (queued rows);
    - `by_hand` rows show "Post by hand" with Download and "Copy caption";
    - flags show as a yellow "Check this: …" line.
  - **Overview:** an item "Posted this month".
  - The Overview text `'Nothing is published in Phase 1…'` is replaced by `'Approved content is posted automatically to your connected accounts.'`.
  - After the OAuth redirect (`#settings?connected=meta`), open the Settings tab and show "Facebook / Instagram connected", or the error text.

- [ ] **Step 1: Failing tests:**
  - PHP: `test_mktadm_overview_has_posted_month`, `test_mktadm_campaign_includes_publications_and_flags`, `test_mktadm_pub_retry_cancel_routes`.
  - Node (`tests/site.test.js`): `marketing-agent page loads mkt.js v18.2`; mkt.js contains `oauth/meta/start`, `oauth/google/start`, `mydata-upload`, `pub-retry`, `Check this`.
- [ ] **Step 2: Run** `sh tests/run.sh mktadm ; node --test tests/site.test.js`. Expected: FAIL on the new ones.
- [ ] **Step 3: Implement.** Run `node build.js` to regenerate `site/marketing-agent/index.html`.
- [ ] **Step 4: Run** `sh tests/run.sh mktadm ; node --test tests/*.test.js`. Expected: PASS.
- [ ] **Step 5: Commit** `mkt: dashboard connections, My Data, posting status`.

### Task 12: Deploy, owner setup, live E2E (stop point: needs owner OK for server changes)

**Files:**
- Create: `deploy/mkt/PHASE2-SETUP.md` (owner guide in simple Hinglish, step by step: Meta App, Instagram Business link check, Google Cloud OAuth "In production", redirect URLs)
- Modify: `deploy/mkt/README.md`

**Steps:**
- [ ] **Step 1:** Run the full suites: `sh tests/run.sh` and `node --test tests/*.test.js`. Expected: all pass (except the known flaky sso test).
- [ ] **Step 2: Ask the owner for OK.** Then do the server work:
  - a rollback tarball `/root/thesunny-<date>-mkt2.tgz`;
  - rsync `api/` and `www/`;
  - `mkt-src` and the `worker` rebuild (poppler-utils);
  - copy `deploy/nginx.conf` with `cp` (not install), then `nginx -t` and `docker restart thesunny-web`;
  - Mailcow `thesunny.conf`: the mydata-upload body size, then `nginx -t` + reload;
  - restart the worker.
  - Run `worker/tests/render_test.php` in the container, including `test_media_fit_real_reel`.
- [ ] **Step 3:** The owner follows PHASE2-SETUP.md, enters the credentials in Settings, and presses Connect for Meta and Google. Check `/api/mkt/connections` and that the `social_import` jobs succeed.
- [ ] **Step 4: Live E2E.**
  - The owner sends the command "1 Instagram post, 1 Facebook post, 1 YouTube Short about HRMS".
  - The approval mail shows the sources line. The owner presses APPROVE.
  - Expect posts on IG, FB and YouTube (the YouTube one may be private), and exactly one "Posted" summary mail with 3 links.
  - Confirm that the dashboard shows posted rows with links. The owner deletes the test posts if wanted.
- [ ] **Step 5:** Merge to master, update memory, and report to the owner.
