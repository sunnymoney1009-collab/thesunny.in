<?php
// Publication rows: enqueue on approve, state rules (Task 3).

function pub_setup(): array {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  $GLOBALS['TS_MAIL_FAKE'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com');
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, created_at) VALUES ('Diwali GST', 'draft', 1, 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')");
  $vid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO pieces (version_id, format) VALUES ($vid, 'ig_post'), ($vid, 'ig_reel'), ($vid, 'yt_short'), ($vid, 'fb_post'), ($vid, 'banner')");
  return [$cid, $vid, act_issue($vid)];
}
function pub_count(string $where = '1=1'): int { return (int)mkt_db()->query("SELECT COUNT(*) FROM publications WHERE $where")->fetchColumn(); }
function pub_jobs(): int { return (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn(); }
function pub_status(int $id): string { return (string)mkt_db()->query("SELECT status FROM publications WHERE id = $id")->fetchColumn(); }
function pub_first(string $status = 'queued'): int { return (int)mkt_db()->query("SELECT id FROM publications WHERE status = '$status' ORDER BY id LIMIT 1")->fetchColumn(); }

function test_pub_enqueue_on_mail_approve() {
  [, , $t] = pub_setup();
  assert_eq(true, act_do($t['approve'])['ok']);
  assert_eq(4, pub_count("status = 'queued'")); assert_eq(1, pub_count("status = 'by_hand'")); assert_eq(4, pub_jobs());
  $bh = mkt_db()->query("SELECT note FROM publications WHERE status = 'by_hand'")->fetchColumn();
  assert_eq('Post by hand: no API for this format', $bh);
  assert_eq(['ig_image', 'ig_reel', 'yt_upload', 'fb_photo'], mkt_db()->query("SELECT target FROM publications WHERE status = 'queued' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
}
function test_pub_enqueue_on_dashboard_approve() {
  [, $vid] = pub_setup();
  assert_eq(true, mkt_decide($vid, 'approve', '')['ok']);
  assert_eq(4, pub_count("status = 'queued'")); assert_eq(1, pub_count("status = 'by_hand'")); assert_eq(4, pub_jobs());
}
function test_pub_reject_or_changes_create_no_rows() {
  [, , $t] = pub_setup();
  act_do($t['reject']);
  assert_eq(0, pub_count()); assert_eq(0, pub_jobs());
  [, , $t2] = pub_setup();
  act_do($t2['changes'], 'please change the headline');
  assert_eq(0, pub_count());
}
function test_pub_double_approve_is_idempotent() {
  [, $vid, $t] = pub_setup();
  act_do($t['approve']);
  assert_eq(0, pub_enqueue($vid));
  assert_eq(5, pub_count()); assert_eq(4, pub_jobs());
}
function test_pub_claim_skips_when_campaign_rejected() {
  [$cid, , $t] = pub_setup();
  act_do($t['approve']);
  mkt_db()->exec("UPDATE campaigns SET status = 'rejected' WHERE id = $cid");
  $id = pub_first();
  assert_eq(null, pub_claim($id));
  assert_eq('skipped', pub_status($id));
  assert_eq('campaign rejected', mkt_db()->query("SELECT note FROM publications WHERE id = $id")->fetchColumn());
}
function test_pub_skips_when_newer_version_exists() {
  [$cid, , $t] = pub_setup();
  act_do($t['approve']);
  mkt_db()->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 2, 'sent')");
  mkt_db()->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid");
  $id = pub_first();
  assert_eq(null, pub_claim($id));
  assert_eq('skipped', pub_status($id));
  assert_eq('version not current', mkt_db()->query("SELECT note FROM publications WHERE id = $id")->fetchColumn());
}
function test_pub_claim_posts_while_v1_still_current() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $id = pub_first();
  $row = pub_claim($id);
  assert_eq('posting', pub_status($id));
  assert_eq('ig_post', $row['format']); assert_eq('Diwali GST', $row['name']);
  assert_eq(null, pub_claim($id)); // a second worker gets nothing
  assert_eq('posting', pub_status($id));
}
function test_pub_claim_never_reposts() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $id = pub_first();
  pub_claim($id); pub_done($id, 'r1', 'https://x/1');
  assert_eq(null, pub_claim($id));
  assert_eq('posted', pub_status($id));
}
function test_pub_fail_retry_policy() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $id = pub_first(); $jobs = pub_jobs();
  assert_eq('queued', pub_fail($id, 'boom EAAabc123')); assert_eq('queued', pub_fail($id, 'boom'));
  assert_eq('failed', pub_fail($id, 'boom'));
  assert_eq(3, (int)mkt_db()->query("SELECT tries FROM publications WHERE id = $id")->fetchColumn());
  assert_eq($jobs + 2, pub_jobs());
  assert_true(!str_contains((string)mkt_db()->query("SELECT error FROM publications WHERE id = $id")->fetchColumn(), 'EAA'));
  $id2 = pub_first();
  assert_eq('queued', pub_fail($id2, 'rate', false, 3600));
  assert_eq(0, (int)mkt_db()->query("SELECT tries FROM publications WHERE id = $id2")->fetchColumn());
  assert_eq(now() + 3600, (int)mkt_db()->query("SELECT MAX(run_at) FROM jobs WHERE kind = 'publish'")->fetchColumn());
}
function test_pub_cancel_and_retry_rules() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $a = pub_first();
  pub_claim($a); pub_done($a, 'r', 'u');
  assert_eq(false, pub_cancel($a)['ok']);
  $b = pub_first();
  assert_eq(false, pub_retry($b)['ok']);
  assert_eq(true, pub_cancel($b)['ok']); assert_eq('cancelled', pub_status($b));
  $c = pub_first();
  pub_fail($c, 'x'); pub_fail($c, 'x'); pub_fail($c, 'x');
  assert_eq('failed', pub_status($c));
  $jobs = pub_jobs();
  assert_eq(true, pub_retry($c)['ok']);
  assert_eq('queued', pub_status($c)); assert_eq($jobs + 1, pub_jobs());
  assert_eq(0, (int)mkt_db()->query("SELECT tries FROM publications WHERE id = $c")->fetchColumn());
}
function test_pub_campaign_final() {
  [$cid, , $t] = pub_setup();
  act_do($t['approve']);
  assert_eq(false, pub_campaign_final($cid));
  $ids = mkt_db()->query("SELECT id FROM publications WHERE status = 'queued'")->fetchAll(PDO::FETCH_COLUMN);
  pub_claim((int)$ids[0]);
  assert_eq(false, pub_campaign_final($cid));
  pub_done((int)$ids[0], 'r', 'u'); pub_skip((int)$ids[1], 'not connected'); pub_by_hand((int)$ids[2], 'no'); 
  assert_eq(false, pub_campaign_final($cid));
  pub_cancel((int)$ids[3]);
  assert_eq(true, pub_campaign_final($cid));
  assert_eq(5, count(pub_rows($cid))); assert_eq('ig_post', pub_rows($cid)[0]['format']);
}

