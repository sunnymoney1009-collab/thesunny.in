<?php
// Marketing agent job queue (table `jobs`, column `kind` = job type). Times via now().

const MKT_JOB_MAX_TRIES = 3;
// Member workspaces (w > 0) may only run these kinds. notify_fail stays refused (member failures show on the dashboard).
// Here, not in the worker, because the web member job-retry route reads it and the web loads api/lib only.
const MKT_MEMBER_JOB_KINDS = ['kb_refresh', 'mydata_pdf', 'make_brief', 'render_piece', 'send_approval', 'reply', 'revise', 'publish', 'social_import', 'insights'];

function job_add(string $type, array $payload, int $run_at = 0): int {
  $t = now();
  mkt_db()->prepare('INSERT INTO jobs (kind, payload_json, status, tries, run_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)')
    ->execute([$type, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'queued', 0, $run_at ?: $t, $t, $t]);
  return (int)mkt_db()->lastInsertId();
}

// Oldest due queued job -> running (atomic; a job is never handed out twice). Returns null if none.
function job_claim(): ?array {
  $t = now();
  $st = mkt_db()->prepare("UPDATE jobs SET status = 'running', updated_at = ? WHERE status = 'queued' AND id = (SELECT id FROM jobs WHERE status = 'queued' AND run_at <= ? ORDER BY run_at, id LIMIT 1) RETURNING *");
  $st->execute([$t, $t]);
  $row = $st->fetch();
  $st->closeCursor();
  if (!$row) return null;
  $row['payload'] = json_decode($row['payload_json'], true) ?: [];
  return $row;
}

function job_done(int $id): void {
  mkt_db()->prepare("UPDATE jobs SET status = 'done', updated_at = ? WHERE id = ?")->execute([now(), $id]);
}

function job_fail(int $id, string $err): void {
  $db = mkt_db(); $t = now();
  $st = $db->prepare('SELECT kind, tries FROM jobs WHERE id = ?'); $st->execute([$id]);
  $j = $st->fetch();
  if (!$j) return;
  $tries = (int)$j['tries'] + 1;
  if ($tries < MKT_JOB_MAX_TRIES) {
    $db->prepare("UPDATE jobs SET status = 'queued', tries = ?, run_at = ?, error = ?, updated_at = ? WHERE id = ?")->execute([$tries, $t + 60 * $tries, $err, $t, $id]);
    return;
  }
  $db->prepare("UPDATE jobs SET status = 'failed', tries = ?, error = ?, updated_at = ? WHERE id = ?")->execute([$tries, $err, $t, $id]);
  if ($j['kind'] !== 'notify_fail' && mkt_ws_current() === 0) job_add('notify_fail', ['job_id' => $id, 'err' => $err]);
}

// Stops a job as failed at once, without retries or a failure mail (budget stop); the dashboard Retry starts it again.
function job_stop(int $id, string $err): void {
  mkt_db()->prepare("UPDATE jobs SET status = 'failed', tries = tries + 1, error = ?, updated_at = ? WHERE id = ?")->execute([$err, now(), $id]);
}

function job_retry(int $id): void {
  mkt_db()->prepare("UPDATE jobs SET status = 'queued', tries = 0, run_at = ?, error = NULL, updated_at = ? WHERE id = ?")->execute([now(), now(), $id]);
}

// ---------- worker status (shown on the dashboard Overview) ----------
// The worker writes a heartbeat at most every 15 s, the job it is running, and 0 when it stops cleanly.
const MKT_WORKER_ALIVE_SECS = 90;   // heartbeat newer than this = running
const MKT_WORKER_JOB_SECS = 900;    // a long render may hold the loop this long without a heartbeat
function mkt_worker_beat(bool $force = true): void {
  static $last = 0;
  if (!$force && now() - $last < 15) return;
  $last = now(); mkt_setting_set('worker_heartbeat', (string)now());
}
function mkt_worker_polled(): void { mkt_setting_set('worker_last_poll', (string)now()); }
function mkt_worker_current(?array $job): void {
  mkt_setting_set('worker_current', $job ? json_encode(['id' => (int)$job['id'], 'kind' => (string)$job['kind'],
    'payload' => json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [], 'since' => now()]) : '');
  if ($job) mkt_worker_beat();
}
function mkt_worker_stopped(): void { mkt_setting_set('worker_current', ''); mkt_setting_set('worker_heartbeat', '0'); }
