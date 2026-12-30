<?php
// YouTube daily quota counter (M5 Task 4): Pacific day boundary, owner reserve, plan cap, wait in pub_run. No network.
require_once __DIR__ . '/mkt_member_publish_test.php';

function mqt_ist(string $s): int { return strtotime($s . ' Asia/Kolkata'); }
function mqt_la(int $t): string { return (new DateTime('@' . $t))->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('Y-m-d H:i'); }
// Owner-side quota settings, then a member workspace (the quota table lives in the app DB).
function mqt_env(string $share = '3', string $budget = '10000'): array {
  [$d, $a] = mpb_env(['google']);
  mkt_setting_set('mkt_yt_owner_share', $share); mkt_setting_set('mkt_yt_units_day', $budget);
  db()->exec('DELETE FROM mkt_quota');
  return [$d, $a];
}

function test_quota_pt_day_dst() {
  date_default_timezone_set('Asia/Kolkata');
  assert_eq('2026-01-14', mkt_pt_day(mqt_ist('2026-01-15 13:00')));
  assert_eq('2026-01-15', mkt_pt_day(mqt_ist('2026-01-15 14:00')));
  assert_eq('2026-07-14', mkt_pt_day(mqt_ist('2026-07-15 12:00'))); // PDT: midnight PT = 12:30 IST
  foreach (['2026-03-07 12:00', '2026-03-08 12:00', '2026-03-09 12:00', '2026-10-31 12:00', '2026-11-01 12:00', '2026-11-02 12:00'] as $s) {
    $t = mqt_ist($s); $n = mkt_pt_next_midnight($t);
    assert_true($n > $t && $n - $t <= 25 * 3600, "$s next midnight within a day");
    assert_eq('00:00', substr(mqt_la($n), 11), "$s next midnight is a LA midnight");
  }
  $mid = fn(string $d) => (new DateTime($d . ' 00:00', new DateTimeZone('America/Los_Angeles')))->getTimestamp();
  assert_eq(23 * 3600, mkt_pt_next_midnight($mid('2026-03-08')) - $mid('2026-03-08'), 'spring-forward day is 23 h');
  assert_eq(25 * 3600, mkt_pt_next_midnight($mid('2026-11-01')) - $mid('2026-11-01'), 'fall-back day is 25 h');
}

function test_quota_member_reserve() {
  [$d, $a] = mqt_env();
  try {
    $w = $a['ws'];
    // members: 10000 - 4950 reserve = 5050
    assert_true(mkt_quota_take($w, 1650)); assert_true(mkt_quota_take($w, 1650)); assert_true(mkt_quota_take($w, 1650));
    assert_true(!mkt_quota_take($w, 1650), 'next 1650 refused (4950 + 1650 > 5050)');
    assert_true(mkt_quota_take($w, 100), '5050 reached');
    assert_true(!mkt_quota_take($w, 1));
    // ws0 using its whole reserve does not widen the member share
    assert_true(mkt_quota_take(0, 4950));
    assert_true(!mkt_quota_take($w, 1), 'still capped at 5050');
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_quota_owner_full_budget() {
  [$d] = mqt_env();
  try {
    assert_true(mkt_quota_take(0, 9000));
    assert_true(mkt_quota_take(0, 1000));
    assert_true(!mkt_quota_take(0, 1), 'over 10000 refused');
    assert_eq([10000, 2], [(int)db()->query('SELECT SUM(units) FROM mkt_quota')->fetchColumn(), (int)db()->query('SELECT SUM(uploads) FROM mkt_quota')->fetchColumn()]);
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_quota_plan_cap() {
  [$d, $a] = mqt_env();
  try {
    db()->exec('UPDATE plans SET mkt_yt_per_day = 1 WHERE is_trial_plan = 1');
    assert_true(mkt_quota_take($a['ws'], 1600));
    assert_true(!mkt_quota_take($a['ws'], 1600), 'second upload refused by the plan');
    assert_eq(1, (int)db()->query('SELECT uploads FROM mkt_quota')->fetchColumn(), 'a refusal changes nothing');
    db()->exec('UPDATE plans SET mkt_yt_per_day = 0 WHERE is_trial_plan = 1');
    assert_true(mkt_quota_take($a['ws'], 1600), '0 = no own cap');
    assert_true(mkt_quota_take($a['ws'], 1600));
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_quota_new_day_resets() {
  [$d, $a] = mqt_env();
  try {
    $GLOBALS['TS_NOW'] = mqt_ist('2027-01-05 10:00');
    assert_true(mkt_quota_take(0, 10000));
    assert_true(!mkt_quota_take(0, 1600));
    $GLOBALS['TS_NOW'] = mqt_ist('2027-01-05 13:00'); // still the same PT day (Jan 4)
    assert_true(!mkt_quota_take(0, 1600));
    $GLOBALS['TS_NOW'] = mqt_ist('2027-01-05 14:00'); // next PT day
    assert_true(mkt_quota_take(0, 1600));
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_quota_pub_run_quota_wait() {
  [$d, $a] = mqt_env();
  try {
    mkt_ws_use($a['ws']); mkt_conn_set('google', ['channel_id' => 'C1'], 'My Channel'); mkt_secret_set('google_refresh', 'tok');
    [, $ids] = mpb_campaign($a['ws'], ['yt_short']);
    assert_eq('queued', mpb_row($ids[0])['status']);
    mkt_ws_use(0); mkt_quota_take(0, 10000); mkt_ws_use($a['ws']); // day budget is gone
    mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE kind = 'publish'");
    $seen = new ArrayObject(); mpb_fake($seen);
    assert_eq(false, pub_run($ids[0]));
    $r = mpb_row($ids[0]);
    assert_eq(['queued', MKT_YT_QUOTA_NOTE], [$r['status'], $r['note']]);
    assert_eq(0, count($seen), 'publisher not called');
    $jobs = mkt_db()->query("SELECT run_at FROM jobs WHERE kind = 'publish' AND status = 'queued'")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq([mkt_pt_next_midnight(now()) + 60], array_map('intval', $jobs));
    pub_sweep_orphans(); pub_sweep(true);
    assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish' AND status = 'queued'")->fetchColumn(), 'sweep adds no second job');
    assert_eq(0, mpb_spent($a['id']), 'nothing charged');
    // next PT day: the quota is free again and the row posts (thumbnail adds 50 units only when present)
    $GLOBALS['TS_NOW'] = mkt_pt_next_midnight(now()) + 120;
    assert_eq([['publish', true]], mpb_run());
    assert_eq('posted', mpb_row($ids[0])['status']);
    assert_eq(1, count($seen));
  } finally { mkt_ws_use(0); mpb_done($d); }
}

function test_quota_pending_member_takes_none() {
  [$d, $a] = mqt_env();
  try {
    mkt_ws_use($a['ws']); mkt_conn_set('google', ['channel_id' => 'C1'], 'My Channel'); mkt_secret_set('google_refresh', 'tok');
    [, $ids] = mpb_campaign($a['ws'], ['yt_short']);
    mkt_ws_use(0); mkt_setting_set('mkt_google_review', 'pending'); mkt_ws_use($a['ws']);
    $seen = new ArrayObject(); mpb_fake($seen);
    pub_run($ids[0]);
    assert_eq('by_hand', mpb_row($ids[0])['status']);
    assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_quota')->fetchColumn(), 'no quota spent');
  } finally { mkt_ws_use(0); mpb_done($d); }
}
