# thesunny.in Projects Catalogue (SaaS Phase 2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** "Explore My Software" and a details page per project are rendered live from the database, and the owner edits every project (text, features, FAQ, logo, screenshots, video) from the admin panel without a rebuild.

**Architecture:** The `projects` table gains the content columns. A new PHP front controller `api/page.php` renders `/projects.html`, `/p/<slug>` and `/sitemap.xml` server-side (indexable), wrapping its HTML in a page shell that `build.js` generates (`api/tpl/shell.html`), so the header, footer and CSS stay identical to the static pages. Admin uploads are re-encoded to WebP with GD and stored in `/opt/thesunny/uploads`, served read-only by nginx at `/uploads/`.

**Tech Stack:** PHP 8.3 (+ GD with WebP/JPEG/PNG, new custom image), SQLite, existing test runner `sh tests/run.sh`, Node 24 `build.js` + `node --test tests/*.test.js`, nginx.

**Spec:** `docs/superpowers/specs/2026-12-25-saas-platform-design.md` — section B (Projects) and Phase 2.

## Global Constraints
- Project kinds: `saas` | `demo` | `case` | `soon` (spec B). Card buttons by kind: saas → Live Demo + Start free trial / Open; demo → Live demo (+ Start free trial while trial-eligible, see Ruling P2); case → Read case study; soon → greyed, no button.
- Project fields (spec B): logo, screenshots (list), video URL, features, benefits, tech stack, FAQ, docs URL, kind, trial-eligible flag, app host, demo host — plus title, blurb, long description, published, sort.
- `/projects.html` heading `Explore My Software`; details at `/p/<slug>`; each details page: overview, features, benefits, screenshots, video, technology stack, FAQ, buttons Start free trial (→ `/signup.html`), Login (→ `/login.html`), Live demo (→ `https://<demo_host>/`).
- No duplicate projects: the 5 apps keep one record each; their old case-file text becomes the "How it was built" section of their own details page. Cases stay: Remote Access Portal, Automated Tally Backup, Company Mail Server → Cloud (Business Email Hosting). Excluded entirely: MarketLens, PDF tools, Samanvay.
- Uploads: PNG, JPEG or WebP in; ≤ 3 MB; ≤ 6000×6000 px; re-encoded to WebP (logo max 512 px wide, screenshot max 1600 px wide, quality 85); random file name `<slug>-<16 hex>.webp`; no SVG, no GIF. At most 8 screenshots per project.
- Every value printed into HTML goes through `h()` (htmlspecialchars, ENT_QUOTES). Video only as YouTube, id matched `^[A-Za-z0-9_-]{11}$`, embedded from `https://www.youtube-nocookie.com/embed/<id>`.
- Same look as Phase 1 (`site/css/style.css` classes only; small additions allowed in style.css). Public pages English. No inline `<script>` except ld+json.
- Admin actions only through the existing admin session + CSRF (`require_admin(true)`).
- Never Endolite customer data; demo content stays as today. Server changes only after the owner's OK, backup first.
- Ruling P1 (planner): the home page software preview stays static from `build.js` (5 fixed cards linking to `/p/<slug>`); only `/projects.html` and `/p/*` are live from the DB — cost if wrong: an admin edit of a blurb shows on Projects but not on Home until the next build.
- Ruling P2 (planner): demo-kind cards keep "Start free trial" next to "Live demo", because the trial is what unlocks the demo hosts today (auth gate) — cost: none; spec's "demo → Live Demo" is read as the minimum.

## Review Focus
1. Project text containing `<script>`, quotes or `&` typed by the admin must show as text on `/projects.html` and `/p/<slug>`, never run. → Task 2 test `catalogue escapes admin text`, Task 3 test `details escapes every field`.
2. Unknown or unpublished slug (`/p/nope`, `/p/../etc`) must give the normal 404 page with HTTP 404, not a PHP error. → Task 3 test `unknown slug 404`.
3. An upload that is really a PHP/HTML file renamed `.png`, or a 20 MB photo, must be refused with a clear message and nothing written to disk. → Task 4 tests `upload rejects fake png`, `upload rejects too big`.
4. A non-YouTube or malformed video URL must be refused at save time, never embedded. → Task 1 test `save rejects bad video url`.
5. Existing members and plans must keep working after the table rebuild (plans reference project slugs; demo access check uses `host`). → Task 1 test `migration keeps rows and slugs`.

---

