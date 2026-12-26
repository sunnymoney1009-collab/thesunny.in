<?php
// Profile, password change, own sessions and login history.
function pf_login(string $email = 'sunny@mail.com', string $pass = 'secret123'): string {
  $r = call('login', ['email' => $email, 'password' => $pass]);
  assert_true(!empty($r['ok']), 'login failed');
  return $GLOBALS['TS_COOKIE_OUT']['ts_sess'];
}
function pf_as(string $cookie): array { $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $cookie]; return current_user(); }

function test_profile_save_updates_name_and_mobile() {
  signed_up_verified(); $u = pf_as(pf_login());
  $r = call('profile_save', $u, ['name' => "New\nName", 'mobile' => '98765 43211']);
  assert_eq(true, $r['ok']);
  $row = user_by_email('sunny@mail.com');
  assert_eq('New Name', $row['name']); assert_eq('+919876543211', $row['mobile']);
}
function test_profile_save_rejects_bad_mobile() {
  signed_up_verified(); $u = pf_as(pf_login());
  assert_eq(false, call('profile_save', $u, ['name' => 'Sunny', 'mobile' => '123'])['ok']);
  assert_eq(false, call('profile_save', $u, ['name' => 'S', 'mobile' => '9876543210'])['ok']);
}
function test_password_change_needs_current() {
  signed_up_verified(); $u = pf_as(pf_login());
  $r = call('password_change', $u, ['current' => 'nope', 'password' => 'newsecret1', 'password2' => 'newsecret1']);
  assert_eq(false, $r['ok']); assert_eq('Current password is not right.', $r['msg']);
  assert_eq(false, call('password_change', $u, ['current' => 'secret123', 'password' => 'short', 'password2' => 'short'])['ok']);
  assert_eq(false, call('password_change', $u, ['current' => 'secret123', 'password' => 'newsecret1', 'password2' => 'other12345'])['ok']);
}
function test_password_change_keeps_current_session_ends_others() {
  signed_up_verified(); $c1 = pf_login(); $c2 = pf_login();
  $u = pf_as($c1);
  assert_eq(true, call('password_change', $u, ['current' => 'secret123', 'password' => 'newsecret1', 'password2' => 'newsecret1'])['ok']);
  assert_eq('sunny@mail.com', pf_as($c1)['email']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $c2]; assert_eq(null, current_user());
  assert_true(password_verify('newsecret1', user_by_email('sunny@mail.com')['pass_hash']));
}
function test_sessions_mine_lists_device() {
  signed_up_verified();
  $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120';
  $c = pf_login(); unset($_SERVER['HTTP_USER_AGENT']);
  $u = pf_as($c); $r = call('sessions_mine', $u);
  $cur = array_values(array_filter($r, fn($s) => $s['current'])); assert_eq(1, count($cur)); assert_eq('Chrome on Windows', $cur[0]['device']);
  assert_true(is_int($r[0]['id']));
}
function test_end_session_of_other_user_refused() {
  signed_up_verified('a@mail.com'); signed_up_verified('b@mail.com');
  $cb = pf_login('b@mail.com'); $ca = pf_login('a@mail.com');
  $bid = (int)db()->query("SELECT rowid FROM sessions WHERE id_hash = '" . hash('sha256', $cb) . "'")->fetchColumn();
  $ua = pf_as($ca);
  $r = call('session_end', $ua, $bid);
  assert_eq(false, $r['ok']); assert_eq('Session not found.', $r['msg']);
  assert_eq('b@mail.com', pf_as($cb)['email']);
}
function test_end_others_keeps_current() {
  signed_up_verified(); $c1 = pf_login(); $c2 = pf_login(); $c3 = pf_login();
  $u = pf_as($c2);
  assert_eq(true, call('sessions_end_others', $u)['ok']);
  assert_eq('sunny@mail.com', pf_as($c2)['email']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $c1]; assert_eq(null, current_user());
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $c3]; assert_eq(null, current_user());
}
function test_end_session_current_logs_out() {
  signed_up_verified(); $c = pf_login(); $u = pf_as($c);
  $id = call('sessions_mine', $u)[0]['id'];
  assert_eq(true, call('session_end', $u, $id)['ok']);
  assert_eq(null, current_user());
}
function test_logins_mine_only_own() {
  signed_up_verified('a@mail.com'); signed_up_verified('b@mail.com');
  call('login', ['email' => 'b@mail.com', 'password' => 'wrongwrong']);
  $ca = pf_login('a@mail.com'); $u = pf_as($ca);
  $rows = call('logins_mine', $u);
  assert_eq(2, count($rows), 'otp + login'); assert_eq(true, (bool)$rows[0]['ok']);
  assert_true(array_key_exists('device', $rows[0]) && array_key_exists('reason', $rows[0]));
}
function test_device_label_cases() {
  assert_eq('Edge on Windows', device_label('Mozilla/5.0 (Windows NT 10.0) Chrome/120 Edg/120'));
  assert_eq('Chrome on Android', device_label('Mozilla/5.0 (Linux; Android 13) Chrome/120 Mobile'));
  assert_eq('Safari on iOS', device_label('Mozilla/5.0 (iPhone; CPU iPhone OS 17) AppleWebKit Version/17 Safari/604'));
  assert_eq('Firefox on Linux', device_label('Mozilla/5.0 (X11; Linux x86_64; rv:120) Gecko/20100101 Firefox/120'));
  assert_eq('Unknown device', device_label(''));
}
function test_profile_routes_need_login() {
  foreach (['/api/sessions', '/api/logins'] as $p) assert_eq(401, call(fn() => route('GET', $p))['_status'] ?? 200);
}
