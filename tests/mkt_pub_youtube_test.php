<?php
// YouTube publisher (Task 6): every call goes through MKT_HTTP_FAKE, which records [method, url, headers, body].
require_once __DIR__ . '/../worker/lib/render.php';
require_once __DIR__ . '/../worker/lib/media_fit.php';
require_once __DIR__ . '/../worker/lib/pub_youtube.php';

const YM_ACCESS = 'ACCESSTOKEN-SECRET-9';
const YM_REFRESH = '1//REFRESH-SECRET-7';
const YM_LOC = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&upload_id=SESSION-SECRET-1';

function ym_resp($j, int $status = 200, array $headers = []): array { return ['status' => $status, 'headers' => $headers, 'body' => json_encode($j), 'json' => is_array($j) ? $j : null]; }
function ym_err(int $status, string $reason, string $msg = 'boom'): array { return ym_resp(['error' => ['code' => $status, 'message' => $msg, 'errors' => [['reason' => $reason]]]], $status); }

/** Media root with a compliant video, a connected Google account, one publication row. Returns the claimed row. */
function ym_setup(string $format = 'yt_short', array $o = []): array {
  render_cleanup();
  unset($GLOBALS['YT_TOKEN_CACHE']);
  $media = sys_get_temp_dir() . '/ts-media-' . bin2hex(random_bytes(6));
  mkdir("$media/key1/v1", 0700, true); putenv("TS_MKT_MEDIA=$media"); $GLOBALS['TS_RENDER_MEDIA'] = $media;
  $files = ['video' => 'v1/p1.mp4'] + ($o['files'] ?? []);
  file_put_contents("$media/key1/v1/p1.mp4", 'VIDEOBYTES!'); // 11 bytes
  if (isset($files['yt_thumb'])) file_put_contents("$media/key1/" . $files['yt_thumb'], 'THUMB');
  $GLOBALS['MKT_RUN_FAKE'] = fn(array $argv) => [0, mf_probe_json('video', []), ''];
  mkt_setting_set('google_client_id', 'GCID.apps');
  mkt_secret_set('google_client_secret', 'GSECRET-SECRET-5');
  mkt_secret_set('google_refresh_token', YM_REFRESH);
  mkt_conn_set('google', ['channel_id' => 'UC1', 'channel_title' => 'Chan'], 'Chan');
  $GLOBALS['TS_NOW'] = 2000000000;
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, media_key, created_at) VALUES ('Camp', 'approved', 1, 'key1', 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'approved')");
  $vid = (int)$db->lastInsertId();
  $db->prepare('INSERT INTO pieces (version_id, format, caption, hashtags, cta, files_json) VALUES (?,?,?,?,?,?)')
    ->execute([$vid, $format, $o['caption'] ?? "Namaste friends\nsecond line", '#alpha #beta', 'Visit thesunny.in', json_encode($files)]);
  $pid = (int)$db->lastInsertId();
  $t = now();
  $db->prepare('INSERT INTO publications (piece_id, version_id, campaign_id, target, status, container_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
    ->execute([$pid, $vid, $cid, 'yt_upload', 'queued', $o['container'] ?? null, $t, $t]);
  return pub_claim((int)$db->lastInsertId());
}

/** $handler($m, $u, $h, $b) returns a response; null means "token call" (answered with a normal token). */
function ym_fake(callable $handler, ?array &$calls): void {
  $calls = [];
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b, $t) use (&$calls, $handler) {
    $calls[] = ['m' => $m, 'u' => $u, 'h' => $h, 'b' => $b, 't' => $t];
    if (str_contains($u, 'oauth2.googleapis.com/token')) return ym_resp(['access_token' => YM_ACCESS, 'expires_in' => 3600]);
    return $handler($m, $u, $h, $b);
  };
}
function ym_count(array $calls, string $m, string $sub): int { return count(array_filter($calls, fn($c) => $c['m'] === $m && str_contains($c['u'], $sub))); }
function ym_find(array $calls, string $m, string $sub): ?array { foreach ($calls as $c) if ($c['m'] === $m && str_contains($c['u'], $sub)) return $c; return null; }
function ym_container(int $id): ?string { return mkt_db()->query("SELECT container_id FROM publications WHERE id = $id")->fetchColumn() ?: null; }

