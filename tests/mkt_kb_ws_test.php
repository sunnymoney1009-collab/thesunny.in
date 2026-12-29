<?php
// Member website crawler: kb_refresh_ws() against the Task 2 fakes. $pages maps url => html (string) or ['code'=>..,'type'=>..,'body'=>..].
function kbw_site(string $host = 'abc.com', string $sitemap = '', array $extra = []): int {
  $a = mkt_test_member("kbw-$host@x.in"); $w = mkt_ws_create($a['id'], 'A'); mkt_member_guard(false);
  $id = mkt_site_add($host, $sitemap, $extra)['id'];
  mkt_db()->prepare('UPDATE websites SET verified_at = ? WHERE id = ?')->execute([now(), $id]);
  return $w;
}
function kbw_serve(array $pages, array $dns = ['abc.com' => ['93.184.216.34'], 'other.com' => ['93.184.216.35']]): array {
  $asked = new ArrayObject();
  $GLOBALS['MKT_DNS_FAKE'] = $dns;
  $GLOBALS['MKT_FETCH_FAKE'] = function ($url) use ($pages, $asked) {
    $asked[] = $url;
    if (!isset($pages[$url])) return ['code' => 404, 'headers' => ['content-type' => 'text/html'], 'body' => 'nope'];
    $p = $pages[$url];
    if (!is_array($p)) $p = ['body' => $p];
    return ['code' => $p['code'] ?? 200, 'headers' => ['content-type' => $p['type'] ?? (str_contains((string)$p['body'], '<urlset') || str_contains((string)$p['body'], '<sitemapindex') ? 'application/xml' : 'text/html')], 'body' => $p['body']];
  };
  return [$asked];
}
function kbw_html(string $title, string $body = ''): string { return "<html><head><title>$title</title></head><body><p>$title content $body</p></body></html>"; }
function kbw_urls(): array { return mkt_db()->query('SELECT url FROM kb_pages ORDER BY url')->fetchAll(PDO::FETCH_COLUMN); }

