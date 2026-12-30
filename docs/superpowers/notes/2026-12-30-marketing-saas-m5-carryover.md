# Marketing SaaS M5: carry-over notes

M5 (member connections and publishing) is built on branch `marketing-saas`, commits a3005b8..9383663. Nothing is deployed.

Tests at the end of M5, run by the controller on 9383663:
- PHP: 972 passed, 0 failed.
- Node: 177 passed, 0 failed.

## What M5 adds
1. **Platform keys (fixes an M4 gap).** Member workspaces now read the AI provider keys, models and the Meta/Google app credentials from workspace 0, through `mkt_pf` and `mkt_platform_secret`. Before this fix, every live member AI job would have failed with "Claude API key is not set".
2. **Member OAuth.** The state is kept in `app.sqlite` `mkt_oauth_states`. The callback URL is shared, and the callback is bound to the member's exact session. Tokens are stored only in the member's own workspace. Each connection keeps its picture, expiry, granted permissions and Facebook user id.
3. **Member publishing behind review flags.** Rows are posted only when the platform's review flag is `approved`; otherwise they are `by_hand`. Credits are charged only when a post goes live. The member workspace gets sweeps, a weekly social import, `pub-retry` and `pub-cancel`.
4. **Shared YouTube daily quota.** The quota is in `mkt_quota`. Workspace 0 keeps a reserve of 3 uploads, and each plan can set a per-day cap.
5. **Insights.** Numbers are fetched daily for 30 days after posting. Plans with analytics get a monthly report.
6. **Privacy and data deletion.**
   - The privacy policy has a new section.
   - There is a new `data-deletion.html` page.
   - The Meta `signed_request` data-deletion callback is `POST /api/mkt/meta/data-deletion`. Its status route is `GET /api/mkt/deletion-status`.
7. **Dashboard.**
   - A member Connections tab.
   - Publication results, with Retry and Cancel.
   - The monthly report.
   - An owner "Platform (all customers)" settings block: review flags, YouTube units, the owner share, and the insight scopes.

## Rulings made while building M5
Each ruling ends with what it costs if it is wrong.

1. **Order inside `pub_run` for a member:** review flag check, then quota take, then claim. A member still under review never spends shared YouTube quota. Cost if wrong: the order of two checks.
2. **The plan named the member cookie `ts_s` and a `member_session()` helper.** The real cookie is `ts_sess`. The callback checks the `sessions` table instead: the session must be live, non-admin, belong to the same user, and match the exact session hash. Cost if wrong: one lookup.
3. **Empty connection details are left out of `ids`.** This keeps the existing owner exact-ids test unchanged. Cost if wrong: readers already treat a missing value as empty.
4. **Accepted extras from Task 2:**
   - the social limit is checked again inside the callback;
   - a reconnect with another Facebook account replaces the `mkt_meta_users` row;
   - an owner disconnect clears the ws0 row;
   - `meta-page` saves the page choice.
   
   Cost if wrong: none, because all of them tighten behaviour.
5. **Two M4 tests were edited** (`test_member_publish_still_refused` became `notify_fail`, plus one by_hand note assertion). The plan's rules forced the change. Cost if wrong: none.
6. **Member approve confirmation wording:**
   - when rows are queued, it says "Posting to your connected accounts now";
   - when the rows are mixed (the fix wave), it says some are posting and the rest are ready by hand.
   
   Cost if wrong: one string.
7. **Member `job-retry` refuses publish jobs.** `pub-retry` is the way to retry a post; this avoids a paid run that does nothing. Cost if wrong: one check.
8. **A member publish run is charged only when it posts.** This fixes a Task 3 review finding and follows spec 6.8's refund rule. A post that went live but could not be recorded is not charged either, which favours the customer.
9. **Five tests in `mkt_worker_ws_test.php` now pin the clock before 04:00 IST**, because the new insights schedule queues a job. Their assertions are unchanged.
10. **Two tests now exempt the two open deletion routes** (Meta calls them server to server). The exemptions are exact route keys.
11. **Fix wave S3: a deletion where one workspace fails is stored as `partial`.** That workspace's index row is kept, and the status page says it is still being processed. Cost if wrong: the wording (see below).
12. **Fix wave S1: a new nginx `location /marketing-agent/` block widens `img-src`** for Facebook and YouTube pictures. The reviewer checked that every header and routing rule that applied before still applies.

Plan-level rulings to confirm with the owner are at the end of the M5 plan. In short:
- social accounts are counted per platform;
- Connect is disabled while the review is pending;
- `mkt_yt_per_day = 0` means no own cap;
- insight scopes stay off until the owner turns them on;
- insights also run for the owner;
- workspace deletion on account closure is moved to M6.

## Tell the owner
- **The per-plan YouTube cap counts per workspace, not per user.** A Business user with 3 brands gets 3 × `mkt_yt_per_day`. Decide whether this is intended.
- **Copy:** "retries after 13:30 IST" is 12:30 IST during US daylight time. The text is verbatim from the spec.
- **Deploy needs:** `deploy/nginx.conf` copied, then `nginx -t` and a restart of the web container. The Meta app dashboard needs the privacy URL and the data-deletion callback URL. The Google consent screen needs the privacy URL. See the M5 section of `deploy/mkt/README.md`.

## Deferred minors
- **T1**
  - The source scan only matches literal key names.
  - On Windows, test temp dirs are left behind.
  - `mkt_platform_secret_isset` is true for a corrupt value, the same as the existing function.
- **T2**
  - The denied path consumes the state and logs an event without a session check.
  - A failure event can land in a workspace that has passed to a new owner.
  - The callback does not re-check `mkt_member_launched` (a 10-minute window).
  - The owner admin `GET connections` returns `ids.fb_user_id`.
  - Two stderr lines come from existing `mkt_act` tests.
- **T3**
  - The credit hold runs before the flag check, so a pending member with a zero balance gets `failed` "Out of credits" instead of `by_hand`.
- **T4**
  - Units are taken before `pub_claim`, so a lost claim spends units.
  - There is no assertion for 1650 versus 1600 units.
  - The reserve test does not discriminate.
- **T5**
  - The auth-error assertion is weak.
  - There is a dead statement in a test.
  - The `PubAuthError` rethrow catches are noisy.
  - Deleted YouTube videos are retried daily without a log line.
- **T6**
  - Rate limit of 60 an hour per IP: Meta's shared IPs could hit it in bursts.
  - `data-deletion.html` keeps the GA attributes.
  - JSON is decoded before the HMAC check.
- **T7**
  - Owner card details are untested, and the owner card shows raw scope names.
  - The pending text is duplicated on the client.
- **Fix wave**
  - A `partial` deletion page promises a Meta resend that may never come.
  - The `$mixed` approve check is by campaign, not version.
  - The member "Not posted" text says "connect" even on API errors.
  - There are four copies of the CSP in `nginx.conf`.
- **Pre-existing**
  - `/marketing-agent/act` without `.html` gets the normal headers and an access-log line with the token. The mail links use `act.html`.
  - `pub_cancel` does not call `pub_after`; `pub_sweep` sends the summary later.

## Next: M6
- The admin Marketing tab: workspaces list, suspend, credits, delete, review flags and YouTube shares (these move from owner Settings), and the content view with a privacy log.
- Account closure leads to workspace deletion (spec 6.8a).
- The full A/B security suite.
- Live deploy with end-to-end tests on two test member accounts.
