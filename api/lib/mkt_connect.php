<?php
// Connection state for Meta (Facebook/Instagram) and Google (YouTube). State is JSON in setting conn:<p> with no secrets;
// tokens live in encrypted secrets. OAuth itself comes later.

const MKT_CONN_SECRETS = ['meta' => ['meta_page_token', 'meta_user_token'], 'google' => ['google_refresh_token']];

function mkt_conn_check(string $p): void {
  if (!isset(MKT_CONN_SECRETS[$p])) throw new InvalidArgumentException('unknown platform');
}
function mkt_conn_raw(string $p): array {
  mkt_conn_check($p);
  $d = json_decode((string)mkt_setting("conn:$p", ''), true);
  return is_array($d) ? $d : [];
}
function mkt_conn(string $p): array {
  $d = mkt_conn_raw($p);
  return ['connected' => !empty($d['connected']), 'label' => (string)($d['label'] ?? ''), 'last_ok' => (int)($d['last_ok'] ?? 0),
    'last_error' => (string)($d['last_error'] ?? ''), 'ids' => is_array($d['ids'] ?? null) ? $d['ids'] : []];
}
function mkt_conn_set(string $p, array $ids, string $label): void {
  $d = mkt_conn_raw($p);
  $d['connected'] = true; $d['ids'] = $ids; $d['label'] = $label; $d['last_error'] = '';
  mkt_setting_set("conn:$p", json_encode($d));
}
function mkt_conn_clear(string $p): void {
  mkt_conn_check($p);
  mkt_setting_set("conn:$p", json_encode(['connected' => false]));
  foreach (MKT_CONN_SECRETS[$p] as $k) mkt_setting_set('secret:' . $k, '');
}
function mkt_conn_note(string $p, bool $ok, string $err = ''): void {
  $d = mkt_conn_raw($p);
  if ($ok) { $d['last_ok'] = now(); $d['last_error'] = ''; }
  else $d['last_error'] = substr(mkt_redact($err), 0, 300);
  mkt_setting_set("conn:$p", json_encode($d));
}

// ---------- OAuth connect (web side) ----------
const MKT_OAUTH_TTL = 600;
const MKT_OAUTH_BASE = 'https://thesunny.in/api/mkt/oauth/';
const MKT_META_SCOPES = 'pages_show_list,pages_read_engagement,pages_manage_posts,instagram_basic,instagram_content_publish,business_management';
const MKT_GOOGLE_SCOPES = 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly';
// The same scopes as lists, for the connections reply (granted vs missing). Keep in step with the two strings above.
const MKT_REQUIRED_SCOPES = [
  'meta' => ['pages_show_list', 'pages_read_engagement', 'pages_manage_posts', 'instagram_basic', 'instagram_content_publish', 'business_management'],
  'google' => ['https://www.googleapis.com/auth/youtube.upload', 'https://www.googleapis.com/auth/youtube.readonly']];

// Meta scopes asked for at connect (owner and members); the insight scopes only once the platform knob mkt_meta_insight_scopes is 1.
function mkt_meta_scopes(): string {
  return MKT_META_SCOPES . ((string)mkt_pf('mkt_meta_insight_scopes', '0') === '1' ? ',read_insights,instagram_manage_insights' : '');
}

