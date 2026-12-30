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
  $ro = mkt_member_read_only((int)$u['id'], (int)($ws ?? 0));
  if ($ws !== null) mkt_ws_use($ws);
  return ['user' => $u, 'ws' => $ws, 'read_only' => $ro, 'access' => $acc];
}

// Read-only rule for a member and workspace (w = 0: no workspace yet): a workspace that is not active, or an expired
// plan with no purchased credits left. Expired plans stay writable while purchased credits remain (spec 6.2, decision 2b).
// Access states other than trial / active / expired (the guard refuses those) are read-only too.
function mkt_member_read_only(int $uid, int $w): bool {
  $st = db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$uid]); $u = $st->fetch();
  if (!$u) return true;
  if ($w > 0) {
    $st = db()->prepare('SELECT status FROM mkt_workspaces WHERE id = ? AND user_id = ?'); $st->execute([$w, $uid]);
    if ($st->fetchColumn() !== 'active') return true;
  }
  $acc = project_access($u, 'marketing-agent');
  if (!in_array($acc['state'], ['trial', 'active', 'expired'], true)) return true;
  return $acc['state'] === 'expired' && mkt_balance($uid)['paid'] <= 0;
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
    'credits' => mkt_balance((int)$g['user']['id'])['total'], 'access' => mkt_member_access($g['access']), 'read_only' => $g['read_only'],
    'admin_viewed_at' => mkt_member_admin_viewed_at((int)$g['ws'])];
}

// "at" of the newest admin content view of this workspace (target 'w<N>: <reason>'; the colon keeps w1 apart from w11), or null.
function mkt_member_admin_viewed_at(int $w): ?int {
  $st = db()->prepare("SELECT MAX(at) FROM audit_log WHERE action = 'mkt-content-view' AND target LIKE ?"); $st->execute(['w' . $w . ':%']);
  $at = $st->fetchColumn();
  return $at === false || $at === null ? null : (int)$at;
}

// Member deletes their own workspace after typing its name exactly. Allowed while read-only (route write flag is false).
function mkt_member_ws_delete(array $g): array {
  $uid = (int)$g['user']['id']; $w = (int)$g['ws']; $in = body();
  $key = 'mkt-ws-delete:' . $uid;
  if (rate_count($key, 86400) >= 5) json_out(['ok' => false, 'msg' => 'Too many attempts. Please try again tomorrow.'], 429);
  rate_hit($key);
  $name = '';
  foreach (mkt_ws_list($uid) as $r) if ($r['id'] === $w) $name = $r['name'];
  $c = $in['confirm'] ?? null;
  if (!is_string($c) || $name === '' || !hash_equals($name, trim($c))) json_out(['ok' => false, 'msg' => 'Type your workspace name exactly to delete it.'], 422);
  $r = mkt_ws_delete($w, 'user:' . $uid, 'deleted by member');
  if (!$r['ok']) json_out($r, 409);
  return ['ok' => true];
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
    '/api/mkt/my/campaigns' => mkt_member_route('mkt_member_campaigns', false), '/api/mkt/my/campaign' => mkt_member_route('mkt_member_campaign', false),
    '/api/mkt/my/report' => mkt_member_route('mkt_member_report', false),
    '/api/mkt/my/pack' => mkt_member_route('mkt_member_pack', false),
    '/api/mkt/my/connections' => mkt_member_route('mkt_member_connections', false),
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
  return ['/api/mkt/my/campaign-new' => mkt_member_route('mkt_member_campaign_new', true), '/api/mkt/my/decide' => mkt_member_route('mkt_member_decide', true),
    '/api/mkt/my/job-retry' => mkt_member_route('mkt_member_job_retry', true), '/api/mkt/my/pub-retry' => mkt_member_route('mkt_member_pub_retry', true),
    '/api/mkt/my/pub-cancel' => mkt_member_route('mkt_member_pub_cancel', true),
    '/api/mkt/my/onboard' => mkt_member_route('mkt_member_onboard', true, false), '/api/mkt/my/brand' => mkt_member_route('mkt_member_brand_save', true),
    '/api/mkt/my/website-add' => mkt_member_route('mkt_member_site_add', true), '/api/mkt/my/website-verify' => mkt_member_route('mkt_member_site_verify', true),
    '/api/mkt/my/website-delete' => mkt_member_route('mkt_member_site_delete', true),
    '/api/mkt/my/kb-refresh' => mkt_member_route('mkt_member_kb_refresh', true),
    '/api/mkt/my/mydata-note' => mkt_member_route('mkt_member_mydata_note', true), '/api/mkt/my/mydata-note-delete' => mkt_member_route('mkt_member_mydata_note_delete', true),
    '/api/mkt/my/mydata-upload' => mkt_member_route('mkt_member_mydata_upload', true), '/api/mkt/my/mydata-file-delete' => mkt_member_route('mkt_member_mydata_file_delete', true),
    '/api/mkt/my/oauth-start' => mkt_member_route('mkt_member_oauth_start', true), '/api/mkt/my/disconnect' => mkt_member_route('mkt_member_disconnect', true),
    '/api/mkt/my/meta-page' => mkt_member_route('mkt_member_meta_page', true),
    '/api/mkt/my/workspace-delete' => mkt_member_route('mkt_member_ws_delete', true, true, false),
    '/api/mkt/my/credits-order' => mkt_member_route('mkt_member_credits_order', true, true, false), '/api/mkt/my/credits-verify' => mkt_member_route('mkt_member_credits_verify', true, true, false)];
}

