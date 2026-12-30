<?php
// OAuth connect (Task 2): state handling, Meta/Google exchange, routes. HTTP is faked by URL substring.

function mktc_creds(): void {
  mkt_setting_set('meta_app_id', 'APPID1'); mkt_secret_set('meta_app_secret', 'APPSECRET1');
  mkt_setting_set('google_client_id', 'GCID1'); mkt_secret_set('google_client_secret', 'GSECRET1');
}
// logs the admin in and returns the sid hash used for state binding
function mktc_login(): string { admin_in(); return mkt_oauth_sid_hash(); }
function mktc_state(string $url): string { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return (string)$q['state']; }
function mktc_resp($j, int $status = 200): array { return ['status' => $status, 'headers' => [], 'body' => json_encode($j), 'json' => $j]; }
function mktc_meta_fake(array &$calls, ?array $accounts = null): void {
  $accounts ??= [['id' => 'P1', 'name' => 'My Page', 'access_token' => 'PAGETOKEN', 'instagram_business_account' => ['id' => '1789', 'username' => 'mypage']]];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b, $t) use (&$calls, $accounts) {
    $calls[] = $u;
    if (strpos($u, 'oauth/access_token') !== false) return mktc_resp(isset($b['fb_exchange_token']) ? ['access_token' => 'LONGUSERTOKEN'] : ['access_token' => 'SHORTTOKEN']);
    if (strpos($u, '/me/accounts') !== false) return mktc_resp(['data' => $accounts]);
    return mktc_resp([], 404);
  };
}

