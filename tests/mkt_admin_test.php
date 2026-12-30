<?php
// Marketing dashboard API (Task 11): admin-only reads, audited writes, write-only secrets, decide = act path, music upload.

function mktadm_get(string $path, array $q = []): array { $_GET = $q; return call('route', 'GET', $path); }
function mktadm_post(string $path, array $b = []): array { $GLOBALS['TS_BODY'] = $b; return call('route', 'POST', $path); }
// a campaign with one version (default 'sent', current) holding two pieces; returns [cid, vid, [pid1, pid2]]
function mktadm_setup(string $vstatus = 'sent'): array {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  $GLOBALS['TS_MAIL_FAKE'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com');
  $media = $GLOBALS['TS_UPL_ROOT'] . '/media'; putenv("TS_MKT_MEDIA=$media");
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, created_at, media_key) VALUES ('Diwali GST', 'draft', 1, 1, 'abc123abc123abc123abc123abc123ab')");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, '$vstatus')");
  $vid = (int)$db->lastInsertId();
  $dir = "$media/abc123abc123abc123abc123abc123ab/v1"; mkdir($dir, 0777, true);
  file_put_contents("$dir/p1.png", 'PNGDATA'); file_put_contents("$media/secret.txt", 'outside');
  $f1 = json_encode(['image' => 'v1/p1.png', 'thumb' => '../secret.txt']);
  $db->exec("INSERT INTO pieces (version_id, platform, format, caption, hashtags, files_json, slot_at) VALUES ($vid, 'instagram', 'ig_post', 'Cap one', '#a', '$f1', " . strtotime('2027-01-20 18:00 Asia/Kolkata') . "), ($vid, 'facebook', 'fb_post', 'Cap two', '', '[]', NULL)");
  $p1 = (int)$db->query("SELECT id FROM pieces WHERE version_id = $vid ORDER BY id LIMIT 1")->fetchColumn();
  return [$cid, $vid, [$p1, $p1 + 1]];
}

function test_mktadm_routes_require_admin() {
  mktadm_setup();
  $n = 0;
  foreach (array_keys(routes()) as $k) {
    if (strpos($k, ' /api/mkt/') === false || str_ends_with($k, '/api/mkt/act') || str_contains($k, '/api/mkt/oauth/') || $k === 'GET /api/mkt/deletion-status' || $k === 'POST /api/mkt/meta/data-deletion') continue; // oauth routes check the admin themselves (see mkt_connect_test); the deletion routes are open (see mkt_deletion_test)
    $n++; [$m, $p] = explode(' ', $k, 2);
    assert_eq(401, call('route', $m, $p)['_status'], "$k must need the owner session");
  }
  assert_true($n >= 19, "only $n mkt routes found");
}
function test_mktadm_get_routes_work_when_logged_in() {
  [$cid, $vid] = mktadm_setup(); admin_in();
  $o = mktadm_get('/api/mkt/overview');
  assert_eq([true, 1, 2, 0, 1, 0, 0], [$o['ok'], $o['campaigns'], $o['pieces'], $o['videos'], $o['pending'], $o['approved'], $o['failed_jobs']]);
  assert_true(isset($o['spend_usd_month'], $o['budget_left_usd']));
  assert_eq(1, count(mktadm_get('/api/mkt/campaigns', ['status' => 'pending'])['campaigns']));
  assert_eq(0, count(mktadm_get('/api/mkt/campaigns', ['status' => 'approved'])['campaigns']));
  $c = mktadm_get('/api/mkt/campaign', ['id' => $cid]);
  assert_eq(true, $c['versions'][0]['editable']);
  assert_eq('https://thesunny.in/mkt-media/abc123abc123abc123abc123abc123ab/v1/p1.png', $c['versions'][0]['pieces'][1]['media']['image']);
  assert_true(!isset($c['versions'][0]['pieces'][1]['media']['thumb']), 'path traversal in files_json is never turned into a URL');
  assert_eq(1, count(mktadm_get('/api/mkt/calendar', ['month' => '2027-01'])['items']));
  assert_eq(0, count(mktadm_get('/api/mkt/calendar', ['month' => '2027-02'])['items']));
  assert_eq(false, mktadm_get('/api/mkt/calendar', ['month' => 'x'])['ok']);
  foreach (['mails', 'kb', 'assets', 'events', 'jobs'] as $p) assert_eq(true, mktadm_get("/api/mkt/$p")['ok'], $p);
}

