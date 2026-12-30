<?php
// Admin side of credits (M3 Task 5): settings, member grants, user detail box, usage report.
function mca_user(string $email = 'm@x.in'): array { $u = mkuser(['email' => $email]); return $u; }

function test_settings_roundtrip_credit_fields() {
  $d = call('settings_get')['settings'];
  assert_eq(['0.10', '2.0', 20, 2, 1, 10000, []], [$d['mkt_credit_inr'], $d['mkt_credit_margin'], $d['mkt_price_video'], $d['mkt_price_image'], $d['mkt_price_publish'], $d['mkt_platform_cap_inr_month'], $d['mkt_credit_packs']]);
  $r = call('settings_save', ['trial_days' => '90', 'mkt_credit_inr' => '0.25', 'mkt_credit_margin' => '3', 'mkt_price_video' => '30', 'mkt_price_image' => '4', 'mkt_price_publish' => '2', 'mkt_platform_cap_inr_month' => '5000']);
  assert_true($r['ok'], json_encode($r));
  $s = call('settings_get')['settings'];
  assert_eq(['0.25', '3', 30, 4, 2, 5000], [$s['mkt_credit_inr'], $s['mkt_credit_margin'], $s['mkt_price_video'], $s['mkt_price_image'], $s['mkt_price_publish'], $s['mkt_platform_cap_inr_month']]);
  assert_eq('0.25', mkt_credit_setting('mkt_credit_inr'));
}
function test_settings_missing_credit_keys_keep_values() {
  call('settings_save', ['trial_days' => '90', 'mkt_price_video' => '33']);
  assert_true(call('settings_save', ['trial_days' => '60'])['ok']);
  assert_eq('33', mkt_credit_setting('mkt_price_video'));
}
function test_settings_rejects_bad_margin() {
  foreach ([['mkt_credit_margin', '0.5'], ['mkt_credit_margin', '21'], ['mkt_credit_margin', 'abc'], ['mkt_credit_inr', '0'], ['mkt_credit_inr', '101'], ['mkt_price_video', '-1'], ['mkt_price_image', '1.5'], ['mkt_price_publish', '100001'], ['mkt_platform_cap_inr_month', '10000001']] as [$k, $v]) {
    $r = call('settings_save', ['trial_days' => '45', $k => $v]);
    assert_eq(false, $r['ok'], "$k=$v"); assert_eq("Credit settings: $k is out of range.", $r['msg']);
  }
  assert_eq('2.0', mkt_credit_setting('mkt_credit_margin')); assert_eq(false, setting('trial_days') === '45');
}
function test_settings_packs_stored_in_paise() {
  $r = call('settings_save', ['trial_days' => '90', 'mkt_credit_packs' => json_encode([['credits' => 1000, 'price_rupees' => '499'], ['credits' => 100, 'price_rupees' => '55.50']])]);
  assert_true($r['ok'], json_encode($r));
  assert_eq([['credits' => 1000, 'price_paise' => 49900], ['credits' => 100, 'price_paise' => 5550]], mkt_credit_packs());
  assert_eq([['credits' => 1000, 'price_rupees' => 499], ['credits' => 100, 'price_rupees' => 55.5]], call('settings_get')['settings']['mkt_credit_packs']);
  $too = array_fill(0, 7, ['credits' => 10, 'price_rupees' => '10']);
  assert_eq('Credit settings: mkt_credit_packs is out of range.', call('settings_save', ['trial_days' => '90', 'mkt_credit_packs' => $too])['msg']);
  assert_eq(false, call('settings_save', ['trial_days' => '90', 'mkt_credit_packs' => [['credits' => 0, 'price_rupees' => '10']]])['ok']);
  assert_eq(false, call('settings_save', ['trial_days' => '90', 'mkt_credit_packs' => [['credits' => 5, 'price_rupees' => 'x']]])['ok']);
  assert_eq(2, count(mkt_credit_packs()));
  assert_true(call('settings_save', ['trial_days' => '90', 'mkt_credit_packs' => '[]'])['ok']); assert_eq([], mkt_credit_packs());
}
function test_admin_credit_route_audited() {
  admin_in(); $u = mca_user();
  $GLOBALS['TS_BODY'] = ['user_id' => $u['id'], 'delta' => '250', 'note' => 'Goodwill gift'];
  $r = call('route', 'POST', '/api/admin/mkt-credit');
  assert_true($r['ok'], json_encode($r)); assert_eq(250, $r['balance']['total']);
  $a = db()->query("SELECT target FROM audit_log WHERE action = 'mkt-credit'")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(1, count($a)); assert_eq('user_id=' . $u['id'], $a[0]);
  $l = db()->query("SELECT delta, kind, note FROM credit_ledger WHERE user_id = {$u['id']}")->fetch();
  assert_eq([250, 'admin', 'Goodwill gift'], [(int)$l['delta'], $l['kind'], $l['note']]);
  $GLOBALS['TS_BODY'] = ['user_id' => 99999, 'delta' => '5', 'note' => 'nobody']; $r = call('route', 'POST', '/api/admin/mkt-credit');
  assert_eq('Unknown user.', $r['msg']);
  $GLOBALS['TS_BODY'] = ['user_id' => $u['id'], 'delta' => '-50', 'note' => 'Correction']; assert_eq(200, call('route', 'POST', '/api/admin/mkt-credit')['balance']['total']);
}
function test_admin_credit_requires_admin() {
  $m = mkt_test_member('mem@x.in');
  $GLOBALS['TS_BODY'] = ['user_id' => $m['id'], 'delta' => '999', 'note' => 'self grant'];
  $r = call('route', 'POST', '/api/admin/mkt-credit');
  assert_true(in_array($r['_status'], [401, 403], true), 'status ' . $r['_status']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn());
  assert_eq(401, call('route', 'GET', '/api/admin/mkt-usage')['_status']);
}
function test_user_detail_has_mkt_box() {
  $u = mca_user(); $GLOBALS['TS_NOW'] = 1800000000;
  call('mkt_credit_admin', (int)$u['id'], 40, 'first'); db()->prepare('UPDATE users SET mkt_grant_at = ? WHERE id = ?')->execute([now(), $u['id']]);
  for ($i = 0; $i < 55; $i++) call('mkt_credit_admin', (int)$u['id'], 1, "row $i");
  $d = call('admin_user_detail', (int)$u['id']);
  assert_true(isset($d['mkt']), 'mkt box');
  assert_eq(50, count($d['mkt']['ledger']));
  assert_eq('row 54', $d['mkt']['ledger'][0]['note']);
  assert_eq($d['mkt']['balance']['total'], mkt_balance((int)$u['id'])['total']);
  assert_true(array_key_exists('next_grant', $d['mkt']) && array_key_exists('plan', $d['mkt']));
  assert_eq(1800000000 + 30 * 86400, $d['mkt']['next_grant']);
}
function mca_ledger(int $uid, int $delta, string $kind, string $bucket, ?string $usage, float $real, ?int $ws, int $at, string $ref) {
  db()->prepare('INSERT INTO credit_ledger (user_id, delta, kind, bucket, usage, ref, note, real_inr, ws, at) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$uid, $delta, $kind, $bucket, $usage, $ref, '', $real, $ws, $at]);
}
function test_admin_usage_sums_real_and_sold() {
  $GLOBALS['TS_NOW'] = 1800000000; $t = now();
  $a = mca_user('a@x.in'); $b = mca_user('b@x.in'); $ms = mkt_month_start();
  db()->prepare('UPDATE users SET mkt_credits = 70 WHERE id = ?')->execute([$a['id']]);
  mca_ledger($a['id'], -10, 'spend', 'month', 'text', 1.5, 1, $t, 'r1');
  mca_ledger($a['id'], -20, 'spend', 'paid', 'video', 4.0, 1, $t, 'r2');
  mca_ledger($a['id'], -5, 'spend', 'paid', null, 0, 1, $t, 'r3');          // hold: not usage
  mca_ledger($a['id'], 5, 'refund', 'paid', null, 0.5, 1, $t, 'r4');         // reversal carries real inr
  mca_ledger($b['id'], -3, 'spend', 'month', 'image', 0.25, 2, $t, 'r5');
  mca_ledger($b['id'], -9, 'spend', 'month', 'text', 9, 0, $t, 'r6');         // ws 0: not member work
  mca_ledger($a['id'], 1000, 'purchase', 'paid', null, 0, null, $t, 'p1');
  mca_ledger($a['id'], -7, 'spend', 'month', 'text', 2.0, 1, $ms - 86400, 'r7'); // previous month
  $st = db()->prepare('INSERT INTO credit_orders (user_id, credits, amount_paise, ref, pay_id, status, created_at, paid_at) VALUES (?,?,?,?,?,?,?,?)');
  $st->execute([$a['id'], 1000, 49900, 'o1', 'pay1', 'paid', $t, $t]); $st->execute([$a['id'], 100, 5000, 'o2', null, 'created', $t, null]);
  $u = mkt_admin_usage();
  assert_eq(6, count($u['months'])); $m = $u['months'][0];
  assert_eq(date('Y-m', $ms + 86400 * 3), $m['month'] === '' ? '' : $m['month'], 'month label');
  assert_eq([6.25, 33, 1000, 499.0], [$m['real_inr'], $m['credits_spent'], $m['credits_sold'], $m['inr_sold']]);
  $p = $u['months'][1]; assert_eq([2.0, 7, 0, 0.0], [$p['real_inr'], $p['credits_spent'], $p['credits_sold'], $p['inr_sold']]);
  $rows = []; foreach ($u['members'] as $r) $rows[$r['email']] = $r;
  assert_eq(['a@x.in', 'b@x.in'], array_keys($rows) === ['a@x.in', 'b@x.in'] ? array_keys($rows) : ['order?']);
  assert_eq([10, 20], [$rows['a@x.in']['credits_spent']['text'], $rows['a@x.in']['credits_spent']['video']]);
  assert_eq([6.0, 70], [$rows['a@x.in']['real_inr'], $rows['a@x.in']['balance']]);
  assert_eq([3, 0.25], [$rows['b@x.in']['credits_spent']['image'], $rows['b@x.in']['real_inr']]);
}
function test_plan_save_blank_limit_keeps_and_array_rejected() {
  $base = ['name' => 'Pro', 'price_rupees' => '999', 'days' => '30', 'projects' => ['gst-bill'], 'active' => '1'];
  $id = call('plan_save', $base + ['mkt_max_brands' => '7'])['id'];
  $r = call('plan_save', $base + ['id' => $id, 'mkt_max_brands' => '', 'mkt_video_month' => '3']);
  assert_true($r['ok'], json_encode($r));
  $p = db()->query("SELECT * FROM plans WHERE id = $id")->fetch(); assert_eq([7, 3], [(int)$p['mkt_max_brands'], (int)$p['mkt_video_month']]);
  $r2 = call('plan_save', $base + ['name' => 'New', 'mkt_max_brands' => '']); assert_true($r2['ok']);
  assert_eq(MKT_PLAN_LIMIT_DEFAULTS['mkt_max_brands'], (int)db()->query("SELECT mkt_max_brands FROM plans WHERE id = {$r2['id']}")->fetchColumn());
  set_error_handler(function ($n, $s) { throw new ErrorException($s); });
  try { $r3 = call('plan_save', $base + ['id' => $id, 'mkt_max_brands' => ['9']]); } finally { restore_error_handler(); }
  assert_eq(false, $r3['ok']);
}