function test_oauth_start_needs_app_credentials() {
  mktc_login();
  assert_eq(false, mkt_oauth_start('meta')['ok']); assert_eq(false, mkt_oauth_start('google')['ok']);
  mkt_setting_set('meta_app_id', 'APPID1');
  assert_eq(false, mkt_oauth_start('meta')['ok'], 'secret missing');
  mkt_secret_set('meta_app_secret', '');
  assert_eq(false, mkt_oauth_start('meta')['ok'], 'empty secret is unset');
}
function test_oauth_start_url_has_scopes_state_redirect() {
  mktc_login(); mktc_creds();
  $m = mkt_oauth_start('meta');
  assert_true($m['ok']);
  foreach (['pages_manage_posts', 'instagram_content_publish', 'redirect_uri=https%3A%2F%2Fthesunny.in%2Fapi%2Fmkt%2Foauth%2Fmeta%2Fcallback', 'state=', 'client_id=APPID1', '/v24.0/dialog/oauth'] as $s)
    assert_true(strpos($m['url'], $s) !== false, "meta url lacks $s: " . $m['url']);
  assert_true(strpos($m['url'], 'APPSECRET1') === false, 'secret in url');
  $g = mkt_oauth_start('google');
  foreach (['access_type=offline', 'youtube.upload', 'prompt=consent', 'oauth%2Fgoogle%2Fcallback'] as $s) assert_true(strpos($g['url'], $s) !== false, "google url lacks $s");
  $st = json_decode((string)mkt_setting('oauth_state:' . hash('sha256', mktc_state($m['url']))), true);
  assert_eq(['meta', now() + 600], [$st['p'], $st['exp']]);
  mkt_setting_set('graph_version', 'v99.0');
  assert_true(strpos(mkt_oauth_start('meta')['url'], '/v99.0/dialog/oauth') !== false);
}
function test_oauth_callback_rejects_bad_state() {
  $sid = mktc_login(); mktc_creds();
  $calls = 0; $GLOBALS['MKT_HTTP_FAKE'] = function () use (&$calls) { $calls++; return mktc_resp([], 500); };
  $GLOBALS['TS_NOW'] = 1800000000;
  assert_eq(false, mkt_oauth_callback('meta', 'c', str_repeat('a', 48), $sid)['ok'], 'unknown');
  $s = mktc_state(mkt_oauth_start('meta')['url']);
  assert_eq(false, mkt_oauth_callback('google', 'c', $s, $sid)['ok'], 'wrong p');
  $s = mktc_state(mkt_oauth_start('meta')['url']);
  assert_eq(false, mkt_oauth_callback('meta', 'c', $s, hash('sha256', 'other'))['ok'], 'other session');
  $s = mktc_state(mkt_oauth_start('meta')['url']); $GLOBALS['TS_NOW'] += 601;
  assert_eq(false, mkt_oauth_callback('meta', 'c', $s, $sid)['ok'], 'expired');
  $GLOBALS['TS_NOW'] -= 601;
  $s = mktc_state(mkt_oauth_start('meta')['url']);
  mkt_oauth_callback('meta', '', $s, $sid); // state is consumed even though the code is empty
  assert_eq(false, mkt_oauth_callback('meta', 'c', $s, $sid)['ok'], 'reused');
  assert_eq('bad_state', mkt_oauth_callback('meta', 'c', $s, $sid)['code']);
  assert_eq(0, $calls, 'no HTTP call for rejected states');
}
function test_meta_callback_stores_page_and_ig() {
  $sid = mktc_login(); mktc_creds(); $calls = [];
  mktc_meta_fake($calls);
  $s = mktc_state(mkt_oauth_start('meta')['url']);
  $r = mkt_oauth_callback('meta', 'CODE1', $s, $sid);
  assert_eq(true, $r['ok'], $r['msg']);
  $c = mkt_conn('meta');
  assert_eq('1789', $c['ids']['ig_id']); assert_eq('P1', $c['ids']['page_id']); assert_eq('mypage', $c['ids']['ig_username']);
  assert_eq([['id' => 'P1', 'name' => 'My Page']], $c['ids']['pages']);
  assert_true($c['connected'] === true && $c['last_ok'] > 0);
  assert_eq('PAGETOKEN', mkt_secret_get('meta_page_token')); assert_eq('LONGUSERTOKEN', mkt_secret_get('meta_user_token'));
  $j = mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'social_import'")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(['{"platform":"meta"}'], $j);
  $all = json_encode($c) . (string)mkt_setting('conn:meta');
  foreach (['PAGETOKEN', 'LONGUSERTOKEN', 'SHORTTOKEN', 'APPSECRET1'] as $x) assert_true(strpos($all, $x) === false, "$x leaked");
}
function test_meta_callback_several_pages_uses_choice() {
  $sid = mktc_login(); mktc_creds(); $calls = [];
  mktc_meta_fake($calls, [['id' => 'P1', 'name' => 'One', 'access_token' => 'T1'], ['id' => 'P2', 'name' => 'Two', 'access_token' => 'T2']]);
  assert_true(mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid)['ok']);
  assert_eq('P1', mkt_conn('meta')['ids']['page_id']); assert_eq(2, count(mkt_conn('meta')['ids']['pages']));
  assert_true(!isset(mkt_conn('meta')['ids']['ig_id']));
  assert_eq('T1', mkt_secret_get('meta_page_token'));
  $sv = mktadm_post('/api/mkt/connection-save', ['meta_page_choice' => 'P2']); assert_eq(true, $sv['ok'], json_encode($sv));
  assert_eq('P2', mkt_conn('meta')['ids']['page_id']); assert_eq('T2', mkt_secret_get('meta_page_token'));
}
function test_meta_callback_provider_failure_is_short_code() {
  $sid = mktc_login(); mktc_creds();
  $GLOBALS['MKT_HTTP_FAKE'] = fn() => mktc_resp(['error' => ['message' => 'Invalid code EAAleak123']], 400);
  $r = mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid);
  assert_eq([false, 'exchange_failed'], [$r['ok'], $r['code']]);
  assert_true(strpos(json_encode($r) . mkt_setting('conn:meta'), 'EAAleak123') === false);
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'social_import'")->fetchColumn());
}
function test_google_callback_requires_refresh_token() {
  $sid = mktc_login(); mktc_creds();
  $tok = ['access_token' => 'GACCESS'];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u) use (&$tok) {
    if (strpos($u, 'oauth2.googleapis.com/token') !== false) return mktc_resp($tok);
    if (strpos($u, 'youtube/v3/channels') !== false) return mktc_resp(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'My Channel']]]]);
    return mktc_resp([], 404);
  };
  $r = mkt_oauth_callback('google', 'C', mktc_state(mkt_oauth_start('google')['url']), $sid);
  assert_eq([false, 'no_refresh_token'], [$r['ok'], $r['code']]);
  assert_true(strpos($r['msg'], 'refresh token') !== false);
  assert_true(mkt_conn('google')['connected'] === false);
  $tok['refresh_token'] = '1//REFRESH';
  $r = mkt_oauth_callback('google', 'C', mktc_state(mkt_oauth_start('google')['url']), $sid);
  assert_eq(true, $r['ok'], $r['msg']);
  assert_eq(['channel_id' => 'UC1', 'channel_title' => 'My Channel'], mkt_conn('google')['ids']);
  assert_eq('1//REFRESH', mkt_secret_get('google_refresh_token'));
  assert_eq(['{"platform":"google"}'], mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'social_import'")->fetchAll(PDO::FETCH_COLUMN));
}
function test_oauth_routes_redirect() {
  mktc_login(); mktc_creds(); $calls = [];
  mktc_meta_fake($calls);
  $r = mktadm_get('/api/mkt/oauth/meta/start');
  assert_true(strpos($r['_redirect'], 'https://www.facebook.com/') === 0);
  $s = mktc_state($r['_redirect']);
  $r = mktadm_get('/api/mkt/oauth/meta/callback', ['code' => 'C', 'state' => $s]);
  assert_eq('/marketing-agent/#settings?connected=meta', $r['_redirect']);
  $r = mktadm_get('/api/mkt/oauth/meta/callback', ['code' => 'C', 'state' => $s]);
  assert_eq('/marketing-agent/#settings?connect_error=bad_state', $r['_redirect']);
  $r = mktadm_get('/api/mkt/oauth/google/callback', ['error' => 'access_denied']);
  assert_eq('/marketing-agent/#settings?connect_error=denied', $r['_redirect']);
  mkt_setting_set('meta_app_id', '');
  assert_eq('/marketing-agent/#settings?connect_error=no_credentials', mktadm_get('/api/mkt/oauth/meta/start')['_redirect']);
}
function test_connections_route_never_returns_secrets() {
  $sid = mktc_login(); mktc_creds(); $calls = [];
  mktc_meta_fake($calls);
  mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid);
  mkt_secret_set('google_refresh_token', '1//REFRESH');
  $r = mktadm_get('/api/mkt/connections');
  assert_eq([true, true, false], [$r['ok'], $r['app_set']['meta'], $r['connected'] ?? false]);
  assert_eq(true, $r['meta']['connected']);
  $j = json_encode($r);
  foreach (['PAGETOKEN', 'LONGUSERTOKEN', 'APPSECRET1', 'GSECRET1', '1//REFRESH'] as $x) assert_true(strpos($j, $x) === false, "$x leaked");
  $sv = mktadm_post('/api/mkt/connection-save', ['meta_app_id' => 'NEWAPPID', 'meta_app_secret' => 'NEWSECRET9']);
  assert_eq(true, $sv['ok']); assert_true(strpos(json_encode($sv), 'NEWSECRET9') === false);
  assert_eq('NEWSECRET9', mkt_secret_get('meta_app_secret')); assert_eq('NEWAPPID', mkt_setting('meta_app_id'));
  assert_true(strpos(json_encode(mktadm_get('/api/mkt/connections')), 'NEWSECRET9') === false);
  assert_eq('NEWAPPID', mktadm_get('/api/mkt/connections')['meta_app_id'], 'the App ID is not secret and is returned');
  assert_eq(false, mktadm_post('/api/mkt/connection-save', ['meta_app_id' => 'bad id'])['ok']);
}
function test_disconnect_route_clears_tokens() {
  $sid = mktc_login(); mktc_creds(); $calls = [];
  mktc_meta_fake($calls);
  mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid);
  assert_eq(false, mktadm_post('/api/mkt/disconnect', ['p' => 'x'])['ok']);
  assert_eq(true, mktadm_post('/api/mkt/disconnect', ['p' => 'meta'])['ok']);
  assert_true(mkt_conn('meta')['connected'] === false); assert_true(!mkt_secret_isset('meta_page_token'));
}

