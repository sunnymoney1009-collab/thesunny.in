# AI Marketing Agent — server deploy (Oracle, next to Mailcow)

What runs where:
- `thesunny-php` (image `thesunny-php:3`, adds ext-zip): dashboard API `/api/mkt/*`, approval page API `/api/mkt/act`.
  Mounts `secret/mkt.key` (AES key for API keys stored in Settings) and `mkt-media`.
- `thesunny-mkt` (image `thesunny-mkt:1`, built from `/opt/thesunny/mkt-src` = repo copy of `worker/` + `site/fonts/`):
  polls `marketing-agent@thesunny.in` over IMAP (dovecot-mailcow:993), runs the job queue, renders media, sends approval mail, and (Phase 2) publishes approved content to Instagram, Facebook and YouTube
  through the `publish` job. Nothing is posted without an APPROVE of that exact version, and a post is never made twice.
- `thesunny-web` serves `/mkt-media/` read-only (noindex, no listing, `music/` hidden).
- Mailcow `thesunny.conf`: approval-link URLs and the OAuth callback (`/api/mkt/oauth/`, the code is in the query string) are not access-logged; music upload allows 16 MB.

Secrets (never in git): `secret/mkt-imap.env` (`MKT_IMAP_PASS=…`, root:82 440), `secret/mkt.key` (32 random bytes, root:82 440).
The mailbox was created with the Mailcow API; `marketing-agent@thesunny.in` is also an OCI Email Delivery approved sender.

Deploy / update:
```sh
# from the repo (local)
git archive HEAD api site worker deploy | gzip > /tmp/mkt-deploy.tgz   # copy to the server
# on the server, in /opt/thesunny (after a rollback tarball)
rsync -a --delete <x>/api/ api/          # api is bind-mounted; sync contents, never replace the dir
rsync -a <x>/site/ www/                  # same for www
rsync -a --delete <x>/worker/ mkt-src/worker/; rsync -a --delete <x>/site/fonts/ mkt-src/site/fonts/
cp <x>/deploy/docker-compose.yml <x>/deploy/nginx.conf . ; cp <x>/deploy/php/Dockerfile php/   # cp (same inode); never install/mv: single-file mounts keep the old inode
# after changing nginx.conf: docker exec thesunny-web nginx -t && docker restart thesunny-web
docker compose build php mkt && docker compose up -d php web mkt
cp <x>/deploy/thesunny.conf /opt/mailcow-dockerized/data/conf/nginx/ && docker exec $(docker ps -qf name=nginx-mailcow) nginx -t && docker exec $(docker ps -qf name=nginx-mailcow) nginx -s reload
```
Checks: `docker exec thesunny-mkt php /app/worker/tests/render_test.php` (all PASS); `docker logs thesunny-mkt`.
Backup: root cron 02:30 also copies `data/marketing.sqlite` (VACUUM INTO) to `backups/marketing-YYYYMMDD.sqlite`, 14 kept.
Owner command address(es): dashboard → Settings → Owner emails.

## Phase 2 (publishing to Instagram, Facebook, YouTube) — operator notes

Owner-facing setup (Meta App, Google OAuth, Settings → Connections) is in `deploy/mkt/PHASE2-SETUP.md`.

### What changed in the stack
- `thesunny-mkt` (service `mkt`) now has these mounts (see `deploy/docker-compose.yml`):
  - `./api/lib:/app/api/lib:ro` (the worker shares the PHP libs: publish, connect, email);
  - `./uploads:/var/www/uploads:ro` (My Data images/PDFs are stored privately there and read by the worker);
  - `./data`, `./mkt-media` and `./secret/mkt.key:/var/www/secret/mkt.key:ro` as before.
- `thesunny-php` mounts `./mkt-media:/var/www/mkt-media` and `./secret/mkt.key` (OAuth secrets and tokens are stored AES-encrypted with that key).
- The worker image must be rebuilt: `worker/Dockerfile` now installs `poppler-utils` (PDF text for My Data). Rebuild with `docker compose build mkt`.

### nginx (`deploy/nginx.conf`, container `thesunny-web`)
- `/api/mkt/mydata-upload` allows 12 MB (`client_max_body_size 12m`).
- `/api/mkt/oauth/` has `access_log off` (the OAuth code is in the query string).
- Copy the file with `cp`, never `install` or `mv`: `./nginx.conf` is a single-file bind mount and keeps the old inode.
  Then `docker exec thesunny-web nginx -t && docker restart thesunny-web`.

