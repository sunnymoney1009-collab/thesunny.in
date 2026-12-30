<?php
function mkc_cols(string $t): array { return array_column(db()->query("PRAGMA table_info($t)")->fetchAll(), 'name'); }
function mkc_trial_id(): int { return (int)db()->query('SELECT id FROM plans WHERE is_trial_plan = 1')->fetchColumn(); }
function mkc_plan(array $over = []): int {
  $r = plan_save($over + ['name' => 'Starter', 'price_rupees' => '999', 'days' => 30, 'projects' => ['marketing-agent'], 'active' => 1]);
  assert_true($r['ok'], $r['msg'] ?? 'plan_save failed'); return (int)$r['id'];
}

function test_migrate_credits_is_additive_and_idempotent() {
  migrate(db()); migrate(db());
  $c = mkc_cols('plans');
  foreach (MKT_PLAN_LIMITS as $k) assert_true(in_array($k, $c, true), "plans.$k");
  assert_true(in_array('is_trial_plan', $c, true));
  $m = db()->query("SELECT mkt_max_websites, mkt_storage_mb, is_trial_plan FROM plans WHERE name = 'Monthly'")->fetch();
  assert_eq(['mkt_max_websites' => 1, 'mkt_storage_mb' => 500, 'is_trial_plan' => 0], array_map('intval', $m));
  foreach (['mkt_credits', 'mkt_credits_month', 'mkt_grant_at'] as $k) assert_true(in_array($k, mkc_cols('users'), true), "users.$k");
  assert_true(count(mkc_cols('credit_ledger')) >= 10); assert_true(count(mkc_cols('credit_orders')) >= 9);
  $i = db()->query("SELECT sql FROM sqlite_master WHERE name = 'credit_ledger_ref'")->fetchColumn();
  assert_true(str_contains((string)$i, 'UNIQUE') && str_contains((string)$i, 'ref IS NOT NULL'));
}
function test_trial_plan_seeded_once_and_hidden() {
  seed(db()); seed(db());
  assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM plans WHERE is_trial_plan = 1')->fetchColumn());
  $t = db()->query('SELECT * FROM plans WHERE is_trial_plan = 1')->fetch();
  assert_eq(100, (int)$t['mkt_credits_month']); assert_eq(2, (int)$t['mkt_video_month']); assert_eq(0, (int)$t['active']);
  assert_eq('Free/trial', $t['name']); assert_eq('["marketing-agent"]', $t['projects_json']);
  assert_eq(['Monthly', 'Yearly'], array_column(plans_public()['plans'], 'name'));
  $a = mkt_test_member('a@x.in'); $GLOBALS['TS_BODY'] = ['plan_id' => (int)$t['id']];
  foreach (['online_pay' => 'on', 'rzp_key_id' => 'k', 'rzp_key_secret' => 's', 'rzp_webhook_secret' => 'w'] as $k => $v) setting_set($k, $v);
  $r = pay_order(['plan_id' => (int)$t['id']]);
  assert_eq(false, $r['ok']); assert_eq('This plan is not available.', $r['msg']);
}
function test_trial_plan_cannot_be_set_toggled_or_lose_flag() {
  $a = mkt_test_member('a@x.in'); $t = mkc_trial_id();
  assert_eq(['ok' => false, 'msg' => 'The Free/trial plan is applied automatically.'], user_set_plan($a['id'], $t));
  assert_eq(false, plan_toggle($t)['ok']);
  assert_eq(0, (int)db()->query("SELECT active FROM plans WHERE id = $t")->fetchColumn());
  $r = plan_save(['id' => $t, 'name' => 'Free/trial', 'price_rupees' => '0', 'days' => 30, 'projects' => ['marketing-agent'], 'active' => 1]);
  assert_true($r['ok']);
  $row = db()->query("SELECT is_trial_plan, active FROM plans WHERE id = $t")->fetch();
  assert_eq([1, 0], [(int)$row['is_trial_plan'], (int)$row['active']]);
}
function test_user_limits_trial_vs_paid() {
  $a = mkt_test_member('a@x.in');
  assert_eq(1, mkt_user_limits($a['id'])['mkt_max_websites']); assert_eq(false, mkt_user_plan($a['id'])['paid']);
  $p = mkc_plan(['mkt_max_websites' => 2]);
  assert_true(user_set_plan($a['id'], $p)['ok']);
  assert_eq(2, mkt_user_limits($a['id'])['mkt_max_websites']); assert_eq(true, mkt_user_plan($a['id'])['paid']);
  $q = mkc_plan(['name' => 'NoMkt', 'projects' => ['gst-bill'], 'mkt_max_websites' => 5]);
  assert_true(user_set_plan($a['id'], $q)['ok']);
  assert_eq(2, mkt_user_limits($a['id'])['mkt_max_websites'], 'the marketing subscription row still governs');
  assert_true(sub_revoke($a['id'], 'marketing-agent')['ok']);
  assert_eq(1, mkt_user_limits($a['id'])['mkt_max_websites']);
  assert_true(user_set_plan($a['id'], $p, now() - 5)['ok']);
  assert_eq(1, mkt_user_limits($a['id'])['mkt_max_websites']);
}
function mkc_sub(int $uid, string $status, int $ends, ?int $planId): void {
  db()->prepare("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends, plan_id) VALUES (?, 'marketing-agent', ?, ?, ?, ?)
    ON CONFLICT(user_id, project_slug) DO UPDATE SET status = excluded.status, ends = excluded.ends, plan_id = excluded.plan_id")
    ->execute([$uid, $status, now() - 100, $ends, $planId]);
}
function test_user_plan_from_subscription_after_admin_extend() {
  $a = mkt_test_member('a@x.in'); $p = mkc_plan(['mkt_max_websites' => 3]);
  assert_eq(null, db()->query("SELECT plan_id FROM users WHERE id = {$a['id']}")->fetchColumn());
  mkc_sub($a['id'], 'active', now() + 86400 * 30, $p);
  assert_eq(true, mkt_user_plan($a['id'])['paid']);
  assert_eq(3, mkt_user_limits($a['id'])['mkt_max_websites']);
}
function test_user_plan_revoked_subscription_gives_trial_limits() {
  $a = mkt_test_member('a@x.in'); $p = mkc_plan(['mkt_max_websites' => 3]);
  assert_true(user_set_plan($a['id'], $p)['ok']);
  assert_eq(true, mkt_user_plan($a['id'])['paid']);
  assert_true(sub_revoke($a['id'], 'marketing-agent')['ok']);
  assert_eq(false, mkt_user_plan($a['id'])['paid']);
  assert_eq(1, mkt_user_limits($a['id'])['mkt_max_websites']);
}
function test_user_plan_active_subscription_without_plan_id_uses_user_plan() {
  $a = mkt_test_member('a@x.in'); $p = mkc_plan(['mkt_max_websites' => 3]);
  db()->prepare('UPDATE users SET plan_id = ?, plan_ends = ? WHERE id = ?')->execute([$p, now() + 86400, $a['id']]);
  mkc_sub($a['id'], 'active', now() + 86400, null);
  assert_eq(true, mkt_user_plan($a['id'])['paid']);
  assert_eq(3, mkt_user_limits($a['id'])['mkt_max_websites']);
}
function test_user_plan_expired_subscription_is_trial() {
  $a = mkt_test_member('a@x.in'); $p = mkc_plan(['mkt_max_websites' => 3]);
  mkc_sub($a['id'], 'active', now() - 1, $p);
  assert_eq(false, mkt_user_plan($a['id'])['paid']);
}
function test_ws_limits_drive_member_caps() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A Co'); mkt_ws_use($w);
  assert_eq($a['id'], mkt_ws_user($w)); assert_eq(null, mkt_ws_user(0)); assert_eq(null, mkt_ws_user(999));
  assert_true(mkt_site_add('abc.com')['ok']);
  assert_eq('You can add 1 websites on your plan.', mkt_site_add('def.com')['msg']);
  $p = mkc_plan(['mkt_storage_mb' => 1]); user_set_plan($a['id'], $p);
  assert_eq(1, mkt_ws_storage_mb());
  assert_eq(1, mkt_ws_max_brands($a['id']));
  mkt_ws_use(0); assert_eq(2, mkt_ws_max_websites()); assert_eq(500, mkt_ws_storage_mb());
}
function test_plan_save_stores_marketing_limits() {
  $id = mkc_plan(['mkt_credits_month' => 3000, 'mkt_analytics' => 1]);
  $row = array_values(array_filter(plans_list()['plans'], fn($p) => (int)$p['id'] === $id))[0];
  assert_eq(3000, (int)$row['mkt_credits_month']); assert_eq(1, (int)$row['mkt_analytics']); assert_eq(1, (int)$row['mkt_max_brands']);
  $r = plan_save(['id' => $id, 'name' => 'Starter', 'price_rupees' => '999', 'days' => 30, 'projects' => ['marketing-agent'], 'mkt_max_brands' => 4]);
  $row = db()->query("SELECT mkt_credits_month, mkt_max_brands FROM plans WHERE id = $id")->fetch();
  assert_eq([3000, 4], [(int)$row['mkt_credits_month'], (int)$row['mkt_max_brands']]);
  foreach ([-1, 1000001, 'x'] as $bad) {
    $r = plan_save(['name' => 'Bad', 'price_rupees' => '1', 'days' => 30, 'projects' => ['marketing-agent'], 'mkt_video_month' => $bad]);
    assert_eq(false, $r['ok']); assert_eq('Marketing limits must be whole numbers from 0 to 1000000.', $r['msg']);
  }
}