function test_pub_reap_stale_posting() {
  [$cid, , $t] = pub_setup();
  act_do($t['approve']);
  $ids = mkt_db()->query("SELECT id FROM publications WHERE status = 'queued'")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($ids as $i => $id) { pub_claim((int)$id); }
  $old = (int)$ids[0]; $fresh = (int)$ids[1];
  mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 901) . " WHERE id = $old");
  mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 100) . " WHERE id = $fresh");
  mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 100) . ' WHERE id IN (' . (int)$ids[2] . ',' . (int)$ids[3] . ')');
  assert_eq(1, pub_reap_stale());
  assert_eq('failed', pub_status($old)); assert_eq('posting', pub_status($fresh));
  assert_eq('Interrupted while posting: check the account, then Retry', mkt_db()->query("SELECT note FROM publications WHERE id = $old")->fetchColumn());
  assert_eq(0, (int)mkt_db()->query("SELECT tries FROM publications WHERE id = $old")->fetchColumn());
  assert_eq(null, pub_claim($fresh)); // still posting, untouched
  assert_eq(false, pub_campaign_final($cid)); // others still posting
  foreach ([$fresh, (int)$ids[2], (int)$ids[3]] as $id) pub_done($id, 'r', 'u');
  assert_eq('failed', pub_status($old));
  assert_eq(true, pub_campaign_final($cid)); // by_hand + posted + failed: all terminal
}
function test_pub_claim_reaps_stale_first() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $a = pub_first(); pub_claim($a);
  mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 901) . " WHERE id = $a");
  $b = pub_first(); pub_claim($b);
  assert_eq('failed', pub_status($a)); assert_eq('posting', pub_status($b));
}
function test_pub_state_changes_never_overwrite_posted_or_cancelled() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $a = pub_first(); pub_claim($a); pub_done($a, 'r1', 'u');
  pub_skip($a, 'x'); pub_by_hand($a, 'x'); assert_eq('posted', pub_fail($a, 'x'));
  pub_done($a, 'r2', 'u2');
  assert_eq('posted', pub_status($a));
  assert_eq('r1', mkt_db()->query("SELECT remote_id FROM publications WHERE id = $a")->fetchColumn());
  $b = pub_first(); pub_cancel($b);
  pub_skip($b, 'x'); pub_done($b, 'r', 'u'); assert_eq('cancelled', pub_fail($b, 'x'));
  assert_eq('cancelled', pub_status($b));
}

