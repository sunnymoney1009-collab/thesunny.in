<?php
// Worker round-robin over workspaces, member job-kind guard, member weekly KB schedule (M2 Task 5). No network.
require_once __DIR__ . '/../worker/lib/dispatch.php';

function wws_app_db(array $rows): string {
  $f = sys_get_temp_dir() . '/ts-app-' . bin2hex(random_bytes(6)) . '.sqlite';
  $p = new PDO('sqlite:' . $f);
  $p->exec("CREATE TABLE mkt_workspaces (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active', created_at INTEGER NOT NULL, deleted_at INTEGER)");
  $i = $p->prepare('INSERT INTO mkt_workspaces (id, user_id, name, status, created_at) VALUES (?,?,?,?,1)');
  foreach ($rows as $id => $status) $i->execute([$id, $id, "w$id", $status]);
  $p = null; putenv("TS_APP_DB=$f");
  // workspace 0 must survive switching away and back, so it needs a file DB here (:memory: is dropped on switch)
  $GLOBALS["WWS_OWNER_DB"] = $f . ".owner"; putenv("TS_MKT_DB=" . $GLOBALS["WWS_OWNER_DB"]); unset($GLOBALS["TS_MKT_PDO"]);
  return $f;
}
function wws_fake(): ArrayObject {
  $GLOBALS['MKT_LOG'] = [];
  $GLOBALS['WWS_PREV_NOW'] = $GLOBALS['TS_NOW'] ?? null;
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 03:00:00 Asia/Kolkata'); // before 04:00 IST: the daily insights schedule stays quiet
  $calls = new ArrayObject();
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($calls) { $calls[] = [$fn, mkt_ws_current()]; return ['changed' => 0, 'total' => 0, 'skipped' => 0]; };
  return $calls;
}
function wws_done(string $f): void { if (($GLOBALS['WWS_PREV_NOW'] ?? null) === null) unset($GLOBALS['TS_NOW']); else $GLOBALS['TS_NOW'] = $GLOBALS['WWS_PREV_NOW']; unset($GLOBALS['WWS_PREV_NOW']); unset($GLOBALS['MKT_DISPATCH_FAKE'], $GLOBALS['MKT_LOG']); putenv('TS_APP_DB'); unset($GLOBALS['TS_MKT_PDO'], $GLOBALS['TS_MKT_PDO0']); putenv('TS_MKT_DB=:memory:'); foreach ([$f, $f . '.owner'] as $x) if (is_file($x)) unlink($x); mkt_ws_use(0); }

function test_worker_round_runs_each_workspace_job_in_its_db() {
  $f = wws_app_db([1 => 'active']);
  $calls = wws_fake();
  try {
    job_add('mydata_pdf', ['file_id' => 5]);
    mkt_ws_use(1); job_add('mydata_pdf', ['file_id' => 6]); mkt_ws_use(0);
    assert_eq(2, mkt_worker_round());
    assert_eq([['mydata_pdf', 0], ['mydata_pdf', 1]], $calls->getArrayCopy());
    assert_eq(0, mkt_ws_current());
    mkt_ws_use(1);
    assert_eq('done', mkt_db()->query('SELECT status FROM jobs')->fetchColumn());
  } finally { wws_done($f); }
}

