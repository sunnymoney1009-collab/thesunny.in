<?php
// Meta publisher (worker): posts one approved piece to the Facebook Page or Instagram through the Graph API.
// The only file that talks to graph.facebook.com for publishing. The page token travels in an Authorization header
// (never in a URL) and is scrubbed from every exception message. Needs api/lib (mkt_http, mkt_conn, mkt_publish,
// mkt_admin::mkt_media_url, mkt_ai::mkt_redact) and worker/lib/media_fit.php.

const META_AUTH_SUBCODES = [458, 459, 460, 463, 467]; // app removed, password changed, session invalid/expired

/** Maps a Graph error object to 'auth' | 'rate' | 'unsupported' | 'runtime'. */
function meta_error_kind(array $err): string {
  $code = (int)($err['code'] ?? 0);
  $sub = (int)($err['error_subcode'] ?? 0);
  if ($code === 190) return 'auth';
  if (in_array($code, [4, 17, 32, 613], true) || ($code === 9 && $sub === 2207042)) return 'rate';
  if ($code === 10 || ($code >= 200 && $code <= 299)) return in_array($sub, META_AUTH_SUBCODES, true) ? 'auth' : 'unsupported';
  return 'runtime';
}

function meta_clean(string $s, string $token): string {
  if ($token !== '') $s = str_replace($token, '[redacted]', $s);
  return mb_substr(mkt_redact($s), 0, 300);
}

/** One Graph call. Params go in the query (GET) or the form body (POST); the token always goes in a header. */
/** $final marks the call that actually publishes: a transport error, 5xx or non-JSON reply then throws PubUncertain (the post may be live). */
function meta_api(string $method, string $url, string $token, array $params = [], array $headers = [], bool $final = false): array {
  $h = array_merge(['Authorization: OAuth ' . $token], $headers);
  $body = null;
  if ($method === 'GET') { if ($params) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($params); }
  elseif ($params) { $h[] = 'Content-Type: application/x-www-form-urlencoded'; $body = $params; }
  try { $r = mkt_http($method, $url, $h, $body, 120); }
  catch (Throwable $e) {
    $m = meta_clean($e->getMessage(), $token);
    throw $final ? new PubUncertain($m) : new RuntimeException($m);
  }
  $j = $r['json'] ?? null;
  $status = (int)($r['status'] ?? 0);
  if (is_array($j) && is_array($j['error'] ?? null)) {
    $e = $j['error'];
    $msg = meta_clean('Graph error ' . (int)($e['code'] ?? 0) . ((int)($e['error_subcode'] ?? 0) ? '/' . (int)$e['error_subcode'] : '') . ': ' . (string)($e['message'] ?? 'unknown'), $token);
    $kind = meta_error_kind($e);
    // On the publishing call these replies can arrive after the post went live
    if ($final && $kind === 'runtime' && ($status >= 500 || in_array((int)($e['code'] ?? 0), [1, 2], true) || ($e['is_transient'] ?? false) === true)) throw new PubUncertain($msg);
    switch ($kind) {
      case 'auth': throw new PubAuthError($msg);
      case 'rate': throw new PubRateLimit($msg, 3600);
      case 'unsupported': throw new PubUnsupported($msg);
      default: throw new RuntimeException($msg);
    }
  }
  if ($status < 200 || $status >= 300) throw $final && $status >= 500 ? new PubUncertain("Graph HTTP $status") : new RuntimeException("Graph HTTP $status");
  if ($final && !is_array($j)) throw new PubUncertain('Graph gave an unreadable reply');
  return is_array($j) ? $j : [];
}

function meta_graph(): string { return 'https://graph.facebook.com/' . mkt_graph_version(); }

function meta_caption(array $row): string { return trim(trim((string)$row['caption']) . "\n\n" . trim((string)$row['hashtags'])); }

/** Public URL of a campaign file after fitting it to $target. $rel is relative to the campaign folder (as in files_json). */
function meta_media_url(array $row, string $target, string $rel): string {
  $key = (string)$row['media_key'];
  $fit = media_fit($target, "$key/$rel");
  if (!str_starts_with($fit, "$key/")) throw new MediaException('Fitted media is outside the campaign folder');
  return mkt_media_url($key, substr($fit, strlen($key) + 1));
}