function test_crawl_same_origin_and_cap() {
  kbw_site();
  $xml = '<urlset>'; $pages = [];
  for ($i = 0; $i < 150; $i++) { $xml .= "<url><loc>https://abc.com/p$i</loc></url>"; $pages["https://abc.com/p$i"] = kbw_html("Page $i"); }
  for ($i = 0; $i < 3; $i++) { $xml .= "<url><loc>https://other.com/o$i</loc></url>"; $pages["https://other.com/o$i"] = kbw_html("Other $i"); }
  $pages['https://abc.com/sitemap.xml'] = $xml . '</urlset>';
  [$asked] = kbw_serve($pages);
  $r = kb_refresh_ws();
  foreach ($asked as $u) assert_true(!str_contains($u, 'other.com'), "fetched $u");
  assert_eq(100, (int)mkt_db()->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn());
  assert_eq(100, $r['total']); assert_eq(100, $r['changed']); assert_eq(0, $r['skipped']);
  assert_eq('site', mkt_db()->query('SELECT DISTINCT source FROM kb_pages')->fetchColumn());
}
function test_crawl_respects_robots_and_sitemapindex() {
  kbw_site();
  [$asked] = kbw_serve([
    'https://abc.com/robots.txt' => ['type' => 'text/plain', 'body' => "User-agent: Googlebot\nDisallow: /a\n\nUser-agent: *\nDisallow: /private\n"],
    'https://abc.com/sitemap.xml' => '<sitemapindex><sitemap><loc>https://abc.com/s1.xml</loc></sitemap><sitemap><loc>https://other.com/s2.xml</loc></sitemap></sitemapindex>',
    'https://abc.com/s1.xml' => '<urlset><url><loc>https://abc.com/a</loc></url><url><loc>https://abc.com/private/x</loc></url><url><loc>https://abc.com/privately</loc></url></urlset>',
    'https://abc.com/a' => kbw_html('A'), 'https://abc.com/private/x' => kbw_html('X'), 'https://abc.com/privately' => kbw_html('Pv'),
  ]);
  kb_refresh_ws();
  assert_true(!in_array('https://abc.com/private/x', iterator_to_array($asked), true), 'private never fetched');
  assert_true(!in_array('https://other.com/s2.xml', iterator_to_array($asked), true));
  assert_eq(['https://abc.com/a'], kbw_urls()); // /privately is a /private prefix match too
}
function test_crawl_robots_missing_disallows_nothing() {
  kbw_site();
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/private/x</loc></url></urlset>', 'https://abc.com/private/x' => kbw_html('X')]);
  kb_refresh_ws();
  assert_eq(['https://abc.com/private/x'], kbw_urls());
}
function test_crawl_without_sitemap_uses_home_links() {
  kbw_site();
  kbw_serve([
    'https://abc.com/' => '<html><head><title>Home</title></head><body><a href="/about-us">About</a> <a href="https://other.com/">O</a> <a href="mailto:a@b.c">m</a> <a href="/about-us#x">dup</a> Welcome</body></html>',
    'https://abc.com/about-us' => kbw_html('About us'),
  ]);
  $r = kb_refresh_ws();
  assert_eq(['https://abc.com/', 'https://abc.com/about-us'], kbw_urls());
  assert_eq('about', mkt_db()->query("SELECT page_type FROM kb_pages WHERE url = 'https://abc.com/about-us'")->fetchColumn());
  assert_eq(2, $r['total']);
}
function test_crawl_extra_urls_images_absolute_and_skips() {
  kbw_site('abc.com', '', ['https://abc.com/widget']);
  kbw_serve([
    'https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/dir/page</loc></url><url><loc>https://abc.com/file.pdf</loc></url><url><loc>https://abc.com/gone</loc></url></urlset>',
    'https://abc.com/widget' => kbw_html('Widget'),
    'https://abc.com/dir/page' => '<html><title>P</title><body>x<img src="pic.png"><img src="/r.png"><img src="//cdn.x.com/c.png"></body></html>',
    'https://abc.com/file.pdf' => ['type' => 'application/pdf', 'body' => '%PDF'],
  ]);
  $r = kb_refresh_ws();
  assert_eq(['https://abc.com/dir/page', 'https://abc.com/widget'], kbw_urls());
  assert_eq(2, $r['skipped']);
  $imgs = json_decode(mkt_db()->query("SELECT images_json FROM kb_pages WHERE url = 'https://abc.com/dir/page'")->fetchColumn(), true);
  assert_eq(['https://abc.com/dir/pic.png', 'https://abc.com/r.png', 'https://cdn.x.com/c.png'], $imgs);
  foreach (kbw_urls() as $u) assert_true(!str_contains($u, 'thesunny.in'));
}
function test_crawl_drops_unverified_origin_pages() {
  kbw_site();
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/a</loc></url></urlset>', 'https://abc.com/a' => kbw_html('A')]);
  kb_refresh_ws();
  assert_eq(['https://abc.com/a'], kbw_urls());
  mkt_site_delete((int)mkt_db()->query('SELECT id FROM websites')->fetchColumn());
  kb_refresh_ws();
  assert_eq([], kbw_urls());
}
function test_crawl_drops_pages_not_seen_but_keeps_app_and_manual() {
  kbw_site();
  mkt_db()->exec("INSERT INTO kb_pages (url, title, text, hash, fetched_at, source) VALUES ('https://abc.com/old','O','t','h',1,'site'), ('manual:pdf:7','N','t','h',1,'manual'), ('https://abc.com/p/app','Ap','t','h',1,'app')");
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/new</loc></url></urlset>', 'https://abc.com/new' => kbw_html('New')]);
  kb_refresh_ws();
  assert_eq(['https://abc.com/new', 'https://abc.com/p/app', 'manual:pdf:7'], kbw_urls());
}
function test_crawl_keeps_pages_when_discovery_fails() {
  kbw_site();
  mkt_db()->exec("INSERT INTO kb_pages (url, title, text, hash, fetched_at, source) VALUES ('https://abc.com/old','O','t','h',1,'site')");
  kbw_serve([]);
  kb_refresh_ws();
  assert_eq(['https://abc.com/old'], kbw_urls());
}
function test_kb_refresh_ws_refuses_workspace_0() {
  mkt_ws_use(0);
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset></urlset>']);
  try { kb_refresh_ws(); throw new Exception('ran for ws0'); } catch (LogicException $e) { assert_eq('kb_refresh_ws is for member workspaces only', $e->getMessage()); }
  assert_eq([], kbw_urls());
}
function test_page_type_guess() {
  assert_eq('pricing', kb_page_type('https://abc.com/plans', 'Our plans'));
  assert_eq('product', kb_page_type('https://abc.com/x', 'Products we make'));
  assert_eq('other', kb_page_type('https://abc.com/x', 'Hello'));
  assert_eq('about', kb_page_type('https://abc.com/about-us', 'Hi'));
  assert_eq('contact', kb_page_type('https://abc.com/contact', 'Hi'));
  assert_eq('blog', kb_page_type('https://abc.com/blog/pricing-tips', 'Hi'));
  assert_eq('faq', kb_page_type('https://abc.com/faq', 'Hi'));
  assert_eq('service', kb_page_type('https://abc.com/x', 'Our Services'));
  assert_eq('other', kb_page_type('https://abc.com/', ''));
}
function test_ws0_kb_refresh_unchanged() {
  mkt_ws_use(0);
  assert_eq([KB_ORIGIN], mkt_kb_origins());
  $xml = '<urlset><url><loc>https://thesunny.in/</loc></url><url><loc>https://thesunny.in/about</loc></url><url><loc>https://evil.com/x</loc></url></urlset>';
  $asked = [];
  $fetch = function (string $u) use ($xml, &$asked) {
    $asked[] = $u;
    if (substr($u, -11) === 'sitemap.xml') return $xml;
    return "<html><title>T $u</title><body><p>page $u</p></body></html>";
  };
  assert_eq(['changed' => 2, 'total' => 2], kb_refresh($fetch));
  assert_true(!in_array('https://evil.com/x', $asked, true));
  assert_eq(['https://thesunny.in/', 'https://thesunny.in/about'], kbw_urls());
  assert_eq('', mkt_db()->query("SELECT page_type FROM kb_pages LIMIT 1")->fetchColumn());
}
function test_kb_refresh_route_once_an_hour() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A'); mkt_ws_use($w);
  $r = mkt_mcall('POST /api/mkt/my/kb-refresh');
  assert_true($r['ok']); assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh'")->fetchColumn());
  mkt_db()->exec("UPDATE jobs SET status = 'done'"); // the first refresh ran (a queued one answers "already queued", finding 13)
  $r = mkt_mcall('POST /api/mkt/my/kb-refresh');
  assert_eq(429, $r['_status']); assert_eq('You can refresh once an hour.', $r['msg']);
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh'")->fetchColumn());
}
function test_kb_list_route() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A'); mkt_ws_use($w);
  kb_upsert('https://abc.com/a', 'A', 'text', [], 'site');
  mkt_db()->exec("UPDATE kb_pages SET page_type = 'about'");
  $r = mkt_mcall('GET /api/mkt/my/kb');
  assert_true($r['ok']); assert_eq(['url', 'title', 'page_type', 'fetched_at'], array_keys($r['pages'][0]));
  assert_eq('about', $r['pages'][0]['page_type']);
}
function test_crawl_robots_disallow_root_never_fetches_home() {
  kbw_site();
  [$asked] = kbw_serve([
    'https://abc.com/robots.txt' => ['type' => 'text/plain', 'body' => "User-agent: *\nDisallow: /\n"],
    'https://abc.com/' => '<html><title>H</title><body><a href="/a">a</a></body></html>', 'https://abc.com/a' => kbw_html('A'),
  ]);
  kb_refresh_ws();
  assert_true(!in_array('https://abc.com/', iterator_to_array($asked), true), 'home fetched');
  assert_true(!in_array('https://abc.com/a', iterator_to_array($asked), true));
  assert_eq([], kbw_urls());
}
function kbw_two_sites(): void {
  kbw_site(); mkt_test_plan(mkt_ws_user(mkt_ws_current()));
  $id = mkt_site_add('shop.abc.com')['id'];
  mkt_db()->prepare('UPDATE websites SET verified_at = ? WHERE id = ?')->execute([now(), $id]);
}
function test_crawl_primary_first_fills_cap_and_skips_second_site() {
  kbw_two_sites();
  $xml = '<urlset>'; $pages = [];
  for ($i = 0; $i < 100; $i++) { $xml .= "<url><loc>https://abc.com/p$i</loc></url>"; $pages["https://abc.com/p$i"] = kbw_html("P $i"); }
  $pages['https://abc.com/sitemap.xml'] = $xml . '</urlset>';
  $pages['https://shop.abc.com/sitemap.xml'] = '<urlset><url><loc>https://shop.abc.com/s</loc></url></urlset>';
  $pages['https://shop.abc.com/s'] = kbw_html('S');
  [$asked] = kbw_serve($pages, ['abc.com' => ['93.184.216.34'], 'shop.abc.com' => ['93.184.216.36']]);
  mkt_db()->exec("INSERT INTO kb_pages (url, title, text, hash, fetched_at, source) VALUES ('https://shop.abc.com/old','O','t','h',1,'site')");
  $r = kb_refresh_ws();
  foreach ($asked as $u) assert_true(!str_contains($u, 'shop.abc.com'), "fetched $u");
  $urls = kbw_urls();
  assert_eq(101, count($urls)); // 100 primary + the untouched old shop page (not purged: site skipped by the cap)
  assert_true(in_array('https://shop.abc.com/old', $urls, true));
  assert_true(!in_array('https://shop.abc.com/s', $urls, true));
  assert_eq(100, $r['changed']);
}
function test_crawl_primary_only_pages_when_second_site_has_room_none() {
  kbw_two_sites();
  $xml = '<urlset>'; $pages = [];
  for ($i = 0; $i < 120; $i++) { $xml .= "<url><loc>https://abc.com/p$i</loc></url>"; $pages["https://abc.com/p$i"] = kbw_html("P $i"); }
  $pages['https://abc.com/sitemap.xml'] = $xml . '</urlset>';
  $pages['https://shop.abc.com/sitemap.xml'] = '<urlset><url><loc>https://shop.abc.com/s</loc></url></urlset>';
  $pages['https://shop.abc.com/s'] = kbw_html('S');
  kbw_serve($pages, ['abc.com' => ['93.184.216.34'], 'shop.abc.com' => ['93.184.216.36']]);
  kb_refresh_ws();
  assert_eq(100, count(array_filter(kbw_urls(), fn($u) => str_starts_with($u, 'https://abc.com/'))));
  assert_eq(0, count(array_filter(kbw_urls(), fn($u) => str_contains($u, 'shop.abc.com'))));
}

