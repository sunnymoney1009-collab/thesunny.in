<?php
// SSO from thesunny.in into real per-customer apps: tenants (one per user+project) and one-time 60 s grants.

const SSO_TOKEN_TTL = 60;

// Apps that support SSO, keyed by project slug. 'base' is the URL users are sent to (TS_SSO_HOST_GST / _HR / _TV override
// it for dev only); 'path' is the app's SSO landing route; 'suffix' ends the tenant db name (t<id>_<suffix>).
function sso_apps(): array {
  $base = fn(string $env, string $def) => rtrim(($v = getenv($env)) !== false && $v !== '' ? $v : $def, '/');
  return [
    'gst-bill' => ['suffix' => 'gst', 'host' => 'gst.thesunny.in', 'path' => '/sso.php', 'base' => $base('TS_SSO_HOST_GST', 'https://gst.thesunny.in')],
    'hrms' => ['suffix' => 'hr', 'host' => 'hr.thesunny.in', 'path' => '/sso', 'base' => $base('TS_SSO_HOST_HR', 'https://hr.thesunny.in')],
    'tview' => ['suffix' => 'tv', 'host' => 'receivables.thesunny.in', 'path' => '/sso.php', 'base' => $base('TS_SSO_HOST_TV', 'https://receivables.thesunny.in')],
  ];
}

function tenant_ensure(int $uid, string $slug): array {
  $app = sso_apps()[$slug] ?? null;
  if (!$app) throw new InvalidArgumentException('No SSO app for ' . $slug);
  $db = db();
  $db->prepare("INSERT OR IGNORE INTO tenants (user_id, project_slug, status, created_at) VALUES (?,?,'pending',?)")->execute([$uid, $slug, now()]);
  $st = $db->prepare('SELECT * FROM tenants WHERE user_id = ? AND project_slug = ?'); $st->execute([$uid, $slug]); $t = $st->fetch();
  if (!$t['db_name']) {
    $db->prepare('UPDATE tenants SET db_name = ? WHERE id = ?')->execute(['t' . $t['id'] . '_' . $app['suffix'], $t['id']]);
    $st->execute([$uid, $slug]); $t = $st->fetch();
  }
  if ($t['status'] === 'deleted') { // re-opening a deleted workspace re-provisions an empty database under the same id
    $db->prepare("UPDATE tenants SET status = 'pending', error = NULL, ready_at = NULL, size_mb = NULL, last_backup = NULL WHERE id = ?")->execute([$t['id']]);
    $st->execute([$uid, $slug]); $t = $st->fetch();
  }
  return $t;
}

