<?php
// Member self-service: profile, password change, own sessions and login history.

function profile_save(array $u, array $in): array {
  $name = preg_replace('/\s*[\r\n\t]+\s*/', ' ', str_in($in, 'name', 80));
  if (mb_strlen($name) < 2) return ['ok' => false, 'msg' => 'Please write your name.'];
  $mobile = norm_mobile(str_in($in, 'mobile', 40));
  if ($mobile === null) return ['ok' => false, 'msg' => 'Please give a valid mobile number.'];
  db()->prepare('UPDATE users SET name = ?, mobile = ? WHERE id = ?')->execute([$name, $mobile, $u['id']]);
  return ['ok' => true, 'name' => $name, 'mobile' => $mobile, 'msg' => 'Profile saved.'];
}

function password_change(array $u, array $in): array {
  $cur = (string)($in['current'] ?? ''); $pass = (string)($in['password'] ?? '');
  $st = db()->prepare('SELECT pass_hash FROM users WHERE id = ?'); $st->execute([$u['id']]);
  if (!password_verify($cur, (string)$st->fetchColumn())) return ['ok' => false, 'msg' => 'Current password is not right.'];
  if (strlen($pass) < 8 || strlen($pass) > 200) return ['ok' => false, 'msg' => 'Password needs at least 8 characters.'];
  if (!hash_equals($pass, (string)($in['password2'] ?? ''))) return ['ok' => false, 'msg' => 'Passwords do not match.'];
  db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
  sessions_delete_others($u);
  return ['ok' => true, 'msg' => 'Password changed. Other devices were logged out.'];
}

function current_session_hash(): string { return hash('sha256', (string)cookie_get(SESSION_COOKIE)); }

function sessions_delete_others(array $u): void {
  db()->prepare('DELETE FROM sessions WHERE user_id = ? AND is_admin = 0 AND id_hash <> ?')->execute([$u['id'], current_session_hash()]);
}

function sessions_mine(array $u): array {
  $st = db()->prepare('SELECT rowid AS rid, id_hash, ip, ua, created_at, last_seen FROM sessions WHERE user_id = ? AND is_admin = 0 AND expires > ? ORDER BY COALESCE(last_seen, 0) DESC, rowid DESC');
  $st->execute([$u['id'], now()]);
  $cur = current_session_hash(); $out = [];
  foreach ($st as $r) $out[] = ['id' => (int)$r['rid'], 'device' => device_label((string)$r['ua']), 'ip' => (string)$r['ip'],
    'created_at' => (int)$r['created_at'], 'last_seen' => (int)$r['last_seen'], 'current' => hash_equals($cur, (string)$r['id_hash'])];
  return $out;
}

function session_end(array $u, int $id): array {
  $st = db()->prepare('SELECT id_hash FROM sessions WHERE rowid = ? AND user_id = ? AND is_admin = 0');
  $st->execute([$id, $u['id']]); $h = $st->fetchColumn();
  if ($h === false) return ['ok' => false, 'msg' => 'Session not found.'];
  if (hash_equals(current_session_hash(), (string)$h)) return logout() + ['msg' => 'Logged out.'];
  db()->prepare('DELETE FROM sessions WHERE id_hash = ?')->execute([$h]);
  return ['ok' => true, 'msg' => 'Session ended.'];
}

function sessions_end_others(array $u): array {
  sessions_delete_others($u);
  return ['ok' => true, 'msg' => 'Other devices were logged out.'];
}

function logins_mine(array $u): array {
  $st = db()->prepare('SELECT at, ok, reason, ip, ua FROM login_history WHERE user_id = ? ORDER BY id DESC LIMIT 20');
  $st->execute([$u['id']]); $out = [];
  foreach ($st as $r) $out[] = ['at' => (int)$r['at'], 'ok' => (int)$r['ok'], 'reason' => (string)$r['reason'], 'ip' => (string)$r['ip'], 'device' => device_label((string)$r['ua'])];
  return $out;
}

function device_label(string $ua): string {
  if ($ua === '') return 'Unknown device';
  $b = str_contains($ua, 'Edg/') ? 'Edge' : (str_contains($ua, 'Chrome') ? 'Chrome' : (str_contains($ua, 'Firefox') ? 'Firefox' : (str_contains($ua, 'Safari') ? 'Safari' : 'Browser')));
  $os = str_contains($ua, 'Windows') ? 'Windows' : (str_contains($ua, 'Android') ? 'Android'
    : (preg_match('/iPhone|iPad/', $ua) ? 'iOS' : (str_contains($ua, 'Mac') ? 'Mac' : (str_contains($ua, 'Linux') ? 'Linux' : 'Unknown'))));
  return "$b on $os";
}

function member_or_401(): array {
  $u = current_user();
  if (!$u) json_out(['ok' => false, 'msg' => 'Please log in.'], 401);
  return $u;
}
