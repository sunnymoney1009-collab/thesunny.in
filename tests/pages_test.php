<?php
function test_catalogue_lists_published_projects_by_kind() { $h = page_catalogue(); assert_true(str_contains($h, 'id="explore"')); assert_true(str_contains($h, 'Explore My Software')); assert_eq(5, substr_count($h, 'class="badge badge-trial">FREE 90 DAYS<')); assert_true(str_contains($h, 'href="/p/gst-bill"')); assert_true(str_contains($h, 'href="https://bill.thesunny.in/"')); }
function test_catalogue_case_cards_read_case_study() { assert_true(str_contains(page_catalogue(), 'href="/p/tally-backup"')); }
function test_catalogue_soon_card_has_no_button() { project_save(base_in(['slug'=>'inventory','title'=>'Inventory','kind'=>'soon','trial_eligible'=>0,'host'=>''])); $h = page_catalogue(); assert_true(preg_match('~<article[^>]*card-soon[^>]*>(?:(?!</article>).)*Inventory(?:(?!</article>).)*</article>~s', $h, $m) === 1); assert_true(!str_contains($m[0], '<a class="btn')); }
function test_catalogue_escapes_admin_text() { project_save(base_in(['title'=>'<script>x</script> & "q"'])); $h = page_catalogue(); assert_true(!str_contains($h, '<script>x</script>')); assert_true(str_contains($h, '&lt;script&gt;x&lt;/script&gt; &amp; &quot;q&quot;')); }
function test_catalogue_has_softwareapplication_ld() { preg_match('~<script type="application/ld\+json">(.*?)</script>~s', page_catalogue(), $m); $j = json_decode($m[1], true); assert_eq(5, count(array_filter($j['@graph'], fn($x) => $x['@type'] === 'SoftwareApplication'))); }
function test_shell_menu_and_canonical() { $h = render_shell('T', 'D', '/projects.html', '<h1>x</h1>'); assert_true(str_contains($h, '<link rel="canonical" href="https://thesunny.in/projects.html">')); assert_true(str_contains($h, 'EXPLORE ALL SOFTWARE – START FREE 90-DAY TRIAL')); }
function test_sitemap_lists_projects_and_static_pages() { $x = page_sitemap(); foreach (['https://thesunny.in/','https://thesunny.in/projects.html','https://thesunny.in/blog/','https://thesunny.in/p/gst-bill','https://thesunny.in/p/remote-portal'] as $u) assert_true(str_contains($x, "<loc>$u</loc>"), $u); assert_true(!str_contains($x, 'desk')); }

// --- additions beyond the brief ---
function test_catalogue_page_has_heading_menu_and_no_leftover_placeholders() { $h = page_catalogue(); assert_eq(1, substr_count($h, '<h1')); assert_true(str_contains($h, 'data-page="projects"')); foreach (['acct-key','cookie','nav'] as $id) assert_true(str_contains($h, 'id="'.$id.'"'), $id); assert_true(!str_contains($h, '{{')); assert_true(str_contains($h, '<title>')); }
function test_catalogue_trial_button_keeps_data_demo_host() { assert_true(str_contains(page_catalogue(), 'data-demo-host="bill.thesunny.in" href="/signup.html"')); }
function test_catalogue_logo_image_when_set() { db()->exec("UPDATE projects SET logo='gst-bill-0123456789abcdef.webp' WHERE slug='gst-bill'"); $h = page_catalogue(); assert_true(str_contains($h, '<img src="/uploads/gst-bill-0123456789abcdef.webp"')); }
function test_catalogue_hides_unpublished() { project_save(base_in(['slug'=>'draft-x','title'=>'Hidden Draft','kind'=>'soon','published'=>0])); assert_true(!str_contains(page_catalogue(), 'Hidden Draft')); assert_true(!str_contains(page_sitemap(), 'draft-x')); }
function test_shell_noindex_and_escaping() { $h = render_shell('A "t" <b>', 'D & E', '/x', 'B', '', false); assert_true(str_contains($h, '<meta name="robots" content="noindex">')); assert_true(!str_contains($h, 'rel="canonical"')); assert_true(str_contains($h, 'A &quot;t&quot; &lt;b&gt;')); }
function test_shell_body_with_placeholder_text_is_not_expanded() { $h = render_shell('T', 'D', '/x', '<p>{{TITLE}}</p>'); assert_true(str_contains($h, '<p>{{TITLE}}</p>')); }
function test_dispatch_routes() {
  [$s, $b, $t] = dispatch_page('GET', '/projects.html'); assert_eq(200, $s); assert_true(str_contains($b, 'Explore My Software')); assert_true(str_starts_with($t, 'text/html'));
  [$s2] = dispatch_page('GET', '/projects?x=1'); assert_eq(200, $s2);
  [$s3, $b3, $t3] = dispatch_page('GET', '/sitemap.xml'); assert_eq(200, $s3); assert_true(str_starts_with($b3, '<?xml')); assert_true(str_starts_with($t3, 'application/xml'));
  [$s4, $b4] = dispatch_page('GET', '/nope'); assert_eq(404, $s4); assert_true(str_contains($b4, 'This page is missing')); assert_true(str_contains($b4, 'noindex'));
  assert_eq(405, dispatch_page('POST', '/projects.html')[0]);
}

