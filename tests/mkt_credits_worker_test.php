<?php
// M3 Task 3: worker reserve/settle around mkt_run_job, platform cap, video limit, ws0 PDO cache. No network.
require_once __DIR__ . '/../worker/lib/dispatch.php';

// A trial member with a workspace. Leaves workspace $w selected.
function mcw_member(string $email = 'a@x.in'): array {
  $a = mkt_test_member($email); $w = mkt_ws_create($a['id'], 'A Co');
  $GLOBALS['MKT_LOG'] = []; unset($GLOBALS['MKT_DISPATCH_FAKE']);
  mkt_ws_use($w);
  return ['uid' => $a['id'], 'w' => $w];
}
// Fake dispatch: logs $usd per call through ai_cost_log under $task, then throws $throw when given.
function mcw_fake(float $usd, string $task = 'brief', ?Throwable $throw = null): ArrayObject {
  $calls = new ArrayObject();
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($usd, $task, $throw, $calls) {
    if ($fn === 'mkt_job_settled_ok') return $fn(...$args); // recovery's credit read is real
    $calls[] = $fn;
    if ($usd > 0) ai_cost_log($task, 'p', 'm', 10, 10, $usd, true);
    if ($throw) throw $throw;
    return null;
  };
  return $calls;
}
function mcw_claim(string $kind, array $payload): array { $id = job_add($kind, $payload); return job_claim() ?? throw new Exception("job $id not claimed"); }
function mcw_rows(int $uid): array { return db()->query("SELECT * FROM credit_ledger WHERE user_id = $uid ORDER BY id")->fetchAll(); }
function mcw_job(int $id): array { return mkt_db()->query("SELECT status, error, tries FROM jobs WHERE id = $id")->fetch(); }
function mcw_video_piece(): int {
  mkt_db()->exec("INSERT INTO campaigns (name) VALUES ('c')");
  mkt_db()->exec("INSERT INTO versions (campaign_id, n) VALUES (1, 1)");
  mkt_db()->exec("INSERT INTO pieces (version_id, platform, format) VALUES (1, 'instagram', 'ig_reel')");
  return (int)mkt_db()->lastInsertId();
}

function test_ws0_job_writes_no_ledger_rows() {
  $GLOBALS['MKT_LOG'] = [];
  $calls = mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(true, mkt_run_job($j));
  assert_eq(['make_brief'], $calls->getArrayCopy());
  assert_eq('done', mcw_job((int)$j['id'])['status']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn());
  assert_eq((int)$j['id'], (int)mkt_db()->query('SELECT job_id FROM ai_calls')->fetchColumn(), 'ai_calls carries the job id');
  assert_true(!isset($GLOBALS['MKT_JOB_ID']), 'job id cleared');
}

function test_metered_job_holds_then_settles_actual() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  assert_eq(100, mkt_balance($m['uid'])['total']);
  mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(true, mkt_run_job($j));
  assert_eq(83, mkt_balance($m['uid'])['total']);
  $ref = "job:w{$m['w']}:{$j['id']}:t1";
  $by = []; foreach (mcw_rows($m['uid']) as $r) $by[$r['ref'] . '|' . $r['kind']] = $r;
  assert_eq(-60, (int)$by["$ref:hold|spend"]['delta']); assert_eq(null, $by["$ref:hold|spend"]['usage']);
  assert_eq(60, (int)$by["$ref:rev|refund"]['delta']);
  assert_true(abs((float)$by["$ref:rev|refund"]['real_inr'] - 0.85) < 1e-6, 'real inr on the reversal');
  assert_eq(-17, (int)$by["$ref:text|spend"]['delta']); assert_eq('text', $by["$ref:text|spend"]['usage']);
  assert_eq($m['w'], (int)$by["$ref:text|spend"]['ws']);
}

function test_out_of_credits_blocks_start() {
  db()->exec('UPDATE plans SET mkt_credits_month = 10 WHERE is_trial_plan = 1');
  $m = mcw_member();
  $calls = mcw_fake(0.01);
  $mails = count($GLOBALS['TS_MAIL_FAKE']);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(false, mkt_run_job($j));
  $r = mcw_job((int)$j['id']);
  assert_eq('failed', $r['status']);
  assert_eq('Out of credits: this needs about 60 credits and you have 10. Buy credits on the dashboard.', $r['error']);
  assert_eq(0, count($calls), 'dispatch never called');
  assert_eq(['grant'], array_column(mcw_rows($m['uid']), 'kind'));
  assert_eq('Out of credits: this needs about 60 credits and you have 10. Buy credits on the dashboard.', mkt_db()->query("SELECT text FROM events WHERE kind = 'credits'")->fetchColumn());
  assert_eq($mails, count($GLOBALS['TS_MAIL_FAKE']), 'no mail');
}