function test_worker_stops_workspace_deleted_mid_round() {
  foreach (['deleted', 'suspended'] as $to) {
    $f = wws_app_db([1 => 'active', 2 => 'active']);
    $calls = wws_fake();
    try {
      mkt_ws_use(1); job_add('mydata_pdf', ['file_id' => 1]); job_add('mydata_pdf', ['file_id' => 2]);
      mkt_ws_use(2); job_add('mydata_pdf', ['file_id' => 3]); job_add('mydata_pdf', ['file_id' => 4]); mkt_ws_use(0);
      $first = true;
      $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($calls, $to, &$first) {
        $calls[] = [$fn, mkt_ws_current()];
        if ($first && mkt_ws_current() === 1) { // the workspace is deleted/suspended while its first job runs
          $first = false;
          $p = new PDO('sqlite:' . getenv('TS_APP_DB')); $p->exec("UPDATE mkt_workspaces SET status = '$to' WHERE id = 1");
        }
        return ['changed' => 0, 'total' => 0, 'skipped' => 0];
      };
      mkt_ws_use(1); $q0 = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE status = 'queued'")->fetchColumn(); mkt_ws_use(0);
      mkt_worker_round(2);
      assert_eq([['mydata_pdf', 1], ['mydata_pdf', 2], ['mydata_pdf', 2]], $calls->getArrayCopy(), "$to: w1 stops after its running job, w2 still runs both");
      mkt_ws_use(1);
      assert_eq($q0 - 1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE status = 'queued'")->fetchColumn(), "$to: second job not claimed");
    } finally { wws_done($f); }
  }
}

function test_member_job_kind_guard() {
  $f = wws_app_db([1 => 'active']);
  $calls = wws_fake();
  try {
    mkt_ws_use(1); $id = job_add('notify_fail', ['job_id' => 1]); mkt_ws_use(0);
    mkt_worker_round();
    assert_eq(0, count($calls), 'dispatch never called');
    mkt_ws_use(1);
    $r = mkt_db()->query("SELECT status, error FROM jobs WHERE id = $id")->fetch();
    assert_eq('failed', $r['status']);
    assert_eq('not available for member workspaces yet', $r['error']);
    assert_true(mkt_member_job_allowed(['kind' => 'kb_refresh']) && !mkt_member_job_allowed(['kind' => 'notify_fail']));
    mkt_ws_use(0);
    assert_true(mkt_member_job_allowed(['kind' => 'notify_fail']), 'ws0 always allowed');
  } finally { wws_done($f); }
}

function test_worker_skips_suspended_and_deleted() {
  $f = wws_app_db([1 => 'active', 2 => 'suspended', 3 => 'deleted', 4 => 'active']);
  try { assert_eq([0, 1, 4], mkt_worker_workspaces()); } finally { wws_done($f); }
}

function test_member_weekly_kb_schedule() {
  $f = wws_app_db([1 => 'active']);
  $GLOBALS['TS_NOW'] = strtotime('2026-12-28 10:00:00 Asia/Kolkata');
  try {
    mkt_ws_use(1);
    assert_true(!mkt_kb_schedule_member(), 'no verified site');
    mkt_db()->exec("INSERT INTO websites (kind, origin, token, verified_at, created_at) VALUES ('primary','https://a.example','tok',1,1)");
    assert_true(mkt_kb_schedule_member(), 'empty date queues');
    assert_true(!mkt_kb_schedule_member(), 'same day not again');
    $GLOBALS['TS_NOW'] += 6 * 86400;
    assert_true(!mkt_kb_schedule_member(), '6 days not yet');
    $GLOBALS['TS_NOW'] += 86400;
    assert_true(mkt_kb_schedule_member(), '7 days queues');
    assert_eq(2, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh'")->fetchColumn());
    mkt_ws_use(0);
    assert_true(!mkt_kb_schedule_member(), 'ws0 never');
  } finally { wws_done($f); }
}

function test_broken_workspace_db_is_skipped() {
  $f = wws_app_db([1 => 'active']);
  $calls = wws_fake();
  try {
    job_add('mydata_pdf', ['file_id' => 5]);
    mkdir(mkt_ws_dir(), 0700, true);
    mkdir(mkt_ws_dir() . '/w1.sqlite');
    assert_eq(1, mkt_worker_round());
    assert_eq([['mydata_pdf', 0]], $calls->getArrayCopy());
    assert_eq(0, mkt_ws_current());
    assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_contains($l, 'workspace 1'))) > 0, 'logged');
  } finally { wws_done($f); }
}

