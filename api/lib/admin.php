<?php
// Owner admin: 2-step login, plans, users, payments, settings. Every route checks require_admin() (+ CSRF on POST).

function admin_login(array $in): array {
  $key = 'admin:' . md5(client_ip());
  if (rate_count($key, LOGIN_WINDOW) >= LOGIN_MAX_FAIL) return ['ok' => false, 'msg' => 'Too many tries. Wait 15 minutes.'];
  $st = db()->prepare('SELECT * FROM admin WHERE user = ?'); $st->execute([str_in($in, 'user', 60)]);
  $a = $st->fetch();
  if (!$a || !password_verify((string)($in['password'] ?? ''), $a['pass_hash']) || !totp_verify($a['totp_secret'], str_in($in, 'code', 6))) {
    rate_hit($key); audit('admin:' . ($a ? $a['id'] : '?'), 'admin_login_fail'); return ['ok' => false, 'msg' => 'Wrong user, password or code.'];
  }
  audit('admin:' . $a['id'], 'admin_login_ok');
  return ['ok' => true, 'csrf' => session_start_for((int)$a['id'], true)];
}
function current_admin(): ?array { $s = current_session('ts_admin', 1); return $s ? ['id' => (int)$s['user_id'], 'csrf' => $s['csrf']] : null; }
function require_admin(bool $post = false): void {
  if (!current_admin()) json_out(['ok' => false, 'msg' => 'Admin login needed.'], 401);
  if ($post) require_csrf(true);
}
function admin_logout(): array {
  $sid = cookie_get('ts_admin'); if ($sid) db()->prepare('DELETE FROM sessions WHERE id_hash = ?')->execute([hash('sha256', $sid)]);
  cookie_set('ts_admin', '', 1); return ['ok' => true];
}

function paise(string $rupees): ?int { return preg_match('/^\d{1,7}(\.\d{1,2})?$/', trim($rupees)) ? (int)round((float)$rupees * 100) : null; }

function plans_list(): array {
  $rows = db()->query('SELECT * FROM plans ORDER BY sort, id')->fetchAll();
  foreach ($rows as &$p) { $p['projects'] = json_decode($p['projects_json'], true) ?: []; $p['price_rupees'] = $p['price_paise'] / 100; unset($p['projects_json']); }
  return ['ok' => true, 'plans' => $rows, 'demos' => db()->query("SELECT slug, title FROM projects WHERE kind IN ('saas','demo') ORDER BY sort")->fetchAll()];
}
function plan_save(array $in): array {
  $name = str_in($in, 'name', 60); $price = paise((string)($in['price_rupees'] ?? '')); $days = (int)($in['days'] ?? 0);
  $proj = array_values(array_unique(array_map('strval', (array)($in['projects'] ?? []))));
  if ($name === '' || $price === null) return ['ok' => false, 'msg' => 'Name and a valid price are needed.'];
  if ($days < 1 || $days > 3660) return ['ok' => false, 'msg' => 'Days must be between 1 and 3660.'];
  if (!$proj || array_diff($proj, demo_slugs())) return ['ok' => false, 'msg' => 'Pick at least one demo project (case studies cannot be sold).'];
  $old = null;
  if (!empty($in['id'])) { $st = db()->prepare('SELECT * FROM plans WHERE id = ?'); $st->execute([(int)$in['id']]); $old = $st->fetch() ?: null; }
  $lim = [];
  foreach (MKT_PLAN_LIMITS as $k) {
    if (!array_key_exists($k, $in)) { $lim[$k] = $old ? (int)$old[$k] : MKT_PLAN_LIMIT_DEFAULTS[$k]; continue; }
    $v = $in[$k];
    if ($v === '') { $lim[$k] = $old ? (int)$old[$k] : MKT_PLAN_LIMIT_DEFAULTS[$k]; continue; } // blank field: keep stored/default
    if (is_array($v) || is_bool($v) || !preg_match('/^\d{1,7}$/', trim((string)$v)) || (int)$v > 1000000) return ['ok' => false, 'msg' => 'Marketing limits must be whole numbers from 0 to 1000000.'];
    $lim[$k] = (int)$v;
  }
  $active = ($old && (int)$old['is_trial_plan'] === 1) ? 0 : (!empty($in['active']) ? 1 : 0); // the trial row is never sold
  $vals = [$name, $price, $days, json_encode($proj), $active, (int)($in['sort'] ?? 0), ...array_values($lim)];
  $set = implode(', ', array_map(fn($k) => "$k=?", MKT_PLAN_LIMITS));
  if (!empty($in['id'])) {
    db()->prepare("UPDATE plans SET name=?, price_paise=?, days=?, projects_json=?, active=?, sort=?, $set WHERE id=?")->execute([...$vals, (int)$in['id']]);
    return ['ok' => true, 'id' => (int)$in['id']];
  }
  db()->prepare('INSERT INTO plans (name, price_paise, days, projects_json, active, sort, ' . implode(', ', MKT_PLAN_LIMITS) . ') VALUES (?,?,?,?,?,?' . str_repeat(',?', count(MKT_PLAN_LIMITS)) . ')')->execute($vals);
  return ['ok' => true, 'id' => (int)db()->lastInsertId()];
}
function plan_toggle(int $id): array {
  if ((int)db()->query('SELECT is_trial_plan FROM plans WHERE id = ' . $id)->fetchColumn() === 1) return ['ok' => false, 'msg' => 'The Free/trial plan is applied automatically.'];
  db()->prepare('UPDATE plans SET active = 1 - active WHERE id = ?')->execute([$id]); return ['ok' => true]; }

