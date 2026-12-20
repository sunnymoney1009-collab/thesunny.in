<?php
// Member accounts: signup + email verify (starts the trial), login sessions, logout, password reset, CSRF.
const SESSION_COOKIE = 'ts_sess';
const SESSION_DAYS   = 30;
const VERIFY_TTL     = 86400;  // 24 h
const RESET_TTL      = 3600;   // 1 h
const LOGIN_MAX_FAIL = 5;
const LOGIN_WINDOW   = 900;    // 15 min
const SITE_URL       = 'https://thesunny.in';

function norm_email(string $e): string { return strtolower(trim($e)); }

function cookie_get(string $name): ?string { return $GLOBALS['TS_COOKIE_IN'][$name] ?? $_COOKIE[$name] ?? null; }
function cookie_set(string $name, string $value, int $expires): void {
  if (!empty($GLOBALS['TS_TEST'])) { $GLOBALS['TS_COOKIE_OUT'][$name] = $value; return; }
  // member cookie is shared with the demo subdomains; the admin cookie stays on thesunny.in only
  $opt = ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => $name === 'ts_admin' ? 'Strict' : 'Lax'];
  $dom = getenv('TS_COOKIE_DOMAIN'); if ($dom === false) $dom = '.thesunny.in'; // empty = host-only (local dev)
  if ($name === SESSION_COOKIE && $dom !== '') $opt['domain'] = $dom;
  setcookie($name, $value, $opt);
}
function header_get(string $name): ?string {
  if (isset($GLOBALS['TS_HEADERS_IN'][$name])) return $GLOBALS['TS_HEADERS_IN'][$name];
  return $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;
}

function token_issue(string $purpose, int $userId, int $ttl): string {
  $t = bin2hex(random_bytes(24));
  db()->prepare('INSERT INTO tokens (purpose, user_id, hash, expires) VALUES (?,?,?,?)')->execute([$purpose, $userId, hash('sha256', $t), now() + $ttl]);
  return $t;
}
// returns user_id and marks the token used, or null
function token_use(string $purpose, string $t): ?int {
  $st = db()->prepare('SELECT id, user_id FROM tokens WHERE purpose = ? AND hash = ? AND used_at IS NULL AND expires >= ?');
  $st->execute([$purpose, hash('sha256', $t), now()]);
  $row = $st->fetch(); if (!$row) return null;
  db()->prepare('UPDATE tokens SET used_at = ? WHERE id = ?')->execute([now(), $row['id']]);
  return (int)$row['user_id'];
}

function user_by_email(string $email): ?array {
  $st = db()->prepare('SELECT * FROM users WHERE email = ?'); $st->execute([norm_email($email)]);
  return $st->fetch() ?: null;
}

function send_verify_mail(array $u): void {
  $t = token_issue('verify', (int)$u['id'], VERIFY_TTL);
  mail_send($u['email'], 'Confirm your thesunny.in account',
    "Hi {$u['name']},\n\nPlease confirm your email to start your free 90-day trial:\n" . SITE_URL . "/verify.html?t=$t\n\nThis link works for 24 hours.\nIf you did not sign up, ignore this mail.\n\n— Sunny Kumar, thesunny.in\n");
}

function signup(array $in): array {
  $name = preg_replace('/[\r\n\t]+/', ' ', str_in($in, 'name', 80));
  $email = norm_email(str_in($in, 'email', 120));
  $pass = (string)($in['password'] ?? '');
  if (!captcha_check((string)($in['captcha'] ?? ''), (string)($in['ctoken'] ?? '')))
    return ['ok' => false, 'msg' => 'The quick sum was not right (or it expired). Please try the new one.', 'newcap' => true];
  if (mb_strlen($name) < 2) return ['ok' => false, 'msg' => 'Please write your name.'];
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'msg' => 'Please give a valid email.'];
  if (strlen($pass) < 8 || strlen($pass) > 200) return ['ok' => false, 'msg' => 'Password needs at least 8 characters.'];
  $u = user_by_email($email);
  if (!$u) {
    db()->prepare('INSERT INTO users (name, email, pass_hash, created_at) VALUES (?,?,?,?)')->execute([$name, $email, password_hash($pass, PASSWORD_DEFAULT), now()]);
    send_verify_mail(user_by_email($email));
  } elseif (!$u['verified_at']) {
    send_verify_mail($u); // same answer either way: no account enumeration
  }
  return ['ok' => true, 'msg' => 'Check your inbox for the confirmation link.'];
}

function verify_email(string $t): array {
  $uid = token_use('verify', $t);
  if (!$uid) return ['ok' => false, 'msg' => 'This link is not valid any more. Log in to get a new one.'];
  $days = (int)setting('trial_days', '90');
  db()->prepare('UPDATE users SET verified_at = COALESCE(verified_at, ?), trial_ends = COALESCE(trial_ends, ?) WHERE id = ?')
      ->execute([now(), now() + $days * 86400, $uid]);
  return ['ok' => true, 'msg' => 'Email confirmed. Your free trial has started.'];
}

