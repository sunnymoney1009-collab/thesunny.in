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

const OTP_TTL   = 600;  // 10 min
const OTP_WAIT  = 60;   // seconds between codes
const OTP_TRIES = 5;

// Ruling R8. Returns +<digits> or null.
function norm_mobile(string $m): ?string {
  $m = preg_replace('/[\s\-.()\[\]]+/', '', $m);
  if (preg_match('/^[6-9][0-9]{9}$/', $m)) return '+91' . $m;
  return preg_match('/^\+[0-9]{10,15}$/', $m) ? $m : null;
}

function otp_hash(int $uid, string $code): string { return hash('sha256', $uid . ':' . $code); }

const OTP_HOUR_MAX = 5;   // codes per user per hour
const OTP_DAY_MAX  = 10;  // codes per user per 24 h
const OTP_CAP_MSG  = 'Too many codes requested. Please try later or write to info@thesunny.in.';

function rate_count_since(string $key, int $window): int {
  $st = db()->prepare('SELECT COUNT(*) FROM rate WHERE key = ? AND ts >= ?'); $st->execute([$key, now() - $window]);
  return (int)$st->fetchColumn();
}
// True when this user already got the maximum codes for the hour or the day.
function otp_capped(int $uid): bool {
  db()->prepare('DELETE FROM rate WHERE key = ? AND ts < ?')->execute(["otp:$uid", now() - 86400]);
  return rate_count_since("otp:$uid", 3600) >= OTP_HOUR_MAX || rate_count_since("otp:$uid", 86400) >= OTP_DAY_MAX;
}

