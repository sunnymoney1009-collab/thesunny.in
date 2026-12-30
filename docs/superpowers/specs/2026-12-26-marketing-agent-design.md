# Sunny AI Marketing Agent — design

Date: 2026-12-26 · Status: approved by owner ("RUN WITH IT", 2026-12-26) · Branch `marketing-agent`

## Intent / why
Sunny Kumar wants an AI marketing employee for thesunny.in that he runs **only by email**. He writes an
instruction (Hindi or English), and the agent prepares a full campaign: captions, hashtags, posters,
reels, stories, shorts. It reads his own website as the only source of facts. It mails everything back for
approval. The goal is steady, professional posting that brings visitors to the software catalogue and
the free 90-day trial, without him designing or editing anything himself.
**Nothing is ever published without his explicit approval.**

## Phases (owner approved the three-phase split)
1. **Phase 1 (this design, build now):** email in → website knowledge → content + images + videos →
   approval email → approve / request changes / reject → dashboard.
2. **Phase 2:** official Meta Graph API (Facebook Page, Instagram Business) and YouTube Data API logins
   (OAuth), a publishing calendar and scheduler, and success/failure mails. This phase starts only after
   the owner has created a Meta app and a Google Cloud project. Known platform limits:
   - YouTube keeps uploads from an unaudited API project private until Google's audit passes.
   - YouTube community posts have no API.
   - Instagram needs a Business account linked to a Facebook Page.
3. **Phase 3:** pull engagement stats, learn what works, suggest ideas, avoid repeats, add other users and
   roles.

## Goals (Phase 1)
1. Mailbox **marketing-agent@thesunny.in** on the existing Mailcow server. A worker reads it every 2 minutes.
2. Commands are accepted only from the owner's addresses (allow-list set in Settings) **and** only when the
   mail passes DKIM/DMARC as judged by Mailcow's rspamd headers. Anything else is ignored and logged.
   The agent never replies to it (no backscatter).
3. Claude turns the mail into a **brief**:
   - objective, product/service, audience, platforms;
   - count per format, duration in days, language (hi / en / hinglish), offer text (only if the mail
     gives one), deadline.
   If the mail is too vague, the agent emails one short clarifying question instead of guessing.
4. **Website knowledge base:**
   - Sources: the projects catalogue (the projects table in app.sqlite, read-only), plans and prices
     (the plans table), the blog markdown, and every page in https://thesunny.in/sitemap.xml.
   - It is refreshed nightly and on demand. Each page's hash is kept, so only changed pages are
     re-indexed.
   - It is searchable through SQLite FTS5. Project logos and screenshots are listed as usable visuals.
5. **Content:** one generation call returns a campaign with pieces made separately for each platform:
   - Formats: fb_post, ig_post, ig_carousel, ig_reel, ig_story, fb_reel, fb_story, yt_short, yt_video.
   - Each piece has: hook, caption, hashtags, CTA, suggested date and time (IST), a visual spec, and for
     video formats a scene script with voiceover lines.
   - Facts come **only** from the knowledge chunks given in the prompt. There are no invented prices,
     offers, specs, certificates or testimonials. Text never repeats the last 30 days of the agent's own
     captions (the prompt includes them).
6. **Images:** rendered by headless Chromium from HTML brand templates:
   - Brand: navy #0B1B3F, electric blue #1E6BFF, purple #7C5CFF, the thesunny.in logo, and the website
     and contact line.
   - Backgrounds: an AI background (OpenAI gpt-image-1 or Gemini image, chosen in Settings) or a real
     project screenshot. The AI never draws text or UI.
   - Sizes: 1080×1080 (post), 1080×1350 (carousel slide), 1080×1920 (story / reel cover),
     1280×720 (YouTube thumbnail).
   - Hindi text renders correctly, using Noto Sans Devanagari.
7. **Videos:** built with FFmpeg from the scene script.
   - Each scene: a background with slow zoom, a text overlay (transparent PNG from Chromium) and burned-in
     subtitles (libass).
   - AI voiceover (OpenAI gpt-4o-mini-tts or Gemini TTS) and an end card with the logo, CTA, website and
     contact details.
   - Optional background music, only from tracks the owner uploads to the music library (he is
     responsible for their rights). With no tracks, videos have voice only.
   - Lengths 15 / 30 / 60 s; 9:16 for reels, stories and shorts, 16:9 for YouTube videos.
