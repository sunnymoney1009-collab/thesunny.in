<?php
// Credit packs (M3 Task 4): Razorpay order + verify + webhook for prepaid credits.
function mcp_member(string $email = 'a@x.in', array $packs = [['credits' => 1000, 'price_paise' => 49900], ['credits' => 100, 'price_paise' => 5000]]): array {
  rzp_keys(); rzp_fake_order(); $GLOBALS['TS_RZP_CALLS'] = [];
  setting_set('mkt_credit_packs', json_encode($packs));
  $a = mkt_test_member($email); mkt_ws_create($a['id'], 'A Co'); return $a;
}
function mcp_verify(string $order = 'order_T1', string $pay = 'pay_P1'): array {
  return mkt_mcall('POST /api/mkt/my/credits-verify', ['razorpay_order_id' => $order, 'razorpay_payment_id' => $pay, 'razorpay_signature' => hash_hmac('sha256', "$order|$pay", 'sec123')]);
}
function mcp_hook(string $order, int $amount, string $pay = 'pay_W1'): array {
  $raw = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => $pay, 'order_id' => $order, 'amount' => $amount, 'status' => 'captured']]]]);
  return call('pay_webhook', $raw, hash_hmac('sha256', $raw, 'wh456'));
}
function mcp_purchases(int $uid): array {
  $st = db()->prepare("SELECT * FROM credit_ledger WHERE user_id = ? AND kind = 'purchase'"); $st->execute([$uid]); return $st->fetchAll();
}

