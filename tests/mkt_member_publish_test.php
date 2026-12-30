<?php
// Member publishing (M5 Task 3): review flags at approve and at run time, posting to the member's own account, member
// sweeps and social import in the worker round, publish credit stops, pub-retry, member reconnect mail. No network.
require_once __DIR__ . '/../worker/lib/dispatch.php';
require_once __DIR__ . '/../worker/lib/pub_run.php';
require_once __DIR__ . '/mkt_member_connect_test.php';

// File-backed ws0 with the given review flags approved, plus member A (a@x.in) with a workspace and the trial grant.
function mpb_env(array $approved = []): array {
  $d = mpk_setup();
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata'); // a Tuesday
  mkt_setting_set('owner_emails', 'owner@example.com');
  foreach ($approved as $p) mkt_setting_set("mkt_{$p}_review", 'approved');
  $a = mcn_member('a@x.in');
  mkt_credit_tick($a['id']);
  $GLOBALS['TS_MAIL_FAKE'] = []; $GLOBALS['MKT_LOG'] = [];
  return [$d, $a];
}
function mpb_done(string $d): void { unset($GLOBALS['MKT_DISPATCH_FAKE'], $GLOBALS['MKT_LOG']); mpk_done($d); }
// Meta (page + Instagram) connected in workspace $w with the given page token.
function mpb_connect(int $w, string $tok = 'MEMBER-PAGE-TOKEN'): void {
  mkt_ws_use($w); mkt_conn_set('meta', ['page_id' => 'P1', 'ig_id' => 'IG1'], 'My Page'); mkt_secret_set('meta_page_token', $tok);
}
// Approved campaign in workspace $w (approved through act_do). Leaves $w selected. Returns [campaign id, [pub ids]].
function mpb_campaign(int $w, array $formats): array {
  mkt_ws_use($w);
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, media_key, created_at) VALUES ('Diwali GST', 'draft', 1, 'abcdefgh1234', 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')");
  $vid = (int)$db->lastInsertId();
  foreach ($formats as $f) $db->exec("INSERT INTO pieces (version_id, format, caption, files_json) VALUES ($vid, '$f', 'Cap $f', '{\"image\":\"$f.png\"}')");
  assert_eq(true, act_do(act_issue($vid)['approve'])['ok']);
  mkt_ws_use($w);
  return [$cid, array_map('intval', $db->query("SELECT id FROM publications WHERE campaign_id = $cid ORDER BY id")->fetchAll(PDO::FETCH_COLUMN))];
}
// Fakes the publishers (and social_import); every other mkt_call runs for real. $seen collects [fn, ws, page token].
function mpb_fake(ArrayObject $seen, $meta = null): void {
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($seen, $meta) {
    if ($fn === 'social_import') { $seen[] = [$fn, mkt_ws_current(), $args[0]]; return 0; }
    if ($fn !== 'meta_publish' && $fn !== 'yt_publish') return $fn(...$args);
    $seen[] = [$fn, mkt_ws_current(), mkt_secret_get('meta_page_token')];
    if ($meta instanceof Throwable) throw $meta;
    return ['remote_id' => 'r' . $args[0]['id'], 'permalink' => 'https://example.com/p/' . $args[0]['id'], 'note' => ''];
  };
}
function mpb_spent(int $uid): int { return -(int)db()->query("SELECT COALESCE(SUM(delta), 0) FROM credit_ledger WHERE user_id = $uid AND usage = 'publishing'")->fetchColumn(); }
function mpb_row(int $id): array { return mkt_row('SELECT * FROM publications WHERE id = ?', [$id]); }
function mpb_jobs(string $kind = 'publish'): int { return (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = '$kind'")->fetchColumn(); }
function mpb_summaries(): array {
  return array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => (bool)preg_match('~^AI Marketing Agent – (Posted|Partly posted|Not posted|Ready to post by hand): ~u', $m[1])));
}
// Claims and runs every due job of the current workspace through mkt_run_job. Returns [kind, ok] per job.
function mpb_run(): array {
  $out = [];
  for ($i = 0; $i < 20 && ($j = job_claim()); $i++) $out[] = [$j['kind'], mkt_run_job($j)];
  return $out;
}
// app.sqlite file listing workspace $w as active, for mkt_worker_workspaces.
function mpb_app_file(int $w): string {
  $f = sys_get_temp_dir() . '/ts-mpb-' . bin2hex(random_bytes(6)) . '.sqlite';
  $p = new PDO('sqlite:' . $f);
  $p->exec("CREATE TABLE mkt_workspaces (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active', created_at INTEGER NOT NULL, deleted_at INTEGER)");
  $p->exec("INSERT INTO mkt_workspaces (id, user_id, name, status, created_at) VALUES ($w, 1, 'w', 'active', 1)");
  $p = null; putenv("TS_APP_DB=$f");
  return $f;
}

