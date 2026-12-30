<?php
// Admin Marketing API (M6 Task 3). The list shows counts and statuses only; content is shown only after a logged reason.
// Every read of a member workspace goes through mkt_ws_use($w) and returns to workspace 0 in finally. A workspace whose
// DB file does not exist is never opened (mkt_db() would create an empty one).

const MKT_WSA_REASON_MIN = 10;
const MKT_WSA_REASON_MAX = 180;
const MKT_WSA_OPEN_SECS = 3600;
const MKT_PLATFORM_KEYS = ['mkt_meta_review', 'mkt_google_review', 'mkt_yt_units_day', 'mkt_yt_owner_share', 'mkt_meta_insight_scopes'];

// The workspace id from the request ($_GET, else the JSON body): a positive integer that exists and is not deleted, else 404.
function mkt_wsa_row(bool $post): array {
  $v = $post ? (body()['w'] ?? null) : ($_GET['w'] ?? null);
  if (is_string($v) && preg_match('/^[1-9]\d{0,9}$/', $v)) $v = (int)$v;
  if (!is_int($v) || $v <= 0) json_out(['ok' => false, 'msg' => 'Workspace not found.'], 404);
  $st = db()->prepare("SELECT id, user_id, name, status FROM mkt_workspaces WHERE id = ? AND status != 'deleted'"); $st->execute([$v]);
  $r = $st->fetch();
  if (!$r) json_out(['ok' => false, 'msg' => 'Workspace not found.'], 404);
  return $r;
}
function mkt_wsa_file_ok(int $w): bool { return is_file(mkt_ws_dir() . "/w$w.sqlite"); }
// Same as mkt_wsa_row, and the DB file must exist (content reads).
function mkt_wsa_open_row(bool $post): array {
  $r = mkt_wsa_row($post);
  if (!mkt_wsa_file_ok((int)$r['id'])) json_out(['ok' => false, 'msg' => 'Workspace not found.'], 404);
  return $r;
}

function mkt_wsa_dir_bytes(string $d): int {
  if (!is_dir($d)) return 0;
  $n = 0;
  foreach (array_diff(scandir($d) ?: [], ['.', '..']) as $e) { $p = "$d/$e"; $n += is_link($p) ? 0 : (is_dir($p) ? mkt_wsa_dir_bytes($p) : (int)@filesize($p)); }
  return $n;
}
function mkt_wsa_cut(string $s, int $n): string { return mb_substr(mkt_redact($s), 0, $n); }

// One list row. Reads the member workspace (when its file exists) and always returns to workspace 0.
function mkt_wsa_row_view(array $r, int $month): array {
  $w = (int)$r['id']; $uid = (int)$r['user_id'];
  $st = db()->prepare('SELECT email FROM users WHERE id = ?'); $st->execute([$uid]);
  $led = db()->prepare('SELECT COALESCE(SUM(real_inr), 0) FROM credit_ledger WHERE ws = ? AND at >= ?'); $led->execute([$w, $month]);
  $out = ['w' => $w, 'name' => (string)$r['name'], 'status' => (string)$r['status'], 'user_id' => $uid, 'email' => (string)($st->fetchColumn() ?: ''),
    'plan' => (string)(mkt_user_plan($uid)['plan']['name'] ?? ''), 'credits' => mkt_balance($uid)['total'], 'storage_mb' => null, 'websites' => null, 'websites_verified' => null,
    'meta' => ['connected' => false, 'last_error' => ''], 'google' => ['connected' => false, 'last_error' => ''], 'campaigns' => null, 'pending' => null, 'published' => null,
    'last_error' => '', 'ai_inr_month' => round((float)$led->fetchColumn(), 2), 'deleted_at' => $r['deleted_at'] === null ? null : (int)$r['deleted_at'], 'stats' => null];
  if ($r['status'] === 'deleted') return $out; // nothing is opened for a deleted workspace
  $bad = function () use (&$out) { $out['stats'] = false; $out['error'] = 'Could not read this workspace.'; };
  if (!mkt_wsa_file_ok($w)) { $bad(); return $out; }
  try {
    mkt_ws_use($w);
    $db = mkt_db();
    $one = fn(string $q) => (int)$db->query($q)->fetchColumn();
    $out['campaigns'] = $one('SELECT COUNT(*) FROM campaigns');
    $out['pending'] = $one("SELECT COUNT(*) FROM campaigns c JOIN versions v ON v.campaign_id = c.id AND v.n = c.current_version WHERE v.status = 'sent' AND c.status NOT IN ('approved','rejected')");
    $out['published'] = $one("SELECT COUNT(*) FROM publications WHERE status = 'posted'");
    $out['websites'] = $one('SELECT COUNT(*) FROM websites');
    $out['websites_verified'] = $one('SELECT COUNT(*) FROM websites WHERE verified_at IS NOT NULL');
    foreach (['meta' => 'meta', 'google' => 'google'] as $k => $p) { $c = mkt_conn($p); $out[$k] = ['connected' => $c['connected'], 'last_error' => mkt_wsa_cut($c['last_error'], 160)]; }
    $e = $db->query("SELECT error FROM jobs WHERE status = 'failed' ORDER BY updated_at DESC, id DESC LIMIT 1")->fetchColumn();
    $out['last_error'] = $e === false || $e === null ? '' : mkt_wsa_cut((string)$e, 160);
    $out['storage_mb'] = round((mkt_wsa_dir_bytes(mkt_ws_media_root()) + mkt_wsa_dir_bytes(mkt_ws_mydata_root())) / 1048576, 1);
    $out['stats'] = true;
  } catch (Throwable $e) {
    $out = array_merge($out, ['campaigns' => null, 'pending' => null, 'published' => null, 'websites' => null, 'websites_verified' => null, 'storage_mb' => null,
      'meta' => ['connected' => false, 'last_error' => ''], 'google' => ['connected' => false, 'last_error' => ''], 'last_error' => '']);
    $bad();
    error_log("mkt_wsa_list w$w: " . get_class($e));
  } finally { mkt_ws_use(0); }
  return $out;
}