/** Happy-path handler: session start, PUT ok. */
function ym_ok(string $privacy = 'public', string $vid = 'VID1'): callable {
  return function ($m, $u, $h, $b) use ($privacy, $vid) {
    if ($m === 'POST' && str_contains($u, 'uploadType=resumable')) return ym_resp([], 200, ['location' => YM_LOC]);
    if ($m === 'PUT') return ym_resp(['id' => $vid, 'status' => ['privacyStatus' => $privacy]]);
    if (str_contains($u, 'thumbnails/set')) return ym_resp(['items' => []]);
    return ym_err(500, 'unrouted', "unrouted $m $u");
  };
}

function test_yt_refresh_token_flow_and_cache() {
  $row = ym_setup();
  ym_fake(ym_ok(), $calls);
  yt_publish($row);
  $tok = ym_find($calls, 'POST', 'oauth2.googleapis.com/token');
  assert_eq(['grant_type' => 'refresh_token', 'refresh_token' => YM_REFRESH, 'client_id' => 'GCID.apps', 'client_secret' => 'GSECRET-SECRET-5'], $tok['b']);
  assert_true(in_array('Authorization: Bearer ' . YM_ACCESS, ym_find($calls, 'POST', 'uploadType=resumable')['h'], true), 'bearer header');
  assert_eq(1, ym_count($calls, 'POST', 'oauth2.googleapis.com/token'));
  // second publish: the token is cached
  $row2 = ym_setup('yt_short'); unset($GLOBALS['YT_TOKEN_CACHE']);
  $a = yt_access_token(); $b = yt_access_token();
  assert_eq($a, $b);
  assert_eq(2, ym_count($calls, 'POST', 'oauth2.googleapis.com/token'));
  $GLOBALS['TS_NOW'] += 3600; // past expiry - 60
  yt_access_token();
  assert_eq(3, ym_count($calls, 'POST', 'oauth2.googleapis.com/token'));
  foreach ($calls as $c) assert_true(!str_contains($c['u'], YM_ACCESS) && !str_contains($c['u'], YM_REFRESH), 'no token in a URL');
  render_cleanup();
}

function test_yt_two_publishes_one_token_call() {
  $row = ym_setup();
  ym_fake(ym_ok(), $calls);
  yt_publish($row);
  mkt_db()->exec('UPDATE publications SET container_id = NULL, remote_id = NULL');
  yt_publish($row);
  assert_eq(1, ym_count($calls, 'POST', 'oauth2.googleapis.com/token'));
  render_cleanup();
}

function test_yt_short_title_gets_shorts_tag() {
  $row = ym_setup('yt_short', ['caption' => str_repeat('x', 150) . "\nsecond"]);
  ym_fake(ym_ok(), $calls);
  $r = yt_publish($row);
  $meta = ym_find($calls, 'POST', 'uploadType=resumable');
  $title = $meta['b']['snippet']['title'];
  assert_true(mb_strlen($title) <= 100 && str_ends_with($title, ' #Shorts'), "title: $title");
  assert_eq('https://youtube.com/shorts/VID1', $r['permalink']);
  assert_eq('28', $meta['b']['snippet']['categoryId']);
  assert_eq('public', $meta['b']['status']['privacyStatus']);
  assert_true($meta['b']['status']['selfDeclaredMadeForKids'] === false, 'not for kids');
  assert_eq(['alpha', 'beta'], $meta['b']['snippet']['tags']);
  assert_true(str_contains($meta['b']['snippet']['description'], "#alpha #beta\n\nVisit thesunny.in"), 'description');
  assert_true(in_array('X-Upload-Content-Type: video/mp4', $meta['h'], true) && in_array('X-Upload-Content-Length: 11', $meta['h'], true), 'upload headers');
  // already tagged: not added twice; a plain video gets no tag and a youtu.be link
  assert_eq('Hi #shorts', yt_title(['caption' => 'Hi #shorts', 'format' => 'yt_short']));
  assert_eq('Hi', yt_title(['caption' => 'Hi', 'format' => 'yt_video']));
  render_cleanup();
  $row = ym_setup('yt_video');
  ym_fake(ym_ok(), $calls);
  $r = yt_publish($row);
  assert_eq('https://youtu.be/VID1', $r['permalink']);
  assert_eq('Namaste friends', ym_find($calls, 'POST', 'uploadType=resumable')['b']['snippet']['title']);
  render_cleanup();
}