function test_mktadm_posts_audited() {
  $map = array_keys(mkt_post_routes()); $n = 0;
  foreach (array_keys(routes()) as $k) {
    if (strpos($k, 'POST /api/mkt/') !== 0 || $k === 'POST /api/mkt/act' || $k === 'POST /api/mkt/meta/data-deletion' || strpos($k, 'POST /api/mkt/my/') === 0) continue;
    $n++; assert_true(in_array(substr($k, 5), $map, true), "$k not in mkt_post_routes");
  }
  assert_eq(count($map), $n);
  [, $vid, [$p1]] = mktadm_setup(); admin_in();
  assert_eq(true, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'caption' => 'New'])['ok']);
  assert_eq(true, mktadm_post('/api/mkt/kb-refresh')['ok']);
  $rows = db()->query("SELECT action, target FROM audit_log WHERE action LIKE 'mkt-%' ORDER BY id")->fetchAll();
  assert_eq(['mkt-piece-save', 'mkt-kb-refresh'], array_column($rows, 'action'));
  assert_eq("piece_id=$p1", $rows[0]['target']);
  // CSRF is enforced like every admin POST
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad'];
  assert_eq(403, mktadm_post('/api/mkt/kb-refresh')['_status']);
}

function test_mktadm_settings_secrets_write_only() {
  mktadm_setup(); admin_in();
  $r = mktadm_post('/api/mkt/settings', ['anthropic_key' => 'sk-ant-SECRETVALUE123', 'openai_key' => 'sk-openaiSECRET456', 'budget_inr_month' => 5000]);
  assert_eq(true, $r['ok']);
  $g = mktadm_get('/api/mkt/settings');
  assert_eq([true, true, false], [$g['settings']['anthropic_key_set'], $g['settings']['openai_key_set'], $g['settings']['gemini_key_set']]);
  assert_eq('5000', $g['settings']['budget_inr_month']);
  $json = json_encode($g);
  foreach (['SECRETVALUE', 'SECRET456'] as $s) assert_true(strpos($json, $s) === false, 'secret leaked');
  assert_true(!array_key_exists('anthropic_key', $g['settings']), 'no raw key field');
  assert_eq('sk-ant-SECRETVALUE123', mkt_secret_get('anthropic_key'));
  // a second save without keys keeps them
  mktadm_post('/api/mkt/settings', ['brand_line' => 'Brand']);
  assert_eq(true, mktadm_get('/api/mkt/settings')['settings']['anthropic_key_set']);
  // stored encrypted, not in clear
  $raw = (string)mkt_db()->query("SELECT value FROM settings WHERE key = 'secret:anthropic_key'")->fetchColumn();
  assert_true(strpos($raw, 'SECRETVALUE') === false);
}
function test_mktadm_owner_emails_validated() {
  mktadm_setup(); admin_in();
  $r = mktadm_post('/api/mkt/settings', ['owner_emails' => ' Boss@Example.COM , second@example.com,boss@example.com ']);
  assert_eq(true, $r['ok']); assert_eq('boss@example.com,second@example.com', mkt_setting('owner_emails'));
  foreach (['', 'notanemail', 'a@b.co,bad', 'a@b.co,b@b.co,c@b.co,d@b.co,e@b.co,f@b.co'] as $bad) {
    assert_eq(false, mktadm_post('/api/mkt/settings', ['owner_emails' => $bad])['ok'], "'$bad'");
  }
  assert_eq('boss@example.com,second@example.com', mkt_setting('owner_emails'), 'bad input changes nothing');
}
function test_mktadm_settings_bounds() {
  mktadm_setup(); admin_in();
  foreach ([['budget_inr_month', 99], ['budget_inr_month', 100001], ['usd_inr', 49], ['usd_inr', 151], ['text_provider', 'openai'], ['image_provider', 'claude'],
            ['voice_provider', 'claude'], ['claude_model', 'gpt-5'], ['default_lang', 'fr'], ['anthropic_key', 'short']] as [$k, $v])
    assert_eq(false, mktadm_post('/api/mkt/settings', [$k => $v])['ok'], "$k=$v");
  assert_eq(true, mktadm_post('/api/mkt/settings', ['budget_inr_month' => 100, 'usd_inr' => 150, 'text_provider' => 'gemini', 'image_provider' => 'gemini', 'voice_provider' => 'gemini', 'claude_model' => 'claude-sonnet-5-5', 'default_lang' => 'hi'])['ok']);
  assert_eq(['100', '150', 'gemini', 'claude-sonnet-5-5'], [mkt_setting('budget_inr_month'), mkt_setting('usd_inr'), mkt_setting('text_provider'), mkt_setting('claude_model')]);
}

