<?php
// Member logged in with a real session (so sso_open can bind the grant to it); returns [user, csrf].
function sso_login(array $f = []): array {
  $u = mkuser($f); $csrf = session_start_for((int)$u['id']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']]; return [$u, $csrf];
}
function sso_grant(): array { return db()->query('SELECT * FROM sso_grants ORDER BY id DESC LIMIT 1')->fetch(); }

function test_tenant_ensure_creates_once_with_db_name() {
  $u = mkuser(); $a = tenant_ensure((int)$u['id'], 'gst-bill'); $b = tenant_ensure((int)$u['id'], 'gst-bill');
  assert_eq($a['id'], $b['id']); assert_eq('t' . $a['id'] . '_gst', $a['db_name']); assert_eq('pending', $a['status']);
  assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM tenants')->fetchColumn());
  $o = mkuser(); assert_true(tenant_ensure((int)$o['id'], 'gst-bill')['id'] !== $a['id'], 'second user gets own tenant');
}
function test_open_returns_app_url_with_token() {
  [$u] = sso_login(); $r = call('sso_open', $u, 'gst-bill', '');
  assert_eq(true, $r['ok']); assert_true(str_starts_with($r['url'], 'https://gst.thesunny.in/sso.php?t='), $r['url']);
  $tok = substr($r['url'], strlen('https://gst.thesunny.in/sso.php?t='));
  assert_true((bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $tok), 'token format');
  $g = sso_grant(); assert_eq(hash('sha256', $tok), $g['token_hash']);
  assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM sso_grants WHERE token_hash = '$tok'")->fetchColumn());
  assert_eq(now() + 60, (int)$g['expires']); assert_eq((int)$u['id'], (int)$g['user_id']); assert_eq('gst-bill', $g['project_slug']);
  assert_eq((int)tenant_ensure((int)$u['id'], 'gst-bill')['id'], (int)$g['tenant_id']); assert_eq(0, (int)$g['read_only']);
  assert_eq(current_session()['id_hash'], $g['session_hash']); assert_eq(null, $g['used_at']);
}
function test_open_url_base_env_override() {
  putenv('TS_SSO_HOST_GST=http://127.0.0.1:8095/');
  try { [$u] = sso_login(); $r = sso_open($u, 'gst-bill', ''); } finally { putenv('TS_SSO_HOST_GST'); }
  assert_true(str_starts_with($r['url'], 'http://127.0.0.1:8095/sso.php?t='), $r['url']);
}
function test_open_refuses_revoked_and_unknown_slug() {
  [$u] = sso_login(); sub_revoke((int)$u['id'], 'gst-bill');
  assert_eq(false, sso_open($u, 'gst-bill', '')['ok']); assert_eq(false, sso_open($u, 'pc-remote', '')['ok']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM sso_grants')->fetchColumn());
}
function test_open_expired_is_allowed() {
  [$u] = sso_login(['trial_ends' => now() - 5]); $r = sso_open($u, 'gst-bill', ''); assert_eq(true, $r['ok']);
  assert_eq(1, (int)sso_grant()['read_only']);
}
function test_open_project_mode_needs_activation() {
  setting_set('trial_mode', 'project'); [$u] = sso_login();
  $r = sso_open($u, 'gst-bill', ''); assert_eq(false, $r['ok']); assert_eq('Please activate this project first.', $r['msg']);
}
function test_open_next_only_export_or_empty() {
  [$u] = sso_login(); sso_open($u, 'gst-bill', '../evil'); assert_eq('', sso_grant()['next']);
  sso_open($u, 'gst-bill', 'export'); assert_eq('export', sso_grant()['next']);
}
function test_project_activate_creates_tenant() {
  setting_set('trial_mode', 'project'); $u = mkuser();
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM tenants')->fetchColumn());
  project_activate($u, 'gst-bill'); assert_eq(1, (int)db()->query("SELECT COUNT(*) FROM tenants WHERE project_slug = 'gst-bill'")->fetchColumn());
  project_activate($u, 'pc-remote'); assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM tenants')->fetchColumn(), 'no tenant for non-SSO app');
}
function test_open_writes_audit() {
  [$u] = sso_login(); sso_open($u, 'gst-bill', '');
  assert_eq([['user:' . $u['id'], 'sso-grant', 'gst-bill']], db()->query('SELECT actor, action, target FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_NUM));
}
function test_open_delete_requested_refused() {
  [$u] = sso_login(); $t = tenant_ensure((int)$u['id'], 'gst-bill');
  db()->prepare("UPDATE tenants SET status = 'delete_requested' WHERE id = ?")->execute([$t['id']]);
  $r = sso_open($u, 'gst-bill', ''); assert_eq(false, $r['ok']); assert_eq('This workspace is being deleted. Please contact support.', $r['msg']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM sso_grants')->fetchColumn());
}
function test_open_route_needs_csrf_and_login() {
  $GLOBALS['TS_COOKIE_IN'] = []; $GLOBALS['TS_BODY'] = ['slug' => 'gst-bill'];
  assert_eq(401, call('route', 'POST', '/api/open')['_status']);
  [$u, $csrf] = sso_login(); assert_eq(403, call('route', 'POST', '/api/open')['_status'], 'no csrf');
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => $csrf]; $r = call('route', 'POST', '/api/open'); assert_eq(true, $r['ok']);
}

function test_hrms_tenant_db_name() {
  $u = mkuser(); $h = tenant_ensure((int)$u['id'], 'hrms'); $g = tenant_ensure((int)$u['id'], 'gst-bill');
  assert_eq('t' . $h['id'] . '_hr', $h['db_name']); assert_true($h['id'] !== $g['id'], 'separate rows'); assert_eq('t' . $g['id'] . '_gst', $g['db_name']);
}
function test_open_hrms_url() {
  [$u] = sso_login(); $r = sso_open($u, 'hrms', '');
  assert_eq(true, $r['ok']); assert_true(str_starts_with($r['url'], 'https://hr.thesunny.in/sso?t='), $r['url']);
  assert_eq('hrms', sso_grant()['project_slug']);
  putenv('TS_SSO_HOST_HR=http://127.0.0.1:8096/');
  try { $r = sso_open($u, 'hrms', ''); } finally { putenv('TS_SSO_HOST_HR'); }
  assert_true(str_starts_with($r['url'], 'http://127.0.0.1:8096/sso?t='), $r['url']);
}
function test_redeem_hrms_key_isolated() {
  $G = 'k-gst-bill-0123456789abcdef0123456789abcdef'; $H = 'k-hrms-0123456789abcdef0123456789abcdefab';
  $d = sso_keys(['gst-bill' => $G, 'hrms' => $H]);
  try {
    [$u] = sso_login(); $r = sso_open($u, 'hrms', ''); $t = substr($r['url'], strpos($r['url'], '?t=') + 3);
    assert_eq(401, sso_post('/api/sso/redeem', ['slug' => 'hrms', 't' => $t, 'n' => sso_n()], $G)['_status'], 'gst key on hrms');
    assert_eq(400, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()], $G)['_status'], 'hrms token on gst-bill');
    $ok = sso_post('/api/sso/redeem', ['slug' => 'hrms', 't' => $t, 'n' => sso_n()], $H); assert_eq(true, $ok['ok']);
    assert_true((bool)preg_match('/^t\d+_hr$/', $ok['tenant']['db']), 'hr db');
    $r2 = sso_open($u, 'gst-bill', ''); $t2 = substr($r2['url'], strpos($r2['url'], '?t=') + 3);
    assert_eq(401, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t2, 'n' => sso_n()], $H)['_status'], 'hrms key on gst-bill');
  } finally { sso_keys_clean($d); }
}

