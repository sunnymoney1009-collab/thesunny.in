# Sunny AI Marketing Agent — Phase 2: auto-publishing + content sources

Date: 2026-12-27. Builds on Phase 1 (`2026-12-26-marketing-agent-design.md`), which is live on the Oracle
server (worker `thesunny-mkt`, dashboard https://thesunny.in/marketing-agent/).

## Intent

The owner, Sunny Kumar, wants APPROVE to be the last thing he does. After approval, the agent posts the
content itself to his **Instagram Business account**, **Facebook Business Page** and **YouTube channel**,
through the official APIs. Downloading and posting by hand goes away.

He also wants to choose what the content is made from, with three sources:
1. the thesunny.in website (exists in Phase 1);
2. his old social posts;
3. data he gives by hand.

## Decisions the owner made

- **Post immediately on APPROVE.** The suggested time slots from Phase 1 stay informational only
  (2026-12-27, option "b").
- **Fact rule.** Offers, prices, features, certifications and other facts come only from **website + manual
  data**. Old posts are used only for **style** (tone, hashtags, what performed well) and to avoid
  repeating recent topics, never as facts (2026-12-27).
- **Platforms** (from the original brief): YouTube (Shorts, videos, descriptions, thumbnails, community
  posts), Facebook Business Page (posts, reels, stories, images, videos), Instagram Business (reels,
  stories, feed posts, carousels).
- **Sources are selectable:** checkboxes in Settings (all on by default), plus an override in a command
  mail ("sirf mere manual data se banao").

## Goals

1. **Connect accounts with official OAuth:**
   - "Connect Facebook / Instagram" (Meta) and "Connect YouTube" (Google) in Settings.
   - No passwords are asked for or stored.
   - Tokens are kept encrypted like the Phase 1 API keys, and the dashboard shows only "connected as …".
2. **On APPROVE, every approved piece is posted to its platform:**
   - The owner gets one mail per campaign with a link to each post and any failures.
   - The dashboard shows each piece's status: queued / posting / posted (link) / failed (reason,
     **Retry**) / skipped.
3. **"My Data" tab** for manual data:
   - notes and facts, each with an optional "valid until" date;
   - images (logos, product shots, screenshots), usable as poster backgrounds or visuals;
   - PDFs (brochures), whose text is extracted and indexed.
4. **Old-posts import** after connecting, then weekly:
   - the last ~100 posts per platform, with caption, hashtags, type, date, permalink and the basic
     metrics the API gives (likes, comments, views);
   - used as style examples (top performers) and a list of recent topics.
5. **Source control:**
   - The brief records which sources were used.
   - The approval mail shows them ("Sources: website, my data").

## Non-goals

- **YouTube community posts:** there is no public API. Their text is shown in the dashboard with a
  Copy button and marked "post by hand".
- (Amended while planning: Phase 1 already renders `ig_carousel` slides, so carousels **are** posted as
  IG carousels. This is no longer a non-goal.)
- **Comments, DMs, replies, paid ads, boosting:** none.
- **Analytics dashboards and reports:** Phase 3. Phase 2 reads metrics only for the style import.
- **Scheduling at future times:** posting is immediate by decision. The calendar stays informational.

## Anti-goals (a failure even if it "works")

- Anything posted without an APPROVE of that exact version:
  - not a rejected, replaced, cancelled or older version;
  - not a version whose campaign was rejected after approval;
  - never from an email reply.
- The same piece posted twice to the same platform: retries and restarts must be idempotent.
- A price, offer or feature in a post that came from an old post rather than website or manual data.
- An expired manual note ("valid until" in the past) used as a fact.
- Tokens, app secrets or refresh tokens in logs, mails, the dashboard or git (the repo is public).
- Asking for or storing social-media passwords, or any unofficial or scraping method.

## Constraints and platform facts (verify exact limits while planning)

- **Meta (Facebook + Instagram):**
  - The owner creates a Meta App (developers.facebook.com) and enters its App ID and App Secret in
    Settings.
  - While the app is in development mode and the owner holds an app role, the permissions work for his
    own Page and Instagram without App Review: `pages_show_list`, `pages_read_engagement`,
    `pages_manage_posts`, `instagram_basic`, `instagram_content_publish`, plus insights permissions for
    metrics.
  - The long-lived user token gives a non-expiring Page token and the linked Instagram Business account
    id.
  - Instagram publishing has two steps (create a container from a public media URL, then publish), and
    video containers must be polled until FINISHED.
  - Instagram has a daily publishing limit (check `content_publishing_limit`).
  - The media URL must be public HTTPS: `https://thesunny.in/mkt-media/…` already is.