### Mailcow (`deploy/thesunny.conf`)
- `location ^~ /api/mkt/oauth/` with `access_log off`, and `location = /api/mkt/mydata-upload` with `client_max_body_size 12m` (music upload stays 16 MB).
- `cp deploy/thesunny.conf /opt/mailcow-dockerized/data/conf/nginx/`, then `nginx -t` and `nginx -s reload` in the nginx-mailcow container (commands above).

### Deploy order
1. Take a rollback tarball first (`/root/thesunny-<date>-mkt2.tgz` of `/opt/thesunny` without large media, plus a copy of `data/marketing.sqlite`).
2. Check the live DB has no campaign versions in `sent` state (awaiting approval):
   `docker exec thesunny-php php -r '...'` or `sqlite3 data/marketing.sqlite "SELECT id,campaign_id FROM versions WHERE status='sent'"`.
   An old pending version that the owner approves after the deploy WILL now post to the connected accounts. If any exist, warn the owner (or let them approve or reject first).
3. Sync `api/` and `www/` (rsync contents, never replace the directory), sync `worker/` and `site/fonts/` into `mkt-src/`, copy compose, nginx.conf and `php/Dockerfile` with `cp`.
4. Rebuild and restart the worker together with the `api/lib` sync, so the worker and the PHP side never run different versions of the shared libs:
   `docker compose build php mkt && docker compose up -d php web mkt`.
5. Apply the Mailcow conf change and reload.
6. Connect Meta and Google (owner, per PHASE2-SETUP.md) BEFORE the first approve. A row for an unconnected platform is `skipped` with "Connect the account in Settings first", and can be retried after connecting.
7. Never redeploy or restart the worker while any publication row is `posting`. Check first:
   `sqlite3 data/marketing.sqlite "SELECT id,target FROM publications WHERE status='posting'"` must be empty. (`stop_grace_period` is 330 s; a row left in `posting` after a crash becomes `failed` with a "check before Retry" note and is never re-posted automatically.)

### Rollback
- Restore the code from the rollback tarball (`api/`, `www/`, `mkt-src/`, `docker-compose.yml`, `nginx.conf`, `php/Dockerfile`) with `cp`/rsync as above.
- `docker compose build php mkt && docker compose up -d php web mkt`, then `docker restart thesunny-web` if nginx.conf changed. Restore the old `thesunny.conf` into Mailcow and reload it.
- The SQLite schema changes are additive (new tables/columns), so the Phase 1 code runs on the new DB. If the DB itself must go back, stop `thesunny-mkt` and `thesunny-php`, restore `data/marketing.sqlite` from the tarball or `backups/marketing-YYYYMMDD.sqlite`, then start them.
- Anything already posted to Instagram, Facebook or YouTube stays there; delete it by hand if needed. To stop all posting at once, Disconnect both platforms in Settings → Connections.

### Checks
- `docker exec thesunny-mkt php /app/worker/tests/render_test.php` (all PASS, including `test_media_fit_real_reel`).
- `docker logs thesunny-mkt`; Settings → Connections shows Connected and the `social_import` jobs finish.

## M1 (multi-user core) — operator notes
- No new containers. Members get their own workspaces inside the existing `thesunny-php` and `thesunny-mkt`.
- `/var/www/data/mkt/` (one `w<N>.sqlite` per workspace) is created on demand by `thesunny-php` (uid 82). Media goes to `mkt-media/w<N>/`, My Data to `data/mydata/w<N>/`. Workspace 0 (the owner) keeps its old paths.
- The `/mkt-media/` rule now also hides `w<N>/music/` and dot files. The member page is `/marketing-agent/dashboard/`.
- The `marketing-agent` project row is created hidden (`published = 0`). While it is unpublished, members cannot use the agent (403 "AI Marketing Agent is not available yet.") unless their email is in the app setting `mkt_beta_emails` (comma separated, case-insensitive). The owner sets it for test accounts via SQL, e.g. `sqlite3 data/app.sqlite "INSERT INTO settings (key,value) VALUES ('mkt_beta_emails','test1@example.com,test2@example.com') ON CONFLICT(key) DO UPDATE SET value=excluded.value"`, or via admin settings. Publishing the project at launch lifts the gate.
- `worker/run.php` is baked into the `thesunny-mkt:1` image while `api/lib` is mounted live, so the worker MUST be rebuilt in the same step as the code sync (an old run.php with the new `api/lib` crash-loops on its next restart).
- Nightly `deploy/tools/mkt-backup.sh` now also copies every `data/mkt/w<N>.sqlite` to `backups/marketing/marketing-w<N>-YYYYMMDD.sqlite` (14 days kept).

