<?php
// Marketing credits: plan limits (this part), ledger and metering come in later tasks.

const MKT_PLAN_LIMITS = ['mkt_credits_month', 'mkt_max_brands', 'mkt_max_websites', 'mkt_max_social', 'mkt_video_month', 'mkt_storage_mb', 'mkt_yt_per_day', 'mkt_analytics'];
const MKT_PLAN_LIMIT_DEFAULTS = ['mkt_credits_month' => 0, 'mkt_max_brands' => 1, 'mkt_max_websites' => 1, 'mkt_max_social' => 1, 'mkt_video_month' => 0, 'mkt_storage_mb' => 500, 'mkt_yt_per_day' => 0, 'mkt_analytics' => 0];

// The Free/trial plan row (is_trial_plan = 1). Falls back to built-in values if the row is missing.
function mkt_trial_plan(): array {
  $p = db()->query('SELECT * FROM plans WHERE is_trial_plan = 1 ORDER BY id LIMIT 1')->fetch();
  if ($p) return $p;
  return ['id' => 0, 'name' => 'Free/trial', 'price_paise' => 0, 'days' => 30, 'projects_json' => '["marketing-agent"]', 'active' => 0, 'sort' => 99, 'is_trial_plan' => 1,
          'mkt_credits_month' => 100, 'mkt_max_brands' => 1, 'mkt_max_websites' => 1, 'mkt_max_social' => 1, 'mkt_video_month' => 2, 'mkt_storage_mb' => 500, 'mkt_yt_per_day' => 0, 'mkt_analytics' => 0];
}

// The user's paid marketing plan: the 'marketing-agent' subscription row is the source of truth (admin extend and revoke
// write it). While it is active and unexpired, its plan_id, else users.plan_id, gives the plan (non-trial, includes
// marketing-agent). Anything else is the Free/trial plan.
function mkt_user_plan(int $uid): array {
  $st = db()->prepare("SELECT status, ends, plan_id FROM subscriptions WHERE user_id = ? AND project_slug = 'marketing-agent'");
  $st->execute([$uid]); $sub = $st->fetch();
  if ($sub && $sub['status'] === 'active' && (int)$sub['ends'] > now()) {
    $u = db()->prepare('SELECT plan_id FROM users WHERE id = ?'); $u->execute([$uid]);
    $pl = db()->prepare('SELECT * FROM plans WHERE id = ? AND is_trial_plan = 0');
    foreach ([$sub['plan_id'], $u->fetchColumn()] as $pid) {
      if ($pid === null || $pid === false) continue;
      $pl->execute([(int)$pid]); $p = $pl->fetch();
      if ($p && in_array('marketing-agent', json_decode((string)$p['projects_json'], true) ?: [], true)) return ['plan' => $p, 'paid' => true];
    }
  }
  return ['plan' => mkt_trial_plan(), 'paid' => false];
}

function mkt_user_limits(int $uid): array {
  $p = mkt_user_plan($uid)['plan']; $out = [];
  foreach (MKT_PLAN_LIMITS as $k) $out[$k] = (int)($p[$k] ?? MKT_PLAN_LIMIT_DEFAULTS[$k]);
  return $out;
}

// Owner user of a member workspace; null for workspace 0 or an unknown id.
function mkt_ws_user(int $w): ?int {
  if ($w <= 0) return null;
  $st = db()->prepare('SELECT user_id FROM mkt_workspaces WHERE id = ?'); $st->execute([$w]); $u = $st->fetchColumn();
  return $u === false ? null : (int)$u;
}

// Limits for the current member workspace (mkt_ws_current() > 0).
function mkt_ws_limits(): array {
  $uid = mkt_ws_user(mkt_ws_current());
  return $uid === null ? MKT_PLAN_LIMIT_DEFAULTS : mkt_user_limits($uid);
}

// ---- Credits: settings, conversion, append-only ledger, 30-day grants ----

const MKT_CREDIT_DEFAULTS = ['mkt_credit_inr' => '0.10', 'mkt_credit_margin' => '2.0', 'mkt_price_video' => '20', 'mkt_price_image' => '2', 'mkt_price_publish' => '1',
  'mkt_platform_cap_inr_month' => '10000', 'mkt_credit_packs' => '[]'];

function mkt_credit_setting(string $k): string { return (string)setting($k, MKT_CREDIT_DEFAULTS[$k] ?? ''); }