function test_mktadm_decide_matches_act_behaviour() {
  [$cid, $vid] = mktadm_setup(); admin_in();
  $mail = act_issue($vid);                       // an emailed link
  $r = mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'approve', 'note' => '']);
  assert_eq([true, 'done'], [$r['ok'], $r['state']]);
  $v = mkt_db()->query("SELECT status, decision FROM versions WHERE id = $vid")->fetch();
  assert_eq(['approved', 'approve'], [$v['status'], $v['decision']]);
  assert_eq('approved', mkt_db()->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
  assert_eq('used', act_get($mail['approve'])['state'], 'emailed link is dead after the dashboard decision');
  assert_eq(false, mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'reject'])['ok']);
  assert_eq('approved', mkt_db()->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
}
function test_mktadm_decide_changes_needs_note_and_queues_revise() {
  [, $vid] = mktadm_setup(); admin_in();
  assert_eq(false, mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'changes', 'note' => ''])['ok']);
  assert_eq(false, mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'bogus'])['ok']);
  assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq(true, mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'changes', 'note' => 'Shorter please'])['ok']);
  $j = mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'revise'")->fetchColumn();
  assert_eq(['version_id' => $vid, 'note' => 'Shorter please'], json_decode($j, true));
}
function test_mktadm_decide_refused_keeps_mailed_links() {
  [, $vid] = mktadm_setup('replaced'); admin_in();
  $t = act_issue($vid);
  $r = mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'approve']);
  assert_eq(false, $r['ok']);
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM act_tokens WHERE used_at IS NULL AND expires > " . now() . " AND action = 'approve'")->fetchColumn(), 'a refused decision must not retire the mailed link');
}
function test_mktadm_piece_regenerate_scoped_revise() {
  [, $vid, [$p1, $p2]] = mktadm_setup(); admin_in();
  assert_eq(false, mktadm_post('/api/mkt/piece-regenerate', ['piece_id' => $p2, 'note' => ' '])['ok']);
  $r = mktadm_post('/api/mkt/piece-regenerate', ['piece_id' => $p2, 'note' => 'Make it funnier']);
  assert_eq(true, $r['ok']);
  $j = json_decode((string)mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'revise'")->fetchColumn(), true);
  assert_eq(['version_id' => $vid, 'note' => 'Only change piece #0: Make it funnier'], $j, 'piece numbers follow slot_at, id (the unscheduled piece first), as in the approval mail');
  assert_eq('changes_requested', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
  assert_eq(false, mktadm_post('/api/mkt/piece-regenerate', ['piece_id' => $p1, 'note' => 'again'])['ok'], 'no second request on a decided version');
}

function test_mktadm_piece_save_refused_on_approved_version() {
  [, $vid, [$p1]] = mktadm_setup('approved'); admin_in();
  $r = mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'caption' => 'Hacked']);
  assert_eq(false, $r['ok']);
  assert_eq('Cap one', mkt_db()->query("SELECT caption FROM pieces WHERE id = $p1")->fetchColumn());
}
function test_mktadm_piece_save_validation() {
  [, , [$p1]] = mktadm_setup(); admin_in();
  assert_eq(false, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'caption' => str_repeat('a', 2201)])['ok']);
  assert_eq(false, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'hashtags' => array_map(fn($i) => "t$i", range(1, 31))])['ok']);
  assert_eq(false, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'slot_at' => 'not a date at all'])['ok']);
  assert_eq(false, mktadm_post('/api/mkt/piece-save', ['piece_id' => 9999, 'caption' => 'x'])['ok']);
  assert_eq(false, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1])['ok']);
  assert_eq(true, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'caption' => str_repeat('a', 2200), 'hashtags' => '#x, y  #x', 'slot_at' => '2027-02-01 09:30'])['ok']);
  $p = mkt_db()->query("SELECT * FROM pieces WHERE id = $p1")->fetch();
  assert_eq(['#x #y', strtotime('2027-02-01 09:30 Asia/Kolkata'), 2200], [$p['hashtags'], (int)$p['slot_at'], mb_strlen($p['caption'])]);
}
function test_mktadm_piece_save_refused_on_replaced_version() {
  [$cid, , [$p1]] = mktadm_setup(); admin_in();
  mkt_db()->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid");
  assert_eq(false, mktadm_post('/api/mkt/piece-save', ['piece_id' => $p1, 'caption' => 'x'])['ok']);
}

