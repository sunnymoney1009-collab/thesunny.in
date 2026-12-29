<?php
// Marketing agent for members: workspace registry and the one guard every /api/mkt/my/* route goes through.

function mkt_ws_max_brands(int $uid): int { return mkt_user_limits($uid)['mkt_max_brands']; }

function mkt_ws_list(int $uid): array {
  $st = db()->prepare("SELECT id, name, status, created_at FROM mkt_workspaces WHERE user_id = ? AND status != 'deleted' ORDER BY id");
  $st->execute([$uid]);
  return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'status' => (string)$r['status'], 'created_at' => (int)$r['created_at']], $st->fetchAll());
}

function mkt_ws_create(int $uid, string $name): int {
  $name = trim($name);
  db()->exec('BEGIN IMMEDIATE');
  try {
    if (count(mkt_ws_list($uid)) >= mkt_ws_max_brands($uid)) throw new DomainException('limit');
    db()->prepare('INSERT INTO mkt_workspaces (user_id, name, created_at) VALUES (?,?,?)')->execute([$uid, $name, now()]);
    $id = (int)db()->lastInsertId();
    if (file_exists(mkt_ws_dir() . "/w$id.sqlite")) throw new RuntimeException('workspace file already exists');
    db()->exec('COMMIT');
    return $id;
  } catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (PDOException $x) {} throw $e; }
}

// Before launch (project row unpublished) only emails listed in the app setting mkt_beta_emails may use the agent.
function mkt_member_launched(string $email): bool {
  $st = db()->prepare("SELECT published FROM projects WHERE slug = 'marketing-agent'"); $st->execute();
  if ((int)$st->fetchColumn() === 1) return true;
  $beta = array_filter(array_map('norm_email', explode(',', (string)setting('mkt_beta_emails', ''))));
  return in_array(norm_email($email), $beta, true);
}

function mkt_member_guard(bool $post, bool $need_ws = true): array {
  $u = member_or_401();
  if (!mkt_member_launched((string)$u['email']))
    json_out(['ok' => false, 'msg' => 'AI Marketing Agent is not available yet.'], 403);
  if ($post) require_csrf();
  $acc = project_access($u, 'marketing-agent');
  if (!in_array($acc['state'], ['trial', 'active', 'expired'], true))
    json_out(['ok' => false, 'msg' => 'Please start the AI Marketing Agent trial first.'], 403);
  $own = mkt_ws_list((int)$u['id']);
  $ws = null; $row = null;
  if (isset($_GET['ws']) && (!is_string($_GET['ws']) || $_GET['ws'] !== '')) {
    if (is_string($_GET['ws'])) foreach ($own as $r) if ((string)$r['id'] === $_GET['ws']) $row = $r;
    if (!$row) json_out(['ok' => false, 'msg' => 'Workspace not found.'], 404);
  } elseif ($own) $row = $own[0];
  if ($row) $ws = $row['id'];
  elseif ($need_ws) json_out(['ok' => false, 'need' => 'onboarding'], 409);
  try { mkt_credit_tick((int)$u['id']); } catch (Throwable $e) { error_log('mkt credit tick: ' . $e->getMessage()); }
  // Expired plans stay writable while purchased credits remain (spec 6.2, decision 2b).
  $ro = ($row && $row['status'] === 'suspended') || ($acc['state'] === 'expired' && mkt_balance((int)$u['id'])['paid'] <= 0);
  if ($ws !== null) mkt_ws_use($ws);
  return ['user' => $u, 'ws' => $ws, 'read_only' => $ro, 'access' => $acc];
}

function mkt_member_route(callable $fn, bool $post, bool $need_ws = true, bool $write = true): callable {
  return function () use ($fn, $post, $need_ws, $write) {
    $g = mkt_member_guard($post, $need_ws);
    if ($post && $write && $g['read_only']) json_out($g['ws'] === null ? ['ok' => false, 'msg' => 'Please renew your plan to set up a workspace.'] : ['ok' => false, 'msg' => 'Your workspace is read-only. Renew your plan to continue.'], 403);
    return $fn($g);
  };
}