// Workspace 0's settings, read through a separate cached read-only connection so the current workspace stays selected.
function mkt_platform_setting(string $k, ?string $default = null): ?string {
  static $pdo = [];
  $cur = isset($GLOBALS['TS_MKT_WS']) ? (int)$GLOBALS['TS_MKT_WS'] : null;
  $path = getenv('TS_MKT_DB') ?: '/var/www/data/marketing.sqlite';
  if ($path === ':memory:') return $cur === 0 ? mkt_setting($k, $default) : $default;
  if (!is_file($path)) return $default;
  try {
    if (!isset($pdo[$path])) {
      $flags = class_exists('Pdo\Sqlite') ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY] : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY];
      $pdo[$path] = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC] + $flags);
      $pdo[$path]->exec('PRAGMA busy_timeout = 5000');
    }
    $st = $pdo[$path]->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string)$v;
  } catch (Throwable $e) { error_log('mkt_platform_setting: ' . $e->getMessage()); unset($pdo[$path]); return $default; }
}

function mkt_credits_from_inr(float $inr): int {
  if ($inr <= 0) return 0;
  $per = max(0.000001, (float)mkt_credit_setting('mkt_credit_inr'));
  return (int)ceil(round($inr * (float)mkt_credit_setting('mkt_credit_margin') / $per, 6));
}
function mkt_credits_from_usd(float $usd): int { return mkt_credits_from_inr($usd * (float)mkt_platform_setting('usd_inr', '85')); }

function mkt_balance(int $uid): array {
  $st = db()->prepare('SELECT mkt_credits, mkt_credits_month FROM users WHERE id = ?'); $st->execute([$uid]); $r = $st->fetch();
  $t = (int)($r['mkt_credits'] ?? 0); $m = (int)($r['mkt_credits_month'] ?? 0);
  return ['total' => $t, 'month' => $m, 'paid' => $t - $m];
}

// Runs $fn in one write transaction; joins the caller's transaction when there is one.
function mkt_credit_tx(callable $fn): mixed {
  if (db()->inTransaction()) return $fn();
  db()->exec('BEGIN IMMEDIATE');
  try { $r = $fn(); db()->exec('COMMIT'); return $r; }
  catch (Throwable $e) { try { db()->exec('ROLLBACK'); } catch (PDOException $x) {} throw $e; }
}

// Appends one ledger row and updates the users cache. False (nothing changed) when (ref, bucket) already exists.
function mkt_ledger_add(int $uid, int $delta, string $kind, string $bucket, ?string $ref, string $note = '', ?string $usage = null, float $real_inr = 0, ?int $ws = null): bool {
  return (bool)mkt_credit_tx(function () use ($uid, $delta, $kind, $bucket, $ref, $note, $usage, $real_inr, $ws) {
    $st = db()->prepare('INSERT INTO credit_ledger (user_id, delta, kind, bucket, usage, ref, note, real_inr, ws, at) VALUES (?,?,?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING');
    $st->execute([$uid, $delta, $kind, $bucket, $usage, $ref, $note, $real_inr, $ws, now()]);
    if ($st->rowCount() < 1) return false;
    db()->prepare('UPDATE users SET mkt_credits = COALESCE(mkt_credits, 0) + ?, mkt_credits_month = COALESCE(mkt_credits_month, 0) + ? WHERE id = ?')
      ->execute([$delta, $bucket === 'month' ? $delta : 0, $uid]);
    return true;
  });
}

// Takes credits from the month bucket first, then paid. Paid may go negative only for kind 'spend'.
function mkt_take(int $uid, int $credits, string $kind, string $refBase, string $note, ?string $usage, float $real_inr, ?int $ws): array {
  $out = ['month' => 0, 'paid' => 0];
  if ($credits <= 0) return $out;
  return mkt_credit_tx(function () use ($uid, $credits, $kind, $refBase, $note, $usage, $real_inr, $ws, $out) {
    $b = mkt_balance($uid);
    $m = min($credits, max(0, $b['month'])); $rest = $credits - $m;
    $p = $kind === 'spend' ? $rest : min($rest, max(0, $b['paid']));
    $first = true;
    foreach (['month' => $m, 'paid' => $p] as $bucket => $n) {
      if ($n <= 0) continue;
      // The real INR is recorded once, on the first row written.
      if (mkt_ledger_add($uid, -$n, $kind, $bucket, $refBase, $note, $usage, $first ? $real_inr : 0, $ws)) { $out[$bucket] = $n; $first = false; }
    }
    return $out;
  });
}