function test_pub_reap_stale_never_reaps_a_row_that_has_a_remote_id() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $a = pub_first(); $b = pub_first('queued');
  pub_claim($a);
  $b = (int)mkt_db()->query("SELECT id FROM publications WHERE status = 'queued' ORDER BY id LIMIT 1")->fetchColumn(); pub_claim($b);
  mkt_db()->exec("UPDATE publications SET remote_id = 'LIVE123', permalink = 'https://example.com/p/1', updated_at = " . (now() - 2000) . " WHERE id = $a");
  mkt_db()->exec('UPDATE publications SET updated_at = ' . (now() - 2000) . " WHERE id = $b");
  assert_eq(2, pub_reap_stale());
  $ra = mkt_db()->query("SELECT status, note, remote_id FROM publications WHERE id = $a")->fetch();
  assert_eq('failed', $ra['status']); assert_eq('LIVE123', $ra['remote_id']);
  assert_true(str_starts_with($ra['note'], MKT_PUB_SAVED_FAIL) && str_contains($ra['note'], 'https://example.com/p/1'), $ra['note']);
  assert_true(!str_contains($ra['note'], 'Interrupted'), 'a live post is never shown as Interrupted');
  assert_eq(MKT_PUB_INTERRUPTED, mkt_db()->query("SELECT note FROM publications WHERE id = $b")->fetchColumn(), 'a row without a remote id is reaped as before');
  assert_eq(false, pub_retry($a)['ok'], 'Retry refused: it is live');
  // without a permalink the post id is named
  $c = (int)mkt_db()->query("SELECT id FROM publications WHERE status = 'queued' ORDER BY id LIMIT 1")->fetchColumn(); pub_claim($c);
  mkt_db()->exec("UPDATE publications SET remote_id = 'ID-77', updated_at = " . (now() - 2000) . " WHERE id = $c");
  assert_eq(1, pub_reap_stale());
  assert_eq(MKT_PUB_SAVED_FAIL . ' Post id: ID-77', mkt_db()->query("SELECT note FROM publications WHERE id = $c")->fetchColumn());
}
function test_pub_retry_accepts_only_the_not_connected_skip_note() {
  [, , $t] = pub_setup();
  act_do($t['approve']);
  $ids = array_map('intval', mkt_db()->query("SELECT id FROM publications WHERE status = 'queued' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
  $set = fn(int $id, string $note) => mkt_db()->prepare("UPDATE publications SET status = 'skipped', note = ? WHERE id = ?")->execute([$note, $id]);
  $set($ids[0], MKT_PUB_NOT_CONNECTED); $set($ids[1], MKT_PUB_NOT_CONNECTED . ' (Instagram)');
  $set($ids[2], 'version not current'); $set($ids[3], 'not connected at all'); // only the exact reasons
  assert_eq([true, true, false, false], [pub_retry($ids[0])['ok'], pub_retry($ids[1])['ok'], pub_retry($ids[2])['ok'], pub_retry($ids[3])['ok']]);
  assert_eq(['queued', 'queued', 'skipped', 'skipped'], array_map('pub_status', array_slice($ids, 0, 4)));
  assert_eq([null], array_unique(array_map(fn($i) => mkt_db()->query("SELECT note FROM publications WHERE id = $i")->fetchColumn() ?: null, [$ids[0], $ids[1]])));
}
function test_publish_status_of_a_campaign() {
  assert_eq(null, mkt_publish_status([]));
  assert_eq(null, mkt_publish_status(['cancelled']));
  assert_eq('posting', mkt_publish_status(['posted', 'queued']));
  assert_eq('posting', mkt_publish_status(['failed', 'posting']));
  assert_eq('posted', mkt_publish_status(['posted', 'by_hand']));
  assert_eq('posted', mkt_publish_status(['by_hand', 'posted', 'cancelled']));
  assert_eq('partly posted', mkt_publish_status(['posted', 'failed']));
  assert_eq('partly posted', mkt_publish_status(['by_hand', 'skipped']));
  assert_eq('partly posted', mkt_publish_status(['failed']));
}

// ---------- M4 Task 4: member approve gives post-by-hand pieces and the summary at once ----------
function test_member_approve_by_hand_and_summary() {
  $m = mkt_test_member('pub-a@x.in'); $w = mkt_ws_create($m['id'], 'Acme Tools'); mkt_ws_use($w);
  mkt_setting_set('brand_name', 'Acme Tools');
  [$cid, $vid, $t] = pub_setup();
  $key = str_repeat('cd', 16);
  mkt_db()->exec("UPDATE campaigns SET media_key = '$key' WHERE id = $cid");
  mkt_db()->exec("UPDATE pieces SET files_json = '{\"image\":\"v1/p' || id || '.png\",\"thumb\":\"v1/p' || id || '-thumb.jpg\"}' WHERE version_id = $vid");
  $GLOBALS['TS_MAIL_FAKE'] = [];
  $r = act_do($t['approve']);
  assert_eq(true, $r['ok']); assert_eq('approve', $r['action']);
  assert_eq(5, pub_count()); assert_eq(5, pub_count("status = 'by_hand'"));
  // M5: unmapped formats (banner) get the owner's note; mapped ones wait for the platform review
  assert_eq([MKT_PUB_MEMBER_HAND, 'Post by hand: no API for this format'], array_values(array_unique(mkt_db()->query('SELECT note FROM publications ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))));
  assert_eq(0, pub_jobs(), 'no publish job');
  $sum = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($x) => str_contains($x[1], 'Ready to post by hand:')));
  assert_eq(1, count($sum), 'one summary mail');
  assert_eq('pub-a@x.in', $sum[0][0]);
  assert_true(str_starts_with($sum[0][1], 'AI Marketing Agent – Ready to post by hand: Diwali GST '), $sum[0][1]);
  assert_true(str_contains($sum[0][4], '<h2 style="margin:0 0 12px">Ready to post by hand: Diwali GST</h2>'), 'html heading');
  assert_eq(0, count(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($x) => str_contains($x[1], 'Posted:'))), 'never "Posted" for a member');
  assert_true(str_starts_with($sum[0][2], 'Your pieces for Diwali GST are ready to post by hand.'), $sum[0][2]);
  assert_true(!str_contains($sum[0][2], 'Posting finished'), 'no posting-finished line');
  assert_true(str_contains($sum[0][2], 'Post by hand'), 'by hand text');
  assert_true(str_contains($sum[0][2], "https://thesunny.in/mkt-media/w$w/$key/v1/"), 'member media links');
  assert_true(str_contains($sum[0][1], "[MA$w-{$cid}v1]"), $sum[0][1]);
  assert_true(mkt_db()->query("SELECT publish_summary_at FROM campaigns WHERE id = $cid")->fetchColumn() !== null, 'summary stamped');
  foreach ($GLOBALS['TS_MAIL_FAKE'] as $x) assert_eq('pub-a@x.in', $x[0]);
  mkt_ws_use(0);
}
