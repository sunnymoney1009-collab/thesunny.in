<?php
// M6 Task 3: admin Marketing API. Temp dirs only; no network. Reuses wsl_env/wsl_done from mkt_wslife_test.php.

function wsa_get(string $path, array $q = []): array { $_GET = $q; $GLOBALS['TS_BODY'] = []; [$c, $d] = mkt_capture(routes()['GET ' . $path]); return $d + ['_status' => $c]; }
function wsa_post(string $path, array $b = []): array { $GLOBALS['TS_BODY'] = $b; $_GET = []; [$c, $d] = mkt_capture(routes()['POST ' . $path]); return $d + ['_status' => $c]; }
// A member with a plan, a workspace holding one campaign (caption/brand marker), and keeps the member session for later switching.
function wsa_member(string $email, string $name, string $mark = 'CAPTION-MARK'): array {
  $a = mkt_test_member($email); mkt_test_plan($a['id']); $w = mkt_ws_create($a['id'], $name);
  $sess = ['cookie' => $GLOBALS['TS_COOKIE_IN'], 'hdr' => $GLOBALS['TS_HEADERS_IN']];
  mkt_ws_use($w);
  try {
    $db = mkt_db();
    $db->exec("INSERT INTO campaigns (name, status, current_version, created_at, objective) VALUES ('Camp $name', 'draft', 1, 1, 'OBJ-$mark')");
    $cid = (int)$db->lastInsertId();
    $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')"); $vid = (int)$db->lastInsertId();
    $db->exec("INSERT INTO pieces (version_id, platform, format, caption) VALUES ($vid, 'instagram', 'ig_post', '$mark $name')");
    mkt_setting_set('brand_desc', "BRANDDESC-$name"); mkt_setting_set('conn:meta', json_encode(['connected' => true, 'label' => 'Page', 'ids' => ['page_token' => 'EAATOKENSECRET']]));
    mkdir(mkt_ws_media_root() . '/c1', 0700, true); file_put_contents(mkt_ws_media_root() . '/c1/a.bin', str_repeat('x', 1048576));
  } finally { mkt_ws_use(0); }
  return ['uid' => $a['id'], 'w' => $w, 'cid' => $cid, 'sess' => $sess, 'name' => $name];
}
function wsa_as_member(array $m): void { $GLOBALS['TS_COOKIE_IN'] = $m['sess']['cookie']; $GLOBALS['TS_HEADERS_IN'] = $m['sess']['hdr']; }
function wsa_admin(): int { admin_in(); return (int)current_admin()['id']; }