function mkt_credit_admin(int $uid, int $delta, string $note): array {
  $note = trim($note);
  if (mb_strlen($note) < 3) return ['ok' => false, 'msg' => 'Please write a note (why).'];
  if ($delta === 0 || abs($delta) > 1000000) return ['ok' => false, 'msg' => 'Credits must be a whole number from -1000000 to 1000000, not 0.'];
  $ref = 'admin:' . $uid . ':' . now() . ':' . bin2hex(random_bytes(3));
  mkt_ledger_add($uid, $delta, 'admin', 'paid', $ref, mb_substr($note, 0, 200));
  return ['ok' => true, 'balance' => mkt_balance($uid)];
}

const MKT_GRANT_DAYS = 30;

function mkt_user_row(int $uid): ?array {
  $st = db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$uid]);
  return $st->fetch() ?: null;
}

// Grants the plan's monthly credits when due (once per call), expires leftover monthly credits. True when it granted.
function mkt_credit_tick(int $uid): bool {
  $u = mkt_user_row($uid);
  if (!$u) return false;
  $at = $u['mkt_grant_at'] === null ? null : (int)$u['mkt_grant_at'];
  $due = $at === null || now() >= $at + MKT_GRANT_DAYS * 86400;
  if (!$due) return false;
  $entitled = in_array(project_access($u, 'marketing-agent')['state'], ['trial', 'active'], true);
  if (!$entitled && $at === null) return false;
  // lapsed with nothing to expire: no write lock on every request (re-checked inside the lock below)
  if (!$entitled && mkt_balance($uid)['month'] <= 0) return false;
  return (bool)mkt_credit_tx(function () use ($uid, $entitled) {
    $u = mkt_user_row($uid); // re-read inside the lock: another request may have granted already
    $at = $u['mkt_grant_at'] === null ? null : (int)$u['mkt_grant_at'];
    if (!($at === null || now() >= $at + MKT_GRANT_DAYS * 86400)) return false;
    $month = mkt_balance($uid)['month'];
    if (!$entitled) {
      if ($at === null || $month <= 0) return false;
      mkt_ledger_add($uid, -$month, 'expire', 'month', "expire:$uid:$at", 'Monthly credits expired');
      return false;
    }
    $period = $at ?? 0;
    if ($month > 0) mkt_ledger_add($uid, -$month, 'expire', 'month', "expire:$uid:$period", 'Monthly credits expired');
    $c = (int)mkt_user_plan($uid)['plan']['mkt_credits_month'];
    if ($c > 0) mkt_ledger_add($uid, $c, 'grant', 'month', "grant:$uid:$period", 'Monthly credits');
    db()->prepare('UPDATE users SET mkt_grant_at = ? WHERE id = ?')->execute([now(), $uid]);
    return true;
  });
}

// Plan change (payment or admin): fresh monthly grant now and a new 30-day anchor. Only for a plan that includes the marketing agent.
function mkt_grant_now(int $uid): void {
  $pl = mkt_user_plan($uid);
  if (!$pl['paid']) return;
  mkt_credit_tx(function () use ($uid, $pl) {
    $t = now(); $month = mkt_balance($uid)['month'];
    if ($month > 0) mkt_ledger_add($uid, -$month, 'expire', 'month', "expire:$uid:plan:$t", 'Monthly credits replaced by new plan');
    $c = (int)$pl['plan']['mkt_credits_month'];
    if ($c > 0) mkt_ledger_add($uid, $c, 'grant', 'month', "grant:$uid:plan:$t", 'Plan credits: ' . $pl['plan']['name']);
    db()->prepare('UPDATE users SET mkt_grant_at = ? WHERE id = ?')->execute([$t, $uid]);
  });
}

