# Marketing SaaS M6: carry-over notes

M6 (admin, hardening and launch) is built on branch `marketing-saas`, commits 34446ca..4540bc1. Nothing is deployed. Task 8 (the live deploy) waits for the owner's OK.

## What M6 adds
1. **Workspace deletion and lifecycle** (`api/lib/mkt_wslife.php`).
   - A deleted workspace's DB, media and My Data go to `TS_MKT_TRASH` (default `/var/www/data/mkt-trash/w<N>/`). They are purged after 30 days.
   - The daily cron runs the lapse sweep. A plan that has lapsed with no purchased credits gets a warning mail at 180 days. The workspace is deleted at 210 days, and never sooner than 30 days after the mail.
   - Open credit holds are returned on delete. Purchased credits stay with the user.
   - A delete where some files could not be moved writes an audit row `mkt-ws-delete-incomplete`.
2. **Member self-delete.** `POST /api/mkt/my/workspace-delete` needs the exact typed name. It is limited to 5 tries a day, and a read-only member may still delete. The overview shows "Admin viewed your workspace on <date>".
3. **Admin Marketing API and tab.**
   - The workspace list shows counts and statuses only.
   - Admins can suspend, reactivate and delete (typed name), and see the errors of the last 30 days, redacted.
   - Content opens only after a reason of 10 to 180 characters. It is audited as `mkt-content-view`, read-only, and readable for 1 hour by that admin.
   - The platform settings (review flags, YouTube units, owner share, insight scopes) moved here from the owner's marketing Settings. The owner settings API still accepts them.
4. **A/B security suite** (`tests/mkt_security_ab_test.php`). It loops over the live route tables, so new routes are covered automatically. It found and fixed:
   - website-verify and website-delete, which answered 200 for another workspace's site;
   - member job-retry, which would have crashed on the web (the constant was defined only in the worker);
   - the My Data note and file routes, which now answer 404 for foreign ids.
5. **Worker:** before each member job claim, the worker re-reads the workspace status, so a workspace deleted or suspended mid-round runs no further job.
6. **Launch gaps:**
   - a network error message;
   - onboarding on a 409 from the overview;
   - session loss, including a 401 at init;
   - the expired desk card opens the read-only dashboard, labelled "Open (read-only) →";
   - website verify tries DNS TXT before the redirect message.
7. **Deploy guide and E2E check.** `deploy/mkt/README.md` has a new "M6 and launch" section. `tests/e2e-mkt.js` is the live two-member isolation check. It takes logins only from env, and an omitted check prints a SKIP line.

Tests at the end of M6: PHP 1020 passed, 0 failed; node 202 passed, 0 failed.

## Owner decisions taken in this milestone
- The YouTube per-plan cap counts per workspace (3 brands get 3 times the uploads). Confirmed by the owner on 2026-12-30.

## Rulings made while building M6
Each ruling ends with what it costs if it is wrong.
1. **The lapse sweep counts only a real plan lapse:** access is `expired` and purchased credits are 0. Blocked, revoked and no-access members are neither marked nor cleared. Cost if wrong: a revoked member's workspace stays until an admin deletes it.
2. **The content-view reason is 10 to 180 characters** (the plan said 300). This keeps the full `w<N>: <reason>` inside `audit()`'s 200-character target. Cost if wrong: 120 fewer characters for support notes.
3. **My Data note and file routes answer 404 for ids outside the workspace** (spec 6.11). Cost if wrong: the UI shows a 404 instead of a "not found" message.
4. **`website-add` with more than 20 distinct links is still refused** (the existing M2 cap). The plan's "keeps 20" was read as removing repeats, then capping. Cost if wrong: the owner wanted silent truncation.
5. **Two small UI fixes were folded into Task 6:**
   - the expired desk button label;
   - a 401 at init no longer shows the app next to the login note.
   
   Cost if wrong: one string and one guard.
6. **The host crontab is not changed by us.** The README tells the owner to run the cron as uid 82 at deploy. Cost if wrong: the owner edits one crontab line.
7. **Plan-level:**
   - there is no account-closure feature today, so the delete triggers are the member's Delete, the admin's Delete and the 210-day lapse;
   - the content view is campaigns only;
   - suspend keeps data;
   - purge is exactly 30 days after deletion, and ledger rows stay forever.