const MKT_CATEGORIES = ['Retail', 'Manufacturing', 'Healthcare', 'Education', 'Software & IT', 'Food & Restaurant', 'Real Estate', 'Services', 'NGO', 'Other'];

// Origin "scheme://host/" of a website address, or null when it is not an acceptable public site.
function mkt_norm_website(string $raw): ?string {
  $raw = trim($raw);
  if ($raw === '' || strlen($raw) > 200) return null;
  if (!preg_match('~^[a-z][a-z0-9+.\-]*://~i', $raw)) $raw = 'https://' . $raw;
  $p = parse_url($raw);
  if (!$p || empty($p['host'])) return null;
  $scheme = strtolower((string)($p['scheme'] ?? ''));
  if (!in_array($scheme, ['http', 'https'], true)) return null;
  $host = rtrim(strtolower((string)$p['host']), '.');
  if ($host === '' || $host === 'localhost' || !str_contains($host, '.')) return null;
  if (filter_var($host, FILTER_VALIDATE_IP) || preg_match('/^[\d.]+$/', $host)) return null;
  if (!preg_match('/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $host)) return null;
  return "$scheme://$host/";
}

function mkt_member_workspaces(array $g): array {
  return ['ok' => true, 'workspaces' => array_map(fn($w) => ['id' => $w['id'], 'name' => $w['name'], 'status' => $w['status']], mkt_ws_list((int)$g['user']['id'])),
    'max' => mkt_ws_max_brands((int)$g['user']['id']), 'access' => mkt_member_access($g['access'])];
}
function mkt_member_access(array $a): array { return ['state' => $a['state'], 'ends' => $a['ends'], 'days_left' => $a['days_left']]; }

function mkt_member_onboard(array $g): array {
  $in = body(); $uid = (int)$g['user']['id'];
  $name = trim((string)($in['business_name'] ?? '')); $cat = (string)($in['category'] ?? '');
  $country = trim((string)($in['country'] ?? '')); $site = mkt_norm_website((string)($in['website_url'] ?? ''));
  $bad = fn(string $m) => json_out(['ok' => false, 'msg' => $m], 422);
  $nl = mb_strlen($name);
  if ($nl < 2 || $nl > 80) $bad('Business name must be 2 to 80 characters.');
  if (!in_array($cat, MKT_CATEGORIES, true)) $bad('Please choose a business category.');
  if (!preg_match('/^[\p{L} .\-]{2,56}$/u', $country)) $bad('Please enter your country.');
  if ($site === null) $bad('Please enter a valid website address, like https://example.com.');
  $key = 'mkt-onboard:' . $uid;
  if (rate_count($key, 86400) >= 5) json_out(['ok' => false, 'msg' => 'Too many attempts. Please try again tomorrow.'], 429);
  rate_hit($key);
  try { $w = mkt_ws_create($uid, $name); }
  catch (DomainException $e) { json_out(['ok' => false, 'msg' => 'You already have a workspace.'], 409); }
  mkt_ws_use($w);
  try {
    mkt_setting_set('brand_name', $name); mkt_setting_set('business_category', $cat);
    mkt_setting_set('country', $country); mkt_setting_set('website_url', $site); mkt_site_add($site);
    mkt_event('onboard', 'Workspace created: ' . $name);
  } catch (Throwable $e) {
    db()->prepare("UPDATE mkt_workspaces SET status = 'deleted', deleted_at = ? WHERE id = ?")->execute([now(), $w]);
    throw $e;
  }
  audit('user:' . $uid, 'mkt-ws-create', 'w' . $w);
  return ['ok' => true, 'ws' => $w];
}

function mkt_member_overview(array $g): array {
  $o = mkt_overview(); $ws = null;
  foreach (mkt_ws_list((int)$g['user']['id']) as $w) if ($w['id'] === $g['ws']) $ws = $w;
  return ['ok' => true, 'ws' => ['id' => $g['ws'], 'name' => $ws['name'] ?? ''],
    'business' => ['name' => (string)mkt_setting('brand_name', ''), 'category' => (string)mkt_setting('business_category', ''), 'country' => (string)mkt_setting('country', ''),
      'website' => (string)mkt_setting('website_url', ''), 'website_verified' => (bool)mkt_db()->query("SELECT 1 FROM websites WHERE kind = 'primary' AND verified_at IS NOT NULL")->fetchColumn()],
    'connections' => ['meta' => mkt_conn('meta')['connected'], 'google' => mkt_conn('google')['connected']],
    'campaigns' => $o['campaigns'], 'posts' => $o['pieces'] - $o['videos'], 'videos' => $o['videos'], 'pending' => $o['pending'], 'posted_month' => $o['posted_month'],
    'credits' => mkt_balance((int)$g['user']['id'])['total'], 'access' => mkt_member_access($g['access']), 'read_only' => $g['read_only']];
}

function mkt_member_credits(array $g): array {
  $uid = (int)$g['user']['id']; $pl = mkt_user_plan($uid);
  $st = db()->prepare('SELECT at, delta, kind, bucket, usage, note FROM credit_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 50'); $st->execute([$uid]);
  // an admin's note is for admins only: members see a fixed text
  $ledger = array_map(fn($r) => ['at' => (int)$r['at'], 'delta' => (int)$r['delta'], 'kind' => $r['kind'], 'bucket' => $r['bucket'], 'usage' => $r['usage'],
    'note' => $r['kind'] === 'admin' ? 'Adjusted by thesunny.in' : (string)$r['note']], $st->fetchAll());
  $at = mkt_user_row($uid)['mkt_grant_at'] ?? null;
  // no next grant to show when the current plan has no monthly credits
  $entitled = in_array($g['access']['state'], ['trial', 'active'], true) && (int)($pl['plan']['mkt_credits_month'] ?? 0) > 0;
  $online = pay_online();
  $packs = $online ? mkt_credit_packs() : [];
  return ['ok' => true, 'balance' => mkt_balance($uid), 'next_grant_at' => ($entitled && $at !== null) ? (int)$at + MKT_GRANT_DAYS * 86400 : null,
    'plan' => ['name' => (string)$pl['plan']['name'], 'paid' => $pl['paid']], 'limits' => mkt_user_limits($uid), 'usage' => mkt_credit_usage($uid, 6), 'ledger' => $ledger,
    'storage' => ['used' => mydata_ws_usage_bytes(), 'cap' => mkt_ws_storage_mb() * 1048576], 'packs' => array_values($packs), 'online' => $online];
}

// path => handler
function mkt_member_get_routes(): array {
  return [
    '/api/mkt/my/workspaces' => mkt_member_route('mkt_member_workspaces', false, false),
    '/api/mkt/my/overview' => mkt_member_route('mkt_member_overview', false),
    '/api/mkt/my/credits' => mkt_member_route('mkt_member_credits', false),
    '/api/mkt/my/brand' => mkt_member_route('mkt_member_brand_get', false),
    '/api/mkt/my/websites' => mkt_member_route('mkt_member_sites', false),
    '/api/mkt/my/kb' => mkt_member_route('mkt_member_kb_list', false),
    '/api/mkt/my/mydata' => mkt_member_route('mkt_member_mydata_list', false),
    '/api/mkt/my/mydata-file' => mkt_member_route('mkt_member_mydata_file', false),
  ];
}
function mkt_member_credits_order(array $g): array {
  $u = $g['user']; $uid = (int)$u['id'];
  if (!pay_online()) return ['ok' => false, 'msg' => 'Online payment is not open yet. Use the contact form and I will add credits for you.'];
  $i = body()['pack'] ?? null; $packs = mkt_credit_packs();
  if (!(is_int($i) || (is_string($i) && ctype_digit($i))) || !isset($packs[(int)$i])) json_out(['ok' => false, 'msg' => 'This credit pack is not available.'], 422);
  $key = 'mkt-credit-order:' . $uid;
  if (rate_count($key, 3600) >= 10) json_out(['ok' => false, 'msg' => 'Too many tries. Please wait an hour.'], 429);
  rate_hit($key);
  $p = $packs[(int)$i];
  $o = rzp_api('POST', '/orders', ['amount' => $p['price_paise'], 'currency' => 'INR', 'receipt' => 'u' . $uid . '-c' . $p['credits'] . '-' . now(),
    'notes' => ['user_id' => (string)$uid, 'kind' => 'credits', 'credits' => (string)$p['credits']]]);
  if (!$o) return ['ok' => false, 'msg' => 'Payment could not start. Please try again in a minute.'];
  db()->prepare("INSERT INTO credit_orders (user_id, credits, amount_paise, ref, status, created_at) VALUES (?,?,?,?,'created',?)")
    ->execute([$uid, $p['credits'], $p['price_paise'], $o['id'], now()]);
  return ['ok' => true, 'key_id' => setting('rzp_key_id'), 'order_id' => $o['id'], 'amount' => $p['price_paise'], 'currency' => 'INR', 'credits' => $p['credits'], 'name' => $u['name'], 'email' => $u['email']];
}
function mkt_member_credits_verify(array $g): array {
  $in = body(); $o = str_in($in, 'razorpay_order_id', 60); $p = str_in($in, 'razorpay_payment_id', 60); $sig = str_in($in, 'razorpay_signature', 128);
  $secret = (string)setting('rzp_key_secret', '');
  if ($secret === '' || $o === '' || $p === '' || !hash_equals(hash_hmac('sha256', "$o|$p", $secret), $sig))
    return ['ok' => false, 'msg' => 'Payment could not be confirmed. If money was taken, it will be confirmed automatically in a few minutes, or write to me.'];
  if (!mkt_credit_order_grant($o, $p, (int)$g['user']['id'])) return ['ok' => false, 'msg' => 'Payment does not match your account. Please write to me.'];
  $st = db()->prepare('SELECT credits FROM credit_orders WHERE ref = ?'); $st->execute([$o]);
  return ['ok' => true, 'msg' => 'Payment received. ' . (int)$st->fetchColumn() . ' credits added.'];
}

function mkt_member_post_routes(): array {
  return ['/api/mkt/my/onboard' => mkt_member_route('mkt_member_onboard', true, false), '/api/mkt/my/brand' => mkt_member_route('mkt_member_brand_save', true),
    '/api/mkt/my/website-add' => mkt_member_route('mkt_member_site_add', true), '/api/mkt/my/website-verify' => mkt_member_route('mkt_member_site_verify', true),
    '/api/mkt/my/website-delete' => mkt_member_route('mkt_member_site_delete', true),
    '/api/mkt/my/kb-refresh' => mkt_member_route('mkt_member_kb_refresh', true),
    '/api/mkt/my/mydata-note' => mkt_member_route('mkt_member_mydata_note', true), '/api/mkt/my/mydata-note-delete' => mkt_member_route('mkt_member_mydata_note_delete', true),
    '/api/mkt/my/mydata-upload' => mkt_member_route('mkt_member_mydata_upload', true), '/api/mkt/my/mydata-file-delete' => mkt_member_route('mkt_member_mydata_file_delete', true),
    '/api/mkt/my/credits-order' => mkt_member_route('mkt_member_credits_order', true, true, false), '/api/mkt/my/credits-verify' => mkt_member_route('mkt_member_credits_verify', true, true, false)];
}