// Usage per IST month for the last $n months (newest last), from spend rows that carry a usage label.
function mkt_credit_usage(int $uid, int $n = 6): array {
  $tz = new DateTimeZone('Asia/Kolkata');
  $first = (new DateTimeImmutable('@' . now()))->setTimezone($tz)->modify('first day of this month')->setTime(0, 0);
  $months = []; $zero = ['text' => 0, 'image' => 0, 'video' => 0, 'voice' => 0, 'publishing' => 0];
  for ($i = $n - 1; $i >= 0; $i--) $months[$first->modify("-$i months")->format('Y-m')] = ['month' => $first->modify("-$i months")->format('Y-m')] + $zero;
  $from = $first->modify('-' . ($n - 1) . ' months')->getTimestamp();
  $st = db()->prepare("SELECT delta, usage, at FROM credit_ledger WHERE user_id = ? AND kind = 'spend' AND usage IS NOT NULL AND at >= ?");
  $st->execute([$uid, $from]);
  foreach ($st->fetchAll() as $r) {
    $m = (new DateTimeImmutable('@' . (int)$r['at']))->setTimezone($tz)->format('Y-m');
    if (isset($months[$m]) && isset($zero[$r['usage']])) $months[$m][$r['usage']] += -(int)$r['delta'];
  }
  return array_values($months);
}

// ---- Worker metering: reserve before a member job, settle after (M3 Task 3) ----

const MKT_METERED_KINDS = ['make_brief', 'revise', 'reply', 'render_piece', 'publish'];
// AI credits held before a job starts (only gates the start; settle charges the actual cost). Fixed prices come on top.
const MKT_CREDIT_EST = ['make_brief' => 60, 'revise' => 40, 'reply' => 20, 'render_piece' => 10, 'publish' => 0];
const MKT_PLATFORM_BUSY = 'The AI service is busy this month. Please try again later.';

class OutOfCreditsException extends RuntimeException {}
class PlatformCapException extends RuntimeException {}

function mkt_job_payload(array $job): array {
  if (isset($job['payload']) && is_array($job['payload'])) return $job['payload'];
  return json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
}

// A render_piece job whose piece (current workspace DB) has a video format. A missing piece is not a video.
function mkt_job_is_video(array $job): bool {
  if ((string)($job['kind'] ?? '') !== 'render_piece') return false;
  $st = mkt_db()->prepare('SELECT format FROM pieces WHERE id = ?'); $st->execute([(int)(mkt_job_payload($job)['piece_id'] ?? 0)]);
  $f = $st->fetchColumn();
  return $f !== false && in_array((string)$f, MKT_VIDEO_FORMATS, true);
}

function mkt_job_estimate(array $job): int {
  $kind = (string)($job['kind'] ?? '');
  $est = MKT_CREDIT_EST[$kind] ?? 0;
  if ($kind === 'render_piece') $est += (int)mkt_credit_setting(mkt_job_is_video($job) ? 'mkt_price_video' : 'mkt_price_image');
  if ($kind === 'publish') $est += (int)mkt_credit_setting('mkt_price_publish');
  return $est;
}

function mkt_job_ref(int $w, array $job): string { return "job:w$w:" . $job['id'] . ':t' . ((int)$job['tries'] + 1); }

// Real INR of all member work (ws > 0) this IST month.
function mkt_platform_spent_inr(): float {
  $st = db()->prepare('SELECT COALESCE(SUM(real_inr), 0) FROM credit_ledger WHERE ws > 0 AND at >= ?'); $st->execute([mkt_month_start()]);
  return (float)$st->fetchColumn();
}

// Videos charged since the last grant. One video may be split over the month and paid buckets (two rows, one ref).
function mkt_video_used(int $uid): int {
  $at = (int)(mkt_user_row($uid)['mkt_grant_at'] ?? 0);
  $st = db()->prepare("SELECT COUNT(DISTINCT ref) FROM credit_ledger WHERE user_id = ? AND kind = 'spend' AND usage = 'video' AND at >= ?"); $st->execute([$uid, $at]);
  return (int)$st->fetchColumn();
}