function meta_files(array $row): array {
  $f = json_decode((string)$row['files_json'], true);
  return is_array($f) ? $f : [];
}
function meta_need_file(array $files, string $k, string $what): string {
  $v = $files[$k] ?? '';
  if (!is_string($v) || $v === '') throw new MediaException("This piece has no $what file");
  return $v;
}
/** Story media: the video when the piece has one, else the image. Returns [rel, isVideo]. */
function meta_story_file(array $files): array {
  if (!empty($files['video']) && is_string($files['video'])) return [$files['video'], true];
  return [meta_need_file($files, 'image', 'image'), false];
}

/** Best effort: the post is already live, so a failed permalink lookup must never make the row retry. */
function meta_permalink(string $url, string $token, string $field, string $fallback): string {
  try { $r = meta_api('GET', $url, $token, ['fields' => $field]); return (string)($r[$field] ?? '') ?: $fallback; }
  catch (Throwable $e) { return $fallback; }
}

function meta_publish(array $row): array {
  $token = mkt_secret_get('meta_page_token');
  $conn = mkt_conn('meta');
  if ($token === '' || !$conn['connected']) throw new PubAuthError('Facebook is not connected');
  $ids = $conn['ids'];
  $target = (string)$row['target'];
  if (str_starts_with($target, 'ig_')) return meta_publish_ig($row, $token, (string)($ids['ig_id'] ?? ''));
  $page = (string)($ids['page_id'] ?? '');
  if ($page === '') throw new PubAuthError('No Facebook Page selected');
  return match ($target) {
    'fb_photo' => meta_fb_photo($row, $token, $page),
    'fb_reel' => meta_fb_video($row, $token, $page, 'video_reels'),
    'fb_story' => meta_fb_story($row, $token, $page),
    default => throw new PubUnsupported("Meta cannot post target $target"),
  };
}

function meta_fb_photo(array $row, string $token, string $page): array {
  $url = meta_media_url($row, 'fb_photo', meta_need_file(meta_files($row), 'image', 'image'));
  $r = meta_api('POST', meta_graph() . "/$page/photos", $token, ['url' => $url, 'caption' => meta_caption($row), 'published' => 'true'], [], true);
  $id = (string)($r['post_id'] ?? $r['id'] ?? '');
  if ($id === '') throw new PubUncertain('Facebook gave no post id');
  return ['remote_id' => $id, 'permalink' => meta_permalink(meta_graph() . "/$id", $token, 'permalink_url', "https://www.facebook.com/$id"), 'note' => ''];
}

function meta_store_container(int $pub, string $id): void {
  mkt_db()->prepare('UPDATE publications SET container_id = ?, updated_at = ? WHERE id = ?')->execute([$id, now(), $pub]);
}

/**
 * start / upload (file_url header) / finish for reels and video stories. The video id from "start" is stored in container_id,
 * so a retry never starts a second upload: it checks whether the video is already published, else redoes upload + finish.
 * Returns [video_id, finish reply or null when it was already published].
 */
function meta_fb_video_flow(array $row, string $token, string $page, string $edge, string $file_url, array $finish): array {
  $g = meta_graph() . "/$page/$edge";
  $vid = (string)($row['container_id'] ?? '');
  if ($vid === '') {
    $s = meta_api('POST', $g, $token, ['upload_phase' => 'start']);
    $vid = (string)($s['video_id'] ?? ''); $up = (string)($s['upload_url'] ?? '');
    if ($vid === '' || !str_starts_with($up, 'https://')) throw new RuntimeException('Facebook gave no upload address');
    meta_store_container((int)$row['id'], $vid);
  } else {
    $v = meta_api('GET', meta_graph() . "/$vid", $token, ['fields' => 'status,published']);
    $st = is_array($v['status'] ?? null) ? $v['status'] : [];
    $upDone = ($st['uploading_phase']['status'] ?? '') === 'complete';
    if (($v['published'] ?? false) === true || in_array($st['publishing_phase']['status'] ?? '', ['complete', 'in_progress'], true)
      || ($upDone && in_array($st['video_status'] ?? '', ['processing', 'ready'], true))) return [$vid, null]; // finished: never finish twice
    $up = $upDone ? '' : 'https://rupload.facebook.com/video-upload/' . mkt_graph_version() . "/$vid"; // upload done: finish only
  }
  if ($up !== '') {
    $u = meta_api('POST', $up, $token, [], ['file_url: ' . $file_url]);
    if (array_key_exists('success', $u) && !$u['success']) throw new RuntimeException('Facebook could not fetch the video');
  }
  $f = meta_api('POST', $g, $token, ['upload_phase' => 'finish', 'video_id' => $vid] + $finish, [], true);
  return [$vid, $f];
}
function meta_fb_video(array $row, string $token, string $page, string $edge): array {
  $url = meta_media_url($row, 'fb_reel', meta_need_file(meta_files($row), 'video', 'video'));
  [$vid] = meta_fb_video_flow($row, $token, $page, $edge, $url, ['video_state' => 'PUBLISHED', 'description' => meta_caption($row)]);
  return ['remote_id' => $vid, 'permalink' => "https://www.facebook.com/reel/$vid", 'note' => ''];
}
function meta_fb_story(array $row, string $token, string $page): array {
  [$rel, $isVideo] = meta_story_file(meta_files($row));
  $url = meta_media_url($row, 'fb_story', $rel);
  if ($isVideo) {
    [$vid, $f] = meta_fb_video_flow($row, $token, $page, 'video_stories', $url, []);
    $id = (string)($f['post_id'] ?? $vid);
  } else {
    $p = meta_api('POST', meta_graph() . "/$page/photos", $token, ['url' => $url, 'published' => 'false']);
    $pid = (string)($p['id'] ?? '');
    if ($pid === '') throw new RuntimeException('Facebook gave no photo id');
    $s = meta_api('POST', meta_graph() . "/$page/photo_stories", $token, ['photo_id' => $pid], [], true);
    $id = (string)($s['post_id'] ?? $pid);
  }
  return ['remote_id' => $id, 'permalink' => meta_permalink(meta_graph() . "/$id", $token, 'permalink_url', ''), 'note' => ''];
}

