<?php
// Final review fixes: OTP hijack, OTP caps, pay_grant subscriptions, otp login history, me trial_days, usage resilience.
function test_resignup_unverified_applies_new_password_and_kills_sessions() {
  $GLOBALS['TS_NOW'] = 1800000000;
  do_signup('v@mail.com', 'attackerpw1');
  $uid = (int)user_by_email('v@mail.com')['id'];
  db()->prepare("INSERT INTO sessions (id_hash, user_id, csrf, expires, is_admin) VALUES ('old', ?, 'c', ?, 0)")->execute([$uid, 1900000000]);
  $GLOBALS['TS_NOW'] += 61;
  do_signup('v@mail.com', 'victimpw22', 'Victim');
  $r = call('otp_verify', ['email' => 'v@mail.com', 'code' => last_otp()]);
  assert_eq(true, $r['ok']);
  assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM sessions WHERE id_hash = 'old'")->fetchColumn(), 'old session gone');
  assert_eq('Victim', user_by_email('v@mail.com')['name']);
  assert_eq(true, call('login', ['email' => 'v@mail.com', 'password' => 'victimpw22'])['ok'], 'new pw works');
  assert_eq(false, call('login', ['email' => 'v@mail.com', 'password' => 'attackerpw1'])['ok'], 'old pw dead');
}
function test_otp_capped_5_per_hour() {
  $GLOBALS['TS_NOW'] = 1800000000; do_signup(); // send 1
  for ($i = 0; $i < 4; $i++) { $GLOBALS['TS_NOW'] += 61; assert_eq(true, call('otp_resend', ['email' => 'sunny@mail.com'])['ok']); }
  $n = count($GLOBALS['TS_MAIL_FAKE']); $h = db()->query('SELECT code_hash FROM otps')->fetchColumn();
  $GLOBALS['TS_NOW'] += 61;
  $r = call('otp_resend', ['email' => 'sunny@mail.com']);
  assert_eq(429, $r['_status']); assert_eq('Too many codes requested. Please try later or write to info@thesunny.in.', $r['msg']);
  assert_eq($n, count($GLOBALS['TS_MAIL_FAKE'])); assert_eq($h, db()->query('SELECT code_hash FROM otps')->fetchColumn());
  $GLOBALS['TS_NOW'] += 3600; assert_eq(true, call('otp_resend', ['email' => 'sunny@mail.com'])['ok'], 'next hour ok');
}
function test_otp_capped_10_per_day() {
  $GLOBALS['TS_NOW'] = 1800000000; do_signup();
  for ($i = 0; $i < 9; $i++) { $GLOBALS['TS_NOW'] += 1000; assert_eq(true, call('otp_resend', ['email' => 'sunny@mail.com'])['ok'], "send $i"); }
  $GLOBALS['TS_NOW'] += 1000; $n = count($GLOBALS['TS_MAIL_FAKE']);
  assert_eq(429, call('otp_resend', ['email' => 'sunny@mail.com'])['_status']); assert_eq($n, count($GLOBALS['TS_MAIL_FAKE']));
}
function test_pay_grant_restores_revoked_project() {
  $GLOBALS['TS_NOW'] = 1800000000; rzp_keys(); rzp_fake_order(); member_in();
  $u = user_by_email('pay@mail.com'); sub_revoke((int)$u['id'], 'gst-bill');
  assert_eq('revoked', project_access(user_by_email('pay@mail.com'), 'gst-bill')['state']);
  call('pay_order', ['plan_id' => monthly_id()]);
  assert_eq(true, pay_grant('order_T1', 'pay_P1'));
  assert_eq('active', project_access(user_by_email('pay@mail.com'), 'gst-bill')['state']);
}
function test_otp_verify_logs_login_history() {
  do_signup(); call('otp_verify', ['email' => 'sunny@mail.com', 'code' => last_otp()]);
  $r = db()->query('SELECT ok, reason FROM login_history')->fetch(PDO::FETCH_ASSOC); assert_eq(['ok' => 1, 'reason' => 'otp'], $r);
}
function test_me_exposes_trial_days() {
  signed_up_verified(); $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  assert_eq(90, call('me')['trial_days']); setting_set('trial_days', '30'); assert_eq(30, call('me')['trial_days']);
}
function test_auth_check_survives_usage_failure() {
  signed_up_verified(); $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  db()->exec('DROP TABLE usage'); $prev = ini_set('error_log', sys_get_temp_dir() . '/ts-final-errlog.txt');
  assert_eq(204, call('auth_check', 'bill.thesunny.in')['_status']); ini_set('error_log', (string)$prev);
}
function test_resignup_within_wait_window_keeps_latest_password() {
  $GLOBALS['TS_NOW'] = 1800000000;
  do_signup('w@mail.com', 'attackerpw1'); $n = count($GLOBALS['TS_MAIL_FAKE']); $code = last_otp();
  $GLOBALS['TS_NOW'] += 5; do_signup('w@mail.com', 'victimpw22', 'Victim');
  assert_eq($n, count($GLOBALS['TS_MAIL_FAKE']), 'no new mail');
  assert_eq(1, (int)db()->query("SELECT COUNT(*) FROM rate WHERE key LIKE 'otp:%'")->fetchColumn(), 'not counted');
  assert_eq(true, call('otp_verify', ['email' => 'w@mail.com', 'code' => $code])['ok']);
  assert_eq(true, call('login', ['email' => 'w@mail.com', 'password' => 'victimpw22'])['ok']);
  assert_eq(false, call('login', ['email' => 'w@mail.com', 'password' => 'attackerpw1'])['ok']);
}
