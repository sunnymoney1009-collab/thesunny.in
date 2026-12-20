<?php
function test_7_day_mail_once() {
  mkuser(['email' => 'r7@x.co', 'trial_ends' => now() + 7 * 86400 - 60]);
  assert_eq(1, reminders_run()['sent']); assert_eq(0, reminders_run()['sent'], 'second run');
  assert_eq('Your thesunny.in trial ends in 7 days', $GLOBALS['TS_MAIL_FAKE'][0][1]); assert_eq('r7@x.co', $GLOBALS['TS_MAIL_FAKE'][0][0]);
  assert_true(strpos($GLOBALS['TS_MAIL_FAKE'][0][2], 'https://thesunny.in/plans.html') !== false, 'plans link');
}
function test_1_day_and_expired() {
  $GLOBALS['TS_NOW'] = 1800000000;
  $u = mkuser(['trial_ends' => 1800000000 + 3600]);
  reminders_run(); assert_eq('Your thesunny.in trial ends tomorrow', end($GLOBALS['TS_MAIL_FAKE'])[1]);
  $GLOBALS['TS_NOW'] = 1800000000 + 7200; reminders_run(); assert_eq('Your thesunny.in access has ended', end($GLOBALS['TS_MAIL_FAKE'])[1]);
  $GLOBALS['TS_NOW'] = 1800000000 + 3 * 86400; assert_eq(0, reminders_run()['sent'], 'long expired: no more mail');
}
function test_plan_wording() {
  $p = mkplan(['gst-bill']); mkuser(['trial_ends' => now() - 1, 'plan_id' => $p, 'plan_ends' => now() + 7 * 86400 - 60]);
  reminders_run(); assert_eq('Your thesunny.in plan ends in 7 days', $GLOBALS['TS_MAIL_FAKE'][0][1]);
}
function test_reminders_off() { db()->exec("UPDATE settings SET value='off' WHERE key='reminders'"); mkuser(['trial_ends' => now() + 3600]); assert_eq(0, reminders_run()['sent']); }
function test_unverified_and_blocked_skipped() {
  mkuser(['verified_at' => null, 'trial_ends' => now() + 3600]); mkuser(['blocked' => 1, 'trial_ends' => now() + 3600]);
  assert_eq(0, reminders_run()['sent']);
}
function test_new_plan_end_resets_reminders() {
  $u = mkuser(['trial_ends' => now() + 3600]); reminders_run();
  $p = mkplan(['gst-bill']); db()->exec("UPDATE users SET plan_id = $p, plan_ends = " . (now() + 3600 * 5) . " WHERE id = {$u['id']}");
  assert_eq(1, reminders_run()['sent'], 'new end date gets its own reminder');
}
