<?php
// YouTube publisher (worker): uploads one approved Short or video through the YouTube Data API v3 (resumable upload).
// The only file that talks to googleapis.com/upload/youtube. The OAuth token travels in an Authorization header (never in a URL).
// The resumable-session Location URL carries the upload id: it is stored in publications.container_id and never logged,
// mailed or put in an exception message. Needs api/lib (mkt_http, mkt_conn, mkt_publish, mkt_ai::mkt_redact) and worker/lib/media_fit.php.
//
// Never post twice: the Location is stored BEFORE the PUT. A retry with a container_id first asks the session for its status
// (200/201 = already uploaded, 308 = resume, 404/410 = session gone: PubUncertain, never a silent fresh upload).

const YT_UPLOAD_URL = 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status';
const YT_THUMB_URL = 'https://www.googleapis.com/upload/youtube/v3/thumbnails/set';
const YT_TOKEN_URL = 'https://oauth2.googleapis.com/token';
const YT_PUT_TIMEOUT = 900; // safe against the 900 s stale-posting reaper: there is a single worker and updated_at is touched right before the PUT
const YT_MAX_BYTES = 419430400; // 400 MB: the body is held in PHP memory (test hook: $GLOBALS['YT_MAX_BYTES'])
const YT_QUOTA_RETRY = 21600; // next Pacific midnight, approximated with +6 h and re-checked on the next call
const YT_RATE_RETRY = 300; // per-minute / per-user limits free up quickly
const YT_THUMB_MAX_BYTES = 2097152;

/** Strips the token, the session URL, any other URL and secret-looking text from a message. */
function yt_clean(string $s, string ...$secrets): string {
  foreach (array_merge($secrets, [mkt_secret_isset('google_refresh_token') ? mkt_secret_get('google_refresh_token') : '',
    mkt_platform_secret_isset('google_client_secret') ? mkt_platform_secret('google_client_secret') : '']) as $x) if ($x !== '') $s = str_replace($x, '[redacted]', $s);
  $s = preg_replace('~https?://\S+~', '[url]', $s);
  return mb_substr(mkt_redact($s), 0, 300);
}

/** Case-insensitive response header lookup. */
function yt_header(array $r, string $name): string {
  foreach ((array)($r['headers'] ?? []) as $k => $v) if (strcasecmp((string)$k, $name) === 0) return trim((string)$v);
  return '';
}

/** Short-lived access token from the stored refresh token; cached in memory until expiry minus 60 s.
 *  The cache is valid only for the refresh token that produced it (keyed by its sha1), so a disconnect or a reconnect
 *  never reuses an old token. yt_token_forget() drops it when Google answers 401. */