function test_mktadm_job_retry_only_failed() {
  mktadm_setup(); admin_in();
  $a = job_add('render_piece', ['piece_id' => 1]); $b = job_add('render_piece', ['piece_id' => 2]);
  mkt_db()->exec("UPDATE jobs SET status = 'failed', tries = 3, error = 'boom' WHERE id = $b");
  $r = mktadm_post('/api/mkt/job-retry', ['id' => $a]);
  assert_eq([false, 'Only failed jobs can be retried'], [$r['ok'], $r['msg']]);
  assert_eq(true, mktadm_post('/api/mkt/job-retry', ['id' => $b])['ok']);
  $j = mkt_db()->query("SELECT status, tries FROM jobs WHERE id = $b")->fetch();
  assert_eq(['queued', 0], [$j['status'], (int)$j['tries']]);
  assert_eq(false, mktadm_post('/api/mkt/job-retry', ['id' => 999])['ok']);
}
function test_mktadm_kb_refresh_queues_one_job() {
  mktadm_setup(); admin_in();
  mktadm_post('/api/mkt/kb-refresh'); mktadm_post('/api/mkt/kb-refresh');
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh'")->fetchColumn());
}

function mktadm_tmp(string $bytes): string { $f = $GLOBALS['TS_UPL_ROOT'] . '/src/' . bin2hex(random_bytes(4)); file_put_contents($f, $bytes); return $f; }
function test_mktadm_music_upload_type_and_size() {
  mktadm_setup(); admin_in();
  $mp3 = "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat("\xFF\xFB\x90\x64\x00", 400);
  $r = mkt_music_store(mktadm_tmp($mp3), strlen($mp3), 'My Song!.mp3');
  assert_eq(true, $r['ok'], json_encode($r));
  assert_true((bool)preg_match('~^music/[a-f0-9]{24}\.mp3$~', $r['path']));
  assert_true(is_file(mkt_admin_media_root() . '/' . $r['path']));
  $a = mkt_db()->query("SELECT kind, name, path FROM assets")->fetch();
  assert_eq(['music', 'My Song.mp3' === $a['name'] ? 'My Song.mp3' : 'My Song', $r['path']], [$a['kind'], $a['name'], $a['path']]);
  $m4a = "\x00\x00\x00\x20ftypM4A \x00\x00\x00\x00M4A mp42isom" . str_repeat("\x00", 200);
  assert_eq(true, mkt_music_store(mktadm_tmp($m4a), strlen($m4a), 'x.m4a')['ok']);
  $png = "\x89PNG\r\n\x1a\n" . str_repeat("\x00", 100);
  assert_eq(false, mkt_music_store(mktadm_tmp($png), strlen($png), 'x.mp3')['ok'], 'wrong type with an mp3 name');
  $php = "<?php echo 1;";
  assert_eq(false, mkt_music_store(mktadm_tmp($php), strlen($php), 'x.mp3')['ok']);
  $big = mktadm_tmp($mp3 . str_repeat('A', MKT_MUSIC_MAX));
  assert_eq(false, mkt_music_store($big, filesize($big), 'big.mp3')['ok'], 'over 15 MB');
  assert_eq(2, (int)mkt_db()->query('SELECT COUNT(*) FROM assets')->fetchColumn());
  // the route refuses a path that is not a real HTTP upload
  $_FILES = ['file' => ['name' => 'a.mp3', 'tmp_name' => mktadm_tmp($mp3), 'error' => 0, 'size' => strlen($mp3)]];
  assert_eq(false, mktadm_post('/api/mkt/music-upload', [])['ok']);
  $_FILES = [];
}
function test_mktadm_asset_delete_stays_inside_media_root() {
  mktadm_setup(); admin_in();
  $root = mkt_admin_media_root(); mkdir("$root/music", 0777, true);
  file_put_contents("$root/music/a.mp3", 'x');
  $db = mkt_db();
  $db->exec("INSERT INTO assets (kind, name, path, created_at) VALUES ('music', 'a', 'music/a.mp3', 1)");
  $good = (int)$db->lastInsertId();
  $db->exec("INSERT INTO assets (kind, name, path, created_at) VALUES ('music', 'evil', '../secret.txt', 1)");
  $evil = (int)$db->lastInsertId();
  assert_eq(true, mktadm_post('/api/mkt/asset-delete', ['id' => $good])['ok']);
  assert_true(!is_file("$root/music/a.mp3"));
  assert_eq(true, mktadm_post('/api/mkt/asset-delete', ['id' => $evil])['ok']);
  assert_true(is_file("$root/secret.txt"), 'file outside the media root must survive');
  assert_eq(0, (int)$db->query('SELECT COUNT(*) FROM assets')->fetchColumn());
  assert_eq(false, mktadm_post('/api/mkt/asset-delete', ['id' => 999])['ok']);
}