// 302 to $url and stop. In tests it returns a marker instead, so route handlers can hand it back.
function mkt_redirect(string $url) {
  if (!empty($GLOBALS['TS_TEST'])) return ['_redirect' => $url];
  http_response_code(302);
  header('Location: ' . $url);
  header('Cache-Control: no-store');
  exit;
}
function mkt_graph_version(): string {
  $v = (string)mkt_pf('graph_version', 'v24.0');
  return preg_match('/^v\d{1,2}\.\d$/', $v) ? $v : 'v24.0';
}
function mkt_oauth_sid_hash(): string {
  $sid = cookie_get('ts_admin');
  return $sid ? hash('sha256', $sid) : '';
}
function mkt_oauth_creds(string $p): ?array {
  if ($p === 'meta') { $id = (string)mkt_pf('meta_app_id', ''); $secret = mkt_platform_secret_isset('meta_app_secret') ? mkt_platform_secret('meta_app_secret') : ''; }
  elseif ($p === 'google') { $id = (string)mkt_pf('google_client_id', ''); $secret = mkt_platform_secret_isset('google_client_secret') ? mkt_platform_secret('google_client_secret') : ''; }
  else return null;
  return $id !== '' && $secret !== '' ? ['id' => $id, 'secret' => $secret] : null;
}
function mkt_oauth_start(string $p): array {
  if ($p !== 'meta' && $p !== 'google') return mkt_admin_fail('Unknown platform.');
  $c = mkt_oauth_creds($p);
  if (!$c) return mkt_admin_fail($p === 'meta' ? 'Save the Meta App ID and App Secret first.' : 'Save the Google Client ID and Client Secret first.');
  $sid_hash = mkt_oauth_sid_hash();
  if ($sid_hash === '') return mkt_admin_fail('Admin login needed.');
  $db = mkt_db();
  $db->prepare("DELETE FROM settings WHERE key LIKE 'oauth_state:%' AND CAST(json_extract(value, '$.exp') AS INTEGER) < ?")->execute([now()]);
  $state = bin2hex(random_bytes(24));
  mkt_setting_set('oauth_state:' . hash('sha256', $state), json_encode(['p' => $p, 'sid_hash' => $sid_hash, 'exp' => now() + MKT_OAUTH_TTL]));
  return ['ok' => true, 'url' => mkt_oauth_url($p, $c, $state)];
}
// The provider consent URL; owner and members share the one callback per platform.
function mkt_oauth_url(string $p, array $c, string $state): string {
  $redirect = MKT_OAUTH_BASE . $p . '/callback';
  if ($p === 'meta') return 'https://www.facebook.com/' . mkt_graph_version() . '/dialog/oauth?' . http_build_query(['client_id' => $c['id'], 'redirect_uri' => $redirect,
    'state' => $state, 'scope' => mkt_meta_scopes(), 'response_type' => 'code'], '', '&', PHP_QUERY_RFC3986);
  return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(['client_id' => $c['id'], 'redirect_uri' => $redirect, 'response_type' => 'code',
    'scope' => MKT_GOOGLE_SCOPES, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state], '', '&', PHP_QUERY_RFC3986);
}

// Single-use state check. Never makes an HTTP call. Returns '' when fine, else a short code.
function mkt_oauth_take_state(string $p, string $state, string $sid_hash): string {
  if (!preg_match('/^[a-f0-9]{16,128}$/', $state)) return 'bad_state';
  $key = 'oauth_state:' . hash('sha256', $state);
  $d = json_decode((string)mkt_setting($key, ''), true);
  $del = mkt_db()->prepare('DELETE FROM settings WHERE key = ?'); $del->execute([$key]);
  if (!is_array($d) || $del->rowCount() !== 1) return 'bad_state';
  if (($d['p'] ?? '') !== $p || $sid_hash === '' || !hash_equals((string)($d['sid_hash'] ?? ''), $sid_hash) || (int)($d['exp'] ?? 0) < now()) return 'bad_state';
  return '';
}
function mkt_oauth_result(bool $ok, string $code, string $msg): array { return ['ok' => $ok, 'code' => $code, 'msg' => $msg]; }

function mkt_oauth_callback(string $p, string $code, string $state, string $sid_hash): array {
  if ($p !== 'meta' && $p !== 'google') return mkt_oauth_result(false, 'bad_state', 'Unknown platform.');
  $bad = mkt_oauth_take_state($p, $state, $sid_hash);
  if ($bad !== '') return mkt_oauth_result(false, $bad, 'The connect link expired or was already used. Please start again.');
  $c = mkt_oauth_creds($p);
  if (!$c || $code === '') return mkt_oauth_result(false, 'no_credentials', 'App credentials or code missing.');
  try {
    $r = $p === 'meta' ? mkt_meta_connect($c, $code) : mkt_google_connect($c, $code);
  } catch (Throwable $e) {
    mkt_conn_note($p, false, 'connect failed: ' . $e->getMessage());
    return mkt_oauth_result(false, 'exchange_failed', 'Could not complete the connection with the provider.');
  }
  if ($r['code'] !== '') {
    mkt_conn_note($p, false, 'connect failed: ' . $r['code']);
    return mkt_oauth_result(false, $r['code'], $r['msg']);
  }
  mkt_conn_note($p, true);
  job_add('social_import', ['platform' => $p]);
  return mkt_oauth_result(true, '', 'Connected.');
}
function mkt_oauth_json(array $r): ?array { return ($r['status'] ?? 0) >= 200 && ($r['status'] ?? 0) < 300 && is_array($r['json'] ?? null) ? $r['json'] : null; }
function mkt_oauth_fail(string $code, string $msg): array { return ['code' => $code, 'msg' => $msg]; }