8. **Approval email**, subject **"AI Marketing Agent – Content Ready for Approval"** (with `[MA-<id>v<n>]`
   appended):
   - Contents: campaign name, objective, audience, platforms, and for every piece its thumbnail,
     caption, hashtags, suggested date and time, and a "Watch video" link for videos.
   - Three buttons: **APPROVE / REQUEST CHANGES / REJECT**.
   - Images and videos are **linked, not attached**, because the Oracle relay caps mail at 25 MB. They
     come from unguessable URLs under https://thesunny.in/mkt-media/ (128-bit random folder, noindex).
9. **Buttons** open a page at /marketing-agent/act?t=… that shows what will happen and needs one more
   click (POST). Mail scanners pre-open links, so a GET never changes anything.
   - Tokens: random, stored as sha256, single-use, expire in 7 days, and tied to one campaign version.
     All of a version's tokens die when a new version is sent or one action is taken.
   - **Approve:** marks the version approved, records who, when and from which IP in the audit log, and
     sends a confirmation mail. In Phase 1 approved content waits in the dashboard (download each file or
     the whole pack); it is published in Phase 2.
   - **Request changes:** the page has a text box. A plain **email reply** to the approval mail from the
     owner works too; it is matched by `[MA-<id>v<n>]` in the subject or by In-Reply-To. The agent
     regenerates only the pieces the change touches, keeps the rest, and sends version n+1.
   - **Reject:** cancels the campaign and records the reason.
10. **Dashboard at https://thesunny.in/marketing-agent/**, behind the existing owner admin login
    (password + TOTP, `ts_admin` session). Sections:
    - **Overview:** totals for campaigns, pieces, videos, pending, approved, failed jobs, and AI spend
      this month.
    - **Email Commands:** each mail with its sender check result and the brief it produced.
    - **Campaigns:** all versions and pieces, with preview, edit caption, regenerate piece and download.
    - **Pending Approvals:** shows the same actions as the email; each one still asks for a confirm click.
    - **Approved:** the pack download.
    - **Content Calendar:** suggested slots by day.
    - **Website Data:** indexed pages, last refresh, "refresh now".
    - **Music Library:** upload and delete tracks.
    - **Settings:** owner allow-list, API keys (write-only), providers and models, monthly budget cap,
      brand line and contact, default language.
    - **Activity log:** jobs, errors, AI calls and their cost.

    Sections for social accounts, published content and analytics arrive with Phases 2 and 3. They are
    not shown as dummies before that.
11. **Cost control:**
    - Every AI call is logged with its cost.
    - Monthly cap, default ₹3,000 (about $35, as a setting). Before a campaign starts, the estimated
      cost is checked against what is left. If it doesn't fit, the agent mails the owner instead of
      generating.
    - Per-campaign limits: at most 20 pieces and 6 videos.
12. **Failures:** a job that fails is retried twice, then the owner gets one mail with the error. The
    dashboard shows it with "retry".

## Non-goals (Phase 1)
- Any publishing or social API call (Phase 2). No code path in Phase 1 can post anything.
- Reading social account history and engagement (Phase 3). Repeats are avoided using the agent's own
  past campaigns.
- Fully AI-generated video clips (Sora/Veo style). The owner's budget is ₹1–3k a month.
- Users other than the owner and role management (Phase 3). The owner admin is the only user.
- Third-party scraping. The only sources are thesunny.in and the owner's mails.

## Anti-goals (failure even if it works)
- Anything posted or sent to the public without the owner's explicit approval of that exact version.
- An approval taken from a forged mail, a replayed or old token, or a link pre-fetched by a scanner.
- Invented facts: prices, offers, specs, clients, testimonials, certificates.
- API keys or tokens in the web root, the frontend, git, logs or mail.
- Breaking thesunny.in, the demos, the SaaS apps, Mailcow mail or MeshCentral on the Oracle server.
- Data from any other business or employer used or stored by the agent (no outside company data on this server).

## Constraints
- **Oracle server 137.23.55.233 (ARM64):**
  - The existing stack: Docker behind Mailcow nginx, which upstreams through resolver 127.0.0.11 plus
    variables.
  - PHP 8.3 + SQLite API in `api/`, bind-mounted from /opt/thesunny/api.
  - Static site in `site/`, built by build.js.
  - Mail goes out through postfix-mailcow:25.
- Server changes (new mailbox, container, nginx location, cron) need the owner's OK at deploy time.
- The existing thesunny-php container must stay unchanged: no Anthropic SDK in it and no long jobs. It
  only serves the dashboard API and the act page, and queues jobs.
- Relay limit 25 MB per mail.

## Approaches considered
- **A. PHP module in thesunny.in plus a separate worker container (picked).** It reuses the admin login,
  TOTP, audit, mailer, tests and deploy flow. The heavy work runs in its own container, so the website
  never slows down. It also reuses the proven Claude/Gemini/OpenAI code from an earlier internal marketing app
  (`inc/ai.php`).
