<?php
function test_site_add_limits_and_same_origin() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_test_plan($a['id']); mkt_member_guard(false);
  assert_true(mkt_site_add('abc.com')['ok']);
  assert_eq('This website is already added.', mkt_site_add('https://ABC.com/x')['msg']);
  assert_eq('Sitemap must be on the same website.', mkt_site_add('shop.abc.com', 'https://abc.com/sitemap.xml')['msg']);
  assert_eq('Product and service links must be on the same website.', mkt_site_add('shop.abc.com', '', ['https://evil.com/p'])['msg']);
  assert_true(mkt_site_add('shop.abc.com')['ok']);
  assert_eq('You can add 2 websites on your plan.', mkt_site_add('third.com')['msg']);
  assert_eq(['primary', 'extra'], array_column(mkt_sites_list()['sites'], 'kind'));
}
function test_site_verify_meta_then_dns() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_member_guard(false);
  $id = mkt_site_add('abc.com')['id']; $tok = mkt_sites_list()['sites'][0]['token'];
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn() => ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html><head></head></html>'];
  $GLOBALS['MKT_TXT_FAKE'] = ['abc.com' => []];
  assert_eq('We could not find the code on your home page or in your DNS yet.', mkt_site_verify($id)['msg']);
  assert_eq([], mkt_kb_origins());
  $GLOBALS['MKT_TXT_FAKE'] = ['abc.com' => ["thesunny-verify=$tok"]];
  assert_true(mkt_site_verify($id)['ok']); assert_eq('dns', mkt_sites_list()['sites'][0]['method']);
  assert_eq(['https://abc.com/'], mkt_kb_origins());
}
function test_site_verify_meta_tag() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_member_guard(false);
  $id = mkt_site_add('abc.com')['id']; $tok = mkt_sites_list()['sites'][0]['token'];
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn() => ['code' => 200, 'headers' => [], 'body' => "<head><meta content=\"$tok\" name=\"thesunny-verify\"></head>"];
  assert_true(mkt_site_verify($id)['ok']); assert_eq('meta', mkt_sites_list()['sites'][0]['method']);
}
function test_site_meta_rejects_wrong_token_body_and_comment() {
  $t = 'abcd1234abcd1234abcd1234';
  assert_true(mkt_site_meta_has_token("<head><meta name='thesunny-verify' content='$t'></head>", $t));
  assert_true(!mkt_site_meta_has_token("<head><meta name=\"thesunny-verify\" content=\"{$t}x\"></head>", $t));
  assert_true(!mkt_site_meta_has_token("<head></head><body><meta name=\"thesunny-verify\" content=\"$t\"></body>", $t));
  assert_true(!mkt_site_meta_has_token("<head><!-- <meta name=\"thesunny-verify\" content=\"$t\"> --></head>", $t));
}
function test_site_verify_rate_limited() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_member_guard(false);
  $id = mkt_site_add('abc.com')['id'];
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']]; $GLOBALS['MKT_TXT_FAKE'] = [];
  $GLOBALS['MKT_FETCH_FAKE'] = fn() => ['code' => 200, 'headers' => [], 'body' => '<head></head>'];
  for ($i = 0; $i < 10; $i++) mkt_site_verify($id);
  assert_true(str_starts_with(mkt_site_verify($id)['msg'], 'Too many checks'));
}
function test_site_delete_primary_last() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_test_plan($a['id']); mkt_member_guard(false);
  $p = mkt_site_add('abc.com')['id']; $e = mkt_site_add('shop.abc.com')['id'];
  assert_eq('Remove the other websites first.', mkt_site_delete($p)['msg']);
  assert_true(mkt_site_delete($e)['ok']); assert_true(mkt_site_delete($p)['ok']);
}
function test_ws0_kb_origins_unchanged() { mkt_ws_use(0); assert_eq([KB_ORIGIN], mkt_kb_origins()); }
function test_onboard_creates_primary_site() {
  mkt_test_member('a@x.in');
  $r = mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'ABC', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com']);
  mkt_ws_use($r['ws']); $s = mkt_sites_list()['sites'];
  assert_eq('https://abc.com/', $s[0]['origin']); assert_eq('primary', $s[0]['kind']); assert_eq(null, $s[0]['verified_at']);
}
// M2 final review: a bare-domain site that redirects to www (or the other way) says so, and is not followed.
function test_site_verify_cross_host_redirect_message() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_member_guard(false);
  $id = mkt_site_add('abc.com')['id']; $tok = mkt_sites_list()['sites'][0]['token'];
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34'], 'www.abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_TXT_FAKE'] = ['abc.com' => []];
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'https://abc.com/' ? ['code' => 301, 'headers' => ['location' => 'https://www.abc.com/index.html'], 'body' => '']
    : throw new Exception("must not fetch $u");
  $msg = 'Your site redirects to https://www.abc.com/. Please add that address instead.';
  $r = mkt_site_verify($id);
  assert_true(!$r['ok']); assert_eq($msg, $r['msg']);
  assert_eq($msg, mkt_sites_list()['sites'][0]['last_error']);
  assert_eq(null, mkt_sites_list()['sites'][0]['verified_at']);
}
function test_site_delete_removes_its_crawled_pages() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_test_plan($a['id']); mkt_member_guard(false);
  $p = mkt_site_add('abc.com')['id']; $e = mkt_site_add('shop.abc.com')['id'];
  $i = mkt_db()->prepare("INSERT INTO kb_pages (url, title, text, hash, fetched_at, source) VALUES (?, 'T', 't', 'h', 1, ?)");
  foreach ([['https://shop.abc.com/', 'site'], ['https://shop.abc.com/x', 'site'], ['https://shop.abc.com/note', 'manual'], ['https://shop.abc.com.evil.com/y', 'site'], ['https://abc.com/a', 'site']] as $r) $i->execute($r);
  assert_true(mkt_site_delete($e)['ok']);
  assert_eq(['https://abc.com/a', 'https://shop.abc.com.evil.com/y', 'https://shop.abc.com/note'], mkt_db()->query('SELECT url FROM kb_pages ORDER BY url')->fetchAll(PDO::FETCH_COLUMN));
}
// M6 Task 5: DNS is tried before the redirect message; a matching TXT verifies even when the home page redirects off-host.
function test_verify_dns_before_redirect_message() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A'); mkt_member_guard(false);
  $id = mkt_site_add('abc.com')['id']; $tok = mkt_sites_list()['sites'][0]['token'];
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34'], 'www.abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'https://abc.com/' ? ['code' => 301, 'headers' => ['location' => 'https://www.abc.com/'], 'body' => '']
    : throw new Exception("must not fetch $u");
  $GLOBALS['MKT_TXT_FAKE'] = ['abc.com' => []];
  $r = mkt_site_verify($id);
  assert_true(!$r['ok']); assert_eq('Your site redirects to https://www.abc.com/. Please add that address instead.', $r['msg']);
  $GLOBALS['MKT_TXT_FAKE'] = ['abc.com' => ["thesunny-verify=$tok"]];
  $r = mkt_site_verify($id);
  assert_true($r['ok']); assert_eq('dns', $r['method']);
  assert_true(mkt_sites_list()['sites'][0]['verified_at'] !== null);
}
