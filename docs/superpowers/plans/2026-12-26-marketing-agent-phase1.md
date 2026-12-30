# Sunny AI Marketing Agent — Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The owner emails marketing-agent@thesunny.in. The agent builds a campaign (captions, posters, videos) from thesunny.in facts and mails it for approval. Approve, request changes or reject work by secure link and on a dashboard. Nothing is published.

**Architecture:** The web side is new `api/lib/mkt_*.php` files in the existing PHP/SQLite API, with their own DB file `marketing.sqlite`. Heavy work runs in a new worker container `thesunny-mkt` (`worker/`), which polls IMAP, runs a job queue, calls the AI APIs, renders posters with headless Chromium and builds videos with FFmpeg. Both sides share the `mkt_*` libs.

**Tech Stack:**
- PHP 8.3, SQLite (+ FTS5).
- anthropic-ai/sdk (PHP) and webklex/php-imap in the worker only.
- chromium, ffmpeg + libass, Noto fonts (incl. Devanagari).
- OpenAI gpt-image-1 / gpt-4o-mini-tts or Gemini image/TTS.
- Vanilla JS dashboard built by build.js.

**Spec:** `docs/superpowers/specs/2026-12-26-marketing-agent-design.md`

## Global Constraints
- Approval email subject: `AI Marketing Agent – Content Ready for Approval [MA-<campaign id>v<version n>]`.
- Agent mailbox / From: `marketing-agent@thesunny.in`, display name `Sunny AI Marketing Agent`.
- Brand colours: navy `#0B1B3F`, electric blue `#1E6BFF`, purple `#7C5CFF`.
- Formats (exact strings): `fb_post, ig_post, ig_carousel, ig_reel, ig_story, fb_reel, fb_story, yt_short, yt_video`.
- Sizes: post 1080×1080, carousel slide 1080×1350, story/reel/short 1080×1920, yt_video 1920×1080, YouTube thumbnail 1280×720.
- Video lengths 15 / 30 / 60 s only.
- Limits:
  - 20 pieces and 6 videos per campaign;
  - 10 accepted command mails per day;
  - token lifetime 7 days (604800 s);
  - job tries 3 (first run + 2 retries).
- Budget cap setting `budget_inr_month`, default `3000`, converted at setting `usd_inr` (default `85`).
- Default models:
  - text: `claude-opus-5-5` with `fallbacks: 'default'` + beta `server-side-fallback-2026-07-01`, effort `medium`;
  - images: `gpt-image-1`;
  - voice: `gpt-4o-mini-tts`.
- No code path may call any social-media API. Phase 1 has no publish function.
- Secrets never in git, the web root, logs or mail. Keys are AES-256-GCM in `marketing.sqlite`, using the key file given by env `TS_MKT_KEY` (default `/var/www/secret/mkt.key`).
- `marketing.sqlite` path: env `TS_MKT_DB`, default `/var/www/data/marketing.sqlite`. Media root: env `TS_MKT_MEDIA`, default `/var/www/mkt-media`. Public URL `https://thesunny.in/mkt-media/`.
- Timezone Asia/Kolkata. Every new lib uses `now()` so tests can pin time.

## Review Focus
1. **The owner replies "ok / approved / theek hai" to the approval mail.** A reply must never approve. If the reply's intent is approval, the agent answers "Please press APPROVE in the mail or the dashboard" and makes no revision. Test in Task 6.
2. **A Gmail or Outlook reply quotes the whole approval mail below the new text.** Only the new text, above the quote marker, becomes change instructions. Test in Task 3.
3. **A Hindi command with a MIME-encoded Devanagari subject and body** gives a brief with `language: "hi"`, and the posters show correct Devanagari (not boxes). Tests in Tasks 3 and 9.
4. **A token link opened after the campaign was already decided or replaced by a newer version** shows a friendly "already approved / replaced by v3" page, changes nothing, and returns HTTP 200 (not an error page). Test in Task 7.
5. **A command mail with attachments, or a second command while the first campaign is still pending.** Attachments are ignored and the approval mail says so. Each command becomes its own campaign, and pending ones never block each other. Tests in Task 3.