### Deploy order (M1)
1. Pre-checks: back up `data/app.sqlite`, `data/marketing.sqlite` (and `data/mkt/` once it exists). Then the Phase 2 checks: no campaign versions in `sent` state (`sqlite3 data/marketing.sqlite "SELECT id,campaign_id FROM versions WHERE status=sent"`) and no `posting` publications (`SELECT id,target FROM publications WHERE status=posting` must be empty).
2. Sync `api/`, `www/`, `mkt-src/worker/` (and `site/fonts/` into `mkt-src/site/fonts/`), copy compose and `php/Dockerfile` with `cp`, and in the same step run `docker compose build php mkt && docker compose up -d php web mkt`.
3. `cp` nginx.conf (never `mv`), then `docker exec thesunny-web nginx -t && docker restart thesunny-web`. Copy `thesunny.conf` into Mailcow, then `nginx -t` and `nginx -s reload` in the nginx-mailcow container.
4. Post-checks: `docker logs thesunny-mkt` shows "worker start". Smoke-test the owner dashboard, one approval link page, the OAuth start redirect, and one `/mkt-media/<key>/` image.

## M2 (brand, websites, My Data) — operator notes
- No new containers. Members get the Brand, Websites and My Data tabs on `/marketing-agent/dashboard/` (`mkt.js?v=21.5`). Owner (workspace 0) prompts and knowledge base are unchanged.
- The worker (`thesunny-mkt`) now serves jobs from every active member workspace, round-robin, in addition to workspace 0. Member workspaces may only run `kb_refresh` and `mydata_pdf`; mail, campaigns and publishing stay owner-only. To find member databases it reads `data/mkt/` (`TS_MKT_WS_DIR`, default `/var/www/data/mkt`). The mkt container already mounts `./data:/var/www/data` (see the compose `mkt` service), so no compose change or env variable is needed, but that mount must be writable and must not be removed.
- Member uploads (My Data, up to 50 MB videos) use the new `location = /api/mkt/my/mydata-upload` with `client_max_body_size 52m` in `nginx.conf` and in Mailcow's `thesunny.conf`.
- Websites must pass an ownership check (meta tag `thesunny-verify` or DNS TXT `thesunny-verify=<token>`) before the worker crawls them.

### Deploy order (M2)
1. Back up first: `data/app.sqlite`, `data/marketing.sqlite` and `data/mkt/` (all `w<N>.sqlite`). Re-run the M1/Phase 2 pre-checks (no `sent` versions, no `posting` publications).
2. Sync `api/`, `www/`, `mkt-src/worker/`, copy compose and `php/Dockerfile` with `cp`, and in the same step run `docker compose build php mkt && docker compose up -d php web mkt` (the worker image bakes `run.php`; it must be rebuilt together with the `api/lib` sync).
3. `cp` `nginx.conf` (never `mv`), then `docker exec thesunny-web nginx -t && docker restart thesunny-web`. Copy `thesunny.conf` into Mailcow, then `nginx -t` and `nginx -s reload` in the nginx-mailcow container, so the 52m `/api/mkt/my/mydata-upload` location is live in both.
4. Post-checks: `docker logs thesunny-mkt` shows worker rounds without errors (no PHP fatals or crash loop), and `docker exec thesunny-mkt php /app/worker/tests/render_test.php` still passes for workspace 0. Smoke-test the owner dashboard, then a member account: save a brand, add and verify a website, upload a note, an image and a PDF.

## M3 (credits, plan limits, credit packs) — operator notes
- No new containers and no new nginx locations. Members get a Credits tab on `/marketing-agent/dashboard/` (`mkt.js?v=21.6`). Workspace 0 (the owner) is never metered or limited by plans.
- `app.sqlite` is migrated additively by the web app and by the worker at start (`migrate_credits`): new tables and columns only, nothing dropped or renamed.
- Online pay stays OFF until the owner turns `online_pay` on. With it off, members see "To buy credits, write to me from the Contact page." instead of Buy buttons.

