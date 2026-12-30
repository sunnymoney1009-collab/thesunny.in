<?php
// Member campaign API (M4 Task 5): new campaign, list/detail, pack, decide, retry, request list, partial brand save.
require_once __DIR__ . '/mkt_member_test.php';
require_once __DIR__ . '/mkt_mydata_test.php';

// Signs in a member with a workspace; returns the session so a test can switch between members.
function mmc_member(string $email, string $brand = 'A Co'): array {
  mydata_env();
  $a = mkt_test_member($email); $w = mkt_ws_create($a['id'], $brand);
  $a['ws'] = $w; $a['cookie'] = $GLOBALS['TS_COOKIE_IN']; $a['hdr'] = $GLOBALS['TS_HEADERS_IN'];
  mkt_ws_use($w); mkt_setting_set('brand_name', $brand);
  return $a;
}
function mmc_as(array $m): void { $GLOBALS['TS_COOKIE_IN'] = $m['cookie']; $GLOBALS['TS_HEADERS_IN'] = $m['hdr']; $_GET = []; }
function mmc_get(string $path, array $q = []): array {
  $_GET = $q;
  try { return mkt_mcall('GET ' . $path); } catch (TextOut $t) { return ['_text' => $t, '_status' => 200]; } finally { $_GET = []; }
}
function mmc_campaign(int $w, string $name, string $key = 'abcdefgh12'): array {
  mkt_ws_use($w); $db = mkt_db();
  $db->prepare("INSERT INTO campaigns (name, objective, platforms, status, current_version, created_at, media_key) VALUES (?, 'obj', 'instagram', 'draft', 1, 1, ?)")->execute([$name, $key]);
  $cid = (int)$db->lastInsertId();
  $db->prepare("INSERT INTO versions (campaign_id, n, status) VALUES (?, 1, 'sent')")->execute([$cid]); $vid = (int)$db->lastInsertId();
  $db->prepare("INSERT INTO pieces (version_id, platform, format, caption, files_json) VALUES (?, 'instagram', 'ig_post', 'cap', ?)")->execute([$vid, json_encode(['image' => 'p1.png'])]);
  return [$cid, $vid, (int)$db->lastInsertId()];
}
function mmc_mail(string $mid, string $kind, string $reason, string $auth, ?int $cid = null, string $subject = 'Subj'): int {
  mkt_db()->prepare("INSERT INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, campaign_id, text, reason) VALUES (?, 'a@x.in', ?, ?, ?, 'new', ?, ?, '', ?)")
    ->execute([$mid, $subject, now(), $auth, $kind, $cid, $reason]);
  return (int)mkt_db()->lastInsertId();
}
function mmc_job(string $kind, array $p, string $status, ?string $err = null): int {
  $id = job_add($kind, $p);
  mkt_db()->prepare('UPDATE jobs SET status = ?, error = ? WHERE id = ?')->execute([$status, $err, $id]);
  return $id;
}
function mmc_count(string $t): int { return (int)mkt_db()->query("SELECT COUNT(*) FROM $t")->fetchColumn(); }