// Holds the estimate before a metered member job. Null for workspace 0 or a kind that is not metered.
function mkt_job_reserve(int $w, array $job): ?array {
  if ($w === 0 || !in_array((string)($job['kind'] ?? ''), MKT_METERED_KINDS, true)) return null;
  $uid = mkt_ws_user($w);
  if ($uid === null) throw new RuntimeException("workspace $w has no owner");
  mkt_credit_tick($uid);
  $est = mkt_job_estimate($job); $video = mkt_job_is_video($job);
  $base = mkt_job_ref($w, $job);
  // ai_calls of earlier tries carry the same job_id: settle only counts calls logged after this point
  $after = (int)mkt_db()->query('SELECT COALESCE(MAX(id), 0) FROM ai_calls')->fetchColumn();
  return mkt_credit_tx(function () use ($w, $uid, $est, $video, $base, $after) {
    if (mkt_platform_spent_inr() >= (float)mkt_credit_setting('mkt_platform_cap_inr_month')) throw new PlatformCapException(MKT_PLATFORM_BUSY);
    if ($video) {
      $lim = mkt_user_limits($uid)['mkt_video_month'];
      if (mkt_video_used($uid) >= $lim) {
        $at = mkt_user_row($uid)['mkt_grant_at'];
        $reset = ($at === null ? now() : (int)$at) + MKT_GRANT_DAYS * 86400;
        $d = (new DateTimeImmutable('@' . $reset))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M Y');
        throw new OutOfCreditsException("Video limit for this month reached ($lim). It resets on $d.");
      }
    }
    $total = mkt_balance($uid)['total'];
    if ($total < $est) throw new OutOfCreditsException("Out of credits: this needs about $est credits and you have $total. Buy credits on the dashboard.");
    // The dashboard Retry resets tries, so t1 may already be used: pick the first free ref (t1, then t1.2, ...).
    $ref = $base; $n = 1;
    $has = db()->prepare('SELECT 1 FROM credit_ledger WHERE ref = ? LIMIT 1');
    while (true) { $has->execute(["$ref:hold"]); $hit = $has->fetchColumn(); $has->closeCursor(); if (!$hit) break; $ref = $base . '.' . (++$n); }
    $taken = mkt_take($uid, $est, 'spend', "$ref:hold", 'hold', null, 0, $w);
    return ['uid' => $uid, 'ref' => $ref, 'taken' => $taken, 'est' => $est, 'ws' => $w, 'video' => $video, 'calls_after' => $after];
  });
}

// Reverses the hold (carrying the real INR the platform paid), then on success charges the actual use per usage.
function mkt_job_settle(array $hold, array $job, bool $ok): void {
  $uid = (int)$hold['uid']; $ref = (string)$hold['ref']; $w = (int)($hold['ws'] ?? mkt_ws_current());
  $kind = (string)($job['kind'] ?? ''); $video = (bool)($hold['video'] ?? mkt_job_is_video($job));
  $st = mkt_db()->prepare('SELECT task, COALESCE(SUM(cost), 0) AS usd FROM ai_calls WHERE job_id = ? AND id > ? GROUP BY task');
  $st->execute([(int)$job['id'], (int)($hold['calls_after'] ?? 0)]);
  $usd = ['text' => 0.0, 'image' => 0.0, 'voice' => 0.0];
  foreach ($st->fetchAll() as $r) $usd[in_array($r['task'], ['image', 'voice'], true) ? $r['task'] : 'text'] += (float)$r['usd'];
  $real = array_sum($usd) * (float)mkt_platform_setting('usd_inr', '85');
  $use = ['text' => mkt_credits_from_usd($usd['text']), 'image' => mkt_credits_from_usd($usd['image']), 'voice' => mkt_credits_from_usd($usd['voice']), 'video' => 0, 'publishing' => 0];
  if ($kind === 'render_piece') $use[$video ? 'video' : 'image'] += (int)mkt_credit_setting($video ? 'mkt_price_video' : 'mkt_price_image');
  if ($kind === 'publish') $use['publishing'] += (int)mkt_credit_setting('mkt_price_publish');
  $label = 'job #' . (int)$job['id'] . " $kind";
  mkt_credit_tx(function () use ($uid, $ref, $w, $real, $use, $ok, $hold, $label) {
    $first = true;
    foreach (['month', 'paid'] as $b) {
      $n = (int)($hold['taken'][$b] ?? 0);
      if ($n <= 0) continue;
      mkt_ledger_add($uid, $n, 'refund', $b, "$ref:rev", ($ok ? MKT_HOLD_SETTLED : 'hold returned') . " ($label)", null, $first ? $real : 0, $w);
      $first = false;
    }
    if ($first && $real > 0) mkt_ledger_add($uid, 0, 'refund', 'paid', "$ref:rev", "AI cost ($label)", null, $real, $w); // nothing held: still record the real cost
    if (!$ok) return;
    foreach ($use as $u => $c) if ($c > 0) mkt_take($uid, $c, 'spend', "$ref:$u", $label, $u, 0, $w);
  });
}

// Note prefix of the reversal rows of a hold whose run succeeded and was charged. A restart that finds the job still
// 'running' with its latest hold settled this way marks it done instead of running (and charging) it again.
const MKT_HOLD_SETTLED = 'hold settled';