### Deploy order (M3)
1. Back up first, as in M2: `data/app.sqlite`, `data/marketing.sqlite` and `data/mkt/` (all `w<N>.sqlite`).
2. Same order as M2: sync `api/`, `www/`, `mkt-src/worker/`, copy compose and `php/Dockerfile` with `cp`, then `docker compose build php mkt && docker compose up -d php web mkt` in the same step (the worker image bakes `run.php`).
3. `docker logs thesunny-mkt` shows worker rounds without PHP fatals.

### After deploy
1. In /admin, check the Free/trial plan and set the credit settings (credit value, margin, fixed prices, platform cap, credit packs).
2. Grant test credits to a beta member (with a note) and check their Credits tab: balance split, next grant date, usage and the last 50 ledger rows.
3. Keep online pay OFF until the owner decides.

### Rollback
Restore the previous code (same order as deploy). The new tables and columns are simply ignored by the old code.

## M4 (member campaigns and mail) — operator notes
- No new containers, no nginx change and no Mailcow change. Members get a Campaigns tab (new-campaign form, request list, versions, approve or request changes) on `/marketing-agent/dashboard/` (`mkt.js?v=21.8`; `mkt-act.js?v=21.1`). Workspace 0 (the owner) is unchanged.
- Mail is still read once, in workspace 0. The worker routes each verified sender to their own workspace and sends approval mail to the member's registered, verified address, from `<brand> via Sunny AI`, with subject tag `[MA<w>-<cid>v<n>]` and act links `act.html?w=<w>&t=<token>`.
- Member APPROVE ends in "post by hand" (publishing to member accounts is M5). All AI work is paid from the member's credits.

### Deploy order (M4)
Same as M2: back up `data/app.sqlite`, `data/marketing.sqlite` and `data/mkt/`; sync `api/`, `www/`, `mkt-src/worker/`, copy compose and `php/Dockerfile` with `cp`; then in the same step `docker compose build php mkt && docker compose up -d php web mkt` (the worker image bakes `run.php`, so it must be rebuilt together with the `api/lib` sync). Then check that `docker logs thesunny-mkt` shows worker rounds without PHP fatals.

### Pre-deploy check (M4)
Paid credits and plan limits follow the `marketing-agent` row in `subscriptions`. List paying marketing users who have no active row (these would be treated as Free/trial); fix each by extending or re-granting their plan in the admin before deploying. Run against `data/app.sqlite`:
```sql
SELECT DISTINCT u.id, u.email, p.plan_id
FROM payments p JOIN plans pl ON pl.id = p.plan_id JOIN users u ON u.id = p.user_id
WHERE p.status = 'paid' AND pl.projects_json LIKE '%"marketing-agent"%'
  AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.user_id = u.id AND s.project_slug = 'marketing-agent'
                  AND s.status = 'active' AND s.ends > CAST(strftime('%s','now') AS INTEGER) AND s.plan_id IS NOT NULL);
```
An empty result means nothing to fix.

### Live checks
1. A member mail sent from Gmail (with DKIM) is routed to that member's workspace: the request shows in their Campaigns tab and the approval mail arrives at their registered address.
2. A spoofed From (sent without DKIM) is dropped with no reply.
3. The approval link with `w=` works, and the same token with a different `w` says "This link is not valid."
4. The owner flow is re-tested once (mail command, approval mail, approval link).

### Rollback
Restore the previous code (same order as deploy).

## M5 (member connections and publishing) — operator notes
- Members get a Connections tab on `/marketing-agent/dashboard/` (`mkt.js?v=21.10`), publication results (likes, comments, views, reach) on posted pieces, and a monthly report on the Overview tab (Pro and Business plans). The owner Settings page gains a "Platform (all customers)" block. Workspace 0 (the owner) is unchanged.
- `deploy/nginx.conf` changed: a new `location /marketing-agent/` repeats the security headers and adds the provider picture hosts to `img-src` (`*.fbcdn.net`, `*.fbsbx.com` for Facebook Page pictures, `yt3.ggpht.com` for YouTube channel thumbnails). Copy it with `cp` and run `docker exec thesunny-web nginx -t && docker restart thesunny-web`. No Mailcow change is needed: the new routes are under `/api/`. Still confirm that nginx passes `POST /api/mkt/meta/data-deletion` and `GET /api/mkt/deletion-status` from outside **without any login gate** (no auth_request, no basic auth, no IP allow-list): Meta calls the first one itself, and members open the second from a link.
- `app.sqlite` gains four tables, created automatically by `migrate()` on boot (additive, nothing dropped): `mkt_oauth_states`, `mkt_meta_users`, `mkt_quota`, `mkt_deletions`.