// Final-review fixes (M2 wave): restart recovery per workspace, owner status alive during member jobs, T5 dispatch.
function test_startup_recovery_covers_member_workspaces() {
  $f = wws_app_db([1 => 'active', 2 => 'active']);
  $GLOBALS['MKT_LOG'] = [];
  try {
    $o = job_add('mydata_pdf', ['file_id' => 1]); mkt_db()->exec("UPDATE jobs SET status = 'running' WHERE id = $o");
    mkt_ws_use(1); $m = job_add('kb_refresh', []); mkt_db()->exec("UPDATE jobs SET status = 'running' WHERE id = $m");
    mkt_ws_use(0);
    if (!is_dir(mkt_ws_dir())) mkdir(mkt_ws_dir(), 0700, true); if (!is_dir(mkt_ws_dir() . '/w2.sqlite')) mkdir(mkt_ws_dir() . '/w2.sqlite'); // ws2 cannot open: logged, skipped
    assert_eq(2, mkt_worker_recover_all());
    assert_eq(0, mkt_ws_current());
    $r = mkt_db()->query("SELECT status, tries, error FROM jobs WHERE id = $o")->fetch();
    assert_eq(['queued', 1, 'worker restarted while the job was running'], [$r['status'], (int)$r['tries'], $r['error']]);
    mkt_ws_use(1);
    $r = mkt_db()->query("SELECT status, tries, error FROM jobs WHERE id = $m")->fetch();
    assert_eq(['queued', 1, 'worker restarted while the job was running'], [$r['status'], (int)$r['tries'], $r['error']]);
    mkt_ws_use(0);
    assert_true(count(array_filter($GLOBALS['MKT_LOG'], fn($l) => str_contains($l, 'workspace 2'))) > 0, 'broken ws logged');
  } finally { wws_done($f); }
}

function test_owner_status_alive_while_member_job_runs() {
  $f = wws_app_db([1 => 'active']);
  $GLOBALS['MKT_LOG'] = [];
  $GLOBALS['TS_NOW'] = 1_799_958_600; // 02:00 IST: the daily insights schedule (from 04:00) stays quiet
  $seen = [];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use (&$seen) {
    $GLOBALS['TS_NOW'] += 300; // a long crawl: the owner heartbeat alone would be stale (> MKT_WORKER_ALIVE_SECS)
    $w = mkt_ws_current(); mkt_ws_use(0); $seen[] = mkt_worker_status()['worker']; mkt_ws_use($w);
    return ['changed' => 0, 'total' => 0, 'skipped' => 0];
  };
  try {
    mkt_setting_set('worker_heartbeat', (string)now());
    mkt_ws_use(1); job_add('kb_refresh', []); mkt_ws_use(0);
    assert_eq(1, mkt_worker_round());
    assert_eq(1, count($seen));
    assert_true($seen[0]['alive'], 'owner sees the worker alive');
    assert_eq('member_job', $seen[0]['current']['kind']);
    assert_eq('', (string)mkt_setting('worker_current', ''), 'marker cleared after the member job');
    assert_eq(now(), (int)mkt_setting('worker_heartbeat', '0'), 'owner heartbeat beaten after the member job');
  } finally { unset($GLOBALS['TS_NOW']); wws_done($f); }
}

function test_member_kb_refresh_dispatches_kb_refresh_ws_only() {
  $f = wws_app_db([1 => 'active']);
  $calls = wws_fake();
  try {
    mkt_ws_use(1); job_add('kb_refresh', []); mkt_ws_use(0);
    assert_eq(1, mkt_worker_round());
    assert_eq([['kb_refresh_ws', 1]], $calls->getArrayCopy());
    foreach ($calls as [$fn, $w]) if ($w > 0) assert_true(!in_array($fn, ['kb_refresh', 'kb_from_app'], true), "$fn called for ws$w");
    mkt_ws_use(1);
    assert_eq('done', mkt_db()->query("SELECT status FROM jobs WHERE kind = 'kb_refresh'")->fetchColumn());
  } finally { wws_done($f); }
}