// Returns every hold of job $jobId in workspace $w that was never reversed (the run was cut off before settle, or
// settle failed). Idempotent through the (ref, bucket) index. Returns the credits given back. Workspace 0 is never metered.
function mkt_job_unhold(int $w, int $jobId, string $why = 'cut off by a worker restart'): int {
  if ($w <= 0) return 0;
  return (int)mkt_credit_tx(function () use ($w, $jobId, $why) {
    $st = db()->prepare("SELECT user_id, bucket, delta, ref FROM credit_ledger WHERE kind = 'spend' AND ref LIKE ? AND delta < 0 ORDER BY id");
    $st->execute(["job:w$w:$jobId:%:hold"]);
    $back = 0;
    foreach ($st->fetchAll() as $r) {
      $base = substr((string)$r['ref'], 0, -strlen(':hold'));
      if (mkt_ledger_add((int)$r['user_id'], -(int)$r['delta'], 'refund', (string)$r['bucket'], "$base:rev", "hold returned (job #$jobId $why)", null, 0, $w))
        $back += -(int)$r['delta'];
    }
    return $back;
  });
}

// True when the latest hold of job $jobId in workspace $w was settled for a successful run (MKT_HOLD_SETTLED).
function mkt_job_settled_ok(int $w, int $jobId): bool {
  if ($w <= 0) return false;
  $st = db()->prepare("SELECT ref FROM credit_ledger WHERE kind = 'spend' AND ref LIKE ? ORDER BY id DESC LIMIT 1");
  $st->execute(["job:w$w:$jobId:%:hold"]); $ref = $st->fetchColumn();
  if ($ref === false) return false;
  $st = db()->prepare("SELECT 1 FROM credit_ledger WHERE ref = ? AND kind = 'refund' AND note LIKE ? LIMIT 1");
  $st->execute([substr((string)$ref, 0, -strlen(':hold')) . ':rev', MKT_HOLD_SETTLED . ' (%']);
  return (bool)$st->fetchColumn();
}

// Job ids of workspace $w that have a hold with no reversal in some bucket. Workspace 0: none.
function mkt_open_hold_jobs(int $w): array {
  if ($w <= 0) return [];
  $st = db()->prepare("SELECT DISTINCT h.ref FROM credit_ledger h WHERE h.kind = 'spend' AND h.ref LIKE ? AND h.delta < 0
    AND NOT EXISTS (SELECT 1 FROM credit_ledger r WHERE r.ref = substr(h.ref, 1, length(h.ref) - 5) || ':rev' AND r.bucket = h.bucket)");
  $st->execute(["job:w$w:%:hold"]); $ids = [];
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $ref) { $p = explode(':', (string)$ref); if (isset($p[2]) && ctype_digit($p[2])) $ids[(int)$p[2]] = true; }
  return array_keys($ids);
}

// ---- Credit packs (Razorpay) ----

// The admin-set packs, validated: credits 1..1000000, price 100..10000000 paise, max 6. Invalid entries are dropped.
function mkt_credit_packs(): array {
  $j = json_decode(mkt_credit_setting('mkt_credit_packs'), true); $out = [];
  if (!is_array($j)) return [];
  foreach ($j as $p) {
    if (!is_array($p) || !isset($p['credits'], $p['price_paise']) || !is_int($p['credits']) || !is_int($p['price_paise'])) continue;
    if ($p['credits'] < 1 || $p['credits'] > 1000000 || $p['price_paise'] < 100 || $p['price_paise'] > 10000000) continue;
    $out[] = ['credits' => $p['credits'], 'price_paise' => $p['price_paise']];
    if (count($out) >= 6) break;
  }
  return $out;
}

// Marks a created credit order paid and adds the credits (bucket paid). Idempotent: only a 'created' row changes.
function mkt_credit_order_grant(string $orderId, string $payId, ?int $userId = null, ?int $amount = null): bool {
  return (bool)mkt_credit_tx(function () use ($orderId, $payId, $userId, $amount) {
    $st = db()->prepare('SELECT * FROM credit_orders WHERE ref = ?'); $st->execute([$orderId]); $o = $st->fetch();
    if (!$o || ($userId !== null && (int)$o['user_id'] !== $userId) || ($amount !== null && (int)$o['amount_paise'] !== $amount)) return false;
    if ($o['status'] === 'paid') return true;
    $u = db()->prepare("UPDATE credit_orders SET status = 'paid', pay_id = ?, paid_at = ? WHERE id = ? AND status = 'created'");
    $u->execute([$payId, now(), $o['id']]);
    if ($u->rowCount() < 1) return true;
    mkt_ledger_add((int)$o['user_id'], (int)$o['credits'], 'purchase', 'paid', 'order:' . $orderId, 'Credit pack', null, 0, null);
    return true;
  });
}

