<?php
// Meta publisher (Task 5): every Graph call goes through MKT_HTTP_FAKE, which records [method, url, headers, body].
require_once __DIR__ . '/../worker/lib/render.php';
require_once __DIR__ . '/../worker/lib/media_fit.php';
require_once __DIR__ . '/../worker/lib/pub_meta.php';

const MM_TOKEN = 'PAGETOKEN-SECRET-123';
const MM_G = 'https://graph.facebook.com/v24.0';

function mm_resp($j, int $status = 200): array { return ['status' => $status, 'headers' => [], 'body' => json_encode($j), 'json' => $j]; }
function mm_err(int $code, int $sub = 0, string $msg = 'boom'): array { return mm_resp(['error' => ['message' => $msg, 'code' => $code, 'error_subcode' => $sub]], 400); }

/** Media root with compliant files (ffprobe faked), a connected Meta account, one publication row of $target. Returns the claimed-style row. */
function mm_setup(string $target, array $files, array $o = []): array {
  render_cleanup();
  $media = sys_get_temp_dir() . '/ts-media-' . bin2hex(random_bytes(6));
  mkdir("$media/key1/v1", 0700, true); putenv("TS_MKT_MEDIA=$media"); $GLOBALS['TS_RENDER_MEDIA'] = $media;
  $list = array_merge(array_filter([$files['image'] ?? null, $files['video'] ?? null]), $files['slides'] ?? []);
  foreach ($list as $rel) file_put_contents("$media/key1/$rel", 'DATA');
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) {
    $isVideo = str_ends_with(end($argv), '.mp4');
    return [0, mf_probe_json($isVideo ? 'video' : 'image', $isVideo ? [] : ['w' => 1080, 'h' => str_contains(end($argv), 'story') ? 1920 : 1350]), ''];
  };
  mkt_setting_set('ig_poll_secs', '0');
  mkt_secret_set('meta_page_token', MM_TOKEN);
  mkt_conn_set('meta', ['page_id' => 'PG1', 'ig_id' => 'IG1'] + ($o['ids'] ?? []), 'Page');
  $GLOBALS['TS_NOW'] = 2000000000;
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, media_key, created_at) VALUES ('Camp', 'approved', 1, 'key1', 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'approved')");
  $vid = (int)$db->lastInsertId();
  $st = $db->prepare("INSERT INTO pieces (version_id, format, caption, hashtags, files_json) VALUES (?,?,?,?,?)");
  $st->execute([$vid, 'ig_post', 'Hello world', '#a #b', json_encode($files)]);
  $pid = (int)$db->lastInsertId();
  $t = now();
  $db->prepare("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, container_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([$pid, $vid, $cid, $target, 'queued', $o['container'] ?? null, $t, $t]);
  $id = (int)$db->lastInsertId();
  return pub_claim($id);
}

/** Installs a fake; $routes is a list of [method, url-substring, response|callable]; first match wins. Returns calls by reference. */
function mm_fake(array $routes, ?array &$calls): void {
  $calls = [];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b, $t) use (&$calls, $routes) {
    $calls[] = ['m' => $m, 'u' => $u, 'h' => $h, 'b' => $b];
    foreach ($routes as [$rm, $sub, $res]) if ($rm === $m && str_contains($u, $sub)) return is_callable($res) ? $res() : $res;
    return mm_resp(['error' => ['message' => "unrouted $m $u", 'code' => 1]], 500);
  };
}
function mm_count(array $calls, string $m, string $sub): int { return count(array_filter($calls, fn($c) => $c['m'] === $m && str_contains($c['u'], $sub))); }
function mm_find(array $calls, string $m, string $sub): ?array { foreach ($calls as $c) if ($c['m'] === $m && str_contains($c['u'], $sub)) return $c; return null; }
function mm_quota(int $usage = 0): array { return ['GET', '/content_publishing_limit', mm_resp(['data' => [['quota_usage' => $usage, 'config' => ['quota_total' => 25, 'quota_duration' => 86400]]]])]; }