function mktc_hit(string $path, array $q) {
  $_GET = $q;
  try { return call('route', 'GET', $path); } catch (TextOut $t) { return $t; }
}
function test_oauth_callback_first_hit_without_cookie_gets_interstitial() {
  $sid = mktc_login(); mktc_creds(); $calls = 0;
  $GLOBALS['MKT_HTTP_FAKE'] = function () use (&$calls) { $calls++; return mktc_resp([], 500); };
  $s = mktc_state(mkt_oauth_start('meta')['url']);
  $ck = $GLOBALS['TS_COOKIE_IN']['ts_admin']; unset($GLOBALS['TS_COOKIE_IN']['ts_admin']);
  $t = mktc_hit('/api/mkt/oauth/meta/callback', ['code' => 'C"<x>', 'state' => $s]);
  assert_true($t instanceof TextOut, 'interstitial expected');
  assert_true(str_contains($t->type, 'text/html') && ($t->headers['Cache-Control'] ?? '') === 'no-store');
  assert_true(str_contains($t->text, 'hop=1') && str_contains($t->text, 'state=' . $s) && str_contains($t->text, '/api/mkt/oauth/meta/callback?'));
  assert_true(!str_contains($t->text, '<x>') && !str_contains($t->text, 'C"'), 'code must be escaped');
  assert_eq(0, $calls);
  assert_true(mkt_setting('oauth_state:' . hash('sha256', $s)) !== null, 'state not consumed');
  // the same-site second hit carries the cookie and completes
  $calls2 = [];
  mktc_meta_fake($calls2);
  $GLOBALS['TS_COOKIE_IN']['ts_admin'] = $ck;
  $s2 = mktc_state(mkt_oauth_start('meta')['url']);
  $r = mktc_hit('/api/mkt/oauth/meta/callback', ['code' => 'C', 'state' => $s2, 'hop' => '1']);
  assert_eq('/marketing-agent/#settings?connected=meta', $r['_redirect']);
}
function test_oauth_callback_hop_without_session_redirects_to_login() {
  $sid = mktc_login(); mktc_creds();
  $s = mktc_state(mkt_oauth_start('meta')['url']);
  unset($GLOBALS['TS_COOKIE_IN']['ts_admin']);
  $r = mktc_hit('/api/mkt/oauth/meta/callback', ['code' => 'C', 'state' => $s, 'hop' => '1']);
  assert_eq('/marketing-agent/#settings?connect_error=login', $r['_redirect']);
  assert_true(mkt_setting('oauth_state:' . hash('sha256', $s)) !== null, 'state not consumed');
}
function test_oauth_start_without_session_redirects_to_login() {
  mktc_creds();
  $r = mktc_hit('/api/mkt/oauth/google/start', []);
  assert_eq('/marketing-agent/#settings?connect_error=login', $r['_redirect']);
}
function test_meta_accounts_follow_paging_and_choice_on_page_two() {
  $sid = mktc_login(); mktc_creds(); $urls = [];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b) use (&$urls) {
    $urls[] = $u;
    if (strpos($u, 'oauth/access_token') !== false) return mktc_resp(['access_token' => 'TOK']);
    if (strpos($u, 'after=CUR') !== false) return mktc_resp(['data' => [['id' => 'P2', 'name' => 'Two', 'access_token' => 'T2', 'instagram_business_account' => ['id' => '55', 'username' => 'two']]]]);
    if (strpos($u, '/me/accounts') !== false) return mktc_resp(['data' => [['id' => 'P1', 'name' => 'One', 'access_token' => 'T1']],
      'paging' => ['next' => 'https://graph.facebook.com/v24.0/me/accounts?after=CUR']]);
    return mktc_resp([], 404);
  };
  mkt_setting_set('meta_page_choice', 'P2');
  assert_true(mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid)['ok']);
  assert_eq(['P2', '55', 2], [mkt_conn('meta')['ids']['page_id'], mkt_conn('meta')['ids']['ig_id'], count(mkt_conn('meta')['ids']['pages'])]);
  assert_eq('T2', mkt_secret_get('meta_page_token'));
}
function test_meta_accounts_never_follow_foreign_next_link() {
  $urls = [];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u) use (&$urls) {
    $urls[] = $u;
    return mktc_resp(['data' => [['id' => 'P1', 'name' => 'One', 'access_token' => 'T1']], 'paging' => ['next' => 'https://evil.test/steal']]);
  };
  assert_eq(1, count(mkt_meta_accounts('UT')['pages']));
  assert_eq(1, count($urls));
}