// Mails a fresh 6-digit code. False (no mail) when the last one went out less than 60 s ago or the user hit the cap.
// $pending (pass_hash/name/mobile from a re-signup) is stored with the code and applied only when it is confirmed.
function otp_send(array $u, ?array $pending = null): bool {
  $uid = (int)$u['id'];
  $st = db()->prepare('SELECT sent_at FROM otps WHERE user_id = ?'); $st->execute([$uid]);
  $last = $st->fetchColumn();
  if ($last !== false && now() - (int)$last < OTP_WAIT) {
    // no new code yet, but the latest signup's details must be the ones applied when the mailed code is confirmed
    if ($pending) db()->prepare('UPDATE otps SET pending_hash = ?, pending_name = ?, pending_mobile = ? WHERE user_id = ?')
      ->execute([$pending['hash'] ?? null, $pending['name'] ?? null, $pending['mobile'] ?? null, $uid]);
    return false;
  }
  if (otp_capped($uid)) return false;
  $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
  db()->prepare('INSERT INTO otps (user_id, code_hash, expires, tries, sent_at, pending_hash, pending_name, pending_mobile) VALUES (?,?,?,0,?,?,?,?)
    ON CONFLICT(user_id) DO UPDATE SET code_hash = excluded.code_hash, expires = excluded.expires, tries = 0, sent_at = excluded.sent_at,
      pending_hash = excluded.pending_hash, pending_name = excluded.pending_name, pending_mobile = excluded.pending_mobile')
    ->execute([$uid, otp_hash($uid, $code), now() + OTP_TTL, now(), $pending['hash'] ?? null, $pending['name'] ?? null, $pending['mobile'] ?? null]);
  rate_hit("otp:$uid");
  mail_send($u['email'], 'Your thesunny.in confirmation code',
    "Hi {$u['name']},\n\nYour confirmation code is: $code\n\nIt is valid for 10 minutes. Enter it on the thesunny.in page to start your free trial.\nIf you did not sign up, ignore this mail.\n\n— Sunny Kumar, thesunny.in\n");
  return true;
}

function otp_wait_left(int $uid): int {
  $st = db()->prepare('SELECT sent_at FROM otps WHERE user_id = ?'); $st->execute([$uid]);
  $last = $st->fetchColumn();
  return $last === false ? 0 : max(0, OTP_WAIT - (now() - (int)$last));
}

function start_trial_now(int $uid): void {
  $days = (int)setting('trial_days', '90');
  db()->prepare('UPDATE users SET verified_at = COALESCE(verified_at, ?), trial_ends = COALESCE(trial_ends, ?) WHERE id = ?')
      ->execute([now(), now() + $days * 86400, $uid]);
  db()->prepare('DELETE FROM otps WHERE user_id = ?')->execute([$uid]);
}

function otp_verify(array $in): array {
  $bad = ['ok' => false, 'msg' => 'That code is not right or has expired.'];
  $code = preg_replace('/\s+/', '', (string)($in['code'] ?? ''));
  $u = user_by_email(str_in($in, 'email', 120));
  if (!$u || $u['blocked'] || $u['verified_at']) return $bad;
  $uid = (int)$u['id'];
  $st = db()->prepare('SELECT * FROM otps WHERE user_id = ?'); $st->execute([$uid]); $o = $st->fetch();
  if (!$o || (int)$o['expires'] < now()) return $bad;
  // reserve the try atomically before comparing, so parallel guesses cannot exceed the limit
  $res = db()->prepare('UPDATE otps SET tries = tries + 1 WHERE user_id = ? AND tries < ? AND expires >= ?');
  $res->execute([$uid, OTP_TRIES, now()]);
  if ($res->rowCount() === 0) return ['ok' => false, 'msg' => 'Too many wrong codes. Send a new code.'];
  if (!hash_equals($o['code_hash'], otp_hash($uid, $code))) return $bad;
  if ($o['pending_hash'] !== null && $o['pending_hash'] !== '')
    db()->prepare('UPDATE users SET pass_hash = ?, name = COALESCE(?, name), mobile = COALESCE(?, mobile) WHERE id = ?')
      ->execute([$o['pending_hash'], $o['pending_name'], $o['pending_mobile'], $uid]);
  db()->prepare('DELETE FROM sessions WHERE user_id = ? AND is_admin = 0')->execute([$uid]); // nothing from before the confirmation survives
  start_trial_now($uid);
  login_log($uid, $u['email'], true, 'otp');
  return ['ok' => true, 'csrf' => session_start_for($uid), 'msg' => 'Email confirmed. Your free trial has started.'];
}

function otp_resend(array $in): array {
  $u = user_by_email(str_in($in, 'email', 120));
  if ($u && !$u['verified_at'] && !$u['blocked']) {
    $wait = otp_wait_left((int)$u['id']);
    if ($wait > 0) return ['ok' => false, 'msg' => 'Please wait a minute before asking for a new code.', 'wait' => $wait];
    if (otp_capped((int)$u['id'])) json_out(['ok' => false, 'msg' => OTP_CAP_MSG], 429);
    otp_send($u);
  }
  return ['ok' => true, 'msg' => 'If the email needs a code, a new one is on its way.'];
}

function login_log(?int $uid, string $email, bool $ok, string $reason): void {
  db()->prepare('INSERT INTO login_history (user_id, email, ok, reason, ip, ua, at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$uid, $email, $ok ? 1 : 0, $reason, client_ip(), request_ua(), now()]);
}
function request_ua(): string { return mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200); }

function signup(array $in): array {
  $name = preg_replace('/[\r\n\t]+/', ' ', str_in($in, 'name', 80));
  $email = norm_email(str_in($in, 'email', 120));
  $pass = (string)($in['password'] ?? '');
  if (!captcha_check((string)($in['captcha'] ?? ''), (string)($in['ctoken'] ?? '')))
    return ['ok' => false, 'msg' => 'The quick sum was not right (or it expired). Please try the new one.', 'newcap' => true];
  if (mb_strlen($name) < 2) return ['ok' => false, 'msg' => 'Please write your name.'];
  if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'msg' => 'Please give a valid email.'];
  $mobile = norm_mobile(str_in($in, 'mobile', 40));
  if ($mobile === null) return ['ok' => false, 'msg' => 'Please give a valid mobile number.'];
  if (strlen($pass) < 8 || strlen($pass) > 200) return ['ok' => false, 'msg' => 'Password needs at least 8 characters.'];
  if (!hash_equals($pass, (string)($in['password2'] ?? ''))) return ['ok' => false, 'msg' => 'Passwords do not match.'];
  $u = user_by_email($email);
  if (!$u) {
    db()->prepare('INSERT INTO users (name, email, mobile, pass_hash, created_at) VALUES (?,?,?,?,?)')->execute([$name, $email, $mobile, password_hash($pass, PASSWORD_DEFAULT), now()]);
    otp_send(user_by_email($email));
  } elseif (!$u['verified_at']) {
    if (otp_capped((int)$u['id'])) json_out(['ok' => false, 'msg' => OTP_CAP_MSG], 429);
    // new password/name/mobile wait with the code and replace the old ones only once the mailbox owner confirms it
    otp_send($u, ['hash' => password_hash($pass, PASSWORD_DEFAULT), 'name' => $name, 'mobile' => $mobile]); // same answer either way: no account enumeration
  }
  return ['ok' => true, 'otp' => true, 'email' => $email, 'msg' => 'We sent a 6-digit code to your email.'];
}