- B. A new Python + FastAPI service, as the spec suggested. It means a second stack, a second login and
  a second deploy flow, and it reuses nothing that already works.
- C. Extend the earlier internal marketing app. It sits on another server and brand, and its data must not
  be mixed with thesunny.in.

## How it is built (my calls unless marked)

### Parts
- **Web side, in the existing thesunny-php container:** `api/lib/mkt_*.php`.
  - Routes under `/api/mkt/*`, all with `require_admin()` and CSRF on POST, audited by `adm()`.
  - The public routes are `GET /api/mkt/act` (describe a token) and `POST /api/mkt/act` (do it).
- **Data:** a separate SQLite file `/var/www/data/marketing.sqlite` (`mkt_db()`), so the agent's write
  traffic never touches app.sqlite. The worker opens app.sqlite **read-only** for projects and plans.
- **Worker container `thesunny-mkt`:**
  - Base php:8.3-cli-alpine (ARM64), plus composer vendor (anthropic-ai/sdk, webklex/php-imap),
    chromium, ffmpeg (with libass), font-noto and font-noto-devanagari.
  - Code lives in `worker/` in this repo; it shares `api/lib/mkt_*.php` (mounted read-only) for the
    schema and helpers.
  - Loop: poll IMAP every 120 s, run due jobs, sleep.
  - It reaches the Mailcow network (dovecot 993 and postfix 25) and no other container.
- **Media:** /opt/thesunny/mkt-media/<32-hex>/…, served read-only by thesunny-web at `/mkt-media/` with
  `X-Robots-Tag: noindex` and no directory listing.
- **Secrets:**
  - API keys are entered in Settings and stored AES-256-GCM encrypted in marketing.sqlite. The key file
    /opt/thesunny/secret/mkt.key is readable by the php and worker containers only.
  - The IMAP password lives in the worker's env file, never in the DB.

### Jobs (table `jobs`, states queued / running / done / failed, with tries)
`ingest_mail` → `make_brief` → `plan_campaign` → `render_piece` (one per piece) → `send_approval`.
Then `revise` (after change requests) → back to `render_piece` for the touched pieces → `send_approval`.
Separately: `kb_refresh` (nightly 02:00 and on demand), and `notify_fail`.

### Main tables (marketing.sqlite)
- `mails`: message_id (unique), from, subject, received, auth result, status, campaign_id.
- `campaigns`: name, objective, audience, platforms, language, status, current version, budget used.
- `versions`: campaign_id, n, brief_json, status, sent_at, decided_at, decision, note.
- `pieces`: version_id, platform, format, caption, hashtags, cta, slot_at, visual_json, script_json,
  files_json, status.
- `act_tokens`: hash, version_id, action, expires, used_at, ip.
- `kb_pages`: url, title, text, hash, fetched_at, plus the `kb_fts` FTS5 table.
- `assets`: logo, screenshots, music.
- `ai_calls`: task, provider, model, tokens, cost, ok, error.
- `settings`, `jobs`, `events` (the activity log).

### Model use
- Claude Opus 5.5 with server-side refusal fallback (`fallbacks: "default"`, beta
  server-side-fallback-2026-07-01).
- Structured JSON output (`output_config.format` json_schema) for the brief, campaign and revision.
- Effort medium. Sonnet 5.5 can be picked in Settings.
- Gemini is selectable as the text provider, as in the earlier internal marketing app.
- The system prompt is cached (stable brand rules first).

## Testing
- PHP unit tests in `tests/mkt_*_test.php` using the existing runner (`sh tests/run.sh`). AI, IMAP and
  renderers are faked; the fakes return canned JSON and files.
- These must pass:
  - sender checks (allow-list plus auth headers, forged and unsigned mail);
  - brief parsing;
  - the token lifecycle (expiry, reuse, wrong version, GET never acts);
  - the revision flow;
  - the budget cap;
  - no publish path anywhere.
- **Worker render tests** (in the container): one poster for each size, in Hindi and English, plus one
  15 s reel, checked with ffprobe for size and duration.
- **Live E2E after deploy**, with the owner's keys:
  - the owner's address sends a real command;
  - the approval mail arrives (read with doveadm);
  - reply "request changes" → v2 arrives → Approve → status approved.
  - Then clean up the test data.

## Left to the builder
Exact prompt wording, HTML template layouts, scene timing, the FTS ranking details, dashboard styling
(match the /admin glass theme), and the job polling interval within 60–180 s.

## Owner to provide at deploy time
- OK for the server changes.
- The owner address(es) for commands.
- API keys: Claude, plus OpenAI or Gemini for images and voice.
- Optionally, royalty-free music tracks.