// ---------- campaigns (M4): list, detail, pack, new, decide, retry, request list ----------

const MKT_MEMBER_REFUSED = [
  'no_auth' => 'We could not confirm this mail came from you (DKIM/DMARC). Send it from your registered address, or use New campaign here.',
  'rate' => 'Daily limit of 20 campaigns reached.', 'reply_cap' => 'Daily limit of 20 replies reached.',
  'read_only' => 'Your workspace is read-only.', 'unknown_version' => 'This reply did not match a campaign.'];

function mkt_member_out_of_credits(string $err): bool { return str_starts_with($err, 'Out of credits') || str_starts_with($err, 'Video limit'); }

// The last 50 commands and refused mails of the current workspace, each with a state the dashboard can show.
function mkt_member_requests(): array {
  $in = "'" . implode("','", array_keys(MKT_MEMBER_REFUSED)) . "'";
  $rows = mkt_db()->query("SELECT id, subject, received, auth_result, campaign_id, kind, reason, status FROM mails
    WHERE kind = 'command' OR (kind = 'ignored' AND reason IN ($in)) ORDER BY id DESC LIMIT 50")->fetchAll();
  $job = mkt_db()->prepare("SELECT id, status, error FROM jobs WHERE kind = 'make_brief' AND json_extract(payload_json, '$.mail_id') = CAST(? AS INTEGER) ORDER BY id DESC LIMIT 1");
  $out = [];
  foreach ($rows as $m) {
    $r = ['id' => (int)$m['id'], 'subject' => (string)$m['subject'], 'received' => (int)$m['received'], 'source' => $m['auth_result'] === 'dashboard' ? 'dashboard' : 'mail',
      'campaign_id' => $m['campaign_id'] === null ? null : (int)$m['campaign_id']];
    if ($m['kind'] === 'ignored') { $r['state'] = 'refused'; $r['message'] = MKT_MEMBER_REFUSED[$m['reason']]; }
    elseif ($r['campaign_id'] !== null) { $r['state'] = 'done'; $r['message'] = ''; }
    else {
      $job->execute([(int)$m['id']]); $j = $job->fetch();
      if ($j && $j['status'] === 'failed') {
        $err = (string)$j['error'];
        $r += ['state' => 'failed', 'message' => $err, 'job_id' => (int)$j['id'], 'out_of_credits' => mkt_member_out_of_credits($err)];
      } elseif ($j && $j['status'] === 'done' && $m['status'] === 'clarify') {
        $r['state'] = 'clarify'; $r['message'] = 'The agent needs one more detail; we mailed you the question. Start a new campaign with that detail added.';
      } elseif ($j && $j['status'] === 'done') { $r['state'] = 'done'; $r['message'] = ''; }
      else { $r['state'] = 'working'; $r['message'] = ''; }
    }
    $out[] = $r;
  }
  return $out;
}

function mkt_member_campaigns(array $g): array {
  $r = mkt_campaigns((string)($_GET['status'] ?? ''));
  foreach ($r['campaigns'] as &$c) unset($c['budget_used']);
  unset($c);
  return $r + ['requests' => mkt_member_requests()];
}

// Failed render_piece / send_approval / revise / reply jobs that belong to this campaign.
function mkt_member_stopped(int $cid): array {
  $db = mkt_db();
  $vs = $db->prepare('SELECT id FROM versions WHERE campaign_id = ?'); $vs->execute([$cid]);
  $vids = array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN));
  $ps = $db->prepare('SELECT p.id FROM pieces p JOIN versions v ON v.id = p.version_id WHERE v.campaign_id = ?'); $ps->execute([$cid]);
  $pids = array_map('intval', $ps->fetchAll(PDO::FETCH_COLUMN));
  $out = [];
  foreach ($db->query("SELECT id, kind, payload_json, error FROM jobs WHERE status = 'failed' AND kind IN ('render_piece','send_approval','revise','reply') ORDER BY id")->fetchAll() as $j) {
    $p = json_decode((string)$j['payload_json'], true); $p = is_array($p) ? $p : [];
    $mine = $j['kind'] === 'render_piece' ? in_array((int)($p['piece_id'] ?? 0), $pids, true) : in_array((int)($p['version_id'] ?? 0), $vids, true);
    if (!$mine) continue;
    $err = (string)$j['error'];
    $out[] = ['job_id' => (int)$j['id'], 'kind' => (string)$j['kind'], 'error' => $err, 'out_of_credits' => mkt_member_out_of_credits($err)];
  }
  return $out;
}