- **YouTube:**
  - The owner creates a Google Cloud OAuth client (Web), enables YouTube Data API v3, and enters the
    client id and secret in Settings.
  - Scopes: `youtube.upload` and `youtube.readonly`. The refresh token is stored encrypted.
  - Uploads from an unaudited API project are forced to **private** until Google's audit passes. The
    dashboard and the posted mail must say so, and the owner can publish them in YouTube Studio.
  - Uploads use about 1600 quota units of the default 10,000 per day.
- **Shorts** are vertical videos of 60 s or less, with `#Shorts` in the title or description. Phase 1
  reels already qualify.
- **Callback URLs:** `https://thesunny.in/api/mkt/oauth/meta/callback` and
  `https://thesunny.in/api/mkt/oauth/google/callback`. Both need the admin session and a `state` value
  bound to that session (CSRF).
- **Only the worker calls the social APIs.** The web side starts OAuth, stores tokens and queues jobs.
  That matches the Phase 1 split.

## Approaches considered

1. **Official APIs called directly from the worker (chosen).**
   - Uses the same job queue, retries and secret storage as Phase 1, with no extra cost or third party.
   - The cost is building OAuth and the per-platform upload rules ourselves.
2. **A third-party scheduler (Metricool, Buffer and similar).**
   - Less code, but another paid account holding the owner's social tokens. Its own approval and
     queue would sit outside our approval flow.
   - It breaks the brief's "official Meta Graph and YouTube APIs".
3. **Browser automation (logging in as the owner).**
   - Rejected: it needs passwords, breaks platform terms, and is fragile.

## Design

**Mapping (piece format → action):**

| Format | Action |
|---|---|
| `ig_post` | IG feed image |
| `ig_reel` | IG REELS (video) |
| `ig_story` | IG STORIES (image or video) |
| `fb_post` | Page photo post with caption |
| `fb_reel` | Page reel (video) |
| `fb_story` | Page photo or video story |
| `yt_short` | YouTube upload (title, description, tags) |
| `yt_video` | YouTube upload, plus the `yt_thumb` piece set as its thumbnail when one exists |
| `banner`, `yt_community` | not postable, shown as "post by hand" |

**Flow:**
1. The approve path (`act_do` approve and dashboard decide), after the version is stored as approved,
   adds one publication row per postable piece and queues a `publish` job for each.
2. Each row has a unique `(piece_id, target)`. A second approve, a retry or a restart never creates a
   second row.
3. The `publish` job re-checks, inside a transaction, that:
   - the version is still current and approved;
   - the campaign is not rejected or cancelled;
   - the row is not already posted.
   If any check fails, the row is marked `skipped`.
4. For Instagram, the job stores the container id before publishing. A retry resumes the same container
   instead of creating a second post. If the API cannot confirm a publish result, the job checks the
   account's recent media before trying again.
5. If a platform is not connected, its rows are `skipped` with "not connected".
6. On failure: 3 tries with backoff, then `failed`, a mail, and a dashboard **Retry** button.
7. When all rows of a campaign are final, one "Posted" summary mail goes out with permalinks, failures
   and the YouTube private note.

**Cancel:**
- A queued row can be cancelled from the dashboard. With immediate posting, that window is short.
- Rejecting the campaign afterwards does not delete posts that already went out; the dashboard says so.

**Sources:**
- `kb_pages.source` gains `manual` (notes and PDF text).
- New `social_posts` table, filled by a `social_import` job after connect and weekly.
- The planning prompt is split:
  - **FACTS:** website and app data, plus active manual notes. Expired notes are excluded.
  - **STYLE:** the top posts by engagement and recent topics.
- The system prompt states the fact rule.
- The brief stores `sources` (from Settings, narrowed by the command mail).
- The approval mail and campaign view list the sources.
- Manual images become selectable visuals, like project screenshots (Phase 1 `VISUALS:` list).

**Dashboard:**
- Settings gets a **Connections** card:
  - App ID / Secret and client id / secret, write-only;
  - Connect, Disconnect, and "connected as Page X / @ig / channel Y";
  - token health.