function test_failed_job_refunds_hold_and_records_cost() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mcw_fake(0.02, 'brief', new RuntimeException('provider down'));
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(false, mkt_run_job($j));
  assert_eq(100, mkt_balance($m['uid'])['total']);
  $rev = array_values(array_filter(mcw_rows($m['uid']), fn($r) => $r['kind'] === 'refund'));
  assert_eq(1, count($rev));
  assert_true(abs((float)$rev[0]['real_inr'] - 1.7) < 1e-6, 'real inr ' . $rev[0]['real_inr']);
  assert_eq(0, count(array_filter(mcw_rows($m['uid']), fn($r) => $r['usage'] !== null)), 'no usage charged');
  assert_eq('queued', mcw_job((int)$j['id'])['status']);
}

function test_retry_reserves_new_ref() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $GLOBALS['TS_NOW'] = time();
  mcw_fake(0.02, 'brief', new RuntimeException('provider down'));
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mkt_run_job($j);
  $GLOBALS['TS_NOW'] += 3600;
  mcw_fake(0.01);
  $j2 = job_claim();
  assert_eq(1, (int)$j2['tries']);
  assert_eq(true, mkt_run_job($j2));
  $refs = array_column(mcw_rows($m['uid']), 'ref');
  assert_true(in_array("job:w{$m['w']}:{$j['id']}:t2:hold", $refs, true), 'second hold under t2');
  assert_eq(83, mkt_balance($m['uid'])['total']);
  // the second try is charged only for its own AI calls
  assert_eq(-17, (int)db()->query("SELECT delta FROM credit_ledger WHERE ref = 'job:w{$m['w']}:{$j['id']}:t2:text'")->fetchColumn());
}

function test_video_render_adds_fixed_price_and_limit() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $pid = mcw_video_piece();
  mcw_fake(0);
  $j = mcw_claim('render_piece', ['piece_id' => $pid]);
  assert_eq(30, mkt_job_estimate($j));
  assert_eq(true, mkt_run_job($j));
  assert_eq(-20, (int)db()->query("SELECT delta FROM credit_ledger WHERE usage = 'video'")->fetchColumn());
  assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM credit_ledger WHERE usage = 'image'")->fetchColumn(), 'no image price for a video');
  assert_eq(80, mkt_balance($m['uid'])['total']);
  assert_eq(true, mkt_run_job(mcw_claim('render_piece', ['piece_id' => $pid])));
  assert_eq(2, mkt_video_used($m['uid']));
  $j3 = mcw_claim('render_piece', ['piece_id' => $pid]);
  assert_eq(false, mkt_run_job($j3));
  $err = (string)mcw_job((int)$j3['id'])['error'];
  assert_true(str_starts_with($err, 'Video limit for this month reached (2).'), $err);
  $at = (int)db()->query("SELECT mkt_grant_at FROM users WHERE id = {$m['uid']}")->fetchColumn();
  $date = (new DateTimeImmutable('@' . ($at + 30 * 86400)))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M Y');
  assert_eq("Video limit for this month reached (2). It resets on $date.", $err);
  // an image piece costs the image price and is not limited
  mkt_db()->exec("INSERT INTO pieces (version_id, platform, format) VALUES (1, 'instagram', 'ig_post')");
  $img = mcw_claim('render_piece', ['piece_id' => (int)mkt_db()->lastInsertId()]);
  assert_eq(12, mkt_job_estimate($img));
  assert_eq(true, mkt_run_job($img));
  assert_eq(-2, (int)db()->query("SELECT delta FROM credit_ledger WHERE usage = 'image'")->fetchColumn());
  assert_eq(12, mkt_job_estimate(['kind' => 'render_piece', 'payload' => ['piece_id' => 999]]), 'missing piece is not a video');
  assert_eq(1, mkt_job_estimate(['kind' => 'publish', 'payload' => []]));
}