// ---------- Instagram ----------

function meta_ig_container_params(array $row, string $token, string $ig): array {
  $files = meta_files($row);
  $caption = meta_caption($row);
  switch ((string)$row['target']) {
    case 'ig_image':
      return ['image_url' => meta_media_url($row, 'ig_image', meta_need_file($files, 'image', 'image')), 'caption' => $caption];
    case 'ig_reel':
      return ['media_type' => 'REELS', 'video_url' => meta_media_url($row, 'ig_reel', meta_need_file($files, 'video', 'video')), 'caption' => $caption, 'share_to_feed' => 'true'];
    case 'ig_story':
      [$rel, $isVideo] = meta_story_file($files);
      return ['media_type' => 'STORIES', ($isVideo ? 'video_url' : 'image_url') => meta_media_url($row, 'ig_story', $rel)];
    case 'ig_carousel':
      $slides = array_values(array_filter((array)($files['slides'] ?? []), 'is_string'));
      if (count($slides) < 2) throw new MediaException('A carousel needs at least 2 slides');
      $kids = [];
      foreach (array_slice($slides, 0, 10) as $rel) {
        $c = meta_api('POST', meta_graph() . "/$ig/media", $token, ['image_url' => meta_media_url($row, 'ig_carousel', $rel), 'is_carousel_item' => 'true']);
        if (empty($c['id'])) throw new RuntimeException('Instagram gave no slide id');
        $kids[] = (string)$c['id'];
      }
      return ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $caption];
  }
  throw new PubUnsupported('Instagram cannot post target ' . $row['target']);
}

/** Polls the container until FINISHED. Touches updated_at about once a minute so the stale-posting reaper leaves it alone. */
/** Returns 'FINISHED' (ready to publish) or 'PUBLISHED' (already live). */
function meta_ig_wait(int $pub_id, string $container, string $token): string {
  $secs = max(0, (int)mkt_setting('ig_poll_secs', '5'));
  if ($secs < 1 && empty($GLOBALS['TS_TEST'])) $secs = 1; // never a tight loop against the API
  $touch = (float)($GLOBALS['TS_META_TOUCH_SECS'] ?? 60);
  $max = max(0, (int)mkt_setting('ig_poll_max', '300'));
  $tries = $secs > 0 ? (int)ceil($max / $secs) + 1 : 1000;
  $last = hrtime(true);
  for ($i = 0; $i < $tries; $i++) {
    $st = (string)(meta_api('GET', meta_graph() . "/$container", $token, ['fields' => 'status_code'])['status_code'] ?? '');
    if ($st === 'FINISHED' || $st === 'PUBLISHED') return $st;
    if ($st === 'ERROR' || $st === 'EXPIRED') {
      mkt_db()->prepare('UPDATE publications SET container_id = NULL WHERE id = ?')->execute([$pub_id]); // a bad container is never reused
      throw new RuntimeException("Instagram could not process the media ($st)");
    }
    if (hrtime(true) - $last >= $touch * 1e9) { mkt_db()->prepare('UPDATE publications SET updated_at = ? WHERE id = ?')->execute([now(), $pub_id]); $last = hrtime(true); }
    if ($secs > 0) sleep($secs);
  }
  throw new RuntimeException('Instagram is still processing the media after ' . $max . ' s');
}