// ---------- M2 final review: crawl budget, stop signal, last_error, outages, robots ----------
function kbw_old(array $urls): void {
  $i = mkt_db()->prepare("INSERT INTO kb_pages (url, title, text, hash, fetched_at, source) VALUES (?, 'Old', 'old text', 'h', 1, 'site')");
  foreach ($urls as $u) $i->execute([$u]);
}
function kbw_err(): string { return (string)mkt_db()->query('SELECT last_error FROM websites ORDER BY id LIMIT 1')->fetchColumn(); }
function kbw_ten(): array {
  $xml = '<urlset>'; $pages = [];
  for ($i = 0; $i < 10; $i++) { $xml .= "<url><loc>https://abc.com/p$i</loc></url>"; $pages["https://abc.com/p$i"] = kbw_html("Page $i"); }
  $pages['https://abc.com/sitemap.xml'] = $xml . '</urlset>';
  return $pages;
}
function test_crawl_budget_stops_early_and_keeps_unvisited_pages() {
  kbw_site();
  kbw_old(['https://abc.com/p7', 'https://abc.com/p8', 'https://abc.com/gone']);
  $pages = kbw_ten();
  $GLOBALS['MKT_CLOCK_FAKE'] = 0.0;
  $inner = kbw_serve($pages)[0];
  $fake = $GLOBALS['MKT_FETCH_FAKE'];
  $GLOBALS['MKT_FETCH_FAKE'] = function ($u, ...$rest) use ($fake) { if (preg_match('~/p\d$~', $u)) $GLOBALS['MKT_CLOCK_FAKE'] += 40; return $fake($u, ...$rest); };
  kb_refresh_ws();
  $asked = array_values(array_filter(iterator_to_array($inner), fn($u) => preg_match('~/p\d$~', $u)));
  assert_eq(['https://abc.com/p0', 'https://abc.com/p1', 'https://abc.com/p2', 'https://abc.com/p3'], $asked, 'stops once 150 s are used');
  $urls = kbw_urls();
  foreach (['https://abc.com/p7', 'https://abc.com/p8', 'https://abc.com/gone', 'https://abc.com/p3'] as $u) assert_true(in_array($u, $urls, true), "$u kept");
  assert_eq('old text', mkt_db()->query("SELECT text FROM kb_pages WHERE url = 'https://abc.com/p7'")->fetchColumn());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'kb_refresh'")->fetchColumn(), 'kb_refresh still logged');
}
function test_crawl_stops_on_worker_stop_signal() {
  kbw_site();
  kbw_old(['https://abc.com/p5']);
  $inner = kbw_serve(kbw_ten())[0];
  $fake = $GLOBALS['MKT_FETCH_FAKE'];
  $GLOBALS['MKT_FETCH_FAKE'] = function ($u, ...$rest) use ($fake) { if ($u === 'https://abc.com/p0') $GLOBALS['MKT_STOP'] = true; return $fake($u, ...$rest); };
  try { kb_refresh_ws(); } finally { unset($GLOBALS['MKT_STOP']); }
  $asked = array_values(array_filter(iterator_to_array($inner), fn($u) => preg_match('~/p\d$~', $u)));
  assert_eq(['https://abc.com/p0'], $asked);
  assert_eq(['https://abc.com/p0', 'https://abc.com/p5'], kbw_urls());
}
function test_crawl_failures_set_last_error_and_success_clears_it() {
  kbw_site();
  kbw_serve([]);
  kb_refresh_ws();
  assert_eq('We could not read your home page or sitemap.', kbw_err());
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/f.pdf</loc></url></urlset>', 'https://abc.com/f.pdf' => ['type' => 'application/pdf', 'body' => '%PDF']]);
  kb_refresh_ws();
  assert_eq('No pages could be read from your website.', kbw_err());
  kbw_serve(['https://abc.com/robots.txt' => ['type' => 'text/plain', 'body' => "User-agent: *\nDisallow: /\n"]]);
  kb_refresh_ws();
  assert_eq('Your robots.txt blocks all pages.', kbw_err());
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/a</loc></url></urlset>', 'https://abc.com/a' => kbw_html('A')]);
  kb_refresh_ws();
  assert_eq('', kbw_err());
}
function test_crawl_redirect_to_www_sets_last_error() {
  kbw_site();
  kbw_old(['https://abc.com/old']);
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34'], 'www.abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => str_starts_with($u, 'https://abc.com/') ? ['code' => 301, 'headers' => ['location' => 'https://www.abc.com' . substr($u, 15)], 'body' => ''] : throw new Exception("must not fetch $u");
  kb_refresh_ws();
  assert_eq('Your site redirects to https://www.abc.com/. Please add that address instead.', kbw_err());
  assert_eq(['https://abc.com/old'], kbw_urls(), 'nothing purged');
}
function test_crawl_outage_with_extra_urls_keeps_pages() {
  kbw_site('abc.com', '', ['https://abc.com/widget']);
  kbw_old(['https://abc.com/widget', 'https://abc.com/old']);
  kbw_serve([]);
  kb_refresh_ws();
  assert_eq(['https://abc.com/old', 'https://abc.com/widget'], kbw_urls());
}
function test_crawl_sitemap_up_but_every_page_fails_keeps_pages() {
  kbw_site();
  kbw_old(['https://abc.com/old']);
  kbw_serve(['https://abc.com/sitemap.xml' => '<urlset><url><loc>https://abc.com/a</loc></url><url><loc>https://abc.com/b</loc></url></urlset>',
    'https://abc.com/a' => ['code' => 500, 'body' => 'x'], 'https://abc.com/b' => ['code' => 503, 'body' => 'x']]);
  $r = kb_refresh_ws();
  assert_eq(['https://abc.com/old'], kbw_urls());
  assert_eq(0, $r['changed']);
}
function test_crawl_robots_blocks_all_purges_with_and_without_sitemap() {
  foreach ([true, false] as $withMap) {
    reset_test_state();
    kbw_site();
    kbw_old(['https://abc.com/a', 'https://abc.com/old']);
    $pages = ['https://abc.com/robots.txt' => ['type' => 'text/plain', 'body' => "User-agent: *\nDisallow: /\n"], 'https://abc.com/' => kbw_html('H'), 'https://abc.com/a' => kbw_html('A')];
    if ($withMap) $pages['https://abc.com/sitemap.xml'] = '<urlset><url><loc>https://abc.com/a</loc></url></urlset>';
    kbw_serve($pages);
    kb_refresh_ws();
    assert_eq([], kbw_urls(), $withMap ? 'with sitemap' : 'without sitemap');
    assert_eq('Your robots.txt blocks all pages.', kbw_err());
  }
}
function test_kb_list_route_shows_site_pages_only() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A'); mkt_ws_use($w);
  kb_upsert('https://abc.com/a', 'A', 'text', [], 'site');
  kb_upsert('manual:note:1', 'Note', 'text', [], 'manual');
  kb_upsert('mydata:pdf:2', 'Doc', 'text', [], 'mydata');
  $r = mkt_mcall('GET /api/mkt/my/kb');
  assert_eq(['https://abc.com/a'], array_column($r['pages'], 'url'));
}
function test_kb_refresh_route_already_queued_keeps_the_hourly_slot() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A'); mkt_ws_use($w);
  job_add('kb_refresh', []); // e.g. the weekly schedule
  $r = mkt_mcall('POST /api/mkt/my/kb-refresh');
  assert_eq('A refresh is already queued.', $r['msg']);
  mkt_db()->exec("UPDATE jobs SET status = 'done'");
  $r = mkt_mcall('POST /api/mkt/my/kb-refresh');
  assert_true($r['ok']); assert_eq('Refresh queued. The worker picks it up within a few seconds.', $r['msg']);
}