// ---- Task 2: redeem / alive / provisioned (server-to-server, per-app key) ----
function sso_keys(array $slugs = ['gst-bill' => 'k-gst-bill-0123456789abcdef0123456789abcdef']): string {
  $d = sys_get_temp_dir() . '/ts-sso-keys-' . bin2hex(random_bytes(4)); mkdir($d);
  foreach ($slugs as $s => $k) file_put_contents("$d/sso-$s.key", $k . "\n");
  putenv('TS_SSO_KEY_DIR=' . $d); return $d;
}
function sso_keys_clean(string $d): void { foreach (glob("$d/*") ?: [] as $f) unlink($f); @rmdir($d); putenv('TS_SSO_KEY_DIR'); }
// the nonce cookie value the last sso_open gave this "browser" (R7)
function sso_n(): string { return (string)($GLOBALS['TS_COOKIE_OUT']['ts_sso_n'] ?? ''); }
function sso_token(array $u, string $next = ''): string { $r = sso_open($u, 'gst-bill', $next); return substr($r['url'], strpos($r['url'], '?t=') + 3); }
function sso_post(string $path, array $body, ?string $key = 'k-gst-bill-0123456789abcdef0123456789abcdef'): array {
  $GLOBALS['TS_BODY'] = $body; $GLOBALS['TS_HEADERS_IN'] = $key === null ? [] : ['X-SSO-Key' => $key];
  return call('route', 'POST', $path);
}
function with_keys(callable $fn) { $d = sso_keys(); try { $fn(); } finally { sso_keys_clean($d); } }