function test_credit_order_refused_when_online_off() {
  $a = mcp_member(); setting_set('online_pay', 'off');
  $r = mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  assert_eq(false, $r['ok']); assert_eq('Online payment is not open yet. Use the contact form and I will add credits for you.', $r['msg']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM credit_orders')->fetchColumn());
}
function test_credit_order_bad_pack_422() {
  $a = mcp_member();
  foreach ([5, -1, 'x'] as $bad) { $r = mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => $bad]); assert_eq(422, $r['_status']); assert_eq('This credit pack is not available.', $r['msg']); }
  setting_set('mkt_credit_packs', json_encode([['credits' => 0, 'price_paise' => 5000], ['credits' => 10, 'price_paise' => 50], ['credits' => 10, 'price_paise' => 5000]]));
  assert_eq([['credits' => 10, 'price_paise' => 5000]], mkt_credit_packs());
}
function test_credit_order_creates_row_and_rzp_order() {
  $a = mcp_member(); $GLOBALS['TS_NOW'] = 1800000000;
  $r = mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  assert_true($r['ok']); assert_eq('order_T1', $r['order_id']); assert_eq(49900, $r['amount']); assert_eq(1000, $r['credits']); assert_eq('INR', $r['currency']);
  assert_eq('rzp_test_ABC123def', $r['key_id']); assert_eq('a@x.in', $r['email']);
  $call = $GLOBALS['TS_RZP_CALLS'][0]; assert_eq(49900, $call[2]['amount']); assert_eq('credits', $call[2]['notes']['kind']);
  assert_eq('u' . $a['id'] . '-c1000-1800000000', $call[2]['receipt']);
  $o = db()->query('SELECT * FROM credit_orders')->fetch();
  assert_eq('created', $o['status']); assert_eq('order_T1', $o['ref']); assert_eq(1000, (int)$o['credits']); assert_eq(49900, (int)$o['amount_paise']); assert_eq($a['id'], (int)$o['user_id']);
}
function test_credit_order_rate_limited() {
  $a = mcp_member();
  for ($i = 0; $i < 10; $i++) rate_hit('mkt-credit-order:' . $a['id']);
  $r = mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]); assert_eq(429, $r['_status']); assert_eq('Too many tries. Please wait an hour.', $r['msg']);
}
function test_credit_verify_grants_once() {
  $a = mcp_member(); mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  $r = mcp_verify(); assert_true($r['ok']); assert_eq('Payment received. 1000 credits added.', $r['msg']);
  assert_eq(1000, mkt_balance($a['id'])['paid']);
  $r = mcp_verify(); assert_true($r['ok']); assert_eq(1000, mkt_balance($a['id'])['paid']);
  $p = mcp_purchases($a['id']); assert_eq(1, count($p)); assert_eq('paid', $p[0]['bucket']); assert_eq('order:order_T1', $p[0]['ref']); assert_eq('Credit pack', $p[0]['note']);
  $o = db()->query('SELECT * FROM credit_orders')->fetch(); assert_eq('paid', $o['status']); assert_eq('pay_P1', $o['pay_id']);
}
function test_credit_verify_bad_signature() {
  $a = mcp_member(); mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  $r = mkt_mcall('POST /api/mkt/my/credits-verify', ['razorpay_order_id' => 'order_T1', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => 'bad']);
  assert_eq(false, $r['ok']); assert_true(str_starts_with($r['msg'], 'Payment could not be confirmed.'));
  assert_eq(0, mkt_balance($a['id'])['paid']);
}
function test_credit_order_paid_twice_grants_once() {
  $a = mcp_member(); mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  assert_true(mcp_hook('order_T1', 49900)['ok']); assert_eq(1000, mkt_balance($a['id'])['paid']);
  assert_true(mcp_verify()['ok']); mcp_hook('order_T1', 49900, 'pay_W2');
  assert_eq(1, count(mcp_purchases($a['id']))); assert_eq(1000, mkt_balance($a['id'])['paid']);
}
function test_webhook_amount_mismatch_refused() {
  $a = mcp_member(); mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  mcp_hook('order_T1', 100);
  assert_eq('created', db()->query('SELECT status FROM credit_orders')->fetchColumn()); assert_eq(0, mkt_balance($a['id'])['paid']);
}
function test_plan_webhook_unchanged() {
  rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM credit_orders')->fetchColumn());
  assert_true(mcp_hook('order_T1', 49900)['ok']);
  assert_eq('paid', db()->query('SELECT status FROM payments')->fetchColumn());
  assert_eq(monthly_id(), (int)db()->query("SELECT plan_id FROM users WHERE email = 'pay@mail.com'")->fetchColumn());
}
function test_member_cannot_verify_others_order() {
  $a = mcp_member(); mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B Co');
  $r = mcp_verify(); assert_eq(false, $r['ok']); assert_eq('Payment does not match your account. Please write to me.', $r['msg']);
  assert_eq(0, count(mcp_purchases($b['id']))); assert_eq(0, count(mcp_purchases($a['id']))); assert_eq('created', db()->query('SELECT status FROM credit_orders')->fetchColumn());
}
function test_read_only_member_can_still_order() {
  $a = mcp_member(); mkt_credit_tick($a['id']);
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  assert_eq(true, mkt_mcall('GET /api/mkt/my/overview')['read_only']);
  $r = mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 1]); assert_eq(200, $r['_status']); assert_true($r['ok']); assert_eq(5000, $r['amount']);
}
function test_admin_payments_lists_credit_orders() {
  $a = mcp_member(); mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  $l = payments_list(); assert_eq(1, count($l['credit_orders'])); assert_eq('a@x.in', $l['credit_orders'][0]['email']); assert_true(isset($l['payments']));
}
function test_credit_packs_list_matches_order_index() {
  $a = mcp_member('a@x.in', [['credits' => 0, 'price_paise' => 5000], ['credits' => 250, 'price_paise' => 19900]]);
  $l = mkt_mcall('GET /api/mkt/my/credits'); assert_eq([['credits' => 250, 'price_paise' => 19900]], $l['packs']);
  $r = mkt_mcall('POST /api/mkt/my/credits-order', ['pack' => 0]);
  assert_true($r['ok']); assert_eq(250, $r['credits']); assert_eq(19900, $r['amount']);
}
