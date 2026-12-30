<?php
// Old-posts import (Task 9): every API call goes through MKT_HTTP_FAKE.
require_once __DIR__ . '/../worker/lib/render.php';
require_once __DIR__ . '/../worker/lib/media_fit.php';
require_once __DIR__ . '/../worker/lib/pub_meta.php';
require_once __DIR__ . '/../worker/lib/pub_youtube.php';
require_once __DIR__ . '/../worker/lib/social_import.php';

function si_resp($j, int $status = 200): array { return ['status' => $status, 'headers' => [], 'body' => json_encode($j), 'json' => is_array($j) ? $j : null]; }

function si_meta(): void {
  $GLOBALS['MKT_LOG'] = [];
  $GLOBALS['TS_NOW'] = 2000000000;
  mkt_secret_set('meta_page_token', 'PAGETOKEN-SECRET-1');
  mkt_conn_set('meta', ['page_id' => 'PG1', 'ig_id' => 'IG1'], 'Page');
}
function si_google(): void {
  $GLOBALS['MKT_LOG'] = [];
  $GLOBALS['TS_NOW'] = 2000000000;
  unset($GLOBALS['YT_TOKEN_CACHE']);
  mkt_setting_set('google_client_id', 'GCID.apps');
  mkt_secret_set('google_client_secret', 'GSECRET-5');
  mkt_secret_set('google_refresh_token', '1//REFRESH-7');
  mkt_conn_set('google', ['channel_id' => 'UC1'], 'Chan');
}
function si_count(string $pf = ''): int {
  return (int)mkt_db()->query('SELECT COUNT(*) FROM social_posts' . ($pf ? " WHERE platform = '$pf'" : ''))->fetchColumn();
}
function si_meta_fake(?array &$calls): void {
  $calls = [];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b) use (&$calls) {
    $calls[] = ['m' => $m, 'u' => $u, 'h' => $h];
    if (str_contains($u, '/PG1/posts')) return si_resp(['data' => [
      ['id' => 'PG1_1', 'message' => 'Hello #GST world', 'created_time' => '2033-05-18T03:33:20+0000', 'permalink_url' => 'https://fb/1', 'reactions' => ['summary' => ['total_count' => 10]], 'comments' => ['summary' => ['total_count' => 2]]],
      ['id' => 'PG1_2', 'created_time' => '2033-05-17T03:33:20+0000'],
    ]]);
    if (str_contains($u, '/IG1/media')) return si_resp(['data' => [
      ['id' => 'IG_1', 'caption' => 'Reel #tally #erp', 'media_type' => 'VIDEO', 'timestamp' => '2033-05-18T03:33:20+0000', 'permalink' => 'https://ig/1', 'like_count' => 5, 'comments_count' => 1],
    ]]);
    return si_resp([], 404);
  };
}

function test_social_import_meta_upserts_and_scores() {
  si_meta(); si_meta_fake($calls);
  assert_eq(3, social_import('meta'));
  assert_eq(2, si_count('facebook')); assert_eq(1, si_count('instagram'));
  $r = mkt_db()->query("SELECT * FROM social_posts WHERE remote_id = 'PG1_1'")->fetch();
  assert_eq(10, (int)$r['likes']); assert_eq(2, (int)$r['comments']); assert_eq('#GST', $r['hashtags']);
  assert_eq('Hello #GST world', $r['caption'], 'raw caption stored unmasked');
  assert_eq('instagram', mkt_db()->query("SELECT platform FROM social_posts WHERE remote_id = 'IG_1'")->fetchColumn());
  assert_eq('#tally #erp', mkt_db()->query("SELECT hashtags FROM social_posts WHERE remote_id = 'IG_1'")->fetchColumn());
  // FB median of raw (14, 0) = 7: score 2 and 0. Single IG post: median = itself, score 1.
  assert_true(abs((float)$r['score'] - 2.0) < 1e-9, 'fb score ' . $r['score']);
  assert_true(abs((float)mkt_db()->query("SELECT score FROM social_posts WHERE remote_id = 'IG_1'")->fetchColumn() - 1.0) < 1e-9);
  foreach ($calls as $c) {
    assert_true(str_contains(implode('|', $c['h']), 'Authorization: OAuth PAGETOKEN-SECRET-1'), 'page token in header');
    assert_true(!(str_contains($c['u'], 'PAGETOKEN')), 'token not in url');
    assert_true(str_contains($c['u'], 'limit=100'));
  }
  assert_eq(3, social_import('meta')); assert_eq(3, si_count(), 're-import does not duplicate');
}