function mkt_meta_connect(array $c, string $code): array {
  $g = 'https://graph.facebook.com/' . mkt_graph_version();
  $form = ['Content-Type: application/x-www-form-urlencoded'];
  $t1 = mkt_oauth_json(mkt_http('POST', "$g/oauth/access_token", $form, ['client_id' => $c['id'], 'client_secret' => $c['secret'],
    'redirect_uri' => MKT_OAUTH_BASE . 'meta/callback', 'code' => $code], 30));
  if (!$t1 || empty($t1['access_token'])) return mkt_oauth_fail('exchange_failed', 'Facebook did not accept the login.');
  $t2 = mkt_oauth_json(mkt_http('POST', "$g/oauth/access_token", $form, ['grant_type' => 'fb_exchange_token', 'client_id' => $c['id'],
    'client_secret' => $c['secret'], 'fb_exchange_token' => $t1['access_token']], 30));
  if (!$t2 || empty($t2['access_token'])) return mkt_oauth_fail('exchange_failed', 'Facebook did not give a long-lived token.');
  $user = (string)$t2['access_token'];
  $a = mkt_meta_accounts($user);
  if (!$a) return mkt_oauth_fail('exchange_failed', 'Could not read your Facebook Pages.');
  if (!$a['pages']) return mkt_oauth_fail('no_pages', 'No Facebook Page found on this account.');
  $in = $t2['expires_in'] ?? null;
  $det = ['expires_at' => (is_int($in) || (is_string($in) && ctype_digit($in))) && (int)$in > 0 ? now() + (int)$in : 0] + mkt_meta_details($user);
  mkt_meta_store($user, $a['pages'], (string)mkt_setting('meta_page_choice', ''), $det);
  if ($det['fb_user_id'] !== '') { // one Meta connection per workspace: a reconnect with another Facebook account replaces the old row
    db()->prepare('DELETE FROM mkt_meta_users WHERE w = ? AND fb_user_id != ?')->execute([mkt_ws_current(), $det['fb_user_id']]);
    db()->prepare('INSERT OR IGNORE INTO mkt_meta_users (fb_user_id, w) VALUES (?, ?)')->execute([$det['fb_user_id'], mkt_ws_current()]);
  }
  return ['code' => '', 'msg' => ''];
}
// Granted permissions and the Facebook user id, read with the user token. A failed call leaves that detail empty.
function mkt_meta_details(string $user_token): array {
  $g = 'https://graph.facebook.com/' . mkt_graph_version(); $auth = ['Authorization: Bearer ' . $user_token];
  $granted = []; $fb = '';
  try {
    $r = mkt_oauth_json(mkt_http('GET', "$g/me/permissions", $auth, null, 30));
    foreach ((array)($r['data'] ?? []) as $x)
      if (is_array($x) && ($x['status'] ?? '') === 'granted' && is_string($x['permission'] ?? null) && preg_match('/^[a-z_]{1,64}$/', $x['permission'])) $granted[] = $x['permission'];
  } catch (Throwable $e) { $granted = []; }
  try {
    $r = mkt_oauth_json(mkt_http('GET', "$g/me?fields=id", $auth, null, 30));
    $id = $r['id'] ?? null;
    if (is_string($id) && preg_match('/^\d{1,32}$/', $id)) $fb = $id;
  } catch (Throwable $e) { $fb = ''; }
  return ['granted' => $granted, 'fb_user_id' => $fb];
}
// An https picture URL from a provider, else ''.
function mkt_conn_picture($u): string { return is_string($u) && strlen($u) <= 2000 && str_starts_with($u, 'https://') ? $u : ''; }
function mkt_meta_accounts(string $user_token): ?array {
  $url = 'https://graph.facebook.com/' . mkt_graph_version() . '/me/accounts?' . http_build_query(['fields' => 'id,name,access_token,picture{url},instagram_business_account{id,username}', 'limit' => 100]);
  $pages = [];
  for ($n = 0; $url !== '' && $n < 10; $n++) {
    $r = mkt_oauth_json(mkt_http('GET', $url, ['Authorization: Bearer ' . $user_token], null, 30));
    if ($r === null || !is_array($r['data'] ?? null)) return $n === 0 ? null : ['pages' => $pages];
    foreach ($r['data'] as $x) if (is_array($x) && !empty($x['id']) && !empty($x['access_token'])) $pages[] = $x;
    $next = $r['paging']['next'] ?? '';
    $url = is_string($next) && str_starts_with($next, 'https://graph.facebook.com/') ? $next : ''; // never send the token elsewhere
  }
  return ['pages' => $pages];
}
// Use the chosen Page (setting meta_page_choice) if it is in the list, else the first.
// $det: expires_at / granted / fb_user_id from a fresh connect; null (a Page switch) keeps the stored ones. Empty details are not stored.
function mkt_meta_store(string $user_token, array $pages, string $choice, ?array $det = null): void {
  $pick = $pages[0];
  foreach ($pages as $pg) if ($choice !== '' && (string)$pg['id'] === $choice) { $pick = $pg; break; }
  $ids = ['page_id' => (string)$pick['id'], 'page_name' => (string)($pick['name'] ?? '')];
  $ig = $pick['instagram_business_account'] ?? null;
  if (is_array($ig) && !empty($ig['id'])) { $ids['ig_id'] = (string)$ig['id']; if (!empty($ig['username'])) $ids['ig_username'] = (string)$ig['username']; }
  $ids['pages'] = array_map(fn($x) => ['id' => (string)$x['id'], 'name' => (string)($x['name'] ?? '')], $pages);
  $pic = mkt_conn_picture($pick['picture']['data']['url'] ?? null);
  if ($pic !== '') $ids['picture'] = $pic;
  if ($det === null) { $old = mkt_conn('meta')['ids']; $det = ['expires_at' => $old['expires_at'] ?? 0, 'granted' => $old['granted'] ?? [], 'fb_user_id' => $old['fb_user_id'] ?? '']; }
  if ((int)$det['expires_at'] > 0) $ids['expires_at'] = (int)$det['expires_at'];
  if (is_array($det['granted']) && $det['granted']) $ids['granted'] = array_values($det['granted']);
  if ((string)$det['fb_user_id'] !== '') $ids['fb_user_id'] = (string)$det['fb_user_id'];
  mkt_secret_set('meta_page_token', (string)$pick['access_token']);
  mkt_secret_set('meta_user_token', $user_token);
  mkt_conn_set('meta', $ids, $ids['page_name'] . (isset($ids['ig_username']) ? ' / @' . $ids['ig_username'] : ''));
}
// Dashboard dropdown: switch to another Page of the connected account using the stored user token.
function mkt_meta_choose_page(string $page_id): array {
  if (!mkt_conn('meta')['connected'] || !mkt_secret_isset('meta_user_token')) return mkt_admin_fail('Connect Facebook first.');
  try { $a = mkt_meta_accounts(mkt_secret_get('meta_user_token')); } catch (Throwable $e) { $a = null; }
  if (!$a) return mkt_admin_fail('Could not read your Facebook Pages. Reconnect Facebook.');
  foreach ($a['pages'] as $pg) if ((string)$pg['id'] === $page_id) { mkt_meta_store(mkt_secret_get('meta_user_token'), $a['pages'], $page_id); return ['ok' => true]; }
  return mkt_admin_fail('That Page is not on the connected account.');
}