// ---- Task 2: ledger, grants, conversion, member credits API ----
function mkc_ledger(int $uid, string $kind): array {
  $st = db()->prepare('SELECT * FROM credit_ledger WHERE user_id = ? AND kind = ? ORDER BY id'); $st->execute([$uid, $kind]); return $st->fetchAll();
}
function mkc_grant_at(int $uid): ?int { $v = db()->query("SELECT mkt_grant_at FROM users WHERE id = $uid")->fetchColumn(); return $v === null ? null : (int)$v; }

function test_conversion_defaults() {
  assert_eq(17, mkt_credits_from_inr(0.85)); assert_eq(0, mkt_credits_from_inr(0));
  assert_eq(17, mkt_credits_from_usd(0.01));
  setting_set('mkt_credit_margin', '3'); assert_eq(26, mkt_credits_from_inr(0.85));
  assert_eq('0.10', mkt_credit_setting('mkt_credit_inr')); assert_eq('20', mkt_credit_setting('mkt_price_video')); assert_eq('[]', mkt_credit_setting('mkt_credit_packs'));
}
function test_first_tick_grants_trial_credits() {
  $a = mkt_test_member('a@x.in');
  assert_eq(true, mkt_credit_tick($a['id']));
  assert_eq(['total' => 100, 'month' => 100, 'paid' => 0], mkt_balance($a['id']));
  assert_eq(false, mkt_credit_tick($a['id']));
  assert_eq(1, count(mkc_ledger($a['id'], 'grant')));
}
function test_tick_after_30_days_expires_month_then_grants() {
  $GLOBALS['TS_NOW'] = time(); $a = mkt_test_member('a@x.in'); mkt_credit_tick($a['id']);
  assert_eq(['month' => 30, 'paid' => 0], mkt_take($a['id'], 30, 'spend', 'job:1', 'x', 'text', 0.5, null));
  $GLOBALS['TS_NOW'] += 30 * 86400; assert_eq(true, mkt_credit_tick($a['id']));
  assert_eq([-70], array_map(fn($r) => (int)$r['delta'], mkc_ledger($a['id'], 'expire')));
  assert_eq([100, 100], array_map(fn($r) => (int)$r['delta'], mkc_ledger($a['id'], 'grant')));
  assert_eq(100, mkt_balance($a['id'])['month']);
}
function test_late_tick_grants_once() {
  $GLOBALS['TS_NOW'] = time(); $a = mkt_test_member('a@x.in'); mkt_credit_tick($a['id']);
  $GLOBALS['TS_NOW'] += 75 * 86400; assert_eq(true, mkt_credit_tick($a['id']));
  assert_eq(2, count(mkc_ledger($a['id'], 'grant'))); assert_eq(now(), mkc_grant_at($a['id']));
  assert_eq(false, mkt_credit_tick($a['id'])); assert_eq(100, mkt_balance($a['id'])['total']);
}
function test_take_uses_month_then_paid() {
  $a = mkt_test_member('a@x.in'); mkt_credit_tick($a['id']);
  assert_eq(['month' => 80, 'paid' => 0], mkt_take($a['id'], 80, 'spend', 'job:0', 'pre', 'text', 0, null));
  assert_true(mkt_credit_admin($a['id'], 50, 'goodwill')['ok']);
  assert_eq(['month' => 20, 'paid' => 10], mkt_take($a['id'], 30, 'spend', 'job:1', 'x', 'text', 1.5, 7));
  $rows = array_slice(mkc_ledger($a['id'], 'spend'), -2);
  assert_eq([['month', -20], ['paid', -10]], array_map(fn($r) => [$r['bucket'], (int)$r['delta']], $rows));
  assert_eq(['total' => 40, 'month' => 0, 'paid' => 40], mkt_balance($a['id']));
  // spend may push paid negative; other kinds may not
  assert_eq(['month' => 0, 'paid' => 60], mkt_take($a['id'], 60, 'spend', 'job:2', 'x', 'text', 0, null));
  assert_eq(-20, mkt_balance($a['id'])['paid']);
  assert_eq(['month' => 0, 'paid' => 0], mkt_take($a['id'], 5, 'refund', 'job:3', 'x', null, 0, null));
}
function test_purchased_credits_survive_plan_end() {
  $GLOBALS['TS_NOW'] = time(); $a = mkt_test_member('a@x.in'); mkt_credit_tick($a['id']);
  mkt_credit_admin($a['id'], 50, 'bought');
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  $GLOBALS['TS_NOW'] += 31 * 86400;
  assert_eq(false, mkt_credit_tick($a['id']));
  assert_eq(['total' => 50, 'month' => 0, 'paid' => 50], mkt_balance($a['id']));
  assert_eq(1, count(mkc_ledger($a['id'], 'expire'))); assert_eq(false, mkt_credit_tick($a['id']));
  assert_eq(1, count(mkc_ledger($a['id'], 'expire')));
}
function test_expired_with_paid_credits_not_read_only() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co'); mkt_credit_tick($a['id']);
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  mkt_credit_admin($a['id'], 50, 'bought');
  assert_eq(false, mkt_mcall('GET /api/mkt/my/overview')['read_only']);
  mkt_credit_admin($a['id'], -50, 'remove');
  $o = mkt_mcall('GET /api/mkt/my/overview'); assert_eq(true, $o['read_only']);
  $r = mkt_mcall('POST /api/mkt/my/brand', ['brand_name' => 'X']); assert_eq(403, $r['_status']);
}
function test_reserve_and_grant_in_one_transaction() {
  $a = mkt_test_member('a@x.in'); $id = $a['id'];
  mkt_credit_tx(function () use ($id) {
    assert_eq(true, mkt_ledger_add($id, 10, 'admin', 'paid', 'r1', 'n'));
    assert_eq(false, mkt_ledger_add($id, 10, 'admin', 'paid', 'r1', 'n'));
    assert_eq(true, mkt_ledger_add($id, 5, 'admin', 'month', 'r1', 'n')); // same ref, other bucket
  });
  assert_eq(['total' => 15, 'month' => 5, 'paid' => 10], mkt_balance($id));
  try { mkt_credit_tx(function () use ($id) { mkt_ledger_add($id, 99, 'admin', 'paid', 'r2', 'n'); throw new RuntimeException('boom'); }); } catch (RuntimeException $e) {}
  assert_eq(15, mkt_balance($id)['total']); assert_eq(2, (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn());
  assert_eq(false, db()->inTransaction());
  // joins an outer transaction without committing it
  db()->beginTransaction(); mkt_credit_tx(fn() => mkt_ledger_add($id, 1, 'admin', 'paid', 'r3', 'n')); assert_eq(true, db()->inTransaction()); db()->rollBack();
  assert_eq(15, mkt_balance($id)['total']);
}
function test_admin_credit_needs_note() {
  $a = mkt_test_member('a@x.in');
  assert_eq(['ok' => false, 'msg' => 'Please write a note (why).'], mkt_credit_admin($a['id'], 5, ''));
  foreach ([0, 1000001] as $d) assert_eq('Credits must be a whole number from -1000000 to 1000000, not 0.', mkt_credit_admin($a['id'], $d, 'goodwill')['msg']);
  assert_true(mkt_credit_admin($a['id'], 500, 'goodwill')['ok']);
  assert_eq(500, mkt_balance($a['id'])['paid']); assert_eq(1, count(mkc_ledger($a['id'], 'admin')));
  mkt_credit_admin($a['id'], -600, 'correction'); assert_eq(-100, mkt_balance($a['id'])['paid']);
}
function test_plan_payment_grants_now() {
  $a = mkt_test_member('a@x.in'); mkt_credit_tick($a['id']);
  $p = mkc_plan(['mkt_credits_month' => 1000]);
  db()->prepare("INSERT INTO payments (user_id, plan_id, amount_paise, method, ref, status, created_at) VALUES (?,?,?,'razorpay','order_1','created',?)")->execute([$a['id'], $p, 99900, now()]);
  $GLOBALS['TS_NOW'] = time() + 3600;
  assert_true(pay_grant('order_1', 'pay_1', $a['id']));
  assert_eq(['total' => 1000, 'month' => 1000, 'paid' => 0], mkt_balance($a['id'])); assert_eq(now(), mkc_grant_at($a['id']));
  pay_grant('order_1', 'pay_1', $a['id']); assert_eq(1000, mkt_balance($a['id'])['total']);
  $b = mkt_test_member('b@x.in'); assert_true(user_set_plan($b['id'], $p)['ok']);
  assert_eq(1000, mkt_balance($b['id'])['month']); assert_eq(now(), mkc_grant_at($b['id']));
  $c = mkt_test_member('c@x.in'); $q = mkc_plan(['name' => 'Other', 'projects' => ['gst-bill'], 'mkt_credits_month' => 500]);
  user_set_plan($c['id'], $q); assert_eq(0, mkt_balance($c['id'])['total']);
}
function test_member_credits_route() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co'); mkt_credit_admin($a['id'], 7, 'bonus');
  $r = mkt_mcall('GET /api/mkt/my/credits');
  assert_eq(200, $r['_status']); assert_eq(['total' => 107, 'month' => 100, 'paid' => 7], $r['balance']);
  assert_eq(6, count($r['usage'])); assert_eq([], $r['packs']); assert_eq(false, $r['online']);
  assert_eq(['name' => 'Free/trial', 'paid' => false], $r['plan']); assert_eq(mkc_grant_at($a['id']) + 30 * 86400, $r['next_grant_at']);
  assert_eq(500 * 1048576, $r['storage']['cap']); assert_eq(0, $r['storage']['used']);
  assert_true(count($r['ledger']) >= 2);
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B Co');
  $r = mkt_mcall('GET /api/mkt/my/credits'); assert_eq(['total' => 100, 'month' => 100, 'paid' => 0], $r['balance']);
}
function test_overview_shows_credits() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co');
  $o = mkt_mcall('GET /api/mkt/my/overview'); assert_eq(100, $o['credits']); assert_eq(mkt_balance($a['id'])['total'], $o['credits']);
}
function test_platform_setting_memory_fallback() {
  mkt_ws_use(0); mkt_setting_set('usd_inr', '90'); assert_eq('90', mkt_platform_setting('usd_inr', '85'));
  assert_eq('85', mkt_platform_setting('nope', '85'));
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A'); mkt_ws_use($w); assert_eq('85', mkt_platform_setting('usd_inr', '85'));
}