function test_platform_cap_stops_member_not_owner() {
  setting_set('mkt_platform_cap_inr_month', '1');
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mkt_ledger_add($m['uid'], 0, 'refund', 'paid', 'cap-seed', 'x', null, 2, 5);
  assert_true(abs(mkt_platform_spent_inr() - 2) < 1e-9);
  $calls = mcw_fake(0);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(false, mkt_run_job($j));
  assert_eq('The AI service is busy this month. Please try again later.', mcw_job((int)$j['id'])['error']);
  assert_eq(0, count($calls));
  mkt_ws_use(0);
  $j0 = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(true, mkt_run_job($j0));
  assert_eq(1, count($calls));
}

function test_member_budget_check_uses_platform_cap() {
  $m = mcw_member();
  mkt_setting_set('budget_inr_month', '0'); // member DB value: ignored
  budget_check(0.01);
  setting_set('mkt_platform_cap_inr_month', '1');
  mkt_ledger_add($m['uid'], 0, 'refund', 'paid', 'cap-seed', 'x', null, 1, $m['w']);
  $msg = null;
  try { budget_check(0.01); } catch (BudgetException $e) { $msg = $e->getMessage(); }
  assert_eq('The AI service is busy this month. Please try again later.', $msg);
  // workspace 0 keeps its own budget and ignores the platform cap
  mkt_ws_use(0);
  budget_check(0.01);
  mkt_setting_set('budget_inr_month', '0');
  $threw = false; try { budget_check(0.01); } catch (BudgetException $e) { $threw = true; }
  assert_true($threw, 'ws0 budget still applies');
}

function test_member_budget_stop_has_no_mail() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $GLOBALS['MKT_DISPATCH_FAKE'] = function () { throw new BudgetException('The AI service is busy this month. Please try again later.'); };
  $mails = count($GLOBALS['TS_MAIL_FAKE']);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(false, mkt_run_job($j));
  assert_eq('failed', mcw_job((int)$j['id'])['status']);
  assert_eq($mails, count($GLOBALS['TS_MAIL_FAKE']), 'no mail');
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'credits'")->fetchColumn());
  assert_eq(100, mkt_balance($m['uid'])['total'], 'hold returned');
}

function test_member_platform_cap_stop_on_mailed_command_sends_paused_notice() {
  setting_set('mkt_platform_cap_inr_month', '1');
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mkt_ledger_add($m['uid'], 0, 'refund', 'paid', 'cap-seed', 'x', null, 2, 5);
  mkt_db()->exec("INSERT INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, text) VALUES ('cap1', 'a@x.in', 'Cap one', 1, 'pass', 'new', 'command', '')");
  $mid = (int)mkt_db()->lastInsertId();
  $calls = mcw_fake(0); $inner = $GLOBALS['MKT_DISPATCH_FAKE']; $notices = [];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($inner, &$notices) { if ($fn === 'send_notice') { $notices[] = $args; return null; } return $inner($fn, $args); };
  $j = mcw_claim('make_brief', ['mail_id' => $mid]);
  assert_eq(false, mkt_run_job($j));
  assert_eq(0, count($calls), 'nothing dispatched');
  assert_eq(1, count($notices), 'one notice');
  [$subject, $text] = $notices[0];
  assert_eq('AI Marketing Agent – paused for now', $subject);
  assert_true(!str_contains($text, 'Buy credits'), $text);
  assert_true(str_contains($text, 'The AI service is busy this month') && str_contains($text, 'Nothing was charged') && str_contains($text, '#campaigns'), $text);
}

function test_ws0_pdo_reused_across_rounds() {
  mkt_ws_use(0); $a = mkt_db();
  mkt_ws_use(1); $m1 = mkt_db();
  mkt_ws_use(0); $b = mkt_db();
  assert_true($a === $b, 'owner PDO kept');
  mkt_ws_use(1);
  assert_true(mkt_db() !== $m1, 'member PDO reopened');
  mkt_ws_use(0);
  assert_true(mkt_db() === $a, 'owner PDO kept again');
}