function test_redeem_once_then_fails() { with_keys(function () {
  [$u] = sso_login(['name' => 'Asha']); db()->prepare('UPDATE users SET mobile = ? WHERE id = ?')->execute(['9876543210', $u['id']]);
  $t = sso_token($u, 'export'); $g = sso_grant();
  $r = sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]);
  assert_eq(true, $r['ok']); assert_eq((int)$g['id'], $r['grant_id']); assert_eq('export', $r['next']); assert_eq(false, $r['read_only']);
  assert_eq(['id' => (int)$u['id'], 'email' => $u['email'], 'name' => 'Asha', 'mobile' => '9876543210'], $r['user']);
  $tn = tenant_ensure((int)$u['id'], 'gst-bill');
  assert_eq(['id' => (int)$tn['id'], 'db' => $tn['db_name'], 'status' => 'pending'], $r['tenant']);
  $r2 = sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]); assert_eq(400, $r2['_status']); assert_eq(false, $r2['ok']);
}); }
function test_redeem_expired_token_fails() { with_keys(function () {
  [$u] = sso_login(); $t = sso_token($u); db()->exec('UPDATE sso_grants SET expires = ' . (now() - 1));
  assert_eq(400, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()])['_status']);
}); }
function test_redeem_wrong_or_missing_key_401() {
  $d = sso_keys(['gst-bill' => 'k-gst-bill-0123456789abcdef0123456789abcdef', 'other' => 'k-other-0123456789abcdef0123456789abcdefab']);
  try {
    [$u] = sso_login(); $t = sso_token($u);
    assert_eq(401, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()], 'k-other-0123456789abcdef0123456789abcdefab')['_status']);
    assert_eq(401, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()], null)['_status']);
    assert_eq(401, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()], 'nope')['_status']);
    assert_eq(null, sso_grant()['used_at'], 'token still unused');
    assert_eq(true, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()])['ok']);
  } finally { sso_keys_clean($d); }
}
function test_sso_key_missing_or_short_503() {
  $d = sso_keys(['gst-bill' => 'short']);
  try {
    assert_eq(503, sso_post('/api/sso/alive', ['slug' => 'gst-bill', 'grant_id' => 1], 'short')['_status']);
    assert_eq(503, sso_post('/api/sso/alive', ['slug' => 'nokeyfile', 'grant_id' => 1], 'x')['_status']);
    assert_eq(false, sso_key_ok('gst-bill'));
  } finally { sso_keys_clean($d); }
}
function test_redeem_slug_must_match_grant() { with_keys(function () {
  [$u] = sso_login(); $t = sso_token($u); db()->exec("UPDATE sso_grants SET project_slug = 'hrms'");
  $r = sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]);
  assert_eq(400, $r['_status']); assert_eq(false, $r['ok']); assert_eq(null, sso_grant()['used_at']);
}); }
function test_redeem_is_atomic() { with_keys(function () {
  [$u] = sso_login(); $t = sso_token($u);
  // Simulate the race: another redeem marks it used after the lookup but before our UPDATE.
  $GLOBALS['TS_SSO_AFTER_LOOKUP'] = fn() => db()->exec('UPDATE sso_grants SET used_at = ' . now());
  try { $r = sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]); } finally { unset($GLOBALS['TS_SSO_AFTER_LOOKUP']); }
  assert_eq(400, $r['_status']); assert_eq(false, $r['ok']);
}); }
function test_redeem_touches_usage() { with_keys(function () {
  [$u] = sso_login(); $t = sso_token($u); db()->exec('DELETE FROM usage');
  sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]);
  assert_eq(1, (int)db()->query("SELECT COUNT(*) FROM usage WHERE user_id = {$u['id']} AND project_slug = 'gst-bill'")->fetchColumn());
}); }
function test_redeem_read_only_for_expired() { with_keys(function () {
  [$u] = sso_login(['trial_ends' => now() - 5]); $t = sso_token($u);
  assert_eq(true, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()])['read_only']);
}); }
function test_alive_false_after_logout_block_revoke() { with_keys(function () {
  [$u] = sso_login(); sso_token($u); $g = sso_grant(); $b = ['slug' => 'gst-bill', 'grant_id' => (int)$g['id']];
  $r = sso_post('/api/sso/alive', $b); assert_eq(true, $r['ok']); assert_eq(true, $r['alive']); assert_eq(false, $r['read_only']);
  db()->exec('UPDATE users SET trial_ends = ' . (now() - 5) . " WHERE id = {$u['id']}");
  $r = sso_post('/api/sso/alive', $b); assert_eq(true, $r['alive']); assert_eq(true, $r['read_only'], 'expired is read-only');
  db()->exec('UPDATE users SET trial_ends = ' . (now() + 86400) . " WHERE id = {$u['id']}");
  sub_revoke((int)$u['id'], 'gst-bill'); assert_eq(false, sso_post('/api/sso/alive', $b)['alive'], 'revoked');
  db()->exec("DELETE FROM subscriptions WHERE user_id = {$u['id']}");
  db()->exec("UPDATE users SET blocked = 1 WHERE id = {$u['id']}"); assert_eq(false, sso_post('/api/sso/alive', $b)['alive'], 'blocked');
  db()->exec("UPDATE users SET blocked = 0 WHERE id = {$u['id']}"); assert_eq(true, sso_post('/api/sso/alive', $b)['alive']);
  db()->exec("UPDATE sessions SET expires = " . (now() - 1)); assert_eq(false, sso_post('/api/sso/alive', $b)['alive'], 'session expired');
  db()->exec("UPDATE sessions SET expires = " . (now() + 999)); assert_eq(true, sso_post('/api/sso/alive', $b)['alive']);
  db()->exec('DELETE FROM sessions'); assert_eq(false, sso_post('/api/sso/alive', $b)['alive'], 'logged out');
}); }
function test_alive_project_mode_not_activated_false() { with_keys(function () {
  [$u] = sso_login(); sso_token($u); $g = sso_grant(); setting_set('trial_mode', 'project');
  assert_eq(false, sso_post('/api/sso/alive', ['slug' => 'gst-bill', 'grant_id' => (int)$g['id']])['alive']);
}); }
function test_alive_unknown_grant_or_wrong_slug_false() { with_keys(function () {
  [$u] = sso_login(); sso_token($u); $g = sso_grant();
  assert_eq(false, sso_post('/api/sso/alive', ['slug' => 'gst-bill', 'grant_id' => 99999])['alive']);
  db()->exec("UPDATE sso_grants SET project_slug = 'hrms'");
  assert_eq(false, sso_post('/api/sso/alive', ['slug' => 'gst-bill', 'grant_id' => (int)$g['id']])['alive']);
}); }
function test_provisioned_sets_status_and_error() { with_keys(function () {
  [$u] = sso_login(); $t = tenant_ensure((int)$u['id'], 'gst-bill');
  assert_eq(true, sso_post('/api/sso/provisioned', ['slug' => 'gst-bill', 'tenant_id' => (int)$t['id'], 'ok' => true, 'error' => ''])['ok']);
  $row = db()->query("SELECT * FROM tenants WHERE id = {$t['id']}")->fetch(); assert_eq('ready', $row['status']); assert_eq(now(), (int)$row['ready_at']); assert_eq(null, $row['error']);
  sso_post('/api/sso/provisioned', ['slug' => 'gst-bill', 'tenant_id' => (int)$t['id'], 'ok' => false, 'error' => str_repeat('e', 700)]);
  $row = db()->query("SELECT * FROM tenants WHERE id = {$t['id']}")->fetch(); assert_eq('failed', $row['status']); assert_eq(500, strlen($row['error']));
  assert_eq(404, sso_post('/api/sso/provisioned', ['slug' => 'gst-bill', 'tenant_id' => 9999, 'ok' => true])['_status']);
  db()->exec("UPDATE tenants SET project_slug = 'hrms'");
  assert_eq(404, sso_post('/api/sso/provisioned', ['slug' => 'gst-bill', 'tenant_id' => (int)$t['id'], 'ok' => true])['_status']);
}); }
function test_provisioned_does_not_revive_delete_requested() { with_keys(function () {
  [$u] = sso_login(); $t = tenant_ensure((int)$u['id'], 'gst-bill'); db()->exec("UPDATE tenants SET status = 'delete_requested'");
  sso_post('/api/sso/provisioned', ['slug' => 'gst-bill', 'tenant_id' => (int)$t['id'], 'ok' => true]);
  assert_eq('delete_requested', db()->query("SELECT status FROM tenants WHERE id = {$t['id']}")->fetchColumn());
}); }

