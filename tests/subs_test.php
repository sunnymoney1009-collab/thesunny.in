<?php
function sub_user(int $id): array { $st = db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$id]); return $st->fetch(); }
function sub_row(int $uid, string $slug) { $st = db()->prepare('SELECT * FROM subscriptions WHERE user_id = ? AND project_slug = ?'); $st->execute([$uid, $slug]); return $st->fetch(); }
function test_account_mode_existing_trial_user_unchanged() {
  $u = mkuser(); $a = project_access($u, 'gst-bill');
  assert_eq('trial', $a['state']); assert_eq(1, $a['days_left']); assert_true(allowed($u, 'gst-bill'));
  assert_eq('account', trial_mode());
}
function test_account_mode_expired() {
  $u = mkuser(['trial_ends' => now() - 1]); $a = project_access($u, 'gst-bill');
  assert_eq('expired', $a['state']); assert_eq(0, $a['days_left']); assert_true(!allowed($u, 'gst-bill'));
}
function test_project_mode_needs_activation() {
  setting_set('trial_mode', 'project'); $u = mkuser(); $a = project_access($u, 'gst-bill');
  assert_eq('none', $a['state']); assert_true($a['can_activate']); assert_true(!allowed($u, 'gst-bill'));
}
function test_activate_gives_trial_days() {
  setting_set('trial_mode', 'project'); $u = mkuser();
  assert_eq(true, call('project_activate', $u, 'gst-bill')['ok']);
  $r = sub_row((int)$u['id'], 'gst-bill'); assert_eq('trial', $r['status']); assert_eq(90 * 86400, (int)$r['ends'] - now());
  assert_eq('trial', project_access($u, 'gst-bill')['state']); assert_true(allowed($u, 'gst-bill'));
  assert_eq(false, call('project_activate', $u, 'gst-bill')['ok'], 'second while running');
}
function test_activate_twice_refused_after_expiry() {
  setting_set('trial_mode', 'project'); $u = mkuser(); project_activate($u, 'hrms');
  $GLOBALS['TS_NOW'] = now() + 91 * 86400;
  $r = project_activate($u, 'hrms'); assert_eq(false, $r['ok']); assert_eq('The free trial for this project was already used.', $r['msg']);
  $a = project_access($u, 'hrms'); assert_eq('expired', $a['state']); assert_true(!$a['can_activate']);
}
function test_activate_case_project_refused() {
  setting_set('trial_mode', 'project'); $u = mkuser();
  assert_eq(false, project_activate($u, 'remote-portal')['ok']); assert_eq(false, project_activate($u, 'nope')['ok']);
  assert_eq('locked', project_access($u, 'remote-portal')['state']);
  db()->exec("UPDATE projects SET trial_eligible = 0 WHERE slug = 'tview'"); assert_eq(false, project_activate($u, 'tview')['ok']);
  assert_true(!project_access($u, 'tview')['can_activate']);
}
function test_activate_in_account_mode_creates_no_row() {
  $u = mkuser(); $r = project_activate($u, 'gst-bill'); assert_eq(true, $r['ok']); assert_eq('Already open with your account trial.', $r['msg']);
  assert_eq(false, sub_row((int)$u['id'], 'gst-bill'));
}
function test_revoked_beats_trial_and_plan() {
  $p = mkplan(['gst-bill']); $u = mkuser(['plan_id' => $p, 'plan_ends' => now() + 86400]);
  assert_eq(true, sub_revoke((int)$u['id'], 'gst-bill')['ok']);
  assert_eq('revoked', project_access($u, 'gst-bill')['state']); assert_true(!allowed($u, 'gst-bill'));
  assert_eq('trial', project_access($u, 'hrms')['state'], 'other project untouched');
}
function test_restore_after_revoke() {
  $u = mkuser(); sub_revoke((int)$u['id'], 'gst-bill'); $e = (int)sub_row((int)$u['id'], 'gst-bill')['ends'];
  assert_eq(true, sub_restore((int)$u['id'], 'gst-bill')['ok']);
  $r = sub_row((int)$u['id'], 'gst-bill'); assert_eq('trial', $r['status']); assert_eq($e, (int)$r['ends']);
  assert_eq('trial', project_access($u, 'gst-bill')['state']);
  assert_eq(false, sub_restore((int)$u['id'], 'hrms')['ok'], 'nothing to restore');
}
function test_extend_creates_or_extends_row() {
  $u = mkuser(); $id = (int)$u['id'];
  assert_eq(false, sub_extend($id, 'gst-bill', 0)['ok']); assert_eq(false, sub_extend($id, 'gst-bill', 3651)['ok']);
  sub_extend($id, 'gst-bill', 10); $r = sub_row($id, 'gst-bill');
  assert_eq(['trial', now(), now() + 10 * 86400], [$r['status'], (int)$r['starts'], (int)$r['ends']]);
  sub_extend($id, 'gst-bill', 5); assert_eq(now() + 15 * 86400, (int)sub_row($id, 'gst-bill')['ends']);
  db()->exec("UPDATE subscriptions SET status='active' WHERE user_id = $id"); sub_extend($id, 'gst-bill', 1);
  assert_eq('active', sub_row($id, 'gst-bill')['status']);
}
function test_user_revoke_trial() {
  $u = mkuser(); user_revoke_trial((int)$u['id']);
  assert_eq('expired', project_access(sub_user((int)$u['id']), 'gst-bill')['state']);
}
function test_plan_gives_active_and_rows() {
  $p = mkplan(['gst-bill', 'hrms']); $u = mkuser(['trial_ends' => now() - 1]);
  assert_eq(true, user_set_plan((int)$u['id'], $p)['ok']); $u = sub_user((int)$u['id']);
  $a = project_access($u, 'gst-bill'); assert_eq('active', $a['state']); assert_eq((int)$u['plan_ends'], $a['ends']);
  assert_eq('expired', project_access($u, 'tview')['state']);
  foreach (['gst-bill', 'hrms'] as $s) { $r = sub_row((int)$u['id'], $s); assert_eq('active', $r['status']); assert_eq($p, (int)$r['plan_id']); assert_eq((int)$u['plan_ends'], (int)$r['ends']); }
  assert_eq(false, sub_row((int)$u['id'], 'tview'));
}
function test_usage_touch_counts_once_per_5_min() {
  $u = mkuser(); $id = (int)$u['id']; $GLOBALS['TS_NOW'] = 1800000000;
  usage_touch($id, 'gst-bill'); $GLOBALS['TS_NOW'] += 100; usage_touch($id, 'gst-bill'); $GLOBALS['TS_NOW'] += 201; usage_touch($id, 'gst-bill');
  $r = db()->query("SELECT * FROM usage WHERE user_id = $id")->fetch();
  assert_eq(2, (int)$r['hits']); assert_eq(1800000301, (int)$r['last_at']); assert_eq(date('Y-m-d', 1800000000), $r['day']);
}
function test_auth_check_records_usage() {
  signed_up_verified(); call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  assert_eq(204, call('auth_check', 'bill.thesunny.in')['_status']);
  assert_eq(['gst-bill', 1], [db()->query('SELECT project_slug FROM usage')->fetchColumn(), (int)db()->query('SELECT hits FROM usage')->fetchColumn()]);
  db()->exec('UPDATE users SET trial_ends = 1'); call('auth_check', 'hrms.thesunny.in');
  assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM usage')->fetchColumn(), 'denied is not recorded');
}
function test_recent_projects_order() {
  $u = mkuser(); $id = (int)$u['id']; $GLOBALS['TS_NOW'] = 1800000000;
  usage_touch($id, 'hrms'); $GLOBALS['TS_NOW'] += 10; usage_touch($id, 'gst-bill'); $GLOBALS['TS_NOW'] += 10; usage_touch($id, 'tview'); $GLOBALS['TS_NOW'] += 400; usage_touch($id, 'hrms');
  assert_eq(['hrms', 'tview', 'gst-bill'], recent_projects($id)); assert_eq(['hrms'], recent_projects($id, 1));
}
function test_project_mode_reminder_per_project() {
  setting_set('trial_mode', 'project'); $u = mkuser(['trial_ends' => now() - 1]);
  db()->prepare("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends) VALUES (?, 'gst-bill', 'trial', ?, ?)")->execute([$u['id'], now() - 100, now() + 7 * 86400 - 60]);
  assert_eq(1, reminders_run()['sent']); assert_eq('Your GST Bill trial ends in 7 days', $GLOBALS['TS_MAIL_FAKE'][0][1]);
  assert_eq(0, reminders_run()['sent'], 'second run');
}
function test_settings_rejects_bad_trial_mode() {
  $r = settings_save(['trial_days' => '90', 'trial_mode' => 'weekly']); assert_eq(false, $r['ok']); assert_eq('Trial mode must be account or project.', $r['msg']);
  assert_eq('account', setting('trial_mode'));
  assert_eq(true, settings_save(['trial_days' => '90', 'trial_mode' => 'project'])['ok']); assert_eq('project', settings_get()['settings']['trial_mode']);
  settings_save(['trial_days' => '90']); assert_eq('project', setting('trial_mode'), 'absent keeps value');
}
function test_admin_user_detail_has_no_pass_hash() {
  $u = mkuser(['pass_hash' => 'SECRETHASH']); $id = (int)$u['id']; sub_extend($id, 'gst-bill', 3); usage_touch($id, 'gst-bill');
  db()->prepare("INSERT INTO login_history (user_id, email, ok, reason, ip, ua, at) VALUES (?, 'a@b.c', 1, 'ok', '1.1.1.1', 'x', ?)")->execute([$id, now()]);
  $r = admin_user_detail($id); assert_eq(true, $r['ok']);
  assert_true(!array_key_exists('pass_hash', $r['user'])); assert_true(strpos(json_encode($r), 'SECRETHASH') === false);
  assert_eq(1, count($r['subs'])); assert_eq(1, count($r['logins'])); assert_eq(['project_slug' => 'gst-bill', 'days' => 1, 'hits' => 1, 'last_at' => now()], $r['usage'][0]);
  assert_eq([], $r['admin_slugs']);
  assert_eq(false, admin_user_detail(99999)['ok']);
}
function test_admin_sub_routes_need_admin() {
  assert_eq(401, call('route', 'POST', '/api/admin/sub-revoke')['_status']); assert_eq(401, call('route', 'GET', '/api/admin/user')['_status']);
  login_as(); assert_eq(401, call('route', 'POST', '/api/admin/sub-extend')['_status']);
}
function test_me_has_access_fields() {
  signed_up_verified(); call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  $m = call('me'); assert_eq(['account', 0, 'customer'], [$m['trial_mode'], $m['unread'], $m['role']]);
  assert_eq('trial', $m['projects'][0]['access']['state']); assert_true(array_key_exists('blurb', $m['projects'][0]) && array_key_exists('trial_eligible', $m['projects'][0]));
  assert_true(array_key_exists('mobile', $m) && is_array($m['recent']));
}