function test_mktadm_pack_zip_stays_inside_media_folder() {
  if (!class_exists('ZipArchive')) return;
  [, $vid] = mktadm_setup(); admin_in();
  try { mktadm_get('/api/mkt/pack', ['version' => $vid]); assert_true(false, 'expected a zip'); }
  catch (TextOut $t) {
    assert_eq('application/zip', $t->type);
    assert_true(str_contains($t->headers['Content-Disposition'], 'campaign-1-v1.zip'));
    $f = tempnam(sys_get_temp_dir(), 'z'); file_put_contents($f, $t->text);
    $z = new ZipArchive(); $z->open($f);
    $names = []; for ($i = 0; $i < $z->numFiles; $i++) $names[] = $z->getNameIndex($i);
    $z->close(); unlink($f);
    assert_true(in_array('02-ig_post/p1.png', $names, true), json_encode($names));
    assert_true(in_array('02-ig_post/caption.txt', $names, true));
    assert_true(in_array('01-fb_post/caption.txt', $names, true));
    foreach ($names as $n) assert_true(strpos($n, 'secret') === false, 'file outside the campaign folder leaked into the zip');
  }
  assert_eq(404, mktadm_get('/api/mkt/pack', ['version' => 999])['_status']);
}
function test_mktadm_decide_bad_changes_note_keeps_mailed_links() {
  [, $vid, [, $p2]] = mktadm_setup(); admin_in();
  $t = act_issue($vid);
  foreach (['', ' a ', str_repeat('x', 2001)] as $bad) assert_eq(false, mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'changes', 'note' => $bad])['ok']);
  assert_eq(false, mktadm_post('/api/mkt/piece-regenerate', ['piece_id' => $p2, 'note' => ' '])['ok']);
  assert_eq('ready', act_get($t['approve'])['state'], 'mailed link still works after refused changes');
  assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
}

