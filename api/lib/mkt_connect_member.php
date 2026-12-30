<?php
// Member connections (M5): a member connects their own Facebook/Instagram and YouTube into their own workspace.
// The one Meta app and one Google app serve every workspace. Member OAuth state lives in the app table mkt_oauth_states,
// bound to the workspace and the member session; the shared callback (mkt_oauth_callback_route) checks it before the owner path.
// The member cookie is SameSite=Lax, so it comes back on the provider's top-level redirect: no hop page here.

const MKT_REVIEW_PENDING = [
  'meta' => 'Posting to your own Facebook and Instagram opens after Meta approves thesunny.in. Until then, approved pieces are ready to post by hand.',
  'google' => 'Posting to your own YouTube opens after Google approves thesunny.in. Until then, approved pieces are ready to post by hand.'];
const MKT_MEMBER_CONNECT_REDIRECT = '/marketing-agent/dashboard/#connections?';
const MKT_MEMBER_OAUTH_PER_HOUR = 10;

// Platform review flag (ws0 setting mkt_<p>_review): only the exact value approved opens member posting.
function mkt_review_state(string $p): string { return mkt_platform_setting("mkt_{$p}_review") === 'approved' ? 'approved' : 'pending'; }

// Connected platforms in the current workspace, 0 to 2.
function mkt_member_social_used(): int { return (int)mkt_conn('meta')['connected'] + (int)mkt_conn('google')['connected']; }

function mkt_member_platform(): string {
  $p = body()['p'] ?? '';
  if ($p !== 'meta' && $p !== 'google') json_out(['ok' => false, 'msg' => 'Unknown platform.'], 422);
  return $p;
}
function mkt_member_social_limit_msg(int $max): string { return "Your plan allows $max social account(s). Disconnect one or upgrade your plan."; }

function mkt_member_oauth_start(array $g): array {
  $p = mkt_member_platform(); $uid = (int)$g['user']['id'];
  if (mkt_review_state($p) !== 'approved') json_out(['ok' => false, 'review' => 'pending', 'msg' => MKT_REVIEW_PENDING[$p]], 409);
  $max = mkt_user_limits($uid)['mkt_max_social'];
  if (!mkt_conn($p)['connected'] && mkt_member_social_used() >= $max) json_out(['ok' => false, 'msg' => mkt_member_social_limit_msg($max)], 403);
  $c = mkt_oauth_creds($p);
  if (!$c) json_out(['ok' => false, 'msg' => 'Posting is not set up yet. Please try again later.'], 409);
  $key = 'mkt-oauth-start:' . $uid;
  if (rate_count($key, 3600) >= MKT_MEMBER_OAUTH_PER_HOUR) json_out(['ok' => false, 'msg' => 'Too many tries. Please wait an hour.'], 429);
  rate_hit($key);
  $sid = (string)cookie_get(SESSION_COOKIE); // present: the guard found the session through it
  $state = bin2hex(random_bytes(24));
  db()->prepare('DELETE FROM mkt_oauth_states WHERE exp < ?')->execute([now()]);
  db()->prepare('INSERT INTO mkt_oauth_states (hash, w, user_id, p, sid_hash, exp) VALUES (?,?,?,?,?,?)')
    ->execute([hash('sha256', $state), (int)$g['ws'], $uid, $p, hash('sha256', $sid), now() + MKT_OAUTH_TTL]);
  return ['ok' => true, 'url' => mkt_oauth_url($p, $c, $state)];
}

// Read-only lookup for the callback dispatch: consumes and changes nothing.
function mkt_member_state_known(string $state): bool {
  if (!preg_match('/^[a-f0-9]{16,128}$/', $state)) return false;
  $st = db()->prepare('SELECT 1 FROM mkt_oauth_states WHERE hash = ?'); $st->execute([hash('sha256', $state)]);
  return (bool)$st->fetchColumn();
}

// Takes the state row (single-use): the row when it was there and this call deleted it, else null.
function mkt_member_take_state(string $state): ?array {
  if (!preg_match('/^[a-f0-9]{16,128}$/', $state)) return null;
  $h = hash('sha256', $state);
  $st = db()->prepare('SELECT * FROM mkt_oauth_states WHERE hash = ?'); $st->execute([$h]); $row = $st->fetch();
  $del = db()->prepare('DELETE FROM mkt_oauth_states WHERE hash = ?'); $del->execute([$h]);
  return $row && $del->rowCount() === 1 ? $row : null;
}

// Logs a connect failure in workspace $w when one was resolved and still exists; never with secrets. The caller resets to workspace 0.
function mkt_member_connect_log(?int $w, string $p, string $code): void {
  if ($w === null) return; // no state row: there is no workspace to log in
  $st = db()->prepare("SELECT 1 FROM mkt_workspaces WHERE id = ? AND status != 'deleted'"); $st->execute([$w]);
  if (!$st->fetchColumn()) return;
  mkt_ws_use($w); mkt_event('connect', 'Connect to ' . ($p === 'meta' ? 'Facebook' : 'YouTube') . " failed: $code");
}

