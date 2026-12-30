<?php
// Insights and the monthly report (M5 Task 5): fetch rules, 30-day window, auth errors, daily schedule, member report. No network.
require_once __DIR__ . '/../worker/lib/dispatch.php';
require_once __DIR__ . '/../worker/lib/pub_meta.php';
require_once __DIR__ . '/../worker/lib/pub_youtube.php';
require_once __DIR__ . '/../worker/lib/insights.php';
require_once __DIR__ . '/mkt_member_publish_test.php';

function mki_pub(string $target, string $status, string $remote, int $age_days = 1): int {
  $db = mkt_db();
  $db->prepare('INSERT INTO publications (piece_id, version_id, campaign_id, target, status, remote_id, posted_at, created_at, updated_at) VALUES (?, 1, 1, ?, ?, ?, ?, 1, 1)')
    ->execute([random_int(1, 1000000), $target, $status, $remote, now() - $age_days * 86400]);
  return (int)$db->lastInsertId();
}
function mki_row(int $id): array { return mkt_row('SELECT * FROM publications WHERE id = ?', [$id]); }
// ws0 with Meta and YouTube connected.
function mki_env(): string {
  $d = mpk_setup(); date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata'); $GLOBALS['MKT_LOG'] = [];
  mkt_conn_set('meta', ['page_id' => 'P1', 'ig_id' => 'IG1'], 'My Page'); mkt_secret_set('meta_page_token', 'PAGE-TOK');
  mkt_setting_set('google_client_id', 'GCID.apps'); mkt_platform_secret_isset('google_client_secret');
  mkt_secret_set('google_client_secret', 'GSEC'); mkt_secret_set('google_refresh_token', 'REFRESH');
  unset($GLOBALS['YT_TOKEN_CACHE']);
  return $d;
}
function mki_done(string $d): void { unset($GLOBALS['MKT_HTTP_FAKE'], $GLOBALS['YT_TOKEN_CACHE'], $GLOBALS['MKT_LOG']); mpk_done($d); }
// $auth = true makes every Graph call answer a 190 error.
function mki_fake(array &$calls, bool $auth = false, bool $ig_insights_fail = false): void {
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b) use (&$calls, $auth, $ig_insights_fail) {
    $calls[] = $u;
    if (str_contains($u, 'oauth2.googleapis.com')) return mktc_resp(['access_token' => 'YT-ACC', 'expires_in' => 3600]);
    if (str_contains($u, 'youtube/v3/videos'))
      return mktc_resp(['items' => [['id' => 'vid1', 'statistics' => ['viewCount' => '120', 'likeCount' => '9']]]]);
    if ($auth) return mktc_resp(['error' => ['code' => 190, 'message' => 'Token expired']], 400);
    if (str_contains($u, '/insights')) return $ig_insights_fail ? mktc_resp(['error' => ['code' => 100, 'message' => 'nope']], 400)
      : mktc_resp(['data' => [['name' => 'reach', 'values' => [['value' => 77]]], ['name' => 'views', 'values' => [['value' => 55]]]]]);
    if (str_contains($u, '/igpost')) return mktc_resp(['like_count' => 4, 'comments_count' => 2]);
    return mktc_resp(['likes' => ['summary' => ['total_count' => 12]], 'comments' => ['summary' => ['total_count' => 3]]]);
  };
}

function test_insights_fb_ig_yt_update() {
  $d = mki_env();
  try {
    $fb = mki_pub('fb_post', 'posted', 'fbpost'); $ig = mki_pub('ig_post', 'posted', 'igpost'); $yt = mki_pub('yt_short', 'posted', 'vid1');
    $calls = []; mki_fake($calls);
    assert_eq(3, insights_run());
    $r = mki_row($fb); assert_eq([12, 3, null, null], [(int)$r['likes'], (int)$r['comments'], $r['views'], $r['reach']]); assert_true($r['insights_at'] !== null);
    $r = mki_row($ig); assert_eq([4, 2, 55, 77], [(int)$r['likes'], (int)$r['comments'], (int)$r['views'], (int)$r['reach']]);
    $r = mki_row($yt); assert_eq([9, null, 120, null], [(int)$r['likes'], $r['comments'], (int)$r['views'], $r['reach']]);
    // IG insights error: likes kept, reach and views stay NULL
    $ig2 = mki_pub('ig_post', 'posted', 'igpost'); $calls = []; mki_fake($calls, false, true);
    insights_run();
    $r = mki_row($ig2); assert_eq([4, 2, null, null], [(int)$r['likes'], (int)$r['comments'], $r['views'], $r['reach']]);
    assert_true(!str_contains(json_encode($GLOBALS['MKT_LOG']), 'PAGE-TOK'));
  } finally { mki_done($d); }
}