function users_list(array $q): array {
  $sql = 'SELECT u.id, u.name, u.email, u.verified_at, u.trial_ends, u.plan_id, u.plan_ends, u.blocked, u.created_at, u.mobile, u.role,
    (SELECT MAX(at) FROM login_history WHERE user_id = u.id AND ok = 1) AS last_login, p.name AS plan_name FROM users u LEFT JOIN plans p ON p.id = u.plan_id';
  $args = []; $s = str_in($q, 'q', 80);
  if ($s !== '') { $sql .= ' WHERE (u.email LIKE ? OR u.name LIKE ?)'; $args = ["%$s%", "%$s%"]; }
  $st = db()->prepare($sql . ' ORDER BY u.id DESC LIMIT 500'); $st->execute($args);
  $want = str_in($q, 'state', 20); $out = [];
  foreach ($st->fetchAll() as $u) { $u['status'] = user_status($u); if ($want === '' || $u['status']['state'] === $want) $out[] = $u; }
  return ['ok' => true, 'users' => $out];
}
function user_extend_trial(int $id, int $days): array {
  if ($days < 1 || $days > 3650) return ['ok' => false, 'msg' => 'Days must be 1–3650.'];
  db()->prepare('UPDATE users SET trial_ends = MAX(COALESCE(trial_ends, 0), CAST(? AS INTEGER)) + CAST(? AS INTEGER) WHERE id = ?')->execute([now(), $days * 86400, $id]);
  return ['ok' => true];
}
function user_set_plan(int $id, int $planId, ?int $ends = null): array {
  $st = db()->prepare('SELECT days, is_trial_plan FROM plans WHERE id = ?'); $st->execute([$planId]); $pr = $st->fetch();
  if (!$pr) return ['ok' => false, 'msg' => 'Unknown plan.'];
  if ((int)$pr['is_trial_plan'] === 1) return ['ok' => false, 'msg' => 'The Free/trial plan is applied automatically.'];
  $d = $pr['days'];
  $ends ??= now() + (int)$d * 86400;
  db()->prepare('UPDATE users SET plan_id = ?, plan_ends = ? WHERE id = ?')->execute([$planId, $ends, $id]);
  sub_grant_plan($id, $planId, $ends);
  mkt_grant_now($id);
  return ['ok' => true];
}
function user_block(int $id, bool $on): array {
  db()->prepare('UPDATE users SET blocked = ? WHERE id = ?')->execute([$on ? 1 : 0, $id]);
  if ($on) db()->prepare('DELETE FROM sessions WHERE user_id = ? AND is_admin = 0')->execute([$id]);
  return ['ok' => true];
}
function user_resend_verify(int $id): array {
  $st = db()->prepare('SELECT * FROM users WHERE id = ? AND verified_at IS NULL'); $st->execute([$id]); $u = $st->fetch();
  if (!$u) return ['ok' => false, 'msg' => 'User is already verified or does not exist.'];
  if (!otp_send($u)) return ['ok' => false, 'msg' => 'A code was sent less than a minute ago. Try again shortly.'];
  return ['ok' => true];
}