function mkt_member_campaign(array $g): array {
  $r = mkt_campaign((int)($_GET['id'] ?? 0));
  unset($r['campaign']['budget_used']);
  return $r + ['stopped' => mkt_member_stopped((int)$r['campaign']['id'])];
}

// GET report?month=YYYY-MM (default: this IST month): numbers of the rows posted in that month. Pro and Business plans only.
function mkt_member_report(array $g): array {
  if (!mkt_user_limits((int)$g['user']['id'])['mkt_analytics'])
    json_out(['ok' => false, 'need' => 'plan', 'msg' => 'Monthly reports come with the Pro and Business plans.'], 403);
  $tz = new DateTimeZone('Asia/Kolkata');
  $month = (string)($_GET['month'] ?? '');
  $from = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? DateTimeImmutable::createFromFormat('!Y-m', $month, $tz) : false;
  if (!$from) { $from = (new DateTimeImmutable('@' . now()))->setTimezone($tz)->modify('first day of this month')->setTime(0, 0); $month = $from->format('Y-m'); }
  $st = mkt_db()->prepare("SELECT target, COUNT(*) n, SUM(likes) l, SUM(comments) c, SUM(views) v, SUM(reach) r FROM publications WHERE status = 'posted' AND posted_at >= ? AND posted_at < ? GROUP BY target");
  $st->execute([$from->getTimestamp(), $from->modify('+1 month')->getTimestamp()]);
  $zero = fn() => ['posted' => 0, 'likes' => 0, 'comments' => 0, 'views' => 0, 'reach' => 0];
  $by = ['facebook' => $zero(), 'instagram' => $zero(), 'youtube' => $zero()]; $tot = $zero();
  foreach ($st->fetchAll() as $r) {
    $t = (string)$r['target'];
    $pf = str_starts_with($t, 'fb_') ? 'facebook' : (str_starts_with($t, 'ig_') ? 'instagram' : (str_starts_with($t, 'yt_') ? 'youtube' : null));
    if ($pf === null) continue;
    foreach (['posted' => 'n', 'likes' => 'l', 'comments' => 'c', 'views' => 'v', 'reach' => 'r'] as $k => $col) { $by[$pf][$k] += (int)$r[$col]; $tot[$k] += (int)$r[$col]; }
  }
  return ['ok' => true, 'month' => $month, 'totals' => $tot, 'by_platform' => $by];
}