function test_mktadm_ai_calls_paged_latest_first() {
  mktadm_setup();
  for ($i = 1; $i <= 55; $i++) { $GLOBALS['TS_NOW'] = 1000 + $i; ai_cost_log($i % 2 ? 'campaign' : 'image', 'claude', 'claude-opus-5-5', 10, 20, 0.01, $i !== 55, $i === 55 ? 'Claude error: boom' : '', null); }
  assert_eq(401, mktadm_get('/api/mkt/ai-calls')['_status'], 'admin only');
  admin_in();
  $r = mktadm_get('/api/mkt/ai-calls');
  assert_eq(true, $r['ok']); assert_eq(55, $r['total']); assert_eq(1, $r['page']); assert_eq(50, count($r['calls']));
  $first = $r['calls'][0];
  assert_eq(1055, (int)$first['at']); assert_eq('campaign', $first['task']); assert_eq('claude', $first['provider']); assert_eq('claude-opus-5-5', $first['model']);
  assert_eq(0, (int)$first['ok']); assert_eq('Claude error: boom', $first['error']); assert_true(abs((float)$first['cost'] - 0.01) < 1e-9, 'cost');
  $p2 = mktadm_get('/api/mkt/ai-calls', ['page' => '2']);
  assert_eq(5, count($p2['calls'])); assert_eq(1005, (int)$p2['calls'][0]['at']);
  assert_eq(1, mktadm_get('/api/mkt/ai-calls', ['page' => '-3'])['page'], 'bad page -> 1');
}

function test_mktadm_mails_show_auth_result() {
  mktadm_setup(); admin_in();
  mkt_db()->exec("INSERT INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, campaign_id) VALUES ('<a@x>', 'owner@example.com', 'S', 1, 'mail.thesunny.in; dmarc=pass header.from=example.com', 'briefed', 'command', 1)");
  $m = mktadm_get('/api/mkt/mails')['mails'][0];
  assert_eq('mail.thesunny.in; dmarc=pass header.from=example.com', $m['auth_result']); assert_eq(1, (int)$m['campaign_id']);
}

function test_mktadm_piece_order_matches_approval_mail() {
  [$cid, $vid, [$p1, $p2]] = mktadm_setup(); admin_in();
  $c = mktadm_get('/api/mkt/campaign', ['id' => $cid]);
  assert_eq([$p2, $p1], array_map(fn($p) => (int)$p['id'], $c['versions'][0]['pieces']), 'dashboard order = slot_at, id');
  assert_eq([0, 1], array_column($c['versions'][0]['pieces'], 'index'));
}

function test_mktadm_decide_audits_the_admin_as_actor() {
  [, $vid] = mktadm_setup(); admin_in();
  assert_eq(true, mktadm_post('/api/mkt/decide', ['version_id' => $vid, 'action' => 'approve'])['ok']);
  $actors = db()->query("SELECT actor FROM audit_log WHERE action = 'mkt-approve'")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(1, count($actors)); assert_true(str_starts_with($actors[0], 'admin:'), 'actor ' . $actors[0]);
}

// Worker status box on the Overview: alive from the heartbeat, current job, queued/running jobs with plain labels.
function test_mktadm_status_shows_worker_and_queue() {
  [$cid, $vid, $pids] = mktadm_setup('rendering');
  admin_in();
  $r = mktadm_get('/api/mkt/status');
  assert_eq(true, $r['ok']); assert_eq(false, $r['worker']['alive']); assert_eq([], $r['jobs']);
  mkt_worker_beat(); // heartbeat now
  job_add('render_piece', ['piece_id' => $pids[0]]);
  job_add('send_approval', ['version_id' => $vid], now() + 300);
  mkt_worker_current(['id' => 7, 'kind' => 'render_piece', 'payload_json' => json_encode(['piece_id' => $pids[0]])]);
  $r = mktadm_get('/api/mkt/status');
  assert_eq(true, $r['worker']['alive']);
  assert_eq('render_piece', $r['worker']['current']['kind']);
  assert_true(str_contains($r['worker']['current']['label'], 'Making'));
  assert_eq(2, count($r['jobs']));
  assert_eq('render_piece', $r['jobs'][0]['kind']); assert_eq($cid, $r['jobs'][0]['campaign_id']);
  assert_true($r['jobs'][0]['detail'] !== '');
  assert_true(str_contains($r['jobs'][1]['label'], 'approval'));
  // stale heartbeat (2 min) with no current job -> stopped; a long render keeps it alive
  mkt_worker_current(null);
  $GLOBALS['TS_NOW'] += 120;
  assert_eq(false, mktadm_get('/api/mkt/status')['worker']['alive']);
  mkt_worker_current(['id' => 8, 'kind' => 'render_piece', 'payload_json' => '{}']);
  $GLOBALS['TS_NOW'] += 200;
  assert_eq(true, mktadm_get('/api/mkt/status')['worker']['alive']);
  mkt_worker_stopped();
  assert_eq(false, mktadm_get('/api/mkt/status')['worker']['alive']);
}
function test_mktadm_status_needs_admin() {
  mktadm_setup();
  assert_eq(401, call('route', 'GET', '/api/mkt/status')['_status'] ?? 200);
}