function mkt_member_oauth_callback(string $p, string $code, string $state, string $member_sid_hash): array {
  $out = fn(bool $ok, string $c, string $m) => mkt_oauth_result($ok, $c, $m) + ['member' => true];
  $w = null;
  try {
    $fail = function (string $c, string $m) use (&$w, $p, $out) { mkt_member_connect_log($w, $p, $c); return $out(false, $c, $m); };
    $expired = 'The connect link expired or was already used. Please start again.';
    if ($p !== 'meta' && $p !== 'google') return $out(false, 'bad_state', 'Unknown platform.');
    $row = mkt_member_take_state($state);
    if (!$row) return $fail('bad_state', $expired);
    $w = (int)$row['w']; $uid = (int)$row['user_id'];
    if ($row['p'] !== $p || (int)$row['exp'] < now()) return $fail('bad_state', $expired);
    // the member session the start was made in, still live
    $st = db()->prepare('SELECT user_id FROM sessions WHERE id_hash = ? AND expires > ? AND is_admin = 0'); $st->execute([$member_sid_hash, now()]);
    $sess_uid = $st->fetchColumn();
    if ($member_sid_hash === '' || $sess_uid === false || (int)$sess_uid !== $uid || !hash_equals((string)$row['sid_hash'], $member_sid_hash)) return $fail('bad_state', $expired);
    if (mkt_ws_user($w) !== $uid || mkt_member_read_only($uid, $w)) return $fail('read_only', 'This workspace cannot connect accounts right now.');
    $c = mkt_oauth_creds($p);
    if (!$c || $code === '') return $fail('no_credentials', 'App credentials or code missing.');
    mkt_ws_use($w);
    $max = mkt_user_limits($uid)['mkt_max_social'];
    if (!mkt_conn($p)['connected'] && mkt_member_social_used() >= $max) return $fail('limit', mkt_member_social_limit_msg($max));
    try {
      $r = $p === 'meta' ? mkt_meta_connect($c, $code) : mkt_google_connect($c, $code);
    } catch (Throwable $e) {
      mkt_conn_note($p, false, 'connect failed: ' . $e->getMessage());
      return $fail('exchange_failed', 'Could not complete the connection with the provider.');
    }
    if ($r['code'] !== '') {
      mkt_conn_note($p, false, 'connect failed: ' . $r['code']);
      return $fail($r['code'], $r['msg']);
    }
    mkt_conn_note($p, true);
    job_add('social_import', ['platform' => $p]);
    return $out(true, '', 'Connected.');
  } finally { mkt_ws_use(0); }
}

// The member's browser comes back here (via mkt_oauth_callback_route) when the state is a member state.
function mkt_member_oauth_callback_route(string $p) {
  $q = fn(string $k) => is_string($_GET[$k] ?? null) && strlen($_GET[$k]) <= 2000 ? $_GET[$k] : '';
  if ($q('error') !== '') {
    $row = mkt_member_take_state($q('state'));
    try { mkt_member_connect_log($row ? (int)$row['w'] : null, $p, 'denied'); } finally { mkt_ws_use(0); }
    return mkt_redirect(MKT_MEMBER_CONNECT_REDIRECT . 'connect_error=denied');
  }
  $sid = cookie_get(SESSION_COOKIE);
  $r = mkt_member_oauth_callback($p, $q('code'), $q('state'), $sid ? hash('sha256', $sid) : '');
  return mkt_redirect(MKT_MEMBER_CONNECT_REDIRECT . ($r['ok'] ? 'connected=' . $p : 'connect_error=' . $r['code']));
}

// GET connections: per platform state, details and limits. Never a token, and never ids.fb_user_id.
function mkt_member_connections(array $g): array {
  $uid = (int)$g['user']['id'];
  $limit = ['used' => mkt_member_social_used(), 'max' => mkt_user_limits($uid)['mkt_max_social']];
  $out = ['ok' => true];
  foreach (['meta', 'google'] as $p) {
    $c = mkt_conn($p); $ids = $c['ids'];
    $granted = array_values(array_filter(is_array($ids['granted'] ?? null) ? $ids['granted'] : [], 'is_string'));
    $x = ['connected' => $c['connected'], 'label' => $c['label'], 'picture' => mkt_conn_picture($ids['picture'] ?? null), 'expires_at' => (int)($ids['expires_at'] ?? 0),
      'last_ok' => $c['last_ok'], 'last_error' => $c['last_error'], 'granted' => $granted, 'missing' => array_values(array_diff(MKT_REQUIRED_SCOPES[$p], $granted))];
    if ($p === 'meta') {
      $x['pages'] = array_values(array_map(fn($pg) => ['id' => (string)($pg['id'] ?? ''), 'name' => (string)($pg['name'] ?? '')], array_filter(is_array($ids['pages'] ?? null) ? $ids['pages'] : [], 'is_array')));
      $x['page_id'] = (string)($ids['page_id'] ?? '');
    }
    $out[$p] = $x + ['review' => mkt_review_state($p), 'limit' => $limit, 'app_ready' => mkt_oauth_creds($p) !== null];
  }
  return $out;
}

function mkt_member_disconnect(array $g): array {
  $p = mkt_member_platform();
  mkt_conn_clear($p);
  if ($p === 'meta') mkt_meta_users_forget((int)$g['ws']);
  return ['ok' => true];
}

function mkt_member_meta_page(array $g): array {
  $id = body()['page_id'] ?? '';
  if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) json_out(['ok' => false, 'msg' => 'Page choice looks wrong.'], 422);
  $r = mkt_meta_choose_page($id);
  if ($r['ok']) mkt_setting_set('meta_page_choice', $id); // kept for a later reconnect
  return $r;
}