function test_wsadmin_ws_list_counts_not_content() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); $b = wsa_member('b@x.in', 'Beta Co');
    db()->prepare('INSERT INTO credit_ledger (user_id, delta, kind, bucket, real_inr, ws, at) VALUES (?,?,?,?,?,?,?)')->execute([$a['uid'], -3, 'spend', 'paid', 12.5, $a['w'], now()]);
    db()->prepare('INSERT INTO credit_ledger (user_id, delta, kind, bucket, real_inr, ws, at) VALUES (?,?,?,?,?,?,?)')->execute([$a['uid'], -3, 'spend', 'paid', 99, $a['w'], now() - 86400 * 70]);
    wsa_admin();
    $r = wsa_get('/api/admin/mkt-workspaces');
    assert_eq(200, $r['_status']); assert_eq(true, $r['ok']);
    $rows = array_column($r['workspaces'], null, 'w');
    assert_eq([$a['w'], $b['w']], array_keys($rows)); assert_true(!isset($rows[0]), 'workspace 0 not listed');
    $ra = $rows[$a['w']];
    assert_eq(['Alpha Co', 'active', $a['uid'], 'a@x.in', 1, 1, 0, 12.5], [$ra['name'], $ra['status'], $ra['user_id'], $ra['email'], $ra['campaigns'], $ra['pending'], $ra['published'], $ra['ai_inr_month']]);
    assert_eq(mkt_balance($a['uid'])['total'], $ra['credits']); assert_eq((string)mkt_user_plan($a['uid'])['plan']['name'], $ra['plan']);
    assert_eq(1.0, $ra['storage_mb']); assert_eq(true, $ra['meta']['connected']); assert_eq(false, $ra['google']['connected']);
    assert_eq(true, is_array($ra['stats']) || $ra['stats'] === true); assert_eq(0, $ra['websites']);
    $j = json_encode($r);
    foreach (['CAPTION-MARK', 'BRANDDESC', 'OBJ-', 'EAATOKENSECRET', 'Camp '] as $bad) assert_true(!str_contains($j, $bad), "list leaks $bad");
    assert_eq(0, mkt_ws_current());
  } finally { wsl_done($root); }
}
function test_wsadmin_ws_list_corrupt_db_row() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); $b = wsa_member('b@x.in', 'Beta Co');
    file_put_contents("$root/mkt/w{$a['w']}.sqlite", random_bytes(4096)); foreach (["-wal", "-shm"] as $x) if (file_exists("$root/mkt/w{$a['w']}.sqlite$x")) unlink("$root/mkt/w{$a['w']}.sqlite$x");
    wsa_admin();
    $r = wsa_get('/api/admin/mkt-workspaces');
    assert_eq(200, $r['_status']);
    $rows = array_column($r['workspaces'], null, 'w');
    assert_eq(false, $rows[$a['w']]['stats']); assert_eq('Could not read this workspace.', $rows[$a['w']]['error']);
    assert_eq(null, $rows[$a['w']]['campaigns']); assert_eq('Alpha Co', $rows[$a['w']]['name']);
    assert_true($rows[$b['w']]['stats'] !== false && $rows[$b['w']]['campaigns'] === 1, 'other row complete');
    assert_eq(0, mkt_ws_current());
  } finally { wsl_done($root); }
}
function test_wsadmin_ws_list_no_file_created() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); mkt_ws_delete($a["w"], "admin:1", "t"); if (file_exists("$root/mkt/w{$a['w']}.sqlite")) unlink("$root/mkt/w{$a['w']}.sqlite");
    wsa_admin(); $adm = ['c' => $GLOBALS['TS_COOKIE_IN']['ts_admin'], 'h' => $GLOBALS['TS_HEADERS_IN']];
    $before = scandir("$root/mkt");
    $r = wsa_get('/api/admin/mkt-workspaces', ['state' => 'deleted']);
    assert_eq(200, $r['_status']); assert_eq([$a['w']], array_column($r['workspaces'], 'w')); assert_eq('deleted', $r['workspaces'][0]['status']); assert_true($r['workspaces'][0]['deleted_at'] > 0);
    assert_eq($before, scandir("$root/mkt"));
    $r = wsa_get('/api/admin/mkt-workspaces'); assert_eq([], $r['workspaces']);
    // an active workspace whose file vanished is also not re-created
    $b = wsa_member('b@x.in', 'Beta Co'); $GLOBALS['TS_COOKIE_IN']['ts_admin'] = $adm['c']; $GLOBALS['TS_HEADERS_IN'] = $adm['h']; unlink("$root/mkt/w{$b['w']}.sqlite");
    $r = wsa_get('/api/admin/mkt-workspaces'); assert_eq(false, $r['workspaces'][0]['stats']);
    assert_true(!file_exists("$root/mkt/w{$b['w']}.sqlite"), 'no file re-created');
  } finally { wsl_done($root); }
}
function test_wsadmin_ws_status_suspend_reactivate() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); $f = "$root/app.sqlite";
    $p = new PDO('sqlite:' . $f); $p->exec('CREATE TABLE mkt_workspaces (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT, status TEXT, created_at INTEGER, deleted_at INTEGER)'); $p = null;
    putenv("TS_APP_DB=$f");
    $sync = function () use ($f, $a) { $p = new PDO('sqlite:' . $f); $p->exec('DELETE FROM mkt_workspaces'); $r = wsl_row($a['w']);
      $p->prepare('INSERT INTO mkt_workspaces VALUES (?,?,?,?,?,?)')->execute([$r['id'], $r['user_id'], $r['name'], $r['status'], $r['created_at'], $r['deleted_at']]); };
    wsa_admin(); $adm = ['cookie' => $GLOBALS['TS_COOKIE_IN'], 'hdr' => $GLOBALS['TS_HEADERS_IN']];
    $sync(); assert_true(in_array($a['w'], mkt_worker_workspaces(), true));
    $r = wsa_post('/api/admin/mkt-ws-status', ['w' => $a['w'], 'status' => 'suspended']); assert_eq(true, $r['ok']);
    assert_eq('suspended', wsl_row($a['w'])['status']); $sync(); assert_true(!in_array($a['w'], mkt_worker_workspaces(), true), 'worker excludes suspended');
    wsa_as_member($a); unset($_GET['ws']); $GLOBALS['TS_BODY'] = ['id' => 1];
    assert_eq(403, mkt_capture(routes()['POST /api/mkt/my/website-delete'])[0], 'suspended is read-only');
    $GLOBALS['TS_COOKIE_IN'] = $adm['cookie']; $GLOBALS['TS_HEADERS_IN'] = $adm['hdr'];
    assert_eq(true, wsa_post('/api/admin/mkt-ws-status', ['w' => $a['w'], 'status' => 'active'])['ok']);
    $sync(); assert_true(in_array($a['w'], mkt_worker_workspaces(), true));
    wsa_as_member($a); unset($_GET['ws']); $GLOBALS['TS_BODY'] = ['id' => 1];
    assert_true(mkt_capture(routes()['POST /api/mkt/my/website-delete'])[0] !== 403, 'writable again');
    $GLOBALS['TS_COOKIE_IN'] = $adm['cookie']; $GLOBALS['TS_HEADERS_IN'] = $adm['hdr'];
    $r = wsa_post('/api/admin/mkt-ws-status', ['w' => $a['w'], 'status' => 'deleted']); assert_eq(false, $r['ok'] ?? null); assert_eq('active', wsl_row($a['w'])['status']);
    assert_eq(false, wsa_post('/api/admin/mkt-ws-status', ['w' => $a['w'], 'status' => ['x']])['ok'] ?? null);
    foreach ([0, -1, '1.5', 'abc', 9999, null] as $bad) { $r = wsa_post('/api/admin/mkt-ws-status', ['w' => $bad, 'status' => 'suspended']); assert_eq(404, $r['_status'], var_export($bad, true)); assert_eq('Workspace not found.', $r['msg']); }
    mkt_ws_delete($a['w'], 'admin:1', 't');
    $r = wsa_post('/api/admin/mkt-ws-status', ['w' => $a['w'], 'status' => 'active']); assert_eq('Workspace not found.', $r['msg']); assert_eq('deleted', wsl_row($a['w'])['status']);
  } finally { wsl_done($root); }
}
function test_wsadmin_ws_delete_admin_confirm() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); $b = wsa_member('b@x.in', 'Beta Co'); wsa_admin();
    foreach (['alpha co', '', 'Beta Co', 'Alpha'] as $bad) {
      $r = wsa_post('/api/admin/mkt-ws-delete', ['w' => $a['w'], 'confirm' => $bad]);
      assert_eq(false, $r['ok']); assert_eq('Type the workspace name exactly to delete it.', $r['msg']); assert_eq(422, $r['_status']);
    }
    assert_eq(422, wsa_post('/api/admin/mkt-ws-delete', ['w' => $a['w'], 'confirm' => ['Alpha Co']])['_status']);
    assert_eq('active', wsl_row($a['w'])['status']); assert_true(file_exists("$root/mkt/w{$a['w']}.sqlite"));
    assert_eq(404, wsa_post('/api/admin/mkt-ws-delete', ['w' => 0, 'confirm' => 'x'])['_status']);
    $r = wsa_post('/api/admin/mkt-ws-delete', ['w' => $a['w'], 'confirm' => '  Alpha Co ']); assert_eq(true, $r['ok'], json_encode($r));
    assert_eq('deleted', wsl_row($a['w'])['status']); assert_eq('active', wsl_row($b['w'])['status']);
    assert_true(file_exists("$root/trash/w{$a['w']}/db/w{$a['w']}.sqlite")); assert_true(file_exists("$root/trash/w{$a['w']}/media/c1/a.bin"));
    assert_true((bool)db()->query("SELECT 1 FROM audit_log WHERE action = 'mkt-ws-delete' AND actor LIKE 'admin:%'")->fetchColumn());
    assert_eq(404, wsa_post('/api/admin/mkt-ws-delete', ['w' => $a['w'], 'confirm' => 'Alpha Co'])['_status']);
  } finally { wsl_done($root); }
}
function test_wsadmin_content_open_needs_reason() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); $id = wsa_admin();
    foreach (['', 'too short', str_repeat('x', 181), ['x']] as $bad) assert_eq(false, wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => $bad])['ok']);