function test_restart_returns_unsettled_hold() {
  db()->exec('UPDATE plans SET mkt_credits_month = 30 WHERE is_trial_plan = 1');
  $m = mcw_member(); mkt_credit_tick($m['uid']); mkt_credit_admin($m['uid'], 50, 'bought');
  $before = mkt_balance($m['uid']);
  $j = mcw_claim('make_brief', ['mail_id' => 1]); // left 'running': the worker died before settle
  $hold = mkt_job_reserve($m['w'], $j);
  assert_eq(['month' => 30, 'paid' => 30], $hold['taken']);
  assert_eq(20, mkt_balance($m['uid'])['total']);
  assert_eq(1, mkt_jobs_recover());
  assert_eq($before, mkt_balance($m['uid']));
  $rev = db()->query("SELECT bucket, delta, real_inr FROM credit_ledger WHERE ref = 'job:w{$m['w']}:{$j['id']}:t1:rev' ORDER BY bucket")->fetchAll();
  assert_eq([['month', 30], ['paid', 30]], array_map(fn($r) => [$r['bucket'], (int)$r['delta']], $rev));
  assert_eq('queued', mcw_job((int)$j['id'])['status']);
  $n = count(mcw_rows($m['uid']));
  assert_eq(0, mkt_job_unhold($m['w'], (int)$j['id']), 'second unhold returns nothing');
  mkt_db()->exec("UPDATE jobs SET status = 'running'"); mkt_jobs_recover();
  assert_eq($n, count(mcw_rows($m['uid'])), 'recover again changes nothing');
  assert_eq($before, mkt_balance($m['uid']));
  // a settled try is not reversed twice, and workspace 0 never touches the ledger
  assert_eq(0, mkt_job_unhold(0, (int)$j['id']));
}

// r1: a failed read of the credit hold leaves the job running; no unhold, no fail, an ADMIN line.
function test_recover_settled_read_error_leaves_job_running() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mkt_job_reserve($m['w'], $j);
  $rows = count(mcw_rows($m['uid'])); $tries = mcw_job((int)$j['id'])['tries'];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) {
    if ($fn === 'mkt_job_settled_ok') throw new RuntimeException('database is locked');
    return $fn(...$args);
  };
  $GLOBALS['MKT_LOG'] = [];
  mkt_jobs_recover();
  $row = mcw_job((int)$j['id']);
  assert_eq('running', $row['status']); assert_eq($tries, $row['tries']);
  assert_eq($rows, count(mcw_rows($m['uid'])), 'no ledger row added');
  assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_starts_with($l, 'ADMIN:') && str_contains($l, "job {$j['id']}"))) > 0, 'ADMIN line');
}

// ---- M3 final-review fix wave ----

// I1: a video split across the month and paid buckets is one video.
function test_video_split_across_buckets_counts_once() {
  db()->exec('UPDATE plans SET mkt_credits_month = 5 WHERE is_trial_plan = 1');
  $m = mcw_member(); mkt_credit_tick($m['uid']); mkt_credit_admin($m['uid'], 100, 'bought');
  $pid = mcw_video_piece();
  mcw_fake(0);
  assert_eq(true, mkt_run_job(mcw_claim('render_piece', ['piece_id' => $pid])));
  assert_eq(2, (int)db()->query("SELECT COUNT(*) FROM credit_ledger WHERE usage = 'video'")->fetchColumn(), 'split over two buckets');
  assert_eq(1, mkt_video_used($m['uid']));
  assert_eq(true, mkt_run_job(mcw_claim('render_piece', ['piece_id' => $pid])), 'second video still allowed (limit 2)');
  assert_eq(2, mkt_video_used($m['uid']));
}

function mcw_trigger(string $sql): void { db()->exec($sql); }
function mcw_net(int $uid): int { return (int)db()->query("SELECT COALESCE(SUM(delta), 0) FROM credit_ledger WHERE user_id = $uid AND kind <> 'grant'")->fetchColumn(); }

// I2 (a): settle throws -> the hold is returned by the next worker-start recovery.
function test_settle_failure_hold_returned_at_start() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mcw_trigger("CREATE TRIGGER no_rev BEFORE INSERT ON credit_ledger WHEN NEW.ref LIKE '%:rev' BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
  assert_eq(true, mkt_run_job($j));
  assert_eq(40, mkt_balance($m['uid'])['total'], 'hold still out');
  assert_eq('done', mcw_job((int)$j['id'])['status']);
  assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_contains($l, 'credit settle failed'))) > 0, 'settle failure logged');
  db()->exec('DROP TRIGGER no_rev');
  $GLOBALS['MKT_LOG'] = [];
  mkt_jobs_recover();
  assert_eq(100, mkt_balance($m['uid'])['total'], 'hold returned at start');
  assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_contains($l, "#{$j['id']}") && str_contains($l, 'returned'))) > 0, 'logged for the admin');
  $n = count(mcw_rows($m['uid'])); mkt_jobs_recover();
  assert_eq($n, count(mcw_rows($m['uid'])), 'second start changes nothing');
}

