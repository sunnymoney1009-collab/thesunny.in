<?php
// Meta data-deletion callback (M5): a verified signed_request erases that Facebook user's connection and imported posts
// in every workspace it was connected to, and returns a code the status page can look up.

function mkt_b64url_decode(string $s): ?string {
  if ($s === '' || preg_match('/^[A-Za-z0-9_-]+$/', $s) !== 1) return null;
  $r = base64_decode(strtr($s, '-_', '+/'), true);
  return $r === false ? null : $r;
}

function mkt_meta_parse_signed(string $sr, string $secret): ?array {
  if ($secret === '' || strpos($sr, '.') === false) return null;
  [$sig_b64, $payload_b64] = explode('.', $sr, 2);
  $sig = mkt_b64url_decode($sig_b64); $json = mkt_b64url_decode($payload_b64);
  if ($sig === null || $json === null) return null;
  $p = json_decode($json, true);
  if (!is_array($p) || !is_string($p['algorithm'] ?? null) || strtoupper($p['algorithm']) !== 'HMAC-SHA256') return null;
  if (!hash_equals(hash_hmac('sha256', $payload_b64, $secret, true), $sig)) return null;
  if (!is_string($p['user_id'] ?? null) || $p['user_id'] === '') return null;
  return $p;
}

function mkt_meta_data_deletion(string $fb_user_id): array {
  $st = db()->prepare('SELECT DISTINCT w FROM mkt_meta_users WHERE fb_user_id = ?');
  $st->execute([$fb_user_id]);
  $ws = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
  // One workspace that fails is logged and skipped; it keeps its mkt_meta_users row so Meta's retry can finish it.
  $done = []; $failed = 0;
  try {
    foreach ($ws as $w) {
      try {
        mkt_ws_use($w);
        mkt_conn_clear('meta');
        mkt_db()->exec("DELETE FROM social_posts WHERE platform IN ('facebook','instagram')");
        mkt_event('privacy', 'Meta data deletion request: Facebook/Instagram connection and imported posts erased');
        $done[] = $w;
      } catch (Throwable $e) {
        $failed++;
        error_log("mkt meta data deletion: workspace $w failed: " . get_class($e));
      }
    }
  } finally { mkt_ws_use(0); }
  $del = db()->prepare('DELETE FROM mkt_meta_users WHERE fb_user_id = ? AND w = ?');
  foreach ($done as $w) $del->execute([$fb_user_id, $w]);
  $code = bin2hex(random_bytes(16));
  db()->prepare('INSERT INTO mkt_deletions (code, at, workspaces, status) VALUES (?,?,?,?)')->execute([$code, now(), count($done), $failed ? 'partial' : 'done']);
  return ['url' => 'https://thesunny.in/data-deletion.html?code=' . $code, 'confirmation_code' => $code];
}

// Rate limit per client IP; the hit is counted before the work so a flood of bad requests is limited too.
function mkt_deletion_limit(string $kind, int $max): void {
  $key = "$kind:" . md5(client_ip());
  if (rate_count($key, 3600) >= $max) json_out(['ok' => false, 'error' => 'too many requests'], 429);
  rate_hit($key);
}

function mkt_deletion_callback_route(): array {
  mkt_deletion_limit('mkt-del', 60);
  $sr = body()['signed_request'] ?? '';
  $p = is_string($sr) ? mkt_meta_parse_signed($sr, mkt_platform_secret('meta_app_secret')) : null;
  if ($p === null) json_out(['error' => 'bad request'], 400);
  return mkt_meta_data_deletion($p['user_id']);
}

function mkt_deletion_status_route(): array {
  mkt_deletion_limit('mkt-delstat', 30);
  $code = $_GET['code'] ?? '';
  if (!is_string($code) || preg_match('/^[0-9a-f]{32}$/', $code) !== 1) json_out(['ok' => false], 404);
  $st = db()->prepare('SELECT at, status FROM mkt_deletions WHERE code = ?');
  $st->execute([$code]);
  $r = $st->fetch();
  if (!$r) json_out(['ok' => false], 404);
  return ['ok' => true, 'status' => $r['status'], 'at' => (int)$r['at']];
}

// Open POST routes: no admin, no CSRF (Meta calls server to server).
function mkt_open_post_routes(): array {
  return ['/api/mkt/meta/data-deletion' => fn() => mkt_deletion_callback_route()];
}