function test_social_import_youtube_pages_through_uploads() {
  si_google(); $calls = [];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b) use (&$calls) {
    $calls[] = $u;
    if (str_contains($u, 'oauth2.googleapis.com/token')) return si_resp(['access_token' => 'ACC', 'expires_in' => 3600]);
    if (str_contains($u, '/channels')) return si_resp(['items' => [['contentDetails' => ['relatedPlaylists' => ['uploads' => 'UU1']]]]]);
    if (str_contains($u, '/playlistItems')) {
      $second = str_contains($u, 'pageToken=P2');
      return si_resp(['items' => [['contentDetails' => ['videoId' => $second ? 'v3' : 'v1']], ['contentDetails' => ['videoId' => $second ? 'v4' : 'v2']]],
        'nextPageToken' => $second ? 'P3' : 'P2']);
    }
    if (str_contains($u, '/videos')) {
      preg_match('/id=([^&]+)/', $u, $mm); $items = [];
      foreach (explode(',', urldecode($mm[1])) as $id) $items[] = ['id' => $id, 'snippet' => ['title' => "Title $id", 'description' => 'desc #yt', 'publishedAt' => '2033-05-18T03:33:20Z'], 'statistics' => ['viewCount' => '1000', 'likeCount' => '10', 'commentCount' => '1']];
      return si_resp(['items' => $items]);
    }
    return si_resp([], 404);
  };
  assert_eq(4, social_import('google'));
  assert_eq(4, si_count('youtube'));
  assert_eq(2, count(array_filter($calls, fn($u) => str_contains($u, '/playlistItems'))), 'capped at 2 pages');
  assert_eq(4, (int)mkt_db()->query("SELECT COUNT(*) FROM social_posts WHERE hashtags = '#yt' AND views = 1000 AND likes = 10")->fetchColumn());
  assert_eq(4, social_import('google')); assert_eq(4, si_count('youtube'), 'no duplicates');
}

function test_social_import_auth_error_notes_connection_and_returns_zero() {
  si_meta();
  $GLOBALS['MKT_HTTP_FAKE'] = fn($m, $u) => si_resp(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token PAGETOKEN-SECRET-1']], 400);
  assert_eq(0, social_import('meta'));
  $c = mkt_conn('meta');
  assert_true($c['last_error'] !== '', 'error noted');
  assert_true(!(str_contains($c['last_error'], 'PAGETOKEN-SECRET-1')), 'token redacted');
  // google invalid_grant
  si_google();
  $GLOBALS['MKT_HTTP_FAKE'] = fn($m, $u) => si_resp(['error' => 'invalid_grant'], 400);
  assert_eq(0, social_import('google'));
  assert_true(mkt_conn('google')['last_error'] !== '');
}

function test_social_import_other_error_returns_partial_and_job_finishes_done() {
  si_meta();
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u) {
    if (str_contains($u, '/PG1/posts')) return si_resp([], 500);
    return si_resp(['data' => [['id' => 'IG_1', 'caption' => 'x', 'media_type' => 'IMAGE', 'timestamp' => '2033-05-18T03:33:20+0000', 'like_count' => 1, 'comments_count' => 0]]]);
  };
  assert_eq(1, social_import('meta'), 'IG still imported');
  assert_true(count($GLOBALS['MKT_LOG']) >= 1);
  // through the job runner: done, no failure mail
  $sent = [];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $a) use (&$sent) {
    if ($fn === 'send_notice') { $sent[] = $a; return true; }
    return $fn(...$a);
  };
  $id = job_add('social_import', ['platform' => 'meta']);
  $job = job_claim();
  assert_eq(true, mkt_run_job($job));
  assert_eq('done', mkt_db()->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
  assert_eq(0, count($sent), 'no mail');
  unset($GLOBALS['MKT_DISPATCH_FAKE']);
}

function test_social_import_rejects_unknown_platform_payload() {
  $id = job_add('social_import', ['platform' => 'tiktok']);
  assert_eq(false, mkt_run_job(job_claim()));
}

function test_mask_facts_hides_prices_and_offers() {
  $o = mkt_mask_facts('Flat 20% off, ₹999 only till 31 Dec! #GST');
  foreach (['20', '999', '31'] as $d) assert_true(!(str_contains($o, $d)), "$d in $o");
  assert_eq(0, preg_match('/off/i', $o), $o);
  assert_true(str_contains($o, '#GST'));
  assert_true(str_contains($o, '▢'));
  foreach (['केवल ₹५९९ में', 'Rs. 499 only', 'INR 1,999', 'Pay 1,999 now', 'take 50 percent', 'Get FREE demo', 'SALE today', 'Cashback and Deal', 'बड़ी छूट', 'ऑफर', 'मुफ्त', 'फ्री डेमो', 'सेल'] as $in) {
    $m = mkt_mask_facts($in);
    assert_eq(0, preg_match('/[0-9०-९]|rs|inr|percent|free|sale|cashback|deal|छूट|ऑफर|मुफ्त|फ्री|सेल/iu', $m), "$in -> $m");
  }
  assert_true(str_contains(mkt_mask_facts('Plain style words stay'), 'style words'));
  assert_eq('see ▢', mkt_mask_facts('see #50off'), 'digit hashtag masked');
}