function test_member_publish_constants() {
  assert_eq('Post by hand: posting to your own accounts opens after platform approval', MKT_PUB_MEMBER_REVIEW);
  assert_eq(MKT_PUB_MEMBER_REVIEW, MKT_PUB_MEMBER_HAND);
  assert_eq('Out of credits: buy credits, then press Retry', MKT_PUB_NO_CREDITS_NOTE);
  foreach (['publish', 'social_import', 'insights'] as $k) assert_true(in_array($k, MKT_MEMBER_JOB_KINDS, true), $k);
  assert_true(!in_array('notify_fail', MKT_MEMBER_JOB_KINDS, true), 'notify_fail stays refused');
}

function test_member_publish_approve_pending_all_by_hand() {
  [$d, $a] = mpb_env();
  try {
    mpb_connect($a['ws']);
    [$cid, $ids] = mpb_campaign($a['ws'], ['ig_post', 'yt_short', 'banner']);
    $notes = array_map(fn($id) => [mpb_row($id)['status'], mpb_row($id)['note']], $ids);
    assert_eq([['by_hand', MKT_PUB_MEMBER_REVIEW], ['by_hand', MKT_PUB_MEMBER_REVIEW], ['by_hand', 'Post by hand: no API for this format']], $notes);
    assert_eq(0, mpb_jobs(), 'no publish job');
    $s = mpb_summaries();
    assert_eq(1, count($s), 'summary at once');
    assert_eq('a@x.in', $s[0][0]);
    assert_true(str_starts_with($s[0][1], 'AI Marketing Agent – Ready to post by hand: Diwali GST '), $s[0][1]);
    assert_true(str_starts_with($s[0][2], 'Your pieces for Diwali GST are ready to post by hand.'), $s[0][2]);
    $conf = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'Approved:')));
    assert_true(str_contains($conf[0][2], 'ready to post by hand'), 'by-hand confirmation');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_approve_approved_queues() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['ig_post', 'fb_post', 'yt_short']);
    assert_eq([['queued', null], ['queued', null], ['by_hand', MKT_PUB_MEMBER_REVIEW]], array_map(fn($id) => [mpb_row($id)['status'], mpb_row($id)['note']], $ids));
    assert_eq(2, mpb_jobs(), 'one publish job per queued row');
    assert_eq(0, count(mpb_summaries()), 'no summary yet');
    $conf = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'Approved:')));
    assert_eq('a@x.in', $conf[0][0]);
    assert_true(str_contains($conf[0][2], 'Some pieces are posting to your connected accounts now; the rest are ready to post by hand.'), $conf[0][2]); // yt_short went by_hand
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_pub_run_posts_to_own_account() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mkt_secret_set('meta_page_token', 'OWNER-TOKEN'); mkt_conn_set('meta', ['page_id' => 'O1', 'ig_id' => 'OIG'], 'Owner Page');
    mpb_connect($a['ws']);
    [$cid, $ids] = mpb_campaign($a['ws'], ['ig_post', 'fb_post']);
    $GLOBALS['TS_MAIL_FAKE'] = [];
    $seen = new ArrayObject(); mpb_fake($seen);
    assert_eq([['publish', true], ['publish', true]], mpb_run());
    assert_eq([['meta_publish', $a['ws'], 'MEMBER-PAGE-TOKEN'], ['meta_publish', $a['ws'], 'MEMBER-PAGE-TOKEN']], $seen->getArrayCopy());
    foreach ($ids as $id) assert_eq('posted', mpb_row($id)['status']);
    $s = mpb_summaries();
    assert_eq(1, count($s));
    assert_eq('a@x.in', $s[0][0]);
    assert_true(str_starts_with($s[0][1], 'AI Marketing Agent – Posted: Diwali GST '), $s[0][1]);
    assert_true(str_contains($s[0][4], '<h2 style="margin:0 0 12px">Posted: Diwali GST</h2>'), 'html heading');
    assert_true(str_starts_with($s[0][2], 'Posting finished for Diwali GST.'), $s[0][2]);
    foreach ($GLOBALS['TS_MAIL_FAKE'] as $m) assert_eq('a@x.in', $m[0]);
    assert_eq(-2, (int)db()->query("SELECT SUM(delta) FROM credit_ledger WHERE user_id = {$a['id']} AND usage = 'publishing'")->fetchColumn(), 'one credit per publish');
    mkt_ws_use(0);
    assert_eq('OWNER-TOKEN', mkt_secret_get('meta_page_token'), 'owner token untouched');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_pub_run_flag_flipped() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['ig_post']);
    assert_eq('queued', mpb_row($ids[0])['status']);
    mkt_ws_use(0); mkt_setting_set('mkt_meta_review', 'pending'); mkt_ws_use($a['ws']);
    $seen = new ArrayObject(); mpb_fake($seen);
    $before = mkt_balance($a['id'])['total'];
    assert_eq([['publish', true]], mpb_run());
    assert_eq(['by_hand', MKT_PUB_MEMBER_REVIEW], [mpb_row($ids[0])['status'], mpb_row($ids[0])['note']]);
    assert_eq(0, count($seen), 'publisher never called');
    assert_eq(0, mpb_spent($a['id']), 'a run that went by hand is not charged');
    assert_eq($before, mkt_balance($a['id'])['total'], 'hold returned');
    $s = mpb_summaries(); assert_eq(1, count($s));
    assert_true(str_contains($s[0][1], 'Ready to post by hand:'), $s[0][1]);
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_disconnect_queued_skips() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    mkt_ws_use(0); mcn_as($a);
    assert_eq(true, mcn_post('/api/mkt/my/disconnect', ['p' => 'meta'])['ok']);
    mkt_ws_use($a['ws']);
    assert_eq('', mkt_secret_get('meta_page_token'), 'token removed');
    $seen = new ArrayObject(); mpb_fake($seen);
    mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE kind = 'publish'");
    pub_run($ids[0]);
    assert_eq(['skipped', MKT_PUB_NOT_CONNECTED], [mpb_row($ids[0])['status'], mpb_row($ids[0])['note']]);
    assert_eq(0, count($seen), 'nothing posts with a removed token');
    mpb_connect($a['ws'], 'NEW-TOKEN');
    mkt_ws_use(0);
    $r = mcn_post('/api/mkt/my/pub-retry', ['id' => $ids[0]]);
    assert_eq(true, $r['ok'], json_encode($r));
    mkt_ws_use($a['ws']);
    assert_eq('queued', mpb_row($ids[0])['status']);
    assert_eq([['publish', true]], mpb_run());
    assert_eq('posted', mpb_row($ids[0])['status']);
    assert_eq([['meta_publish', $a['ws'], 'NEW-TOKEN']], $seen->getArrayCopy());
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_out_of_credits() {
  db()->exec('UPDATE plans SET mkt_credits_month = 0 WHERE is_trial_plan = 1');
  [$d, $a] = mpb_env(['meta']);
  try {
    assert_eq(0, mkt_balance($a['id'])['total']);
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    $GLOBALS['TS_MAIL_FAKE'] = [];
    $seen = new ArrayObject(); mpb_fake($seen);
    assert_eq([['publish', false]], mpb_run());
    $r = mpb_row($ids[0]);
    assert_eq(['failed', MKT_PUB_NO_CREDITS_NOTE], [$r['status'], $r['note']]);
    assert_true(str_starts_with((string)$r['error'], 'Out of credits'), (string)$r['error']);
    assert_eq(0, (int)$r['tries'], 'no try used');
    assert_eq(0, count($seen)); assert_eq(0, count($GLOBALS['TS_MAIL_FAKE']), 'no out-of-credits mail');
    pub_sweep(true);
    assert_eq('failed', mpb_row($ids[0])['status'], 'the orphan sweep leaves it failed');
    assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish' AND status = 'queued'")->fetchColumn(), 'not re-armed');
    mkt_ws_use(0); mcn_as($a);
    $res = mcn_post('/api/mkt/my/pub-retry', ['id' => $ids[0]]);
    assert_eq(true, $res['ok'], json_encode($res));
    mkt_ws_use($a['ws']);
    assert_eq('queued', mpb_row($ids[0])['status']);
    assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish' AND status = 'queued'")->fetchColumn());
    mkt_ws_use(0);
    $again = mcn_post('/api/mkt/my/pub-retry', ['id' => $ids[0]]);
    assert_eq([409, false], [$again['_status'], $again['ok']], 'a queued row is not retryable');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_cap_stop_uses_the_stop_message() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    setting_set('mkt_platform_cap_inr_month', '0');
    $seen = new ArrayObject(); mpb_fake($seen);
    assert_eq([['publish', false]], mpb_run());
    $r = mpb_row($ids[0]);
    assert_eq(['failed', MKT_PLATFORM_BUSY], [$r['status'], $r['note']]);
    assert_eq(0, count($seen));
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_retry_other_ws_404() {
  [$d, $a] = mpb_env(['meta']);
  try {
    $b = mcn_member('b@x.in', 'B Co');
    mpb_connect($b['ws']);
    [, $ids] = mpb_campaign($b['ws'], ['fb_post']);
    mkt_db()->exec("UPDATE publications SET status = 'failed' WHERE id = {$ids[0]}");
    mkt_ws_use(0); mcn_as($a);
    $r = mcn_post('/api/mkt/my/pub-retry', ['id' => $ids[0]]);
    assert_eq([404, false], [$r['_status'], $r['ok']]);
    mkt_ws_use($b['ws']); assert_eq('failed', mpb_row($ids[0])['status'], "B's row untouched");
    mkt_ws_use(0); $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad'];
    assert_eq(403, mcn_post('/api/mkt/my/pub-retry', ['id' => $ids[0]])['_status'], 'csrf checked');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_round_sweeps_and_social_schedule() {
  [$d, $a] = mpb_env();
  $f = mpb_app_file($a['ws']);
  try {
    mpb_connect($a['ws']);
    [$cid] = mpb_campaign($a['ws'], ['ig_post']);
    mkt_db()->exec("UPDATE campaigns SET publish_summary_at = NULL WHERE id = $cid"); // the mail at approve did not go out
    $GLOBALS['TS_MAIL_FAKE'] = [];
    $seen = new ArrayObject(); mpb_fake($seen);
    mkt_ws_use(0);
    mkt_worker_round();
    assert_eq(0, count(mpb_summaries()), 'no summary without a forced sweep');
    mkt_worker_round(2, true);
    assert_eq(0, mkt_ws_current());
    $s = mpb_summaries();
    assert_eq(1, count($s), 'summary from the forced round');
    assert_eq('a@x.in', $s[0][0]);
    mkt_ws_use($a['ws']);
    assert_true(mkt_db()->query("SELECT publish_summary_at FROM campaigns WHERE id = $cid")->fetchColumn() !== null, 'stamped');
    assert_eq(1, mpb_jobs('social_import'), 'one social_import this ISO week');
    assert_eq('meta', json_decode((string)mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'social_import'")->fetchColumn(), true)['platform']);
    mkt_ws_use(0);
    mkt_worker_round(2, true);
    mkt_ws_use($a['ws']); assert_eq(1, mpb_jobs('social_import'), 'still one this week');
    assert_eq([['social_import', $a['ws'], 'meta']], $seen->getArrayCopy(), 'the job ran in the member workspace');
    mkt_ws_use(0); assert_eq(0, mpb_jobs('social_import'), 'the round never schedules for the owner');
  } finally { putenv('TS_APP_DB'); mkt_ws_use(0); mpb_done($d); if (is_file($f)) @unlink($f); }
}

function test_member_publish_reconnect_mail_to_member() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    $GLOBALS['TS_MAIL_FAKE'] = [];
    $seen = new ArrayObject(); mpb_fake($seen, new PubAuthError('Token expired access_token=SECRET123abcdefghijklmnop'));
    pub_run($ids[0]);
    assert_eq('failed', mpb_row($ids[0])['status']);
    $m = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($x) => str_contains($x[1], 'reconnect')));
    assert_eq(1, count($m));
    assert_eq('a@x.in', $m[0][0]);
    assert_true(str_contains($m[0][2], 'Reconnect it on your dashboard under Connections'), $m[0][2]);
    assert_true(!str_contains($m[0][2], 'Settings') && !str_contains($m[0][1], 'Settings'), 'member wording');
    assert_true(!str_contains($m[0][2], 'SECRET123'), 'no token');
    mkt_ws_use(0); $GLOBALS['TS_MAIL_FAKE'] = [];
    assert_eq(true, send_reconnect('meta', 'expired'));
    assert_eq('owner@example.com', $GLOBALS['TS_MAIL_FAKE'][0][0]);
    assert_eq('AI Marketing Agent – reconnect Facebook/Instagram in Settings', $GLOBALS['TS_MAIL_FAKE'][0][1]);
    assert_eq("The Facebook/Instagram connection stopped working, so posting to it failed.\n\nReason: expired\n\nReconnect it in the marketing dashboard under Settings, then press Retry on the failed posts.\n\nYou get this mail at most once a day per platform.", $GLOBALS['TS_MAIL_FAKE'][0][2]);
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_owner_unchanged() {
  // workspace 0 never reads the review flags: owner rows queue with every flag pending
  [$d] = mpb_env();
  try {
    mkt_ws_use(0);
    mkt_conn_set('meta', ['page_id' => '1', 'ig_id' => 'IG1'], 'Page');
    [$cid, $ids] = mpb_campaign(0, ['ig_post', 'yt_short']);
    assert_eq(['queued', 'queued'], array_map(fn($id) => mpb_row($id)['status'], $ids));
    $seen = new ArrayObject(); mpb_fake($seen);
    pub_run($ids[0]);
    assert_eq('posted', mpb_row($ids[0])['status']);
    assert_eq(1, count($seen));
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_charged_only_when_posted() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    $before = mkt_balance($a['id'])['total'];
    // rate limited: re-queued without a try, never charged
    $seen = new ArrayObject(); mpb_fake($seen, new PubRateLimit('slow down', 60));
    assert_eq([['publish', true]], mpb_run());
    assert_eq('queued', mpb_row($ids[0])['status']);
    assert_eq(0, mpb_spent($a['id']), 'rate-limited run not charged');
    // transient errors: re-queued until the row fails, never charged
    mpb_fake($seen, new RuntimeException('provider hiccup'));
    for ($i = 0; $i < MKT_PUB_MAX_TRIES; $i++) { $GLOBALS['TS_NOW'] += 7200; mpb_run(); }
    assert_eq('failed', mpb_row($ids[0])['status']);
    assert_eq(0, mpb_spent($a['id']), 'failed tries not charged');
    assert_eq($before, mkt_balance($a['id'])['total'], 'every hold returned');
    // posted after a retry: exactly one credit
    mpb_fake($seen);
    assert_eq(true, pub_retry($ids[0])['ok']);
    assert_eq([['publish', true]], mpb_run());
    assert_eq('posted', mpb_row($ids[0])['status']);
    assert_eq(1, mpb_spent($a['id']), 'one credit for the post');
    assert_eq($before - 1, mkt_balance($a['id'])['total']);
    // a duplicate job on the posted row posts nothing and charges nothing
    job_add('publish', ['pub_id' => $ids[0]]);
    assert_eq([['publish', true]], mpb_run());
    assert_eq(1, mpb_spent($a['id']), 'no charge for a no-op run');
  } finally { mkt_ws_use(0); mpb_done($d); }
}
function test_member_publish_cancel_queued_row() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    assert_eq('queued', mpb_row($ids[0])['status']);
    mkt_ws_use(0); mcn_as($a);
    $r = mcn_post('/api/mkt/my/pub-cancel', ['id' => $ids[0]]);
    assert_eq(true, $r['ok'], json_encode($r));
    mkt_ws_use($a['ws']);
    assert_eq('cancelled', mpb_row($ids[0])['status']);
    mkt_ws_use(0);
    $again = mcn_post('/api/mkt/my/pub-cancel', ['id' => $ids[0]]);
    assert_eq([409, false], [$again['_status'], $again['ok']], 'a cancelled row is not waiting');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_cancel_other_ws_404() {
  [$d, $a] = mpb_env(['meta']);
  try {
    $b = mcn_member('b@x.in', 'B Co');
    mpb_connect($b['ws']);
    [, $ids] = mpb_campaign($b['ws'], ['fb_post']);
    assert_eq('queued', mpb_row($ids[0])['status']);
    mkt_ws_use(0); mcn_as($a);
    $r = mcn_post('/api/mkt/my/pub-cancel', ['id' => $ids[0]]);
    assert_eq([404, false], [$r['_status'], $r['ok']]);
    mkt_ws_use($b['ws']); assert_eq('queued', mpb_row($ids[0])['status'], "B's row untouched");
    mkt_ws_use(0); mcn_as($b); $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad'];
    assert_eq(403, mcn_post('/api/mkt/my/pub-cancel', ['id' => $ids[0]])['_status'], 'csrf checked');
    mkt_ws_use($b['ws']); assert_eq('queued', mpb_row($ids[0])['status'], 'not cancelled without csrf');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_stop_leaves_by_hand_row() {
  db()->exec('UPDATE plans SET mkt_credits_month = 0 WHERE is_trial_plan = 1');
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post']);
    mkt_db()->exec("UPDATE publications SET status = 'by_hand', note = 'Post by hand' WHERE id = {$ids[0]}");
    $seen = new ArrayObject(); mpb_fake($seen);
    assert_eq([['publish', false]], mpb_run()); // a stray publish job, stopped for credits
    $r = mpb_row($ids[0]);
    assert_eq(['by_hand', 'Post by hand'], [$r['status'], $r['note']], 'a by_hand row stays by_hand');
    assert_eq(0, count($seen));
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_summary_not_connected_says_retry() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    [, $ids] = mpb_campaign($a['ws'], ['fb_post', 'ig_post']);
    mkt_conn_clear('meta'); // the account was disconnected before the rows ran
    $GLOBALS['TS_MAIL_FAKE'] = [];
    $seen = new ArrayObject(); mpb_fake($seen);
    mpb_run();
    foreach ($ids as $id) assert_eq(['skipped', MKT_PUB_NOT_CONNECTED], [mpb_row($id)['status'], mpb_row($id)['note']]);
    $s = mpb_summaries();
    assert_eq(1, count($s));
    assert_true(str_starts_with($s[0][1], 'AI Marketing Agent – Not posted: Diwali GST '), $s[0][1]);
    assert_true(str_starts_with($s[0][2], 'Your pieces for Diwali GST could not be posted. Connect the account in the Connections tab of your dashboard, then press Retry on each piece.'), $s[0][2]);
    assert_true(!str_contains($s[0][2], 'by hand'), 'no by-hand wording');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_member_publish_approve_all_queued_confirmation() {
  [$d, $a] = mpb_env(['meta']);
  try {
    mpb_connect($a['ws']);
    mpb_campaign($a['ws'], ['ig_post', 'fb_post']); // every row queued, none by hand
    $conf = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'Approved:')));
    assert_eq(1, count($conf));
    assert_true(str_contains($conf[0][2], 'Approved: Diwali GST v1. Posting to your connected accounts now; you will get a mail with the links.'), $conf[0][2]);
    assert_true(!str_contains($conf[0][2], 'by hand'), $conf[0][2]);
  } finally { mkt_ws_use(0); mpb_done($d); }
}