// --- Task 3: details page ---
function strip_tags_except_layout(string $html): string { preg_match('~<main>(.*)</main>~s', $html, $m); return preg_replace('~<script type="application/ld\+json">.*?</script>~s', '', $m[1] ?? $html); }
function test_details_sections() { db()->exec("UPDATE projects SET screenshots_json='[{\"file\":\"gst-bill-0123456789abcdef.webp\",\"w\":800,\"h\":450}]' WHERE slug='gst-bill'"); $h = page_project('gst-bill'); foreach (['<h1','Features','Benefits','Screenshots','Technology','Frequently asked questions','href="/signup.html"','href="/login.html"','href="https://bill.thesunny.in/"'] as $s) assert_true(str_contains($h, $s), $s); assert_eq(1, substr_count($h, '<h1')); }
function test_details_case_project_has_no_trial_button() { $h = page_project('tally-backup'); assert_true(!str_contains($h, 'href="/signup.html"')); assert_true(str_contains($h, 'How it was built')); }
function test_details_video_embed_only_youtube_nocookie() { project_save(base_in(['video_url'=>'https://youtu.be/dQw4w9WgXcQ'])); $h = page_project('gst-bill'); assert_true(str_contains($h, 'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"')); assert_true(!str_contains($h, 'youtu.be')); }
function test_details_escapes_every_field() { project_save(base_in(['title'=>'<b>T</b>','blurb'=>'"><img src=x onerror=1>','features'=>'<i>f</i>','faq'=>'<q> :: <a>'])); $h = page_project('gst-bill'); assert_true(!preg_match('~<(b|i|q|img)\b~', strip_tags_except_layout($h))); }
function test_unknown_slug_404() { assert_eq(null, page_project('nope')); assert_eq(null, page_project('../etc')); [$code, $html] = dispatch_page('GET', '/p/nope'); assert_eq(404, $code); assert_true(str_contains($html, '<h1')); }
function test_details_canonical_and_ld() { $h = page_project('tview'); assert_true(str_contains($h, 'href="https://thesunny.in/p/tview"')); assert_true(str_contains($h, '"@type":"SoftwareApplication"')); }
function test_details_unpublished_and_bad_slug_404() { project_save(base_in(['slug'=>'draft-y','title'=>'D','published'=>0])); assert_eq(null, page_project('draft-y')); assert_eq(404, dispatch_page('GET', '/p/draft-y')[0]); assert_eq(404, dispatch_page('GET', '/p/..%2Fetc')[0]); assert_eq(404, dispatch_page('GET', '/p/')[0]); assert_eq(200, dispatch_page('GET', '/p/gst-bill')[0]); }
function test_details_offers_only_when_trial_eligible() { project_save(base_in(['trial_eligible'=>0])); assert_true(!str_contains(page_project('gst-bill'), '"offers"')); project_save(base_in(['trial_eligible'=>1])); assert_true(str_contains(page_project('gst-bill'), '"offers"')); }
function test_catalogue_offers_only_when_trial_eligible() { project_save(base_in(['trial_eligible'=>0])); preg_match('~<script type="application/ld\+json">(.*?)</script>~s', page_catalogue(), $m); $j = json_decode($m[1], true); foreach ($j['@graph'] as $g) if ($g['name'] === 'GST Bill') assert_true(!isset($g['offers'])); }
function test_405_carries_allow_header() { $r = dispatch_page('POST', '/projects.html'); assert_eq(405, $r[0]); assert_eq(['Allow: GET, HEAD'], $r[3] ?? []); }
function test_details_screenshots_and_short_description() {
  project_save(base_in(['blurb'=>'Short.','body'=>'A much longer overview paragraph that pads the meta description out well beyond seventy characters.']));
  db()->exec("UPDATE projects SET screenshots_json='[{\"file\":\"gst-bill-0123456789abcdef.webp\",\"w\":1600,\"h\":900}]' WHERE slug='gst-bill'");
  $h = page_project('gst-bill'); assert_true(str_contains($h, '<img src="/uploads/gst-bill-0123456789abcdef.webp" width="1600" height="900" loading="lazy" alt="GST Bill screenshot 1">'));
  preg_match('~<meta name="description" content="([^"]*)"~', $h, $m); assert_true(strlen($m[1]) >= 70, $m[1]);
}

