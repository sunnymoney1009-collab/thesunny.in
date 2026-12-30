<?php
function mkadmin(): string { $s = b32_random(); db()->prepare('INSERT INTO admin (user, pass_hash, totp_secret) VALUES (?,?,?)')->execute(['owner', password_hash('adminpass1', PASSWORD_DEFAULT), $s]); return $s; }
function admin_in(): string {
  $s = mkadmin(); $r = call('admin_login', ['user' => 'owner', 'password' => 'adminpass1', 'code' => totp_now($s)]);
  $GLOBALS['TS_COOKIE_IN']['ts_admin'] = $GLOBALS['TS_COOKIE_OUT']['ts_admin']; $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => $r['csrf']]; return $s;
}
function test_admin_needs_code() {
  $s = mkadmin();
  assert_eq(false, call('admin_login', ['user' => 'owner', 'password' => 'adminpass1', 'code' => '000000'])['ok']);
  assert_eq(false, call('admin_login', ['user' => 'owner', 'password' => 'wrong', 'code' => totp_now($s)])['ok']);
  assert_eq(true, call('admin_login', ['user' => 'owner', 'password' => 'adminpass1', 'code' => totp_now($s)])['ok']);
}
function test_admin_login_rate_limited() {
  $s = mkadmin(); for ($i = 0; $i < 5; $i++) call('admin_login', ['user' => 'owner', 'password' => 'x', 'code' => '1']);
  assert_eq(false, call('admin_login', ['user' => 'owner', 'password' => 'adminpass1', 'code' => totp_now($s)])['ok']);
}
function test_member_session_cannot_call_admin() { login_as(); assert_eq(401, call('route', 'GET', '/api/admin/users')['_status']); }
function test_admin_route_needs_csrf() { admin_in(); $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad']; assert_eq(403, call('route', 'POST', '/api/admin/plan-toggle')['_status']); }
function test_plan_save_rejects_case_slug() {
  assert_eq(false, call('plan_save', ['name' => 'X', 'price_rupees' => '100', 'days' => '30', 'projects' => ['remote-portal'], 'active' => '1'])['ok']);
}
function test_plan_save_create_and_edit() {
  $r = call('plan_save', ['name' => 'Quarterly', 'price_rupees' => '1299', 'days' => '90', 'projects' => ['gst-bill', 'hrms'], 'active' => '1', 'sort' => '3']);
  assert_eq(true, $r['ok']); $id = $r['id'];
  call('plan_save', ['id' => $id, 'name' => 'Quarter', 'price_rupees' => '1199.50', 'days' => '91', 'projects' => ['gst-bill'], 'active' => '0', 'sort' => '3']);
  $p = db()->query("SELECT * FROM plans WHERE id = $id")->fetch();
  assert_eq(['Quarter', 119950, 91, '["gst-bill"]', 0], [$p['name'], (int)$p['price_paise'], (int)$p['days'], $p['projects_json'], (int)$p['active']]);
}
function test_plan_save_bad_days() { assert_eq(false, call('plan_save', ['name' => 'X', 'price_rupees' => '1', 'days' => '0', 'projects' => ['gst-bill']])['ok']); }
function test_extend_trial_on_expired_user_counts_from_now() {
  $u = mkuser(['trial_ends' => now() - 50 * 86400]); call('user_extend_trial', (int)$u['id'], 10);
  assert_eq(now() + 10 * 86400, (int)db()->query("SELECT trial_ends FROM users WHERE id = {$u['id']}")->fetchColumn());
}
function test_extend_trial_on_active_user_adds() {
  $u = mkuser(['trial_ends' => now() + 5 * 86400]); call('user_extend_trial', (int)$u['id'], 10);
  assert_eq(now() + 15 * 86400, (int)db()->query("SELECT trial_ends FROM users WHERE id = {$u['id']}")->fetchColumn());
}
function test_manual_payment_sets_plan() {
  $u = mkuser(['trial_ends' => now() - 1]);
  $r = call('payment_add_manual', ['user_id' => $u['id'], 'plan_id' => 1, 'amount_rupees' => '499', 'ref' => 'UPI 123']);
  assert_eq(true, $r['ok']);
  $u2 = db()->query("SELECT * FROM users WHERE id = {$u['id']}")->fetch();
  assert_eq([1, now() + 30 * 86400], [(int)$u2['plan_id'], (int)$u2['plan_ends']]);
  assert_eq(49900, (int)db()->query('SELECT amount_paise FROM payments')->fetchColumn());
  assert_true(allowed($u2, 'hrms'), 'access after payment');
}
function test_user_block_and_list_filter() {
  $u = mkuser(['email' => 'blockme@x.co']); call('user_block', (int)$u['id'], true);
  $l = call('users_list', ['state' => 'blocked'])['users']; assert_eq(['blockme@x.co'], array_column($l, 'email'));
  $l = call('users_list', ['q' => 'BLOCKME'])['users']; assert_eq(1, count($l));
}
function test_settings_trial_days_bounds() {
  assert_eq(false, call('settings_save', ['trial_days' => '0'])['ok']); assert_eq(false, call('settings_save', ['trial_days' => '366'])['ok']);
  assert_eq(true, call('settings_save', ['trial_days' => '60', 'reminders' => 'off'])['ok']);
  assert_eq(['60', 'off'], [setting('trial_days'), setting('reminders')]);
}
function test_admin_routes_work_with_session() { admin_in(); $r = call('route', 'GET', '/api/admin/plans'); assert_eq(3, count($r['plans'])); }