// R7 (login CSRF): sso_open also gives the browser that asked a random nonce in cookie ts_sso_n; the app forwards it
// on redeem, so a token link sent to someone else's browser cannot sign them in. Only sha256(nonce) is stored.
const SSO_NONCE_COOKIE = 'ts_sso_n';
const SSO_NONCE_TTL = 120;
// Cookie options: Domain=thesunny.in on thesunny.in and its subdomains (the app is gst.thesunny.in), otherwise
// host-only (local dev on 127.0.0.1, where cookies are not port-scoped). Secure on https.
function sso_nonce_cookie_opts(string $host, bool $https): array {
  $h = strtolower(preg_replace('/:\d+$/', '', $host));
  $o = ['expires' => time() + SSO_NONCE_TTL, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax'];
  if ($h === 'thesunny.in' || str_ends_with($h, '.thesunny.in')) $o['domain'] = 'thesunny.in';
  return $o;
}
function sso_request_https(): bool {
  return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}
function sso_nonce_issue(): string {
  $n = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
  $opt = sso_nonce_cookie_opts((string)($_SERVER['HTTP_HOST'] ?? ''), sso_request_https());
  if (!empty($GLOBALS['TS_TEST'])) { $GLOBALS['TS_COOKIE_OUT'][SSO_NONCE_COOKIE] = $n; $GLOBALS['TS_COOKIE_OPT'][SSO_NONCE_COOKIE] = $opt; }
  else setcookie(SSO_NONCE_COOKIE, $n, $opt);
  return $n;
}

function sso_open(array $u, string $slug, string $next): array {
  $app = sso_apps()[$slug] ?? null;
  if (!$app) return ['ok' => false, 'msg' => 'This project cannot be opened here.'];
  $a = project_access($u, $slug);
  if ($a['state'] === 'none') return ['ok' => false, 'msg' => 'Please activate this project first.'];
  if (!in_array($a['state'], ['trial', 'active', 'expired'], true)) return ['ok' => false, 'msg' => 'You do not have access to this project.'];
  $s = current_session(); if (!$s) return ['ok' => false, 'msg' => 'Please log in again.'];
  $t = tenant_ensure((int)$u['id'], $slug);
  if ($t['status'] === 'delete_requested') return ['ok' => false, 'msg' => 'This workspace is being deleted. Please contact support.'];
  $tok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
  $nonce = sso_nonce_issue();
  db()->prepare('INSERT INTO sso_grants (token_hash, nonce_hash, user_id, project_slug, tenant_id, session_hash, read_only, next, expires, created_at, ip) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256', $tok), hash('sha256', $nonce), $u['id'], $slug, $t['id'], $s['id_hash'], $a['state'] === 'expired' ? 1 : 0, $next === 'export' ? 'export' : '', now() + SSO_TOKEN_TTL, now(), client_ip()]);
  audit('user:' . $u['id'], 'sso-grant', $slug);
  try { usage_touch((int)$u['id'], $slug); } catch (Throwable $e) { error_log('usage_touch failed: ' . $e->getMessage()); }
  return ['ok' => true, 'url' => $app['base'] . $app['path'] . '?t=' . $tok];
}

// ---- server-to-server routes (called by the app over the internal network, guarded by a per-app key) ----

function sso_log(string $m): void { if (empty($GLOBALS['TS_TEST'])) error_log($m); }

// Key file: <TS_SSO_KEY_DIR or /run/secrets>/sso-<slug>.key, at least 32 chars. Never logged.
function sso_key_read(string $slug): ?string {
  if (!isset(sso_apps()[$slug])) return null;
  $f = (getenv('TS_SSO_KEY_DIR') ?: '/run/secrets') . '/sso-' . $slug . '.key';
  $k = is_file($f) ? trim((string)file_get_contents($f)) : '';
  return strlen($k) >= 32 ? $k : null;
}
function sso_key_ok(string $slug): bool {
  $k = sso_key_read($slug); $sent = header_get('X-SSO-Key');
  return $k !== null && $sent !== null && hash_equals($k, $sent);
}
// 503 when no usable key is configured for the slug, 401 when the sent key is wrong or missing.
function sso_guard(array $b): string {
  $slug = is_string($b['slug'] ?? null) ? $b['slug'] : '';
  if (sso_key_read($slug) === null) { sso_log("sso: no usable key for slug '" . substr(preg_replace('/[^a-z0-9-]/', '', $slug), 0, 40) . "'"); json_out(['ok' => false, 'msg' => 'SSO is not configured.'], 503); }
  if (!sso_key_ok($slug)) { sso_log('sso: bad key for ' . $slug . ' from ' . client_ip()); json_out(['ok' => false, 'msg' => 'Unauthorized.'], 401); }
  return $slug;
}