function test_yt_resumable_upload_stores_location_and_resumes() {
  $row = ym_setup();
  $id = (int)$row['id'];
  $seen = null;
  ym_fake(function ($m, $u, $h, $b) use ($id, &$seen) {
    if ($m === 'POST') return ym_resp([], 200, ['location' => YM_LOC]);
    $seen = ym_container($id); // what is stored at the moment of the PUT
    return ym_resp(['id' => 'VID1', 'status' => ['privacyStatus' => 'public']]);
  }, $calls);
  $before = (int)mkt_db()->query("SELECT updated_at FROM publications WHERE id = $id")->fetchColumn();
  $GLOBALS['TS_NOW'] += 5;
  yt_publish($row);
  assert_eq(YM_LOC, json_decode((string)$seen, true)['loc'], 'Location stored before the PUT');
  $put = ym_find($calls, 'PUT', 'upload_id=SESSION');
  assert_eq('VIDEOBYTES!', $put['b']);
  assert_eq(900, $put['t']);
  assert_true((int)mkt_db()->query("SELECT updated_at FROM publications WHERE id = $id")->fetchColumn() > $before, 'updated_at touched');
  render_cleanup();

  // 308 with a Range header: resumes from the next byte with a Content-Range
  $row = ym_setup('yt_short', ['container' => ym_session()]);
  ym_fake(function ($m, $u, $h, $b) {
    if (in_array('Content-Range: bytes */11', $h, true)) return ym_resp([], 308, ['range' => 'bytes=0-3']);
    return ym_resp(['id' => 'VID1', 'status' => ['privacyStatus' => 'public']]);
  }, $calls);
  yt_publish($row);
  assert_eq(0, ym_count($calls, 'POST', 'uploadType=resumable'));
  $puts = array_values(array_filter($calls, fn($c) => $c['m'] === 'PUT'));
  assert_eq(2, count($puts));
  assert_true(in_array('Content-Range: bytes 4-10/11', $puts[1]['h'], true), 'content-range');
  assert_eq(substr('VIDEOBYTES!', 4), $puts[1]['b'], 'resumed body');
  render_cleanup();

  // 308 without Range: the whole body again, still on the same session
  $row = ym_setup('yt_short', ['container' => ym_session()]);
  ym_fake(function ($m, $u, $h, $b) {
    if (in_array('Content-Range: bytes */11', $h, true)) return ym_resp([], 308);
    return ym_resp(['id' => 'VID1']);
  }, $calls);
  yt_publish($row);
  $puts = array_values(array_filter($calls, fn($c) => $c['m'] === 'PUT'));
  assert_eq('VIDEOBYTES!', $puts[1]['b']);
  assert_eq(0, ym_count($calls, 'POST', 'uploadType=resumable'));
  render_cleanup();
}

function test_yt_status_200_means_no_new_upload() {
  foreach ([200, 201] as $code) {
    $row = ym_setup('yt_video', ['container' => ym_session(), 'files' => ['yt_thumb' => 'v1/t.jpg']]);
    ym_fake(function ($m, $u, $h, $b) use ($code) {
      if ($m === 'PUT') return ym_resp(['id' => 'DONE1', 'status' => ['privacyStatus' => 'public']], $code);
      return ym_resp(['items' => []]);
    }, $calls);
    $r = yt_publish($row);
    assert_eq('DONE1', $r['remote_id']);
    assert_eq('https://youtu.be/DONE1', $r['permalink']);
    assert_eq(0, ym_count($calls, 'POST', 'uploadType=resumable'), 'no new upload session');
    assert_eq(1, ym_count($calls, 'PUT', 'upload_id=SESSION'), 'only the status query');
    assert_eq('', ym_find($calls, 'PUT', 'upload_id=SESSION')['b'], 'status query sends no bytes');
    assert_eq(1, ym_count($calls, 'POST', 'thumbnails/set'), 'thumbnail set once');
    render_cleanup();
  }
}

