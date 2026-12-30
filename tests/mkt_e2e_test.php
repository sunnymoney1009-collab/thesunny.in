<?php
// End to end: owner mail -> brief -> plan -> render -> approval mail -> request changes -> v2 -> approve.
// Only the AI (MKT_AI_FAKE) and external commands (MKT_RUN_FAKE) are faked; every job runs through the real dispatcher.
require_once __DIR__ . '/../worker/lib/dispatch.php';
require_once __DIR__ . '/../worker/lib/render.php';

// json tasks answer from $json (value or fn(args)); image / voice give small real files. Records [kind, args].
function e2e_fake_ai(array $json, ?array &$calls = null): void {
  $calls = [];
  $GLOBALS['MKT_AI_FAKE'] = function (string $kind, array $args) use ($json, &$calls) {
    $calls[] = [$kind, $args];
    if ($kind === 'image') return ['bytes' => render_png(64, 64), 'provider' => 'fake', 'model' => 'fake-i', 'usd' => 0.0];
    if ($kind === 'voice') return ['bytes' => 'WAVDATA', 'ext' => 'wav', 'provider' => 'fake', 'model' => 'fake-v', 'usd' => 0.0];
    $d = $json[$args['task']] ?? null;
    if ($d === null) throw new RuntimeException('unexpected AI task ' . $args['task']);
    return ['data' => is_callable($d) ? $d($args) : $d, 'provider' => 'fake', 'model' => 'fake', 'in' => 0, 'out' => 0, 'usd' => 0.0];
  };
}
function e2e_setup(): void {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  $GLOBALS['TS_MAIL_FAKE'] = []; $GLOBALS['MKT_LOG'] = [];
  $media = $GLOBALS['TS_UPL_ROOT'] . '/media'; mkdir($media, 0700, true); putenv("TS_MKT_MEDIA=$media");
  mkt_setting_set('owner_emails', 'owner@example.com');
  render_fake_run($run);
}
function e2e_cleanup(): void { unset($GLOBALS['MKT_AI_FAKE'], $GLOBALS['MKT_RUN_FAKE'], $GLOBALS['MKT_LOG']); }
// Runs queued jobs until none is due; every job must end done. Returns the job kinds in run order.
function e2e_run_jobs(): array {
  $kinds = [];
  for ($i = 0; $i < 100 && ($j = job_claim()); $i++) {
    $kinds[] = $j['kind'];
    $ok = mkt_run_job($j);
    if (!$ok) throw new Exception("job {$j['kind']} failed: " . mkt_db()->query('SELECT error FROM jobs WHERE id = ' . (int)$j['id'])->fetchColumn());
  }
  return $kinds;
}
// Approval mails sent so far, as [subject, [approve, changes, reject] tokens].
function e2e_approvals(): array {
  $out = [];
  foreach ($GLOBALS['TS_MAIL_FAKE'] as $m) {
    if (!str_contains($m[1], 'Content Ready for Approval')) continue;
    preg_match_all('#act\.html\?t=([A-Za-z0-9_-]{43})#', $m[4], $t);
    $out[] = [$m[1], array_values(array_unique($t[1]))];
  }
  return $out;
}
function e2e_v1(): array {
  e2e_fake_ai(['brief' => plan_brief(), 'campaign' => ['pieces' => [plan_piece('ig_post'), plan_piece('fb_post', ['caption' => 'Long Facebook caption'])]]]);
  $r = mkt_ingest(mkt_test_mail(['subject' => 'Diwali campaign', 'text' => 'Make a GST Bill campaign for Diwali on Instagram and Facebook']));
  assert_eq('command', $r['kind']);
  assert_eq(['make_brief', 'render_piece', 'render_piece', 'send_approval'], e2e_run_jobs());
  $cid = (int)mkt_db()->query('SELECT id FROM campaigns')->fetchColumn();
  $v1 = (int)mkt_db()->query("SELECT id FROM versions WHERE campaign_id = $cid AND n = 1")->fetchColumn();
  assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $v1")->fetchColumn());
  $a = e2e_approvals();
  assert_eq(1, count($a)); assert_true(str_contains($a[0][0], "[MA-{$cid}v1]"), 'v1 mailed');
  assert_eq(3, count($a[0][1]));
  return [$cid, $v1, $a[0][1]];
}
function e2e_v2_revision_fake(string $caption): void {
  e2e_fake_ai(['revision' => function (array $args) use ($caption) {
    preg_match('/"index": (\d+),\s*"format": "fb_post"/', $args['prompt'], $m);
    return ['summary' => 'Shortened the Facebook caption', 'changes' => [['index' => (int)$m[1]] + plan_piece('fb_post', ['caption' => $caption])]];
  }]);
}