function payments_list(): array {
  return ['ok' => true, 'payments' => db()->query('SELECT pay.*, u.email, p.name AS plan_name FROM payments pay LEFT JOIN users u ON u.id = pay.user_id LEFT JOIN plans p ON p.id = pay.plan_id ORDER BY pay.id DESC LIMIT 500')->fetchAll(),
    'credit_orders' => db()->query('SELECT o.*, u.email FROM credit_orders o LEFT JOIN users u ON u.id = o.user_id ORDER BY o.id DESC LIMIT 500')->fetchAll()];
}
function payment_add_manual(array $in): array {
  $uid = (int)($in['user_id'] ?? 0); $pid = (int)($in['plan_id'] ?? 0); $amt = paise((string)($in['amount_rupees'] ?? ''));
  $st = db()->prepare('SELECT 1 FROM users WHERE id = ?'); $st->execute([$uid]);
  if (!$st->fetchColumn() || $amt === null) return ['ok' => false, 'msg' => 'Pick a user and a valid amount.'];
  $r = user_set_plan($uid, $pid); if (!$r['ok']) return $r;
  db()->prepare("INSERT INTO payments (user_id, plan_id, amount_paise, method, ref, status, created_at) VALUES (?,?,?,'manual',?,'paid',?)")->execute([$uid, $pid, $amt, str_in($in, 'ref', 120), now()]);
  return ['ok' => true];
}