function test_yt_status_404_is_uncertain_and_clears_session() {
  foreach ([404, 410] as $code) {
    $row = ym_setup('yt_short', ['container' => ym_session()]);
    ym_fake(fn($m, $u, $h, $b) => ym_resp(['error' => ['message' => 'gone']], $code), $calls);
    try { yt_publish($row); throw new Exception('no throw'); }
    catch (PubUncertain $e) {
      assert_true(str_contains($e->getMessage(), 'check YouTube Studio'), $e->getMessage());
      assert_true(!str_contains($e->getMessage(), 'SESSION-SECRET') && !str_contains($e->getMessage(), 'googleapis'), 'no session URL in message');
    }
    assert_eq(null, ym_container((int)$row['id']), 'container cleared');
    assert_eq(0, ym_count($calls, 'POST', 'uploadType=resumable'), 'never silently restarts');
    render_cleanup();
  }
}

function test_yt_put_transport_error_is_uncertain_and_keeps_session() {
  $row = ym_setup();
  ym_fake(function ($m, $u, $h, $b) {
    if ($m === 'POST') return ym_resp([], 200, ['location' => YM_LOC]);
    throw new RuntimeException('PUT request failed (curl 28): timeout talking to ' . YM_LOC . ' with ' . YM_ACCESS);
  }, $calls);
  try { yt_publish($row); throw new Exception('no throw'); }
  catch (PubUncertain $e) {
    assert_true(!str_contains($e->getMessage(), 'SESSION-SECRET') && !str_contains($e->getMessage(), YM_ACCESS), 'scrubbed: ' . $e->getMessage());
  }
  assert_eq(YM_LOC, json_decode((string)ym_container((int)$row['id']), true)['loc'], 'session kept for the status query on Retry');
  render_cleanup();

  foreach ([[503, ym_resp(['error' => ['message' => 'x']], 503)], [200, ['status' => 200, 'headers' => [], 'body' => 'oops', 'json' => null]]] as [$code, $resp]) {
    $row = ym_setup();
    ym_fake(fn($m, $u, $h, $b) => $m === 'POST' ? ym_resp([], 200, ['location' => YM_LOC]) : $resp, $calls);
    try { yt_publish($row); throw new Exception('no throw'); } catch (PubUncertain $e) {}
    assert_eq(YM_LOC, json_decode(ym_container((int)$row['id']), true)['loc'], "session kept after $code");
    render_cleanup();
  }
}

function test_yt_private_forced_note() {
  $row = ym_setup('yt_short');
  ym_fake(ym_ok('private'), $calls);
  $r = yt_publish($row);
  assert_true(str_contains($r['note'], "YouTube kept this private until Google's audit; publish it in YouTube Studio"), $r['note']);
  render_cleanup();
  $row = ym_setup('yt_short');
  mkt_setting_set('yt_privacy', 'private');
  ym_fake(ym_ok('private'), $calls);
  assert_eq('', yt_publish($row)['note'], 'asked private: no note');
  render_cleanup();
}

function test_yt_thumbnail_403_tolerated() {
  $row = ym_setup('yt_video', ['files' => ['yt_thumb' => 'v1/t.jpg']]);
  ym_fake(function ($m, $u, $h, $b) {
    if (str_contains($u, 'thumbnails/set')) return ym_err(403, 'forbidden', 'The authenticated user cannot upload thumbnails');
    return ym_ok()($m, $u, $h, $b);
  }, $calls);
  $r = yt_publish($row);
  assert_eq('VID1', $r['remote_id']);
  assert_true(str_contains($r['note'], 'Thumbnail not set'), $r['note']);
  $t = ym_find($calls, 'POST', 'thumbnails/set');
  assert_eq('https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId=VID1&uploadType=media', $t['u']);
  assert_eq('THUMB', $t['b']);
  assert_eq(1, ym_count($calls, 'POST', 'thumbnails/set'));
  render_cleanup();

  // a thrown error is tolerated too
  $row = ym_setup('yt_video', ['files' => ['yt_thumb' => 'v1/t.jpg']]);
  ym_fake(function ($m, $u, $h, $b) {
    if (str_contains($u, 'thumbnails/set')) throw new RuntimeException('network down');
    return ym_ok()($m, $u, $h, $b);
  }, $calls);
  assert_eq('VID1', yt_publish($row)['remote_id']);
  render_cleanup();
}

