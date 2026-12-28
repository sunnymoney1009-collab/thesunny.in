<?php
// Old-post import (worker): reads the owner's last Facebook / Instagram / YouTube posts into social_posts as a STYLE source only.
// Facts never come from old posts: social_style_block() masks numbers, prices, dates and offer words, and is only ever
// presented to the model as style examples. Raw captions are stored as imported; masking happens on the way out.
// Reuses pub_meta.php (meta_api, meta_graph) and pub_youtube.php (yt_access_token, yt_call, yt_throw_error).
// The masking and style-block functions moved to api/lib/mkt_style.php (shared with the web process).

const SOCIAL_IMPORT_LIMIT = 100; // FB / IG: last 100 per platform
const SOCIAL_YT_PAGES = 2;       // YouTube: 2 pages of 50
const SOCIAL_YT_API = 'https://www.googleapis.com/youtube/v3';

function social_median(array $v): float {
  $n = count($v);
  if ($n === 0) return 0.0;
  sort($v);
  return $n % 2 ? (float)$v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
}

function social_raw_score(array $r): float { return (int)$r['likes'] + 2 * (int)$r['comments'] + (int)$r['views'] / 100; }

/** Score = raw engagement / that platform's median raw engagement. A median of 0 (or 0/1 posts) divides by 1. */
function social_rescore(): void {
  $db = mkt_db();
  foreach (['facebook', 'instagram', 'youtube'] as $pf) {
    $st = $db->prepare('SELECT id, likes, comments, views FROM social_posts WHERE platform = ?');
    $st->execute([$pf]);
    $rows = $st->fetchAll();
    if (!$rows) continue;
    $med = social_median(array_map('social_raw_score', $rows));
    $div = $med > 0 ? $med : 1.0;
    $up = $db->prepare('UPDATE social_posts SET score = ? WHERE id = ?');
    foreach ($rows as $r) $up->execute([social_raw_score($r) / $div, $r['id']]);
  }
}