// ---- Task 4: me() exposes app_host, sso and tenant_status (read only) ----
function test_me_lists_app_host_and_tenant_status() {
  [$u] = sso_login();
  $row = fn() => array_values(array_filter(call('me')['projects'], fn($p) => $p['slug'] === 'gst-bill'))[0];
  $p = $row(); assert_eq(false, $p['sso'], 'no app_host yet: demo-only card'); assert_eq(null, $p['tenant_status']); assert_eq('', (string)$p['app_host']);
  db()->exec("UPDATE projects SET app_host = 'gst.thesunny.in' WHERE slug = 'gst-bill'");
  $p = $row(); assert_eq(true, $p['sso']); assert_eq('gst.thesunny.in', $p['app_host']); assert_eq(null, $p['tenant_status']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM tenants')->fetchColumn(), 'me() must not create tenant rows');
  tenant_ensure((int)$u['id'], 'gst-bill'); assert_eq('pending', $row()['tenant_status']);
  db()->exec("UPDATE tenants SET status = 'ready'"); assert_eq('ready', $row()['tenant_status']);
  $t = array_values(array_filter(call('me')['projects'], fn($p) => $p['slug'] === 'pc-remote'))[0];
  assert_eq(false, $t['sso']); assert_eq(null, $t['tenant_status']);
}

// ---- R7: the token is bound to the browser that clicked Open (nonce cookie ts_sso_n) ----
function test_open_sets_nonce_cookie_and_stores_only_hash() {
  [$u] = sso_login(); $r = sso_open($u, 'gst-bill', ''); assert_eq(true, $r['ok']);
  $n = sso_n(); assert_true((bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $n), 'nonce is 32 random bytes, base64url');
  $g = sso_grant(); assert_eq(hash('sha256', $n), $g['nonce_hash']);
  foreach ($g as $col => $v) assert_true($v === null || strpos((string)$v, $n) === false, "raw nonce not stored ($col)");
  $o = $GLOBALS['TS_COOKIE_OPT']['ts_sso_n'];
  assert_eq(['path' => '/', 'httponly' => true, 'samesite' => 'Lax'], ['path' => $o['path'], 'httponly' => $o['httponly'], 'samesite' => $o['samesite']]);
  assert_true(abs($o['expires'] - time() - 120) <= 2, 'Max-Age 120');
  sso_open($u, 'gst-bill', ''); assert_true(sso_n() !== $n, 'a new nonce for every Open');
}
function test_nonce_cookie_domain_and_secure() {
  foreach (['thesunny.in', 'THESUNNY.IN', 'www.thesunny.in', 'gst.thesunny.in:443'] as $h) assert_eq('thesunny.in', sso_nonce_cookie_opts($h, true)['domain'] ?? null, $h);
  foreach (['127.0.0.1:8090', 'localhost', 'evilthesunny.in', 'thesunny.in.evil.com', ''] as $h) assert_true(!isset(sso_nonce_cookie_opts($h, false)['domain']), "host-only for $h");
  assert_eq(true, sso_nonce_cookie_opts('thesunny.in', true)['secure']); assert_eq(false, sso_nonce_cookie_opts('127.0.0.1', false)['secure']);
}
function test_redeem_with_correct_nonce_succeeds() { with_keys(function () {
  [$u] = sso_login(); $t = sso_token($u);
  $r = sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]);
  assert_eq(true, $r['ok']); assert_true(sso_grant()['used_at'] !== null, 'token used');
}); }
function test_redeem_wrong_or_missing_nonce_fails_and_token_stays_unused() { with_keys(function () {
  [$u] = sso_login(); $t = sso_token($u); $n = sso_n();
  sso_open($u, 'gst-bill', ''); $other = sso_n();   // the nonce of another Open (e.g. the attacker's own browser)
  foreach (['missing' => null, 'empty' => '', 'wrong' => ($n[0] === 'x' ? 'y' : 'x') . substr($n, 1), 'other grant' => $other, 'not a string' => ['a']] as $what => $v) {
    $b = ['slug' => 'gst-bill', 't' => $t]; if ($v !== null) $b['n'] = $v;
    $r = sso_post('/api/sso/redeem', $b);
    assert_eq(400, $r['_status'], $what); assert_eq(false, $r['ok'], $what);
  }
  $g = db()->prepare('SELECT used_at FROM sso_grants WHERE token_hash = ?'); $g->execute([hash('sha256', $t)]);
  assert_eq(null, $g->fetchColumn(), 'token still unused');
  assert_eq(true, sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => $n])['ok'], 'the right browser can still redeem');
}); }
function test_redeem_refused_when_tenant_delete_requested_or_deleted() { with_keys(function () {
  foreach (['delete_requested', 'deleted'] as $st) {
    [$u] = sso_login(); $t = sso_token($u); $g = sso_grant();
    db()->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$st, $g['tenant_id']]);
    $r = sso_post('/api/sso/redeem', ['slug' => 'gst-bill', 't' => $t, 'n' => sso_n()]);
    assert_eq(400, $r['_status'], $st); assert_eq(false, $r['ok'], $st);
  }
}); }
function test_alive_false_when_tenant_delete_requested_or_deleted() { with_keys(function () {
  [$u] = sso_login(); sso_token($u); $g = sso_grant(); $b = ['slug' => 'gst-bill', 'grant_id' => (int)$g['id']];
  assert_eq(true, sso_post('/api/sso/alive', $b)['alive']);
  foreach (['delete_requested', 'deleted'] as $st) {
    db()->prepare('UPDATE tenants SET status = ? WHERE id = ?')->execute([$st, $g['tenant_id']]);
    $r = sso_post('/api/sso/alive', $b); assert_eq(true, $r['ok'], $st); assert_eq(false, $r['alive'], $st);
  }
  db()->prepare("UPDATE tenants SET status = 'ready' WHERE id = ?")->execute([$g['tenant_id']]);
  assert_eq(true, sso_post('/api/sso/alive', $b)['alive'], 'ready again');
}); }