---

### Task 1: marketing DB, settings, encrypted secrets, activity log

**Files:**
- Create: `api/lib/mkt_db.php`
- Modify: `tests/helpers.php` (reset `TS_MKT_PDO`; set `TS_MKT_DB=:memory:` and a temp `TS_MKT_KEY` file per test)
- Test: `tests/mkt_db_test.php`

**Interfaces:**
- Produces:
  - `mkt_db(): PDO`
  - `mkt_migrate(PDO $db): void` (called by `mkt_db()` on open)
  - `mkt_setting(string $k, ?string $default = null): ?string`
  - `mkt_setting_set(string $k, string $v): void`
  - `mkt_secret_set(string $k, string $plain): void`
  - `mkt_secret_get(string $k): string` (returns '' if unset)
  - `mkt_secret_isset(string $k): bool`
  - `mkt_event(string $kind, string $text, ?int $campaign_id = null): void`
- Tables (exact names): `mails, campaigns, versions, pieces, act_tokens, jobs, kb_pages, kb_fts (FTS5: url, title, text), assets, ai_calls, settings, events`. Column lists are in the spec's "Main tables". In addition:
  - `versions.message_id TEXT` (the Message-ID of the approval mail sent);
  - `pieces.touched INTEGER DEFAULT 1`;
  - `mails.kind TEXT CHECK (kind IN ('command','reply','ignored'))`.

- [ ] **Step 1:** Write the tests:
  - `test_mkt_schema_has_all_tables`: every table name above is present in `sqlite_master`.
  - `test_mkt_secret_roundtrip_and_ciphertext`: `mkt_secret_set('anthropic_key','sk-ant-123')`, then `mkt_secret_get` returns it, and the raw `settings` value does not contain `sk-ant-123`.
  - `test_mkt_secret_missing_keyfile_throws`: with `TS_MKT_KEY` pointing to a missing file, it throws a `RuntimeException`.
  - `test_mkt_event_logged`.
- [ ] **Step 2:** Run `sh tests/run.sh mkt_db`. Expected: FAIL (undefined function).
- [ ] **Step 3:** Implement `mkt_db.php`. Cipher text format: `base64(iv(12) . tag(16) . ct)` via `openssl_encrypt('aes-256-gcm')`. The key is `hash('sha256', file contents, true)`. Use WAL and `busy_timeout 5000` as `db()` does.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: all old tests and the new ones PASS.
- [ ] **Step 5:** Commit `mkt: marketing db, settings, secrets`.

### Task 2: job queue

**Files:**
- Create: `api/lib/mkt_jobs.php`
- Test: `tests/mkt_jobs_test.php`

**Interfaces:**
- Produces:
  - `job_add(string $type, array $payload, int $run_at = 0): int`
  - `job_claim(): ?array` (oldest queued job with `run_at <= now()`; sets running; payload decoded)
  - `job_done(int $id): void`
  - `job_fail(int $id, string $err): void`
  - `job_retry(int $id): void` (dashboard "retry": back to queued, tries 0)
- `job_fail` behaviour: below 3 tries → queued again with `run_at = now() + 60 * tries`. At 3 → `failed`, and it adds one `notify_fail` job `{job_id, err}`, but never for a failing `notify_fail` job.

- [ ] **Step 1:** Write the tests:
  - `test_job_claim_order_and_run_at`: a future job is not claimed.
  - `test_job_fail_retries_then_fails_and_notifies_once`: three fails → status failed, exactly 1 `notify_fail` job.
  - `test_notify_fail_failure_does_not_loop`.
  - `test_running_job_not_claimed_twice`.
- [ ] **Step 2:** Run `sh tests/run.sh mkt_jobs`. Expected: FAIL.
- [ ] **Step 3:** Implement. Claim with `UPDATE … WHERE id = (SELECT …) AND status='queued' RETURNING *` (SQLite ≥3.35).
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 3: mail ingest — sender check, command vs reply, quote stripping