// ---- Admin: usage report and per-member box ----

const MKT_USAGE_KINDS = ['text', 'image', 'video', 'voice', 'publishing'];

// IST month start timestamps, newest first: this month and the $n - 1 before it.
function mkt_month_starts(int $n): array {
  $tz = new DateTimeZone('Asia/Kolkata'); $d = (new DateTimeImmutable('@' . now()))->setTimezone($tz)->modify('first day of this month')->setTime(0, 0); $out = [];
  for ($i = 0; $i < $n; $i++) { $out[] = ['label' => $d->format('Y-m'), 'from' => $d->getTimestamp(), 'to' => $d->modify('first day of next month')->getTimestamp()]; $d = $d->modify('first day of last month'); }
  return $out;
}

function mkt_admin_usage(): array {
  $months = [];
  $led = db()->prepare("SELECT COALESCE(SUM(CASE WHEN ws > 0 THEN real_inr ELSE 0 END), 0) AS real_inr,
      COALESCE(SUM(CASE WHEN kind = 'spend' AND usage IS NOT NULL AND ws > 0 THEN -delta ELSE 0 END), 0) AS spent,
      COALESCE(SUM(CASE WHEN kind = 'purchase' THEN delta ELSE 0 END), 0) AS sold FROM credit_ledger WHERE at >= ? AND at < ?");
  $ord = db()->prepare("SELECT COALESCE(SUM(amount_paise), 0) FROM credit_orders WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?");
  foreach (mkt_month_starts(6) as $m) {
    $led->execute([$m['from'], $m['to']]); $r = $led->fetch(); $ord->execute([$m['from'], $m['to']]);
    $months[] = ['month' => $m['label'], 'real_inr' => round((float)$r['real_inr'], 4), 'credits_spent' => (int)$r['spent'], 'credits_sold' => (int)$r['sold'], 'inr_sold' => (float)$ord->fetchColumn() / 100];
  }
  $from = $months ? mkt_month_starts(1)[0]['from'] : 0; $to = mkt_month_starts(1)[0]['to'];
  $st = db()->prepare("SELECT l.user_id, u.email, u.mkt_credits, l.usage, SUM(CASE WHEN l.kind = 'spend' AND l.usage IS NOT NULL THEN -l.delta ELSE 0 END) AS spent, SUM(l.real_inr) AS real_inr
    FROM credit_ledger l LEFT JOIN users u ON u.id = l.user_id WHERE l.ws > 0 AND l.at >= ? AND l.at < ? GROUP BY l.user_id, l.usage ORDER BY l.user_id");
  $st->execute([$from, $to]); $by = [];
  foreach ($st->fetchAll() as $r) {
    $k = (int)$r['user_id'];
    $by[$k] ??= ['user_id' => $k, 'email' => (string)$r['email'], 'credits_spent' => array_fill_keys(MKT_USAGE_KINDS, 0), 'real_inr' => 0.0, 'balance' => (int)$r['mkt_credits']];
    if ($r['usage'] !== null && isset($by[$k]['credits_spent'][$r['usage']])) $by[$k]['credits_spent'][$r['usage']] += (int)$r['spent'];
    $by[$k]['real_inr'] = round($by[$k]['real_inr'] + (float)$r['real_inr'], 4);
  }
  return ['months' => $months, 'members' => array_values($by)];
}

// The "Marketing credits" box of the admin user detail.
function mkt_admin_user_box(int $uid): array {
  $u = mkt_user_row($uid);
  $l = db()->prepare('SELECT id, delta, kind, bucket, usage, note, real_inr, ws, at FROM credit_ledger WHERE user_id = ? ORDER BY id DESC LIMIT 50'); $l->execute([$uid]);
  $at = $u && $u['mkt_grant_at'] !== null ? (int)$u['mkt_grant_at'] : null;
  return ['balance' => mkt_balance($uid), 'next_grant' => $at === null ? null : $at + MKT_GRANT_DAYS * 86400, 'plan' => mkt_user_plan($uid)['plan']['name'], 'ledger' => $l->fetchAll()];
}