function test_yt_invalid_grant_is_auth_error() {
  $row = ym_setup();
  $GLOBALS['MKT_HTTP_FAKE'] = fn($m, $u, $h, $b, $t) => ym_resp(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400);
  try { yt_publish($row); throw new Exception('no throw'); }
  catch (PubAuthError $e) { assert_true(!str_contains($e->getMessage(), YM_REFRESH), 'no refresh token in message'); }
  render_cleanup();
  // not connected at all
  $row = ym_setup(); mkt_secret_set('google_refresh_token', '');
  try { yt_publish($row); throw new Exception('no throw'); } catch (PubAuthError $e) {}
  render_cleanup();
}

function test_yt_quota_exceeded_is_rate_limit() {
  $row = ym_setup();
  ym_fake(fn($m, $u, $h, $b) => ym_err(403, 'quotaExceeded', 'The request cannot be completed because you have exceeded your quota.'), $calls);
  try { yt_publish($row); throw new Exception('no throw'); }
  catch (PubRateLimit $e) { assert_eq(21600, $e->retry_in); }
  render_cleanup();
}

function test_yt_no_token_in_exceptions() {
  $secrets = [YM_ACCESS, YM_REFRESH, 'GSECRET-SECRET-5', 'SESSION-SECRET-1'];
  $cases = [
    fn($m, $u, $h, $b) => throw new RuntimeException("failed $u with " . YM_ACCESS),
    fn($m, $u, $h, $b) => ym_err(400, 'badRequest', 'bad ' . implode(' ', array_slice($secrets, 0, 3))),
    fn($m, $u, $h, $b) => ym_err(401, 'authError', 'denied ' . implode(' ', array_slice($secrets, 0, 3))),
    fn($m, $u, $h, $b) => $m === 'POST' ? ym_resp([], 200, ['location' => YM_LOC]) : ym_err(400, 'invalidVideo', 'bad ' . implode(' ', array_slice($secrets, 0, 3)) . ' ' . YM_LOC),
  ];
  foreach ($cases as $i => $h) {
    $row = ym_setup();
    ym_fake($h, $calls);
    $thrown = null;
    try { yt_publish($row); } catch (Throwable $e) { $thrown = $e; }
    assert_true($thrown !== null, "case $i: no throw");
    $e = $thrown;
    foreach ($secrets as $s) assert_true(!str_contains($e->getMessage(), $s), "case $i leaked $s: " . $e->getMessage());
    assert_true(!str_contains($e->getMessage(), 'googleapis'), "case $i leaked a URL");
    render_cleanup();
  }
}

/** container_id JSON as yt_publish stores it, for the file ym_setup wrote. */
function ym_session(?string $data = 'VIDEOBYTES!'): string {
  return json_encode(['loc' => YM_LOC, 'path' => 'key1/v1/p1.mp4', 'size' => strlen((string)$data), 'sha1' => sha1((string)$data)]);
}

function test_yt_new_upload_stores_session_json() {
  $row = ym_setup();
  ym_fake(ym_ok(), $calls);
  $seen = null; $id = (int)$row['id'];
  ym_fake(function ($m, $u, $h, $b) use ($id, &$seen) {
    if ($m === 'POST') return ym_resp([], 200, ['location' => YM_LOC]);
    $seen = ym_container($id);
    return ym_resp(['id' => 'VID1']);
  }, $calls);
  yt_publish($row);
  assert_eq(json_decode(ym_session(), true), json_decode($seen, true), 'loc/path/size/sha1 stored before the PUT');
  render_cleanup();
}