// --- review fixes ---
function test_page_response_shapes() {
  $r = page_response(dispatch_page('GET', '/nope')); assert_eq(404, $r['status']); assert_true(str_starts_with($r['headers']['Content-Type'], 'text/html')); assert_eq('nosniff', $r['headers']['X-Content-Type-Options']); assert_true(!isset($r['headers']['Allow']));
  $r = page_response(dispatch_page('POST', '/projects.html')); assert_eq(405, $r['status']); assert_eq('GET, HEAD', $r['headers']['Allow']);
  $r = page_response(dispatch_page('GET', '/sitemap.xml')); assert_eq(200, $r['status']); assert_true(str_starts_with($r['headers']['Content-Type'], 'application/xml')); assert_true(str_starts_with($r['body'], '<?xml'));
  $r = page_response([200, 'x', 'text/plain']); assert_eq(['Content-Type' => 'text/plain', 'X-Content-Type-Options' => 'nosniff'], $r['headers']); assert_eq('x', $r['body']);
}
function test_trailing_newline_slug_404() { assert_eq(null, page_project("gst-bill\n")); assert_eq(404, dispatch_page('GET', "/p/gst-bill%0A")[0]); }
function test_details_video_iframe_sandboxed() { project_save(base_in(['video_url'=>'https://youtu.be/dQw4w9WgXcQ'])); assert_true(str_contains(page_project('gst-bill'), 'sandbox="allow-scripts allow-same-origin allow-presentation"')); }
function test_details_escapes_all_text_fields() {
  project_save(base_in(['title'=>'T<u>t</u>','body'=>"<s>x</s>\n\n<em>y</em>",'benefits'=>'<mark>b</mark>','tech'=>'<kbd>k</kbd>']));
  db()->exec("UPDATE projects SET case_json='" . str_replace("'", "''", json_encode(['status'=>'<big>s</big>','text'=>'<sub>t</sub>','points'=>['<sup>p</sup>']])) . "', screenshots_json='" . str_replace("'", "''", json_encode([['file'=>'a-0123456789abcdef.webp','w'=>1,'h'=>1]])) . "', logo='l\"><var>.webp' WHERE slug='gst-bill'");
  $h = strip_tags_except_layout(page_project('gst-bill'));
  assert_true(!preg_match('~<(u|s|em|mark|kbd|big|sub|sup|var)\b~', $h), $h);
  assert_true(str_contains($h, 'alt="T&lt;u&gt;t&lt;/u&gt; screenshot 1"'));
}
function test_open_app_link_desk_only_for_sso_projects() {
  db()->exec("UPDATE projects SET app_host = 'gst.thesunny.in' WHERE slug = 'gst-bill'");
  db()->exec("UPDATE projects SET app_host = 'app.remote.example' WHERE slug = 'pc-remote'");
  $c = page_catalogue();
  assert_true(str_contains($c, 'href="/desk.html">Open app</a>'), 'gst-bill card opens through the desk');
  assert_true(str_contains($c, 'href="https://app.remote.example/">Open app</a>'), 'non-SSO card keeps its direct link');
  assert_true(!str_contains($c, 'href="https://gst.thesunny.in/"'), 'no direct link to the SSO app');
  assert_true(str_contains(page_project('gst-bill'), 'href="/desk.html">Open app</a>'), 'gst-bill details');
  $t = page_project('pc-remote');
  assert_true(str_contains($t, 'href="https://app.remote.example/">Open app</a>') && !str_contains($t, 'href="/desk.html">Open app'), 'non-SSO details');
}

// The marketing agent lives on the site itself (host thesunny.in): no "Live demo" link to the home page; its trial
// button carries the slug so account.js can open /marketing-agent/dashboard/ for members.
function test_site_hosted_project_has_no_live_demo_link() {
  db()->exec("UPDATE projects SET published = 1 WHERE slug = 'marketing-agent'");
  foreach (['catalogue' => page_catalogue(), 'details' => page_project('marketing-agent')] as $n => $h) {
    assert_true(!str_contains($h, 'href="https://thesunny.in/">Live demo'), "$n: no Live demo to the home page");
    assert_true(str_contains($h, 'data-demo-slug="marketing-agent" href="/signup.html"'), "$n: trial button carries the slug");
    assert_true(!str_contains($h, 'data-demo-host="thesunny.in"'), "$n: the site host is not a demo host");
  }
  assert_true(str_contains(page_catalogue(), 'data-demo-slug="gst-bill" data-demo-host="bill.thesunny.in" href="/signup.html"'), 'demo cards keep both');
}