function mkt_member_pack(array $g) { return mkt_pack((int)($_GET['version'] ?? 0)); }

function mkt_member_campaign_new(array $g): array {
  $in = body();
  $text = is_string($in['text'] ?? null) ? trim($in['text']) : '';
  if (mb_strlen($text) < 10 || mb_strlen($text) > 4000) json_out(['ok' => false, 'msg' => 'Please describe the campaign (10 to 4000 characters).'], 422);
  $first = trim((string)strtok($text, "\r\n"));
  $subject = mb_substr($first, 0, 120);
  $email = (string)$g['user']['email'];
  $mid = mkt_tx(function () use ($text, $subject, $email) {
    $db = mkt_db();
    $n = $db->prepare("SELECT COUNT(*) FROM mails WHERE kind = 'command' AND received >= ?"); $n->execute([now() - 86400]);
    if ((int)$n->fetchColumn() >= MKT_MEMBER_CMD_PER_DAY) return 0;
    $db->prepare("INSERT INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, attachments_ignored, text, reason) VALUES (?,?,?,?, 'dashboard', 'new', 'command', 0, ?, 'ok')")
      ->execute(['dash:' . bin2hex(random_bytes(12)), $email, $subject, now(), $text]);
    $id = (int)$db->lastInsertId();
    job_add('make_brief', ['mail_id' => $id]);
    return $id;
  });
  if ($mid === 0) json_out(['ok' => false, 'msg' => 'You can start ' . MKT_MEMBER_CMD_PER_DAY . ' campaigns a day. Please try again tomorrow.'], 429);
  return ['ok' => true, 'mail_id' => $mid];
}

function mkt_member_decide(array $g): array {
  $in = body();
  $vid = (int)($in['version_id'] ?? 0);
  if (!mkt_row('SELECT id FROM versions WHERE id = ?', [$vid])) json_out(['ok' => false, 'msg' => 'Version not found.'], 404);
  $r = mkt_decide($vid, (string)($in['action'] ?? ''), is_string($in['note'] ?? null) ? $in['note'] : '', client_ip(), 'member:' . (int)$g['user']['id']);
  if (!$r['ok']) json_out($r, ($r['state'] ?? '') === 'decided' ? 409 : 422);
  return $r;
}

function mkt_member_job_retry(array $g): array {
  $id = (int)(body()['id'] ?? 0);
  // a publish job is retried through its row (pub-retry): re-running a stopped job would only charge for a no-op
  $kinds = "'" . implode("','", array_diff(MKT_MEMBER_JOB_KINDS, ['publish'])) . "'";
  if (!mkt_row("SELECT id FROM jobs WHERE id = ? AND status = 'failed' AND kind IN ($kinds)", [$id])) json_out(['ok' => false, 'msg' => 'Job not found.'], 404);
  return mkt_job_retry($id);
}

// POST pub-retry {id}: a failed row, or one skipped "not connected", goes back to queued. The id is looked up only in
// the guard's workspace; 404 when it is not there, 409 when the row is not retryable.
function mkt_member_pub_retry(array $g): array {
  $id = (int)(body()['id'] ?? 0);
  if (!mkt_row('SELECT id FROM publications WHERE id = ?', [$id])) json_out(['ok' => false, 'msg' => 'Post not found.'], 404);
  $r = pub_retry($id);
  if (!$r['ok']) json_out(['ok' => false, 'msg' => $r['msg']], 409);
  return $r;
}

// POST pub-cancel {id}: a queued row becomes cancelled. The id is looked up only in the guard's workspace; 404 when it
// is not there, 409 when the row is no longer waiting.
function mkt_member_pub_cancel(array $g): array {
  $id = (int)(body()['id'] ?? 0);
  if (!mkt_row('SELECT id FROM publications WHERE id = ?', [$id])) json_out(['ok' => false, 'msg' => 'Post not found.'], 404);
  $r = pub_cancel($id);
  if (!$r['ok']) json_out(['ok' => false, 'msg' => $r['msg']], 409);
  return $r;
}