function si_post(string $pf, string $id, string $cap, int $age_days, int $likes, int $views = 0): void {
  mkt_db()->prepare('INSERT INTO social_posts (platform, remote_id, kind, caption, hashtags, posted_at, likes, comments, views, fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute([$pf, $id, 'post', $cap, implode(' ', social_hashtags($cap)), now() - $age_days * 86400, $likes, 0, $views, now()]);
}

function test_style_block_ranks_within_platform() {
  $GLOBALS['TS_NOW'] = 2000000000;
  si_post('instagram', 'i1', 'IG best #a', 10, 1000);
  si_post('instagram', 'i2', 'IG mid', 10, 500);
  si_post('instagram', 'i3', 'IG low', 10, 10);
  si_post('facebook', 'f1', "FB low", 10, 1);
  si_post('facebook', 'f2', "FB best ₹999 offer\nline2 \x07 [x]", 10, 4);
  si_post('facebook', 'f3', 'FB old', 400, 9999);
  si_post('facebook', 'f4', str_repeat('long ', 200), 100, 3);
  social_rescore();
  $b = social_style_block(2);
  assert_true(strpos($b, 'IG best') < strpos($b, 'IG mid'));
  assert_true(!str_contains(explode('RECENT TOPICS', $b)[0], 'IG low'), 'n per platform');
  assert_true(str_contains($b, '- [facebook] FB best'), 'low-volume platform is ranked on its own median');
  assert_true(!(str_contains($b, 'FB old')), 'older than 365 days excluded');
  assert_true(!(str_contains($b, '999')));
  assert_true(!(preg_match('/offer/i', $b) === 1));
  assert_eq(0, preg_match('/[\x00-\x08\x0b-\x1f]/', $b));
  assert_true(str_contains($b, "RECENT TOPICS (do not repeat):"), $b);
  foreach (explode("\n", $b) as $l) assert_true(mb_strlen($l) <= 400 || str_starts_with($l, 'RECENT'), 'caption cap');
  // empty table is fine
  mkt_db()->exec('DELETE FROM social_posts');
  assert_eq('', social_style_block());
}

function test_social_score_handles_zero_and_one_post() {
  social_rescore(); // no rows
  si_post('instagram', 'only', 'one', 1, 0);
  social_rescore();
  assert_eq(0.0, (float)mkt_db()->query("SELECT score FROM social_posts")->fetchColumn());
  si_post('instagram', 'b', 'two', 1, 0);
  si_post('instagram', 'c', 'three', 1, 5);
  social_rescore(); // median 0: divides by 1
  assert_eq(5.0, (float)mkt_db()->query("SELECT score FROM social_posts WHERE remote_id = 'c'")->fetchColumn());
}

function test_social_schedule_weekly_once() {
  $n = fn() => (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'social_import'")->fetchColumn();
  mkt_conn_set('meta', ['page_id' => 'P'], 'x'); // google not connected
  $GLOBALS['TS_NOW'] = strtotime('2026-12-28 02:59:00 Asia/Kolkata'); // Monday, too early
  assert_eq(false, mkt_social_schedule()); assert_eq(0, $n());
  $GLOBALS['TS_NOW'] = strtotime('2026-12-28 03:00:00 Asia/Kolkata');
  assert_eq(true, mkt_social_schedule()); assert_eq(1, $n());
  assert_eq('meta', json_decode((string)mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'social_import'")->fetchColumn(), true)['platform']);
  $GLOBALS['TS_NOW'] = strtotime('2026-12-29 05:00:00 Asia/Kolkata'); // Tuesday, week done
  assert_eq(false, mkt_social_schedule()); assert_eq(1, $n());
  assert_eq('2026-53', mkt_setting('social_import_week'));
  $GLOBALS['TS_NOW'] = strtotime('2027-01-04 03:00:00 Asia/Kolkata'); // next Monday
  mkt_conn_set('google', [], 'y');
  assert_eq(true, mkt_social_schedule()); assert_eq(3, $n());
}

function test_social_schedule_catches_up_after_a_down_monday() {
  mkt_conn_set('meta', ['page_id' => 'P'], 'x');
  $GLOBALS['TS_NOW'] = strtotime('2026-12-30 10:00:00 Asia/Kolkata'); // Wednesday, Monday was missed
  assert_eq(true, mkt_social_schedule());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'social_import'")->fetchColumn());
  assert_eq(false, mkt_social_schedule());
}

function test_social_schedule_never_queues_a_platform_twice_when_a_later_add_fails() {
  $GLOBALS['MKT_LOG'] = [];
  mkt_conn_set('meta', ['page_id' => 'P'], 'x'); mkt_conn_set('google', [], 'y');
  mkt_db()->exec("CREATE TRIGGER no_google BEFORE INSERT ON jobs WHEN NEW.payload_json LIKE '%google%' BEGIN SELECT RAISE(ABORT, 'nope'); END");
  $GLOBALS['TS_NOW'] = strtotime('2026-12-28 04:00:00 Asia/Kolkata');
  assert_eq(true, mkt_social_schedule());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'social_import'")->fetchColumn());
  assert_eq(false, mkt_social_schedule(), 'week recorded');
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'social_import'")->fetchColumn(), 'meta not queued twice');
  assert_true(count($GLOBALS['MKT_LOG']) >= 1);
}

function test_mask_facts_unicode_digits_and_hindi_variants() {
  $cases = ['１２３４ only', '①②③ ⑩', 'x² and ½ off', "1\u{FE0F}\u{20E3}2\u{FE0F}\u{20E3} now", '५० प्रतिशत', 'प्रतिशत', 'ऑफ़र', 'मुफ़्त', 'डिस्काउंट', 'कैशबैक', 'निःशुल्क',
    'discounted', 'discounting', 'Rs 5', '500 rupees', 'rupees 500', 'BOGO', 'half price', 'half-price', 'buy one get one', 'freebies', '999/-'];
  foreach ($cases as $in) {
    $m = mkt_mask_facts($in);
    assert_eq(0, preg_match('/[\p{Nd}\p{No}]|discount|rupee|bogo|half|buy|free|प्रतिशत|ऑफ|मुफ|डिस्काउंट|कैशबैक|निःशुल्क|\x{FE0F}|\x{20E3}|\/-/iu', $m), "$in -> $m");
  }
  assert_true(!str_contains(mkt_mask_facts("1\u{FE0F}\u{20E3}"), "\u{20E3}"));
}

function test_mask_facts_hashtags_with_digits_or_offers_are_masked() {
  foreach (['#Flat50Off', '#Sale2027', '#BuyOneGetOne999', '#छूट', '#Discount'] as $t) assert_eq('▢', mkt_mask_facts($t), $t);
  assert_eq('Hi #GST #Prosthetics', mkt_mask_facts('Hi #GST #Prosthetics'));
  si_post('instagram', 'h1', 'Nice post #GST #Sale2027 #Prosthetics', 1, 5);
  $b = social_style_block();
  assert_true(str_contains($b, '#GST') && str_contains($b, '#Prosthetics') && !str_contains($b, '2027') && !str_contains($b, 'Sale'), $b);
}

function test_mask_facts_fails_closed_on_preg_failure() {
  $bt = ini_get('pcre.backtrack_limit'); $jit = ini_get('pcre.jit');
  ini_set('pcre.jit', '0'); ini_set('pcre.backtrack_limit', '1');
  try { $o = mkt_mask_facts(str_repeat('Flat 20% off ₹999 ', 200)); }
  finally { ini_set('pcre.backtrack_limit', (string)$bt); ini_set('pcre.jit', (string)$jit); }
  assert_eq('▢', $o);
}

function test_mask_facts_invalid_utf8_does_not_throw() {
  $o = mkt_mask_facts("Price \xC3\x28 ₹999 off \xFF");
  assert_true(!str_contains($o, '999') && !preg_match('/off/i', $o), $o);
  assert_eq([], social_hashtags("#ok \xFF"));
}

function test_mask_facts_nukta_and_fullwidth_without_intl_help() {
  foreach (["ऑ\u{095E}र", "मुफ़्त", "\u{095E}्री", "ＦＲＥＥ demo", '５０％ ｏｆｆ', 'Ｒｓ ９９'] as $in) {
    $m = mkt_mask_facts($in);
    assert_eq(0, preg_match('/[\p{Nd}\p{No}]|free|off|rs|ऑ|मुफ|फ़्री|[ａ-ｚＡ-Ｚ％]/iu', $m), "$in -> $m");
  }
  assert_true(str_contains(mkt_mask_facts('plain Hello'), 'Hello'));
}