// ---------- Task 11 (Phase 2): posting status in the dashboard ----------
function mktadm_pub(int $cid, int $vid, int $pid, string $target, string $status, ?string $note = null, ?string $container = null, ?int $posted = null, ?string $link = null): int {
  mkt_db()->prepare('INSERT INTO publications (piece_id, version_id, campaign_id, target, status, note, container_id, posted_at, permalink, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,1,1)')
    ->execute([$pid, $vid, $cid, $target, $status, $note, $container, $posted, $link]);
  return (int)mkt_db()->lastInsertId();
}

function test_mktadm_overview_has_posted_month() {
  [$cid, $vid, [$p1, $p2]] = mktadm_setup(); admin_in();
  mktadm_pub($cid, $vid, $p1, 'ig_image', 'posted', null, null, now() - 100);
  mktadm_pub($cid, $vid, $p2, 'fb_photo', 'posted', null, null, now() - 40 * 86400); // last month
  assert_eq(1, mktadm_get('/api/mkt/overview')['posted_month']);
}

function test_mktadm_campaign_includes_publications_and_flags() {
  [$cid, $vid, [$p1, $p2]] = mktadm_setup(); admin_in();
  mkt_db()->prepare('UPDATE pieces SET flags_json = ? WHERE id = ?')->execute([json_encode(['₹999']), $p1]);
  mktadm_pub($cid, $vid, $p1, 'ig_image', 'posted', 'Kept private by YouTube', 'UPLOAD-URL-SECRET', now(), 'https://example.com/p/1');
  $c = mktadm_get('/api/mkt/campaign', ['id' => $cid]);
  $p = $c['versions'][0]['pieces'][1];
  assert_eq(['₹999'], $p['flags']);
  assert_eq(1, count($p['pub_rows']));
  assert_eq(['posted', 'https://example.com/p/1', 'Kept private by YouTube'], [$p['pub_rows'][0]['status'], $p['pub_rows'][0]['permalink'], $p['pub_rows'][0]['note']]);
  assert_eq([], $c['versions'][0]['pieces'][0]['pub_rows']);
  $b2 = mktadm_pub($cid, $vid, $p2, 'fb_photo', 'failed', MKT_PUB_INTERRUPTED);
  $b3 = mktadm_pub($cid, $vid, $p2, 'fb_reel', 'failed', MKT_PUB_MAYBE . ': timeout');
  $b4 = mktadm_pub($cid, $vid, $p2, 'fb_story', 'failed', 'Token expired');
  $rows = array_column(mktadm_get('/api/mkt/campaign', ['id' => $cid])['versions'][0]['pieces'][0]['pub_rows'], 'maybe', 'id');
  assert_eq([true, true, false], [$rows[$b2], $rows[$b3], $rows[$b4]], 'maybe for Interrupted and May-have-posted, not for plain failures');
  assert_true(strpos(json_encode($c), 'UPLOAD-URL-SECRET') === false, 'container_id must never reach the browser');
  assert_true(strpos(json_encode($c), 'container_id') === false);
}