- A **My Data** tab: notes list with add/edit/expire, image and PDF upload.
- The campaign view shows per-piece publish status with links and Retry.
- An **Overview** count: posted this month.

## Owner prerequisites (only he can do these)

1. The Instagram account is Business or Creator and linked to the Facebook Page. He is admin of both.
2. Create the Meta App, add himself as a role, and add the redirect URL. I give step-by-step instructions.
3. In Google Cloud (the Gemini project can be used): enable YouTube Data API v3, set up the OAuth
   consent screen (External, himself as a test user), and create a Web OAuth client with the redirect
   URL. Optionally apply for the audit, so uploads can be public.

## Testing

- **Fake transports for Meta and YouTube** (like `MKT_AI_FAKE`), with unit tests for:
  - mapping;
  - idempotency (approve twice, retry after publish, worker restart mid-publish);
  - the skip rules (rejected, replaced, not connected);
  - OAuth state checks;
  - token secrecy;
  - source selection;
  - the fact/style prompt split;
  - expired notes.
- **Live E2E with the owner:**
  - connect the accounts;
  - a small test campaign (1 IG post, 1 FB post, 1 Short);
  - APPROVE, then real posts appear and the summary mail arrives;
  - the YouTube upload is private.
  - The owner deletes the test posts afterwards if he wants.

## Calls made after the builder check (mine, owner can overrule)

1. **What approval covers:**
   - Approval is per campaign version, as in Phase 1: APPROVE covers every piece of that version.
   - A revise copies pieces into new rows, so a new version always has new `piece_id`s. The key
     `(piece_id, target)` therefore never blocks a later version, and an older version can never post.
   - Non-postable formats (`banner`, `yt_community`, and any format a platform refuses, see 3) become
     "post by hand" rows. They never fail the campaign.
2. **Media check:**
   - Before posting, the worker checks each file against the target's spec: aspect ratio, duration,
     codec (H.264 + AAC MP4), size and image type.
   - If a file is out of spec, it re-encodes or crops it with ffmpeg into a per-target copy. If that is
     impossible, the row fails with the reason.
   - The plan verifies what Phase 1 output already meets.
3. **Formats a platform will not take** (e.g. an endpoint is not available to the app in development
   mode) are marked "post by hand" with the reason, and the files stay downloadable. The other formats
   and platforms continue.
4. **Failure policy:**
   - 3 tries per publication row, with backoff.
   - Rate-limit or daily-limit errors (e.g. the IG publishing limit) do not use up a try. The row waits
     for the next window.
   - The summary mail goes out once, when every row is final (posted / failed / skipped / by hand). A
     row that succeeds later, after a Retry, sends a short "now posted" mail.
   - A campaign with any failed row shows "partly posted".
5. **Tokens:**
   - The owner's Google OAuth consent screen should be set to **In production**. Unverified is fine for
     a single user. In "Testing", refresh tokens die after 7 days. The setup steps say so.
   - An expired or revoked token makes the row **fail** (not skip). The owner gets a mail saying
     "reconnect X in Settings", and Retry works after reconnecting.
   - Settings shows token health: last success and last error.
6. **Fact rule enforcement, beyond the prompt:**
   - Old captions go to the model only with numbers, prices, percentages, dates and offer words masked.
   - After generation, the worker checks every number or currency amount in the new copy against
     FACTS. Anything not found there is flagged in the approval mail and on the dashboard as
     "check this", so the owner sees it before approving.
   - Top performers are ranked within each platform (engagement relative to that platform's median),
     never mixed.
7. **Manual data:**
   - Admin only, like the whole dashboard.
   - Notes valid at generation time are used. The owner sees the content before approving, so there is
     no re-check at approval.
   - Manual images and PDFs are stored **privately** (outside `/mkt-media/`). An image is copied into a
     campaign's random media folder only when a piece actually uses it. PDFs are never public: only
     their extracted text is used.
8. **Each platform is independent:** it goes live as soon as it is connected. If Instagram publishing
   cannot be enabled on the owner's Meta setup, Facebook and YouTube still ship, and Instagram rows show
   "not connected".

## Left to the builder

- Graph API version, exact endpoints and polling intervals.
- PDF text extraction tool (e.g. `poppler-utils` in the worker image).
- Upload limits for My Data (suggest 10 MB images and PDFs).
- Table and column names, and the wording of mails and labels.
- How the command-mail source override is parsed (suggest: the brief AI returns allowed sources).