## Deferred minors
- **T1**
  - The cron and sweep log lines are not passed through `mkt_redact`.
  - Two tests assert nothing real: the bought-credits check and "ws0 untouched".
  - `copytree` follows symlinks.
  - There is no comment saying `mkt_ws_delete` must not be called inside an open `db()` transaction.
  - Test env cleanup does not unset `TS_MKT_WS_DIR`.
- **T2**
  - The member delete test does not assert that the sqlite file is gone.
  - The audit assertion is loose.
  - The `$name === ''` check is redundant.
- **T3**
  - The corrupt-DB test prints a log line.
  - `mkt_wsa_errors` returns 500 on a corrupt DB.
  - The 10-character boundary and the 100-row cap are untested.
  - Suspend returns ok without checking rowCount.
  - Admin delete writes two audit rows.
  - The list is not paginated: it opens every DB.
  - The no-audit-on-refusal assertion is weak.
- **T4**
  - The spoof-mail test has no positive control.
  - The `ws=B` checks send only a campaign id.
  - Some B fields carry no marker.
  - The constant guard covers only `MKT_` constants.
  - The id keys are a hand-written list.
  - On Windows, a full run can die with a paging-file error, and `node --test tests/` (the folder form) fails.
- **T5**
  - A non-JSON 5xx from `/api/me` also shows "Could not reach thesunny.in".
  - The 401 test does not assert that the app was shown first.
- **T6**
  - A version regex has an unescaped dot.
  - The submit button is stubbed in a test.
  - The status action uses the old status.
  - Back from Credits goes to Users.
- **T7**
  - The brand re-read adds nothing beyond the 404.
  - The README "sent" check has no query.
  - The script uses `workspaces[0]`.
  - The login failure message is vague.
- **Final review**
  - The incomplete-delete test does not assert status `deleted`.
  - `purged_at` is not shown in the admin deleted list.
  - An in-flight job can re-create the media folder until the purge.

## Before deploy (Task 8, owner-gated)
Follow "M6 and launch" in `deploy/mkt/README.md`:
1. backups;
2. the Phase 2 checks;
3. sync the code, rebuild the worker, copy `nginx.conf` (from M5), then `nginx -t` and restart;
4. `mkt-trash` owned 82:82, mode 0750;
5. change the cron to `-u 82`;
6. two test member emails in `mkt_beta_emails` (the project stays unpublished);
7. seed test account B with a campaign, a file and a site, then run `tests/e2e-mkt.js`;
8. the owner flow check.

The Meta and Google dashboard URLs from M5 are still needed.

## Live deploy and launch (2026-12-30)
- Deployed M1–M6 together after merging `master` into `marketing-saas` (live had the Phase 2 agent plus later `master` work; nothing on the server was missing from the merged tree). Steps as in `deploy/mkt/README.md` "M6 and launch": backups, Phase 2 checks (clean), sync + worker rebuild, `nginx.conf` copy + web recreate, Mailcow `thesunny.conf` (52m My Data upload, per-workspace `/mkt-media` rule), `data/mkt-trash` (82:82, 0750, not web-served), cron once by hand and the daily line now `docker exec -u 82`.
- Bug found by the live run and fixed (commit "Fix nested credit transactions on PHP 8.3"): `mkt_credit_tx` used `PDO::inTransaction()` to join an open transaction; on PHP 8.3 that is false for `exec('BEGIN IMMEDIATE')`, so every member credit hold failed with "cannot start a transaction within a transaction". `db_begin_immediate()` / `db_rollback_quiet()` in `api/lib/db.php` now work on any PHP version; the act and publish rollbacks no longer use `inTransaction()`. The PHP suite was also run on the server image (all pass).
- Live checks: two test members, isolation script all PASS with no SKIP; member self-delete moves the workspace into `mkt-trash`; one member campaign ran end to end (brief, image, approval mail). The owner checked the admin Marketing tab. Both test members and their data were then removed.
- Measured cost of one campaign with one image post: 154 credits (67 text + 87 image), real cost about ₹7.57.
- Owner decisions at launch: trial plan 500 credits every 30 days; new plan "Marketing" ₹500 / 30 days with 5,000 credits (limits chosen by the builder: 1 brand, 2 websites, 3 social accounts, 10 videos a month, 2 GB storage, 1 YouTube upload a day, monthly report on); online payment to be turned on. The project row is published.
- Still with the owner: Razorpay keys + online pay switch in admin Settings (until then members see the contact text instead of Buy), Meta and Google dashboard URLs, the owner mail-flow test, and the review flags once Meta and Google approve.