// ---- Phase 6a: TVIEW tenants + tenant-state for the Tally connector ----
const TV_KEY = 'k-tview-0123456789abcdef0123456789abcdefab';
function tv_tenant(array $uf = []): array { [$u] = sso_login($uf); $t = tenant_ensure((int)$u['id'], 'tview'); return [$u, $t]; }
function tv_state(array $t, ?string $key = TV_KEY): array { return sso_post('/api/sso/tenant-state', ['slug' => 'tview', 'tenant_id' => (int)$t['id']], $key); }
function with_tv_keys(callable $fn) { $d = sso_keys(['gst-bill' => 'k-gst-bill-0123456789abcdef0123456789abcdef', 'tview' => TV_KEY]); try { $fn(); } finally { sso_keys_clean($d); } }

function test_sso_apps_has_tview_tv_suffix() {
  $a = sso_apps()['tview'] ?? null; assert_true($a !== null, 'tview app');
  assert_eq('tv', $a['suffix']); assert_eq('receivables.thesunny.in', $a['host']); assert_eq('/sso.php', $a['path']); assert_eq('https://receivables.thesunny.in', $a['base']);
  [$u, $t] = tv_tenant(); assert_eq('t' . $t['id'] . '_tv', $t['db_name']);
}
function test_tenant_state_active_trial_alive_rw() { with_tv_keys(function () {
  [$u, $t] = tv_tenant(); $r = tv_state($t);
  assert_eq(true, $r['ok']); assert_eq(true, $r['alive']); assert_eq(false, $r['read_only']);
}); }
function test_tenant_state_expired_read_only() { with_tv_keys(function () {
  [$u, $t] = tv_tenant(['trial_ends' => now() - 5]); $r = tv_state($t);
  assert_eq(true, $r['ok']); assert_eq(true, $r['alive']); assert_eq(true, $r['read_only']);
}); }
function test_tenant_state_revoked_not_alive() { with_tv_keys(function () {
  [$u, $t] = tv_tenant(); sub_revoke((int)$u['id'], 'tview'); assert_eq(false, tv_state($t)['alive'], 'revoked');
  db()->exec("DELETE FROM subscriptions WHERE user_id = {$u['id']}");
  db()->exec("UPDATE users SET blocked = 1 WHERE id = {$u['id']}"); assert_eq(false, tv_state($t)['alive'], 'blocked');
  assert_eq(['ok' => true, 'alive' => false, 'read_only' => false], tv_state(['id' => 99999]), 'unknown tenant');
  db()->exec("UPDATE users SET blocked = 0 WHERE id = {$u['id']}"); assert_eq(true, tv_state($t)['alive']);
  db()->exec("UPDATE tenants SET project_slug = 'gst-bill' WHERE id = {$t['id']}"); assert_eq(false, tv_state($t)['alive'], 'tenant of another app');
}); }
function test_tenant_state_delete_requested_not_alive() { with_tv_keys(function () {
  [$u, $t] = tv_tenant(); db()->exec("UPDATE tenants SET status = 'delete_requested' WHERE id = {$t['id']}"); assert_eq(false, tv_state($t)['alive']);
  db()->exec("UPDATE tenants SET status = 'deleted' WHERE id = {$t['id']}"); assert_eq(false, tv_state($t)['alive']);
}); }
function test_tenant_state_wrong_app_key_403() { with_tv_keys(function () {
  [$u, $t] = tv_tenant();
  assert_eq(401, tv_state($t, 'k-gst-bill-0123456789abcdef0123456789abcdef')['_status'], 'gst key on tview');
  assert_eq(401, tv_state($t, null)['_status'], 'no key');
}); }
function test_tenant_report_accepts_tv_db() {
  $u = mkuser(); $t = tenant_ensure((int)$u['id'], 'tview'); $n = $t['db_name'];
  assert_true((bool)preg_match('/^t\d+_tv$/', $n), $n);
  assert_eq(true, tenant_report_line(['db' => $n, 'size_mb' => 3, 'backup_at' => 1798200000]));
  assert_eq(false, tenant_report_line(['db' => $n . 'x', 'size_mb' => 9]));
}
