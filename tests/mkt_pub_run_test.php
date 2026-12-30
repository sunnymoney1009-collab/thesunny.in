<?php
// publish job (Task 7): pub_run state mapping, summary / now-posted / reconnect mails, dispatcher and worker sweep.
// Publishers are faked through MKT_DISPATCH_FAKE (pub_run calls them with mkt_call).
require_once __DIR__ . '/../worker/lib/dispatch.php';
require_once __DIR__ . '/../worker/lib/pub_run.php';

// Approved campaign with the given piece formats; returns [campaign id, [pub ids in order]].
function pr_setup(array $formats = ['ig_post', 'yt_short'], bool $connect = true): array {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  $GLOBALS['TS_MAIL_FAKE'] = []; $GLOBALS['MKT_LOG'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com');
  if ($connect) { mkt_conn_set('meta', ['page_id' => '1', 'ig_id' => 'IG1'], 'Page'); mkt_conn_set('google', ['channel_id' => 'UC1'], 'Chan'); }
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, media_key, created_at) VALUES ('Diwali GST', 'draft', 1, 'abcdefgh1234', 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')");
  $vid = (int)$db->lastInsertId();
  foreach ($formats as $f) $db->exec("INSERT INTO pieces (version_id, format, caption, files_json) VALUES ($vid, '$f', 'Cap $f', '{\"image\":\"$f.png\"}')");
  assert_eq(true, act_do(act_issue($vid)['approve'])['ok']);
  return [$cid, array_map('intval', $db->query("SELECT id FROM publications WHERE campaign_id = $cid ORDER BY id")->fetchAll(PDO::FETCH_COLUMN))];
}
// fake publishers: $by maps function name => callable(row) | Throwable
function pr_fake(array $by): void {
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($by) {
    $r = $by[$fn] ?? null;
    if ($r instanceof Throwable) throw $r;
    return is_callable($r) ? $r(...$args) : $r;
  };
}
function pr_ok(string $id): array { return ['remote_id' => $id, 'permalink' => "https://example.com/p/$id", 'note' => '']; }
function pr_done(): void { unset($GLOBALS['MKT_DISPATCH_FAKE'], $GLOBALS['MKT_LOG']); }
// 'summary' = the publish summary mails only (Posted / Partly posted / Not posted); anything else is a plain substring of the subject
function pr_mails(string $needle = ''): array {
  return array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => $needle === 'summary' ? (bool)preg_match('~^AI Marketing Agent – (Posted|Partly posted|Not posted): ~u', $m[1]) : str_contains($m[1], $needle)));
}
function pr_st(int $id): array { return mkt_row('SELECT * FROM publications WHERE id = ?', [$id]); }

