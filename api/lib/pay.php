<?php
// Razorpay checkout (Phase 2). Keys live in the settings table (entered on /admin), never in files or the browser,
// except the public Key Id. Price always comes from the plans table. A payment counts only after
// a signature check: checkout handler (pay_verify) or webhook (pay_webhook), whichever comes first; the other is a no-op.

function pay_online(): bool {
  return setting('online_pay', 'off') === 'on' && (string)setting('rzp_key_id', '') !== ''
    && (string)setting('rzp_key_secret', '') !== '' && (string)setting('rzp_webhook_secret', '') !== '';
}

// Razorpay REST call (Basic auth). Tests replace it with $GLOBALS['TS_RZP_FAKE'].
function rzp_api(string $method, string $path, array $body): ?array {
  if (isset($GLOBALS['TS_RZP_FAKE'])) return ($GLOBALS['TS_RZP_FAKE'])($method, $path, $body);
  $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => 15, 'ignore_errors' => true,
    'header' => "Content-Type: application/json\r\nAuthorization: Basic " . base64_encode(setting('rzp_key_id') . ':' . setting('rzp_key_secret')) . "\r\n",
    'content' => json_encode($body)]]);
  $res = @file_get_contents('https://api.razorpay.com/v1' . $path, false, $ctx);
  $j = $res === false ? null : json_decode($res, true);
  return is_array($j) && isset($j['id']) ? $j : null;
}

function pay_order(array $in): array {
  $u = current_user();
  if (!$u) json_out(['ok' => false, 'msg' => 'Please log in.'], 401);
  require_csrf();
  if (!pay_online()) return ['ok' => false, 'msg' => 'Online payment is not open yet. Use the contact form and I will set your plan.'];
  if ($u['blocked'] || !$u['verified_at']) return ['ok' => false, 'msg' => 'This account cannot buy a plan.'];
  $st = db()->prepare('SELECT * FROM plans WHERE id = ? AND active = 1 AND is_trial_plan = 0'); $st->execute([(int)($in['plan_id'] ?? 0)]); $p = $st->fetch();
  if (!$p) return ['ok' => false, 'msg' => 'This plan is not available.'];
  $amt = (int)$p['price_paise'];
  $o = rzp_api('POST', '/orders', ['amount' => $amt, 'currency' => 'INR', 'receipt' => 'u' . $u['id'] . '-p' . $p['id'] . '-' . now(), 'notes' => ['user_id' => (string)$u['id'], 'plan_id' => (string)$p['id']]]);
  if (!$o) return ['ok' => false, 'msg' => 'Payment could not start. Please try again in a minute.'];
  db()->prepare("INSERT INTO payments (user_id, plan_id, amount_paise, method, ref, status, created_at) VALUES (?,?,?,'razorpay',?,'created',?)")
    ->execute([$u['id'], $p['id'], $amt, $o['id'], now()]);
  return ['ok' => true, 'key_id' => setting('rzp_key_id'), 'order_id' => $o['id'], 'amount' => $amt, 'currency' => 'INR',
          'plan' => $p['name'], 'name' => $u['name'], 'email' => $u['email']];
}

// Mark a created order paid and give the plan. Idempotent: only a 'created' row changes.
function pay_grant(string $orderId, string $payId, ?int $userId = null, ?int $amount = null): bool {
  $db = db(); $db->beginTransaction();
  try {
    $st = $db->prepare("SELECT * FROM payments WHERE ref = ? AND method = 'razorpay'"); $st->execute([$orderId]); $pay = $st->fetch();
    if (!$pay || ($userId !== null && (int)$pay['user_id'] !== $userId) || ($amount !== null && (int)$pay['amount_paise'] !== $amount)) { $db->rollBack(); return false; }
    if ($pay['status'] === 'paid') { $db->commit(); return true; }
    $st = $db->prepare('SELECT days FROM plans WHERE id = ?'); $st->execute([$pay['plan_id']]); $days = (int)$st->fetchColumn();
    $st = $db->prepare('SELECT plan_ends FROM users WHERE id = ?'); $st->execute([$pay['user_id']]); $cur = (int)$st->fetchColumn();
    $db->prepare('UPDATE users SET plan_id = ?, plan_ends = ? WHERE id = ?')->execute([$pay['plan_id'], max(now(), $cur) + $days * 86400, $pay['user_id']]);
    $newEnds = max(now(), $cur) + $days * 86400;
    sub_grant_plan((int)$pay['user_id'], (int)$pay['plan_id'], $newEnds); // also lifts an earlier revoke on the plan's projects
    mkt_grant_now((int)$pay['user_id']);
    $db->prepare("UPDATE payments SET status = 'paid', pay_id = ? WHERE id = ? AND status = 'created'")->execute([$payId, $pay['id']]);
    $db->commit(); return true;
  } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

function pay_verify(array $in): array {
  $u = current_user();
  if (!$u) json_out(['ok' => false, 'msg' => 'Please log in.'], 401);
  require_csrf();
  $o = str_in($in, 'razorpay_order_id', 60); $p = str_in($in, 'razorpay_payment_id', 60); $sig = str_in($in, 'razorpay_signature', 128);
  $secret = (string)setting('rzp_key_secret', '');
  if ($secret === '' || $o === '' || $p === '' || !hash_equals(hash_hmac('sha256', "$o|$p", $secret), $sig))
    return ['ok' => false, 'msg' => 'Payment could not be confirmed. If money was taken, it will be confirmed automatically in a few minutes, or write to me.'];
  if (!pay_grant($o, $p, (int)$u['id'])) return ['ok' => false, 'msg' => 'Payment does not match your account. Please write to me.'];
  return ['ok' => true, 'msg' => 'Payment received. Your plan is active.'];
}

// Razorpay webhook: events payment.captured / order.paid, body signed with the webhook secret.
function pay_webhook(string $raw, string $sig): array {
  $secret = (string)setting('rzp_webhook_secret', '');
  if ($secret === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), $sig)) json_out(['ok' => false], 400);
  $j = json_decode($raw, true) ?: [];
  $e = $j['payload']['payment']['entity'] ?? null;
  if (in_array($j['event'] ?? '', ['payment.captured', 'order.paid'], true) && is_array($e) && !empty($e['order_id']))
  {
    $st = db()->prepare('SELECT 1 FROM credit_orders WHERE ref = ?'); $st->execute([(string)$e['order_id']]);
    if ($st->fetchColumn()) mkt_credit_order_grant((string)$e['order_id'], (string)($e['id'] ?? ''), null, (int)($e['amount'] ?? -1));
    else pay_grant((string)$e['order_id'], (string)($e['id'] ?? ''), null, (int)($e['amount'] ?? -1));
  }
  return ['ok' => true];
}