// ---- M3 final-review fix wave ----
function test_member_credits_hide_admin_notes() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co'); mkt_credit_admin($a['id'], 7, 'complained twice, goodwill');
  $r = mkt_mcall('GET /api/mkt/my/credits');
  $adm = array_values(array_filter($r['ledger'], fn($l) => $l['kind'] === 'admin'));
  assert_eq(1, count($adm)); assert_eq('Adjusted by thesunny.in', $adm[0]['note']);
  assert_eq('Monthly credits', array_values(array_filter($r['ledger'], fn($l) => $l['kind'] === 'grant'))[0]['note'], 'other notes kept');
  assert_true(!str_contains(json_encode($r), 'goodwill'), 'admin note never sent to the member');
  // the admin view keeps the real note
  assert_eq(['complained twice, goodwill'], array_column(array_filter(mkt_admin_user_box($a['id'])['ledger'], fn($l) => $l['kind'] === 'admin'), 'note'));
}
function test_member_credits_no_next_grant_without_monthly_credits() {
  db()->exec('UPDATE plans SET mkt_credits_month = 0 WHERE is_trial_plan = 1');
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co'); mkt_credit_tick($a['id']);
  assert_true(mkc_grant_at($a['id']) !== null, 'anchor set');
  assert_eq(null, mkt_mcall('GET /api/mkt/my/credits')['next_grant_at']);
}
function test_tick_lapsed_user_month_zero_skips_transaction() {
  $GLOBALS['TS_NOW'] = time(); $a = mkt_test_member('a@x.in'); mkt_credit_tick($a['id']);
  mkt_take($a['id'], 100, 'spend', 'job:z', 'x', 'text', 0, null);
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  $GLOBALS['TS_NOW'] += 31 * 86400;
  $n = (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn();
  db()->exec('PRAGMA query_only = 1'); // any BEGIN IMMEDIATE / write now throws
  try { assert_eq(false, mkt_credit_tick($a['id'])); } finally { db()->exec('PRAGMA query_only = 0'); }
  assert_eq($n, (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn());
}
function test_platform_setting_logs_errors() {
  $bad = sys_get_temp_dir() . '/ts-bad-' . bin2hex(random_bytes(6)) . '.sqlite';
  file_put_contents($bad, str_repeat('not a database ', 100));
  $log = $bad . '.log'; $old = ini_set('error_log', $log);
  putenv("TS_MKT_DB=$bad");
  try { assert_eq('85', mkt_platform_setting('usd_inr', '85')); }
  finally { putenv('TS_MKT_DB=:memory:'); ini_set('error_log', (string)$old); }
  $txt = is_file($log) ? (string)file_get_contents($log) : ''; foreach ([$log, $bad] as $x) if (is_file($x)) unlink($x);
  assert_true(str_contains($txt, 'mkt_platform_setting: '), "logged: $txt");
}