function test_pub_run_posts_and_sends_one_summary() {
  [$cid, $ids] = pr_setup();
  pr_fake(['meta_publish' => pr_ok('ig1'), 'yt_publish' => ['remote_id' => 'yt1', 'permalink' => 'https://youtu.be/yt1', 'note' => 'YouTube kept this video private until the app audit passes']]);
  try {
    pub_run($ids[0]);
    assert_eq(0, count(pr_mails('summary'))); // yt row still queued
    pub_run($ids[1]);
    $m = pr_mails('summary');
    assert_eq(1, count($m));
    assert_true(str_contains($m[0][1], "[MA-{$cid}v1]"), 'tag');
    assert_true(str_contains($m[0][2], 'https://example.com/p/ig1') && str_contains($m[0][2], 'https://youtu.be/yt1'), 'both permalinks');
    assert_true(str_contains($m[0][2], 'kept this video private'), 'private note shown');
    assert_true($m[0][4] !== '' && str_contains($m[0][4], 'youtu.be/yt1'), 'html part');
    assert_eq('posted', pr_st($ids[0])['status']);
    assert_true(mkt_conn('meta')['last_ok'] > 0, 'conn noted');
    pub_run($ids[0]); // a duplicate job does nothing and sends nothing more
    assert_eq(1, count(pr_mails('summary'))); assert_eq(0, count(pr_mails('Now posted')));
  } finally { pr_done(); }
}
function test_pub_run_not_connected_skips() {
  [, $ids] = pr_setup(['ig_post'], false);
  $called = 0; pr_fake(['meta_publish' => function () use (&$called) { $called++; return pr_ok('x'); }]);
  try {
    pub_run($ids[0]);
    $r = pr_st($ids[0]);
    assert_eq('skipped', $r['status']); assert_eq('not connected', $r['note']); assert_eq(0, $called);
    assert_eq(1, count(pr_mails('summary'))); // final -> summary
  } finally { pr_done(); }
}
function test_pub_run_auth_error_sends_one_reconnect_mail_per_day() {
  [, $ids] = pr_setup(['ig_post', 'fb_post']);
  pr_fake(['meta_publish' => new PubAuthError('Token expired access_token=SECRET123abcdefghijklmnop')]);
  try {
    pub_run($ids[0]); pub_run($ids[1]);
    assert_eq('failed', pr_st($ids[0])['status']); assert_eq('failed', pr_st($ids[1])['status']);
    $m = pr_mails('reconnect');
    assert_eq(1, count($m));
    assert_eq('AI Marketing Agent – reconnect Facebook/Instagram in Settings', $m[0][1]);
    assert_true(!str_contains($m[0][2], 'SECRET123'), 'no token in mail');
    assert_true(mkt_conn('meta')['last_error'] !== '', 'conn error noted');
    $GLOBALS['TS_NOW'] += 86400; // next IST day, same failure
    pub_retry($ids[0]); pub_run($ids[0]);
    assert_eq(2, count(pr_mails('reconnect')));
  } finally { pr_done(); }
}
function test_pub_run_unsupported_becomes_by_hand_and_summary_lists_it() {
  [, $ids] = pr_setup(['ig_reel', 'banner']); // banner is by_hand from the start
  pr_fake(['meta_publish' => new PubUnsupported('Reels are not available in dev mode')]);
  try {
    pub_run($ids[0]);
    $r = pr_st($ids[0]);
    assert_eq('by_hand', $r['status']); assert_true(str_contains($r['note'], 'dev mode'), 'reason');
    $m = pr_mails('summary');
    assert_eq(1, count($m));
    assert_true(str_contains($m[0][2], 'Post by hand:') && str_contains($m[0][2], 'https://thesunny.in/mkt-media/abcdefgh1234/banner.png'), 'by hand download link');
    assert_true(str_contains($m[0][2], 'Reels are not available'), 'reason in mail');
  } finally { pr_done(); }
}
function test_pub_run_late_success_after_retry_sends_now_posted() {
  [, $ids] = pr_setup(['ig_post', 'fb_post']);
  pr_fake(['meta_publish' => fn($row) => (int)$row['id'] === $GLOBALS['pr_bad'] ? throw new PubAuthError('expired') : pr_ok('ok' . $row['id'])]);
  $GLOBALS['pr_bad'] = $ids[1];
  try {
    pub_run($ids[0]); pub_run($ids[1]);
    assert_eq(1, count(pr_mails('summary')));
    assert_eq(0, count(pr_mails('Now posted')));
    $GLOBALS['pr_bad'] = 0;
    pub_retry($ids[1]); pub_run($ids[1]);
    assert_eq('posted', pr_st($ids[1])['status']);
    assert_eq(1, count(pr_mails('Now posted')));
    assert_eq(1, count(pr_mails('summary'))); // the summary is not sent twice
    pub_run($ids[1]); // duplicate job
    assert_eq(1, count(pr_mails('Now posted')));
  } finally { pr_done(); }
}
function test_pub_run_rate_limit_requeues_without_a_try_and_unknown_error_counts() {
  [, $ids] = pr_setup(['ig_post', 'fb_post']);
  pr_fake(['meta_publish' => fn($row) => (int)$row['id'] === $GLOBALS['pr_bad'] ? throw new PubRateLimit('slow down', 7200) : throw new RuntimeException('boom')]);
  $GLOBALS['pr_bad'] = $ids[0];
  try {
    pub_run($ids[0]); pub_run($ids[1]);
    $a = pr_st($ids[0]); $b = pr_st($ids[1]);
    assert_eq('queued', $a['status']); assert_eq(0, (int)$a['tries']);
    assert_eq('queued', $b['status']); assert_eq(1, (int)$b['tries']);
    assert_eq(0, count(pr_mails('summary')) + count(pr_mails('reconnect')));
    $run = (int)mkt_db()->query("SELECT run_at FROM jobs WHERE payload_json LIKE '%\"pub_id\":{$ids[0]}%' ORDER BY id DESC LIMIT 1")->fetchColumn();
    assert_eq($GLOBALS['TS_NOW'] + 7200, $run);
  } finally { pr_done(); }
}
function test_pub_run_uncertain_is_failed_never_requeued() {
  [, $ids] = pr_setup(['yt_short']);
  pr_fake(['yt_publish' => new PubUncertain('timeout talking to Google token=ya29.ABCDEFGHIJKLMNOPQRSTUVWX')]);
  try {
    $before = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn();
    pub_run($ids[0]);
    $r = pr_st($ids[0]);
    assert_eq('failed', $r['status']); assert_eq(0, (int)$r['tries']);
    assert_true(str_starts_with($r['note'], 'May have posted: check the account, then Retry'), 'note');
    assert_true(!str_contains($r['note'] . $r['error'], 'ya29.ABCDEFGH'), 'redacted');
    assert_eq($before, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn());
    $m = pr_mails('summary');
    assert_true(str_contains($m[0][2], 'Check before Retry') && str_contains($m[0][2], 'May have posted'), 'summary says check first');
    assert_eq(0, count(pr_mails('reconnect')));
  } finally { pr_done(); }
}
function test_pub_run_media_exception_fails_without_try() {
  [, $ids] = pr_setup(['ig_post']);
  pr_fake(['meta_publish' => new MediaException('Image is too small for Instagram')]);
  try {
    pub_run($ids[0]);
    $r = pr_st($ids[0]);
    assert_eq('failed', $r['status']); assert_eq(0, (int)$r['tries']); assert_eq('Image is too small for Instagram', $r['note']);
  } finally { pr_done(); }
}
function test_pub_run_summary_never_leaks_container_id() {
  [, $ids] = pr_setup(['ig_post']);
  mkt_db()->exec("UPDATE publications SET container_id = 'CONTAINER-98765' WHERE id = {$ids[0]}");
  pr_fake(['meta_publish' => pr_ok('ig9')]);
  try {
    pub_run($ids[0]);
    $m = pr_mails('summary');
    assert_eq(1, count($m));
    assert_true(!str_contains(json_encode($m), 'CONTAINER-98765'), 'container id in mail');
  } finally { pr_done(); }
}
function test_pub_sweep_reaps_stale_row_and_sends_summary() {
  [$cid, $ids] = pr_setup(['ig_post', 'fb_post']);
  pr_fake(['meta_publish' => pr_ok('a')]);
  try {
    pub_run($ids[0]);
    pub_claim($ids[1]); // worker crashes while posting
    mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 2000) . " WHERE id = {$ids[1]}");
    assert_eq(0, count(pr_mails('summary')));
    assert_eq(1, pub_sweep());
    assert_eq('failed', pr_st($ids[1])['status']);
    $m = pr_mails('summary');
    assert_eq(1, count($m));
    assert_true(str_contains($m[0][2], 'Interrupted while posting'), 'reason shown');
    assert_eq(0, pub_sweep()); assert_eq(1, count(pr_mails('summary')));
  } finally { pr_done(); }
}
function test_publish_job_kind_dispatches() {
  $calls = [];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use (&$calls) { $calls[] = [$fn, $args]; return null; };
  try {
    mkt_dispatch(['kind' => 'publish', 'payload' => ['pub_id' => 42]]);
    assert_eq([['pub_run', [42]]], $calls);
    $threw = false;
    try { mkt_dispatch(['kind' => 'publish', 'payload' => []]); } catch (InvalidArgumentException $e) { $threw = true; }
    assert_true($threw, 'needs pub_id');
  } finally { unset($GLOBALS['MKT_DISPATCH_FAKE']); }
}
function test_publish_job_ends_done_even_when_the_row_fails() {
  [, $ids] = pr_setup(['ig_post']);
  pr_fake(['meta_publish' => new RuntimeException('boom')]);
  try {
    $jid = (int)mkt_db()->query("SELECT id FROM jobs WHERE kind = 'publish' ORDER BY id LIMIT 1")->fetchColumn();
    assert_eq(true, mkt_run_job(job_claim()));
    assert_eq('done', mkt_db()->query("SELECT status FROM jobs WHERE id = $jid")->fetchColumn());
    assert_eq('queued', pr_st($ids[0])['status']); // row retry queued its own job
  } finally { pr_done(); }
}
function test_unknown_job_still_throws() {
  $threw = false;
  try { mkt_dispatch(['kind' => 'no_such_job', 'payload' => []]); } catch (InvalidArgumentException $e) { $threw = true; }
  assert_true($threw, 'unknown job type throws');
}