function verify_email(string $t): array {
  $uid = token_use('verify', $t);
  if (!$uid) return ['ok' => false, 'msg' => 'This link is not valid any more. Log in to get a new one.'];
  start_trial_now($uid);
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
  db()->prepare('INSERT INTO sessions (id_hash, user_id, csrf, expires, is_admin, ip, ua, created_at, last_seen) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256', $sid), $userId, $csrf, $exp, $admin ? 1 : 0, client_ip(), request_ua(), now(), now()]);
  cookie_set($admin ? 'ts_admin' : SESSION_COOKIE, $sid, $exp);
  return $csrf;
}

function login(array $in): array {
  $email = norm_email(str_in($in, 'email', 120)); $pass = (string)($in['password'] ?? '');
  $key = 'login:' . md5($email . '|' . client_ip());
  $u = user_by_email($email);
  if (rate_count($key, LOGIN_WINDOW) >= LOGIN_MAX_FAIL) { login_log($u ? (int)$u['id'] : null, $email, false, 'rate_limited'); return ['ok' => false, 'msg' => 'Too many tries. Wait 15 minutes.']; }
  if (!$u || !password_verify($pass, $u['pass_hash'])) {
    rate_hit($key); login_log($u ? (int)$u['id'] : null, $email, false, $u ? 'bad_password' : 'unknown');
    return ['ok' => false, 'msg' => 'Wrong email or password.'];
  }
  if (!$u['verified_at']) {
    login_log((int)$u['id'], $email, false, 'unverified'); otp_send($u);
    return ['ok' => false, 'otp' => true, 'email' => $email, 'msg' => 'Please confirm your email. We sent you a code.'];
  }
  if ($u['blocked']) { login_log((int)$u['id'], $email, false, 'blocked'); return ['ok' => false, 'msg' => 'This account is blocked. Please contact info@thesunny.in.']; }
  login_log((int)$u['id'], $email, true, 'ok');
  return ['ok' => true, 'csrf' => session_start_for((int)$u['id'])];
}

function current_session(string $cookie = SESSION_COOKIE, int $admin = 0): ?array {
  $sid = cookie_get($cookie); if (!$sid) return null;
  $st = db()->prepare('SELECT * FROM sessions WHERE id_hash = ? AND expires > ? AND is_admin = ?');
  $st->execute([hash('sha256', $sid), now(), $admin]);
  $s = $st->fetch() ?: null;
  if ($s && now() - (int)($s['last_seen'] ?? 0) >= 300) {
    db()->prepare('UPDATE sessions SET last_seen = ? WHERE id_hash = ?')->execute([now(), $s['id_hash']]);
    $s['last_seen'] = now();
  }
  return $s;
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