### Deploy order (M5)
1. Back up `data/app.sqlite`, `data/marketing.sqlite` and `data/mkt/` first.
2. Same order as M4: sync `api/`, `www/`, `mkt-src/worker/`; then in the same step `docker compose build php mkt && docker compose up -d php web mkt`. The worker image bakes `run.php` and `api/lib`, so rebuild the worker together with the `api/lib` sync.
3. Copy the web files, then run `node build.js` and copy its output (this includes the privacy and data-deletion pages).
4. `cp` the changed `nginx.conf`, then `docker exec thesunny-web nginx -t && docker restart thesunny-web`.
5. `docker logs thesunny-mkt` shows worker rounds without PHP fatals.

### Provider dashboards
- **Meta app dashboard:** Privacy Policy URL = `https://thesunny.in/privacy.html`. Under User data deletion choose Data Deletion Callback URL = `https://thesunny.in/api/mkt/meta/data-deletion`.
- **Google consent screen:** set the privacy policy URL to `https://thesunny.in/privacy.html`.
- Redirect URIs are unchanged.

### Platform settings (owner Settings, "Platform (all customers)")
- The review flags `mkt_meta_review` and `mkt_google_review` stay `pending` until Meta and Google approve the apps. While pending, members see the "post by hand" text and Connect is disabled.
- Turn on `mkt_meta_insight_scopes` only after Meta has approved the insight permissions.
- `mkt_yt_units_day` (default 10000) is the daily YouTube budget; an upload costs 1,600 units plus 50 per thumbnail. `mkt_yt_owner_share` (default 3) is the number of uploads a day kept for workspace 0.

### Live checks
1. A member Connect while the review is pending shows the text.
2. After the owner sets `approved` on a test member who has a Meta app role: connect, approve a campaign, and the pieces post to the member's own Page.
3. A YouTube quota wait note ("YouTube daily limit, retries after 13:30 IST") appears when `mkt_yt_units_day` is set low.
4. The Meta deletion callback test from the Meta dashboard returns a code, and the status page shows it.
5. The owner flow is tested once more.

### Rollback
Restore the previous code (same order as deploy). The new tables are simply ignored by the old code.

## M6 and launch — operator notes
- The owner gets a **Marketing** tab in `/admin`: every customer workspace as counts and statuses (no content), suspend, delete, and a content view that needs a written reason (10 to 180 characters; the member then sees "Admin viewed your workspace on <date>"). The platform knobs moved there from the owner's marketing Settings. Members can delete their own workspace from the dashboard. Workspace 0 (the owner) is untouched by all of it.
- A deleted workspace keeps a final copy for 30 days in `TS_MKT_TRASH` (default `/var/www/data/mkt-trash`, as `w<N>/db/`, `w<N>/media/`, `w<N>/mydata/`). The daily `api/cron.php` purges copies older than 30 days and sweeps lapsed workspaces (warning mail at 180 days, deletion at 210 days; a renewal clears the clock). Purchased credits are per user and survive a workspace deletion.
- `data/mkt-trash` sits inside `data/`, which is mounted at `/var/www/data` in `thesunny-php` and `thesunny-mkt` and is never web-served (nginx serves only `www/`, uploads and `mkt-media`).
- The project row `marketing-agent` stays unpublished (`projects.published = 0`) until the owner decides to launch. Until then only the emails in the app setting `mkt_beta_emails` (comma list) can use the agent.
- No new tables or compose changes. `nginx.conf` is the M5 one.

