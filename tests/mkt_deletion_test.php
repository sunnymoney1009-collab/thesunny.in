<?php
// Meta data-deletion callback (M5 Task 6): signed_request parsing, erase only the mapped workspaces, status route.
require_once __DIR__ . '/mkt_platform_keys_test.php';

function mdl_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function mdl_sr(array $payload, string $secret, ?string $sig = null): string {
  $p = mdl_b64(json_encode($payload));
  return mdl_b64($sig ?? hash_hmac('sha256', $p, $secret, true)) . '.' . $p;
}
function mdl_post(string $sr): array { $_GET = []; $GLOBALS['TS_BODY'] = ['signed_request' => $sr]; [$c, $d] = mkt_capture(routes()['POST /api/mkt/meta/data-deletion']); return $d + ['_status' => $c]; }
function mdl_status(string $code): array { $_GET = ['code' => $code]; [$c, $d] = mkt_capture(routes()['GET /api/mkt/deletion-status']); return $d + ['_status' => $c]; }
function mdl_connect(int $w): void {
  mkt_ws_use($w);
  mkt_conn_set('meta', ['page' => 'P'], 'Page'); mkt_secret_set('meta_page_token', 'PT' . $w); mkt_secret_set('meta_user_token', 'UT' . $w);
  mkt_db()->exec("INSERT INTO social_posts (platform, remote_id, kind, caption, hashtags, permalink, posted_at, likes, comments, views, fetched_at) VALUES
    ('facebook','f1','post','c','','',1,1,1,1,1), ('instagram','i1','post','c','','',1,1,1,1,1), ('youtube','y1','video','c','','',1,1,1,1,1)");
  mkt_ws_use(0);
}
function mdl_counts(int $w): array {
  mkt_ws_use($w);
  $r = ['conn' => mkt_conn('meta')['connected'], 'tok' => mkt_secret_get('meta_page_token') . mkt_secret_get('meta_user_token'),
    'fbig' => (int)mkt_db()->query("SELECT COUNT(*) FROM social_posts WHERE platform IN ('facebook','instagram')")->fetchColumn(),
    'yt' => (int)mkt_db()->query("SELECT COUNT(*) FROM social_posts WHERE platform = 'youtube'")->fetchColumn()];
  mkt_ws_use(0); return $r;
}

function test_signed_request_valid() {
  $sr = mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => '10001'], 'sec');
  assert_eq('10001', mkt_meta_parse_signed($sr, 'sec')['user_id']);
  assert_eq('10001', mkt_meta_parse_signed(mdl_sr(['algorithm' => 'hmac-sha256', 'user_id' => '10001'], 'sec'), 'sec')['user_id']);
}
function test_signed_request_forged() {
  $ok = ['algorithm' => 'HMAC-SHA256', 'user_id' => '1'];
  foreach ([mdl_sr($ok, 'other'), mdl_sr(['algorithm' => 'none', 'user_id' => '1'], 'sec'), mdl_sr(['algorithm' => 'HMAC-SHA256'], 'sec'),
    mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => ''], 'sec'), mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => 12], 'sec'),
    'nodot', '!!!.@@@', '', '.'] as $bad) assert_eq(null, mkt_meta_parse_signed($bad, 'sec'), $bad);
  assert_eq(null, mkt_meta_parse_signed(mdl_sr($ok, ''), ''));
}
function test_deletion_route_forged_400_changes_nothing() {
  $d = mpk_setup();
  try {
    mkt_secret_set('meta_app_secret', 'sec'); mdl_connect(3); db()->exec("INSERT INTO mkt_meta_users VALUES ('1', 3)");
    $r = mdl_post(mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => '1'], 'wrong'));
    assert_eq([400, 'bad request'], [$r['_status'], $r['error']]);
    assert_eq(400, mdl_post('garbage')['_status']);
    assert_eq(true, mdl_counts(3)['conn']); assert_eq(2, mdl_counts(3)['fbig']);
    assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_deletions')->fetchColumn());
    mkt_ws_use(0); mkt_setting_set('secret:meta_app_secret', ''); // secret unset
    assert_eq(400, mdl_post(mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => '1'], ''))['_status']);
  } finally { mpk_done($d); }
}
function test_deletion_erases_only_matching_ws() {
  $d = mpk_setup();
  try {
    mkt_secret_set('meta_app_secret', 'sec');
    foreach ([0, 3, 4] as $w) mdl_connect($w);
    db()->exec("INSERT INTO mkt_meta_users VALUES ('777', 3), ('888', 4), ('999', 0)");
    $r = mdl_post(mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => '777'], 'sec'));
    assert_eq(200, $r['_status']);
    assert_true(preg_match('/^[0-9a-f]{32}$/', $r['confirmation_code']) === 1);
    assert_eq('https://thesunny.in/data-deletion.html?code=' . $r['confirmation_code'], $r['url']);
    assert_eq(['conn' => false, 'tok' => '', 'fbig' => 0, 'yt' => 1], mdl_counts(3));
    foreach ([0, 4] as $w) assert_eq(['conn' => true, 'tok' => "PT$w" . "UT$w", 'fbig' => 2, 'yt' => 1], mdl_counts($w));
    assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM mkt_meta_users WHERE w = 3")->fetchColumn());
    assert_eq(2, (int)db()->query("SELECT COUNT(*) FROM mkt_meta_users")->fetchColumn());
    mkt_ws_use(3); assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'privacy'")->fetchColumn()); mkt_ws_use(0);
    $row = db()->query('SELECT * FROM mkt_deletions')->fetch();
    assert_eq([1, 'done'], [(int)$row['workspaces'], $row['status']]);
    $s = mdl_status($r['confirmation_code']);
    assert_eq([200, true, 'done'], [$s['_status'], $s['ok'], $s['status']]); assert_eq((int)$row['at'], $s['at']);
  } finally { mpk_done($d); }
}
function test_deletion_unknown_user() {
  $d = mpk_setup();
  try {
    mkt_secret_set('meta_app_secret', 'sec'); mdl_connect(3); db()->exec("INSERT INTO mkt_meta_users VALUES ('777', 3)");
    $r = mdl_post(mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => '555'], 'sec'));
    assert_eq(200, $r['_status']); assert_true(isset($r['confirmation_code']));
    assert_eq(0, (int)db()->query('SELECT workspaces FROM mkt_deletions')->fetchColumn());
    assert_eq(['conn' => true, 'tok' => 'PT3UT3', 'fbig' => 2, 'yt' => 1], mdl_counts(3));
  } finally { mpk_done($d); }
}
function test_deletion_status_bad_code_404() {
  foreach (['', 'abc', str_repeat('g', 32), str_repeat('a', 32), str_repeat('a', 33)] as $c) {
    $r = mdl_status($c); assert_eq([404, false], [$r['_status'], $r['ok']], $c);
  }
  $_GET = ['code' => ['x']]; assert_eq(404, mkt_capture(routes()['GET /api/mkt/deletion-status'])[0]);
}
function test_deletion_routes_rate_limited() {
  $ip = client_ip();
  for ($i = 0; $i < 60; $i++) rate_hit('mkt-del:' . md5($ip));
  assert_eq(429, mdl_post('x')['_status']);
  for ($i = 0; $i < 30; $i++) rate_hit('mkt-delstat:' . md5($ip));
  assert_eq(429, mdl_status(str_repeat('a', 32))['_status']);
}