**Files:**
- Create: `api/lib/mkt_mail.php`
- Test: `tests/mkt_mail_test.php`

**Interfaces:**
- Consumes: `mkt_db`, `job_add`, `mkt_setting('owner_emails')` (comma list, lower-cased).
- Produces:
  - `mkt_sender_ok(string $from, array $headers): array` → `['ok'=>bool,'reason'=>string]`. `$headers` maps lower-case name to an array of values.
  - `mkt_strip_quote(string $text): string`
  - `mkt_ingest(array $m): array` → `['kind'=>'command'|'reply'|'ignored','mail_id'=>int,'reason'=>string]`.
    - `$m = ['message_id','from','subject','text','html','headers','in_reply_to','attachments'=>int count]`.
    - A command adds job `make_brief {mail_id}`.
    - A reply adds job `reply {mail_id, version_id}`.
    - Ignored mails add no job and send no mail.
- Sender check: ok only if `$from` is in the allow-list **and** an `Authentication-Results` header has `dmarc=pass`, or (`dkim=pass` with `header.d` equal to the From domain). If not, it accepts `X-Spamd-Result` containing `DMARC_POLICY_ALLOW`. Reasons: `not_owner`, `no_auth`, `ok`.
- Reply match: subject `[MA-(\d+)v(\d+)]`, or `in_reply_to` equal to `versions.message_id`. A reply to a non-current version is still a reply; Task 6 decides what to do with it.
- Command mail limits:
  - Duplicate `message_id` → ignored `duplicate`.
  - More than 10 commands per rolling 24 h → ignored `rate`, plus one event.
  - `attachments` count is stored in `mails.attachments_ignored`.
- `mkt_strip_quote`: cut at the first line matching `^On .+wrote:$`, `^\d{1,2} .+ को .+ ने लिखा:` (Gmail Hindi), `^-----Original Message-----`, `^From: .+$` after a blank line, or the first run of lines starting with `>`.

- [ ] **Step 1:** Write the tests:
  - `test_forged_owner_without_auth_ignored` (reason `no_auth`, 0 jobs, 0 `TS_MAIL_FAKE` mails).
  - `test_stranger_with_dmarc_pass_ignored` (`not_owner`).
  - `test_owner_with_dmarc_pass_is_command`.
  - `test_owner_with_rspamd_header_ok`.
  - `test_duplicate_message_id_ignored`.
  - `test_eleventh_command_in_a_day_ignored`.
  - `test_reply_by_subject_tag_and_by_in_reply_to`.
  - `test_strip_quote_gmail_en_hi_outlook_and_gt` (four samples; each keeps only the top text).
  - `test_hindi_encoded_subject_kept` (subject `=?UTF-8?B?…?=` decoded by the caller is stored as Devanagari).
  - `test_attachments_counted_and_second_command_independent` (two commands → two `make_brief` jobs).
- [ ] **Step 2:** Run `sh tests/run.sh mkt_mail`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 4: website knowledge base

**Files:**
- Create: `api/lib/mkt_kb.php`
- Test: `tests/mkt_kb_test.php`

**Interfaces:**
- Produces:
  - `kb_html_text(string $html): array` → `['title'=>string,'text'=>string,'images'=>string[]]`. Drops script, style, nav, header and footer; collapses whitespace.
  - `kb_upsert(string $url, string $title, string $text, array $images = []): bool` (false when the hash is unchanged)
  - `kb_from_app(PDO $app): int` (indexes published projects as `https://thesunny.in/p/<slug>` and active plans with their price in rupees as `https://thesunny.in/plans#<id>`; returns the row count)
  - `kb_sitemap_urls(string $xml): array`
  - `kb_search(string $q, int $n = 8): array` (rows `url,title,snippet(≤1200 chars)`; FTS5 `bm25`; tokens `OR`-joined and quoted)
  - `kb_refresh(callable $fetch): array` → `['changed'=>int,'total'=>int]`. `$fetch(url): ?string`. Only `https://thesunny.in/` URLs are fetched.