function test_yt_retry_does_not_call_ffmpeg_or_fit() {
  $row = ym_setup('yt_short', ['container' => ym_session()]);
  $runs = 0;
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) use (&$runs) { $runs++; return [1, '', 'must not run']; };
  ym_fake(fn($m, $u, $h, $b) => ym_resp(['id' => 'DONE1', 'status' => ['privacyStatus' => 'public']]), $calls);
  $r = yt_publish($row);
  assert_eq('DONE1', $r['remote_id']);
  assert_eq(0, $runs, 'no ffprobe/ffmpeg on retry');
  assert_true(in_array('Content-Range: bytes */11', ym_find($calls, 'PUT', 'upload_id=SESSION')['h'], true), 'status query uses the stored size');
  render_cleanup();
}

function test_yt_resume_refuses_a_changed_file() {
  foreach (['content' => 'VIDEOBYTEX!', 'size' => 'VIDEOBYTES!!', 'missing' => null] as $what => $new) {
    $row = ym_setup('yt_short', ['container' => ym_session()]);
    $abs = getenv('TS_MKT_MEDIA') . '/key1/v1/p1.mp4';
    if ($new === null) unlink($abs); else file_put_contents($abs, $new);
    ym_fake(fn($m, $u, $h, $b) => ym_resp([], 308, ['range' => 'bytes=0-3']), $calls);
    try { yt_publish($row); throw new Exception('no throw'); }
    catch (PubUncertain $e) { assert_true(str_contains($e->getMessage(), 'Upload file changed; check YouTube Studio'), $e->getMessage()); }
    assert_eq(null, ym_container((int)$row['id']), "container cleared ($what)");
    assert_eq(1, count($calls) - ym_count($calls, 'POST', 'oauth2'), 'only the status query was sent');
    render_cleanup();
  }
}

function test_yt_resume_sends_only_the_remaining_bytes_from_disk() {
  $row = ym_setup('yt_short', ['container' => ym_session()]);
  ym_fake(function ($m, $u, $h, $b) {
    if (in_array('Content-Range: bytes */11', $h, true)) return ym_resp([], 308, ['Range' => 'bytes=0-6']);
    return ym_resp(['id' => 'VID1']);
  }, $calls);
  yt_publish($row);
  $puts = array_values(array_filter($calls, fn($c) => $c['m'] === 'PUT'));
  assert_true(in_array('Content-Range: bytes 7-10/11', $puts[1]['h'], true));
  assert_eq('TES!', $puts[1]['b']);
  render_cleanup();
}

function test_yt_video_over_cap_is_media_exception() {
  $row = ym_setup();
  $GLOBALS['YT_MAX_BYTES'] = 5;
  ym_fake(ym_ok(), $calls);
  try { yt_publish($row); throw new Exception('no throw'); }
  catch (MediaException $e) { assert_true(str_contains($e->getMessage(), 'too big to upload automatically; post it by hand'), $e->getMessage()); }
  finally { unset($GLOBALS['YT_MAX_BYTES']); }
  assert_eq(0, ym_count($calls, 'POST', 'uploadType=resumable'), 'nothing sent');
  render_cleanup();
}

function test_yt_description_limit_is_5000_bytes() {
  $d = yt_description(['caption' => str_repeat('नमस्ते ', 1000), 'hashtags' => '', 'cta' => '']);
  assert_true(strlen($d) <= 5000, 'bytes: ' . strlen($d));
  assert_true(mb_check_encoding($d, 'UTF-8'), 'no split character');
}

function test_yt_put_308_is_plain_runtime_error_and_keeps_session() {
  $row = ym_setup();
  ym_fake(fn($m, $u, $h, $b) => $m === 'POST' ? ym_resp([], 200, ['location' => YM_LOC]) : ym_resp([], 308), $calls);
  try { yt_publish($row); throw new Exception('no throw'); }
  catch (RuntimeException $e) { assert_eq('RuntimeException', get_class($e)); }
  assert_eq(YM_LOC, json_decode(ym_container((int)$row['id']), true)['loc']);
  render_cleanup();
}