function sso_redeem(array $b): array {
  $slug = sso_guard($b); $t = is_string($b['t'] ?? null) ? $b['t'] : ''; $n = is_string($b['n'] ?? null) ? $b['n'] : '';
  $bad = fn() => json_out(['ok' => false, 'msg' => 'Invalid or expired token.'], 400);
  if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $t)) $bad();
  $db = db(); $st = $db->prepare('SELECT * FROM sso_grants WHERE token_hash = ?'); $st->execute([hash('sha256', $t)]); $g = $st->fetch();
  if (!empty($GLOBALS['TS_TEST']) && !empty($GLOBALS['TS_SSO_AFTER_LOOKUP'])) ($GLOBALS['TS_SSO_AFTER_LOOKUP'])(); // test hook: simulate a racing redeem
  if (!$g || $g['project_slug'] !== $slug || $g['used_at'] !== null || (int)$g['expires'] < now()) { sso_log('sso: redeem refused for ' . $slug); $bad(); }
  // R7: the browser that redeems must be the one that clicked Open (nonce cookie); checked before the token is used up
  if ($n === '' || !is_string($g['nonce_hash']) || !hash_equals($g['nonce_hash'], hash('sha256', $n))) { sso_log('sso: redeem nonce mismatch for ' . $slug); $bad(); }
  $tn = $db->prepare('SELECT id, db_name, status FROM tenants WHERE id = ?'); $tn->execute([$g['tenant_id']]); $tn = $tn->fetch();
  if (!$tn || in_array($tn['status'], ['delete_requested', 'deleted'], true)) { sso_log('sso: redeem refused, workspace deleted for ' . $slug); $bad(); }
  $up = $db->prepare('UPDATE sso_grants SET used_at = ? WHERE id = ? AND used_at IS NULL AND expires >= ?'); $up->execute([now(), $g['id'], now()]);
  if ($up->rowCount() !== 1) $bad();
  $u = $db->prepare('SELECT id, email, name, mobile FROM users WHERE id = ?'); $u->execute([$g['user_id']]); $u = $u->fetch();
  if (!$u) $bad();
  try { usage_touch((int)$u['id'], $slug); } catch (Throwable $e) { error_log('usage_touch failed: ' . $e->getMessage()); }
  return ['ok' => true, 'grant_id' => (int)$g['id'], 'next' => (string)$g['next'], 'read_only' => (bool)$g['read_only'],
    'user' => ['id' => (int)$u['id'], 'email' => $u['email'], 'name' => $u['name'], 'mobile' => $u['mobile'] ?? null],
    'tenant' => ['id' => (int)$tn['id'], 'db' => $tn['db_name'], 'status' => $tn['status']]];
}

// Is the grant's session still good, and what may the user do now? Re-reads everything each call (P6).
function sso_alive(array $b): array {
  $slug = sso_guard($b); $dead = ['ok' => true, 'alive' => false, 'read_only' => false];
  $db = db(); $st = $db->prepare('SELECT * FROM sso_grants WHERE id = ? AND project_slug = ?'); $st->execute([(int)($b['grant_id'] ?? 0), $slug]); $g = $st->fetch();
  if (!$g) return $dead;
  $tn = $db->prepare('SELECT status FROM tenants WHERE id = ?'); $tn->execute([$g['tenant_id']]); $ts = $tn->fetchColumn();
  if ($ts === false || in_array($ts, ['delete_requested', 'deleted'], true)) return $dead; // a workspace being deleted ends open app sessions
  $s = $db->prepare('SELECT 1 FROM sessions WHERE id_hash = ? AND user_id = ? AND expires > ? AND is_admin = 0'); $s->execute([$g['session_hash'], $g['user_id'], now()]);
  if (!$s->fetchColumn()) return $dead;
  return sso_user_state((int)$g['user_id'], $slug);
}

// What may this user do in this app right now? Shared by sso_alive (a session) and sso_tenant_state (a tenant's owner).
function sso_user_state(int $uid, string $slug): array {
  $dead = ['ok' => true, 'alive' => false, 'read_only' => false];
  $u = db()->prepare('SELECT * FROM users WHERE id = ?'); $u->execute([$uid]); $u = $u->fetch();
  if (!$u || $u['blocked']) return $dead;
  $state = project_access($u, $slug)['state'];
  if (!in_array($state, ['trial', 'active', 'expired'], true)) return $dead;
  return ['ok' => true, 'alive' => true, 'read_only' => $state === 'expired'];
}