function test_insights_window() {
  $d = mki_env();
  try {
    $old = mki_pub('fb_post', 'posted', 'old', 31); $q = mki_pub('fb_post', 'queued', 'q1'); $none = mki_pub('fb_post', 'posted', ''); $ok = mki_pub('fb_post', 'posted', 'ok', 29);
    $calls = []; mki_fake($calls);
    assert_eq(1, insights_run());
    assert_eq(null, mki_row($old)['insights_at']); assert_eq(null, mki_row($q)['insights_at']); assert_eq(null, mki_row($none)['insights_at']);
    assert_true(mki_row($ok)['insights_at'] !== null);
    assert_eq(1, count($calls));
  } finally { mki_done($d); }
}

function test_insights_auth_error_notes_conn() {
  $d = mki_env();
  try {
    $fb = mki_pub('fb_post', 'posted', 'fbpost'); $yt = mki_pub('yt_short', 'posted', 'vid1');
    $calls = []; mki_fake($calls, true);
    assert_eq(1, insights_run()); // only the YouTube row
    assert_true(mkt_conn('meta')['last_error'] !== '' || (string)(mkt_conn_raw('meta')['last_error'] ?? '') !== '');
    assert_eq(null, mki_row($fb)['insights_at']);
    assert_eq(120, (int)mki_row($yt)['views']);
  } finally { mki_done($d); }
}

function test_insights_schedule_once_per_day() {
  $d = mki_env();
  try {
    $GLOBALS['TS_NOW'] = strtotime('2027-01-05 03:59:00 Asia/Kolkata');
    assert_eq(false, mkt_insights_schedule());
    $GLOBALS['TS_NOW'] = strtotime('2027-01-05 04:00:00 Asia/Kolkata');
    assert_eq(true, mkt_insights_schedule()); assert_eq(false, mkt_insights_schedule());
    assert_eq(1, mpb_jobs('insights'));
    $GLOBALS['TS_NOW'] = strtotime('2027-01-06 05:00:00 Asia/Kolkata');
    assert_eq(true, mkt_insights_schedule()); assert_eq(2, mpb_jobs('insights'));
    // a member workspace keeps its own day marker
    $a = mcn_member('ins@x.in'); mkt_ws_use($a['ws']);
    mki_pub('fb_post', 'posted', 'r1');
    assert_eq(true, mkt_insights_schedule()); assert_eq(false, mkt_insights_schedule()); assert_eq(1, mpb_jobs('insights'));
    mkt_ws_use(0); assert_eq(2, mpb_jobs('insights'));
  } finally { mki_done($d); }
}

function test_insights_dispatch_not_metered() {
  $d = mki_env();
  try {
    $GLOBALS['MKT_DISPATCH_FAKE'] = fn(string $fn, array $args) => $fn === 'insights_run' ? 4 : null;
    assert_eq(true, mkt_dispatch(['kind' => 'insights', 'payload' => []]));
    assert_true(str_contains(implode("\n", $GLOBALS['MKT_LOG']), '4 row(s) updated'));
    assert_true(!in_array('insights', MKT_METERED_KINDS, true));
    unset($GLOBALS['MKT_DISPATCH_FAKE']);
  } finally { mki_done($d); }
}

function test_member_job_kinds_include_insights() {
  assert_true(in_array('insights', MKT_MEMBER_JOB_KINDS, true));
}

function test_member_report_needs_analytics() {
  $d = mki_env();
  try {
    $a = mcn_member('rep@x.in'); mcn_as($a);
    $r = mcn_get('/api/mkt/my/report');
    assert_eq(403, $r['_status']); assert_eq('plan', $r['need']); assert_eq('Monthly reports come with the Pro and Business plans.', $r['msg']);
    db()->exec('UPDATE plans SET mkt_analytics = 1 WHERE is_trial_plan = 1');
    mkt_ws_use($a['ws']);
    $in = fn(string $t, string $day, int $l, ?int $v, ?int $re) => mkt_db()->prepare("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, remote_id, posted_at, likes, comments, views, reach) VALUES (?, 1, 1, ?, 'posted', 'r', ?, ?, 1, ?, ?)")
      ->execute([random_int(1, 1000000), $t, strtotime("$day Asia/Kolkata"), $l, $v, $re]);
    $in('fb_post', '2027-01-02 10:00', 10, null, null); $in('fb_post', '2027-01-31 23:30', 5, null, null);
    $in('ig_post', '2027-01-10 10:00', 3, 40, 30); $in('yt_short', '2027-01-15 10:00', 7, 100, null);
    $in('fb_post', '2027-02-01 00:30', 99, 99, 99); $in('fb_post', '2026-12-31 23:30', 99, 99, 99); // other months
    mkt_ws_use(0); mcn_as($a);
    $r = mcn_get('/api/mkt/my/report'); // today is 2027-01-05 IST
    assert_true($r['ok'], json_encode($r)); assert_eq('2027-01', $r['month']);
    assert_eq(['posted' => 4, 'likes' => 25, 'comments' => 4, 'views' => 140, 'reach' => 30], $r['totals']);
    assert_eq(['posted' => 2, 'likes' => 15, 'comments' => 2, 'views' => 0, 'reach' => 0], $r['by_platform']['facebook']);
    assert_eq(['posted' => 1, 'likes' => 3, 'comments' => 1, 'views' => 40, 'reach' => 30], $r['by_platform']['instagram']);
    assert_eq(['posted' => 1, 'likes' => 7, 'comments' => 1, 'views' => 100, 'reach' => 0], $r['by_platform']['youtube']);
    mcn_as($a); $_GET = ['month' => '2027-02'];
    $r = mkt_mcall('GET /api/mkt/my/report'); mkt_ws_use(0);
    assert_eq('2027-02', $r['month']); assert_eq(1, $r['totals']['posted']); assert_eq(99, $r['totals']['likes']);
  } finally { mki_done($d); }
}