function test_yt_rate_and_quota_retry_windows() {
  foreach ([['rateLimitExceeded', 300], ['userRateLimitExceeded', 300], ['quotaExceeded', 21600], ['dailyLimitExceeded', 21600]] as [$reason, $secs]) {
    $row = ym_setup();
    ym_fake(fn($m, $u, $h, $b) => ym_err(403, $reason), $calls);
    try { yt_publish($row); throw new Exception('no throw'); } catch (PubRateLimit $e) { assert_eq($secs, $e->retry_in, $reason); }
    render_cleanup();
  }
  $row = ym_setup();
  ym_fake(fn($m, $u, $h, $b) => ym_resp(['error' => ['code' => 429, 'message' => 'x', 'status' => 'RESOURCE_EXHAUSTED']], 429), $calls);
  try { yt_publish($row); throw new Exception('no throw'); } catch (PubRateLimit $e) { assert_eq(21600, $e->retry_in); }
  render_cleanup();
}

function test_yt_forbidden_on_final_put_says_check_studio() {
  $row = ym_setup();
  ym_fake(fn($m, $u, $h, $b) => $m === 'POST' ? ym_resp([], 200, ['location' => YM_LOC]) : ym_err(403, 'forbidden'), $calls);
  try { yt_publish($row); throw new Exception('no throw'); }
  catch (PubUnsupported $e) { assert_true(str_contains($e->getMessage(), 'check YouTube Studio'), $e->getMessage()); }
  render_cleanup();
}

// Access-token cache: keyed by the refresh token, dropped on a 401. The global is deliberately NOT unset between the steps.
function test_yt_token_cache_survives_neither_a_401_nor_a_reconnect() {
  $row = ym_setup('yt_short');
  $id = (int)$row['id'];
  mkt_db()->exec("UPDATE publications SET status = 'queued' WHERE id = $id");
  $GLOBALS['TS_MAIL_FAKE'] = []; mkt_setting_set('owner_emails', 'owner@example.com');
  $calls = []; $minted = 0;
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b, $t) use (&$calls, &$minted) {
    $calls[] = ['m' => $m, 'u' => $u, 'h' => $h, 'b' => $b];
    if (str_contains($u, 'oauth2.googleapis.com/token')) { $minted++; return ym_resp(['access_token' => 'TOK-' . $b['refresh_token'] . '-' . $minted, 'expires_in' => 3600]); }
    $auth = ''; foreach ($h as $x) if (str_starts_with($x, 'Authorization: Bearer ')) $auth = substr($x, 22);
    if ($auth !== 'TOK-R2-2') return ym_err(401, 'authError', 'Invalid Credentials'); // the old channel's token is refused
    if ($m === 'POST' && str_contains($u, 'uploadType=resumable')) return ym_resp([], 200, ['location' => YM_LOC]);
    if ($m === 'PUT') return ym_resp(['id' => 'VIDNEW', 'status' => ['privacyStatus' => 'public']]);
    return ym_err(500, 'unrouted');
  };
  mkt_secret_set('google_refresh_token', 'R1');
  pub_run($id); // 401: a stale token is refused
  assert_eq('failed', mkt_db()->query("SELECT status FROM publications WHERE id = $id")->fetchColumn());
  assert_true(!isset($GLOBALS['YT_TOKEN_CACHE']), 'cache dropped on 401');
  mkt_secret_set('google_refresh_token', 'R2'); // reconnect with a new refresh token
  mkt_conn_set('google', ['channel_id' => 'UC2', 'channel_title' => 'Chan2'], 'Chan2');
  assert_eq(true, pub_retry($id)['ok']);
  pub_run($id);
  $r = mkt_db()->query("SELECT status, remote_id FROM publications WHERE id = $id")->fetch();
  assert_eq(['posted', 'VIDNEW'], [$r['status'], $r['remote_id']]);
  assert_eq(2, $minted, 'one fresh token per refresh token');
  unset($GLOBALS['MKT_HTTP_FAKE']); render_cleanup();
}
function test_yt_token_cache_is_keyed_by_the_refresh_token() {
  ym_setup();
  $n = 0;
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b, $t) use (&$n) { $n++; return ym_resp(['access_token' => 'T' . $b['refresh_token'], 'expires_in' => 3600]); };
  mkt_secret_set('google_refresh_token', 'A');
  assert_eq('TA', yt_access_token()); assert_eq('TA', yt_access_token()); assert_eq(1, $n);
  mkt_secret_set('google_refresh_token', 'B'); // no 401, no unset: a reconnect alone must not reuse the old token
  assert_eq('TB', yt_access_token()); assert_eq(2, $n);
  mkt_secret_set('google_refresh_token', ''); // disconnected
  $threw = false; try { yt_access_token(); } catch (PubAuthError $e) { $threw = true; }
  assert_true($threw, 'disconnected: no cached token is handed out');
  unset($GLOBALS['MKT_HTTP_FAKE']); render_cleanup();
}