function mkt_google_connect(array $c, string $code): array {
  $t = mkt_oauth_json(mkt_http('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], ['code' => $code,
    'client_id' => $c['id'], 'client_secret' => $c['secret'], 'redirect_uri' => MKT_OAUTH_BASE . 'google/callback', 'grant_type' => 'authorization_code'], 30));
  if (!$t || empty($t['access_token'])) return mkt_oauth_fail('exchange_failed', 'Google did not accept the login.');
  if (empty($t['refresh_token'])) return mkt_oauth_fail('no_refresh_token', "Google did not return a refresh token: remove the app's access in your Google account and connect again");
  $ch = mkt_oauth_json(mkt_http('GET', 'https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true', ['Authorization: Bearer ' . $t['access_token']], null, 30));
  $it = $ch['items'][0] ?? null;
  if (!is_array($it) || empty($it['id'])) return mkt_oauth_fail('no_channel', 'No YouTube channel found on this Google account.');
  $title = (string)($it['snippet']['title'] ?? '');
  $ids = ['channel_id' => (string)$it['id'], 'channel_title' => $title];
  // details: picture and granted scopes when the provider sent them; a Google refresh token does not expire (expires_at 0, not stored)
  $pic = mkt_conn_picture($it['snippet']['thumbnails']['default']['url'] ?? null);
  if ($pic !== '') $ids['picture'] = $pic;
  $granted = is_string($t['scope'] ?? null) ? array_values(array_filter(explode(' ', $t['scope']), fn($x) => $x !== '')) : [];
  if ($granted) $ids['granted'] = $granted;
  mkt_secret_set('google_refresh_token', (string)$t['refresh_token']);
  mkt_conn_set('google', $ids, $title);
  return ['code' => '', 'msg' => ''];
}