function yt_token_forget(): void { unset($GLOBALS['YT_TOKEN_CACHE']); }
function yt_access_token(): string {
  $refresh = mkt_secret_isset('google_refresh_token') ? mkt_secret_get('google_refresh_token') : '';
  $key = $refresh === '' ? '' : sha1($refresh);
  $c = $GLOBALS['YT_TOKEN_CACHE'] ?? null;
  if ($key !== '' && is_array($c) && ($c['key'] ?? '') === $key && $c['exp'] - 60 > now() && $c['t'] !== '') return $c['t'];
  $id = (string)mkt_pf('google_client_id', '');
  $secret = mkt_platform_secret_isset('google_client_secret') ? mkt_platform_secret('google_client_secret') : '';
  if ($refresh === '' || $id === '' || $secret === '') throw new PubAuthError('YouTube is not connected');
  try {
    $r = mkt_http('POST', YT_TOKEN_URL, ['Content-Type: application/x-www-form-urlencoded'],
      ['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => $id, 'client_secret' => $secret], 30);
  } catch (Throwable $e) { throw new RuntimeException(yt_clean($e->getMessage(), $refresh, $secret)); }
  $j = is_array($r['json'] ?? null) ? $r['json'] : [];
  $status = (int)($r['status'] ?? 0);
  if (isset($j['error'])) {
    $e = (string)(is_array($j['error']) ? ($j['error']['status'] ?? $j['error']['message'] ?? '') : $j['error']);
    if (in_array($e, ['invalid_grant', 'invalid_client', 'unauthorized_client'], true)) throw new PubAuthError("Google refused the YouTube login ($e)");
    throw new RuntimeException(yt_clean('Google token error: ' . $e, $refresh, $secret));
  }
  $t = (string)($j['access_token'] ?? '');
  if ($status < 200 || $status >= 300 || $t === '') throw new RuntimeException("Google token HTTP $status");
  $GLOBALS['YT_TOKEN_CACHE'] = ['key' => $key, 't' => $t, 'exp' => now() + max(60, (int)($j['expires_in'] ?? 3600))];
  return $t;
}

/** Maps a non-success YouTube API reply to the right exception. Always throws. */
function yt_throw_error(array $r, string $token, string $loc = '', bool $final = false): never {
  $status = (int)($r['status'] ?? 0);
  $j = is_array($r['json'] ?? null) ? $r['json'] : [];
  $e = is_array($j['error'] ?? null) ? $j['error'] : [];
  $reason = (string)($e['errors'][0]['reason'] ?? $e['status'] ?? '');
  $msg = yt_clean('YouTube error ' . $status . ($reason !== '' ? " ($reason)" : '') . ': ' . (string)($e['message'] ?? ''), $token, $loc);
  if (in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded'], true)) throw new PubRateLimit($msg, YT_RATE_RETRY);
  if (in_array($reason, ['quotaExceeded', 'dailyLimitExceeded', 'uploadLimitExceeded', 'RESOURCE_EXHAUSTED'], true)) throw new PubRateLimit($msg, YT_QUOTA_RETRY);
  if ($status === 401 || in_array($reason, ['authError', 'insufficientPermissions', 'UNAUTHENTICATED'], true)) { yt_token_forget(); throw new PubAuthError($msg); }
  if (in_array($reason, ['youtubeSignupRequired', 'channelNotFound', 'channelClosed', 'channelSuspended', 'forbidden'], true)) throw new PubUnsupported($final ? $msg . ' (check YouTube Studio: the video may exist)' : $msg);
  throw new RuntimeException($msg);
}

/** One call; a transport error throws PubUncertain when $uncertain, else RuntimeException. Messages are scrubbed. */
function yt_call(string $method, string $url, string $token, array $headers, $body, int $timeout, bool $uncertain = false, string $loc = ''): array {
  try { return mkt_http($method, $url, array_merge(['Authorization: Bearer ' . $token], $headers), $body, $timeout); }
  catch (Throwable $e) {
    $m = yt_clean($e->getMessage(), $token, $loc);
    throw $uncertain ? new PubUncertain($m) : new RuntimeException($m);
  }
}

function yt_files(array $row): array {
  $f = json_decode((string)$row['files_json'], true);
  return is_array($f) ? $f : [];
}

function yt_title(array $row): string {
  $caption = trim((string)$row['caption']);
  $first = trim(strtok($caption, "\r\n") ?: '');
  if ($first === '') $first = trim((string)($row['name'] ?? '')) ?: 'Video';
  $first = str_replace(['<', '>'], '', $first);
  if ((string)$row['format'] === 'yt_short' && stripos($first, '#shorts') === false) {
    return rtrim(mb_substr($first, 0, 100 - 8)) . ' #Shorts';
  }
  return mb_substr($first, 0, 100);
}

function yt_description(array $row): string {
  $parts = array_filter([trim((string)$row['caption']), trim((string)$row['hashtags']), trim((string)($row['cta'] ?? ''))], fn($p) => $p !== '');
  return mb_strcut(str_replace(['<', '>'], '', implode("\n\n", $parts)), 0, 5000, 'UTF-8'); // the limit is 5000 bytes
}

function yt_tags(array $row): array {
  $tags = []; $len = 0;
  foreach (preg_split('/\s+/', trim((string)$row['hashtags'])) ?: [] as $h) {
    $h = trim(str_replace(['#', ',', '<', '>', '"'], '', $h));
    if ($h === '' || in_array($h, $tags, true)) continue;
    if ($len + mb_strlen($h) > 450 || count($tags) >= 15) break; // YouTube caps the tag list at ~500 characters
    $tags[] = $h; $len += mb_strlen($h);
  }
  return $tags;
}

function yt_privacy(): string {
  $p = (string)mkt_setting('yt_privacy', 'public');
  return in_array($p, ['public', 'unlisted', 'private'], true) ? $p : 'public';
}

function yt_metadata(array $row): array {
  $cat = (string)mkt_setting('yt_category', '28');
  return ['snippet' => ['title' => yt_title($row), 'description' => yt_description($row), 'tags' => yt_tags($row), 'categoryId' => preg_match('/^\d{1,3}$/', $cat) ? $cat : '28'],
    'status' => ['privacyStatus' => yt_privacy(), 'selfDeclaredMadeForKids' => false]];
}

function yt_touch(int $pub): void {
  mkt_db()->prepare('UPDATE publications SET updated_at = ? WHERE id = ?')->execute([now(), $pub]);
}
/** Stored BEFORE the upload PUT, so a retry asks this session instead of starting a second upload. */
function yt_store_location(int $pub, string $loc): void {
  mkt_db()->prepare('UPDATE publications SET container_id = ?, updated_at = ? WHERE id = ?')->execute([$loc, now(), $pub]);
}
function yt_clear_location(int $pub): void {
  mkt_db()->prepare('UPDATE publications SET container_id = NULL, updated_at = ? WHERE id = ?')->execute([now(), $pub]);
}

/** Video resource from a finished upload reply, or PubUncertain when the reply does not say. */
function yt_video_from(array $r): array {
  $j = $r['json'] ?? null;
  if (!is_array($j) || (string)($j['id'] ?? '') === '') throw new PubUncertain('YouTube gave no video id');
  return $j;
}

/** Step 1: open a resumable session. Nothing is uploaded yet, so any failure here is safe to retry. */
function yt_start_session(array $row, string $token, int $size): string {
  $r = yt_call('POST', YT_UPLOAD_URL, $token,
    ['Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Type: video/mp4', 'X-Upload-Content-Length: ' . $size], yt_metadata($row), 60);
  $status = (int)$r['status'];
  if ($status < 200 || $status >= 300) yt_throw_error($r, $token);
  $loc = yt_header($r, 'location');
  if (!preg_match('~^https://[a-z0-9.-]*googleapis\.com/~i', $loc)) throw new RuntimeException('YouTube gave no upload address');
  return $loc;
}

/** Step 2: the PUT of the bytes from $offset. A transport error, 5xx or unreadable reply is PubUncertain (the retry asks the status first). */
function yt_put_bytes(int $pub, string $loc, string $token, string $body, int $offset, int $size): array {
  $headers = ['Content-Type: video/mp4'];
  if ($offset > 0) $headers[] = 'Content-Range: bytes ' . $offset . '-' . ($size - 1) . '/' . $size;
  yt_touch($pub); // keeps the stale-posting reaper off a live upload
  $r = yt_call('PUT', $loc, $token, $headers, $body, YT_PUT_TIMEOUT, true, $loc);
  $status = (int)$r['status'];
  if ($status === 200 || $status === 201) return yt_video_from($r);
  if ($status === 404 || $status === 410) return yt_session_gone($pub);
  if ($status >= 500) throw new PubUncertain("YouTube HTTP $status during upload");
  if ($status === 308) throw new RuntimeException('YouTube upload was incomplete; it will resume');
  yt_throw_error($r, $token, $loc, true);
}

function yt_session_gone(int $pub): never {
  yt_clear_location($pub);
  throw new PubUncertain('Upload session expired; check YouTube Studio, then Retry');
}

/** Retry path: asks the stored session where it stands. Returns [video|null, offset to resume from]. */
function yt_session_status(int $pub, string $loc, string $token, int $size): array {
  $r = yt_call('PUT', $loc, $token, ['Content-Length: 0', 'Content-Range: bytes */' . $size], '', 60, false, $loc);
  $status = (int)$r['status'];
  if ($status === 200 || $status === 201) return [yt_video_from($r), 0]; // already uploaded: never start another
  if ($status === 404 || $status === 410) yt_session_gone($pub);
  if ($status === 308) {
    $off = preg_match('~bytes=\d+-(\d+)~', yt_header($r, 'range'), $m) ? (int)$m[1] + 1 : 0;
    if ($off >= $size) throw new PubUncertain('YouTube reports the upload as complete but gave no video; check YouTube Studio, then Retry');
    return [null, $off];
  }
  if ($status >= 500) throw new RuntimeException("YouTube HTTP $status while checking the upload");
  yt_throw_error($r, $token, $loc);
}

/** JPEG copy of a thumbnail (quality ladder until it is under 2 MB). Returns the absolute path of the copy. */
function yt_thumb_jpeg(string $abs): string {
  $out = substr($abs, 0, strlen($abs) - strlen((string)pathinfo($abs, PATHINFO_EXTENSION)) - 1) . '.yt.jpg'; // same folder, .yt.jpg instead of the extension
  $ff = getenv('MKT_FFMPEG') ?: 'ffmpeg';
  foreach ([2, 6, 12] as $q) {
    [$code, , $err] = mkt_run([$ff, '-y', '-hide_banner', '-loglevel', 'error', '-i', $abs, '-frames:v', '1', '-q:v', (string)$q, $out], 120);
    if ($code !== 0) throw new MediaException('thumbnail conversion failed: ' . substr(trim($err), 0, 200));
    if ((int)@filesize($out) > 0 && (int)@filesize($out) <= YT_THUMB_MAX_BYTES) return $out;
  }
  throw new MediaException('thumbnail must be under 2 MB');
}

/** Best effort: the video is already live, so a thumbnail problem only goes into the note. Runs at most once per call path. */
function yt_thumbnail(array $row, string $token, string $video_id): string {
  $rel = (string)(yt_files($row)['yt_thumb'] ?? '');
  if ($rel === '') return '';
  try {
    if (str_contains($rel, "\0") || str_starts_with($rel, '/') || str_contains($rel, '\\') || in_array('..', explode('/', $rel), true)) throw new MediaException('Invalid thumbnail path');
    $abs = mkt_media_root() . '/' . (string)$row['media_key'] . '/' . $rel;
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if (!is_file($abs)) throw new MediaException('thumbnail file not found');
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) throw new MediaException('thumbnail must be jpg or png');
    if ($ext === 'png' || (int)@filesize($abs) > YT_THUMB_MAX_BYTES) { $abs = yt_thumb_jpeg($abs); $ext = 'jpg'; } // YouTube takes up to 2 MB; a PNG poster is often larger
    $bytes = (string)file_get_contents($abs);
    if ($bytes === '' || strlen($bytes) > YT_THUMB_MAX_BYTES) throw new MediaException('thumbnail must be under 2 MB');
    $r = yt_call('POST', YT_THUMB_URL . '?videoId=' . rawurlencode($video_id) . '&uploadType=media', $token, ['Content-Type: ' . ($ext === 'png' ? 'image/png' : 'image/jpeg')], $bytes, 120);
    $status = (int)$r['status'];
    if ($status === 403) return "Thumbnail not set: YouTube needs the channel verified for custom thumbnails";
    if ($status < 200 || $status >= 300) return "Thumbnail not set (YouTube HTTP $status)";
    return '';
  } catch (Throwable $e) { return 'Thumbnail not set: ' . yt_clean($e->getMessage(), $token); }
}

function yt_done(array $row, string $token, array $video, bool $thumb): array {
  $id = (string)$video['id'];
  mkt_db()->prepare('UPDATE publications SET remote_id = ? WHERE id = ?')->execute([$id, (int)$row['id']]);
  $notes = [];
  if ($thumb) $notes[] = yt_thumbnail($row, $token, $id);
  $got = (string)($video['status']['privacyStatus'] ?? '');
  if ($got === 'private' && yt_privacy() === 'public') $notes[] = MKT_PUB_YT_PRIVATE;
  return ['remote_id' => $id, 'permalink' => ((string)$row['format'] === 'yt_short' ? 'https://youtube.com/shorts/' : 'https://youtu.be/') . $id,
    'note' => implode('. ', array_filter($notes, fn($n) => $n !== ''))];
}

function yt_permalink(array $row, string $id): string {
  return ((string)$row['format'] === 'yt_short' ? 'https://youtube.com/shorts/' : 'https://youtu.be/') . $id;
}

/** The session kept in container_id: Location + the exact file that was offered (so a resume never sends bytes of another encode). */
/** Null when container_id is not the JSON form (corrupt: it is always JSON now). */
function yt_session_parse(string $cid): ?array {
  $j = $cid !== '' && $cid[0] === '{' ? json_decode($cid, true) : null;
  if (is_array($j) && is_string($j['loc'] ?? null) && $j['loc'] !== '' && is_string($j['path'] ?? null) && $j['path'] !== '') return ['loc' => $j['loc'], 'path' => $j['path'], 'size' => (int)($j['size'] ?? 0), 'sha1' => (string)($j['sha1'] ?? '')];
  return null;
}

/** Bytes from $offset to the end, read straight from disk (the whole file is never held twice). */
function yt_read_from(string $abs, int $offset): string {
  $h = @fopen($abs, 'rb');
  if (!$h) throw new MediaException('Could not read the upload file');
  try {
    if ($offset > 0 && fseek($h, $offset) !== 0) throw new MediaException('Could not read the upload file');
    return (string)stream_get_contents($h);
  } finally { fclose($h); }
}

/** The stored file must still be the one that was offered; else the earlier upload cannot be resumed safely. */
function yt_verify_file(int $pub, array $s, string $abs): void {
  if (!is_file($abs) || (int)@filesize($abs) !== $s['size'] || ($s['sha1'] !== '' && sha1_file($abs) !== $s['sha1'])) {
    yt_clear_location($pub);
    throw new PubUncertain('Upload file changed; check YouTube Studio, then Retry');
  }
}

function yt_publish(array $row): array {
  if ((string)$row['target'] !== 'yt_upload') throw new PubUnsupported('YouTube cannot post target ' . $row['target']);
  $conn = mkt_conn('google');
  if (!$conn['connected']) throw new PubAuthError('YouTube is not connected');
  if ((string)($row['remote_id'] ?? '') !== '') { // posted, only the status write was lost: no upload, no second thumbnail
    $id = (string)$row['remote_id'];
    return ['remote_id' => $id, 'permalink' => yt_permalink($row, $id), 'note' => ''];
  }
  @ini_set('memory_limit', '1024M'); // the upload body is held in memory
  $key = (string)$row['media_key'];
  $pub = (int)$row['id'];
  $cap = (int)($GLOBALS['YT_MAX_BYTES'] ?? YT_MAX_BYTES);
  $cid = (string)($row['container_id'] ?? '');
  $sess = yt_session_parse($cid);
  if ($cid !== '' && $sess === null) { // corrupt: never guess a second upload
    yt_clear_location($pub);
    throw new PubUncertain('upload session unreadable; check YouTube Studio, then Retry');
  }

  if ($sess !== null) { // retry: the earlier attempt may have finished. Never re-fit (a re-encode would change the bytes).
    $abs = mkt_media_root() . '/' . $sess['path'];
    if (!str_starts_with($sess['path'], "$key/") || str_contains($sess['path'], '..')) throw new MediaException('Stored upload file is outside the campaign folder');
    $token = yt_access_token();
    [$video, $offset] = yt_session_status($pub, $sess['loc'], $token, $sess['size']);
    if ($video === null) {
      yt_verify_file($pub, $sess, $abs);
      $video = yt_put_bytes($pub, $sess['loc'], $token, yt_read_from($abs, $offset), $offset, $sess['size']);
    }
    return yt_done($row, $token, $video, true);
  }

  $rel = yt_files($row)['video'] ?? '';
  if (!is_string($rel) || $rel === '') throw new MediaException('This piece has no video file');
  $fit = media_fit('yt_upload', "$key/$rel");
  if (!str_starts_with($fit, "$key/")) throw new MediaException('Fitted media is outside the campaign folder');
  $abs = mkt_media_root() . '/' . $fit;
  $size = (int)@filesize($abs);
  if ($size > $cap) throw new MediaException('Video is larger than ' . intdiv($cap, 1048576) . ' MB, too big to upload automatically; post it by hand');
  $data = (string)file_get_contents($abs);
  if ($data === '' || strlen($data) !== $size) throw new MediaException('The video file is empty or unreadable');
  $token = yt_access_token();
  $loc = yt_start_session($row, $token, $size);
  yt_store_location($pub, json_encode(['loc' => $loc, 'path' => $fit, 'size' => $size, 'sha1' => sha1($data)])); // before the PUT
  return yt_done($row, $token, yt_put_bytes($pub, $loc, $token, $data, 0, $size), true);
}