## File Structure
- `api/lib/db.php` — modify: projects migration (rebuild for new kind + columns), richer seed.
- `api/lib/projects.php` — create: `project_get`, `projects_public`, `projects_admin`, `project_save`, `project_image_add`, `project_image_delete`, `youtube_id`.
- `api/lib/uploads.php` — create: `image_store`.
- `api/lib/pages.php` — create: `h`, `render_shell`, `page_catalogue`, `page_project`, `page_sitemap`, `page_404`.
- `api/page.php` — create: front controller for `/projects.html`, `/projects`, `/p/<slug>`, `/sitemap.xml`.
- `api/lib/router.php` — modify: admin project routes.
- `api/lib/access.php` — modify only if it reads `projects.host` (keep working with the renamed/added columns).
- `api/tpl/shell.html` — generated by `build.js`.
- `build.js` — modify: emit shell, stop writing `projects.html` and `sitemap.xml`, home preview links to `/p/<slug>`.
- `site/js/admin.js`, `build.js` (admin page markup) — Projects tab.
- `deploy/php/Dockerfile`, `deploy/docker-compose.yml`, `deploy/nginx.conf` — GD image, uploads volume, routes.
- Tests: `tests/projects_test.php`, `tests/uploads_test.php`, `tests/pages_test.php`, additions to `tests/site.test.js`. `tests/run.sh` loads `-d extension=gd` and `-d extension=fileinfo`.

### Task 1: Projects data model

**Files:**
- Modify: `api/lib/db.php`, `tests/run.sh`
- Create: `api/lib/projects.php`, `tests/projects_test.php`

**Interfaces:**
- Produces: table `projects(slug PK, title, kind CHECK IN ('saas','demo','case','soon'), blurb, body, logo, screenshots_json '[]', video_url, features_json '[]', benefits_json '[]', tech_json '[]', faq_json '[]' (list of {q,a}), docs_url, trial_eligible INT 0/1, app_host, host (= demo host, name kept), published INT 1, sort, case_json '{}' ({status, points[], text}), updated_at)`.
- `project_get(string $slug, bool $withDrafts = false): ?array` — decoded lists (`screenshots`, `features`, `benefits`, `tech`, `faq`, `case`), ints cast.
- `projects_public(): array` — published only, ordered by sort, same shape.
- `projects_admin(): array` — all rows, same shape.
- `project_save(array $in): array` — `['ok'=>true,'slug'=>…]` or `['ok'=>false,'msg'=>…]`. Input: `slug` (`^[a-z0-9-]{2,40}$`, new slug creates, existing updates), `title` (2–80), `kind`, `blurb` (≤ 240), `body` (≤ 4000), `features`/`benefits`/`tech` as newline text (≤ 20 lines, each ≤ 160), `faq` as lines `question :: answer` (≤ 15), `video_url`, `docs_url` (must be `https://`), `trial_eligible`, `app_host`/`host` (hostname `^[a-z0-9.-]+\.[a-z]{2,}$` or empty), `published`, `sort`. Never touches `logo`/`screenshots` (Task 4 owns those).
- `youtube_id(string $url): ?string` — accepts `https://www.youtube.com/watch?v=ID`, `https://youtu.be/ID`, `https://www.youtube.com/embed/ID`; else null.

- [ ] **Step 1: Write the failing tests** in `tests/projects_test.php`:

