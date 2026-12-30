<?php
// Member OAuth connect (M5 Task 2): member start, shared callback dispatch, connections API, connection details.
require_once __DIR__ . '/mkt_member_test.php';
require_once __DIR__ . '/mkt_connect_test.php';
require_once __DIR__ . '/mkt_platform_keys_test.php';

// File-backed ws0 (so member workspaces can read the platform app credentials) with the Meta and Google apps set.
function mcn_env(bool $approved = true): string {
  $d = mpk_setup(); mktc_creds();
  if ($approved) { mkt_setting_set('mkt_meta_review', 'approved'); mkt_setting_set('mkt_google_review', 'approved'); }
  return $d;
}
// A logged-in member with a workspace; returns its session so tests can switch between members.
function mcn_member(string $email, string $brand = 'A Co'): array {
  $a = mkt_test_member($email); $a['ws'] = mkt_ws_create($a['id'], $brand);
  $a['cookie'] = $GLOBALS['TS_COOKIE_IN']; $a['hdr'] = $GLOBALS['TS_HEADERS_IN']; mkt_ws_use(0);
  return $a;
}
function mcn_as(array $m): void { $GLOBALS['TS_COOKIE_IN'] = $m['cookie']; $GLOBALS['TS_HEADERS_IN'] = $m['hdr']; $_GET = []; }
function mcn_post(string $path, array $b): array { $_GET = []; $r = mkt_mcall('POST ' . $path, $b); mkt_ws_use(0); return $r; }
function mcn_get(string $path): array { $_GET = []; $r = mkt_mcall('GET ' . $path); mkt_ws_use(0); return $r; }
function mcn_rows(): array { return db()->query('SELECT * FROM mkt_oauth_states')->fetchAll(); }
// Meta HTTP fake with the connection-detail endpoints; $calls counts every provider call.
function mcn_meta_fake(array &$calls, array $perms = ['pages_show_list', 'pages_manage_posts'], string $fb = '10001'): void {
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b) use (&$calls, $perms, $fb) {
    $calls[] = $u;
    if (strpos($u, 'oauth/access_token') !== false)
      return mktc_resp(isset($b['fb_exchange_token']) ? ['access_token' => 'LONGUSERTOKEN', 'expires_in' => 5184000] : ['access_token' => 'SHORTTOKEN']);
    if (strpos($u, '/me/accounts') !== false) return mktc_resp(['data' => [['id' => 'P1', 'name' => 'My Page', 'access_token' => 'PAGETOKEN',
      'picture' => ['data' => ['url' => 'https://cdn.example/p1.jpg']], 'instagram_business_account' => ['id' => '1789', 'username' => 'mypage']]]]);
    if (strpos($u, '/me/permissions') !== false)
      return mktc_resp(['data' => array_merge(array_map(fn($p) => ['permission' => $p, 'status' => 'granted'], $perms), [['permission' => 'business_management', 'status' => 'declined']])]);
    if (strpos($u, '/me?fields=id') !== false) return mktc_resp(['id' => $fb]);
    return mktc_resp([], 404);
  };
}
function mcn_start(string $p = 'meta'): string { $r = mcn_post('/api/mkt/my/oauth-start', ['p' => $p]); assert_eq(true, $r['ok'] ?? false, json_encode($r)); return mktc_state($r['url']); }
function mcn_callback(string $p, array $q) { $r = mktc_hit("/api/mkt/oauth/$p/callback", $q); $_GET = []; return $r; }
function mcn_stored(int $w, string $p = 'meta'): bool {
  mkt_ws_use($w); $c = mkt_conn($p)['connected']; $s = mkt_secret_isset($p === 'meta' ? 'meta_page_token' : 'google_refresh_token'); mkt_ws_use(0);
  return $c || $s;
}