function mkt_connections(): array {
  return ['ok' => true, 'meta' => mkt_conn('meta'), 'google' => mkt_conn('google'),
    'app_set' => ['meta' => mkt_oauth_creds('meta') !== null, 'google' => mkt_oauth_creds('google') !== null],
    'meta_app_id' => (string)mkt_pf('meta_app_id', ''), 'google_client_id' => (string)mkt_pf('google_client_id', '')];
}
function mkt_connection_save(array $in): array {
  $ok = fn($v) => is_string($v) && preg_match('/^[\x21-\x7E]{6,300}$/', $v);
  $w = []; $secrets = [];
  foreach (['meta_app_id', 'google_client_id'] as $k) if (array_key_exists($k, $in)) {
    if (!$ok($in[$k])) return mkt_admin_fail(str_replace('_', ' ', $k) . ' looks wrong.');
    $w[$k] = $in[$k];
  }
  foreach (['meta_app_secret', 'google_client_secret'] as $k) if (isset($in[$k]) && $in[$k] !== '') {
    if (!$ok($in[$k])) return mkt_admin_fail(str_replace('_', ' ', $k) . ' looks wrong.');
    $secrets[$k] = $in[$k];
  }
  $choice = null;
  if (array_key_exists('meta_page_choice', $in)) {
    if (!is_string($in['meta_page_choice']) || !preg_match('/^[A-Za-z0-9_-]{0,40}$/', $in['meta_page_choice'])) return mkt_admin_fail('Page choice looks wrong.');
    $choice = $in['meta_page_choice'];
  }
  if ($secrets) { try { mkt_key(); } catch (RuntimeException $e) { return mkt_admin_fail('The server key file is missing, so secrets cannot be stored yet.'); } }
  foreach ($w as $k => $v) mkt_setting_set($k, $v);
  foreach ($secrets as $k => $v) mkt_secret_set($k, $v);
  if ($choice !== null) {
    mkt_setting_set('meta_page_choice', $choice);
    if ($choice !== '' && mkt_conn('meta')['connected']) { $r = mkt_meta_choose_page($choice); if (!$r['ok']) return $r; }
  }
  return ['ok' => true];
}
function mkt_disconnect(string $p): array {
  if ($p !== 'meta' && $p !== 'google') return mkt_admin_fail('Unknown platform.');
  mkt_conn_clear($p);
  if ($p === 'meta') mkt_meta_users_forget(mkt_ws_current());
  return ['ok' => true];
}
function mkt_meta_users_forget(int $w): void { db()->prepare('DELETE FROM mkt_meta_users WHERE w = ?')->execute([$w]); }
const MKT_LOGIN_REDIRECT = '/marketing-agent/#settings?connect_error=login';
function mkt_oauth_start_route(string $p) {
  if (!current_admin()) return mkt_redirect(MKT_LOGIN_REDIRECT);
  $r = mkt_oauth_start($p);
  return mkt_redirect($r['ok'] ? $r['url'] : '/marketing-agent/#settings?connect_error=no_credentials');
}
// The provider sends the browser here from another site, and the Strict admin cookie is not sent on that first hit.
// So: no session on the first hit -> a tiny page that navigates to the same URL (+hop=1) from our own origin, which carries the cookie.
// A state found in the app table mkt_oauth_states belongs to a member and takes the member path; any other state runs the owner path.
function mkt_oauth_callback_route(string $p) {
  if (mkt_member_state_known(is_string($_GET['state'] ?? null) ? $_GET['state'] : '')) return mkt_member_oauth_callback_route($p);
  if (!current_admin()) {
    if (empty($_GET['hop']) && cookie_get('ts_admin') === null) {
      $q = ['hop' => '1'];
      foreach (['code', 'state', 'error'] as $k) if (isset($_GET[$k]) && is_string($_GET[$k]) && strlen($_GET[$k]) <= 2000) $q[$k] = $_GET[$k];
      $u = htmlspecialchars('/api/mkt/oauth/' . $p . '/callback?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986), ENT_QUOTES);
      text_out('<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer"><meta http-equiv="refresh" content="0;url=' . $u . '"><title>Connecting</title><p>Connecting...</p>',
        'text/html; charset=utf-8', ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'"]);
    }
    return mkt_redirect(MKT_LOGIN_REDIRECT);
  }
  if (!empty($_GET['error'])) return mkt_redirect('/marketing-agent/#settings?connect_error=denied');
  $r = mkt_oauth_callback($p, (string)($_GET['code'] ?? ''), (string)($_GET['state'] ?? ''), mkt_oauth_sid_hash());
  return mkt_redirect('/marketing-agent/#settings?' . ($r['ok'] ? 'connected=' . $p : 'connect_error=' . $r['code']));
}