```php
function test_migration_keeps_rows_and_slugs() { // old-shape table → migrate → same slugs, titles, host; kind 'saas' now insertable
  $db = old_shape_db_with_rows(); migrate($db); seed($db);
  assert_eq(['endosmart-erp','gst-bill','hrms','mail-migration','remote-portal','tally-backup','tally-web','tview'], $db->query('SELECT slug FROM projects ORDER BY slug')->fetchAll(PDO::FETCH_COLUMN));
  assert_eq('bill.thesunny.in', project_get('gst-bill')['host']);
  $db->exec("UPDATE projects SET kind='saas' WHERE slug='gst-bill'"); assert_eq('saas', project_get('gst-bill')['kind']);
}
function test_seed_fills_content() { $p = project_get('gst-bill'); assert_true(count($p['features']) >= 4); assert_true(count($p['tech']) >= 3); assert_eq(1, $p['trial_eligible']); }
function test_demo_projects_carry_their_case_text() { assert_true(str_contains(project_get('tview')['case']['text'], 'Windows agent')); assert_eq(null, project_get('receivables')); }
function test_save_creates_and_updates() { assert_eq(true, project_save(base_in(['slug'=>'inventory','title'=>'Inventory','kind'=>'soon']))['ok']); assert_eq('soon', project_get('inventory', true)['kind']); }
function test_save_rejects_bad_slug() { assert_eq(false, project_save(base_in(['slug'=>'../x']))['ok']); assert_eq(false, project_save(base_in(['slug'=>'A']))['ok']); }
function test_save_rejects_bad_video_url() { assert_eq(false, project_save(base_in(['video_url'=>'https://evil.com/watch?v=abcdefghijk']))['ok']); assert_eq(false, project_save(base_in(['video_url'=>'javascript:alert(1)']))['ok']); }
function test_save_parses_faq_lines() { project_save(base_in(['faq'=>"Is it free? :: Yes, 90 days.\nbroken line"])); assert_eq([['q'=>'Is it free?','a'=>'Yes, 90 days.']], project_get('gst-bill')['faq']); }
function test_youtube_id_forms() { foreach (['https://youtu.be/dQw4w9WgXcQ','https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=3','https://www.youtube.com/embed/dQw4w9WgXcQ'] as $u) assert_eq('dQw4w9WgXcQ', youtube_id($u)); assert_eq(null, youtube_id('https://youtube.com.evil.io/watch?v=dQw4w9WgXcQ')); }
function test_unpublished_hidden_from_public() { project_save(base_in(['slug'=>'draft-x','title'=>'Draft','kind'=>'soon','published'=>0])); assert_eq(null, project_get('draft-x')); assert_true(!in_array('draft-x', array_column(projects_public(), 'slug'), true)); }
```
  `old_shape_db_with_rows()` builds the current (pre-Phase-2) `projects` table and the 8 seed rows in a fresh in-memory DB; `base_in()` returns a valid save input for `gst-bill` merged with overrides.

