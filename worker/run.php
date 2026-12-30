<?php
// thesunny-mkt worker: polls the agent mailbox and runs the marketing job queue. Publishes approved posts through pub_run.
//   php /app/worker/run.php
// Loop: IMAP every 120 s; up to 10 due jobs per round; kb_refresh queued daily from 02:00 IST; 5 s sleep when idle.
// SIGTERM / SIGINT finish the current job and exit 0 (run under tini; give `docker stop` time for a render).
date_default_timezone_set('Asia/Kolkata');
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$lib = rtrim(getenv('MKT_API_LIB') ?: '/app/api/lib', '/\\');
if (!is_dir($lib) && is_dir(__DIR__ . '/../api/lib')) $lib = __DIR__ . '/../api/lib'; // repo checkout (local dev)
$libs = glob("$lib/*.php") ?: [];
if (!$libs) { fwrite(STDERR, "worker: no PHP libs in $lib (mount api/lib read-only at /app/api/lib)\n"); exit(1); }
foreach ($libs as $f) require_once $f;
foreach (glob(__DIR__ . '/lib/*.php') as $f) require_once $f;

const MKT_POLL_EVERY = 120;
const MKT_JOBS_PER_ROUND = 10;
const MKT_IDLE_SLEEP = 5;

$GLOBALS['MKT_STOP'] = false;
if (function_exists('pcntl_async_signals')) {
  pcntl_async_signals(true);
  $stop = function (int $sig) { $GLOBALS['MKT_STOP'] = true; mkt_log('signal ' . $sig . ': stopping after the current step'); };
  pcntl_signal(SIGTERM, $stop);
  pcntl_signal(SIGINT, $stop);
} else {
  mkt_log('pcntl missing: SIGTERM will not stop cleanly');
}

try {
  mkt_ws_use(0); // the worker serves the owner workspace
  mkt_db(); // opens marketing.sqlite and runs the migrations
  mkt_log('worker start (imap ' . (getenv('MKT_IMAP_HOST') ?: 'dovecot-mailcow') . ', jobs ' . MKT_JOBS_PER_ROUND . '/round)');
  mkt_worker_recover_all(); // every workspace; ends on workspace 0
  mkt_worker_current(null); mkt_worker_beat();
} catch (Throwable $e) {
  mkt_log('worker cannot start: ' . mkt_err($e));
  exit(1);
}

$lastPoll = 0; $lastSweep = 0;
while (!$GLOBALS['MKT_STOP']) {
  $worked = 0;
  if (time() - $lastPoll >= MKT_POLL_EVERY) {
    $lastPoll = time();
    try { $n = imap_poll(); mkt_worker_polled(); if ($n) mkt_log("imap: $n message(s) handled"); }
    catch (Throwable $e) { mkt_log('imap poll failed: ' . mkt_err($e)); }
  }
  try { if (mkt_kb_schedule()) mkt_log('kb_refresh queued'); }
  catch (Throwable $e) { mkt_log('kb schedule failed: ' . mkt_err($e)); }
  try { if (mkt_social_schedule()) mkt_log('social_import queued'); }
  catch (Throwable $e) { mkt_log('social schedule failed: ' . mkt_err($e)); }
  try { if (mkt_insights_schedule()) mkt_log('insights queued'); }
  catch (Throwable $e) { mkt_log('insights schedule failed: ' . mkt_err($e)); }
  $due = time() - $lastSweep >= 300; if ($due) $lastSweep = time();
  try { if (pub_sweep($due)) mkt_log('stuck publish rows reaped'); }
  catch (Throwable $e) { mkt_log('publish sweep failed: ' . mkt_err($e)); }
  // owner first, then every active member workspace (with its own publish sweep and social schedule); ends on workspace 0
  $worked = mkt_worker_round(sweep: $due);
  try { mkt_worker_beat(false); } catch (Throwable $e) { mkt_log('heartbeat failed: ' . mkt_err($e)); }
  if (!$worked && !$GLOBALS['MKT_STOP']) sleep(MKT_IDLE_SLEEP); // a signal cuts the sleep short
}
try { mkt_worker_stopped(); } catch (Throwable $e) { mkt_log('status write failed: ' . mkt_err($e)); }
mkt_log('worker stopped');
exit(0);