function test_meta_error_kind_table() {
  assert_eq('auth', meta_error_kind(['code' => 190]));
  assert_eq('auth', meta_error_kind(['code' => 190, 'error_subcode' => 463]));
  foreach ([4, 17, 32, 613] as $c) assert_eq('rate', meta_error_kind(['code' => $c]), "code $c");
  assert_eq('rate', meta_error_kind(['code' => 9, 'error_subcode' => 2207042]));
  assert_eq('runtime', meta_error_kind(['code' => 9, 'error_subcode' => 1]));
  assert_eq('unsupported', meta_error_kind(['code' => 10]));
  assert_eq('unsupported', meta_error_kind(['code' => 200]));
  assert_eq('unsupported', meta_error_kind(['code' => 299, 'error_subcode' => 1]));
  assert_eq('auth', meta_error_kind(['code' => 10, 'error_subcode' => 463]));
  assert_eq('auth', meta_error_kind(['code' => 200, 'error_subcode' => 458]));
  assert_eq('runtime', meta_error_kind(['code' => 1]));
  assert_eq('runtime', meta_error_kind([]));
  assert_eq('runtime', meta_error_kind(['code' => 300]));
}

function test_meta_fb_photo_posts_once_and_returns_permalink() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  mm_fake([['POST', '/PG1/photos', mm_resp(['id' => '111', 'post_id' => 'PG1_999'])],
    ['GET', '/PG1_999', mm_resp(['permalink_url' => 'https://www.facebook.com/PG1/posts/999'])]], $calls);
  $r = meta_publish($row);
  assert_eq(['remote_id' => 'PG1_999', 'permalink' => 'https://www.facebook.com/PG1/posts/999', 'note' => ''], $r);
  assert_eq(1, mm_count($calls, 'POST', '/photos'));
  $p = mm_find($calls, 'POST', '/photos');
  assert_eq(MM_G . '/PG1/photos', $p['u']);
  assert_eq(['url' => 'https://thesunny.in/mkt-media/key1/v1/p1.jpg', 'caption' => "Hello world\n\n#a #b", 'published' => 'true'], $p['b']);
  assert_true(in_array('Authorization: OAuth ' . MM_TOKEN, $p['h'], true), 'token in header');
  foreach ($calls as $c) assert_true(!str_contains($c['u'], MM_TOKEN) && !str_contains(json_encode($c['b']), MM_TOKEN), 'token never in url or body');
  render_cleanup();
}

function test_meta_fb_photo_permalink_failure_does_not_fail_the_post() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  mm_fake([['POST', '/PG1/photos', mm_resp(['id' => '111'])], ['GET', '/111', mm_err(1)]], $calls);
  $r = meta_publish($row);
  assert_eq('111', $r['remote_id']); assert_eq('https://www.facebook.com/111', $r['permalink']);
  render_cleanup();
}

function test_meta_fb_reel_three_phase_upload_uses_file_url_header() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4']);
  mm_fake([['POST', '/PG1/video_reels', function () use (&$calls) {
    $last = end($calls);
    return $last['b']['upload_phase'] === 'start' ? mm_resp(['video_id' => 'V77', 'upload_url' => 'https://rupload.facebook.com/video-upload/v24.0/V77']) : mm_resp(['success' => true]);
  }], ['POST', 'rupload.facebook.com', mm_resp(['success' => true])]], $calls);
  $r = meta_publish($row);
  assert_eq(['remote_id' => 'V77', 'permalink' => 'https://www.facebook.com/reel/V77', 'note' => ''], $r);
  assert_eq(3, count($calls));
  assert_eq('start', $calls[0]['b']['upload_phase']);
  assert_eq('https://rupload.facebook.com/video-upload/v24.0/V77', $calls[1]['u']);
  assert_true(in_array('file_url: https://thesunny.in/mkt-media/key1/v1/p1.mp4', $calls[1]['h'], true), 'file_url header');
  assert_true(in_array('Authorization: OAuth ' . MM_TOKEN, $calls[1]['h'], true), 'auth header on upload');
  assert_eq(['upload_phase' => 'finish', 'video_id' => 'V77', 'video_state' => 'PUBLISHED', 'description' => "Hello world\n\n#a #b"], $calls[2]['b']);
  render_cleanup();
}

function test_meta_fb_story_image_two_steps() {
  $row = mm_setup('fb_story', ['image' => 'v1/story.jpg']);
  mm_fake([['POST', '/PG1/photos', mm_resp(['id' => 'PH1'])], ['POST', '/PG1/photo_stories', mm_resp(['success' => true, 'post_id' => 'ST1'])],
    ['GET', '/ST1', mm_resp(['permalink_url' => 'https://www.facebook.com/stories/1'])]], $calls);
  $r = meta_publish($row);
  assert_eq('ST1', $r['remote_id']);
  assert_eq('false', mm_find($calls, 'POST', '/photos')['b']['published']);
  assert_eq(['photo_id' => 'PH1'], mm_find($calls, 'POST', '/photo_stories')['b']);
  render_cleanup();
}