function test_deletion_one_ws_fails_others_erased() {
  $d = mpk_setup();
  $log = $d . '/err.log'; $old = ini_set('error_log', $log);
  try {
    mkt_secret_set('meta_app_secret', 'sec');
    mdl_connect(3);
    if (!is_dir($d . '/ws')) mkdir($d . '/ws', 0750, true);
    file_put_contents($d . '/ws/w2.sqlite', str_repeat('not a database ', 100)); // workspace 2 cannot be opened
    db()->exec("INSERT INTO mkt_meta_users VALUES ('777', 2), ('777', 3)");
    $r = mdl_post(mdl_sr(['algorithm' => 'HMAC-SHA256', 'user_id' => '777'], 'sec'));
    assert_eq(200, $r['_status']); assert_true(isset($r['confirmation_code']));
    assert_eq(0, mkt_ws_current(), 'workspace restored to 0');
    assert_eq(['conn' => false, 'tok' => '', 'fbig' => 0, 'yt' => 1], mdl_counts(3), 'the good workspace is still erased');
    assert_eq(['2'], array_map('strval', db()->query("SELECT w FROM mkt_meta_users WHERE fb_user_id = '777'")->fetchAll(PDO::FETCH_COLUMN)), 'the failed workspace keeps its row for the retry');
    $row = db()->query('SELECT * FROM mkt_deletions')->fetch();
    assert_eq([1, 'partial'], [(int)$row['workspaces'], $row['status']]);
    assert_true(str_contains((string)@file_get_contents($log), 'workspace 2 failed'), 'logged');
  } finally { ini_set('error_log', (string)$old); mkt_ws_use(0); mpk_done($d); }
}