function test_campaign_new_creates_mail_and_job() {
  $a = mmc_member('a@x.in');
  $r = mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => "  Diwali sale for my shop\nwith 20% off on all items  "]);
  assert_true($r['ok'], json_encode($r));
  mkt_ws_use($a['ws']);
  $m = mkt_row('SELECT * FROM mails WHERE id = ?', [$r['mail_id']]);
  assert_true((bool)preg_match('/^dash:[0-9a-f]{24}$/', $m['message_id']));
  assert_eq('a@x.in', $m['from_addr']); assert_eq('Diwali sale for my shop', $m['subject']);
  assert_eq('dashboard', $m['auth_result']); assert_eq('new', $m['status']); assert_eq('command', $m['kind']); assert_eq('ok', $m['reason']);
  assert_eq("Diwali sale for my shop\nwith 20% off on all items", $m['text']);
  $j = mkt_row("SELECT * FROM jobs WHERE kind = 'make_brief'", []);
  assert_eq(['mail_id' => $r['mail_id']], json_decode($j['payload_json'], true));
  mkt_ws_use(0); assert_eq(0, mmc_count('mails'));
}
function test_campaign_new_text_length_422() {
  $a = mmc_member('a@x.in');
  foreach ([str_repeat('a', 9), '   ' . str_repeat('a', 9) . '  ', str_repeat('a', 4001)] as $t) {
    $r = mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => $t]);
    assert_eq(422, $r['_status']); assert_eq('Please describe the campaign (10 to 4000 characters).', $r['msg']);
  }
  assert_eq(422, mkt_mcall('POST /api/mkt/my/campaign-new', [])['_status']);
  assert_true(mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => str_repeat('b', 4000)])['ok']);
}
function test_campaign_new_cap_20_per_day_429() {
  $a = mmc_member('a@x.in'); mkt_ws_use($a['ws']);
  for ($i = 0; $i < 10; $i++) mmc_mail("m$i", 'command', 'ok', 'pass');
  for ($i = 0; $i < 10; $i++) mmc_mail("d$i", 'command', 'ok', 'dashboard');
  for ($i = 0; $i < 5; $i++) mmc_mail("r$i", 'reply', 'ok', 'pass'); // replies do not count
  $r = mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => 'A campaign for the new year']);
  assert_eq(429, $r['_status']); assert_eq('You can start 20 campaigns a day. Please try again tomorrow.', $r['msg']);
  assert_eq(0, mmc_count('jobs'));
  mkt_db()->exec('UPDATE mails SET received = received - 90000 WHERE id <= 3');
  assert_true(mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => 'A campaign for the new year'])['ok']);
}
function test_campaign_new_read_only_403() {
  $a = mmc_member('a@x.in');
  db()->prepare("UPDATE mkt_workspaces SET status = 'suspended' WHERE id = ?")->execute([$a['ws']]);
  assert_eq(403, mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => 'A campaign for the new year'])['_status']);
  mkt_ws_use($a['ws']); assert_eq(0, mmc_count('mails'));
}
function test_campaign_new_needs_csrf() {
  $a = mmc_member('a@x.in'); unset($GLOBALS['TS_HEADERS_IN']['X-CSRF']);
  assert_eq(403, mkt_mcall('POST /api/mkt/my/campaign-new', ['text' => 'A campaign for the new year'])['_status']);
  mkt_ws_use($a['ws']); assert_eq(0, mmc_count('jobs'));
}
function test_member_campaign_other_member_404() {
  $a = mmc_member('a@x.in', 'Secret Brand'); [$cid, $vid] = mmc_campaign($a['ws'], 'Secret Campaign');
  $b = mmc_member('b@x.in', 'B Co'); mmc_as($b);
  $before = mmc_count('campaigns');
  $out = [];
  $out[] = $r = mmc_get('/api/mkt/my/campaign', ['id' => $cid]); assert_eq(404, $r['_status']); assert_eq('Campaign not found.', $r['msg']);
  $out[] = $r = mmc_get('/api/mkt/my/pack', ['version' => $vid]); assert_eq(404, $r['_status']);
  $out[] = $r = mkt_mcall('POST /api/mkt/my/decide', ['version_id' => $vid, 'action' => 'approve']); assert_eq(404, $r['_status']);
  $out[] = mmc_get('/api/mkt/my/campaigns');
  assert_true(!str_contains(json_encode($out), 'Secret'), 'A leaked');
  assert_eq([], mmc_get('/api/mkt/my/campaigns')['campaigns']);
  mkt_ws_use($a['ws']);
  assert_eq('sent', mkt_row('SELECT status FROM versions WHERE id = ?', [$vid])['status']);
  assert_eq('draft', mkt_row('SELECT status FROM campaigns WHERE id = ?', [$cid])['status']);
  assert_eq(0, mmc_count('act_tokens')); assert_eq(0, mmc_count('jobs'));
}
function test_member_campaign_ids_collide_isolated() {
  $a = mmc_member('a@x.in'); [$ca, $va] = mmc_campaign($a['ws'], 'Alpha Offer');
  $b = mmc_member('b@x.in', 'B Co'); [$cb, $vb] = mmc_campaign($b['ws'], 'Beta Offer');
  assert_eq($ca, $cb); assert_eq($va, $vb);
  mmc_as($a); $r = mmc_get('/api/mkt/my/campaign', ['id' => 1]); assert_eq('Alpha Offer', $r['campaign']['name']);
  assert_true(!str_contains(json_encode(mmc_get('/api/mkt/my/campaigns')), 'Beta'));
  mmc_as($b); $r = mmc_get('/api/mkt/my/campaign', ['id' => 1]); assert_eq('Beta Offer', $r['campaign']['name']);
  $l = mmc_get('/api/mkt/my/campaigns'); assert_eq(['Beta Offer'], array_column($l['campaigns'], 'name'));
  assert_true(!str_contains(json_encode($l), 'Alpha'));
}
function test_member_decide_actor_in_audit() {
  $a = mmc_member('a@x.in'); [, $vid] = mmc_campaign($a['ws'], 'Alpha');
  $r = mkt_mcall('POST /api/mkt/my/decide', ['version_id' => $vid, 'action' => 'reject', 'note' => '']);
  assert_true($r['ok'], json_encode($r));
  $row = db()->query("SELECT actor FROM audit_log WHERE action = 'mkt-reject'")->fetch();
  assert_eq('member:' . $a['id'], $row['actor']);
}
function test_member_job_retry_rules() {
  $a = mmc_member('a@x.in'); mkt_ws_use($a['ws']);
  $failed = mmc_job('render_piece', ['piece_id' => 1], 'failed', 'boom');
  $done = mmc_job('render_piece', ['piece_id' => 2], 'done');
  $pub = mmc_job('publish', ['pub_id' => 1], 'failed', 'x');
  $r = mkt_mcall('POST /api/mkt/my/job-retry', ['id' => $failed]); assert_true($r['ok'], json_encode($r));
  mkt_ws_use($a['ws']); assert_eq('queued', mkt_row('SELECT status FROM jobs WHERE id = ?', [$failed])['status']);
  foreach ([$done, $pub, 9999] as $id) { $r = mkt_mcall('POST /api/mkt/my/job-retry', ['id' => $id]); assert_eq(404, $r['_status'], "job $id"); assert_eq('Job not found.', $r['msg']); }
  mkt_ws_use($a['ws']); assert_eq('failed', mkt_row('SELECT status FROM jobs WHERE id = ?', [$pub])['status']);
  // another workspace's failed job (same id) is not reachable
  $b = mmc_member('b@x.in', 'B Co'); mkt_ws_use($b['ws']); for ($i = 0; $i < 5; $i++) $bj = mmc_job('render_piece', ['piece_id' => 1], 'failed', 'B boom'); // $bj exists only in B
  mmc_as($a); mkt_ws_use($a['ws']); mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE id = $failed");
  assert_eq(404, mkt_mcall('POST /api/mkt/my/job-retry', ['id' => $bj])['_status']);
  mkt_ws_use($b['ws']); assert_eq('failed', mkt_row('SELECT status FROM jobs WHERE id = ?', [$bj])['status']);
}
function test_member_requests_states() {
  $a = mmc_member('a@x.in'); mkt_ws_use($a['ws']);
  [$cid] = mmc_campaign($a['ws'], 'Alpha');
  $d = mmc_mail('mid-done', 'command', 'ok', 'pass', $cid, 'Done one');
  $w = mmc_mail('mid-work', 'command', 'ok', 'pass', null, 'Working one'); mmc_job('make_brief', ['mail_id' => $w], 'running');
  $f = mmc_mail('mid-fail', 'command', 'ok', 'dashboard', null, 'Failed one');
  mmc_job('make_brief', ['mail_id' => $f], 'failed', 'old'); $fj = mmc_job('make_brief', ['mail_id' => $f], 'failed', 'Out of credits: this needs about 40 credits and you have 2.');
  $n = mmc_mail('mid-notice', 'command', 'credits_notice', 'pass', null, 'Noticed one');
  $nj = mmc_job('make_brief', ['mail_id' => $n], 'failed', 'Video limit for this month reached (5).');
  $cl = mmc_mail('mid-clar', 'command', 'ok', 'pass', null, 'Clarify one'); mmc_job('make_brief', ['mail_id' => $cl], 'done');
  mkt_db()->exec("UPDATE mails SET status = 'clarify' WHERE id = $cl");
  $x = mmc_mail('mid-auth', 'ignored', 'no_auth', 'dkim=fail', null, '<b>Spoof</b>');
  mmc_mail('mid-dup', 'ignored', 'duplicate', '', null, 'Dup'); mmc_mail('mid-reply', 'reply', 'ok', 'pass', null, 'Reply');
  $r = mmc_get('/api/mkt/my/campaigns');
  $by = []; foreach ($r['requests'] as $q) $by[$q['subject']] = $q;
  assert_eq(['<b>Spoof</b>', 'Clarify one', 'Noticed one', 'Failed one', 'Working one', 'Done one'], array_column($r['requests'], 'subject'));
  assert_eq('done', $by['Done one']['state']); assert_eq($cid, $by['Done one']['campaign_id']); assert_eq('mail', $by['Done one']['source']);
  assert_eq('working', $by['Working one']['state']);
  assert_eq('clarify', $by['Clarify one']['state']);
  assert_eq('The agent needs one more detail; we mailed you the question. Start a new campaign with that detail added.', $by['Clarify one']['message']);
  $q = $by['Failed one']; assert_eq('failed', $q['state']); assert_eq('dashboard', $q['source']); assert_eq($fj, $q['job_id']);
  assert_true($q['out_of_credits'] === true); assert_true(str_starts_with($q['message'], 'Out of credits'));
  $q = $by['Noticed one']; assert_eq('failed', $q['state']); assert_true($q['out_of_credits'] === true); assert_eq($nj, $q['job_id']); assert_eq('mail', $q['source']);
  $q = $by['<b>Spoof</b>']; assert_eq('refused', $q['state']);
  assert_eq('We could not confirm this mail came from you (DKIM/DMARC). Send it from your registered address, or use New campaign here.', $q['message']);
  foreach (['rate' => 'Daily limit of 20 campaigns reached.', 'reply_cap' => 'Daily limit of 20 replies reached.', 'read_only' => 'Your workspace is read-only.', 'unknown_version' => 'This reply did not match a campaign.'] as $reason => $msg) {
    mmc_mail("mid-$reason", 'ignored', $reason, '', null, "S $reason");
  }
  $by = []; foreach (mmc_get('/api/mkt/my/campaigns')['requests'] as $q) $by[$q['subject']] = $q;
  foreach (['rate' => 'Daily limit of 20 campaigns reached.', 'reply_cap' => 'Daily limit of 20 replies reached.', 'read_only' => 'Your workspace is read-only.', 'unknown_version' => 'This reply did not match a campaign.'] as $reason => $msg)
    assert_eq($msg, $by["S $reason"]['message']);
  assert_true(!isset($by['Dup']) && !isset($by['Reply']));
}
function test_member_campaign_hides_budget_used() {
  $a = mmc_member('a@x.in'); [$cid] = mmc_campaign($a['ws'], 'Alpha');
  mkt_db()->exec('UPDATE campaigns SET budget_used = 1.5');
  $l = mmc_get('/api/mkt/my/campaigns'); assert_eq(1, count($l['campaigns'])); assert_true(!array_key_exists('budget_used', $l['campaigns'][0]));
  $c = mmc_get('/api/mkt/my/campaign', ['id' => $cid]); assert_true(!array_key_exists('budget_used', $c['campaign']));
  assert_true(!str_contains(json_encode([$l, $c]), 'budget_used'));
}
function test_member_campaign_stopped_jobs() {
  $a = mmc_member('a@x.in'); [$cid, $vid, $pid] = mmc_campaign($a['ws'], 'Alpha'); [, , $other] = mmc_campaign($a['ws'], 'Other', 'otherkey12');
  $j1 = mmc_job('render_piece', ['piece_id' => $pid], 'failed', 'Out of credits: need 5');
  $j2 = mmc_job('send_approval', ['version_id' => $vid], 'failed', 'smtp down');
  mmc_job('render_piece', ['piece_id' => $other], 'failed', 'not mine'); mmc_job('render_piece', ['piece_id' => $pid], 'done');
  mmc_job('publish', ['pub_id' => $pid], 'failed', 'pub');
  $s = mmc_get('/api/mkt/my/campaign', ['id' => $cid])['stopped'];
  assert_eq([$j1, $j2], array_column($s, 'job_id')); assert_eq('render_piece', $s[0]['kind']);
  assert_true($s[0]['out_of_credits'] === true); assert_true($s[1]['out_of_credits'] === false); assert_eq('smtp down', $s[1]['error']);
}
function test_member_pack_zip_from_ws_media() {
  $a = mmc_member('a@x.in'); [, $vid] = mmc_campaign($a['ws'], 'Alpha');
  $root = mkt_ws_media_root(); @mkdir("$root/abcdefgh12", 0777, true); file_put_contents("$root/abcdefgh12/p1.png", 'WS1PNG');
  mkt_ws_use(0); $r0 = mkt_ws_media_root(); @mkdir("$r0/abcdefgh12", 0777, true); file_put_contents("$r0/abcdefgh12/p1.png", 'OWNERPNG');
  mkt_ws_use($a['ws']);
  $r = mmc_get('/api/mkt/my/pack', ['version' => $vid]);
  $t = $r['_text']; $f = tempnam(sys_get_temp_dir(), 'z'); file_put_contents($f, $t->text);
  $z = new ZipArchive(); $z->open($f); $names = []; for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i);
  assert_true(in_array('01-ig_post/p1.png', $names, true), json_encode($names));
  assert_eq('WS1PNG', $z->getFromName('01-ig_post/p1.png')); $z->close(); unlink($f);
}
function test_brand_post_partial_update() {
  $a = mmc_member('a@x.in'); mkt_ws_use($a['ws']);
  foreach (['brand_color1' => '#112233', 'brand_color2' => '#445566', 'cta_text' => ''] as $k => $v) mkt_setting_set($k, $v);
  $r = mkt_mcall('POST /api/mkt/my/brand', ['tone' => 'calm']);
  assert_true($r['ok'], json_encode($r));
  mkt_ws_use($a['ws']);
  assert_eq('calm', mkt_setting('tone')); assert_eq('A Co', mkt_setting('brand_name'));
  assert_eq('#112233', mkt_setting('brand_color1')); assert_eq('#445566', mkt_setting('brand_color2'));
  $r = mkt_mcall('POST /api/mkt/my/brand', ['brand_color1' => 'red']); assert_eq(422, $r['_status']);
  assert_eq(422, mkt_mcall('POST /api/mkt/my/brand', ['brand_name' => 'A'])['_status']);
  mkt_ws_use($a['ws']); assert_eq('#112233', mkt_setting('brand_color1'));
}
function test_member_decide_errors_422_409() {
  $a = mmc_member('a@x.in'); [, $vid] = mmc_campaign($a['ws'], 'Alpha');
  $r = mkt_mcall('POST /api/mkt/my/decide', ['version_id' => $vid, 'action' => 'bogus']); assert_eq(422, $r['_status']); assert_eq(false, $r['ok']);
  $r = mkt_mcall('POST /api/mkt/my/decide', ['version_id' => $vid, 'action' => 'changes', 'note' => 'x']); assert_eq(422, $r['_status']);
  assert_true(mkt_mcall('POST /api/mkt/my/decide', ['version_id' => $vid, 'action' => 'reject'])['ok']);
  $r = mkt_mcall('POST /api/mkt/my/decide', ['version_id' => $vid, 'action' => 'approve']); assert_eq(409, $r['_status']);
}