function test_member_connect_start_pending_review_409() {
  $d = mcn_env(false);
  try {
    $a = mcn_member('a@x.in');
    $r = mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta']);
    assert_eq([409, false, 'pending', MKT_REVIEW_PENDING['meta']], [$r['_status'], $r['ok'], $r['review'] ?? null, $r['msg'] ?? null]);
    assert_eq('Posting to your own Facebook and Instagram opens after Meta approves thesunny.in. Until then, approved pieces are ready to post by hand.', MKT_REVIEW_PENDING['meta']);
    assert_eq('pending', mkt_review_state('google'));
    mkt_setting_set('mkt_google_review', 'Approved');
    assert_eq('pending', mkt_review_state('google'), 'only the exact value approved counts');
    mkt_setting_set('mkt_google_review', 'approved');
    mkt_ws_use($a['ws']); assert_eq('approved', mkt_review_state('google'), 'read from ws0 in a member workspace'); mkt_ws_use(0);
    assert_eq(0, count(mcn_rows()));
  } finally { mpk_done($d); }
}
function test_member_connect_start_ok_writes_state() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $GLOBALS['TS_NOW'] = 1800000000;
    $r = mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta']);
    assert_eq(true, $r['ok'], json_encode($r));
    assert_true(str_starts_with($r['url'], 'https://www.facebook.com/v24.0/dialog/oauth?'), $r['url']);
    foreach (['redirect_uri=https%3A%2F%2Fthesunny.in%2Fapi%2Fmkt%2Foauth%2Fmeta%2Fcallback', 'client_id=APPID1', 'instagram_content_publish'] as $s)
      assert_true(str_contains($r['url'], $s), "url lacks $s");
    assert_true(!str_contains($r['url'], 'read_insights') && !str_contains($r['url'], 'APPSECRET1'));
    $rows = mcn_rows(); assert_eq(1, count($rows));
    assert_eq([hash('sha256', mktc_state($r['url'])), $a['ws'], $a['id'], 'meta', hash('sha256', $a['cookie']['ts_sess']), 1800000000 + MKT_OAUTH_TTL],
      [$rows[0]['hash'], (int)$rows[0]['w'], (int)$rows[0]['user_id'], $rows[0]['p'], $rows[0]['sid_hash'], (int)$rows[0]['exp']]);
    assert_eq(null, mkt_setting('oauth_state:' . $rows[0]['hash']), 'no owner state written');
    // an expired row is swept by the next start; the google start uses the shared google redirect
    $GLOBALS['TS_NOW'] += MKT_OAUTH_TTL + 1;
    $g = mcn_post('/api/mkt/my/oauth-start', ['p' => 'google']);
    assert_true(str_contains($g['url'], 'oauth%2Fgoogle%2Fcallback') && str_contains($g['url'], 'access_type=offline'));
    assert_eq(['google'], array_column(mcn_rows(), 'p'));
    assert_eq(422, mcn_post('/api/mkt/my/oauth-start', ['p' => 'x'])['_status']);
  } finally { mpk_done($d); }
}
function test_member_connect_start_insight_scopes_and_required_list() {
  assert_eq(MKT_META_SCOPES, mkt_meta_scopes());
  mkt_setting_set('mkt_meta_insight_scopes', '1');
  assert_eq(MKT_META_SCOPES . ',read_insights,instagram_manage_insights', mkt_meta_scopes());
  assert_eq(MKT_META_SCOPES, implode(',', MKT_REQUIRED_SCOPES['meta']));
  assert_eq(MKT_GOOGLE_SCOPES, implode(' ', MKT_REQUIRED_SCOPES['google']));
  admin_in(); mktc_creds();
  assert_true(str_contains(mkt_oauth_start('meta')['url'], 'read_insights'), 'owner start uses mkt_meta_scopes');
}
function test_member_connect_start_social_limit() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); mkt_test_plan($a['id'], ['mkt_max_social' => 1]);
    mkt_ws_use($a['ws']); mkt_conn_set('google', ['channel_id' => 'UC1'], 'Ch'); assert_eq(1, mkt_member_social_used()); mkt_ws_use(0);
    $r = mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta']);
    assert_eq([403, 'Your plan allows 1 social account(s). Disconnect one or upgrade your plan.'], [$r['_status'], $r['msg'] ?? '']);
    assert_eq(0, count(mcn_rows()));
    assert_eq(true, mcn_post('/api/mkt/my/oauth-start', ['p' => 'google'])['ok'], 'a reconnect is still allowed');
  } finally { mpk_done($d); }
}
function test_member_connect_start_no_app_and_rate_limit() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in');
    mkt_setting_set('google_client_id', '');
    $r = mcn_post('/api/mkt/my/oauth-start', ['p' => 'google']);
    assert_eq([409, 'Posting is not set up yet. Please try again later.'], [$r['_status'], $r['msg']]);
    for ($i = 0; $i < 10; $i++) assert_eq(true, mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta'])['ok']);
    assert_eq(429, mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta'])['_status']);
  } finally { mpk_done($d); }
}
function test_member_connect_start_csrf_and_read_only() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in');
    $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad'];
    assert_eq(403, mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta'])['_status']);
    mcn_as($a);
    db()->prepare("UPDATE mkt_workspaces SET status = 'suspended' WHERE id = ?")->execute([$a['ws']]);
    assert_eq(403, mcn_post('/api/mkt/my/oauth-start', ['p' => 'meta'])['_status']);
    assert_eq(0, count(mcn_rows()));
  } finally { mpk_done($d); }
}
function test_member_connect_callback_stores_in_own_ws() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $calls = [];
    mcn_meta_fake($calls);
    $s = mcn_start('meta');
    $r = mcn_callback('meta', ['code' => 'C', 'state' => $s]);
    assert_eq('/marketing-agent/dashboard/#connections?connected=meta', $r['_redirect']);
    assert_eq(0, mkt_ws_current(), 'ends in workspace 0');
    assert_true(!mkt_conn('meta')['connected'] && !mkt_secret_isset('meta_page_token'), 'ws0 untouched');
    assert_eq(null, mkt_setting('conn:meta'));
    mkt_ws_use($a['ws']);
    assert_eq('PAGETOKEN', mkt_secret_get('meta_page_token')); assert_eq('LONGUSERTOKEN', mkt_secret_get('meta_user_token'));
    $c = mkt_conn('meta');
    assert_eq([true, 'P1', 'https://cdn.example/p1.jpg', ['pages_show_list', 'pages_manage_posts'], '10001'],
      [$c['connected'], $c['ids']['page_id'], $c['ids']['picture'], $c['ids']['granted'], $c['ids']['fb_user_id']]);
    assert_true($c['ids']['expires_at'] === now() + 5184000 && $c['last_ok'] > 0);
    assert_eq(['{"platform":"meta"}'], mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'social_import'")->fetchAll(PDO::FETCH_COLUMN));
    mkt_ws_use(0);
    assert_eq([['fb_user_id' => '10001', 'w' => $a['ws']]], array_map(fn($x) => ['fb_user_id' => $x['fb_user_id'], 'w' => (int)$x['w']], db()->query('SELECT * FROM mkt_meta_users')->fetchAll()));
    assert_eq(0, count(mcn_rows()), 'state consumed');
    $all = json_encode($c);
    foreach (['PAGETOKEN', 'LONGUSERTOKEN', 'SHORTTOKEN', 'APPSECRET1'] as $x) assert_true(!str_contains($all, $x), "$x leaked");
  } finally { mpk_done($d); }
}
function test_member_connect_callback_other_session_refused() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $b = mcn_member('b@x.in', 'B Co'); $calls = [];
    mcn_meta_fake($calls);
    mcn_as($a); $s = mcn_start('meta');
    mcn_as($b);
    $r = mcn_callback('meta', ['code' => 'C', 'state' => $s]);
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=bad_state', $r['_redirect']);
    assert_eq([0, 0, false, false, false], [count($calls), count(mcn_rows()), mcn_stored($a['ws']), mcn_stored($b['ws']), mcn_stored(0)]);
    assert_eq(0, mkt_ws_current());
    // no member session at all
    mcn_as($a); $s = mcn_start('meta'); unset($GLOBALS['TS_COOKIE_IN']['ts_sess']);
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=bad_state', mcn_callback('meta', ['code' => 'C', 'state' => $s])['_redirect']);
    // the same user's other session (another browser) does not match the bound session either
    mcn_as($a); $s = mcn_start('meta');
    call('login', ['email' => 'a@x.in', 'password' => 'secret123']);
    $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=bad_state', mcn_callback('meta', ['code' => 'C', 'state' => $s])['_redirect']);
    assert_eq([0, false], [count($calls), mcn_stored($a['ws'])]);
    mkt_ws_use($a['ws']); assert_true((int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'connect'")->fetchColumn() >= 1, 'failure logged in the workspace'); mkt_ws_use(0);
  } finally { mpk_done($d); }
}
function test_member_connect_callback_reused_expired_wrong_p_denied() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $calls = [];
    mcn_meta_fake($calls); $GLOBALS['TS_NOW'] = 1800000000;
    $s = mcn_start('meta');
    assert_eq('/marketing-agent/dashboard/#connections?connected=meta', mcn_callback('meta', ['code' => 'C', 'state' => $s])['_redirect']);
    $n = count($calls);
    // reused: the row is gone, so the owner path runs and refuses it (no admin session)
    assert_eq('/marketing-agent/#settings?connect_error=login', mcn_callback('meta', ['code' => 'C', 'state' => $s, 'hop' => '1'])['_redirect']);
    assert_eq('bad_state', mkt_member_oauth_callback('meta', 'C', $s, hash('sha256', $a['cookie']['ts_sess']))['code']);
    assert_eq(true, mkt_member_oauth_callback('meta', 'C', $s, '')['member']);
    mcn_as($a); $s = mcn_start('meta'); $GLOBALS['TS_NOW'] += MKT_OAUTH_TTL + 1;
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=bad_state', mcn_callback('meta', ['code' => 'C', 'state' => $s])['_redirect'], 'expired');
    mcn_as($a); $s = mcn_start('meta');
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=bad_state', mcn_callback('google', ['code' => 'C', 'state' => $s])['_redirect'], 'wrong p');
    mcn_as($a); $s = mcn_start('meta');
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=denied', mcn_callback('meta', ['error' => 'access_denied', 'state' => $s])['_redirect']);
    assert_eq([$n, 0, 0], [count($calls), count(mcn_rows()), mkt_ws_current()]);
  } finally { mpk_done($d); }
}
function test_member_connect_callback_ws_suspended_between() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $calls = [];
    mcn_meta_fake($calls);
    $s = mcn_start('meta');
    db()->prepare("UPDATE mkt_workspaces SET status = 'suspended' WHERE id = ?")->execute([$a['ws']]);
    $r = mcn_callback('meta', ['code' => 'C', 'state' => $s]);
    assert_true(str_starts_with($r['_redirect'], '/marketing-agent/dashboard/#connections?connect_error='), $r['_redirect']);
    assert_eq([0, false, 0, 0], [count($calls), mcn_stored($a['ws']), count(mcn_rows()), mkt_ws_current()]);
    // a workspace that changed hands is refused too
    db()->prepare("UPDATE mkt_workspaces SET status = 'active' WHERE id = ?")->execute([$a['ws']]);
    $s = mcn_start('meta');
    db()->prepare('UPDATE mkt_workspaces SET user_id = 999 WHERE id = ?')->execute([$a['ws']]);
    assert_true(str_contains(mcn_callback('meta', ['code' => 'C', 'state' => $s])['_redirect'], 'connect_error='));
    assert_eq([0, false], [count($calls), mcn_stored($a['ws'])]);
  } finally { mpk_done($d); }
}
function test_member_connect_callback_exchange_failure() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in');
    $GLOBALS['MKT_HTTP_FAKE'] = fn() => mktc_resp(['error' => ['message' => 'Invalid code EAAleak123']], 400);
    $s = mcn_start('meta');
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=exchange_failed', mcn_callback('meta', ['code' => 'C', 'state' => $s])['_redirect']);
    assert_eq(0, mkt_ws_current());
    mkt_ws_use($a['ws']);
    $ev = implode("\n", mkt_db()->query('SELECT text FROM events')->fetchAll(PDO::FETCH_COLUMN));
    assert_true(str_contains($ev, 'exchange_failed') && !str_contains($ev, 'EAAleak123'), $ev);
    assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'social_import'")->fetchColumn());
    mkt_ws_use(0);
  } finally { mpk_done($d); }
}
function test_member_connect_callback_dual_session() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $calls = [];
    mcn_meta_fake($calls);
    admin_in(); $admin_hdr = $GLOBALS['TS_HEADERS_IN'];
    $GLOBALS['TS_COOKIE_IN'] = $a['cookie'] + $GLOBALS['TS_COOKIE_IN'];
    assert_true(isset($GLOBALS['TS_COOKIE_IN']['ts_admin'], $GLOBALS['TS_COOKIE_IN']['ts_sess']));
    $both = $GLOBALS['TS_COOKIE_IN'];
    $GLOBALS['TS_HEADERS_IN'] = $a['hdr']; $sm = mcn_start('meta');
    $GLOBALS['TS_HEADERS_IN'] = $admin_hdr; $so = mktc_state(mkt_oauth_start('meta')['url']);
    $GLOBALS['TS_COOKIE_IN'] = $both;
    assert_eq('/marketing-agent/dashboard/#connections?connected=meta', mcn_callback('meta', ['code' => 'C', 'state' => $sm])['_redirect']);
    assert_true(mcn_stored($a['ws']) && !mcn_stored(0), 'member state lands in the member workspace');
    $GLOBALS['TS_COOKIE_IN'] = $both;
    assert_eq('/marketing-agent/#settings?connected=meta', mcn_callback('meta', ['code' => 'C', 'state' => $so])['_redirect']);
    assert_true(mcn_stored(0), 'owner state lands in workspace 0');
    assert_eq('PAGETOKEN', mkt_secret_get('meta_page_token'));
    $mu = db()->query('SELECT w FROM mkt_meta_users ORDER BY w')->fetchAll(PDO::FETCH_COLUMN);
    assert_eq([0, $a['ws']], array_map('intval', $mu));
  } finally { mpk_done($d); }
}
function test_member_connect_connections_shape_no_secrets() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $calls = [];
    mcn_meta_fake($calls);
    mcn_callback('meta', ['code' => 'C', 'state' => mcn_start('meta')]);
    mcn_as($a);
    $r = mcn_get('/api/mkt/my/connections');
    assert_eq(true, $r['ok'], json_encode($r));
    $m = $r['meta'];
    foreach (['connected', 'label', 'picture', 'expires_at', 'last_ok', 'last_error', 'granted', 'missing', 'pages', 'page_id', 'review', 'limit', 'app_ready'] as $k)
      assert_true(array_key_exists($k, $m), "meta lacks $k");
    assert_eq([true, 'P1', [['id' => 'P1', 'name' => 'My Page']], 'approved', true, ['used' => 1, 'max' => 1]], [$m['connected'], $m['page_id'], $m['pages'], $m['review'], $m['app_ready'], $m['limit']]);
    assert_true(in_array('instagram_content_publish', $m['missing'], true) && !in_array('pages_manage_posts', $m['missing'], true));
    $g = $r['google'];
    assert_eq([false, '', 0, [], MKT_REQUIRED_SCOPES['google']], [$g['connected'], $g['picture'], $g['expires_at'], $g['granted'], $g['missing']]);
    assert_true(!array_key_exists('pages', $g));
    $j = json_encode($r);
    foreach (['PAGETOKEN', 'LONGUSERTOKEN', 'SHORTTOKEN', 'APPSECRET1', 'GSECRET1', '10001', 'fb_user_id'] as $x) assert_true(!str_contains($j, $x), "$x leaked");
    // ws0 has no connection, the member reply is from the member's workspace
    assert_eq(false, mkt_conn('meta')['connected']);
  } finally { mpk_done($d); }
}
function test_member_connect_disconnect_clears_meta_users() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in'); $calls = [];
    mcn_meta_fake($calls);
    mcn_callback('meta', ['code' => 'C', 'state' => mcn_start('meta')]);
    db()->exec("INSERT INTO mkt_meta_users (fb_user_id, w) VALUES ('10001', 0), ('777', 99)");
    mcn_as($a);
    assert_eq(422, mcn_post('/api/mkt/my/disconnect', ['p' => 'x'])['_status']);
    assert_eq(true, mcn_post('/api/mkt/my/disconnect', ['p' => 'meta'])['ok']);
    assert_eq(false, mcn_stored($a['ws']));
    assert_eq([0, 99], array_map('intval', db()->query('SELECT w FROM mkt_meta_users ORDER BY w')->fetchAll(PDO::FETCH_COLUMN)));
    $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad'];
    assert_eq(403, mcn_post('/api/mkt/my/disconnect', ['p' => 'google'])['_status']);
  } finally { mpk_done($d); }
}
function test_member_connect_meta_page_switch() {
  $d = mcn_env();
  try {
    $a = mcn_member('a@x.in');
    $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b) {
      if (strpos($u, 'oauth/access_token') !== false) return mktc_resp(['access_token' => 'TOK']);
      if (strpos($u, '/me/accounts') !== false) return mktc_resp(['data' => [['id' => 'P1', 'name' => 'One', 'access_token' => 'T1'], ['id' => 'P2', 'name' => 'Two', 'access_token' => 'T2',
        'picture' => ['data' => ['url' => 'https://cdn.example/two.jpg']]]]]);
      if (strpos($u, '/me?fields=id') !== false) return mktc_resp(['id' => '10001']);
      return mktc_resp([], 404);
    };
    mcn_callback('meta', ['code' => 'C', 'state' => mcn_start('meta')]);
    mcn_as($a);
    assert_eq(true, mcn_post('/api/mkt/my/meta-page', ['page_id' => 'P2'])['ok']);
    mkt_ws_use($a['ws']); $ids = mkt_conn('meta')['ids'];
    assert_eq(['P2', 'T2', 'https://cdn.example/two.jpg', '10001'], [$ids['page_id'], mkt_secret_get('meta_page_token'), $ids['picture'], $ids['fb_user_id']], 'details kept on page switch');
    mkt_ws_use(0);
    assert_eq(false, mcn_post('/api/mkt/my/meta-page', ['page_id' => 'P9'])['ok']);
  } finally { mpk_done($d); }
}
function test_member_connect_owner_connect_details_additive() {
  $sid = mktc_login(); mktc_creds(); $calls = [];
  mcn_meta_fake($calls, ['pages_show_list', 'instagram_content_publish']);
  $r = mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid);
  assert_eq(true, $r['ok'], $r['msg']);
  $ids = mkt_conn('meta')['ids'];
  assert_eq(['https://cdn.example/p1.jpg', now() + 5184000, ['pages_show_list', 'instagram_content_publish'], '10001', 'P1'],
    [$ids['picture'], $ids['expires_at'], $ids['granted'], $ids['fb_user_id'], $ids['page_id']]);
  assert_eq([['10001', 0]], array_map(fn($x) => [$x['fb_user_id'], (int)$x['w']], db()->query('SELECT * FROM mkt_meta_users')->fetchAll()));
  assert_true((bool)array_filter($calls, fn($u) => str_contains($u, '/me/accounts') && str_contains(urldecode($u), 'picture{url}')), 'accounts fields ask for the page picture');
  // a failed detail call never fails the connect
  $calls = []; mktc_meta_fake($calls);
  assert_eq(true, mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid)['ok']);
  assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM mkt_meta_users')->fetchColumn());
  // a reconnect with another Facebook account replaces this workspace's row
  mcn_meta_fake($calls, ['pages_show_list'], '20002');
  assert_eq(true, mkt_oauth_callback('meta', 'C', mktc_state(mkt_oauth_start('meta')['url']), $sid)['ok']);
  assert_eq(['20002'], db()->query('SELECT fb_user_id FROM mkt_meta_users')->fetchAll(PDO::FETCH_COLUMN));
  // google: granted from the token scope, picture from the channel thumbnail, no expiry
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u) {
    if (strpos($u, 'oauth2.googleapis.com/token') !== false) return mktc_resp(['access_token' => 'GA', 'refresh_token' => '1//R', 'scope' => 'https://www.googleapis.com/auth/youtube.upload  openid']);
    if (strpos($u, 'youtube/v3/channels') !== false) return mktc_resp(['items' => [['id' => 'UC1', 'snippet' => ['title' => 'Ch', 'thumbnails' => ['default' => ['url' => 'https://yt.example/t.jpg']]]]]]);
    return mktc_resp([], 404);
  };
  assert_eq(true, mkt_oauth_callback('google', 'C', mktc_state(mkt_oauth_start('google')['url']), $sid)['ok']);
  $g = mkt_conn('google')['ids'];
  assert_eq(['https://yt.example/t.jpg', ['https://www.googleapis.com/auth/youtube.upload', 'openid'], 'UC1'], [$g['picture'], $g['granted'], $g['channel_id']]);
  assert_true(!isset($g['expires_at']) || $g['expires_at'] === 0);
  // owner disconnect drops the ws0 Meta user row
  mktadm_post('/api/mkt/disconnect', ['p' => 'meta']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_meta_users')->fetchColumn());
}
