<?php
// Insights (worker): once a day, for 30 days after posting, reads likes / comments / views / reach of the posted rows of the
// current workspace from Meta and YouTube and stores them on publications. Read-only calls; tokens travel in headers only.
// A number the platform did not give stays NULL (never 0 for "unknown"). Never throws on API trouble.
// Needs worker/lib/pub_meta.php (meta_api, meta_graph) and worker/lib/pub_youtube.php (yt_access_token).

const INSIGHTS_DAYS = 30;
const INSIGHTS_YT_URL = 'https://www.googleapis.com/youtube/v3/videos';

function insights_num($v): ?int { return is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : null; }

function insights_store(int $id, array $n): void {
  mkt_db()->prepare('UPDATE publications SET likes = COALESCE(?, likes), comments = COALESCE(?, comments), views = COALESCE(?, views), reach = COALESCE(?, reach), insights_at = ? WHERE id = ?')
    ->execute([$n['likes'] ?? null, $n['comments'] ?? null, $n['views'] ?? null, $n['reach'] ?? null, now(), $id]);
}

/** First numeric value of an Instagram insights metric (values[0].value or total_value.value). */
function insights_ig_metric(array $reply, string $name): ?int {
  foreach ((array)($reply['data'] ?? []) as $m) {
    if (!is_array($m) || ($m['name'] ?? '') !== $name) continue;
    return insights_num($m['values'][0]['value'] ?? ($m['total_value']['value'] ?? null));
  }
  return null;
}

function insights_meta(array $rows, string $token): int {
  $n = 0; $g = meta_graph();
  foreach ($rows as $r) {
    $id = rawurlencode((string)$r['remote_id']);
    try {
      if (str_starts_with((string)$r['target'], 'fb_')) {
        $j = meta_api('GET', "$g/$id", $token, ['fields' => 'likes.summary(true).limit(0),comments.summary(true).limit(0)']);
        insights_store((int)$r['id'], ['likes' => insights_num($j['likes']['summary']['total_count'] ?? null), 'comments' => insights_num($j['comments']['summary']['total_count'] ?? null)]);
      } else {
        $j = meta_api('GET', "$g/$id", $token, ['fields' => 'like_count,comments_count']);
        $v = ['likes' => insights_num($j['like_count'] ?? null), 'comments' => insights_num($j['comments_count'] ?? null)];
        try { // reach and views are best effort: an error leaves them NULL
          $k = meta_api('GET', "$g/$id/insights", $token, ['metric' => 'reach,views']);
          $v['reach'] = insights_ig_metric($k, 'reach'); $v['views'] = insights_ig_metric($k, 'views');
        } catch (PubAuthError $e) { throw $e; }
        catch (Throwable $e) { mkt_log('insights ig row ' . (int)$r['id'] . ': reach/views unavailable: ' . mkt_err($e)); }
        insights_store((int)$r['id'], $v);
      }
      $n++;
    } catch (PubAuthError $e) { throw $e; }
    catch (Throwable $e) { mkt_log('insights row ' . (int)$r['id'] . ' failed: ' . mkt_err($e)); }
  }
  return $n;
}

function insights_youtube(array $rows): int {
  $tok = yt_access_token(); $n = 0;
  foreach (array_chunk($rows, 50) as $chunk) {
    $byId = [];
    foreach ($chunk as $r) $byId[(string)$r['remote_id']][] = (int)$r['id'];
    try {
      $url = INSIGHTS_YT_URL . '?' . http_build_query(['part' => 'statistics', 'id' => implode(',', array_keys($byId))]);
      $r = mkt_http('GET', $url, ['Authorization: Bearer ' . $tok], null, 60);
      $status = (int)($r['status'] ?? 0);
      if ($status === 401) { yt_token_forget(); throw new PubAuthError('YouTube refused the login (401)'); }
      if ($status < 200 || $status >= 300) throw new RuntimeException("YouTube HTTP $status");
      foreach ((array)($r['json']['items'] ?? []) as $it) {
        $st = (array)($it['statistics'] ?? []);
        foreach ($byId[(string)($it['id'] ?? '')] ?? [] as $pid) {
          insights_store($pid, ['views' => insights_num($st['viewCount'] ?? null), 'likes' => insights_num($st['likeCount'] ?? null), 'comments' => insights_num($st['commentCount'] ?? null)]);
          $n++;
        }
      }
    } catch (PubAuthError $e) { throw $e; }
    catch (Throwable $e) { mkt_log('insights youtube failed: ' . mkt_err($e)); }
  }
  return $n;
}

/** Updates the posted rows of the current workspace from the last 30 days. Returns the rows updated. */
function insights_run(): int {
  $st = mkt_db()->prepare("SELECT id, target, remote_id FROM publications WHERE status = 'posted' AND COALESCE(remote_id, '') <> '' AND posted_at >= ? ORDER BY id");
  $st->execute([now() - INSIGHTS_DAYS * 86400]);
  $meta = $yt = [];
  foreach ($st->fetchAll() as $r) {
    $t = (string)$r['target'];
    if (str_starts_with($t, 'fb_') || str_starts_with($t, 'ig_')) $meta[] = $r;
    elseif (str_starts_with($t, 'yt_')) $yt[] = $r;
  }
  $n = 0;
  if ($meta && mkt_secret_isset('meta_page_token')) {
    try { $n += insights_meta($meta, mkt_secret_get('meta_page_token')); }
    catch (PubAuthError $e) { try { mkt_conn_note('meta', false, $e->getMessage()); } catch (Throwable $e2) { mkt_log('insights: could not note meta: ' . mkt_err($e2)); } }
    catch (Throwable $e) { mkt_log('insights meta failed: ' . mkt_err($e)); }
  }
  if ($yt) {
    try { $n += insights_youtube($yt); }
    catch (PubAuthError $e) { try { mkt_conn_note('google', false, $e->getMessage()); } catch (Throwable $e2) { mkt_log('insights: could not note google: ' . mkt_err($e2)); } }
    catch (Throwable $e) { mkt_log('insights youtube failed: ' . mkt_err($e)); }
  }
  return $n;
}