// ---------- M4 Task 4: the member pipeline runs on credits ----------
// e2e_setup + member A (a@acme.example, verified) with workspace "Acme Tools" and the trial grant. Leaves workspace 0 selected.
function mwp_setup(): array {
  e2e_setup();
  $m = mkt_test_member('a@acme.example'); $w = mkt_ws_create($m['id'], 'Acme Tools');
  mkt_credit_tick($m['id']);
  mkt_ws_use($w); mkt_setting_set('brand_name', 'Acme Tools'); mkt_ws_use(0);
  $GLOBALS['TS_MAIL_FAKE'] = [];
  return [$m, $w];
}
// Claims and runs jobs of the current workspace until none is due. Returns [kind, ok] per job.
function mwp_run(): array {
  $out = [];
  for ($i = 0; $i < 100 && ($j = job_claim()); $i++) $out[] = [$j['kind'], mkt_run_job($j)];
  return $out;
}

function test_member_command_end_to_end() {
  [$m, $w] = mwp_setup();
  try {
    e2e_fake_ai(['brief' => plan_brief(), 'campaign' => ['pieces' => [plan_piece('ig_post'), plan_piece('fb_post')]]]);
    $r = mkt_route_mail(rt_mail(['subject' => 'Diwali campaign', 'text' => 'Make a Diwali campaign on Instagram and Facebook']));
    assert_eq($w, $r['ws']); assert_eq('command', $r['kind']);
    mkt_ws_use($w);
    $ran = mwp_run();
    assert_eq([['make_brief', true], ['render_piece', true], ['render_piece', true], ['send_approval', true]], $ran);
    $cid = (int)mkt_db()->query('SELECT id FROM campaigns')->fetchColumn();
    assert_true($cid > 0, 'ws1 campaign');
    assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE campaign_id = $cid AND n = 1")->fetchColumn());
    $appr = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($x) => str_contains($x[1], 'Content Ready for Approval')));
    assert_eq(1, count($appr), 'one approval mail');
    assert_eq('a@acme.example', $appr[0][0]);
    assert_true(str_contains($appr[0][1], "[MA$w-{$cid}v1]"), $appr[0][1]);
    $sp = db()->query("SELECT ref, usage FROM credit_ledger WHERE user_id = {$m['id']} AND kind = 'spend' AND usage IS NOT NULL")->fetchAll();
    assert_true(count($sp) > 0, 'spend rows with usage');
    foreach ($sp as $row) assert_true(str_starts_with($row['ref'], "job:w$w:"), $row['ref']);
    mkt_ws_use(0);
    assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM campaigns')->fetchColumn(), 'ws0 has no campaign');
  } finally { e2e_cleanup(); mkt_ws_use(0); }
}

function test_member_notify_fail_still_refused() { // M2-M4 name: test_member_publish_still_refused (publish opened in M5)
  $f = wws_app_db([1 => 'active']);
  $calls = wws_fake();
  try {
    mkt_ws_use(1); $id = job_add('notify_fail', ['job_id' => 1]); mkt_ws_use(0);
    mkt_worker_round();
    assert_eq(0, count($calls), 'dispatch never called');
    mkt_ws_use(1);
    $r = mkt_db()->query("SELECT status, error FROM jobs WHERE id = $id")->fetch();
    assert_eq('failed', $r['status']);
    assert_eq('not available for member workspaces yet', $r['error']);
    foreach (['kb_refresh', 'mydata_pdf', 'make_brief', 'render_piece', 'send_approval', 'reply', 'revise', 'publish', 'social_import', 'insights'] as $k) assert_true(mkt_member_job_allowed(['kind' => $k]), $k);
    foreach (['notify_fail'] as $k) assert_true(!mkt_member_job_allowed(['kind' => $k]), $k);
    $GLOBALS['MKT_MEMBER_KINDS_TEST'] = ['notify_fail'];
    assert_true(!mkt_member_job_allowed(['kind' => 'notify_fail']), 'no test hook any more');
    unset($GLOBALS['MKT_MEMBER_KINDS_TEST']);
  } finally { wws_done($f); }
}
