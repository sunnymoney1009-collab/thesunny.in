# Marketing SaaS M2: rulings and carry-over items

Branch: marketing-saas. M2 commits run from 3e10690 to 19ff478. At 19ff478 the suites gave PHP 786 passed, node 142 passed.
Plan: docs/superpowers/plans/2026-12-27-marketing-saas-m2-brand-website-mydata.md.

## Rulings made during execution
Each ruling is followed by its cost if wrong.

- **Workspace 0 (owner) stays byte-for-byte.**
  - Brand text is flattened only for members (`mkt_brand_flat`).
  - gd re-encoding and the new upload types (TXT, DOCX, MP4/MOV) apply only when w > 0. The owner's My Data types and messages are exactly as they were before M2.
  - Cost if wrong: owner images keep their metadata, as before M2.
- **Fetcher.**
  - Any curl error returns null, and so does a body over the cap. The crawler never indexes partial pages.
  - Scheme, host and port must match the origin. The only exception is the http→https upgrade.
  - There is a 15 s deadline across all hops.
  - Cost if wrong: large pages are skipped.
- **Member images.**
  - The cap is 16 MP, checked before decode. Larger images get "Image is too large (16 megapixels max). Please resize it."
  - The JPEG EXIF orientation is applied with a small parser.
  - Cost if wrong: very large photos must be resized by the member.
- **Crawler.**
  - There is a 150 s budget per refresh, and MKT_STOP is honoured.
  - A site that is down keeps its pages. `robots.txt` `Disallow: /` purges them.
  - Sites skipped by the page cap keep their pages.
  - Failures are written to `websites.last_error`.
  - A redirect to another host gives "Your site redirects to <url>. Please add that address instead."
- **Worker.**
  - It recovers jobs in every workspace at start.
  - While a member job runs, the owner's status stays alive through a ws0 marker (`member_job`).
- **UI.** PDF and DOCX files show only a Download link, because CSP sandbox blocks the inline viewer. TXT, images and video are previewed inline.
- **Existing test changed.** The stale pack-zip test now expects `02-ig_post/*`. The piece order `(slot_at, id)` has been deliberate since 812e074. It now runs because `tests/run.sh` loads the zip extension.

## Parked by the final review (open)
- **Verify skips DNS when the home page redirects off-host.** Better: try DNS first, then show the redirect message (M6).
- **Port-change redirect advice cannot be followed**, because `mkt_norm_website` strips ports (M6).
- **A failed ws0 job recovery no longer stops the worker from starting.** It is logged and the worker keeps going. Consider rethrowing for w = 0 before deploy.
- **Wrong label when the page cap runs out mid-site:** it says "No pages could be read".

## Carry-over by milestone
### M3: credits and limits
- Storage cap and site add are check-then-insert races.
- The owner PDO is reopened and migrated every round once members exist. Cache it per workspace.

### M4: member campaigns and mail
- **Brand and render**
  - `mydata_files` ids are reused, so `brand_logo` can end up pointing at a PDF. Clear `brand_logo` when the file is deleted, and check `kind='image'` at render.
  - `render_piece` uses the logo row without checking kind or whether the file exists.
  - The member default bg prompt still names navy, blue and purple.
- **Worker and jobs**
  - A BudgetException from a member job would mail the member's `owner_emails`. Guard this before AI jobs open to members.
  - Refused `notify_fail` rows clutter the member jobs list.
- **Crawler**
  - A slow primary site always hits the 150 s budget, so later pages and the extra site are never refreshed. It needs a resume cursor.
  - `mkt_url_in_origins` runs one query per image. Hoist it.
- **Brand API and mail**
  - `mkt_brand()` is called repeatedly; cache it in a local.
  - A brand POST overwrites every key.
  - Mail From/Reply-To and the cross-brand mail-leak test.
- **My Data**
  - No video Range support.
  - Animated WebP is rejected.

### M6: admin, security suite and launch
- **Tests to add**
  - The website-* HTTP handlers, the urls newline split and the 20-link cap.
  - Overview `website_verified`, a cross-workspace site id, and meta-wins-over-DNS order.
  - A site with `verified_at` set to NULL.
- **Re-verification and parsing**
  - A failed re-verify keeps `verified_at`. Add periodic re-verification.
  - `<head>` detection takes the first `<head>` anywhere.
  - Sitemap and extra URLs are not normalised. Fragment and query-only links, and host case, are not normalised before dedupe.
  - `robots.txt` Allow lines, wildcards and query strings are ignored, and a `Sitemap:` line ends a group.
  - A nested sitemapindex is crawled as pages; this only uses up the page cap.
- **Fetcher**
  - Teredo and `64:ff9b:1::/48` are not unwrapped.
  - A `curl_init` failure is not handled.
  - The DNS lookup is not bounded by the fetch deadline.
  - Trailing-dot hosts are rejected.
  - URL refs are not fully RFC 3986.
  - The redirect-to-private test passes through the host check.
- **Misc**
  - The contact_email 120-character cap is not in the spec.

### Before launch / live checks
- After deploy, run one real member verify and crawl against a site that redirects to www, and one that serves www directly. This exercises curl with the Alpine CA bundle and the IPv6 `CURLOPT_RESOLVE` form.
- Watch the owner dashboard worker status while a member crawl runs.
- Open the member dashboard tabs in a real browser. Only the vm smoke test has covered them so far.

### Small or accepted
- The kb list has no LIMIT.
- Upload rate limit counts failed uploads.
- No transaction around the insert and `kb_upsert`.
- The overview is fetched twice.
- The ws0 log text changed.
- Smoke-test gaps: kb rows, the used-null path, flash text.
- On Windows a single-test run ends with a shutdown unlink fatal on w1.sqlite. It is test-only.