// I2 (b): a job left 'failed' with an unreversed hold -> returned at start.
function test_failed_job_with_open_hold_returned_at_start() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mkt_job_reserve($m['w'], $j);
  job_stop((int)$j['id'], 'killed');
  assert_eq(40, mkt_balance($m['uid'])['total']);
  assert_eq(0, mkt_jobs_recover(), 'no running job');
  assert_eq(100, mkt_balance($m['uid'])['total']);
  assert_eq('failed', mcw_job((int)$j['id'])['status'], 'status untouched');
  // workspace 0 holds nothing and the sweep never touches the ledger there
  mkt_ws_use(0); $n = (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn(); mkt_jobs_recover();
  assert_eq($n, (int)db()->query('SELECT COUNT(*) FROM credit_ledger')->fetchColumn());
}

// I2 (c): job_done fails after settle charged -> the restart marks it done, never a second charge.
function test_job_done_failure_after_settle_not_charged_twice() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mkt_db()->exec("CREATE TRIGGER no_done BEFORE UPDATE ON jobs WHEN NEW.status = 'done' BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
  assert_eq(true, mkt_run_job($j));
  assert_eq('running', mcw_job((int)$j['id'])['status']);
  assert_eq(-17, mcw_net($m['uid']), 'one run charged');
  mkt_db()->exec('DROP TRIGGER no_done');
  mkt_jobs_recover();
  assert_eq('done', mcw_job((int)$j['id'])['status'], 'marked done, not requeued');
  assert_eq(null, job_claim(), 'nothing to rerun');
  assert_eq(-17, mcw_net($m['uid']), 'net charge equals one run');
  assert_eq(83, mkt_balance($m['uid'])['total']);
}

// I2 (c'): job_fail failing after a failed settle -> the restart still requeues it (the run failed).
function test_job_fail_failure_after_settle_requeues() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mcw_fake(0.01, 'brief', new RuntimeException('provider down'));
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mkt_db()->exec("CREATE TRIGGER no_upd BEFORE UPDATE ON jobs BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
  assert_eq(false, mkt_run_job($j));
  mkt_db()->exec('DROP TRIGGER no_upd');
  assert_eq(100, mkt_balance($m['uid'])['total'], 'hold returned by settle');
  mkt_jobs_recover();
  assert_eq('queued', mcw_job((int)$j['id'])['status']);
  assert_eq(100, mkt_balance($m['uid'])['total']);
}

// I2 (d): the dashboard Retry resets tries; the run under the free ref t1.2 is charged.
function test_dashboard_retry_free_ref_charges() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  assert_eq(true, mkt_run_job($j));
  job_retry((int)$j['id']);
  $j2 = job_claim();
  assert_eq(0, (int)$j2['tries']);
  assert_eq(true, mkt_run_job($j2));
  assert_eq(-17, (int)db()->query("SELECT delta FROM credit_ledger WHERE ref = 'job:w{$m['w']}:{$j['id']}:t1.2:text'")->fetchColumn());
  assert_eq(66, mkt_balance($m['uid'])['total']);
  assert_eq(-34, mcw_net($m['uid']));
  // a restart after that changes nothing (both holds settled, job done)
  $n = count(mcw_rows($m['uid'])); mkt_jobs_recover();
  assert_eq($n, count(mcw_rows($m['uid'])));
}

// I2 (e): a reserve that throws a non-credit error fails the job and leaves no hold.
function test_reserve_error_fails_job_no_hold() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $calls = mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mcw_trigger("CREATE TRIGGER no_cache BEFORE UPDATE OF mkt_credits ON users BEGIN SELECT RAISE(ABORT, 'disk I/O error'); END");
  assert_eq(false, mkt_run_job($j));
  db()->exec('DROP TRIGGER no_cache');
  $r = mcw_job((int)$j['id']);
  assert_eq('queued', $r['status']); assert_true(str_contains((string)$r['error'], 'disk I/O error'), (string)$r['error']);
  assert_eq(0, count($calls), 'dispatch never called');
  assert_eq(['grant'], array_column(mcw_rows($m['uid']), 'kind'), 'no hold row');
  assert_eq(100, mkt_balance($m['uid'])['total']);
}

