<?php
function kb_has_fts(): bool { return (bool)mkt_db()->query("SELECT 1 FROM sqlite_master WHERE name='kb_fts'")->fetchColumn(); }

function test_kb_html_text_strips_chrome() {
  $html = '<html><head><title>GST Bill &amp; more</title><style>.a{}</style><script>var x=1;</script></head><body>'
    . '<header>HEADERTEXT</header><nav>NAVTEXT</nav><main><h1>Hello</h1><p>One   two'."\n\n".'three</p><img src="/a.png"><img src=\'b.jpg\'></main><footer>FOOTTEXT</footer></body></html>';
  $r = kb_html_text($html);
  assert_eq('GST Bill & more', $r['title']);
  assert_eq('Hello One two three', $r['text']);
  assert_eq(['/a.png', 'b.jpg'], $r['images']);
}
function test_kb_upsert_skips_unchanged() {
  assert_true(kb_upsert('https://thesunny.in/a', 'A', 'alpha text'));
  assert_true(!kb_upsert('https://thesunny.in/a', 'A', 'alpha text'));
  assert_true(kb_upsert('https://thesunny.in/a', 'A', 'alpha text changed'));
  assert_eq(1, (int)mkt_db()->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn());
  if (kb_has_fts()) assert_eq(1, (int)mkt_db()->query('SELECT COUNT(*) FROM kb_fts')->fetchColumn());
}
function test_kb_from_app_indexes_projects_and_plans() {
  $app = fresh_db();
  $app->exec("UPDATE projects SET published = 0 WHERE slug = 'tview'");
  $n = kb_from_app($app);
  $urls = mkt_db()->query('SELECT url FROM kb_pages')->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(count($urls), $n);
  assert_true(in_array('https://thesunny.in/p/gst-bill', $urls, true));
  assert_true(!in_array('https://thesunny.in/p/tview', $urls, true), 'unpublished must not be indexed');
  $plan = mkt_db()->query("SELECT text FROM kb_pages WHERE url LIKE 'https://thesunny.in/plans#%' ORDER BY url")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(2, count($plan));
  assert_true(strpos(implode(' ', $plan), '₹499') !== false, 'monthly price');
  assert_true(strpos(implode(' ', $plan), '₹4,999') !== false, 'yearly price');
}
function test_kb_search_finds_gst() {
  if (!kb_has_fts()) { echo "SKIP no FTS5\n"; return; }
  kb_from_app(fresh_db());
  $r = kb_search('GST invoices');
  assert_true(count($r) > 0);
  assert_eq('https://thesunny.in/p/gst-bill', $r[0]['url']);
  assert_true(mb_strlen($r[0]['snippet']) <= 1200);
  assert_eq([], kb_search('   '));
  assert_eq([], kb_search('"\' ()*:-'));
  kb_search('GST "bill" OR AND * (x');           // must not throw
  kb_search('जीएसटी बिल');
}
function test_kb_refresh_ignores_foreign_urls() {
  $xml = '<urlset><url><loc>https://thesunny.in/</loc></url><url><loc>https://thesunny.in/about</loc></url><url><loc>https://evil.com/x</loc></url></urlset>';
  $asked = [];
  $fetch = function (string $u) use ($xml, &$asked) {
    $asked[] = $u;
    if (substr($u, -11) === 'sitemap.xml') return $xml;
    return "<html><title>T $u</title><body><p>page $u</p></body></html>";
  };
  $r = kb_refresh($fetch);
  assert_true(!in_array('https://evil.com/x', $asked, true));
  assert_eq(['changed' => 2, 'total' => 2], $r);
  assert_eq(['changed' => 0, 'total' => 2], kb_refresh($fetch));
}
function test_kb_refresh_drops_removed_site_pages_but_keeps_app_rows() {
  kb_from_app(fresh_db());
  $app = (int)mkt_db()->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn();
  $xml = '<urlset><url><loc>https://thesunny.in/a</loc></url><url><loc>https://thesunny.in/b</loc></url></urlset>';
  $fetch = function (string $u) use (&$xml) { return substr($u, -11) === 'sitemap.xml' ? $xml : "<title>x</title><p>$u</p>"; };
  kb_refresh($fetch);
  $xml = '<urlset><url><loc>https://thesunny.in/a</loc></url></urlset>';
  $r = kb_refresh($fetch);
  assert_eq($app + 1, $r['total']);
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM kb_pages WHERE url='https://thesunny.in/b'")->fetchColumn());
}
function test_kb_sitemap_urls() {
  assert_eq(['https://thesunny.in/a?x=1&y=2', 'https://thesunny.in/b'], kb_sitemap_urls("<urlset><url><loc> https://thesunny.in/a?x=1&amp;y=2 </loc></url><url><loc>https://thesunny.in/b</loc></url></urlset>"));
}
function test_kb_refresh_empty_sitemap_keeps_rows() {
  kb_upsert('https://thesunny.in/keep', 'K', 'keep me');
  foreach (['<html>maintenance</html>', '<urlset><url><loc>https://evil.com/x</loc></url></urlset>'] as $body) {
    $r = kb_refresh(fn(string $u) => $body);
    assert_eq(['changed' => 0, 'total' => 1], $r);
  }
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM kb_pages WHERE url='https://thesunny.in/keep'")->fetchColumn());
}

function test_kb_from_app_indexes_logo_and_screenshots_as_visuals() {
  $app = fresh_db();
  $app->exec("UPDATE projects SET logo = 'gst-logo.webp', screenshots_json = '[{\"file\":\"gst-1.webp\",\"w\":1600,\"h\":900},\"gst 2.webp\"]' WHERE slug = 'gst-bill'");
  $app->exec("UPDATE projects SET logo = '/img/hrms.png', screenshots_json = '[\"https://evil.example/x.png\", \"../secret\"]' WHERE slug = 'hrms'");
  kb_from_app($app);
  $img = fn(string $slug) => json_decode((string)mkt_db()->query("SELECT images_json FROM kb_pages WHERE url = 'https://thesunny.in/p/$slug'")->fetchColumn(), true);
  assert_eq(['https://thesunny.in/uploads/gst-logo.webp', 'https://thesunny.in/uploads/gst-1.webp', 'https://thesunny.in/uploads/gst%202.webp'], $img('gst-bill'));
  assert_eq(['https://thesunny.in/img/hrms.png'], $img('hrms'), 'relative path resolved; foreign URL and traversal dropped');
  $ctx = mkt_context('GST invoices');
  assert_true(str_contains($ctx, 'VISUALS'), 'visuals block');
  assert_true(str_contains($ctx, 'https://thesunny.in/uploads/gst-1.webp — GST Bill'), 'visual line names the project: ' . $ctx);
  assert_true(!str_contains($ctx, 'evil.example'), 'no foreign URL');
}
