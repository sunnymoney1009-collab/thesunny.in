<?php
function aud_rows(): array { return db()->query('SELECT actor, action, target FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_NUM); }
function post_admin(string $path, array $b = []): array { $GLOBALS['TS_BODY'] = $b; return call('route', 'POST', "/api/admin/$path"); }

function test_every_admin_post_route_is_in_the_audited_map() {
  $map = array_keys(admin_post_routes()); $n = 0;
  foreach (array_keys(routes()) as $k) {
    if (strpos($k, 'POST /api/admin/') !== 0 || $k === 'POST /api/admin/login') continue;
    $n++; assert_true(in_array(substr($k, 5), $map, true), "$k not in admin_post_routes");
  }
  assert_eq(count($map), $n);
  assert_true(in_array('/api/admin/user-role', $map, true));
}
function test_admin_actions_write_audit_rows() {
  admin_in(); $u = mkuser(['email' => 't@x.co']); $id = (int)$u['id'];
  assert_eq(true, post_admin('plan-toggle', ['id' => 1])['ok']);
  assert_eq(true, post_admin('user-extend', ['id' => $id, 'days' => 5])['ok']);
  assert_eq(true, post_admin('user-block', ['id' => $id, 'on' => 1])['ok']);
  assert_eq(true, post_admin('settings', ['trial_days' => '90'])['ok']);
  assert_eq(true, post_admin('notify', ['user_id' => $id, 'text' => 'Hello'])['ok']);
  assert_eq(true, post_admin('user-role', ['id' => $id, 'role' => 'project_admin', 'projects' => ['hrms']])['ok']);
  assert_eq(true, post_admin('sub-revoke', ['id' => $id, 'slug' => 'hrms'])['ok']);
  $adm = db()->query('SELECT id FROM admin')->fetchColumn(); $a = "admin:$adm";
  assert_eq([[$a, 'admin_login_ok', ''], [$a, 'plan-toggle', 'id=1'], [$a, 'user-extend', "id=$id"], [$a, 'user-block', "id=$id"], [$a, 'settings', ''],
    [$a, 'notify', "user_id=$id"], [$a, 'user-role', "id=$id"], [$a, 'sub-revoke', "id=$id"]], aud_rows());
}
function test_failed_action_not_audited() {
  admin_in(); $before = count(aud_rows());
  assert_eq(false, post_admin('user-extend', ['id' => 1, 'days' => 0])['ok']);
  assert_eq($before, count(aud_rows()));
}
function test_unauthenticated_post_not_audited() {
  assert_eq(401, post_admin('plan-toggle', ['id' => 1])['_status']); assert_eq(0, count(aud_rows()));
}
function test_admin_login_fail_audited() {
  $s = mkadmin();
  call('admin_login', ['user' => 'nobody', 'password' => 'x', 'code' => '1']);
  call('admin_login', ['user' => 'owner', 'password' => 'bad', 'code' => '1']);
  call('admin_login', ['user' => 'owner', 'password' => 'adminpass1', 'code' => totp_now($s)]);
  assert_eq([['admin:?', 'admin_login_fail', ''], ['admin:1', 'admin_login_fail', ''], ['admin:1', 'admin_login_ok', '']], aud_rows());
}
function test_audit_route_lists_newest_first() {
  admin_in(); post_admin('plan-toggle', ['id' => 1]);
  $r = call('route', 'GET', '/api/admin/audit'); assert_eq('plan-toggle', $r['audit'][0]['action']); assert_eq('admin_login_ok', $r['audit'][1]['action']);
}
function test_user_role_assigns_projects() {
  $u = mkuser(); $id = (int)$u['id'];
  assert_eq(false, call('user_set_role', $id, 'project_admin', ['remote-portal'])['ok']);
  assert_eq(false, call('user_set_role', $id, 'root', [])['ok']);
  assert_eq(false, call('user_set_role', 999, 'customer', [])['ok']);
  assert_eq(true, call('user_set_role', $id, 'project_admin', ['hrms', 'gst-bill'])['ok']);
  assert_eq(['gst-bill', 'hrms'], db()->query("SELECT project_slug FROM project_admins WHERE user_id = $id ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN));
  assert_eq('project_admin', db()->query("SELECT role FROM users WHERE id = $id")->fetchColumn());
  call('user_set_role', $id, 'project_admin', ['hrms']);
  assert_eq(1, (int)db()->query("SELECT COUNT(*) FROM project_admins WHERE user_id = $id")->fetchColumn());
  call('user_set_role', $id, 'customer', ['hrms']);
  assert_eq([0, 'customer'], [(int)db()->query("SELECT COUNT(*) FROM project_admins WHERE user_id = $id")->fetchColumn(), db()->query("SELECT role FROM users WHERE id = $id")->fetchColumn()]);
}
function test_users_list_has_mobile_role_last_login() {
  $u = mkuser(); $id = (int)$u['id']; db()->exec("UPDATE users SET mobile = '+919876543210' WHERE id = $id");
  db()->exec("INSERT INTO login_history (user_id, email, ok, reason, at) VALUES ($id, 'a', 1, '', 100), ($id, 'a', 1, '', 300), ($id, 'a', 0, 'x', 500)");
  $r = call('users_list', [])['users'][0]; assert_eq(['+919876543210', 'customer', 300], [$r['mobile'], $r['role'], (int)$r['last_login']]);
}
function test_report_counts_per_month() {
  date_default_timezone_set('Asia/Kolkata'); $GLOBALS['TS_NOW'] = strtotime('2026-12-15 12:00');
  $t = fn($d) => strtotime("$d 12:00");
  mkuser(['created_at' => $t('2026-12-02'), 'verified_at' => $t('2026-12-03')]);
  mkuser(['created_at' => $t('2026-12-20'), 'verified_at' => null]);
  mkuser(['created_at' => $t('2026-10-05'), 'verified_at' => $t('2026-11-01')]);
  mkuser(['created_at' => $t('2025-12-31'), 'verified_at' => $t('2025-12-31')]);   // 12 months back: outside (window starts 2026-01)
  $u = mkuser(['created_at' => $t('2026-09-01'), 'verified_at' => null]); $ins = db()->prepare("INSERT INTO payments (user_id, plan_id, amount_paise, method, status, created_at) VALUES (?,?,?,'manual',?,?)");
  $ins->execute([$u['id'], 1, 49900, 'paid', $t('2026-12-05')]); $ins->execute([$u['id'], 1, 10050, 'paid', $t('2026-10-31')]); $ins->execute([$u['id'], 1, 99900, 'failed', $t('2026-12-06')]);
  $r = call('report_monthly'); assert_eq(12, count($r)); assert_eq('2026-01', $r[0]['month']); assert_eq('2026-12', $r[11]['month']);
  $by = array_column($r, null, 'month');
  assert_eq([2, 1, 1, 499], [$by['2026-12']['signups'], $by['2026-12']['verified'], $by['2026-12']['paid'], $by['2026-12']['revenue_rupees']]);
  assert_eq([1, 0, 1, 100.5], [$by['2026-10']['signups'], $by['2026-10']['verified'], $by['2026-10']['paid'], $by['2026-10']['revenue_rupees']]);
  assert_eq([1, 1, 0, 0], [$by['2026-09']['signups'], $by['2026-11']['verified'], $by['2026-09']['paid'], $by['2026-09']['revenue_rupees']]);
}
function test_report_route_needs_admin() {
  assert_eq(401, call('route', 'GET', '/api/admin/report')['_status']); admin_in(); assert_eq(12, count(call('route', 'GET', '/api/admin/report')['months']));
}
function test_usage_by_project() {
  $a = mkuser(); $b = mkuser(); $t = now(); $i = db()->prepare('INSERT INTO usage (user_id, project_slug, day, hits, last_at) VALUES (?,?,?,?,?)');
  $i->execute([$a['id'], 'hrms', '2026-01-01', 3, $t - 100]); $i->execute([$a['id'], 'hrms', '2026-01-02', 2, $t - 50]); $i->execute([$b['id'], 'hrms', '2026-01-01', 1, $t - 30 * 86400]);
  $r = call('usage_by_project'); assert_eq([['slug' => 'hrms', 'users' => 2, 'hits' => 6, 'active_7d' => 1]], $r);
}
function test_logins_admin_filter() {
  db()->exec("INSERT INTO login_history (user_id, email, ok, reason, at) VALUES (1,'a@x.co',1,'',1),(2,'b@x.co',0,'bad',2)");
  assert_eq(2, count(call('logins_admin', [])['logins'])); assert_eq(['b@x.co'], array_column(call('logins_admin', ['q' => 'B@X'])['logins'], 'email'));
}
function csv_of(): string { try { call('route', 'GET', '/api/admin/users.csv'); } catch (TextOut $t) { return $t->text; } return ''; }
function test_csv_neutralises_formulas() {
  admin_in(); mkuser(['name' => '=HYPERLINK("http://x")', 'email' => 'f@x.co']); mkuser(['name' => 'Rao, "Sam"', 'email' => 'g@x.co']);
  mkuser(['name' => '@a', 'email' => '-h@x.co']); mkuser(['name' => "\tt", 'email' => '+i@x.co']);
  $rows = array_map(fn($l) => str_getcsv($l, ',', '"', ''), explode("\r\n", rtrim(csv_of(), "\r\n"))); 
  assert_eq(['id', 'name', 'email', 'mobile', 'role', 'state', 'trial_ends', 'plan', 'plan_ends', 'created'], $rows[0]);
  assert_eq('\'=HYPERLINK("http://x")', $rows[1][1]); assert_eq('Rao, "Sam"', $rows[2][1]);
  assert_eq(["'@a", "'-h@x.co"], [$rows[3][1], $rows[3][2]]); assert_eq(["'\tt", "'+i@x.co"], [$rows[4][1], $rows[4][2]]);
  assert_true(strpos(csv_of(), '"Rao, ""Sam"""') !== false, 'quoted');
}
function test_csv_headers_and_dates() {
  admin_in(); $GLOBALS['TS_NOW'] = strtotime('2026-12-25 10:00'); date_default_timezone_set('Asia/Kolkata');
  mkuser(['trial_ends' => strtotime('2027-01-10 10:00'), 'created_at' => strtotime('2026-12-01 10:00')]);
  try { call('route', 'GET', '/api/admin/users.csv'); } catch (TextOut $t) {
    assert_eq('text/csv; charset=utf-8', $t->type);
    assert_eq(['Content-Disposition' => 'attachment; filename="thesunny-users-2026-12-25.csv"', 'Cache-Control' => 'no-store'], $t->headers);
    $r = str_getcsv(explode("\r\n", $t->text)[1], ',', '"', ''); assert_eq(['2027-01-10', '', '', '2026-12-01'], [$r[6], $r[7], $r[8], $r[9]]); return;
  }
  throw new Exception('no TextOut');
}
function test_csv_needs_admin() { assert_eq(401, call('route', 'GET', '/api/admin/users.csv')['_status']); }
function test_site_whatsapp_public() {
  assert_eq('', call('route', 'GET', '/api/site')['whatsapp']);
  admin_in(); $x = post_admin('settings', ['trial_days' => '90', 'whatsapp' => '+91 98765-43210']); assert_eq(true, $x['ok'], json_encode($x));
  $GLOBALS['TS_COOKIE_IN'] = []; $r = call('route', 'GET', '/api/site'); assert_eq([true, '919876543210'], [$r['ok'], $r['whatsapp']]);
  assert_eq('919876543210', call('settings_get')['settings']['whatsapp']);
}
function test_settings_rejects_short_whatsapp() {
  foreach (['12345', '1234567890123456', '98765abc43210'] as $w) assert_eq('WhatsApp number needs 10–15 digits.', call('settings_save', ['trial_days' => '90', 'whatsapp' => $w])['msg']);
  assert_eq(true, call('settings_save', ['trial_days' => '90', 'whatsapp' => ''])['ok']); assert_eq('', whatsapp_number());
}