function test_e2e_request_changes_mails_v2_then_approve() {
  e2e_setup();
  try {
    [$cid, $v1, [, $changes]] = e2e_v1();
    $r = act_do($changes, 'Make the Facebook caption shorter');
    assert_eq(true, $r['ok']); assert_eq('done', $r['state']);
    e2e_v2_revision_fake('Short FB caption');
    assert_eq(['revise', 'render_piece', 'send_approval'], e2e_run_jobs());
    $notices = array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'Change not made'));
    assert_eq(0, count($notices), 'no "change not made" notice');
    $v2 = mkt_db()->query("SELECT * FROM versions WHERE campaign_id = $cid AND n = 2")->fetch();
    assert_true((bool)$v2, 'v2 exists');
    assert_eq('sent', $v2['status']);
    assert_eq(2, (int)mkt_db()->query("SELECT current_version FROM campaigns WHERE id = $cid")->fetchColumn());
    assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM pieces WHERE version_id = {$v2['id']} AND caption = 'Short FB caption'")->fetchColumn());
    $a = e2e_approvals();
    assert_eq(2, count($a)); assert_true(str_contains($a[1][0], "[MA-{$cid}v2]"), 'v2 mailed');
    $r = act_do($a[1][1][0]);
    assert_eq(true, $r['ok']); assert_eq('approve', $r['action']);
    assert_eq('approved', mkt_db()->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
    assert_eq('approved', mkt_db()->query("SELECT status FROM versions WHERE id = {$v2['id']}")->fetchColumn());
  } finally { e2e_cleanup(); }
}

function test_e2e_dashboard_regenerate_piece_mails_v2() {
  e2e_setup();
  try {
    [$cid, $v1] = e2e_v1();
    $fb = (int)mkt_db()->query("SELECT id FROM pieces WHERE version_id = $v1 AND format = 'fb_post'")->fetchColumn();
    $r = mkt_piece_regenerate(['piece_id' => $fb, 'note' => 'Shorter please']);
    assert_eq(true, $r['ok']);
    e2e_v2_revision_fake('Regenerated FB caption');
    assert_eq(['revise', 'render_piece', 'send_approval'], e2e_run_jobs());
    $v2 = (int)mkt_db()->query("SELECT id FROM versions WHERE campaign_id = $cid AND n = 2 AND status = 'sent'")->fetchColumn();
    assert_true($v2 > 0, 'v2 sent');
    assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM pieces WHERE version_id = $v2 AND caption = 'Regenerated FB caption'")->fetchColumn());
    assert_eq(2, count(e2e_approvals()));
    // the dashboard "Request changes" button takes the same path
    $r = mkt_decide($v2, 'changes', 'Change the Instagram hook');
    assert_eq(true, $r['ok']);
    e2e_fake_ai(['revision' => ['summary' => 'New hook', 'changes' => []]]);
    e2e_run_jobs();
    assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE campaign_id = $cid AND n = 3")->fetchColumn());
    assert_eq(3, count(e2e_approvals()));
  } finally { e2e_cleanup(); }
}