// Razorpay secrets are write-only: the admin page only learns whether they are set.
function settings_get(): array {
  return ['ok' => true, 'settings' => ['trial_days' => (int)setting('trial_days', '90'), 'trial_mode' => trial_mode(), 'reminders' => setting('reminders', 'on'),
    'online_pay' => setting('online_pay', 'off'), 'whatsapp' => whatsapp_number(), 'rzp_key_id' => (string)setting('rzp_key_id', ''),
    'rzp_secret_set' => (string)setting('rzp_key_secret', '') !== '', 'rzp_webhook_set' => (string)setting('rzp_webhook_secret', '') !== '',
    'webhook_url' => 'https://thesunny.in/api/pay/webhook',
    'mkt_credit_inr' => mkt_credit_setting('mkt_credit_inr'), 'mkt_credit_margin' => mkt_credit_setting('mkt_credit_margin'),
    'mkt_price_video' => (int)mkt_credit_setting('mkt_price_video'), 'mkt_price_image' => (int)mkt_credit_setting('mkt_price_image'), 'mkt_price_publish' => (int)mkt_credit_setting('mkt_price_publish'),
    'mkt_platform_cap_inr_month' => (int)mkt_credit_setting('mkt_platform_cap_inr_month'),
    'mkt_credit_packs' => array_map(fn($p) => ['credits' => $p['credits'], 'price_rupees' => $p['price_paise'] / 100], mkt_credit_packs())]];
}
// Validates the credit settings present in $in. Returns ['set' => key => value] or ['msg' => ...]; absent keys keep their value.
function mkt_credit_settings_validate(array $in): array {
  $bad = fn($f) => ['msg' => "Credit settings: $f is out of range."]; $set = [];
  foreach (['mkt_credit_inr' => [0.01, 100], 'mkt_credit_margin' => [1, 20]] as $k => [$lo, $hi]) {
    if (!array_key_exists($k, $in)) continue;
    $v = $in[$k]; if (!is_scalar($v) || is_bool($v) || !is_numeric(trim((string)$v)) || (float)$v < $lo || (float)$v > $hi) return $bad($k);
    $set[$k] = trim((string)$v);
  }
  foreach (['mkt_price_video' => 100000, 'mkt_price_image' => 100000, 'mkt_price_publish' => 100000, 'mkt_platform_cap_inr_month' => 10000000] as $k => $hi) {
    if (!array_key_exists($k, $in)) continue;
    $v = $in[$k]; if (!is_scalar($v) || is_bool($v) || !preg_match('/^\d{1,8}$/', trim((string)$v)) || (int)$v > $hi) return $bad($k);
    $set[$k] = (string)(int)$v;
  }
  if (array_key_exists('mkt_credit_packs', $in)) {
    $p = $in['mkt_credit_packs']; if (is_string($p)) $p = json_decode($p, true);
    if (!is_array($p) || count($p) > 6) return $bad('mkt_credit_packs');
    $out = [];
    foreach ($p as $row) {
      if (!is_array($row) || !isset($row['credits'], $row['price_rupees']) || !is_scalar($row['credits']) || !is_scalar($row['price_rupees']) || !preg_match('/^\d{1,7}$/', trim((string)$row['credits']))) return $bad('mkt_credit_packs');
      $c = (int)$row['credits']; $pp = paise((string)$row['price_rupees']);
      if ($c < 1 || $c > 1000000 || $pp === null || $pp < 100 || $pp > 10000000) return $bad('mkt_credit_packs');
      $out[] = ['credits' => $c, 'price_paise' => $pp];
    }
    $set['mkt_credit_packs'] = json_encode($out);
  }
  return ['set' => $set];
}
function settings_save(array $in): array {
  $d = (int)($in['trial_days'] ?? 0);
  if ($d < 1 || $d > 365) return ['ok' => false, 'msg' => 'Trial days must be 1–365.'];
  $mode = $in['trial_mode'] ?? trial_mode();
  if (!in_array($mode, ['account', 'project'], true)) return ['ok' => false, 'msg' => 'Trial mode must be account or project.'];
  $rem = ($in['reminders'] ?? 'on') === 'off' ? 'off' : 'on';
  $keyId = str_in($in, 'rzp_key_id', 60);
  if ($keyId !== '' && !preg_match('/^rzp_(test|live)_[A-Za-z0-9]{6,40}$/', $keyId)) return ['ok' => false, 'msg' => 'Razorpay Key Id looks wrong (it starts with rzp_live_ or rzp_test_).'];
  $secret = str_in($in, 'rzp_key_secret', 100); $wh = str_in($in, 'rzp_webhook_secret', 100);
  if (($secret !== '' && !preg_match('/^[A-Za-z0-9]{10,100}$/', $secret)) || ($wh !== '' && strlen($wh) < 8))
    return ['ok' => false, 'msg' => 'Key Secret or Webhook Secret looks wrong.'];
  $wa = null;
  if (array_key_exists('whatsapp', $in)) {
    $wa = preg_replace('/[\s+\-]/', '', (string)$in['whatsapp']);
    if ($wa !== '' && !preg_match('/^[0-9]{10,15}$/', $wa)) return ['ok' => false, 'msg' => 'WhatsApp number needs 10–15 digits.'];
  }
  $online = ($in['online_pay'] ?? 'off') === 'on' ? 'on' : 'off';
  $haveSecret = $secret !== '' || (string)setting('rzp_key_secret', '') !== '';
  $haveWh = $wh !== '' || (string)setting('rzp_webhook_secret', '') !== '';
  if ($online === 'on' && ($keyId === '' || !$haveSecret || !$haveWh)) return ['ok' => false, 'msg' => 'Add Key Id, Key Secret and Webhook Secret before turning online payment on.'];
  $cs = mkt_credit_settings_validate($in);
  if (isset($cs['msg'])) return ['ok' => false, 'msg' => $cs['msg']];
  foreach ($cs['set'] as $k => $v) setting_set($k, $v);
  if ($wa !== null) setting_set('whatsapp', $wa);
  setting_set('trial_days', (string)$d); setting_set('trial_mode', $mode); setting_set('reminders', $rem); setting_set('rzp_key_id', $keyId); setting_set('online_pay', $online);
  if ($secret !== '') setting_set('rzp_key_secret', $secret);
  if ($wh !== '') setting_set('rzp_webhook_secret', $wh);
  return ['ok' => true];
}

function whatsapp_number(): string { return preg_replace('/\D/', '', (string)setting('whatsapp', '')); }