// May this tenant sync (Tally connector)? No session involved: the owner's access decides. Unknown or deleted tenant: not alive.
function sso_tenant_state(array $b): array {
  $slug = sso_guard($b); $dead = ['ok' => true, 'alive' => false, 'read_only' => false];
  $tid = $b['tenant_id'] ?? null; if (!is_int($tid) && !(is_string($tid) && ctype_digit($tid))) return $dead;
  $st = db()->prepare('SELECT user_id, status FROM tenants WHERE id = ? AND project_slug = ?'); $st->execute([(int)$tid, $slug]); $t = $st->fetch();
  if (!$t || in_array($t['status'], ['delete_requested', 'deleted'], true)) return $dead;
  return sso_user_state((int)$t['user_id'], $slug);
}

// The app reports the result of provisioning a tenant database. A delete_requested tenant is left alone.
function sso_provisioned(array $b): array {
  $slug = sso_guard($b);
  $st = db()->prepare('SELECT id FROM tenants WHERE id = ? AND project_slug = ?'); $st->execute([(int)($b['tenant_id'] ?? 0), $slug]);
  $id = $st->fetchColumn();
  if ($id === false) json_out(['ok' => false, 'msg' => 'Unknown tenant.'], 404);
  if (!empty($b['ok'])) db()->prepare("UPDATE tenants SET status = 'ready', error = NULL, ready_at = ? WHERE id = ? AND status <> 'delete_requested'")->execute([now(), $id]);
  else db()->prepare("UPDATE tenants SET status = 'failed', error = ? WHERE id = ? AND status <> 'delete_requested'")->execute([mb_substr((string)($b['error'] ?? ''), 0, 500), $id]);
  return ['ok' => true];
}

// ---- admin view, delete request, and the nightly backup report ----

function tenants_admin(): array {
  return ['ok' => true, 'tenants' => db()->query('SELECT t.id, u.email, t.project_slug, t.db_name, t.status, t.error, t.size_mb, t.last_backup, t.created_at
    FROM tenants t LEFT JOIN users u ON u.id = t.user_id ORDER BY t.id DESC')->fetchAll()];
}

// Second step of the admin's double confirm: confirm must equal the tenant's db name. Only records the request; the host script does the drop.
function tenant_delete_request(int $id, string $confirm): array {
  $st = db()->prepare('SELECT db_name, status FROM tenants WHERE id = ?'); $st->execute([$id]); $t = $st->fetch();
  if (!$t) return ['ok' => false, 'msg' => 'Tenant not found.'];
  if (!$t['db_name'] || !hash_equals($t['db_name'], $confirm)) return ['ok' => false, 'msg' => 'Type the exact database name to confirm.'];
  if ($t['status'] === 'deleted') return ['ok' => false, 'msg' => 'Already deleted.'];
  db()->prepare("UPDATE tenants SET status = 'delete_requested' WHERE id = ?")->execute([$id]);
  return ['ok' => true];
}

// One report line from the backup host script: {"db","size_mb","backup_at"} or {"db","deleted":true}. False when ignored.
function tenant_report_line(array $j): bool {
  $name = $j['db'] ?? null;
  if (!is_string($name) || !preg_match('/^t[0-9]{1,9}_(gst|hr|tv)$/D', $name)) return false;
  $st = db()->prepare('SELECT id FROM tenants WHERE db_name = ?'); $st->execute([$name]); $id = $st->fetchColumn();
  if ($id === false) return false;
  if (!empty($j['deleted'])) {
    $up = db()->prepare("UPDATE tenants SET status = 'deleted', size_mb = NULL WHERE id = ? AND status = 'delete_requested'"); $up->execute([$id]);
    return $up->rowCount() === 1;
  }
  $size = isset($j['size_mb']) && is_numeric($j['size_mb']) ? max(0.0, (float)$j['size_mb']) : null;
  $at = isset($j['backup_at']) && is_numeric($j['backup_at']) ? (int)$j['backup_at'] : null;
  if ($size === null && $at === null) return false;
  db()->prepare('UPDATE tenants SET size_mb = COALESCE(?, size_mb), last_backup = COALESCE(?, last_backup) WHERE id = ?')->execute([$size, $at, $id]);
  return true;
}

function tenants_pending_deletes(): array {
  return db()->query("SELECT db_name FROM tenants WHERE status = 'delete_requested' AND db_name IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
}