function rate_count(string $key, int $window): int {
  db()->prepare('DELETE FROM rate WHERE key = ? AND ts < ?')->execute([$key, now() - $window]);
  $st = db()->prepare('SELECT COUNT(*) FROM rate WHERE key = ?'); $st->execute([$key]);
  return (int)$st->fetchColumn();
}
function rate_hit(string $key): void { db()->prepare('INSERT INTO rate (key, ts) VALUES (?,?)')->execute([$key, now()]); }

function session_start_for(int $userId, bool $admin = false): string {
  $sid = bin2hex(random_bytes(32)); $csrf = bin2hex(random_bytes(16));
  $exp = now() + ($admin ? 43200 : SESSION_DAYS * 86400); // admin: 12 h
  db()->prepare('INSERT INTO sessions (id_hash, user_id, csrf, expires, is_admin) VALUES (?,?,?,?,?)')->execute([hash('sha256', $sid), $userId, $csrf, $exp, $admin ? 1 : 0]);
  cookie_set($admin ? 'ts_admin' : SESSION_COOKIE, $sid, $exp);
  return $csrf;
}

function login(array $in): array {
  $email = norm_email(str_in($in, 'email', 120)); $pass = (string)($in['password'] ?? '');
  $key = 'login:' . md5($email . '|' . client_ip());
  if (rate_count($key, LOGIN_WINDOW) >= LOGIN_MAX_FAIL) return ['ok' => false, 'msg' => 'Too many tries. Wait 15 minutes.'];
  $u = user_by_email($email);
  if (!$u || !password_verify($pass, $u['pass_hash'])) { rate_hit($key); return ['ok' => false, 'msg' => 'Wrong email or password.']; }
  if (!$u['verified_at']) { send_verify_mail($u); return ['ok' => false, 'msg' => 'Please verify your email first.']; }
  if ($u['blocked']) return ['ok' => false, 'msg' => 'This account is blocked. Please contact info@thesunny.in.'];
  return ['ok' => true, 'csrf' => session_start_for((int)$u['id'])];
}

function current_session(string $cookie = SESSION_COOKIE, int $admin = 0): ?array {
  $sid = cookie_get($cookie); if (!$sid) return null;
  $st = db()->prepare('SELECT * FROM sessions WHERE id_hash = ? AND expires > ? AND is_admin = ?');
  $st->execute([hash('sha256', $sid), now(), $admin]);
  return $st->fetch() ?: null;
}

function current_user(): ?array {
  $s = current_session(); if (!$s) return null;
  $st = db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$s['user_id']]);
  $u = $st->fetch(); if (!$u) return null;
  return $u + ['csrf' => $s['csrf']];
}

// 403 unless header X-CSRF matches the member (or admin) session's token
function require_csrf(bool $admin = false): void {
  $s = $admin ? current_session('ts_admin', 1) : current_session();
  $h = (string)header_get('X-CSRF');
  if (!$s || $h === '' || !hash_equals($s['csrf'], $h)) json_out(['ok' => false, 'msg' => 'Session expired. Please reload the page.'], 403);
}

function logout(): array {
  $sid = cookie_get(SESSION_COOKIE);
  if ($sid) db()->prepare('DELETE FROM sessions WHERE id_hash = ?')->execute([hash('sha256', $sid)]);
  cookie_set(SESSION_COOKIE, '', 1);
  unset($GLOBALS['TS_COOKIE_IN'][SESSION_COOKIE]);
  return ['ok' => true];
}

function forgot(array $in): array {
  $u = user_by_email(str_in($in, 'email', 120));
  if ($u && $u['verified_at'] && !$u['blocked']) {
    $t = token_issue('reset', (int)$u['id'], RESET_TTL);
    mail_send($u['email'], 'Reset your thesunny.in password',
      "Hi {$u['name']},\n\nSet a new password here (link works for 1 hour):\n" . SITE_URL . "/reset.html?t=$t\n\nIf you did not ask for this, ignore this mail.\n\n— thesunny.in\n");
  }
  return ['ok' => true, 'msg' => 'If that email has an account, a reset link is on its way.'];
}

function reset_password(array $in): array {
  $pass = (string)($in['password'] ?? '');
  if (strlen($pass) < 8 || strlen($pass) > 200) return ['ok' => false, 'msg' => 'Password needs at least 8 characters.'];
  $uid = token_use('reset', (string)($in['t'] ?? ''));
  if (!$uid) return ['ok' => false, 'msg' => 'This reset link is not valid any more. Ask for a new one.'];
  db()->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $uid]);
  db()->prepare('DELETE FROM sessions WHERE user_id = ? AND is_admin = 0')->execute([$uid]);
  return ['ok' => true, 'msg' => 'Password changed. Please log in.'];
}