function test_meta_ig_reel_container_poll_publish() {
  $row = mm_setup('ig_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4']);
  $n = 0;
  mm_fake([mm_quota(), ['POST', '/IG1/media_publish', mm_resp(['id' => 'M9'])], ['POST', '/IG1/media', mm_resp(['id' => 'C1'])],
    ['GET', '/C1', function () use (&$n) { return mm_resp(['status_code' => ++$n < 3 ? 'IN_PROGRESS' : 'FINISHED']); }],
    ['GET', '/M9', mm_resp(['permalink' => 'https://www.instagram.com/reel/abc/'])]], $calls);
  $r = meta_publish($row);
  assert_eq(['remote_id' => 'M9', 'permalink' => 'https://www.instagram.com/reel/abc/', 'note' => ''], $r);
  assert_eq(3, mm_count($calls, 'GET', '/C1'));
  $c = mm_find($calls, 'POST', '/IG1/media');
  assert_eq(['media_type' => 'REELS', 'video_url' => 'https://thesunny.in/mkt-media/key1/v1/p1.mp4', 'caption' => "Hello world\n\n#a #b", 'share_to_feed' => 'true'], $c['b']);
  assert_eq(['creation_id' => 'C1'], mm_find($calls, 'POST', '/media_publish')['b']);
  assert_eq('C1', mkt_db()->query('SELECT container_id FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn(), 'container stored');
  assert_eq('M9', mkt_db()->query('SELECT remote_id FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn());
  render_cleanup();
}

function test_meta_ig_container_stored_before_publish_and_error_status_clears_it() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg']);
  mm_fake([mm_quota(), ['POST', '/IG1/media', mm_resp(['id' => 'C5'])], ['GET', '/C5', mm_resp(['status_code' => 'ERROR'])]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (RuntimeException $e) { assert_true(str_contains($e->getMessage(), 'ERROR')); }
  assert_eq(0, mm_count($calls, 'POST', 'media_publish'));
  assert_eq(null, mkt_db()->query('SELECT container_id FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn(), 'bad container dropped');
  render_cleanup();
}

function test_meta_ig_poll_times_out() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg']);
  mm_fake([mm_quota(), ['POST', '/IG1/media', mm_resp(['id' => 'C5'])], ['GET', '/C5', mm_resp(['status_code' => 'IN_PROGRESS'])]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (RuntimeException $e) { assert_true(str_contains($e->getMessage(), 'still processing')); }
  assert_eq(0, mm_count($calls, 'POST', 'media_publish'));
  assert_eq('C5', mkt_db()->query('SELECT container_id FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn(), 'container kept for the retry');
  render_cleanup();
}

function test_meta_ig_carousel_children_then_parent() {
  $row = mm_setup('ig_carousel', ['image' => 'v1/s1.jpg', 'slides' => ['v1/s1.jpg', 'v1/s2.jpg', 'v1/s3.jpg']]);
  $n = 0;
  mm_fake([mm_quota(), ['POST', '/IG1/media_publish', mm_resp(['id' => 'M1'])],
    ['POST', '/IG1/media', function () use (&$n) { return mm_resp(['id' => ++$n <= 3 ? "K$n" : 'PARENT']); }],
    ['GET', '/PARENT', mm_resp(['status_code' => 'FINISHED'])], ['GET', '/M1', mm_resp(['permalink' => 'https://www.instagram.com/p/x/'])]], $calls);
  $r = meta_publish($row);
  assert_eq('M1', $r['remote_id']);
  $posts = array_values(array_filter($calls, fn($c) => $c['m'] === 'POST' && str_ends_with($c['u'], '/IG1/media')));
  assert_eq(4, count($posts));
  for ($i = 0; $i < 3; $i++) { assert_eq('true', $posts[$i]['b']['is_carousel_item']); assert_true(!isset($posts[$i]['b']['caption']), 'no caption on child'); }
  assert_eq(['media_type' => 'CAROUSEL', 'children' => 'K1,K2,K3', 'caption' => "Hello world\n\n#a #b"], $posts[3]['b']);
  assert_eq(['creation_id' => 'PARENT'], mm_find($calls, 'POST', '/media_publish')['b']);
  render_cleanup();
}

function test_meta_ig_retry_reuses_container() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg'], ['container' => 'C1']);
  mm_fake([mm_quota(), ['GET', '/IG1/media', mm_resp(['data' => []])], ['GET', '/C1', mm_resp(['status_code' => 'FINISHED'])],
    ['POST', '/IG1/media_publish', mm_resp(['id' => 'M2'])], ['GET', '/M2', mm_resp(['permalink' => 'https://www.instagram.com/p/y/'])]], $calls);
  $r = meta_publish($row);
  assert_eq('M2', $r['remote_id']);
  assert_eq(0, count(array_filter($calls, fn($c) => $c['m'] === 'POST' && str_ends_with($c['u'], '/IG1/media'))), 'no new container');
  assert_eq(['creation_id' => 'C1'], mm_find($calls, 'POST', '/media_publish')['b']);
  render_cleanup();
}

function test_meta_ig_retry_detects_already_published() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg'], ['container' => 'C1']);
  $ts = gmdate('Y-m-d\TH:i:sO', now() + 30);
  mm_fake([['GET', '/IG1/media', mm_resp(['data' => [['id' => 'OLD', 'caption' => 'other', 'timestamp' => $ts], ['id' => 'MX', 'caption' => "Hello world\n\n#a #b", 'timestamp' => $ts]]])],
    ['GET', '/MX', mm_resp(['permalink' => 'https://www.instagram.com/p/z/'])]], $calls);
  $r = meta_publish($row);
  assert_eq('MX', $r['remote_id']);
  assert_eq(0, mm_count($calls, 'POST', 'media_publish'));
  assert_eq(0, count(array_filter($calls, fn($c) => $c['m'] === 'POST')), 'nothing posted');
  render_cleanup();
}

function test_meta_ig_retry_ignores_old_media_with_same_caption() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg'], ['container' => 'C1']);
  $old = gmdate('Y-m-d\TH:i:sO', now() - 3600);
  mm_fake([mm_quota(), ['GET', '/IG1/media', mm_resp(['data' => [['id' => 'MX', 'caption' => "Hello world\n\n#a #b", 'timestamp' => $old]]])],
    ['GET', '/C1', mm_resp(['status_code' => 'FINISHED'])], ['POST', '/media_publish', mm_resp(['id' => 'NEW'])], ['GET', '/NEW', mm_resp(['permalink' => 'p'])]], $calls);
  assert_eq('NEW', meta_publish($row)['remote_id']);
  render_cleanup();
}

function test_meta_rate_limit_throws_retry() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg']);
  mm_fake([mm_quota(25)], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); }
  catch (PubRateLimit $e) { assert_eq(3600, $e->retry_in); }
  assert_eq(0, mm_count($calls, 'POST', '/media'));
  render_cleanup();
}

function test_meta_graph_rate_error_throws_rate_limit() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  mm_fake([['POST', '/photos', mm_err(32)]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubRateLimit $e) { assert_eq(3600, $e->retry_in); }
  render_cleanup();
}

function test_meta_auth_error_code_190() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  mm_fake([['POST', '/photos', mm_err(190, 463, 'Error validating access token: Session has expired')]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubAuthError $e) { assert_true(true); }
  render_cleanup();
}

function test_meta_unsupported_endpoint() {
  $row = mm_setup('ig_story', ['image' => 'v1/story.jpg']);
  mm_fake([mm_quota(), ['POST', '/IG1/media', mm_err(200, 0, '(#200) Requires instagram_content_publish permission')]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUnsupported $e) { assert_true(true); }
  render_cleanup();
}

function test_meta_ig_without_linked_account_is_unsupported() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg']);
  mkt_conn_set('meta', ['page_id' => 'PG1'], 'Page');
  mm_fake([], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUnsupported $e) { assert_eq(0, count($calls)); }
  render_cleanup();
}

function test_meta_no_token_in_exceptions() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  foreach ([mm_err(190, 0, 'Invalid OAuth access token ' . MM_TOKEN), mm_err(1, 0, 'bad ' . MM_TOKEN . ' EAAB123xyz'), mm_resp('x', 502)] as $res) {
    mm_fake([['POST', '/photos', $res]], $calls);
    try { meta_publish($row); assert_true(false, 'should throw'); }
    catch (PubAuthError | PubRateLimit | PubUnsupported | RuntimeException $e) { assert_true(!str_contains($e->getMessage(), MM_TOKEN) && !str_contains($e->getMessage(), 'EAAB123'), 'token leaked: ' . $e->getMessage()); }
  }
  $GLOBALS['MKT_HTTP_FAKE'] = fn() => throw new RuntimeException('curl failed with ' . MM_TOKEN);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (RuntimeException $e) { assert_true(!str_contains($e->getMessage(), MM_TOKEN), 'transport leak'); }
  render_cleanup();
}

function test_meta_not_connected_is_auth_error() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  mkt_secret_set('meta_page_token', '');
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubAuthError $e) { assert_true(true); }
  render_cleanup();
}

// ---------- fix round 1: never post twice ----------

function mm_posts(array $calls, string $suffix): int { return count(array_filter($calls, fn($c) => $c['m'] === 'POST' && str_ends_with($c['u'], $suffix))); }

function test_meta_fb_photo_transport_error_is_uncertain() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  $GLOBALS['MKT_HTTP_FAKE'] = fn() => throw new RuntimeException('POST request failed (curl 28): timeout ' . MM_TOKEN);
  try { meta_publish($row); assert_true(false, 'should throw'); }
  catch (PubUncertain $e) { assert_true(!str_contains($e->getMessage(), MM_TOKEN), 'token leaked'); }
  render_cleanup();
}