- [ ] **Step 2: Run** `sh tests/run.sh projects` — Expected: FAIL (functions missing).
- [ ] **Step 3: Implement.** Migration: if `projects` lacks `body`, rebuild in a transaction (`CREATE projects_new … ; INSERT … SELECT … ; DROP; RENAME`), keeping `host` as the demo host and copying old `image` into `logo`. Seed content: move the texts now in `build.js` (`demos` blurbs, the 6 case files' points, tags, status words) into the seed — features from the case points, tech from the tags, `case_json` from the case file of the same app (Receivables → `tview`, ERP → `endosmart-erp`, HRMS → `hrms`), `trial_eligible=1` for the 5 apps, `0` for cases. Fill content only where a row's `features_json` is `'[]'` so the owner's later edits are never overwritten. Add `-d extension=gd -d extension=fileinfo` to `tests/run.sh`. Keep existing readers working: `catalogue()` in `api/lib/member.php` selects `logo AS image` (API shape unchanged); `demo_slugs()` in `api/lib/access.php` and the project list in `me()` use `kind IN ('saas','demo')` so a project switched to `saas` keeps its member access. Add test `test_saas_kind_still_allowed_for_trial_member` (create trial user, set `gst-bill` kind to `saas`, `allowed($u,'gst-bill')` stays true).
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all PASS (83 old + new).
- [ ] **Step 5: Commit** — `git add api tests && git commit -m "projects: content columns, saas kind, editable model"`

### Task 2: Page shell + live catalogue + sitemap

**Files:**
- Create: `api/lib/pages.php`, `api/page.php`, `tests/pages_test.php`
- Modify: `build.js` (emit `api/tpl/shell.html`; drop `pages.projects` and the sitemap writer; home preview cards link to `/p/<slug>`), `tests/site.test.js` (projects.html is no longer a static page: move its assertions to `tests/pages_test.php`)

**Interfaces:**
- Consumes: `projects_public()`.
- Produces: `api/tpl/shell.html` = full page from `head()`+`foot()` with placeholders `{{TITLE}}`, `{{DESC}}`, `{{CANONICAL}}`, `{{PAGE}}` (data-page for nav active), `{{HEAD_EXTRA}}`, `{{BODY}}`. `h(?string $s): string`. `render_shell(string $title, string $desc, string $path, string $body, string $headExtra = '', bool $index = true): string` (title/desc escaped inside; canonical `https://thesunny.in` + path; `noindex` meta when `$index` false). `page_catalogue(): string`. `page_sitemap(): string` (static public URLs + `/blog/` + blog posts found in `site`-built list passed by build into `api/tpl/sitemap-static.txt` + `/p/<slug>` for published projects). `page_404(): string`. `api/page.php` dispatch: `GET /projects`, `/projects.html` → catalogue; `/sitemap.xml` → sitemap (Content-Type `application/xml`); else 404 page with status 404.

- [ ] **Step 1: Write the failing tests** (`tests/pages_test.php`):

```php
function test_catalogue_lists_published_projects_by_kind() { $h = page_catalogue(); assert_true(str_contains($h, 'id="explore"')); assert_true(str_contains($h, 'Explore My Software')); assert_eq(5, substr_count($h, 'class="badge badge-trial">FREE 90 DAYS<')); assert_true(str_contains($h, 'href="/p/gst-bill"')); assert_true(str_contains($h, 'href="https://bill.thesunny.in/"')); }
function test_catalogue_case_cards_read_case_study() { assert_true(str_contains(page_catalogue(), 'href="/p/remote-portal"')); }
function test_catalogue_soon_card_has_no_button() { project_save(base_in(['slug'=>'inventory','title'=>'Inventory','kind'=>'soon','trial_eligible'=>0,'host'=>''])); $h = page_catalogue(); assert_true(preg_match('~<article[^>]*card-soon[^>]*>(?:(?!</article>).)*Inventory(?:(?!</article>).)*</article>~s', $h, $m) === 1); assert_true(!str_contains($m[0], '<a class="btn')); }
function test_catalogue_escapes_admin_text() { project_save(base_in(['title'=>'<script>x</script> & "q"'])); $h = page_catalogue(); assert_true(!str_contains($h, '<script>x</script>')); assert_true(str_contains($h, '&lt;script&gt;x&lt;/script&gt; &amp; &quot;q&quot;')); }
function test_catalogue_has_softwareapplication_ld() { preg_match('~<script type="application/ld\+json">(.*?)</script>~s', page_catalogue(), $m); $j = json_decode($m[1], true); assert_eq(5, count(array_filter($j['@graph'], fn($x) => $x['@type'] === 'SoftwareApplication'))); }
function test_shell_menu_and_canonical() { $h = render_shell('T', 'D', '/projects.html', '<h1>x</h1>'); assert_true(str_contains($h, '<link rel="canonical" href="https://thesunny.in/projects.html">')); assert_true(str_contains($h, 'EXPLORE ALL SOFTWARE – START FREE 90-DAY TRIAL')); }
function test_sitemap_lists_projects_and_static_pages() { $x = page_sitemap(); foreach (['https://thesunny.in/','https://thesunny.in/projects.html','https://thesunny.in/blog/','https://thesunny.in/p/gst-bill','https://thesunny.in/p/remote-portal'] as $u) assert_true(str_contains($x, "<loc>$u</loc>"), $u); assert_true(!str_contains($x, 'desk')); }
```

- [ ] **Step 2: Run** `node build.js && sh tests/run.sh pages` — Expected: FAIL.
- [ ] **Step 3: Implement.** Catalogue reuses the Phase 1 card markup (same classes: `card card-3d`, `badge badge-trial`, `btn btn-primary` / `btn-ghost`), adds `data-demo-host` on trial buttons as today (account.js swaps them to "Open demo →" for members), title links to `/p/<slug>`, logo image when set (else the icon emoji kept in a `logo_emoji` fallback map in pages.php for the 8 seeded slugs). Sections: Explore My Software (saas + demo), Case studies (case), Coming soon (soon, only if any). The JSON-LD moves here from `build.js`. `build.js` writes `api/tpl/shell.html` and `api/tpl/sitemap-static.txt` (one URL per line: the static public pages + blog URLs) and no longer writes `site/projects.html` / `site/sitemap.xml` (delete those generated files from git).
- [ ] **Step 4: Run** `node build.js && node --test tests/*.test.js && sh tests/run.sh` — Expected: all PASS.
- [ ] **Step 5: Local check** — dev router (`php -d extension_dir=C:/php/ext -d extension=pdo_sqlite -d extension=openssl -d extension=mbstring -d extension=gd -d extension=fileinfo -S 127.0.0.1:8798 tests/dev-router.php`): extend `tests/dev-router.php` so `/projects`, `/projects.html`, `/p/*`, `/sitemap.xml` go to `api/page.php`; open `/projects.html` dark + light, 360 + 1280 px. Stop only your own server PID.
- [ ] **Step 6: Commit** — `git add -A api build.js site tests && git commit -m "projects: live catalogue + sitemap rendered from the database"`

### Task 3: Project details page `/p/<slug>`

**Files:**
- Modify: `api/lib/pages.php`, `api/page.php`, `site/css/style.css` (gallery, FAQ, video frame only if needed)
- Test: `tests/pages_test.php`

**Interfaces:**
- Consumes: `project_get()`, `render_shell()`, `youtube_id()`.
- Produces: `page_project(string $slug): ?string` (null → caller sends 404). Route `GET /p/<slug>` with slug matched `^[a-z0-9-]{2,40}$` before lookup.

- [ ] **Step 1: Write the failing tests:**

```php
function test_details_sections() { $h = page_project('gst-bill'); foreach (['<h1','Features','Benefits','Screenshots','Technology','Frequently asked questions','href="/signup.html"','href="/login.html"','href="https://bill.thesunny.in/"'] as $s) assert_true(str_contains($h, $s), $s); assert_eq(1, substr_count($h, '<h1')); }
function test_details_case_project_has_no_trial_button() { $h = page_project('remote-portal'); assert_true(!str_contains($h, 'href="/signup.html"')); assert_true(str_contains($h, 'How it was built')); }
function test_details_video_embed_only_youtube_nocookie() { project_save(base_in(['video_url'=>'https://youtu.be/dQw4w9WgXcQ'])); assert_true(str_contains(page_project('gst-bill'), 'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"')); }
function test_details_escapes_every_field() { project_save(base_in(['title'=>'<b>T</b>','blurb'=>'"><img src=x onerror=1>','features'=>'<i>f</i>','faq'=>'<q> :: <a>'])); $h = page_project('gst-bill'); assert_true(!preg_match('~<(b|i|q|img)\b~', strip_tags_except_layout($h))); }
function test_unknown_slug_404() { assert_eq(null, page_project('nope')); assert_eq(null, page_project('../etc')); [$code, $html] = dispatch_page('GET', '/p/nope'); assert_eq(404, $code); assert_true(str_contains($html, '<h1')); }
function test_details_canonical_and_ld() { $h = page_project('tview'); assert_true(str_contains($h, 'href="https://thesunny.in/p/tview"')); assert_true(str_contains($h, '"@type":"SoftwareApplication"')); }
```
  `dispatch_page(string $method, string $uri): array` — `[int $status, string $html]`, the pure part of `api/page.php` (page.php only echoes it with headers). `strip_tags_except_layout()` is a test helper that removes the shell and known layout tags, leaving content.

- [ ] **Step 2: Run** `sh tests/run.sh pages` — Expected: FAIL.
- [ ] **Step 3: Implement** the page: hero (logo, title, blurb, kind badge, FREE 90 DAYS badge if trial-eligible, buttons per kind), overview (`body` as paragraphs, escaped, blank line = new paragraph), Features / Benefits (`.card-3d` lists), Screenshots (`.grid-2` of `<img loading="lazy" width height alt="<title> screenshot N">`), Video (16:9 iframe `title="<title> video" allow="encrypted-media; picture-in-picture" referrerpolicy="strict-origin-when-cross-origin"`), Technology (chips), How it was built (case text + points, if any), FAQ (`<details><summary>`), bottom CTA band. Section left out when empty. Description meta = blurb (pad from body to ≥ 70 chars if shorter).
- [ ] **Step 4: Run** `sh tests/run.sh && node --test tests/*.test.js` — Expected: all PASS.
- [ ] **Step 5: Local check** — `/p/gst-bill`, `/p/remote-portal`, `/p/nope` in dark + light, 360 + 1280 px.
- [ ] **Step 6: Commit** — `git commit -am "projects: details page per project"`

### Task 4: Image uploads (logo + screenshots)

**Files:**
- Create: `api/lib/uploads.php`, `tests/uploads_test.php`
- Modify: `api/lib/projects.php`, `api/lib/router.php`

**Interfaces:**
- Produces: `image_store(string $tmpPath, int $size, string $role /* 'logo'|'shot' */, string $slug): array` → `['ok'=>true,'file'=>'<slug>-<16hex>.webp','w'=>int,'h'=>int]` or `['ok'=>false,'msg'=>…]`; directory from env `TS_UPLOADS` (default `/var/www/uploads`). `project_image_add(string $slug, string $role, array $stored): array` (logo replaces old logo and deletes its file; shots append, max 8). `project_image_delete(string $slug, string $file): array` (removes from list + disk; `file` must match `^[a-z0-9-]+-[a-f0-9]{16}\.webp$`). Screenshots stored in `screenshots_json` as `[{file,w,h}]`; logo as file name.
- Routes (admin, CSRF): `GET /api/admin/projects` → `projects_admin()`; `POST /api/admin/project-save` → `project_save()`; `POST /api/admin/project-upload` (multipart: `slug`, `role`, `image`) → `image_store` + `project_image_add`; `POST /api/admin/project-image-delete` (`slug`, `file`).

- [ ] **Step 1: Write the failing tests** (`tests/uploads_test.php`; images made with GD in the test into the system temp dir; `TS_UPLOADS` set to a fresh temp dir per test):

```php
function test_upload_png_becomes_webp() { $r = image_store(make_png(800, 500), filesize(...), 'shot', 'gst-bill'); assert_eq(true, $r['ok']); assert_true(preg_match('~^gst-bill-[a-f0-9]{16}\.webp$~', $r['file']) === 1); assert_eq('image/webp', mime_content_type(upl($r['file']))); }
function test_upload_resizes_wide_shot_to_1600() { $r = image_store(make_jpeg(3000, 1500), …, 'shot', 'gst-bill'); assert_eq(1600, $r['w']); assert_eq(800, $r['h']); }
function test_upload_logo_max_512() { assert_eq(512, image_store(make_png(1000, 1000), …, 'logo', 'gst-bill')['w']); }
function test_upload_rejects_fake_png() { $f = tmp_with("<?php echo 1; ?>"); assert_eq(false, image_store($f, filesize($f), 'shot', 'gst-bill')['ok']); assert_eq([], glob(upl('*'))); }
function test_upload_rejects_too_big() { $f = make_png(100, 100); assert_eq(false, image_store($f, 3 * 1024 * 1024 + 1, 'shot', 'gst-bill')['ok']); }
function test_upload_rejects_svg_and_gif() { foreach ([tmp_with('<svg xmlns="http://www.w3.org/2000/svg"/>'), make_gif(10, 10)] as $f) assert_eq(false, image_store($f, filesize($f), 'shot', 'gst-bill')['ok']); }
function test_ninth_screenshot_refused() { for ($i = 0; $i < 8; $i++) project_image_add('gst-bill', 'shot', image_store(make_png(50, 50), …, 'shot', 'gst-bill')); assert_eq(false, project_image_add('gst-bill', 'shot', image_store(make_png(50, 50), …, 'shot', 'gst-bill'))['ok']); }
function test_logo_replace_deletes_old_file() { $a = image_store(make_png(64,64), …, 'logo', 'gst-bill'); project_image_add('gst-bill','logo',$a); $b = image_store(make_png(64,64), …, 'logo', 'gst-bill'); project_image_add('gst-bill','logo',$b); assert_true(!file_exists(upl($a['file']))); assert_eq($b['file'], project_get('gst-bill')['logo']); }
function test_image_delete_rejects_path_tricks() { assert_eq(false, project_image_delete('gst-bill', '../data/app.sqlite')['ok']); }
function test_upload_route_requires_admin() { login_as(); assert_eq(401, call('route', 'POST', '/api/admin/project-upload')['_status']); }
```
  (`…` = the file's real size; `call()` and `login_as()` are the existing helpers used in `tests/admin_test.php`.)

- [ ] **Step 2: Run** `sh tests/run.sh upload` — Expected: FAIL.
- [ ] **Step 3: Implement.** Order: size check → `getimagesize()` type in {PNG, JPEG, WEBP} and dims ≤ 6000 → `imagecreatefrom*` (failure = refuse) → scale down keeping ratio → `imagewebp(…, 85)` to `<dir>/<file>.tmp` → `rename`. Never keep the original bytes. In the router, read `$_FILES['image']` (check `UPLOAD_ERR_OK`, `is_uploaded_file`) and pass `tmp_name` + `size`.
- [ ] **Step 4: Run** `sh tests/run.sh` — Expected: all PASS.
- [ ] **Step 5: Commit** — `git add api tests && git commit -m "projects: admin image uploads re-encoded to webp"`

### Task 5: Admin "Projects" tab

**Files:**
- Modify: `build.js` (admin page: add tab button `data-tab="projects"`), `site/js/admin.js`, `site/css/style.css` (small form/table bits if needed)
- Test: `tests/site.test.js`

**Interfaces:**
- Consumes: the four admin routes from Task 4 (multipart upload sent with `FormData` + the admin `X-CSRF` header the existing `api()` helper adds — extend the helper for FormData bodies).

- [ ] **Step 1: Write the failing test:** `admin page has projects tab` — `admin.html` contains `data-tab="projects"`; `admin.js` contains `projects:` in the `tabs` object and calls `project-upload`.
- [ ] **Step 2: Run** `node --test tests/*.test.js` — Expected: FAIL.
- [ ] **Step 3: Implement** the tab: table of projects (sort, title, kind, published, trial, Edit); "Add project" button; edit form with every Task 1 field (lists as one-per-line textareas, FAQ as `question :: answer` lines, with a hint line under each), Save → `project-save`; logo box (current logo + file input + Upload), screenshots grid (thumbnail + Delete each, file input + Upload, "8 max"), "View page" link to `/p/<slug>` in a new tab. All values put into the DOM via the existing `esc()`. Errors shown with the existing `msg()`.
- [ ] **Step 4: Run** `node --test tests/*.test.js && sh tests/run.sh` — Expected: PASS.
- [ ] **Step 5: Local check** — log in to local admin (create a local admin row through a one-off PHP CLI call with a known test password + TOTP secret; do not commit it), add a project, upload a PNG logo and two screenshots, delete one, edit FAQ, view `/p/<slug>`. Stop only your own server PID.
- [ ] **Step 6: Commit** — `git commit -am "admin: projects tab with editor and uploads"`

### Task 6: Server config + go live (owner OK required)

**Files:**
- Create: `deploy/php/Dockerfile`
- Modify: `deploy/docker-compose.yml`, `deploy/nginx.conf`

- [ ] **Step 1: Write config.** Dockerfile: `FROM php:8.3-fpm-alpine`, install `libpng-dev libjpeg-turbo-dev libwebp-dev`, `docker-php-ext-configure gd --with-jpeg --with-webp`, `docker-php-ext-install gd`. Compose `php`: `build: ./php`, `image: thesunny-php:2`, add volume `./uploads:/var/www/uploads`, env `TS_UPLOADS=/var/www/uploads`; `web`: add `./uploads:/usr/share/nginx/uploads:ro`. nginx: `location ~ ^/(projects(\.html)?|p/[a-z0-9-]{2,40}|sitemap\.xml)$` → fastcgi `SCRIPT_FILENAME /var/www/api/page.php`; `location ^~ /uploads/ { alias /usr/share/nginx/uploads/; location ~* \.webp$ { expires 30d; add_header X-Content-Type-Options nosniff always; add_header Content-Security-Policy "default-src 'none'" always; } return 404; }`; `location = /api/admin/project-upload { client_max_body_size 4m; … same fastcgi as /api/ }`; on the `/p/` location add `frame-src https://www.youtube-nocookie.com` to the CSP.
- [ ] **Step 2:** `node build.js && node --test tests/*.test.js && sh tests/run.sh` — Expected: all green. Commit `deploy`.
- [ ] **Step 3: STOP — ask the owner** "Phase 2 live karun?" with screenshots of `/projects.html`, `/p/gst-bill` and the admin Projects tab. No server change before a yes.
- [ ] **Step 4: Deploy** (after yes): backup `tar czf /root/thesunny-20261225-phase2.tgz -C /opt thesunny/www thesunny/api thesunny/docker-compose.yml thesunny/nginx.conf thesunny/data`; create `/opt/thesunny/uploads` owned by uid 82, mode 755; copy `api/`, `www/` (site), compose, nginx.conf, `php/`; `docker compose build php && docker compose up -d php web`; `docker exec thesunny-web nginx -t` then reload.
- [ ] **Step 5: Verify live** — 200 for `/projects.html`, `/p/gst-bill`, `/p/remote-portal`, `/sitemap.xml` (lists `/p/…`); 404 for `/p/nope`; `/uploads/x.php` 404; demos and `/api/auth-check` unchanged; owner uploads one logo through admin → visible on the card. Rollback = restore the tgz and `docker compose up -d`.
- [ ] **Step 6:** Update memory `thesunny-membership.md` (Phase 2 live, uploads path, php image `thesunny-php:2`, rollback tgz).