// I2 (a'): a settle that fails returns the hold at once when it can (the run is not charged), logged.
function test_settle_failure_returns_hold_at_once() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  mcw_fake(0.01);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mcw_trigger("CREATE TRIGGER no_settle BEFORE INSERT ON credit_ledger WHEN NEW.note LIKE 'hold settled%' BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
  assert_eq(true, mkt_run_job($j));
  db()->exec('DROP TRIGGER no_settle');
  assert_eq(100, mkt_balance($m['uid'])['total'], 'hold returned, not charged');
  assert_eq('done', mcw_job((int)$j['id'])['status']);
  assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_contains($l, 'returned without a charge'))) > 0, 'logged');
  $n = count(mcw_rows($m['uid'])); mkt_jobs_recover();
  assert_eq($n, count(mcw_rows($m['uid'])), 'nothing left for the start sweep');
}

// The start sweep names a done job whose hold never settled for the admin.
function test_sweep_logs_done_job_for_admin() {
  $m = mcw_member(); mkt_credit_tick($m['uid']);
  $j = mcw_claim('make_brief', ['mail_id' => 1]);
  mkt_job_reserve($m['w'], $j); job_done((int)$j['id']);
  mkt_jobs_recover();
  assert_eq(100, mkt_balance($m['uid'])['total']);
  assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_starts_with($l, "ADMIN: job ws{$m['w']} #{$j['id']} is done"))) > 0, implode(' | ', $GLOBALS['MKT_LOG']));
  assert_eq('done', mcw_job((int)$j['id'])['status']);
}

// ---------- M4 Task 4 ----------
function test_member_out_of_credits_mail_command_notice() {
  db()->exec('UPDATE plans SET mkt_credits_month = 0 WHERE is_trial_plan = 1');
  [$m, $w] = mwp_setup();
  try {
    assert_eq(0, mkt_balance($m['id'])['total']);
    $r = mkt_route_mail(rt_mail(['subject' => 'Diwali campaign', 'text' => 'Make a Diwali campaign']));
    assert_eq('command', $r['kind']);
    mkt_ws_use($w); $GLOBALS['TS_MAIL_FAKE'] = [];
    mwp_run(); mwp_run(); // two worker rounds
    $j = mkt_db()->query("SELECT id, status, error FROM jobs WHERE kind = 'make_brief'")->fetch();
    assert_eq('failed', $j['status']);
    assert_true(str_starts_with((string)$j['error'], 'Out of credits'), (string)$j['error']);
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']), 'one notice');
    [$to, $subj, $text] = $GLOBALS['TS_MAIL_FAKE'][0];
    assert_eq('a@acme.example', $to);
    assert_eq('AI Marketing Agent – out of credits', $subj);
    assert_true(str_contains($text, (string)$j['error']), 'job error in text');
    assert_true(str_contains($text, 'https://thesunny.in/marketing-agent/dashboard/#credits'), 'credits link');
    assert_eq('credits_notice', mkt_db()->query("SELECT reason FROM mails WHERE kind = 'command'")->fetchColumn());
    // a Retry of the same command never mails again
    mkt_db()->exec("UPDATE jobs SET status = 'queued', tries = 0, run_at = 0 WHERE id = {$j['id']}");
    mwp_run();
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']), 'still one notice');
    // a dashboard command in the same state sends no mail
    mkt_db()->exec("INSERT INTO mails (message_id, from_addr, subject, auth_result, status, kind) VALUES ('<dash1@x>', 'a@acme.example', 'From the dashboard', 'dashboard', 'done', 'command')");
    job_add('make_brief', ['mail_id' => (int)mkt_db()->lastInsertId()]);
    mwp_run();
    assert_eq('failed', mkt_db()->query("SELECT status FROM jobs WHERE kind = 'make_brief' ORDER BY id DESC LIMIT 1")->fetchColumn());
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']), 'no mail for a dashboard command');
  } finally { e2e_cleanup(); mkt_ws_use(0); }
}

function test_member_plan_ignores_owner_budget() {
  $a = mkt_test_member('plan@x.in'); $w = mkt_ws_create($a['id'], 'A Co'); mkt_ws_use($w);
  mkt_setting_set('budget_inr_month', '0');
  plan_setup();
  $vid = plan_make([plan_piece('ig_post'), plan_piece('ig_post')]);
  assert_true((int)mkt_db()->query("SELECT COUNT(*) FROM pieces WHERE version_id = $vid")->fetchColumn() > 0, 'pieces made');
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'budget_stop'")->fetchColumn());
  assert_eq(0, count(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($x) => str_contains($x[1], 'budget'))), 'no budget mail');
  mkt_ws_use(0);
}