function social_upsert(string $platform, string $remote, string $kind, string $caption, string $permalink, int $posted, int $likes, int $comments, int $views): void {
  if ($remote === '') return;
  mkt_db()->prepare('INSERT INTO social_posts (platform, remote_id, kind, caption, hashtags, permalink, posted_at, likes, comments, views, fetched_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?)
      ON CONFLICT (platform, remote_id) DO UPDATE SET kind = excluded.kind, caption = excluded.caption, hashtags = excluded.hashtags,
        permalink = excluded.permalink, posted_at = excluded.posted_at, likes = excluded.likes, comments = excluded.comments,
        views = excluded.views, fetched_at = excluded.fetched_at')
    ->execute([$platform, $remote, $kind, $caption, implode(' ', social_hashtags($caption)), $permalink, $posted, max(0, $likes), max(0, $comments), max(0, $views), now()]);
}

function social_ts(string $s): int { $t = strtotime($s); return $t === false ? 0 : $t; }

function social_import_facebook(string $token, string $page): int {
  $r = meta_api('GET', meta_graph() . "/$page/posts", $token, [
    'fields' => 'id,message,created_time,permalink_url,reactions.summary(true).limit(0),comments.summary(true).limit(0)', 'limit' => SOCIAL_IMPORT_LIMIT]);
  $n = 0;
  foreach (array_slice((array)($r['data'] ?? []), 0, SOCIAL_IMPORT_LIMIT) as $x) {
    if (!is_array($x)) continue;
    social_upsert('facebook', (string)($x['id'] ?? ''), 'post', (string)($x['message'] ?? ''), (string)($x['permalink_url'] ?? ''), social_ts((string)($x['created_time'] ?? '')),
      (int)($x['reactions']['summary']['total_count'] ?? 0), (int)($x['comments']['summary']['total_count'] ?? 0), 0);
    $n++;
  }
  return $n;
}

function social_import_instagram(string $token, string $ig): int {
  $r = meta_api('GET', meta_graph() . "/$ig/media", $token, [
    'fields' => 'id,caption,media_type,timestamp,permalink,like_count,comments_count', 'limit' => SOCIAL_IMPORT_LIMIT]);
  $n = 0;
  foreach (array_slice((array)($r['data'] ?? []), 0, SOCIAL_IMPORT_LIMIT) as $x) {
    if (!is_array($x)) continue;
    social_upsert('instagram', (string)($x['id'] ?? ''), strtolower((string)($x['media_type'] ?? 'post')), (string)($x['caption'] ?? ''), (string)($x['permalink'] ?? ''),
      social_ts((string)($x['timestamp'] ?? '')), (int)($x['like_count'] ?? 0), (int)($x['comments_count'] ?? 0), 0);
    $n++;
  }
  return $n;
}

/** One YouTube Data API GET; non-2xx maps through yt_throw_error (PubAuthError on 401). */
function social_yt_get(string $path, array $params, string $token): array {
  $r = yt_call('GET', SOCIAL_YT_API . "/$path?" . http_build_query($params), $token, [], null, 60);
  $st = (int)($r['status'] ?? 0);
  if ($st < 200 || $st >= 300) yt_throw_error($r, $token);
  return is_array($r['json'] ?? null) ? $r['json'] : [];
}

function social_import_youtube(): int {
  $token = yt_access_token();
  $c = social_yt_get('channels', ['part' => 'contentDetails', 'mine' => 'true'], $token);
  $list = (string)($c['items'][0]['contentDetails']['relatedPlaylists']['uploads'] ?? '');
  if ($list === '') return 0;
  $n = 0; $page = '';
  for ($i = 0; $i < SOCIAL_YT_PAGES; $i++) {
    $q = ['part' => 'contentDetails', 'maxResults' => 50, 'playlistId' => $list] + ($page !== '' ? ['pageToken' => $page] : []);
    $pl = social_yt_get('playlistItems', $q, $token);
    $ids = [];
    foreach ((array)($pl['items'] ?? []) as $it) { $v = (string)($it['contentDetails']['videoId'] ?? ''); if ($v !== '') $ids[] = $v; }
    if ($ids) {
      $vs = social_yt_get('videos', ['part' => 'snippet,statistics', 'id' => implode(',', $ids)], $token);
      foreach ((array)($vs['items'] ?? []) as $v) {
        $sn = (array)($v['snippet'] ?? []); $stt = (array)($v['statistics'] ?? []);
        $id = (string)($v['id'] ?? '');
        $text = trim((string)($sn['title'] ?? '') . "\n" . (string)($sn['description'] ?? ''));
        social_upsert('youtube', $id, 'video', $text, "https://www.youtube.com/watch?v=$id", social_ts((string)($sn['publishedAt'] ?? '')),
          (int)($stt['likeCount'] ?? 0), (int)($stt['commentCount'] ?? 0), (int)($stt['viewCount'] ?? 0));
        $n++;
      }
    }
    $page = (string)($pl['nextPageToken'] ?? '');
    if ($page === '') break;
  }
  return $n;
}

/**
 * Imports the last posts of one connected account ('meta' or 'google'). Returns the number upserted.
 * Never fails the job: an auth error notes the connection and returns 0; any other error is logged and the
 * count so far is returned.
 */
function social_import(string $p): int {
  if (!in_array($p, ['meta', 'google'], true)) throw new InvalidArgumentException('unknown platform');
  if (!mkt_conn($p)['connected']) return 0;
  $n = 0;
  $jobs = [];
  if ($p === 'meta') {
    $ids = mkt_conn('meta')['ids'];
    $token = mkt_secret_isset('meta_page_token') ? mkt_secret_get('meta_page_token') : '';
    if ($token === '') { mkt_conn_note('meta', false, 'Facebook token missing'); return 0; }
    if (!empty($ids['page_id'])) $jobs[] = fn() => social_import_facebook($token, (string)$ids['page_id']);
    if (!empty($ids['ig_id'])) $jobs[] = fn() => social_import_instagram($token, (string)$ids['ig_id']);
  } else {
    $jobs[] = fn() => social_import_youtube();
  }
  foreach ($jobs as $job) {
    try { $n += $job(); }
    catch (PubAuthError $e) {
      mkt_conn_note($p, false, mkt_redact($e->getMessage()));
      mkt_log("social_import $p: login refused, reconnect needed");
      $n = 0; break;
    } catch (Throwable $e) {
      mkt_log("social_import $p failed: " . mkt_err($e));
    }
  }
  social_rescore();
  return $n;
}