### Deploy order (M6), exactly in this order
1. Back up first, on the server, into `<backup dir>`: the rollback tarball of the deploy dir (`tar czf <backup dir>/pre-m6-<date>.tgz <deploy dir>`), plus `data/app.sqlite`, `data/marketing.sqlite` and the whole `data/mkt/` folder.
2. Phase 2 checks, so nothing is cut off mid-flight: no versions in status `sent` waiting on a reply for a campaign that is about to be re-sent, and no `posting` rows (`SELECT COUNT(*) FROM publications WHERE status = 'posting'` in `marketing.sqlite` and in each `data/mkt/w<N>.sqlite` must be 0). If one is open, wait a few minutes and check again.
3. Sync `api/` and `www/` (run `node build.js` first and copy its output), sync `mkt-src/worker/`, then `docker compose build php mkt && docker compose up -d php web mkt`. The worker image bakes `run.php` and `api/lib`, so it must be rebuilt together with the `api/lib` sync. Copy `nginx.conf` (unchanged since M5, copy it anyway so the live file is the repo file), then `docker exec thesunny-web nginx -t && docker restart thesunny-web`.
4. Create the trash folder: `mkdir -p <deploy dir>/data/mkt-trash && chown 82:82 <deploy dir>/data/mkt-trash && chmod 0750 <deploy dir>/data/mkt-trash` (uid 82 is what both `thesunny-php` and `thesunny-mkt` run as on Alpine; the host's `www-data` is uid 33 and would stop the container creating `w<N>` folders). Check that nginx cannot serve it: a request for `<site url>/mkt-trash/` and for `<site url>/data/mkt-trash/` must be 403 or 404, never a listing.
5. Run the cron once by hand: `docker exec -u 82 thesunny-php php /var/www/api/cron.php` (`-u 82` so folders it creates under `mkt-trash` are not root-owned). Also change the daily cron line in the host crontab to the same `docker exec -u 82 thesunny-php php /var/www/api/cron.php` at deploy. It must end without a PHP fatal, and `docker logs thesunny-mkt` shows worker rounds without fatals.
6. Beta access: in owner Settings (app setting `mkt_beta_emails`) add the two test member emails, comma separated. Leave the project unpublished.
7. Run the two-member isolation script against the live site from your own machine, with the two test members' logins in environment variables (never in a file in the repo): `E2E_BASE=<site url> E2E_A_EMAIL=<a> E2E_A_PASS=<a pass> E2E_B_EMAIL=<b> E2E_B_PASS=<b pass> node tests/e2e-mkt.js`. First give test account B one campaign, one My Data file and one website, so nothing is skipped (a skipped check prints a SKIP line and the last line says how many were skipped). Every line must say PASS and none SKIP (exit code 0); it creates nothing and changes nothing. Then test the owner flow once (mail command, approval mail, approval link), and open `/admin` Marketing to see the two test workspaces.
8. Rollback: stop `thesunny-mkt` and `thesunny-php`, restore the tarball from step 1 (code), and if the databases must go back as well, restore `data/app.sqlite`, `data/marketing.sqlite` and `data/mkt/` from the same backup. Then start them. M6 adds no tables, so the old code runs on the new data. A workspace deleted meanwhile can be restored from `data/mkt-trash/w<N>/` within 30 days.

### Live checks (M6)
1. A test member sees only their own workspace; the isolation script is all PASS.
2. Admin Marketing list shows counts only; the content view asks for a reason and the member then sees the "Admin viewed your workspace" line.
3. A member deletes a throwaway workspace: it disappears from the list and `data/mkt-trash/w<N>/` holds the copy.

### Test on the server's PHP version too
The server image (`thesunny-php:3`, also the base of `thesunny-mkt:1`) runs PHP 8.3. A local PHP of another version can hide bugs: on PHP 8.3, `PDO::inTransaction()` does not see a transaction begun with `exec('BEGIN IMMEDIATE')` (PHP 8.4+ does), which broke every member credit hold on the first live run while the local suite was green. Before each deploy, also run the PHP suite in a throwaway container from the server image (no network, nothing live touched):
```sh
# copy api/ worker/ tests/ deploy/ site/fonts/ to /tmp/x on the server, then
docker run --rm --network none -v /tmp/x:/w -w /w thesunny-php:3 php -d memory_limit=1G tests/run.php
```
Other lessons from the M6 deploy:
- `thesunny-mkt` is a long-running PHP process: after any `api/lib` or `worker/` sync, rebuild and restart it (`docker compose build mkt && docker restart thesunny-mkt`), or it keeps running the old code.
- The `mkt_workspaces` table is created by the web app's migration on its first request. Until one request has hit `/api/`, the worker logs "workspace list unavailable, serving the owner only" (harmless, owner-only).
- The server has no `sqlite3` binary: run checks and backups through PHP in the container, e.g. `docker exec -u 82 thesunny-php php -r '...'` with `VACUUM INTO` for a consistent copy.
