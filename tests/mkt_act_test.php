<?php
// Approval tokens and act routes (Task 7).

function act_setup(string $vstatus = 'sent'): array {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  $GLOBALS['TS_MAIL_FAKE'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com');
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, created_at) VALUES ('Diwali GST', 'draft', 1, 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, '$vstatus')");
  $vid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO pieces (version_id, format) VALUES ($vid, 'ig_post'), ($vid, 'fb_post')");
  return [$cid, $vid, act_issue($vid)];
}
function act_get(string $t): array { $_GET = ['t' => $t]; return call('route', 'GET', '/api/mkt/act'); }
function act_post(string $t, string $note = ''): array { $GLOBALS['TS_BODY'] = ['t' => $t, 'note' => $note]; return call('route', 'POST', '/api/mkt/act'); }
function act_snapshot(): string {
  $db = mkt_db(); $o = [];
  foreach (['act_tokens', 'versions', 'campaigns', 'jobs'] as $t) $o[] = json_encode($db->query("SELECT * FROM $t ORDER BY 1")->fetchAll());
  return sha1(implode('|', $o));
}

function test_act_get_describe_changes_nothing() {
  [, , $t] = act_setup();
  $before = act_snapshot();
  $r = act_get($t['approve']);
  assert_eq(true, $r['ok']); assert_eq('ready', $r['state']); assert_eq('approve', $r['action']);
  assert_eq('Diwali GST', $r['campaign']); assert_eq(1, $r['version']); assert_eq(2, $r['pieces']);
  assert_eq($before, act_snapshot());
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
}
function test_act_tokens_stored_hashed_and_url_safe() {
  [, , $t] = act_setup();
  foreach ($t as $a => $tok) {
    assert_true((bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $tok), 'url-safe 32 bytes');
    $row = mkt_db()->query("SELECT * FROM act_tokens WHERE action = '$a'")->fetch();
    assert_eq(hash('sha256', $tok), $row['hash']); assert_eq(now() + 604800, (int)$row['expires']);
  }
}
function test_act_approve_once_then_used() {
  [$cid, $vid, $t] = act_setup();
  $r = act_post($t['approve']);
  assert_eq(true, $r['ok']); assert_eq('done', $r['state']);
  $v = mkt_db()->query("SELECT * FROM versions WHERE id = $vid")->fetch();
  assert_eq('approved', $v['status']); assert_eq('approve', $v['decision']); assert_eq(now(), (int)$v['decided_at']);
  assert_eq('approved', mkt_db()->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
  assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM act_tokens WHERE used_at IS NULL')->fetchColumn());
  assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
  assert_true(str_contains($GLOBALS['TS_MAIL_FAKE'][0][2], 'Posting to your connected accounts now'));
  $r2 = act_post($t['approve']);
  assert_eq(false, $r2['ok']); assert_eq('used', $r2['state']);
  assert_eq('used', act_get($t['reject'])['state']);
  assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
}
function test_act_expired_after_7_days() {
  [$cid, $vid, $t] = act_setup();
  $GLOBALS['TS_NOW'] += 604800 - 1;
  assert_eq('ready', act_get($t['approve'])['state']);
  $GLOBALS['TS_NOW'] += 1;
  assert_eq('expired', act_get($t['approve'])['state']);
  $r = act_post($t['approve']);
  assert_eq(false, $r['ok']); assert_eq('expired', $r['state']);
  assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
}
function test_act_new_version_replaces_old_tokens() {
  [$cid, $vid, $t] = act_setup();
  $db = mkt_db();
  $db->exec("UPDATE versions SET status = 'replaced' WHERE id = $vid");
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 2, 'sent')");
  $v2 = (int)$db->lastInsertId();
  $db->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid");
  $t2 = act_issue($v2);
  $r = act_get($t['approve']);
  assert_eq(200, $r['_status'] ?? 200); assert_eq('replaced', $r['state']); assert_true(str_contains($r['message'], 'v2'));
  $p = act_post($t['approve']);
  assert_eq(false, $p['ok']); assert_eq('replaced', $p['state']);
  assert_eq('replaced', $db->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq('ready', act_get($t2['approve'])['state']);
}
function test_act_reissue_kills_older_tokens_of_same_version() {
  [, $vid, $t] = act_setup();
  $t2 = act_issue($vid);
  assert_eq('expired', act_get($t['approve'])['state']);
  assert_eq('ready', act_get($t2['approve'])['state']);
}
function test_act_decided_campaign_shows_decided_200() {
  [$cid, $vid, $t] = act_setup();
  mkt_db()->exec("UPDATE campaigns SET status = 'approved' WHERE id = $cid");
  $r = act_get($t['reject']);
  assert_eq(true, $r['ok']); assert_eq('decided', $r['state']); assert_true(str_contains($r['message'], 'approved'));
  assert_true(!isset($r['_status']) || $r['_status'] === 200);
  $p = act_post($t['reject'], 'no');
  assert_eq(false, $p['ok']); assert_eq('decided', $p['state']);
  assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  mkt_db()->exec("UPDATE campaigns SET status = 'rejected' WHERE id = $cid");
  assert_true(str_contains(act_get($t['approve'])['message'], 'rejected'));
}
function test_act_changes_requires_note_and_queues_revise() {
  [, $vid, $t] = act_setup();
  foreach (['', '  ', 'ab', str_repeat('x', 2001)] as $bad) {
    $r = act_post($t['changes'], $bad);
    assert_eq(false, $r['ok']); assert_eq('ready', $r['state']);
  }
  assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
  assert_eq('ready', act_get($t['changes'])['state']);
  $r = act_post($t['changes'], 'Make the headline bigger');
  assert_eq(true, $r['ok']);
  $v = mkt_db()->query("SELECT * FROM versions WHERE id = $vid")->fetch();
  assert_eq('changes_requested', $v['status']); assert_eq('changes', $v['decision']); assert_eq('Make the headline bigger', $v['note']);
  assert_eq([['version_id' => $vid, 'note' => 'Make the headline bigger']], plan_jobs('revise'));
  assert_eq('draft', mkt_db()->query('SELECT status FROM campaigns')->fetchColumn());
  assert_true(str_contains($GLOBALS['TS_MAIL_FAKE'][0][2], 'Changes received; a new version will follow.'));
}
function test_act_reject_records_reason() {
  [$cid, $vid, $t] = act_setup();
  $r = act_post($t['reject'], 'Wrong audience');
  assert_eq(true, $r['ok']);
  $v = mkt_db()->query("SELECT * FROM versions WHERE id = $vid")->fetch();
  assert_eq('rejected', $v['status']); assert_eq('reject', $v['decision']); assert_eq('Wrong audience', $v['note']);
  assert_eq('rejected', mkt_db()->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
  assert_eq('Rejected.', $GLOBALS['TS_MAIL_FAKE'][0][2]);
}
function test_act_reject_without_reason_ok() {
  [, $vid, $t] = act_setup();
  assert_eq(true, act_post($t['reject'])['ok']);
  assert_eq(null, mkt_db()->query("SELECT note FROM versions WHERE id = $vid")->fetchColumn());
}
function test_act_unknown_token_invalid_200() {
  act_setup();
  foreach (['nope', '', str_repeat('A', 500)] as $bad) {
    $r = act_get($bad);
    assert_eq(true, $r['ok']); assert_eq('invalid', $r['state']); assert_true(!isset($r['_status']) || $r['_status'] === 200);
    $p = act_post($bad, 'x');
    assert_eq(false, $p['ok']); assert_eq('invalid', $p['state']);
  }
}
function test_act_version_not_sent_is_not_ready() {
  [, , $t] = act_setup('rendering');
  assert_eq(false, act_post($t['approve'])['ok']);
  assert_eq('rendering', mkt_db()->query('SELECT status FROM versions')->fetchColumn());
}
function test_act_audited() {
  [, $vid, $t] = act_setup();
  act_post($t['approve']);
  $rows = db()->query('SELECT actor, action, target FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_NUM);
  assert_eq([['mkt-mail', 'mkt-approve', "version=$vid"]], $rows);
  act_post($t['approve']);
  assert_eq(1, (int)db()->query('SELECT COUNT(*) FROM audit_log')->fetchColumn());
}
function test_act_post_rate_limited_20_per_ip_per_hour() {
  act_setup();
  $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
  for ($i = 0; $i < 20; $i++) assert_eq('invalid', act_post('bad' . $i)['state']);
  $r = act_post('bad-x');
  assert_eq(429, $r['_status']); assert_eq(false, $r['ok']);
  $GLOBALS['TS_NOW'] += 3601;
  assert_eq('invalid', act_post('bad-y')['state']);
  unset($_SERVER['REMOTE_ADDR']);
}
function test_act_state_rechecked_inside_transaction() {
  [$cid, $vid, $t] = act_setup();
  $db = mkt_db();
  $GLOBALS['MKT_ACT_RACE'] = function () use ($db, $cid) { $db->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid"); };
  try { $r = act_post($t['approve']); } finally { unset($GLOBALS['MKT_ACT_RACE']); }
  assert_eq(false, $r['ok']); assert_eq('replaced', $r['state']);
  assert_eq('sent', $db->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq('draft', $db->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
  assert_eq(0, (int)$db->query('SELECT COUNT(*) FROM act_tokens WHERE used_at IS NOT NULL')->fetchColumn());
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
  // expiry between check and claim
  $GLOBALS['MKT_ACT_RACE'] = function () { $GLOBALS['TS_NOW'] += 604800; };
  $db->exec("UPDATE campaigns SET current_version = 1 WHERE id = $cid");
  try { $r = act_post($t['approve']); } finally { unset($GLOBALS['MKT_ACT_RACE']); }
  assert_eq('expired', $r['state']);
  assert_eq('sent', $db->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
}
function test_act_mail_failure_recorded_but_decision_kept() {
  [$cid, $vid, $t] = act_setup();
  mkt_setting_set('owner_emails', 'owner@example.com');
  $GLOBALS['TS_MAIL_FAKE'] = null; // makes the fake mailer unusable -> throws
  $r = @act_post($t['approve']);
  $GLOBALS['TS_MAIL_FAKE'] = [];
  assert_eq(true, $r['ok']);
  assert_eq('approved', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'notice_fail'")->fetchColumn());
}

function test_act_actor_parameter_and_dashboard_actor() {
  [, $vid, $t] = act_setup();
  assert_eq(true, act_do($t['approve'], '', '', 'admin:7')['ok']);
  assert_eq([['admin:7', 'mkt-approve', "version=$vid"]], db()->query("SELECT actor, action, target FROM audit_log WHERE action = 'mkt-approve'")->fetchAll(PDO::FETCH_NUM));
}
function test_act_audit_failure_does_not_fail_the_stored_decision() {
  [, $vid, $t] = act_setup();
  db()->exec('DROP TABLE audit_log'); // stands in for a busy / broken app.sqlite
  $r = act_do($t['approve']);
  assert_eq(true, $r['ok']);
  assert_eq('approved', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'audit_fail'")->fetchColumn());
}

// ---------- M4 Task 2: workspace-bound links ----------
function actw_member(string $email, string $brand): array {
  $m = mkt_test_member($email); $w = mkt_ws_create($m['id'], $brand); mkt_ws_use($w);
  mkt_setting_set('brand_name', $brand);
  [$cid, $vid, $t] = act_setup();
  return [$w, $cid, $vid, $t, $m];
}
function actw_get(array $q): array { $_GET = $q; return call('route', 'GET', '/api/mkt/act'); }
function actw_post(array $b): array { $GLOBALS['TS_BODY'] = $b; return call('route', 'POST', '/api/mkt/act'); }

function test_act_link_bound_to_workspace() {
  [$w1, , , $t1] = actw_member('actw1@x.in', 'Acme');
  [$w2] = actw_member('actw2@x.in', 'Bolt');
  mkt_ws_use(0);
  assert_eq('ready', actw_get(['w' => (string)$w1, 't' => $t1['approve']])['state']);
  foreach ([['w' => (string)$w2], [], ['w' => 'abc'], ['w' => '0'], ['w' => '99'], ['w' => '-1'], ['w' => '1 ']] as $q) {
    $r = actw_get($q + ['t' => $t1['approve']]);
    assert_eq('invalid', $r['state'], json_encode($q)); assert_eq('This link is not valid.', $r['message']);
  }
  mkt_ws_use($w2); $snap2 = act_snapshot(); mkt_ws_use($w1); $snap1 = act_snapshot(); mkt_ws_use(0);
  $r = actw_post(['w' => (string)$w2, 't' => $t1['approve']]);
  assert_eq('invalid', $r['state']); assert_eq(false, $r['ok']);
  mkt_ws_use($w2); assert_eq($snap2, act_snapshot()); mkt_ws_use($w1); assert_eq($snap1, act_snapshot()); mkt_ws_use(0);
  db()->prepare("UPDATE mkt_workspaces SET status = 'suspended' WHERE id = ?")->execute([$w1]);
  assert_eq('invalid', actw_get(['w' => (string)$w1, 't' => $t1['approve']])['state']);
  assert_eq('invalid', actw_post(['w' => (string)$w1, 't' => $t1['approve']])['state']);
}
function test_member_confirmation_mail_tag_and_text() {
  [, , $t0] = act_setup(); $GLOBALS['TS_MAIL_FAKE'] = [];
  $r0 = act_post($t0['approve']); $m0 = $GLOBALS['TS_MAIL_FAKE'];
  [$w, $cid, , $t, $m] = actw_member('actc@x.in', 'Acme');
  mkt_ws_use(0);
  $GLOBALS['TS_MAIL_FAKE'] = [];
  $r = actw_post(['w' => (string)$w, 't' => $t['approve']]);
  assert_eq('done', $r['state']);
  assert_eq('Approved. Your pieces are ready to post by hand: you will get a mail with the files.', $r['message']);
  $mails = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($x) => str_contains($x[1], 'Approved:')));
  assert_eq(1, count($mails));
  assert_eq('actc@x.in', $mails[0][0]); assert_true(str_contains($mails[0][1], "[MA$w-{$cid}v1]"), $mails[0][1]);
  assert_eq('Approved: Diwali GST v1. Your pieces are ready to post by hand; the next mail has the files.', $mails[0][2]);
  // ws0 unchanged
  assert_eq('Approved. Posting now: you will get a mail with the links.', $r0['message']);
  assert_eq('Approved: Diwali GST v1. Posting to your connected accounts now; you will get a mail with the links.', $m0[0][2]);
}