foreach ([['', 9], ['', 181]] as [, $len]) { $r = wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => str_repeat('r', $len)]); assert_eq('Give a reason of 10 to 180 characters.', $r['msg']); }    $long = str_repeat('y', 180); $r = wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => $long]); assert_eq(true, $r['ok']);    assert_eq("w{$a['w']}: $long", db()->query("SELECT target FROM audit_log WHERE action = 'mkt-content-view'")->fetchColumn());    db()->exec("DELETE FROM audit_log WHERE action = 'mkt-content-view'"); assert_eq(true, wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => str_repeat('z', 10)])['ok']);    db()->exec("DELETE FROM audit_log WHERE action = 'mkt-content-view'");
    assert_eq(0, (int)db()->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mkt-content-view'")->fetchColumn());
    $reason = 'ticket #42 help'; assert_eq(15, strlen($reason));
    $r = wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => "  $reason "]);
    assert_eq(200, $r['_status']); assert_eq(true, $r['ok']); assert_eq(1, count($r['campaigns'])); assert_eq('Camp Alpha Co', $r['campaigns'][0]['name']);
    assert_eq(['admin:' . $id, "w{$a['w']}: $reason"], array_values(db()->query("SELECT actor, target FROM audit_log WHERE action = 'mkt-content-view'")->fetch(PDO::FETCH_NUM)));
    assert_eq(0, mkt_ws_current());
    foreach ([0, 9999] as $bad) assert_eq(404, wsa_post('/api/admin/mkt-content-open', ['w' => $bad, 'reason' => $reason])['_status']);
    mkt_ws_delete($a['w'], 'admin:1', 't');
    assert_eq(404, wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => $reason])['_status']);
    assert_true(!file_exists("$root/mkt/w{$a['w']}.sqlite"));
  } finally { wsl_done($root); }
}
function test_wsadmin_content_campaign_needs_recent_open() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); $b = wsa_member('b@x.in', 'Beta Co'); $id = wsa_admin();
    $r = wsa_get('/api/admin/mkt-content-campaign', ['w' => $a['w'], 'id' => $a['cid']]);
    assert_eq(403, $r['_status']); assert_eq('Open the content with a reason first.', $r['msg']);
    // another admin's / another workspace's / a stale open does not count
    audit('admin:' . ($id + 5), 'mkt-content-view', "w{$a['w']}: someone else here");
    audit('admin:' . $id, 'mkt-content-view', "w{$b['w']}: other workspace");
    assert_eq(403, wsa_get('/api/admin/mkt-content-campaign', ['w' => $a['w'], 'id' => $a['cid']])['_status']);
    $GLOBALS['TS_NOW'] = now(); audit('admin:' . $id, 'mkt-content-view', "w{$a['w']}: old open here"); $GLOBALS['TS_NOW'] += 3601;
    assert_eq(403, wsa_get('/api/admin/mkt-content-campaign', ['w' => $a['w'], 'id' => $a['cid']])['_status']);
    assert_eq(true, wsa_post('/api/admin/mkt-content-open', ['w' => $a['w'], 'reason' => 'looking at a ticket'])['ok']);
    $r = wsa_get('/api/admin/mkt-content-campaign', ['w' => $a['w'], 'id' => $a['cid']]);
    assert_eq(200, $r['_status']); assert_eq(true, $r['ok']); assert_eq('Camp Alpha Co', $r['campaign']['name']); assert_true(str_contains(json_encode($r), 'CAPTION-MARK Alpha Co'));
    assert_eq(0, mkt_ws_current());
    // workspace b was not opened: still 403; campaign ids are per workspace so a missing id is 404
    assert_eq(403, wsa_get('/api/admin/mkt-content-campaign', ['w' => $b['w'], 'id' => $b['cid']])['_status']);
    assert_eq(404, wsa_get('/api/admin/mkt-content-campaign', ['w' => $a['w'], 'id' => 999])['_status']);
    assert_eq(true, wsa_post('/api/admin/mkt-content-open', ['w' => $b['w'], 'reason' => 'looking at b ticket'])['ok']);
    $rb = wsa_get('/api/admin/mkt-content-campaign', ['w' => $b['w'], 'id' => $b['cid']]); assert_eq('Camp Beta Co', $rb['campaign']['name']);
    assert_eq(404, wsa_get('/api/admin/mkt-content-campaign', ['w' => $a['w'], 'id' => 0])['_status']);
    assert_eq(404, wsa_get('/api/admin/mkt-content-campaign', ['w' => 0, 'id' => 1])['_status']);
  } finally { wsl_done($root); }
}
function test_wsadmin_ws_errors_redacted() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); wsa_admin(); $n = now();
    mkt_ws_use($a['w']);
    try {
      $db = mkt_db(); $ins = $db->prepare("INSERT INTO jobs (kind, status, error, created_at, updated_at) VALUES (?,?,?,?,?)");
      $ins->execute(['render_piece', 'failed', 'Provider said bad key sk-ant-TESTSECRET123 sorry', $n - 100, $n - 100]);
      $ins->execute(['render_piece', 'failed', 'ancient failure', $n - 86400 * 31, $n - 86400 * 31]);
      $ins->execute(['render_piece', 'done', 'not an error', $n - 50, $n - 50]);
      $db->prepare("INSERT INTO ai_calls (task, provider, ok, error, at) VALUES ('brief','claude',0,?,?)")->execute(['401 key=sk-ant-TESTSECRET123', $n - 10]);
      $db->prepare("INSERT INTO ai_calls (task, provider, ok, error, at) VALUES ('brief','claude',1,NULL,?)")->execute([$n - 5]);
    } finally { $db = $ins = null; mkt_ws_use(0); }
    $r = wsa_get('/api/admin/mkt-ws-errors', ['w' => $a['w']]);
    assert_eq(200, $r['_status']); assert_eq(2, count($r['errors'])); assert_true(!str_contains(json_encode($r), 'TESTSECRET123'), 'key leaked');
    assert_eq(['ai', 'job'], array_column($r['errors'], 'source')); assert_true($r['errors'][0]['at'] >= $r['errors'][1]['at']);
    assert_true(!str_contains(json_encode($r), 'ancient'));
    $row = wsa_get('/api/admin/mkt-workspaces')['workspaces'][0]; assert_true(!str_contains($row['last_error'], 'TESTSECRET123') && str_contains($row['last_error'], 'bad key'));
    assert_eq(404, wsa_get('/api/admin/mkt-ws-errors', ['w' => 0])['_status']); assert_eq(404, wsa_get('/api/admin/mkt-ws-errors', ['w' => 77])['_status']);
    mkt_ws_delete($a['w'], 'admin:1', 't'); assert_eq(404, wsa_get('/api/admin/mkt-ws-errors', ['w' => $a['w']])['_status']);
  } finally { wsl_done($root); }
}
function test_wsadmin_platform_get_save() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); wsa_admin();
    $r = wsa_get('/api/admin/mkt-platform');
    assert_eq(['mkt_meta_review', 'mkt_google_review', 'mkt_yt_units_day', 'mkt_yt_owner_share', 'mkt_meta_insight_scopes'], array_keys($r['settings']));
    assert_eq('pending', $r['settings']['mkt_meta_review']); assert_eq('10000', $r['settings']['mkt_yt_units_day']);
    $r = wsa_post('/api/admin/mkt-platform', ['mkt_meta_review' => 'approved', 'mkt_yt_units_day' => 5000, 'mkt_yt_owner_share' => '2', 'mkt_meta_insight_scopes' => true, 'mkt_google_review' => 'approved']);
    assert_eq(true, $r['ok']);
    $s = wsa_get('/api/admin/mkt-platform')['settings']; assert_eq(['approved', 'approved', '5000', '2', '1'], array_values($s));
    foreach ([['mkt_meta_review' => 'x'], ['mkt_google_review' => 3], ['mkt_yt_units_day' => 5], ['mkt_yt_owner_share' => 7], ['mkt_meta_insight_scopes' => 'yes']] as $bad) {
      $mine = wsa_post('/api/admin/mkt-platform', $bad); $GLOBALS['TS_BODY'] = $bad; $ref = mkt_platform_validate($bad);
      assert_eq(false, $mine['ok']); assert_eq($ref['msg'], $mine['msg']); assert_eq($ref['msg'], mkt_settings_save($bad)['msg']);
    }
    assert_eq(['approved', 'approved', '5000', '2', '1'], array_values(wsa_get('/api/admin/mkt-platform')['settings']), 'invalid save changes nothing');
    // other keys in the body are ignored; owner settings and member settings are untouched
    wsa_post('/api/admin/mkt-platform', ['mkt_yt_owner_share' => 1, 'budget_inr_month' => 5, 'brand_line' => 'HACK']);
    assert_eq('3000', (string)mkt_setting('budget_inr_month', '3000')); assert_true(mkt_setting('brand_line') !== 'HACK');
    mkt_ws_use($a['w']); try { assert_eq(null, mkt_setting('mkt_meta_review')); assert_eq('BRANDDESC-Alpha Co', mkt_setting('brand_desc')); } finally { mkt_ws_use(0); }
  } finally { wsl_done($root); }
}
function test_wsadmin_admin_mkt_routes_need_admin() {
  $root = wsl_env();
  try {
    $a = wsa_member('a@x.in', 'Alpha Co'); wsa_as_member($a); $n = 0;
    foreach (['GET /api/admin/mkt-workspaces', 'GET /api/admin/mkt-ws-errors', 'GET /api/admin/mkt-platform', 'GET /api/admin/mkt-content-campaign',
      'POST /api/admin/mkt-ws-status', 'POST /api/admin/mkt-ws-delete', 'POST /api/admin/mkt-content-open', 'POST /api/admin/mkt-platform'] as $k) {
      assert_true(isset(routes()[$k]), "$k missing"); $GLOBALS['TS_BODY'] = ['w' => $a['w']]; $_GET = ['w' => $a['w']];
      [$c] = mkt_capture(routes()[$k]); assert_true(in_array($c, [401, 403], true), "$k gave $c"); $n++;
    }
    assert_eq(8, $n); assert_eq('active', wsl_row($a['w'])['status']);
  } finally { wsl_done($root); }
}
function test_wsadmin_owner_settings_save_unchanged() {
  // the platform block now lives in mkt_platform_validate; mkt_settings_save keeps its messages and saves the same values
  assert_eq(['ok' => true, 'set' => ['mkt_yt_owner_share' => '4', 'mkt_meta_insight_scopes' => '0']], mkt_platform_validate(['mkt_yt_owner_share' => '4', 'mkt_meta_insight_scopes' => false]));
  assert_eq(['ok' => true, 'set' => []], mkt_platform_validate(['brand_line' => 'x']));
  assert_eq(['ok' => false, 'msg' => 'mkt_yt_units_day must be a whole number from 1000 to 1000000.'], mkt_platform_validate(['mkt_yt_units_day' => 12]));
  assert_eq(['ok' => true], mkt_settings_save(['mkt_meta_review' => 'approved', 'mkt_yt_units_day' => 2000])); assert_eq('approved', mkt_setting('mkt_meta_review'));
  assert_eq(false, mkt_settings_save(['mkt_meta_review' => 'nope'])['ok']);
}