function test_member_campaign_rows_carry_insights() {
  $d = mki_env();
  try {
    $a = mcn_member('rows@x.in'); mkt_ws_use($a['ws']);
    $db = mkt_db();
    $db->exec("INSERT INTO campaigns (name, status, current_version, media_key, created_at) VALUES ('C', 'draft', 1, 'abcdefgh1234', 1)");
    $cid = (int)$db->lastInsertId();
    $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')");
    $db->exec("INSERT INTO pieces (version_id, format, caption, files_json) VALUES (1, 'fb_post', 'c', '{}')");
    $db->exec("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, likes, comments, views, reach, created_at) VALUES (1, 1, $cid, 'fb_post', 'posted', 5, 2, NULL, 9, 1)");
    $row = pub_rows($cid)[0];
    assert_eq([5, 2, null, 9], [(int)$row['likes'], (int)$row['comments'], $row['views'], (int)$row['reach']]);
  } finally { mki_done($d); }
}

function test_member_campaign_reply_carries_insights() {
  $d = mki_env();
  try {
    $a = mcn_member('reply@x.in'); mkt_ws_use($a['ws']);
    $db = mkt_db();
    $db->exec("INSERT INTO campaigns (name, status, current_version, media_key, created_at) VALUES ('C', 'draft', 1, 'abcdefgh1234', 1)");
    $cid = (int)$db->lastInsertId();
    $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')");
    $db->exec("INSERT INTO pieces (version_id, format, caption, files_json) VALUES (1, 'fb_post', 'c', '{}')");
    $db->exec("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, likes, comments, views, reach, created_at) VALUES (1, 1, $cid, 'fb_post', 'posted', 5, 0, NULL, 9, 1)");
    $db->exec("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, created_at) VALUES (1, 1, $cid, 'ig_post', 'posted', 1)");
    mkt_ws_use(0); mcn_as($a); $_GET = ['id' => (string)$cid];
    $r = mkt_mcall('GET /api/mkt/my/campaign'); mkt_ws_use(0); $_GET = [];
    $rows = $r['versions'][0]['pieces'][0]['pub_rows'];
    assert_eq(2, count($rows));
    assert_eq([5, 0, null, 9], [$rows[0]['likes'], $rows[0]['comments'], $rows[0]['views'], $rows[0]['reach']]);
    assert_eq([null, null, null, null], [$rows[1]['likes'], $rows[1]['comments'], $rows[1]['views'], $rows[1]['reach']]);
  } finally { mki_done($d); }
}

function test_insights_schedule_member_needs_a_live_post() {
  $d = mki_env();
  try {
    $GLOBALS['TS_NOW'] = strtotime('2027-01-05 05:00:00 Asia/Kolkata');
    $a = mcn_member('ins2@x.in'); mkt_ws_use($a['ws']);
    assert_eq(false, mkt_insights_schedule(), 'no posted row');
    mki_pub('fb_post', 'posted', '', 1); mki_pub('fb_post', 'failed', 'r9', 1); mki_pub('fb_post', 'posted', 'r8', 31);
    assert_eq(false, mkt_insights_schedule(), 'no remote id, not posted, or outside 30 days');
    assert_eq(0, mpb_jobs('insights')); assert_eq(null, mkt_setting('insights_date'), 'no day marker: a post later today still gets insights');
    mki_pub('ig_post', 'posted', 'r7', 2);
    assert_eq(true, mkt_insights_schedule()); assert_eq(1, mpb_jobs('insights'));
    mkt_ws_use(0);
    assert_eq(true, mkt_insights_schedule(), 'owner unchanged: no posted rows needed'); assert_eq(1, mpb_jobs('insights'));
  } finally { mkt_ws_use(0); mki_done($d); }
}
