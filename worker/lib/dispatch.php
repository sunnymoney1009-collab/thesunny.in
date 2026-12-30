<?php
// Worker job dispatcher: one job row -> the matching mkt_* lib call. No vendor code here (loads in tests).
// The plan libs open their own transactions (mkt_tx); nothing here wraps them in another one.
// Phase 1 has no publish job: nothing in the worker talks to a social-media API.

const MKT_JOB_FAIL_SUBJECT = 'AI Marketing Agent – job failed';
const MKT_BUDGET_SUBJECT = 'AI Marketing Agent – monthly AI budget reached';
const MKT_KB_ORIGIN = 'https://thesunny.in/';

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

function mkt_dispatch(array $job): void {
  $p = (array)($job['payload'] ?? []);
  $kind = (string)($job['kind'] ?? '');
  switch ($kind) {
    case 'make_brief':
      $v = mkt_call('make_brief', mkt_pint($p, 'mail_id'));
      if ($v !== null) mkt_call('plan_campaign', (int)$v);
      return;
    case 'render_piece': mkt_call('render_piece', mkt_pint($p, 'piece_id')); return;
    case 'send_approval': mkt_call('send_approval', mkt_pint($p, 'version_id')); return;
    case 'reply': mkt_call('handle_reply', mkt_pint($p, 'mail_id'), mkt_pint($p, 'version_id')); return;
    case 'revise': mkt_call('revise', mkt_pint($p, 'version_id'), (string)($p['note'] ?? '')); return;
    case 'kb_refresh':
      $r = mkt_call('kb_refresh', 'mkt_kb_fetch');
      $app = mkt_app_pdo();
      $n = mkt_call('kb_from_app', $app);
      $app = null;
      mkt_log(sprintf('kb_refresh: %d page(s) changed, %d app item(s)', (int)($r['changed'] ?? 0), (int)$n));
      return;
    case 'notify_fail':
      $id = (int)($p['job_id'] ?? 0);
      $text = "Job #$id failed after " . MKT_JOB_MAX_TRIES . " tries and was stopped.\n\nError: " . mb_substr((string)($p['err'] ?? ''), 0, 500)
        . "\n\nYou can retry it from the marketing dashboard.";
      mkt_call('send_notice', MKT_JOB_FAIL_SUBJECT, $text, null);
      return;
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
function mkt_run_job(array $job): bool {
  $id = (int)$job['id']; $kind = (string)($job['kind'] ?? ''); $t0 = microtime(true);
  try {
    mkt_dispatch($job);
  } catch (BudgetException $e) {
    $err = mkt_err($e);
    mkt_log("job $id $kind stopped by the budget: $err");
    try { job_stop($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record the stop: " . mkt_err($e2)); }
    try { mkt_budget_notice($job, $e); } catch (Throwable $e2) { mkt_log("job $id: budget notice failed: " . mkt_err($e2)); }
    return false;
  } catch (Throwable $e) {
    $err = mkt_err($e);
    mkt_log("job $id $kind failed: $err");
    try { job_fail($id, $err); } catch (Throwable $e2) { mkt_log("job $id: could not record failure: " . mkt_err($e2)); }
    return false;
  }
  try { job_done($id); } catch (Throwable $e) { mkt_log("job $id: could not mark done: " . mkt_err($e)); } // recovered on restart
  mkt_log(sprintf('job %d %s done (%.1f s)', $id, $kind, microtime(true) - $t0));
  return true;
}

// Single worker: a job still 'running' at start was cut off (restart, OOM). Counts as a failed try.
function mkt_jobs_recover(): int {
  $ids = mkt_db()->query("SELECT id FROM jobs WHERE status = 'running'")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($ids as $id) { job_fail((int)$id, 'worker restarted while the job was running'); mkt_log("job $id requeued after restart"); }
  return count($ids);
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