function test_pub_run_restart_never_posts_twice() {
  [, $ids] = pr_setup(['ig_post']);
  $calls = 0; pr_fake(['meta_publish' => function () use (&$calls) { $calls++; return pr_ok('x'); }]);
  try {
    $jid = (int)mkt_db()->query("SELECT id FROM jobs WHERE kind = 'publish' ORDER BY id LIMIT 1")->fetchColumn();
    $job = job_claim(); assert_eq($jid, (int)$job['id']);
    pub_claim($ids[0]); // worker dies mid-publish: job running, row posting
    mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 2000) . " WHERE id = {$ids[0]}");
    assert_eq(1, mkt_jobs_recover());
    assert_eq('done', mkt_db()->query("SELECT status FROM jobs WHERE id = $jid")->fetchColumn()); // not re-queued
    pub_sweep();
    pub_run($ids[0]); // even a stray job for this row
    mkt_db()->exec("INSERT INTO jobs (kind, payload_json, status, tries, run_at, created_at, updated_at) VALUES ('publish', '{\"pub_id\":{$ids[0]}}', 'queued', 0, 1, 1, 1)");
    mkt_run_job(job_claim());
    assert_eq(0, $calls);
    $r = pr_st($ids[0]);
    assert_eq('failed', $r['status']); assert_true(str_starts_with($r['note'], 'Interrupted while posting'), 'note');
  } finally { pr_done(); }
}
function test_pub_run_record_failure_after_post_never_requeues() {
  [, $ids] = pr_setup(['ig_post']);
  $calls = 0; pr_fake(['meta_publish' => function () use (&$calls) { $calls++; return pr_ok('x'); }]);
  mkt_db()->exec("CREATE TRIGGER pr_boom BEFORE UPDATE ON publications WHEN NEW.status = 'posted' BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
  try {
    $before = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn();
    pub_run($ids[0]);
    $r = pr_st($ids[0]);
    assert_eq(1, $calls); assert_eq('failed', $r['status']);
    assert_true(str_starts_with($r['note'], MKT_PUB_SAVED_FAIL) && str_contains($r['note'], 'https://example.com/p/x') && !str_contains($r['note'], 'May have posted'), 'note');
    $m = pr_mails('summary');
    assert_true(str_contains($m[0][2], 'do not Retry') && !str_contains($m[0][2], 'Check before Retry'), 'summary wording');
    assert_eq($before, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn());
  } finally { mkt_db()->exec('DROP TRIGGER IF EXISTS pr_boom'); pr_done(); }
}
function test_pub_run_never_throws() {
  [, $ids] = pr_setup(['ig_post']);
  pr_fake(['meta_publish' => pr_ok('x')]);
  mkt_db()->exec("CREATE TRIGGER pr_boom2 BEFORE UPDATE ON publications WHEN NEW.status = 'posting' BEGIN SELECT RAISE(ABORT, 'locked'); END");
  try {
    $before = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn();
    pub_run($ids[0]);
    assert_eq('queued', pr_st($ids[0])['status']);
    assert_eq($before + 1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn());
    assert_eq($GLOBALS['TS_NOW'] + 60, (int)mkt_db()->query("SELECT run_at FROM jobs WHERE kind = 'publish' ORDER BY id DESC LIMIT 1")->fetchColumn());
  }
  finally { mkt_db()->exec('DROP TRIGGER IF EXISTS pr_boom2'); pr_done(); }
}
function test_pub_sweep_summary_retry_is_hourly() {
  [$cid, $ids] = pr_setup(['ig_post']);
  mkt_setting_set('owner_emails', '');
  pr_fake(['meta_publish' => pr_ok('a')]);
  try {
    pub_run($ids[0]); // summary cannot be sent
    $ev = fn() => (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'publish_summary_fail'")->fetchColumn();
    $n = $ev();
    pub_sweep(true); $n1 = $ev(); assert_eq($n + 1, $n1);
    pub_sweep(true); assert_eq($n1, $ev());
    $GLOBALS['TS_NOW'] += 3601; pub_sweep(true); assert_eq($n1 + 1, $ev());
  } finally { pr_done(); }
}

// ---------- final review fixes: orphan sweep, not-connected retry, Instagram not linked ----------
function pr_jobs_for(int $pub): int {
  return (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish' AND status IN ('queued','running') AND json_extract(payload_json, '$.pub_id') = $pub")->fetchColumn();
}
function test_pub_sweep_orphan_queued_row_gets_exactly_one_job() {
  [, $ids] = pr_setup(['ig_post', 'fb_post', 'yt_short', 'ig_reel']);
  [$orphan, $armed, $posting, $failed] = $ids;
  mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE kind = 'publish' AND json_extract(payload_json, '$.pub_id') = $orphan"); // the job was lost
  mkt_db()->exec("UPDATE publications SET status = 'posting' WHERE id = $posting");
  mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE json_extract(payload_json, '$.pub_id') = $posting");
  mkt_db()->exec("UPDATE publications SET status = 'failed' WHERE id = $failed");
  mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE json_extract(payload_json, '$.pub_id') = $failed");
  $before = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn();
  pub_sweep(true);
  assert_eq(1, pr_jobs_for($orphan));
  assert_eq(1, pr_jobs_for($armed), 'a queued row that already has a job gets none');
  assert_eq(0, pr_jobs_for($posting)); assert_eq(0, pr_jobs_for($failed));
  assert_eq($before + 1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn());
  pub_sweep(true);
  assert_eq(1, pr_jobs_for($orphan), 'second sweep adds nothing');
  // a running job also counts as armed
  mkt_db()->exec("UPDATE publications SET status = 'queued' WHERE id = $failed");
  mkt_db()->exec("INSERT INTO jobs (kind, payload_json, status, tries, run_at, created_at, updated_at) VALUES ('publish', '{\"pub_id\":$failed}', 'running', 0, 1, 1, 1)");
  pub_sweep(true); assert_eq(1, pr_jobs_for($failed));
  pr_done();
}
function test_pub_sweep_orphans_skips_posted_and_failed_rows_and_only_runs_when_due() {
  [, $ids] = pr_setup(['ig_post', 'fb_post']);
  foreach ($ids as $i) mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE json_extract(payload_json, '$.pub_id') = $i");
  mkt_db()->exec("UPDATE publications SET status = 'posted' WHERE id = {$ids[0]}");
  mkt_db()->exec("UPDATE publications SET status = 'failed' WHERE id = {$ids[1]}");
  pub_sweep(true);
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish' AND status = 'queued'")->fetchColumn());
  mkt_db()->exec("UPDATE publications SET status = 'queued' WHERE id = {$ids[1]}");
  pub_sweep(false); assert_eq(0, pr_jobs_for($ids[1]), 'not due: the sweep does not look');
  pub_sweep(true); assert_eq(1, pr_jobs_for($ids[1]));
  pr_done();
}
function test_recover_closes_publish_job_and_the_sweep_rearms_a_queued_row() {
  [, $ids] = pr_setup(['ig_post']);
  $jid = (int)mkt_db()->query("SELECT id FROM jobs WHERE kind = 'publish' ORDER BY id LIMIT 1")->fetchColumn();
  job_claim(); // worker dies after job_claim, before the row claim
  assert_eq(1, mkt_jobs_recover());
  $j = mkt_db()->query("SELECT status, tries FROM jobs WHERE id = $jid")->fetch();
  assert_eq(['done', 0], [$j['status'], (int)$j['tries']], 'closed without consuming a try');
  assert_eq(0, pr_jobs_for($ids[0]));
  pub_sweep(true); // worker start
  assert_eq(1, pr_jobs_for($ids[0]));
  $job = job_claim(); assert_eq($ids[0], (int)$job['payload']['pub_id']);
  pr_fake(['meta_publish' => pr_ok('ig1')]);
  pub_run($ids[0]);
  assert_eq('posted', pr_st($ids[0])['status']);
  pr_done();
}
function test_pub_run_claim_and_requeue_both_failing_is_healed_by_the_sweep() {
  [, $ids] = pr_setup(['ig_post']);
  $jid = (int)mkt_db()->query("SELECT id FROM jobs WHERE kind = 'publish' ORDER BY id LIMIT 1")->fetchColumn();
  mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE id = $jid");
  mkt_db()->exec("CREATE TRIGGER pr_boom3 BEFORE UPDATE ON publications WHEN NEW.status = 'posting' BEGIN SELECT RAISE(ABORT, 'locked'); END");
  mkt_db()->exec('ALTER TABLE jobs RENAME TO jobs_gone');
  try { pub_run($ids[0]); } finally { mkt_db()->exec('ALTER TABLE jobs_gone RENAME TO jobs'); mkt_db()->exec('DROP TRIGGER IF EXISTS pr_boom3'); }
  assert_eq('queued', pr_st($ids[0])['status']); assert_eq(0, pr_jobs_for($ids[0]));
  pub_sweep(true); assert_eq(1, pr_jobs_for($ids[0]));
  pr_done();
}
function test_pub_run_not_connected_row_is_retryable_after_connecting() {
  [, $ids] = pr_setup(['yt_short'], false);
  $calls = 0; pr_fake(['yt_publish' => function () use (&$calls) { $calls++; return pr_ok('yt9'); }]);
  mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE kind = 'publish'");
  pub_run($ids[0]);
  $r = pr_st($ids[0]);
  assert_eq(['skipped', MKT_PUB_NOT_CONNECTED], [$r['status'], $r['note']]); assert_eq(0, $calls);
  mkt_conn_set('google', ['channel_id' => 'UC1'], 'Chan');
  assert_eq(true, pub_retry($ids[0])['ok']);
  assert_eq('queued', pr_st($ids[0])['status']); assert_eq(1, pr_jobs_for($ids[0]));
  pub_run($ids[0]);
  assert_eq(['posted', 1], [pr_st($ids[0])['status'], $calls]);
  pr_done();
}
function test_pub_retry_of_a_skipped_row_for_another_reason_is_refused() {
  [$cid, $ids] = pr_setup(['ig_post']);
  mkt_db()->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid"); // a newer version exists
  pr_fake(['meta_publish' => pr_ok('x')]);
  pub_run($ids[0]);
  $r = pr_st($ids[0]);
  assert_eq(['skipped', 'version not current'], [$r['status'], $r['note']]);
  $jobs = (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn();
  assert_eq(false, pub_retry($ids[0])['ok']);
  assert_eq('skipped', pr_st($ids[0])['status']);
  assert_eq($jobs, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn());
  pr_done();
}
function test_pub_retry_not_connected_still_rechecks_version_at_claim() {
  [$cid, $ids] = pr_setup(['fb_post'], false);
  pr_fake(['meta_publish' => pr_ok('x')]);
  pub_run($ids[0]);
  assert_eq('not connected', pr_st($ids[0])['note']);
  mkt_conn_set('meta', ['page_id' => '1', 'ig_id' => 'IG1'], 'Page');
  assert_eq(true, pub_retry($ids[0])['ok']);
  mkt_db()->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid"); // a new version is made before the worker runs
  pub_run($ids[0]);
  $r = pr_st($ids[0]);
  assert_eq(['skipped', 'version not current'], [$r['status'], $r['note']]);
  pr_done();
}
function test_pub_run_instagram_without_ig_account_is_skipped_and_retryable() {
  [, $ids] = pr_setup(['ig_post', 'fb_post']);
  mkt_conn_set('meta', ['page_id' => '1'], 'Page'); // Meta connected, no Instagram business account
  $calls = []; pr_fake(['meta_publish' => function ($row) use (&$calls) { $calls[] = $row['target']; return pr_ok('m' . count($calls)); }]);
  pub_run($ids[0]); pub_run($ids[1]);
  $r = pr_st($ids[0]);
  assert_eq(['skipped', MKT_PUB_NOT_CONNECTED . ' (Instagram)'], [$r['status'], $r['note']]);
  assert_eq(['fb_photo'], $calls, 'Facebook still posts');
  assert_eq('posted', pr_st($ids[1])['status']);
  mkt_conn_set('meta', ['page_id' => '1', 'ig_id' => 'IG1'], 'Page'); // Instagram linked
  assert_eq(true, pub_retry($ids[0])['ok']);
  pub_run($ids[0]);
  assert_eq('posted', pr_st($ids[0])['status']); assert_eq(['fb_photo', 'ig_image'], $calls);
  pr_done();
}

function test_summary_labels_interrupted_rows_and_words_the_subject_from_the_counts() {
  // some posted, some failed (one interrupted): "Partly posted" and "Check before Retry"
  [, $ids] = pr_setup(['ig_post', 'fb_post', 'yt_short']);
  mkt_db()->exec("UPDATE publications SET status = 'posted', permalink = 'https://example.com/p/1' WHERE id = {$ids[0]}");
  mkt_db()->exec("UPDATE publications SET status = 'failed', note = '" . MKT_PUB_INTERRUPTED . "' WHERE id = {$ids[1]}");
  mkt_db()->exec("UPDATE publications SET status = 'failed', note = '" . MKT_PUB_MAYBE . ": timeout' WHERE id = {$ids[2]}");
  pub_after((int)mkt_db()->query('SELECT campaign_id FROM publications LIMIT 1')->fetchColumn(), $ids[0], true);
  $m = pr_mails('summary');
  assert_eq(1, count($m));
  assert_true(str_starts_with($m[0][1], 'AI Marketing Agent – Partly posted: Diwali GST [MA-'), $m[0][1]);
  assert_eq(2, substr_count($m[0][2], 'Check before Retry'));
  assert_true(!str_contains($m[0][2], ': Failed'), 'no plain Failed label for an interrupted row');
  pr_done();
}
function test_summary_subject_posted_partly_not_posted() {
  $subject = function (array $statuses) {
    reset_test_state();
    [$cid, $ids] = pr_setup(array_fill(0, count($statuses), 'ig_post'));
    foreach ($statuses as $i => $s) mkt_db()->exec("UPDATE publications SET status = '$s' WHERE id = {$ids[$i]}");
    send_publish_summary($cid);
    $m = pr_mails('summary'); pr_done();
    return preg_replace('~ \[MA-.*$~', '', $m[0][1]);
  };
  assert_eq('AI Marketing Agent – Posted: Diwali GST', $subject(['posted', 'by_hand']));
  assert_eq('AI Marketing Agent – Partly posted: Diwali GST', $subject(['posted', 'failed']));
  assert_eq('AI Marketing Agent – Not posted: Diwali GST', $subject(['failed', 'skipped']));
  assert_eq('AI Marketing Agent – Not posted: Diwali GST', $subject(['by_hand', 'failed']));
}