/** Media id of a recent post with this caption that no other publication row owns, or null. */
function meta_ig_find_published(string $ig, string $token, string $caption, int $since, int $pub_id = 0): ?string {
  if ($caption === '') return null;
  $taken = mkt_db()->prepare("SELECT remote_id FROM publications WHERE id <> ? AND remote_id IS NOT NULL AND remote_id <> ''");
  $taken->execute([$pub_id]);
  $taken = $taken->fetchAll(PDO::FETCH_COLUMN);
  $r = meta_api('GET', meta_graph() . "/$ig/media", $token, ['fields' => 'id,caption,timestamp', 'limit' => 5]);
  foreach ((array)($r['data'] ?? []) as $m) {
    if (!is_array($m) || empty($m['id']) || in_array((string)$m['id'], $taken, true)) continue;
    $ts = strtotime((string)($m['timestamp'] ?? ''));
    if (trim((string)($m['caption'] ?? '')) === $caption && $ts !== false && $ts > $since) return (string)$m['id'];
  }
  return null;
}

function meta_ig_done(string $media_id, string $token, string $note = ''): array {
  return ['remote_id' => $media_id, 'permalink' => meta_permalink(meta_graph() . "/$media_id", $token, 'permalink', ''), 'note' => $note];
}

function meta_ig_quota(string $ig, string $token): void {
  $q = meta_api('GET', meta_graph() . "/$ig/content_publishing_limit", $token, ['fields' => 'quota_usage,config']);
  $d = is_array($q['data'][0] ?? null) ? $q['data'][0] : [];
  if (isset($d['quota_usage'], $d['config']['quota_total']) && (int)$d['quota_usage'] >= (int)$d['config']['quota_total'])
    throw new PubRateLimit('Instagram daily publishing limit reached', 3600);
}

function meta_publish_ig(array $row, string $token, string $ig): array {
  if ($ig === '') throw new PubUnsupported('No Instagram business account is linked to the Page');
  $pub = (int)$row['id'];
  $note = ((string)$row['target'] === 'ig_carousel' && count((array)(meta_files($row)['slides'] ?? [])) > 10) ? 'Only the first 10 slides were posted' : '';
  if ((string)($row['remote_id'] ?? '') !== '') return meta_ig_done((string)$row['remote_id'], $token, $note); // published, only the status write was lost
  $container = (string)($row['container_id'] ?? '');
  $story = (string)$row['target'] === 'ig_story'; // stories are not listed in /media and carry no caption
  if ($container !== '' && !$story) { // retry: the earlier attempt may have published before it could say so
    $found = meta_ig_find_published($ig, $token, meta_caption($row), (int)$row['updated_at'] - 600, $pub);
    if ($found !== null) return meta_ig_done($found, $token, $note);
  }
  if ($container === '') {
    meta_ig_quota($ig, $token);
    $c = meta_api('POST', meta_graph() . "/$ig/media", $token, meta_ig_container_params($row, $token, $ig));
    $container = (string)($c['id'] ?? '');
    if ($container === '') throw new RuntimeException('Instagram gave no container id');
    meta_store_container($pub, $container); // before media_publish
    $reused = false;
  } else $reused = true;
  $st = meta_ig_wait($pub, $container, $token);
  if ($st === 'PUBLISHED') { // never publish a container twice: find the media, else report it posted without a link
    $found = $story ? null : meta_ig_find_published($ig, $token, meta_caption($row), now() - 7 * 86400, $pub);
    if ($found !== null) return meta_ig_done($found, $token, $note);
    return ['remote_id' => $container, 'permalink' => '', 'note' => trim('Posted (Instagram did not return the post link). ' . $note)];
  }
  if ($reused) meta_ig_quota($ig, $token);
  $p = meta_api('POST', meta_graph() . "/$ig/media_publish", $token, ['creation_id' => $container], [], true);
  $media = (string)($p['id'] ?? '');
  if ($media === '') throw new PubUncertain('Instagram gave no media id');
  mkt_db()->prepare('UPDATE publications SET remote_id = ? WHERE id = ?')->execute([$media, $pub]);
  return meta_ig_done($media, $token, $note);
}