function mkt_wsa_list(string $state): array {
  $where = $state === 'deleted' ? "status = 'deleted'" : "status IN ('active','suspended')";
  $rows = db()->query("SELECT id, user_id, name, status, deleted_at FROM mkt_workspaces WHERE id > 0 AND $where ORDER BY id")->fetchAll();
  $month = mkt_month_start();
  return ['ok' => true, 'workspaces' => array_map(fn($r) => mkt_wsa_row_view($r, $month), $rows)];
}

function mkt_wsa_status(int $w, $status): array {
  if (!is_string($status) || !in_array($status, ['active', 'suspended'], true)) return ['ok' => false, 'msg' => 'Status must be active or suspended.'];
  db()->prepare("UPDATE mkt_workspaces SET status = ? WHERE id = ? AND id > 0 AND status != 'deleted'")->execute([$status, $w]);
  return ['ok' => true];
}

function mkt_wsa_delete(array $ws, $confirm): array {
  if (!is_string($confirm) || !hash_equals((string)$ws['name'], trim($confirm))) json_out(['ok' => false, 'msg' => 'Type the workspace name exactly to delete it.'], 422);
  $r = mkt_ws_delete((int)$ws['id'], mkt_admin_actor(), 'deleted by admin');
  if (!$r['ok']) json_out($r, $r['msg'] === 'Workspace not found.' ? 404 : 409);
  return ['ok' => true];
}

function mkt_wsa_content_open(array $ws, $reason): array {
  $reason = is_string($reason) ? trim($reason) : '';
  $n = mb_strlen($reason);
  if ($n < MKT_WSA_REASON_MIN || $n > MKT_WSA_REASON_MAX) return ['ok' => false, 'msg' => 'Give a reason of ' . MKT_WSA_REASON_MIN . ' to ' . MKT_WSA_REASON_MAX . ' characters.'];
  $w = (int)$ws['id'];
  audit(mkt_admin_actor(), 'mkt-content-view', "w$w: $reason");
  try { mkt_ws_use($w); $c = mkt_campaigns()['campaigns']; } finally { mkt_ws_use(0); }
  return ['ok' => true, 'workspace' => ['w' => $w, 'name' => (string)$ws['name']], 'campaigns' => $c];
}