function test_mktadm_pub_retry_cancel_routes() {
  [$cid, $vid, [$p1, $p2]] = mktadm_setup('approved'); admin_in();
  $failed = mktadm_pub($cid, $vid, $p1, 'ig_image', 'failed', MKT_PUB_MAYBE . ': timeout');
  $queued = mktadm_pub($cid, $vid, $p2, 'fb_photo', 'queued');
  $r = mktadm_post('/api/mkt/pub-retry', ['id' => $failed]);
  assert_eq(true, $r['ok']);
  assert_eq('queued', mkt_db()->query("SELECT status FROM publications WHERE id = $failed")->fetchColumn());
  assert_eq([null, null], array_values(mkt_db()->query("SELECT note, error FROM publications WHERE id = $failed")->fetch(PDO::FETCH_NUM)), 'retry clears the old warning');
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn());
  assert_eq(false, mktadm_post('/api/mkt/pub-retry', ['id' => $queued])['ok'], 'only failed rows retry');
  assert_eq(true, mktadm_post('/api/mkt/pub-cancel', ['id' => $queued])['ok']);
  assert_eq('cancelled', mkt_db()->query("SELECT status FROM publications WHERE id = $queued")->fetchColumn());
  assert_eq(false, mktadm_post('/api/mkt/pub-cancel', ['id' => $queued])['ok'], 'already cancelled');
  assert_eq(false, mktadm_post('/api/mkt/pub-retry', ['id' => 99999])['ok'], 'unknown id');
}

function test_mktadm_pub_retry_refuses_live_post_with_unsaved_status() {
  [$cid, $vid, [$p1]] = mktadm_setup('approved'); admin_in();
  $id = mktadm_pub($cid, $vid, $p1, 'ig_image', 'failed', MKT_PUB_SAVED_FAIL . ' M123');
  $r = mktadm_post('/api/mkt/pub-retry', ['id' => $id]);
  assert_eq(false, $r['ok']);
  assert_true(stripos($r['msg'], 'already live') !== false, $r['msg']);
  assert_eq('failed', mkt_db()->query("SELECT status FROM publications WHERE id = $id")->fetchColumn(), 'row untouched');
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'publish'")->fetchColumn(), 'no publish job queued');
  assert_eq(true, mktadm_get('/api/mkt/campaign', ['id' => $cid])['versions'][0]['pieces'][1]['pub_rows'][0]['saved_fail']);
}

function test_mktadm_publish_status_in_list_and_view() {
  [$cid, $vid, [$p1, $p2]] = mktadm_setup('approved'); admin_in();
  $st = fn() => [mktadm_get('/api/mkt/campaigns')['campaigns'][0]['publish_status'], mktadm_get('/api/mkt/campaign', ['id' => $cid])['campaign']['publish_status']];
  assert_eq([null, null], $st());
  $a = mktadm_pub($cid, $vid, $p1, 'ig_image', 'posted'); $b = mktadm_pub($cid, $vid, $p2, 'fb_photo', 'queued');
  assert_eq(['posting', 'posting'], $st());
  mkt_db()->exec("UPDATE publications SET status = 'by_hand' WHERE id = $b");
  assert_eq(['posted', 'posted'], $st());
  mkt_db()->exec("UPDATE publications SET status = 'failed' WHERE id = $b");
  assert_eq(['partly posted', 'partly posted'], $st());
}
function test_mktadm_pub_view_flags_a_not_connected_skip_and_job_labels() {
  [$cid, $vid, [$p1, $p2]] = mktadm_setup('approved'); admin_in();
  $a = mktadm_pub($cid, $vid, $p1, 'ig_image', 'skipped', MKT_PUB_NOT_CONNECTED . ' (Instagram)');
  $b = mktadm_pub($cid, $vid, $p2, 'fb_photo', 'skipped', 'version not current');
  $rows = array_column(array_merge(...array_column(mktadm_get('/api/mkt/campaign', ['id' => $cid])['versions'][0]['pieces'], 'pub_rows')), 'not_connected', 'id');
  assert_eq([true, false], [$rows[$a], $rows[$b]]);
  foreach (['publish', 'social_import', 'mydata_pdf'] as $k) assert_true(isset(MKT_JOB_LABELS[$k]) && MKT_JOB_LABELS[$k] !== $k, "label for $k");
}