function test_yt_corrupt_container_is_uncertain_and_cleared() {
  foreach (['https://www.googleapis.com/upload/youtube/v3/videos?upload_id=BARE', '{not json', '{"loc":"","path":""}'] as $bad) {
    $row = ym_setup('yt_short', ['container' => $bad]);
    ym_fake(ym_ok(), $calls);
    try { yt_publish($row); throw new Exception('no throw'); }
    catch (PubUncertain $e) { assert_eq('upload session unreadable; check YouTube Studio, then Retry', $e->getMessage()); }
    assert_eq(null, ym_container((int)$row['id']), 'container cleared');
    assert_eq(0, count($calls), 'no call, never a silent fresh upload');
    render_cleanup();
  }
}

function test_yt_thumbnail_png_is_converted_to_jpeg_under_2mb() {
  $row = ym_setup('yt_video', ['files' => ['yt_thumb' => 'v1/t.png']]);
  file_put_contents(mkt_media_root() . '/key1/v1/t.png', str_repeat('P', 3000000)); // a 3 MB PNG poster
  $runs = [];
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) use (&$runs) {
    if (in_array('-show_entries', $argv, true)) return [0, mf_probe_json('video', []), ''];
    $runs[] = $argv; $out = end($argv);
    file_put_contents($out, str_repeat('J', count($runs) === 1 ? 2500000 : 1000000)); // the first quality is still too big
    return [0, '', ''];
  };
  ym_fake(ym_ok(), $calls);
  $r = yt_publish($row);
  assert_eq('', $r['note']);
  assert_eq(2, count($runs), 'quality ladder');
  assert_true(in_array('-q:v', $runs[1], true) && $runs[1][array_search('-q:v', $runs[1], true) + 1] === '6', 'second rung');
  assert_true(str_ends_with(end($runs[0]), '.yt.jpg'), 'writes a jpeg copy');
  $t = ym_find($calls, 'POST', 'thumbnails/set');
  assert_eq(1000000, strlen($t['b']));
  assert_true(in_array('Content-Type: image/jpeg', $t['h'], true), 'sent as jpeg');
  render_cleanup();

  // a small jpeg is sent as it is (no ffmpeg)
  $row = ym_setup('yt_video', ['files' => ['yt_thumb' => 'v1/t.jpg']]);
  $runs = [];
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) use (&$runs) { if (in_array('-show_entries', $argv, true)) return [0, mf_probe_json('video', []), '']; $runs[] = $argv; return [0, '', '']; };
  ym_fake(ym_ok(), $calls);
  yt_publish($row);
  assert_eq(0, count($runs)); assert_eq('THUMB', ym_find($calls, 'POST', 'thumbnails/set')['b']);
  render_cleanup();

  // a failing conversion never fails the row
  $row = ym_setup('yt_video', ['files' => ['yt_thumb' => 'v1/t.png']]);
  $GLOBALS['MKT_RUN_FAKE'] = fn(array $argv) => in_array('-show_entries', $argv, true) ? [0, mf_probe_json('video', []), ''] : [1, '', 'ffmpeg exploded'];
  ym_fake(ym_ok(), $calls);
  $r = yt_publish($row);
  assert_eq('VID1', $r['remote_id']); assert_true(str_contains($r['note'], 'Thumbnail not set'), $r['note']);
  assert_eq(0, ym_count($calls, 'POST', 'thumbnails/set'));
  render_cleanup();
}