// This admin must have opened this workspace with a reason in the last hour.
function mkt_wsa_recent_open(int $w): bool {
  $a = current_admin();
  $st = db()->prepare("SELECT 1 FROM audit_log WHERE actor = ? AND action = 'mkt-content-view' AND target LIKE ? AND at >= ? LIMIT 1");
  $st->execute(['admin:' . ($a['id'] ?? 0), "w$w:%", now() - MKT_WSA_OPEN_SECS]);
  return (bool)$st->fetchColumn();
}
function mkt_wsa_content_campaign(array $ws, $id): array {
  $w = (int)$ws['id'];
  if (!mkt_wsa_recent_open($w)) json_out(['ok' => false, 'msg' => 'Open the content with a reason first.'], 403);
  $id = is_string($id) && preg_match('/^[1-9]\d{0,9}$/', $id) ? (int)$id : $id;
  if (!is_int($id) || $id <= 0) json_out(['ok' => false, 'msg' => 'Campaign not found.'], 404);
  try { mkt_ws_use($w); return mkt_campaign($id); } finally { mkt_ws_use(0); }
}

// Failed jobs and failed AI calls of the last 30 days, newest first, at most 100, redacted.
function mkt_wsa_errors(array $ws): array {
  $w = (int)$ws['id']; $since = now() - 30 * 86400; $rows = [];
  try {
    mkt_ws_use($w); $db = mkt_db();
    $j = $db->prepare("SELECT id, kind, error, updated_at AS at FROM jobs WHERE status = 'failed' AND updated_at >= ? ORDER BY updated_at DESC, id DESC LIMIT 100"); $j->execute([$since]);
    foreach ($j->fetchAll() as $r) $rows[] = ['source' => 'job', 'what' => (string)$r['kind'], 'at' => (int)$r['at'], 'error' => mkt_wsa_cut((string)($r['error'] ?? ''), 300)];
    $a = $db->prepare('SELECT id, task, provider, error, at FROM ai_calls WHERE ok = 0 AND at >= ? ORDER BY at DESC, id DESC LIMIT 100'); $a->execute([$since]);
    foreach ($a->fetchAll() as $r) $rows[] = ['source' => 'ai', 'what' => trim($r['provider'] . ' ' . $r['task']), 'at' => (int)$r['at'], 'error' => mkt_wsa_cut((string)($r['error'] ?? ''), 300)];
  } finally { mkt_ws_use(0); }
  usort($rows, fn($x, $y) => $y['at'] <=> $x['at']);
  return ['ok' => true, 'errors' => array_slice($rows, 0, 100)];
}

function mkt_wsa_platform_get(): array {
  mkt_ws_use(0); $s = [];
  foreach (MKT_PLATFORM_KEYS as $k) $s[$k] = (string)mkt_setting($k, MKT_SETTING_DEFAULTS[$k]);
  return ['ok' => true, 'settings' => $s];
}
function mkt_wsa_platform_save(array $in): array {
  $v = mkt_platform_validate(array_intersect_key($in, array_flip(MKT_PLATFORM_KEYS)));
  if (!$v['ok']) return $v;
  mkt_ws_use(0);
  foreach ($v['set'] as $k => $x) mkt_setting_set($k, $x);
  return ['ok' => true];
}

function mkt_wsa_get_routes(): array {
  return [
    '/api/admin/mkt-workspaces' => function () { require_admin(); return mkt_wsa_list(($_GET['state'] ?? '') === 'deleted' ? 'deleted' : ''); },
    '/api/admin/mkt-ws-errors' => function () { require_admin(); return mkt_wsa_errors(mkt_wsa_open_row(false)); },
    '/api/admin/mkt-platform' => function () { require_admin(); return mkt_wsa_platform_get(); },
    '/api/admin/mkt-content-campaign' => function () { require_admin(); return mkt_wsa_content_campaign(mkt_wsa_open_row(false), $_GET['id'] ?? null); },
  ];
}
function mkt_wsa_post_routes(): array {
  $in = fn() => body();
  return [
    '/api/admin/mkt-ws-status' => ['mkt-ws-status', function () use ($in) { $r = mkt_wsa_row(true); return mkt_wsa_status((int)$r['id'], $in()['status'] ?? null); }],
    '/api/admin/mkt-ws-delete' => ['mkt-ws-delete-admin', function () use ($in) { return mkt_wsa_delete(mkt_wsa_row(true), $in()['confirm'] ?? null); }],
    '/api/admin/mkt-content-open' => ['mkt-content-open', function () use ($in) { return mkt_wsa_content_open(mkt_wsa_open_row(true), $in()['reason'] ?? null); }],
    '/api/admin/mkt-platform' => ['mkt-platform', function () use ($in) { return mkt_wsa_platform_save($in()); }],
  ];
}
