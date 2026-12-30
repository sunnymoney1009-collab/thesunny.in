<?php
function mkuser(array $f = []): array {
  $d = ['name' => 'U', 'email' => 'u' . random_int(1, 1e9) . '@x.co', 'pass_hash' => 'x', 'verified_at' => now() - 10, 'trial_ends' => now() + 86400,
        'plan_id' => null, 'plan_ends' => null, 'blocked' => 0, 'created_at' => now()];
  $u = array_merge($d, $f);
  db()->prepare('INSERT INTO users (name,email,pass_hash,verified_at,trial_ends,plan_id,plan_ends,blocked,created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute(array_values($u));
  $st = db()->prepare('SELECT * FROM users WHERE email = ?'); $st->execute([$u['email']]); return $st->fetch();
}
function mkplan(array $slugs, int $active = 1): int {
  db()->prepare('INSERT INTO plans (name, price_paise, days, projects_json, active, sort) VALUES (?,?,?,?,?,9)')->execute(['P', 100, 30, json_encode($slugs), $active]);
  return (int)db()->lastInsertId();
}
function test_host_slug_map() {
  assert_eq('gst-bill', host_slug('bill.thesunny.in')); assert_eq('tview', host_slug('TVIEW.thesunny.in'));
  assert_eq('endosmart-erp', host_slug('erp.thesunny.in:443'));
  assert_eq(null, host_slug('remote.thesunny.in'), 'MeshCentral has its own login, no membership gate'); assert_eq(null, host_slug('tally.thesunny.in'));
  assert_eq(null, host_slug('evil.com')); assert_eq(null, host_slug('mail.thesunny.in')); assert_eq(null, host_slug('bill.thesunny.in.evil.com'));
}
function test_trial_user_allowed_all_demos() {
  $u = mkuser(); foreach (['gst-bill', 'pc-remote', 'hrms', 'endosmart-erp', 'tview'] as $s) assert_true(allowed($u, $s), "denied $s");
}
function test_case_slug_never_allowed() { $u = mkuser(); assert_true(!allowed($u, 'tally-backup')); assert_true(!allowed($u, 'tally-web')); assert_true(!allowed($u, 'nope')); }
function test_expired_trial_refused() { $u = mkuser(['trial_ends' => now() - 1]); assert_true(!allowed($u, 'gst-bill')); assert_eq('expired', user_status($u)['state']); }
function test_unverified_refused() { $u = mkuser(['verified_at' => null, 'trial_ends' => null]); assert_true(!allowed($u, 'gst-bill')); assert_eq('unverified', user_status($u)['state']); }
function test_paid_plan_allows_listed_slug_only() {
  $p = mkplan(['gst-bill']); $u = mkuser(['trial_ends' => now() - 1, 'plan_id' => $p, 'plan_ends' => now() + 86400]);
  assert_true(allowed($u, 'gst-bill')); assert_true(!allowed($u, 'hrms')); assert_eq('active', user_status($u)['state']);
}
function test_inactive_plan_still_valid_until_plan_ends() {
  $p = mkplan(['hrms'], 0); $u = mkuser(['trial_ends' => now() - 1, 'plan_id' => $p, 'plan_ends' => now() + 86400]);
  assert_true(allowed($u, 'hrms'));
}
function test_blocked_user_refused() { $u = mkuser(['blocked' => 1]); assert_true(!allowed($u, 'gst-bill')); assert_eq('blocked', user_status($u)['state']); }
function test_days_left() { $u = mkuser(['trial_ends' => now() + 90 * 86400]); assert_eq(90, user_status($u)['days_left']); }
function test_auth_check_codes_and_no_store() {
  $r = call('auth_check', 'bill.thesunny.in'); assert_eq(401, $r['_status'], 'no session');
  signed_up_verified(); call('login', ['email' => 'sunny@mail.com', 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  assert_eq(204, call('auth_check', 'bill.thesunny.in')['_status']);
  assert_eq(403, call('auth_check', 'evil.com')['_status']);
  db()->exec('UPDATE users SET trial_ends = 1');
  assert_eq(403, call('auth_check', 'bill.thesunny.in')['_status'], 'expired');
  assert_eq('no-store', $GLOBALS['TS_HEADERS_OUT']['Cache-Control'] ?? '');
}
function test_status_ends_is_latest_valid_access() {
  $p = mkplan(['gst-bill']); $u = mkuser(['trial_ends' => now() + 100 * 86400, 'plan_id' => $p, 'plan_ends' => now() + 30 * 86400]);
  $s = user_status($u); assert_eq('active', $s['state']); assert_eq(100, $s['days_left']);
}
