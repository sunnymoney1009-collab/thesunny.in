<?php
// Worker job dispatcher: one job row -> the matching mkt_* lib call. No vendor code here (loads in tests).
// The plan libs open their own transactions (mkt_tx); nothing here wraps them in another one.
// Publish jobs are queued on approve (mkt_publish.php) and run by pub_run (worker/lib/pub_run.php).

const MKT_JOB_FAIL_SUBJECT = 'AI Marketing Agent – job failed';
const MKT_BUDGET_SUBJECT = 'AI Marketing Agent – monthly AI budget reached';
const MKT_KB_ORIGIN = 'https://thesunny.in/';
const MKT_CREDITS_SUBJECT = 'AI Marketing Agent – out of credits';
const MKT_PAUSED_SUBJECT = 'AI Marketing Agent – paused for now';
const MKT_CAMPAIGNS_URL = 'https://thesunny.in/marketing-agent/dashboard/#campaigns';
const MKT_CREDITS_URL = 'https://thesunny.in/marketing-agent/dashboard/#credits';

// One line to stdout (docker logs). Tests capture into $GLOBALS['MKT_LOG']. Callers never pass secrets.
function mkt_log(string $msg): void {
  $line = trim(preg_replace('/[\r\n\t]+/', ' ', $msg));
  if (isset($GLOBALS['MKT_LOG']) && is_array($GLOBALS['MKT_LOG'])) { $GLOBALS['MKT_LOG'][] = $line; return; }
  fwrite(STDOUT, (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s') . " $line\n");
}

// Short one-line error text for the jobs table, logs and mail: the message only, never the stack trace or a key.
function mkt_err(Throwable $e): string {
  $msg = trim(preg_replace('/\s+/u', ' ', explode("\n", trim($e->getMessage()))[0]));
  if ($msg === '') $msg = get_class($e);
  return mb_substr(mkt_redact($msg), 0, 500);
}

// Calls a lib function; tests replace every call through $GLOBALS['MKT_DISPATCH_FAKE'] = fn(string $fn, array $args).
function mkt_call(string $fn, ...$args) {
  $fake = $GLOBALS['MKT_DISPATCH_FAKE'] ?? null;
  if (is_callable($fake)) return $fake($fn, $args);
  return $fn(...$args);
}

function mkt_ist_date(string $fmt): string {
  return (new DateTimeImmutable('@' . now()))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format($fmt);
}

function mkt_pint(array $p, string $k): int {
  $v = $p[$k] ?? null;
  if (!is_int($v) && !(is_string($v) && ctype_digit($v))) throw new InvalidArgumentException("job payload needs integer $k");
  return (int)$v;
}

// Returns true for every kind but publish, which returns whether the run posted its row (mkt_run_job charges on it).
function mkt_dispatch(array $job): bool {
  $p = (array)($job['payload'] ?? []);
  $kind = (string)($job['kind'] ?? '');
  switch ($kind) {
    case 'make_brief':
      $v = mkt_call('make_brief', mkt_pint($p, 'mail_id'));
      if ($v !== null) mkt_call('plan_campaign', (int)$v);
      return true;
    case 'render_piece': mkt_call('render_piece', mkt_pint($p, 'piece_id')); return true;
    case 'send_approval': mkt_call('send_approval', mkt_pint($p, 'version_id')); return true;
    case 'reply': mkt_call('handle_reply', mkt_pint($p, 'mail_id'), mkt_pint($p, 'version_id')); return true;
    case 'revise': mkt_call('revise', mkt_pint($p, 'version_id'), (string)($p['note'] ?? '')); return true;
    case 'kb_refresh':
      if (mkt_ws_current() > 0) { // member: own verified sites, own KB (the owner path below stays exactly as before)
        $r = mkt_call('kb_refresh_ws');
        mkt_log(sprintf('kb_refresh ws%d: %d page(s) changed, %d skipped', mkt_ws_current(), (int)($r['changed'] ?? 0), (int)($r['skipped'] ?? 0)));
        return true;
      }
      $r = mkt_call('kb_refresh', 'mkt_kb_fetch');
      $app = mkt_app_pdo();
      $n = mkt_call('kb_from_app', $app);
      $app = null;
      mkt_log(sprintf('kb_refresh: %d page(s) changed, %d app item(s)', (int)($r['changed'] ?? 0), (int)$n));
      return true;
    case 'publish': return (bool)mkt_call('pub_run', mkt_pint($p, 'pub_id')); // pub_run owns the row retries, so the job itself ends done
    case 'social_import':
      $pf = (string)($p['platform'] ?? '');
      if (!in_array($pf, ['meta', 'google'], true)) throw new InvalidArgumentException('social_import needs platform meta or google');
      $n = mkt_call('social_import', $pf); // never throws on API trouble: the job ends done
      mkt_log("social_import $pf: $n post(s)");
      return true;
    case 'insights':
      $n = mkt_call('insights_run'); // never throws on API trouble; not metered
      mkt_log('insights ws' . mkt_ws_current() . ": $n row(s) updated");
      return true;
    case 'mydata_pdf': mkt_call('mydata_pdf', mkt_pint($p, 'file_id')); return true;
    case 'notify_fail':
      $id = (int)($p['job_id'] ?? 0);
      $text = "Job #$id failed after " . MKT_JOB_MAX_TRIES . " tries and was stopped.\n\nError: " . mb_substr((string)($p['err'] ?? ''), 0, 500)
        . "\n\nYou can retry it from the marketing dashboard.";
      mkt_call('send_notice', MKT_JOB_FAIL_SUBJECT, $text, null);
      return true;
  }
  throw new InvalidArgumentException('unknown job type: ' . mb_substr($kind, 0, 60));
}

// Budget mail: a reply to every owner command (make_brief); for other jobs once per IST calendar month.
// The month is stored only after a notice actually went out.
function mkt_budget_notice(array $job, BudgetException $e): void {
  $month = mkt_ist_date('Y-m');
  $kind = (string)($job['kind'] ?? '');
  $perCommand = $kind === 'make_brief';
  if (!$perCommand && mkt_setting('budget_notice_month') === $month) return;
  $text = 'The monthly AI budget (Rs ' . mkt_setting('budget_inr_month', '3000') . ') is used up, so the agent stopped '
    . 'job #' . (int)($job['id'] ?? 0) . " ($kind).\n\n"
    . "Raise the monthly budget in the marketing dashboard settings and press Retry on the job, or wait for next month.\n\nDetail: " . mkt_err($e)
    . ($perCommand ? '' : "\n\nYou get this notice once per month.");
  $sent = mkt_call('send_notice', MKT_BUDGET_SUBJECT, $text, null);
  if ($sent !== false && !$perCommand) mkt_setting_set('budget_notice_month', $month);
}

// Dispatch + job_done / job_fail. Returns true when the job is done.
// A budget stop fails the job at once (no retries burning the cap, no failure mail) so the dashboard Retry can run it later.
// Member workspaces (w > 0): a metered kind holds credits before dispatch (mkt_job_reserve) and settles after; a credit
// or platform-cap stop ends the job at once with an event and no mail. Workspace 0 is never metered.
function mkt_run_job(array $job): bool {
  $id = (int)$job['id']; $kind = (string)($job['kind'] ?? ''); $t0 = microtime(true);
  $w = mkt_ws_current();
  if (!mkt_member_job_allowed($job)) {
    $err = 'not available for member workspaces yet';
    mkt_log("job $id $kind refused in workspace " . mkt_ws_current() . ': ' . $err);
    try { job_stop($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record failure: " . mkt_err($e2)); }
    return false;
  }
  $hold = null;
  if ($w > 0) {
    try {
      $hold = mkt_job_reserve($w, $job);
    } catch (OutOfCreditsException | PlatformCapException $e) {
      mkt_credits_stop($job, $e); // no mail for a publish job: only a mailed make_brief gets one
      if ($kind === 'publish') mkt_publish_stop($job, $e);
      return false;
    } catch (Throwable $e) {
      $err = mkt_err($e);
      mkt_log("job $id $kind: credit hold failed: $err");
      try { job_fail($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record failure: " . mkt_err($e2)); }
      return false;
    }
  }
  $GLOBALS['MKT_JOB_ID'] = $id;
  // The hold is settled BEFORE the job status changes: a status write that fails, or a kill in between, never leaves an
  // open hold on a job that is no longer 'running'. A settle that fails returns the hold (the run is not charged); if
  // that fails too, mkt_jobs_recover returns it at the next worker start.
  $settle = function (bool $ok) use (&$hold, $job, $id, $kind, $w): void {
    if (!$hold) return;
    $h = $hold; $hold = null;
    try { mkt_job_settle($h, $job, $ok); return; }
    catch (Throwable $e) { mkt_log("job $id $kind: credit settle failed: " . mkt_err($e)); }
    try { $back = mkt_job_unhold($w, $id, 'not charged: settle failed'); mkt_log("job ws$w #$id: $back held credit(s) returned without a charge"); }
    catch (Throwable $e) { mkt_log("job ws$w #$id: hold stays open until the worker restarts: " . mkt_err($e)); }
  };
  try {
    try {
      $charge = mkt_dispatch($job);
    } catch (BudgetException $e) {
      $settle(false);
      if ($w > 0) { mkt_credits_stop($job, $e); return false; } // members: no budget mail
      $err = mkt_err($e);
      mkt_log("job $id $kind stopped by the budget: $err");
      try { job_stop($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record the stop: " . mkt_err($e2)); }
      try { mkt_budget_notice($job, $e); } catch (Throwable $e2) { mkt_log("job $id: budget notice failed: " . mkt_err($e2)); }
      return false;
    } catch (Throwable $e) {
      $settle(false);
      $err = mkt_err($e);
      mkt_log("job $id $kind failed: $err");
      try { job_fail($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record failure: " . mkt_err($e2)); }
      return false;
    }
    // a publish run that did not post (by_hand, skipped, re-queued, failed) is not charged: its hold is returned
    $settle($charge);
    // a failed status write leaves the job 'running': the restart sees the settled hold and marks it done, never re-runs it
    try { job_done($id); } catch (Throwable $e) { mkt_log("job $id: could not mark done: " . mkt_err($e)); }
    mkt_log(sprintf('job %d %s done (%.1f s)', $id, $kind, microtime(true) - $t0));
    return true;
  } finally {
    unset($GLOBALS['MKT_JOB_ID']);
    $settle(false); // only when an exit above skipped it (no-op otherwise)
  }
}

// Member job stopped for credits, the video limit or the platform cap: failed at once, an event, a log line.
// A mailed command (make_brief whose mails row is not from the dashboard) gets one out-of-credits notice, ever: the
// row is marked 'credits_notice' before the mail goes, so a Retry or a second round never mails again.
function mkt_credits_stop(array $job, Throwable $e): void {
  $id = (int)$job['id']; $err = mkt_err($e); $kind = (string)($job['kind'] ?? '');
  mkt_log("job $id $kind stopped for credits: $err");
  try { job_stop($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record the stop: " . mkt_err($e2)); }
  try { mkt_event('credits', $err); } catch (Throwable $e2) { mkt_log("job $id: credits event failed: " . mkt_err($e2)); }
  if (mkt_ws_current() === 0 || $kind !== 'make_brief') return;
  try {
    $mid = (int)(mkt_job_payload($job)['mail_id'] ?? 0);
    $st = mkt_db()->prepare("UPDATE mails SET reason = 'credits_notice' WHERE id = ? AND auth_result != 'dashboard' AND reason != 'credits_notice'");
    $st->execute([$mid]);
    if ($st->rowCount() !== 1) return;
    if (str_starts_with($err, 'Out of credits')) {
      $subject = MKT_CREDITS_SUBJECT;
      $text = "The agent could not start the request you mailed:\n\n$err\n\n"
        . "Buy credits or check your balance here: " . MKT_CREDITS_URL . "\nThen press Retry on the request in your dashboard.";
    } else { // platform cap, budget, video limit: nothing for the member to buy
      $subject = MKT_PAUSED_SUBJECT;
      $text = "Your request could not start: $err. Nothing was charged. Please press Retry on your dashboard later: " . MKT_CAMPAIGNS_URL;
    }
    mkt_call('send_notice', $subject, $text, null);
  } catch (Throwable $e2) { mkt_log("job $id: out-of-credits notice failed: " . mkt_err($e2)); }
}

// A member publish job stopped before it ran: its row becomes failed (no try used, retryable with pub-retry, never re-armed
// by the orphan sweep, which only touches queued rows). The note says to buy credits, or carries the cap stop message.
// Only a queued row is turned into failed: a stray job for a row that is by_hand, skipped or failed leaves it as it is.
function mkt_publish_stop(array $job, Throwable $e): void {
  $id = (int)$job['id'];
  try {
    $pub = (int)(mkt_job_payload($job)['pub_id'] ?? 0);
    if ($pub <= 0) return;
    $err = mkt_err($e);
    $note = $e instanceof OutOfCreditsException && str_starts_with($err, 'Out of credits') ? MKT_PUB_NO_CREDITS_NOTE : $err;
    $db = mkt_db();
    pub_flip($pub, 'queued', 'failed', ', note = ' . $db->quote(mb_substr(mkt_redact($note), 0, 500)) . ', error = ' . $db->quote(mb_substr(mkt_redact($err), 0, 1000)));
  } catch (Throwable $e2) { mkt_log("job $id: could not stop the publish row: " . mkt_err($e2)); }
}

// Single worker: a job still 'running' at start was cut off (restart, OOM). Counts as a failed try.
// In a member workspace the cut-off run never settled, so its credit hold is returned first (logged, never fatal).
// A member job whose latest hold was already settled for a successful run (only its job_done write was lost) is marked
// done instead: it was charged once and must not run (and be charged) again.
// Then, in a member workspace, every hold still open on a job that is not running is returned (mkt_holds_sweep).
function mkt_jobs_recover(): int {
  $ids = mkt_db()->query("SELECT id FROM jobs WHERE status = 'running'")->fetchAll(PDO::FETCH_COLUMN);
  $w = mkt_ws_current();
  foreach ($ids as $id) {
    $settled = false;
    if ($w > 0) {
      try { $settled = (bool)mkt_call('mkt_job_settled_ok', $w, (int)$id); }
      catch (Throwable $e) { mkt_log("ADMIN: job $id left running: could not read its credit hold (" . mkt_err($e) . ')'); continue; }
      try { $back = mkt_job_unhold($w, (int)$id); if ($back > 0) mkt_log("job ws$w #$id: $back held credit(s) returned after restart"); }
      catch (Throwable $e) { mkt_log("job ws$w #$id: could not return the credit hold: " . mkt_err($e)); }
    }
    if ($settled) { job_done((int)$id); mkt_log("job ws$w #$id was charged before the restart: marked done"); continue; }
    // A publish job is never re-run: the row may already be live (the reaper and the owner's Retry recover it).
    // It is closed without using a try; a row still 'queued' is re-armed by pub_sweep (orphan sweep, run at worker start).
    $kind = mkt_db()->query('SELECT kind FROM jobs WHERE id = ' . (int)$id)->fetchColumn();
    if ($kind === 'publish') { job_done((int)$id); mkt_log("job $id (publish) closed after restart"); continue; }
    job_fail((int)$id, 'worker restarted while the job was running'); mkt_log("job $id requeued after restart");
  }
  if ($w > 0) {
    try { mkt_holds_sweep($w); }
    catch (Throwable $e) { mkt_log("workspace $w: credit hold sweep failed: " . mkt_err($e)); }
  }
  return count($ids);
}

// Worker start, member workspace $w: returns every credit hold still open on a job that is not 'running' (settle failed
// or the worker was killed after the status write). Idempotent. A 'done' job whose hold never settled is not charged:
// the actual use cannot be rebuilt safely, so its hold is returned and an admin log line names it. Returns credits back.
function mkt_holds_sweep(int $w): int {
  if ($w <= 0) return 0;
  $total = 0;
  $st = mkt_db()->prepare('SELECT status FROM jobs WHERE id = ?');
  foreach (mkt_open_hold_jobs($w) as $jid) {
    $st->execute([$jid]); $status = $st->fetchColumn(); $st->closeCursor();
    if ($status === 'running') continue; // mkt_jobs_recover handles it
    $done = $status === 'done';
    $back = mkt_job_unhold($w, $jid, $done ? 'not charged: settle did not finish' : 'returned at worker start');
    if ($back <= 0) continue;
    $total += $back;
    mkt_log($done ? "ADMIN: job ws$w #$jid is done but its credit hold was never settled: $back held credit(s) returned, the run was not charged"
                  : "job ws$w #$jid (" . ($status === false ? 'missing' : $status) . "): $back held credit(s) returned at worker start");
  }
  return $total;
}

// Worker start: mkt_jobs_recover() in every workspace (owner first). A workspace that cannot be opened is logged and
// skipped. Always leaves workspace 0 selected. Returns the number of jobs recovered.
// First makes sure the credit tables exist in app.sqlite (the worker writes the ledger); a failure is logged only.
function mkt_worker_recover_all(): int {
  $n = 0;
  try { migrate_credits(db()); } catch (Throwable $e) { mkt_log('credit tables not migrated: ' . mkt_err($e)); }
  try {
    foreach (mkt_worker_workspaces() as $w) {
      try { mkt_ws_use($w); $n += mkt_jobs_recover(); }
      catch (Throwable $e) { mkt_log("workspace $w: job recovery failed: " . mkt_err($e)); }
    }
  } finally {
    mkt_ws_use(0);
  }
  return $n;
}

// The owner's dashboard status lives in workspace 0. While a member job runs, workspace 0 carries a
// {kind: member_job, ws} marker (same MKT_WORKER_JOB_SECS window as an owner job); it is cleared with a heartbeat after.
function mkt_worker_member_mark(int $w, ?array $job): void {
  try {
    mkt_ws_use(0);
    if ($job) mkt_worker_current(['id' => 0, 'kind' => 'member_job', 'payload_json' => json_encode(['ws' => $w])]);
    else { mkt_worker_current(null); mkt_worker_beat(); }
  } catch (Throwable $e) {
    mkt_log('status write failed: ' . mkt_err($e));
  } finally {
    mkt_ws_use($w);
  }
}
// Queues kb_refresh once per IST day, from 02:00 on (catches up later that day if the worker was down).
function mkt_kb_schedule(): bool {
  if ((int)mkt_ist_date('G') < 2) return false;
  $today = mkt_ist_date('Y-m-d');
  if (mkt_setting('kb_refresh_date') === $today) return false;
  job_add('kb_refresh', []);
  mkt_setting_set('kb_refresh_date', $today); // only once the job is queued: a failed add is tried again next loop
  return true;
}

// Queues insights once per IST day, from 04:00 on (catches up later that day if the worker was down).
// A member workspace with no live post in the insights window (30 days, as insights_run) queues nothing that day.
function mkt_insights_schedule(): bool {
  if ((int)mkt_ist_date('G') < 4) return false;
  $today = mkt_ist_date('Y-m-d');
  if (mkt_setting('insights_date') === $today) return false;
  if (mkt_ws_current() > 0 && !mkt_row("SELECT 1 FROM publications WHERE status = 'posted' AND COALESCE(remote_id, '') <> '' AND posted_at >= ? LIMIT 1", [now() - 30 * 86400])) return false;
  job_add('insights', []);
  mkt_setting_set('insights_date', $today);
  return true;
}

// MKT_MEMBER_JOB_KINDS (the kinds a member workspace may run) lives in api/lib/mkt_jobs.php: the web job-retry route reads it too.

// Workspace 0 may run everything; a member job of any other kind is refused before dispatch.
function mkt_member_job_allowed(array $job): bool {
  return mkt_ws_current() === 0 || in_array((string)($job['kind'] ?? ''), MKT_MEMBER_JOB_KINDS, true);
}

// Queues kb_refresh for the current member workspace when kb_refresh_date is empty or 7+ IST days old, and at least
// one site is verified. Workspace 0 has its own daily mkt_kb_schedule().
function mkt_kb_schedule_member(): bool {
  if (mkt_ws_current() === 0) return false;
  if (!(int)mkt_db()->query('SELECT COUNT(*) FROM websites WHERE verified_at IS NOT NULL')->fetchColumn()) return false;
  $last = (string)mkt_setting('kb_refresh_date', '');
  $today = mkt_ist_date('Y-m-d');
  if ($last !== '') {
    $tz = new DateTimeZone('Asia/Kolkata');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $last, $tz);
    if ($d && $d->modify('+7 days')->format('Y-m-d') > $today) return false;
  }
  job_add('kb_refresh', []);
  mkt_setting_set('kb_refresh_date', $today);
  return true;
}

// [0, ...ids of active member workspaces]. An unreadable app database leaves just the owner.
function mkt_worker_workspaces(): array {
  $ids = [0];
  try {
    $app = mkt_app_pdo();
    foreach ($app->query("SELECT id FROM mkt_workspaces WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[] = (int)$id;
    $app = null;
  } catch (Throwable $e) { mkt_log('workspace list unavailable, serving the owner only: ' . mkt_err($e)); }
  return $ids;
}

// True while the workspace is still 'active' in the app DB. Read fresh before every member job claim, so a delete or
// suspend in the middle of a round stops further work at once. Unreadable app DB: not active (fail closed).
function mkt_worker_ws_active(int $w): bool {
  if ($w === 0) return true;
  try {
    $app = mkt_app_pdo();
    $st = $app->prepare('SELECT status FROM mkt_workspaces WHERE id = ?'); $st->execute([$w]);
    $s = $st->fetchColumn(); $app = null;
    return $s === 'active';
  } catch (Throwable $e) { mkt_log("workspace $w: status unreadable, not claiming: " . mkt_err($e)); return false; }
}

// One pass over the workspaces: claim and run up to $per_ws jobs in each (the owner keeps MKT_JOBS_PER_ROUND).
// Each member workspace also gets its publish sweep (orphan re-arm and summary retry when $sweep, run.php's 300 s cadence)
// and its weekly social import (the owner's sweep and social schedule run from run.php).
// A workspace that cannot be opened is logged and skipped. Always leaves workspace 0 selected. Returns jobs run.
function mkt_worker_round(int $per_ws = 2, bool $sweep = false): int {
  $worked = 0;
  try {
    foreach (mkt_worker_workspaces() as $w) {
      if (!empty($GLOBALS['MKT_STOP'])) break;
      $cap = $w === 0 ? (defined('MKT_JOBS_PER_ROUND') ? MKT_JOBS_PER_ROUND : 10) : $per_ws;
      $n = 0;
      try {
        mkt_ws_use($w);
        mkt_db();
        if ($w > 0) {
          try { if (mkt_kb_schedule_member()) mkt_log("workspace $w: kb_refresh queued"); }
          catch (Throwable $e) { mkt_log("workspace $w: kb schedule failed: " . mkt_err($e)); }
          try { if (pub_sweep($sweep)) mkt_log("workspace $w: stuck publish rows reaped"); }
          catch (Throwable $e) { mkt_log("workspace $w: publish sweep failed: " . mkt_err($e)); }
          try { if (mkt_social_schedule()) mkt_log("workspace $w: social_import queued"); }
          catch (Throwable $e) { mkt_log("workspace $w: social schedule failed: " . mkt_err($e)); }
          try { if (mkt_insights_schedule()) mkt_log("workspace $w: insights queued"); }
          catch (Throwable $e) { mkt_log("workspace $w: insights schedule failed: " . mkt_err($e)); }
        }
        while ($n < $cap && empty($GLOBALS['MKT_STOP'])) {
          if ($w > 0 && !mkt_worker_ws_active($w)) { mkt_log("workspace $w: no longer active, no more jobs this round"); break; }
          $job = job_claim();
          if (!$job) break;
          mkt_log("job ws$w #" . (int)$job['id'] . ' ' . $job['kind'] . ' start (try ' . ((int)$job['tries'] + 1) . ')');
          if ($w === 0) { try { mkt_worker_current($job); } catch (Throwable $e) { mkt_log('status write failed: ' . mkt_err($e)); } }
          else mkt_worker_member_mark($w, $job);
          mkt_run_job($job);
          if ($w === 0) { try { mkt_worker_current(null); } catch (Throwable $e) { mkt_log('status write failed: ' . mkt_err($e)); } }
          else mkt_worker_member_mark($w, null);
          $n++;
        }
      } catch (Throwable $e) {
        mkt_log("workspace $w skipped this round: " . mkt_err($e));
      }
      $worked += $n;
    }
  } finally {
    mkt_ws_use(0);
  }
  return $worked;
}

// Queues social_import for each connected platform once per ISO week: from Monday 03:00 IST on, any day until it has run
// (a worker that was down on Monday catches up). The week is recorded first, so a platform queued before a later failure
// is never queued twice; a failed add is logged and that platform waits for next week (or the next connect).
function mkt_social_schedule(): bool {
  if (mkt_ist_date('N') === '1' && (int)mkt_ist_date('G') < 3) return false;
  $week = mkt_ist_date('o-W');
  if (mkt_setting('social_import_week') === $week) return false;
  mkt_setting_set('social_import_week', $week);
  foreach (['meta', 'google'] as $p) {
    try { if (mkt_conn($p)['connected']) job_add('social_import', ['platform' => $p]); }
    catch (Throwable $e) { mkt_log("social_import $p not queued: " . mkt_err($e)); }
  }
  return true;
}

// KB fetcher: GET only https://thesunny.in/ URLs, no redirects, 15 s, body on HTTP 200 else null.
function mkt_kb_fetch(string $url): ?string {
  if (strncmp($url, MKT_KB_ORIGIN, strlen(MKT_KB_ORIGIN)) !== 0 || preg_match('/[\s\x00-\x1f]/', $url)) return null;
  if (!function_exists('curl_init')) return null;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'thesunny-mkt-kb/1', CURLOPT_MAXFILESIZE => 5 * 1024 * 1024,
  ]);
  $body = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  if (PHP_VERSION_ID < 80500) curl_close($ch);
  return $code === 200 && is_string($body) ? $body : null;
}

// app.sqlite (projects, plans) opened read-only; never created when missing.
function mkt_app_pdo(): PDO {
  $path = getenv('TS_APP_DB') ?: '/var/www/data/app.sqlite';
  if (!is_file($path)) throw new RuntimeException('app database not found');
  $flags = class_exists('Pdo\Sqlite') ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY] : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY];
  $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC] + $flags);
  $pdo->exec('PRAGMA busy_timeout = 5000; PRAGMA query_only = 1;');
  return $pdo;
}
