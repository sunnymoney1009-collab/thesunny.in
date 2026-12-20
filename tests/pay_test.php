<?php
// Razorpay (Phase 2): keys from admin settings, order on the server, signature check, webhook.
function rzp_keys(): void { foreach (['rzp_key_id' => 'rzp_test_ABC123def', 'rzp_key_secret' => 'sec123', 'rzp_webhook_secret' => 'wh456', 'online_pay' => 'on'] as $k => $v) setting_set($k, $v); }
function rzp_fake_order(): void {
  $GLOBALS['TS_RZP_FAKE'] = function ($method, $path, $body) { $GLOBALS['TS_RZP_CALLS'][] = [$method, $path, $body]; return ['id' => 'order_T1', 'amount' => $body['amount'], 'currency' => 'INR']; };
}
function member_in(): void {
  signed_up_verified('pay@mail.com'); $r = call('login', ['email' => 'pay@mail.com', 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']]; $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => $r['csrf']];
}
function monthly_id(): int { return (int)db()->query("SELECT id FROM plans WHERE name = 'Monthly'")->fetchColumn(); }

function test_online_pay_off_without_keys() {
  assert_eq(false, call('plans_public')['online']);
  setting_set('online_pay', 'on'); assert_eq(false, call('plans_public')['online'], 'on but no keys');
  rzp_keys(); assert_eq(true, call('plans_public')['online']);
}
function test_settings_never_return_secrets() {
  rzp_keys(); $s = call('settings_get')['settings'];
  assert_eq('rzp_test_ABC123def', $s['rzp_key_id']); assert_true(!isset($s['rzp_key_secret']) && !isset($s['rzp_webhook_secret']), 'secret leaked');
  assert_eq(true, $s['rzp_secret_set']); assert_true(strpos(json_encode($s), 'sec123') === false && strpos(json_encode($s), 'wh456') === false, 'secret value leaked');
}
function test_settings_save_keeps_secret_when_blank() {
  rzp_keys();
  assert_eq(true, call('settings_save', ['trial_days' => '90', 'reminders' => 'on', 'rzp_key_id' => 'rzp_live_XYZ123abc', 'rzp_key_secret' => '', 'rzp_webhook_secret' => '', 'online_pay' => 'on'])['ok']);
  assert_eq('rzp_live_XYZ123abc', setting('rzp_key_id')); assert_eq('sec123', setting('rzp_key_secret')); assert_eq('wh456', setting('rzp_webhook_secret'));
}
function test_settings_save_rejects_bad_key_id() {
  assert_eq(false, call('settings_save', ['trial_days' => '90', 'rzp_key_id' => 'hello', 'online_pay' => 'on'])['ok']);
}
function test_settings_turning_on_needs_keys() {
  assert_eq(false, call('settings_save', ['trial_days' => '90', 'rzp_key_id' => '', 'online_pay' => 'on'])['ok']);
}
function test_order_needs_login() { rzp_keys(); rzp_fake_order(); assert_eq(401, call('pay_order', ['plan_id' => monthly_id()])['_status']); }
function test_order_refused_when_online_off() {
  member_in(); rzp_fake_order(); assert_eq(false, call('pay_order', ['plan_id' => monthly_id()])['ok']); assert_true(empty($GLOBALS['TS_RZP_CALLS']), 'called razorpay');
}
function test_order_uses_server_price_and_records_created() {
  rzp_keys(); rzp_fake_order(); member_in();
  $r = call('pay_order', ['plan_id' => monthly_id(), 'amount' => 1]);
  assert_eq(true, $r['ok']); assert_eq('order_T1', $r['order_id']); assert_eq(49900, $r['amount']); assert_eq('rzp_test_ABC123def', $r['key_id']);
  assert_eq(49900, $GLOBALS['TS_RZP_CALLS'][0][2]['amount']);
  $p = db()->query("SELECT * FROM payments")->fetch();
  assert_eq(['razorpay', 'created', 'order_T1', 49900], [$p['method'], $p['status'], $p['ref'], (int)$p['amount_paise']]);
}
function test_order_refuses_inactive_plan() {
  rzp_keys(); rzp_fake_order(); member_in(); db()->exec("UPDATE plans SET active = 0");
  assert_eq(false, call('pay_order', ['plan_id' => monthly_id()])['ok']);
}
function test_verify_good_signature_grants_plan() {
  $GLOBALS['TS_NOW'] = 1800000000; rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  $sig = hash_hmac('sha256', 'order_T1|pay_P1', 'sec123');
  $r = call('pay_verify', ['razorpay_order_id' => 'order_T1', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => $sig]);
  assert_eq(true, $r['ok']);
  $u = db()->query("SELECT * FROM users WHERE email = 'pay@mail.com'")->fetch();
  assert_eq([monthly_id(), 1800000000 + 30 * 86400], [(int)$u['plan_id'], (int)$u['plan_ends']]);
  assert_eq(['paid', 'pay_P1'], array_values(db()->query("SELECT status, pay_id FROM payments")->fetch(PDO::FETCH_ASSOC)));
}
function test_verify_bad_signature_grants_nothing() {
  rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  assert_eq(false, call('pay_verify', ['razorpay_order_id' => 'order_T1', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => 'bad'])['ok']);
  assert_eq(null, db()->query("SELECT plan_id FROM users WHERE email = 'pay@mail.com'")->fetchColumn());
  assert_eq('created', db()->query("SELECT status FROM payments")->fetchColumn());
}
function test_verify_other_users_order_refused() {
  rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  db()->exec("UPDATE payments SET user_id = 999");
  $sig = hash_hmac('sha256', 'order_T1|pay_P1', 'sec123');
  assert_eq(false, call('pay_verify', ['razorpay_order_id' => 'order_T1', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => $sig])['ok']);
}
function test_paid_twice_extends_once() {
  $GLOBALS['TS_NOW'] = 1800000000; rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  $sig = hash_hmac('sha256', 'order_T1|pay_P1', 'sec123'); $in = ['razorpay_order_id' => 'order_T1', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => $sig];
  call('pay_verify', $in); call('pay_verify', $in);
  $raw = json_encode(['event' => 'order.paid', 'payload' => ['payment' => ['entity' => ['id' => 'pay_P1', 'order_id' => 'order_T1', 'amount' => 49900, 'status' => 'captured']]]]);
  call('pay_webhook', $raw, hash_hmac('sha256', $raw, 'wh456'));
  assert_eq(1800000000 + 30 * 86400, (int)db()->query("SELECT plan_ends FROM users WHERE email = 'pay@mail.com'")->fetchColumn());
}
function test_renewal_adds_to_remaining_plan() {
  $GLOBALS['TS_NOW'] = 1800000000; rzp_keys(); rzp_fake_order(); member_in();
  db()->exec("UPDATE users SET plan_id = 1, plan_ends = " . (1800000000 + 10 * 86400));
  call('pay_order', ['plan_id' => monthly_id()]);
  call('pay_verify', ['razorpay_order_id' => 'order_T1', 'razorpay_payment_id' => 'pay_P1', 'razorpay_signature' => hash_hmac('sha256', 'order_T1|pay_P1', 'sec123')]);
  assert_eq(1800000000 + 40 * 86400, (int)db()->query("SELECT plan_ends FROM users WHERE email = 'pay@mail.com'")->fetchColumn());
}
function test_webhook_good_signature_grants_plan() {
  $GLOBALS['TS_NOW'] = 1800000000; rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  $raw = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_W1', 'order_id' => 'order_T1', 'amount' => 49900, 'status' => 'captured']]]]);
  assert_eq(true, call('pay_webhook', $raw, hash_hmac('sha256', $raw, 'wh456'))['ok']);
  assert_eq('paid', db()->query("SELECT status FROM payments")->fetchColumn());
  assert_eq(monthly_id(), (int)db()->query("SELECT plan_id FROM users WHERE email = 'pay@mail.com'")->fetchColumn());
}
function test_webhook_bad_signature_400() {
  rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  $raw = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_W1', 'order_id' => 'order_T1', 'amount' => 49900]]]]);
  assert_eq(400, call('pay_webhook', $raw, 'nope')['_status']);
  assert_eq('created', db()->query("SELECT status FROM payments")->fetchColumn());
}
function test_webhook_wrong_amount_not_granted() {
  rzp_keys(); rzp_fake_order(); member_in(); call('pay_order', ['plan_id' => monthly_id()]);
  $raw = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_W1', 'order_id' => 'order_T1', 'amount' => 100]]]]);
  call('pay_webhook', $raw, hash_hmac('sha256', $raw, 'wh456'));
  assert_eq('created', db()->query("SELECT status FROM payments")->fetchColumn());
}
function test_pay_routes_exist() {
  assert_eq(405, call('route', 'GET', '/api/pay/order')['_status']);
  assert_eq(405, call('route', 'GET', '/api/pay/verify')['_status']);
  assert_eq(405, call('route', 'GET', '/api/pay/webhook')['_status']);
}
