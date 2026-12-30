<?php
function call(callable $fn, ...$args): array { try { return $fn(...$args); } catch (JsonOut $j) { return $j->data + ['_status' => $j->status]; } }
function do_signup(string $email = 'sunny@mail.com', string $pass = 'secret123', string $name = 'Sunny'): array {
  with_key(); $c = captcha_new();
  return call('signup', ['name' => $name, 'email' => $email, 'mobile' => '9876543210', 'password' => $pass, 'password2' => $pass, 'captcha' => cap_answer($c), 'ctoken' => $c['token']]);
}
function last_link_token(): string { $m = end($GLOBALS['TS_MAIL_FAKE']); preg_match('/\?t=([a-f0-9]+)/', $m[2], $x); return $x[1] ?? ''; }
function last_otp(): string { $m = end($GLOBALS['TS_MAIL_FAKE']); preg_match('/\b(\d{6})\b/', $m[2], $x); return $x[1] ?? ''; }
function verify_token_for(string $email = 'sunny@mail.com'): string { return token_issue('verify', (int)user_by_email($email)['id'], VERIFY_TTL); }
function signed_up_verified(string $email = 'sunny@mail.com'): void { do_signup($email); call('otp_verify', ['email' => norm_email($email), 'code' => last_otp()]); }

function test_signup_then_verify_starts_90_day_trial() {
  $GLOBALS['TS_NOW'] = 1800000000; do_signup();
  $u = db()->query('SELECT * FROM users')->fetch(); assert_eq(null, $u['trial_ends'], 'trial before verify');
  assert_eq(true, call('verify_email', verify_token_for())['ok']);
  $u = db()->query('SELECT * FROM users')->fetch();
  assert_eq(90 * 86400, (int)$u['trial_ends'] - 1800000000);
}
function test_email_normalized() {
  do_signup(' Sunny@Mail.com '); call('verify_email', verify_token_for());
  $r = call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  assert_eq(true, $r['ok']); assert_true(!empty($GLOBALS['TS_COOKIE_OUT']['ts_sess']), 'cookie set');
}
function test_duplicate_signup_no_second_user() {
  assert_eq(true, do_signup()['ok']); assert_eq(true, do_signup('SUNNY@mail.com')['ok']);
  assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn());
}
function test_signup_weak_password_refused() { assert_eq(false, do_signup('a@b.co', 'short')['ok']); }
function test_signup_bad_captcha_refused() {
  with_key(); $c = captcha_new();
  $r = call('signup', ['name' => 'Sunny', 'email' => 'a@b.co', 'mobile' => '9876543210', 'password' => 'secret123', 'password2' => 'secret123', 'captcha' => '99', 'ctoken' => $c['token']]);
  assert_eq(false, $r['ok']); assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn());
}
function test_login_unverified_refused() {
  do_signup(); $r = call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  assert_eq(false, $r['ok']); assert_eq('Please confirm your email. We sent you a code.', $r['msg']);
}
function test_wrong_password_rate_limited() {
  signed_up_verified();
  for ($i = 0; $i < 5; $i++) call('login', ['email' => 'sunny@mail.com', 'password' => 'wrongpass']);
  $r = call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  assert_eq('Too many tries. Wait 15 minutes.', $r['msg'] ?? '');
}
function test_verify_token_single_use() {
  do_signup(); $t = verify_token_for(); call('verify_email', $t);
  assert_eq(false, call('verify_email', $t)['ok']);
}
function test_verify_token_expired() {
  $GLOBALS['TS_NOW'] = 1800000000; do_signup(); $t = verify_token_for();
  $GLOBALS['TS_NOW'] = 1800000000 + 86401; assert_eq(false, call('verify_email', $t)['ok']);
}
function test_reset_changes_password() {
  signed_up_verified(); call('forgot', ['email' => 'sunny@mail.com']);
  assert_eq(true, call('reset_password', ['t' => last_link_token(), 'password' => 'newsecret1'])['ok']);
  assert_eq(true, call('login', ['email' => 'sunny@mail.com', 'password' => 'newsecret1'])['ok']);
}
function test_reset_token_expires_after_1h() {
  $GLOBALS['TS_NOW'] = 1800000000; signed_up_verified(); call('forgot', ['email' => 'sunny@mail.com']); $t = last_link_token();
  $GLOBALS['TS_NOW'] = 1800000000 + 3601;
  assert_eq(false, call('reset_password', ['t' => $t, 'password' => 'newsecret1'])['ok']);
}
function test_forgot_unknown_email_still_ok_no_mail() {
  $n = count($GLOBALS['TS_MAIL_FAKE']); assert_eq(true, call('forgot', ['email' => 'nobody@x.co'])['ok']);
  assert_eq($n, count($GLOBALS['TS_MAIL_FAKE']));
}
function test_current_user_from_cookie_and_logout() {
  signed_up_verified(); call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  assert_eq('sunny@mail.com', current_user()['email']);
  call('logout'); assert_eq(null, current_user());
}
function test_csrf_required() {
  signed_up_verified(); $r = call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'wrong'];
  assert_eq(403, call(function () { require_csrf(); return ['passed' => true]; })['_status'] ?? 200);
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => $r['csrf']];
  assert_eq(true, call(function () { require_csrf(); return ['passed' => true]; })['passed'] ?? false);
}