function test_meta_fb_photo_5xx_or_non_json_is_uncertain() {
  foreach ([['status' => 502, 'headers' => [], 'body' => '<html>', 'json' => null], ['status' => 200, 'headers' => [], 'body' => 'ok', 'json' => null]] as $res) {
    $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
    mm_fake([['POST', '/photos', $res]], $calls);
    try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUncertain $e) { assert_true(true); }
    render_cleanup();
  }
}

function test_meta_fb_definite_graph_error_is_not_uncertain() {
  $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
  mm_fake([['POST', '/photos', mm_err(100)]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUncertain $e) { assert_true(false, 'a Graph error reply is definite'); } catch (RuntimeException $e) { assert_true(true); }
  render_cleanup();
}

function test_meta_fb_reel_finish_failure_is_uncertain_and_video_id_is_stored() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4']);
  mm_fake([['POST', '/PG1/video_reels', function () use (&$calls) {
    return end($calls)['b']['upload_phase'] === 'start' ? mm_resp(['video_id' => 'V77', 'upload_url' => 'https://rupload.facebook.com/x']) : ['status' => 504, 'headers' => [], 'body' => '', 'json' => null];
  }], ['POST', 'rupload.facebook.com', mm_resp(['success' => true])]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUncertain $e) { assert_true(true); }
  assert_eq('V77', mkt_db()->query('SELECT container_id FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn());
  render_cleanup();
}

function test_meta_fb_reel_retry_with_container_does_not_start_again() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4'], ['container' => 'V77']);
  mm_fake([['GET', '/V77', mm_resp(['published' => false, 'status' => ['video_status' => 'upload_complete']])],
    ['POST', '/PG1/video_reels', mm_resp(['success' => true])], ['POST', 'rupload.facebook.com', mm_resp(['success' => true])]], $calls);
  $r = meta_publish($row);
  assert_eq('V77', $r['remote_id']);
  foreach ($calls as $c) assert_true(($c['b']['upload_phase'] ?? '') !== 'start', 'start called again');
  assert_eq('https://rupload.facebook.com/video-upload/v24.0/V77', mm_find($calls, 'POST', 'rupload')['u']);
  assert_eq('finish', mm_find($calls, 'POST', '/PG1/video_reels')['b']['upload_phase']);
  render_cleanup();
}

function test_meta_fb_reel_retry_already_published_calls_no_finish() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4'], ['container' => 'V77']);
  mm_fake([['GET', '/V77', mm_resp(['published' => true])]], $calls);
  $r = meta_publish($row);
  assert_eq(['remote_id' => 'V77', 'permalink' => 'https://www.facebook.com/reel/V77', 'note' => ''], $r);
  assert_eq(1, count($calls), 'only the status check');
  render_cleanup();
}

function test_meta_fb_story_photo_stories_failure_is_uncertain() {
  $row = mm_setup('fb_story', ['image' => 'v1/story.jpg']);
  mm_fake([['POST', '/PG1/photos', mm_resp(['id' => 'PH1'])], ['POST', '/PG1/photo_stories', ['status' => 500, 'headers' => [], 'body' => '', 'json' => null]]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUncertain $e) { assert_true(true); }
  render_cleanup();
}

function test_meta_ig_media_publish_transport_error_is_uncertain() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg']);
  mm_fake([mm_quota(), ['POST', '/media_publish', ['status' => 503, 'headers' => [], 'body' => '', 'json' => null]], ['POST', '/IG1/media', mm_resp(['id' => 'C1'])], ['GET', '/C1', mm_resp(['status_code' => 'FINISHED'])]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUncertain $e) { assert_true(true); }
  assert_eq('C1', mkt_db()->query('SELECT container_id FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn(), 'container kept so the retry can resolve it');
  render_cleanup();
}

function test_meta_ig_retry_container_published_never_publishes_again() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg'], ['container' => 'C1']);
  $row['updated_at'] = now() + 7200; // a late manual Retry: the 600 s window would miss the real post
  $ts = gmdate('Y-m-d\TH:i:sO', now() - 3 * 3600);
  mm_fake([['GET', '/C1', mm_resp(['status_code' => 'PUBLISHED'])],
    ['GET', '/IG1/media', mm_resp(['data' => [['id' => 'MX', 'caption' => "Hello world\n\n#a #b", 'timestamp' => $ts]]])],
    ['GET', '/MX', mm_resp(['permalink' => 'https://www.instagram.com/p/z/'])]], $calls);
  $r = meta_publish($row);
  assert_eq('MX', $r['remote_id']); assert_eq('https://www.instagram.com/p/z/', $r['permalink']);
  assert_eq(0, mm_count($calls, 'POST', 'media_publish'));
  assert_eq(0, count(array_filter($calls, fn($c) => $c['m'] === 'POST')), 'nothing posted');
  render_cleanup();
}

function test_meta_ig_retry_container_published_no_match_reports_posted_without_link() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg'], ['container' => 'C1']);
  mm_fake([['GET', '/C1', mm_resp(['status_code' => 'PUBLISHED'])], ['GET', '/IG1/media', mm_resp(['data' => []])]], $calls);
  $r = meta_publish($row);
  assert_eq('C1', $r['remote_id']); assert_eq('', $r['permalink']);
  assert_eq('Posted (Instagram did not return the post link).', $r['note']);
  assert_eq(0, mm_count($calls, 'POST', 'media_publish'));
  render_cleanup();
}

function test_meta_ig_story_retry_published_container_is_not_republished() {
  $row = mm_setup('ig_story', ['image' => 'v1/story.jpg'], ['container' => 'S1']);
  mm_fake([['GET', '/S1', mm_resp(['status_code' => 'PUBLISHED'])]], $calls);
  $r = meta_publish($row);
  assert_eq('S1', $r['remote_id']); assert_eq('', $r['permalink']);
  assert_eq(0, count(array_filter($calls, fn($c) => $c['m'] === 'POST')), 'nothing posted');
  assert_eq(0, mm_count($calls, 'GET', '/IG1/media'), 'stories are not in /media');
  render_cleanup();
}

function test_meta_ig_dedupe_skips_media_owned_by_another_row() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg'], ['container' => 'C1']);
  $db = mkt_db();
  $db->exec("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, remote_id, created_at, updated_at) VALUES (999, 1, 1, 'ig_image', 'posted', 'MX', 1, 1)");
  $ts = gmdate('Y-m-d\TH:i:sO', now() + 30);
  mm_fake([mm_quota(), ['GET', '/IG1/media', mm_resp(['data' => [['id' => 'MX', 'caption' => "Hello world\n\n#a #b", 'timestamp' => $ts]]])],
    ['GET', '/C1', mm_resp(['status_code' => 'FINISHED'])], ['POST', '/media_publish', mm_resp(['id' => 'NEW'])], ['GET', '/NEW', mm_resp(['permalink' => 'p'])]], $calls);
  assert_eq('NEW', meta_publish($row)['remote_id']);
  render_cleanup();
}

function test_meta_ig_carousel_over_ten_slides_notes_the_cut() {
  $slides = []; for ($i = 1; $i <= 12; $i++) $slides[] = "v1/s$i.jpg";
  $row = mm_setup('ig_carousel', ['image' => $slides[0], 'slides' => $slides]);
  $n = 0;
  mm_fake([mm_quota(), ['POST', '/IG1/media_publish', mm_resp(['id' => 'M1'])],
    ['POST', '/IG1/media', function () use (&$n) { return mm_resp(['id' => ++$n <= 10 ? "K$n" : 'PARENT']); }],
    ['GET', '/PARENT', mm_resp(['status_code' => 'FINISHED'])], ['GET', '/M1', mm_resp(['permalink' => 'x'])]], $calls);
  $r = meta_publish($row);
  assert_eq('Only the first 10 slides were posted', $r['note']);
  assert_eq(11, mm_posts($calls, '/IG1/media'));
  render_cleanup();
}

function test_meta_ig_poll_touches_updated_at() {
  $row = mm_setup('ig_image', ['image' => 'v1/p1.jpg']);
  $GLOBALS['TS_META_TOUCH_SECS'] = 0;
  $n = 0;
  mm_fake([mm_quota(), ['POST', '/IG1/media', mm_resp(['id' => 'C1'])], ['GET', '/C1', function () use (&$n) { $GLOBALS['TS_NOW'] += 100; return mm_resp(['status_code' => ++$n < 3 ? 'IN_PROGRESS' : 'FINISHED']); }],
    ['POST', '/media_publish', mm_resp(['id' => 'M1'])], ['GET', '/M1', mm_resp(['permalink' => 'x'])]], $calls);
  $claim = (int)$row['updated_at'];
  meta_publish($row);
  unset($GLOBALS['TS_META_TOUCH_SECS']);
  assert_true((int)mkt_db()->query('SELECT updated_at FROM publications WHERE id = ' . (int)$row['id'])->fetchColumn() > $claim + 100, 'updated_at touched while polling');
  render_cleanup();
}

function test_meta_final_call_ambiguous_graph_errors_are_uncertain() {
  $cases = [mm_err(1), mm_err(2), mm_resp(['error' => ['message' => 'x', 'code' => 100, 'is_transient' => true]], 400), mm_resp(['error' => ['message' => 'x', 'code' => 100]], 500)];
  foreach ($cases as $i => $res) {
    $row = mm_setup('fb_photo', ['image' => 'v1/p1.jpg']);
    mm_fake([['POST', '/photos', $res]], $calls);
    try { meta_publish($row); assert_true(false, "case $i should throw"); } catch (PubUncertain $e) { assert_true(true); }
    render_cleanup();
  }
  // a non-final call with code 2 stays a plain, retryable error
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4']);
  mm_fake([['POST', '/PG1/video_reels', mm_err(2)]], $calls);
  try { meta_publish($row); assert_true(false, 'should throw'); } catch (PubUncertain $e) { assert_true(false, 'start is safe to retry'); } catch (RuntimeException $e) { assert_true(true); }
  render_cleanup();
}

function test_meta_fb_reel_retry_processing_after_finish_is_posted() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4'], ['container' => 'V77']);
  mm_fake([['GET', '/V77', mm_resp(['published' => false, 'status' => ['video_status' => 'processing', 'uploading_phase' => ['status' => 'complete']]])]], $calls);
  $r = meta_publish($row);
  assert_eq('V77', $r['remote_id']);
  assert_eq(1, count($calls), 'no upload and no finish');
  render_cleanup();
}

function test_meta_fb_reel_retry_publishing_phase_in_progress_is_posted() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4'], ['container' => 'V77']);
  mm_fake([['GET', '/V77', mm_resp(['status' => ['publishing_phase' => ['status' => 'in_progress']]])]], $calls);
  assert_eq('V77', meta_publish($row)['remote_id']);
  assert_eq(1, count($calls));
  render_cleanup();
}

function test_meta_fb_reel_retry_upload_complete_runs_finish_only() {
  $row = mm_setup('fb_reel', ['image' => 'v1/p1.jpg', 'video' => 'v1/p1.mp4'], ['container' => 'V77']);
  mm_fake([['GET', '/V77', mm_resp(['published' => false, 'status' => ['video_status' => 'upload_complete', 'uploading_phase' => ['status' => 'complete']]])],
    ['POST', '/PG1/video_reels', mm_resp(['success' => true])]], $calls);
  assert_eq('V77', meta_publish($row)['remote_id']);
  assert_eq(0, mm_count($calls, 'POST', 'rupload'), 'no re-upload');
  assert_eq(1, mm_posts($calls, '/PG1/video_reels'));
  assert_eq('finish', mm_find($calls, 'POST', '/PG1/video_reels')['b']['upload_phase']);
  render_cleanup();
}