- [ ] **Step 1:** Write the tests:
  - `test_html_text_strips_chrome`.
  - `test_upsert_skips_unchanged`.
  - `test_from_app_indexes_projects_and_plans` (use `fresh_db()`'s seeded projects/plans; price text `₹`).
  - `test_search_finds_gst`.
  - `test_refresh_ignores_foreign_urls` (a sitemap with an `https://evil.com/x` entry → not fetched).
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: PASS (if the local PHP lacks FTS5, the test prints SKIP and the server check in Task 10 covers it).
- [ ] **Step 5:** Commit.

### Task 5: AI gateway, cost log, budget cap

**Files:**
- Create: `api/lib/mkt_ai.php` (provider-neutral, fakeable)
- Create: `worker/lib/providers.php` (real Claude via SDK, Gemini/OpenAI via curl; ported from an earlier internal marketing app, functions `claude_json`, `gemini_json`, `ai_background`, `ai_voice`)
- Test: `tests/mkt_ai_test.php`

**Interfaces:**
- Produces:
  - `ai_json(string $task, string $system, string $prompt, array $schema, ?int $campaign_id = null): array`
  - `ai_image(string $prompt, string $size, ?int $campaign_id = null): string` (PNG bytes)
  - `ai_voice(string $text, string $lang, ?int $campaign_id = null): string` (mp3/wav bytes + extension via `ai_voice_ext()`)
  - `ai_cost_log(string $task, string $provider, string $model, int $in, int $out, float $usd, bool $ok, string $err = '', ?int $cid = null): void`
  - `budget_left_usd(): float` (this calendar month in IST)
  - `budget_check(float $estimate_usd): void` (throws `BudgetException`)
- Dispatch:
  - If `$GLOBALS['MKT_AI_FAKE']` is a callable `fn(string $kind, array $args)`, it is used.
  - Otherwise the `provider_*` functions in `worker/lib/providers.php` are used.
  - If neither exists (web container), it throws `RuntimeException('AI runs in the worker only')`.
- Every call checks `budget_check` with a per-kind estimate: json 0.30, image 0.05, voice 0.02 USD.

- [ ] **Step 1:** Write the tests:
  - `test_fake_ai_used_and_logged`.
  - `test_budget_blocks_when_spent` (log 35 USD, cap 3000 INR at 85 → `BudgetException`).
  - `test_web_side_refuses_real_ai`.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement `mkt_ai.php`. Port providers: Claude system prompt as a cached block, `outputConfig: ['effort'=>…, 'format'=>['type'=>'json_schema','schema'=>$schema]]`, `fallbacks: 'default'`, `betas: ['server-side-fallback-2026-07-01']`. Check `stopReason === 'refusal'` before reading content. Cost from the usage tokens × price table.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 6: brief, campaign plan, revision, reply handling

**Files:**
- Create: `api/lib/mkt_plan.php`
- Test: `tests/mkt_plan_test.php`

**Interfaces:**
- Consumes: `ai_json`, `kb_search`, `job_add`, `mkt_event`.
- Produces:
  - `mkt_system_prompt(): string`. Brand rules:
    - facts only from the KNOWLEDGE block;
    - no invented prices, offers, specs, clients, testimonials or certificates;
    - an offer only if the mail states it, word for word;
    - write in the brief's language;
    - each platform written differently;
    - CTA to thesunny.in / 90-day free trial.
  - `brief_schema(): array`, `campaign_schema(): array`, `revision_schema(): array`, `reply_intent_schema(): array` (JSON Schemas, `additionalProperties:false`).
  - `make_brief(int $mail_id): ?int`. It creates a campaign + version 1 and returns the version id. If the AI says `needs_clarification`, it mails the question from the agent address and returns null.
  - `plan_campaign(int $version_id): int` (inserts pieces; returns their count; adds a `render_piece {piece_id}` job for each piece)
  - `handle_reply(int $mail_id, int $version_id): string` → `'revise'|'approval_hint'|'stale'`.
    - The intent comes from `reply_intent_schema` (`change|approve|reject|other`).
    - approve or reject → the hint mail "please press APPROVE / REJECT in the mail or the dashboard" (`'approval_hint'`).
    - change on the current version → `revise`.
    - non-current version → a mail "this was replaced by v<n>" (`'stale'`).
  - `revise(int $version_id, string $note): int`. It creates version n+1, copies the pieces, and marks the pieces the AI lists as `touched=1` with new text. Others get `touched=0` and keep their files. It adds `render_piece` jobs for touched pieces only and returns the new version id.
  - `version_ready(int $version_id): bool` (all pieces rendered → caller adds `send_approval`)
- Limits are applied after the AI call: at most 20 pieces and at most 6 video formats (extra ones dropped + event). Formats are restricted to the Global list. Video length is snapped to 15/30/60.
- The prompt includes the last 30 days of the agent's own captions under "DO NOT REPEAT".

- [ ] **Step 1:** Write the tests (fake AI returns canned JSON):
  - `test_brief_creates_campaign_v1_with_language_hi`.
  - `test_vague_mail_sends_clarification_no_campaign`.
  - `test_plan_caps_20_pieces_6_videos_and_snaps_length`.
  - `test_unknown_format_dropped`.
  - `test_prompt_contains_knowledge_and_recent_captions`.
  - `test_reply_ok_never_approves` (status stays pending, a hint mail is sent, no revise job).
  - `test_reply_change_creates_v2_touching_only_listed_pieces`.
  - `test_reply_to_old_version_is_stale`.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 7: approval tokens and the act page

**Files:**
- Create: `api/lib/mkt_act.php`
- Modify: `api/lib/router.php` (add `GET /api/mkt/act`, `POST /api/mkt/act`)
- Create: `site/marketing-agent/act.html` via build.js (page `marketing-agent/act`; JS `site/js/mkt-act.js` reads `?t=`, shows the description, has a confirm button and a note box for changes/reject)
- Test: `tests/mkt_act_test.php`

**Interfaces:**
- Produces:
  - `act_issue(int $version_id): array` → `['approve'=>tok,'changes'=>tok,'reject'=>tok]` (32-byte url-safe random; sha256 stored; expires now+604800; issuing kills older tokens of the same campaign)
  - `act_describe(string $tok): array` → `['ok'=>true,'action','campaign','version','state'=>'ready'|'used'|'expired'|'replaced'|'decided','message']`. It is read-only and never 4xx for a known or unknown token: unknown → state `invalid`, HTTP 200.
  - `act_do(string $tok, string $note): array`:
    - approve → version and campaign `approved`;
    - changes → `revise` job with the note (note required, 3–2000 chars);
    - reject → `rejected` with the reason (optional).
    It marks all of the version's tokens used, writes `audit('mkt-mail', 'mkt-<action>', "version=<id>")`, and mails a confirmation. Rate limit: 20 POSTs per IP per hour.
- [ ] **Step 1:** Write the tests:
  - `test_get_describe_changes_nothing` (same DB row hash before and after).
  - `test_approve_once_then_used`.
  - `test_expired_after_7_days`.
  - `test_new_version_replaces_old_tokens` (state `replaced`, message names v2).
  - `test_decided_campaign_shows_decided_200`.
  - `test_changes_requires_note_and_queues_revise`.
  - `test_reject_records_reason`.
  - `test_unknown_token_invalid_200`.
  - `test_act_audited`.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement, plus the page and JS. Keep the act page minimal: no login needed, no data beyond the campaign name, version, piece count and the action.
- [ ] **Step 4:** Run `sh tests/run.sh` and `node --test tests/*.test.js`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 8: HTML mail and the approval / notice emails

**Files:**
- Modify: `api/lib/mailer.php` (add `mail_send_html(string $to, string $subject, string $html, string $text, array $opt = []): ?string`, which returns the Message-ID or null. `$opt` keys: `from`, `from_name`, `in_reply_to`, `reply_to`. It sends multipart/alternative and reuses `smtp_send` + the `TS_MAIL_FAKE` hook, where the fake entry also carries html.)
- Create: `api/lib/mkt_email.php`
- Test: `tests/mkt_email_test.php`

**Interfaces:**
- Produces:
  - `send_approval(int $version_id): void` (calls `act_issue`, builds the mail, stores the Message-ID in `versions.message_id`, sets the version `sent`)
  - `send_notice(string $subject, string $text, ?int $campaign_id = null): void` (owner notices: clarification, budget, failure, approved / rejected confirmations, approval hint)
- Approval mail body, in order:
  - campaign name, objective, audience, platforms, version n and what changed (for v2+);
  - "Attachments in your mail were not used" when `attachments_ignored > 0`;
  - one block per piece: platform label, format, thumbnail `<img>` from `/mkt-media/…`, caption (HTML-escaped, line breaks kept), hashtags, suggested date and time in IST, and "Watch video" for videos;
  - three table-based buttons APPROVE (#1E6BFF) / REQUEST CHANGES (#7C5CFF) / REJECT (#0B1B3F) linking to `https://thesunny.in/marketing-agent/act.html?t=<tok>`;
  - footer: "Reply to this mail with changes, or press a button. Nothing is posted until you press APPROVE."
- [ ] **Step 1:** Write the tests:
  - `test_approval_subject_exact`.
  - `test_buttons_have_three_distinct_tokens`.
  - `test_caption_html_escaped`.
  - `test_message_id_saved_for_reply_matching`.
  - `test_mail_under_200kb_no_attachments`.
  - `test_attachments_notice_shown`.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `sh tests/run.sh`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 9: renderers — posters and videos (worker)

**Files:**
- Create: `worker/lib/render.php`, `worker/templates/poster.html` (one template; layout varies by CSS class `size-post|size-slide|size-story|size-thumb|size-wide` and `bg-ai|bg-shot`)
- Create: `worker/tests/render_test.php` (runs only inside the worker container)
- Test (pure functions, local): `tests/mkt_render_test.php` (requires `worker/lib/render.php`)

**Interfaces:**
- Produces:
  - `render_poster(array $spec, string $out_png): void`. `$spec = ['size','headline','subline','cta','bg_path'|null,'logo_path','lang','contact']`. It runs `chromium --headless=new --screenshot --window-size=W,H`, with a transparent background for overlays (`--default-background-color=00000000`).
  - `scene_plan(array $scenes, int $seconds): array` (durations that sum exactly to `$seconds` minus a 3 s end card)
  - `ass_subtitles(array $lines, array $durations, int $w, int $h): string` (ASS text, font `Noto Sans Devanagari` for hi, `Inter` otherwise)
  - `ffmpeg_args(array $plan, string $voice, ?string $music, string $out, int $w, int $h): array`. Zoompan per scene, overlay PNGs, `subtitles=` burn-in, music at −18 dB ducked under the voice, end card.
  - `render_piece(int $piece_id): void`. It writes files into `<media>/<campaign.media_key>/…`, fills `pieces.files_json` with `{image, thumb, video?}` relative paths, and when `version_ready` is true it adds a `send_approval` job.
- [ ] **Step 1:** Write the local tests:
  - `test_scene_plan_sums_to_length` (15/30/60).
  - `test_ass_uses_devanagari_font_for_hi`.
  - `test_ffmpeg_args_has_subtitles_and_size`.
  - `test_render_piece_untouched_keeps_files` (a v2 piece with touched=0 copies the v1 `files_json`; no renderer call).

  And the container tests:
  - `poster_each_size` (PNG dimensions match the Global sizes).
  - `poster_hindi_glyphs` (render "नमस्ते"; at least 2 % of pixels in the text box differ from the background, i.e. it is not empty, and no tofu: compare against a render with an invalid font).
  - `reel_15s` (ffprobe duration 15±0.3 s, 1080×1920, audio stream present).
- [ ] **Step 2:** Run `sh tests/run.sh mkt_render`. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the local suite. Expected: PASS. The container tests run in Task 10.
- [ ] **Step 5:** Commit.

### Task 10: worker container, IMAP loop, dispatcher

**Files:**
- Create:
  - `worker/Dockerfile` (php:8.3-cli-alpine; apk chromium ffmpeg font-noto font-noto-devanagari ttf-dejavu; composer install);
  - `worker/composer.json` (anthropic-ai/sdk ^1.20, webklex/php-imap ^6);
  - `worker/run.php`, `worker/lib/imap.php`, `worker/lib/dispatch.php`.
- Test: `tests/mkt_dispatch_test.php`

**Interfaces:**
- Produces:
  - `mkt_dispatch(array $job): void`. Mapping:
    - `make_brief` → `make_brief` then `plan_campaign`;
    - `render_piece` → `render_piece`;
    - `send_approval` → `send_approval`;
    - `reply` → `handle_reply`;
    - `revise` → `revise`;
    - `kb_refresh` → `kb_refresh` + `kb_from_app`;
    - `notify_fail` → `send_notice`.
    Unknown type → exception. A `BudgetException` sends one budget notice and marks the job done (not retried).
  - `imap_poll(): int` (connects to `dovecot-mailcow:993`, INBOX unseen → `mkt_ingest`, then moves each mail to `Processed`, or to `Ignored` for ignored ones; returns the count)
- `run.php` loop:
  - every 120 s: `imap_poll`;
  - then up to 10 `job_claim` → `mkt_dispatch` → `job_done`/`job_fail`;
  - daily at 02:00 IST: add `kb_refresh`.
  - It also handles SIGTERM and logs to stdout.
- [ ] **Step 1:** Write the tests:
  - `test_dispatch_maps_every_type`.
  - `test_budget_exception_notifies_once_and_completes`.
  - `test_unknown_job_type_throws`.
  - `test_no_social_api_hosts_in_code` (grep `api/lib/mkt_*.php` and `worker/**/*.php` for `graph.facebook.com|googleapis.com/upload/youtube|instagram.com` → none).
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the local suite. Expected: PASS. Build the image locally if Docker is available (`docker build worker`); otherwise build on the server in Task 12 and run `worker/tests/render_test.php` there.
- [ ] **Step 5:** Commit.

### Task 11: dashboard API and page

**Files:**
- Create: `api/lib/mkt_admin.php`
- Modify:
  - `api/lib/router.php` (GET routes `require_admin()`; POST routes via a new `mkt_post_routes()` merged like `admin_post_routes()` and wrapped with `adm()`);
  - `build.js` (page `marketing-agent/index`, robots noindex, script `/js/mkt.js`).
- Create: `site/js/mkt.js`
- Test: `tests/mkt_admin_test.php`

**Interfaces:**
- GET routes:
  - `/api/mkt/overview` (counts: campaigns, pieces, videos, pending, approved, failed_jobs, spend_usd_month, budget_left_usd)
  - `/api/mkt/mails`
  - `/api/mkt/campaigns?status=`
  - `/api/mkt/campaign?id=` (versions + pieces + media URLs)
  - `/api/mkt/calendar?month=YYYY-MM`
  - `/api/mkt/kb`
  - `/api/mkt/assets`
  - `/api/mkt/settings` (secrets as booleans only)
  - `/api/mkt/events`
  - `/api/mkt/jobs?status=failed`
  - `/api/mkt/pack?version=` (zip of the version's files, streamed)
- POST routes:
  - `/api/mkt/settings` (owner_emails, budget_inr_month, usd_inr, text/image/voice provider and model, brand_line, contact_line, default_lang, anthropic_key / openai_key / gemini_key write-only)
  - `/api/mkt/piece-save` (caption, hashtags, slot_at; only on a pending version)
  - `/api/mkt/piece-regenerate` (adds a `revise` job scoped to one piece)
  - `/api/mkt/decide` (`{version_id, action, note}`; uses the same code path as `act_do` by issuing and consuming a token internally, so behaviour is identical)
  - `/api/mkt/kb-refresh`
  - `/api/mkt/job-retry`
  - `/api/mkt/music-upload` (mp3/m4a ≤ 15 MB, stored in media/music)
  - `/api/mkt/asset-delete`
- The page: tabs Overview, Email Commands, Campaigns, Pending, Approved, Calendar, Website Data, Music, Settings, Activity, in the /admin glass style. It checks `GET /api/admin/me` and sends the user to `/admin.html` when they are not logged in. "Social accounts", "Published" and "Analytics" are not shown in Phase 1.
- [ ] **Step 1:** Write the tests:
  - `test_mkt_routes_require_admin` (every `/api/mkt/*` route except act → 401 when logged out).
  - `test_mkt_posts_audited`.
  - `test_settings_secrets_write_only`.
  - `test_owner_emails_validated`.
  - `test_decide_matches_act_behaviour`.
  - `test_piece_save_refused_on_approved_version`.
  - `test_music_upload_type_and_size`.
  - In `tests/site.test.js`: `marketing-agent page is noindex and loads mkt.js`.
- [ ] **Step 2:** Run. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `sh tests/run.sh && node --test tests/*.test.js`. Expected: PASS.
- [ ] **Step 5:** Commit.

### Task 12: deploy (needs owner OK first) and live E2E

**Files:**
- Create: `deploy/mkt/README.md` (exact commands below), `deploy/mkt/compose.snippet.yml`, `deploy/mkt/nginx-mkt-media.conf`

**Steps:**
- [ ] **Step 1:** Ask the owner for:
  - OK for the server changes;
  - the owner command address(es);
  - the API keys, which he enters himself in Settings after deploy.
- [ ] **Step 2:** On the server, after a rollback tarball `/root/thesunny-20261226-mkt.tgz` (api, www, configs, data):
  - Create the Mailcow mailbox `marketing-agent@thesunny.in` (password into `/opt/thesunny/secret/mkt-imap.env`, root:82 440).
  - Create `/opt/thesunny/secret/mkt.key` (32 random bytes, root:82 440).
  - Create `/opt/thesunny/mkt-media` (uid 82).
  - Mount `mkt.key` + `mkt-media` into thesunny-php.
  - Build and start `thesunny-mkt` on the Mailcow network with api/lib read-only, data and mkt-media read-write.
  - Add the nginx `location /mkt-media/` (alias, `X-Robots-Tag noindex`, `autoindex off`), run `nginx -t`, then reload.
  - Add a backup line for marketing.sqlite to the 02:30 root cron.
- [ ] **Step 3:** In the container, run `php worker/tests/render_test.php`. Expected: all PASS. Check FTS5: `php -r "new PDO('sqlite::memory:')->exec('CREATE VIRTUAL TABLE t USING fts5(x)');"` has no error.
- [ ] **Step 4:** Check the sender headers on a real mail: send a test from the owner address, then read the headers with doveadm. Confirm that `Authentication-Results` or `X-Spamd-Result` carries the values Task 3 expects; adjust the parser if Mailcow formats them differently.
- [ ] **Step 5:** Live E2E (owner's keys entered):
  - send a command "Create 1 Instagram post and 1 15-second reel about GST Bill";
  - the approval mail arrives;
  - reply "make the headline shorter" → v2 arrives;
  - press APPROVE → the confirmation mail arrives and the dashboard shows approved.
  - Then delete the test campaign and media, and keep the AI log.
- [ ] **Step 6:** Merge to master, update memory, and tell the owner the Phase 2 prerequisites (Meta app, Google Cloud project + YouTube API audit).
