<?php
// M6 Task 4 (spec 6.11): the A/B security suite. Two members, A and B, each with one workspace. B's ids are all larger
// than any id in A (five filler rows first), and every text field of B carries B-SECRET-MARK. Every member route is
// looped from the live route tables, so a route added later is covered automatically. No network: fake HTTP, DNS, AI and
// Razorpay. Each test runs as A unless it says otherwise.
require_once __DIR__ . '/mkt_member_test.php';
require_once __DIR__ . '/mkt_mydata_test.php';
require_once __DIR__ . '/mkt_mydata_ws_test.php';
require_once __DIR__ . '/mkt_plan_test.php';
require_once __DIR__ . '/mkt_mail_test.php';
require_once __DIR__ . '/mkt_member_connect_test.php';
require_once __DIR__ . '/admin_test.php';

const AB_MARK = 'B-SECRET-MARK';

// Routes left out of the POST isolation loop, by exact route key => reason. Empty: every member POST runs offline in its
// test mode (Razorpay through TS_RZP_FAKE, OAuth start through the file-backed ws0 apps, fetches through empty fake DNS).
const AB_POST_EXCLUDED = [];

// Member routes that stay open while the workspace is read-only (mkt_member_route write flag false).
const AB_READ_ONLY_ALLOWED = ['/api/mkt/my/workspace-delete', '/api/mkt/my/credits-order', '/api/mkt/my/credits-verify'];

function ab_session(array $m): array { return $m + ['cookie' => $GLOBALS['TS_COOKIE_IN'], 'hdr' => $GLOBALS['TS_HEADERS_IN']]; }
function ab_as(array $m): void { $GLOBALS['TS_COOKIE_IN'] = $m['cookie']; $GLOBALS['TS_HEADERS_IN'] = $m['hdr']; $_GET = []; $GLOBALS['TS_BODY'] = []; }
function ab_in(int $w, callable $fn) { mkt_ws_use($w); try { return $fn(); } finally { mkt_ws_use(0); } }
function ab_max(string $table): int { return (int)mkt_db()->query("SELECT COALESCE(MAX(id), 0) FROM $table")->fetchColumn(); }

// No network anywhere: provider HTTP answers 500, DNS and TXT lookups find nothing, Razorpay hands out a fake order.
function ab_offline(): void {
  $GLOBALS['MKT_HTTP_FAKE'] = fn() => ['status' => 500, 'headers' => [], 'body' => '{}', 'json' => []];
  $GLOBALS['MKT_DNS_FAKE'] = []; $GLOBALS['MKT_TXT_FAKE'] = [];
  $GLOBALS['TS_RZP_FAKE'] = fn($m, $p, $b) => ['id' => 'order_TEST' . bin2hex(random_bytes(4))];
  setting_set('online_pay', 'on'); setting_set('rzp_key_id', 'rzp_test_key'); setting_set('rzp_key_secret', 'rzp-test-secret'); setting_set('rzp_webhook_secret', 'rzp-test-hook');
  setting_set('mkt_credit_packs', json_encode([['credits' => 100, 'price_paise' => 19900]]));
}

// One campaign made by the production brief code (so media_key is the real one), its version sent, one piece with a media file.
function ab_campaign(string $name, string $caption): array {
  plan_fake(['brief' => plan_brief(['name' => $name, 'objective' => "Objective $name", 'audience' => "Audience $name"])]);
  $vid = make_brief(plan_mail("$name: make a campaign for our shop"));
  unset($GLOBALS['MKT_AI_FAKE']);
  $db = mkt_db();
  $cid = (int)$db->query("SELECT campaign_id FROM versions WHERE id = $vid")->fetchColumn();
  $db->prepare("UPDATE versions SET status = 'sent', summary = ? WHERE id = ?")->execute(["Summary $name", $vid]);
  $db->prepare("INSERT INTO pieces (version_id, platform, format, caption, hook, files_json) VALUES (?, 'instagram', 'ig_post', ?, ?, ?)")
    ->execute([$vid, $caption, "Hook $caption", json_encode(['image' => 'p1.png'])]);
  $pid = (int)$db->lastInsertId();
  $key = (string)$db->query("SELECT media_key FROM campaigns WHERE id = $cid")->fetchColumn();
  @mkdir(mkt_ws_media_root() . "/$key", 0700, true); file_put_contents(mkt_ws_media_root() . "/$key/p1.png", "PNG $caption");
  return [$cid, $vid, $pid];
}

// The current workspace gets its real rows: campaign, version, piece, publication, failed job, website, My Data note,
// file and video, a connection, a knowledge-base page. Returns the ids by key.
function ab_rows(string $mark, string $origin): array {
  [$cid, $vid, $pid] = ab_campaign("$mark Diwali", "$mark caption");
  $db = mkt_db();
  $db->prepare("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, error, note, created_at) VALUES (?, ?, ?, 'ig_post', 'failed', ?, ?, 1)")
    ->execute([$pid, $vid, $cid, "$mark error", "$mark note"]);
  $pub = (int)$db->lastInsertId();
  $db->prepare("INSERT INTO jobs (kind, payload_json, status, error, created_at) VALUES ('render_piece', ?, 'failed', ?, 1)")->execute([json_encode(['piece_id' => $pid]), "$mark job error"]);
  $job = (int)$db->lastInsertId();
  $db->prepare("INSERT INTO websites (origin, kind, sitemap_url, extra_urls_json, token, last_error, created_at) VALUES (?, ?, '', ?, ?, ?, 1)")
    ->execute([$origin, ab_max('websites') === 0 ? 'primary' : 'extra', json_encode(["{$origin}$mark"]), bin2hex(random_bytes(12)), "$mark site error"]);
  $site = (int)$db->lastInsertId();
  $note = mydata_note_save(['title' => "$mark note", 'body' => "$mark body of the note", 'active' => true])['id'];
  $file = mdw_store("$mark file bytes\n", "$mark.txt")['id'];
  $video = mdw_store(mdw_mp4(), "$mark.mp4")['id'];
  mkt_setting_set('brand_name', "$mark Brand"); mkt_setting_set('brand_desc', "$mark description");
  mkt_conn_set('meta', ['page_id' => 'P1', 'pages' => [['id' => 'P1', 'name' => "$mark Page"]]], "$mark Page");
  mkt_secret_set('meta_page_token', "TOKEN-$mark");
  kb_upsert($origin, "$mark page", "$mark page text", [], 'site');
  return ['campaign' => $cid, 'version' => $vid, 'piece' => $pid, 'publication' => $pub, 'job' => $job, 'website' => $site, 'file' => $file, 'note' => $note, 'video' => $video];
}

// Five filler rows in every id-bearing table of the current workspace, so the real rows that follow get larger ids.
function ab_fillers(string $mark): void {
  $db = mkt_db();
  for ($i = 1; $i <= 5; $i++) {
    $db->prepare("INSERT INTO campaigns (name, status, current_version, created_at, media_key) VALUES (?, 'draft', 1, 1, ?)")->execute(["$mark filler $i", bin2hex(random_bytes(16))]);
    $c = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO versions (campaign_id, n, status, summary) VALUES (?, 1, 'draft', ?)")->execute([$c, "$mark filler $i"]);
    $v = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO pieces (version_id, format, caption) VALUES (?, 'ig_post', ?)")->execute([$v, "$mark filler $i"]);
    $p = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO publications (piece_id, version_id, campaign_id, target, status, note) VALUES (?, ?, ?, 'fb_post', 'posted', ?)")->execute([$p, $v, $c, "$mark filler $i"]);
    $db->prepare("INSERT INTO jobs (kind, status, error) VALUES ('kb_refresh', 'done', ?)")->execute(["$mark filler $i"]);
    $db->prepare("INSERT INTO websites (origin, kind, token, last_error, created_at) VALUES (?, ?, ?, ?, 1)")->execute(["https://filler$i.example/", $i === 1 ? 'primary' : 'extra', bin2hex(random_bytes(12)), "$mark filler $i"]);
    $db->prepare("INSERT INTO mydata_notes (title, body, active, created_at, updated_at) VALUES (?, ?, 1, 1, 1)")->execute(["$mark filler $i", "$mark filler $i"]);
    $db->prepare("INSERT INTO mydata_files (kind, name, path, bytes, created_at) VALUES ('image', ?, ?, 1, 1)")->execute(["$mark filler $i", bin2hex(random_bytes(16)) . '.png']);
    $db->prepare("INSERT INTO mydata_videos (name, path, bytes, created_at) VALUES (?, ?, 1, 1)")->execute(["$mark filler $i", bin2hex(random_bytes(16)) . '.mp4']);
  }
}

// Members A (plan with analytics and two websites) and B, one workspace each. B's ids are all larger than any id in A.
// B also has approval tokens for its version. Ends logged in as A with workspace 0 selected.
function mkt_ab_setup(): array {
  mydata_env(); ab_offline();
  $a = mkt_test_member('a@alpha.example'); mkt_test_plan($a['id'], ['mkt_analytics' => 1, 'mkt_max_websites' => 2]);
  $wa = mkt_ws_create($a['id'], 'Alpha Co'); $a = ab_session($a + ['ws' => $wa, 'name' => 'Alpha Co']);
  $ids_a = ab_in($wa, fn() => ab_rows('A-MARK', 'https://alpha.example/'));
  $b = mkt_test_member('b@beta.example');
  $wb = mkt_ws_create($b['id'], 'Beta ' . AB_MARK . ' Co'); $b = ab_session($b + ['ws' => $wb, 'name' => 'Beta ' . AB_MARK . ' Co']);
  [$ids_b, $act] = ab_in($wb, function () {
    ab_fillers(AB_MARK);
    $ids = ab_rows(AB_MARK, 'https://beta.example/');
    return [$ids, act_issue($ids['version'])];
  });
  foreach ($ids_b as $k => $id) assert_true($id > 5 && $id > $ids_a[$k], "B's $k id $id is not larger than A's {$ids_a[$k]}");
  mkt_ws_use(0); ab_as($a);
  return ['a' => $a, 'b' => $b, 'wa' => $wa, 'wb' => $wb, 'ids_b' => $ids_b, 'ids_a' => $ids_a, 'act_b' => $act];
}

// Calls a route through routes() with the given query and body; catches JsonOut / TextOut and output. Back in workspace 0.
function ab_call(string $route, array $get = [], array $body = []): array {
  $_GET = $get; $GLOBALS['TS_BODY'] = $body;
  ob_start();
  try {
    [$c, $d] = mkt_capture(routes()[$route]);
  } catch (TextOut $t) { $c = 200; $d = ['_text' => $t->text, '_headers' => $t->headers]; }
  catch (Throwable $e) { throw new Exception("$route threw " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine()); }
  finally { $out = (string)ob_get_clean(); $_GET = []; $GLOBALS['TS_BODY'] = []; mkt_ws_use(0); }
  return $d + ['_status' => $c, '_out' => $out];
}
function ab_json(array $r): string { return (string)json_encode($r, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
function ab_no_mark(array $r, string $what): void {
  assert_true(!str_contains(ab_json($r), AB_MARK), "$what leaked B's marker: " . substr(ab_json($r), 0, 300));
  assert_true(!str_contains($r['_out'] ?? '', AB_MARK), "$what printed B's marker");
}

// Every key a member handler reads an id from, all set to the same B id; the variants cover each B id and both My Data types.
function ab_id_sets(array $ab): array {
  $out = [];
  foreach (array_unique(array_values($ab['ids_b'])) as $id)
    foreach (['file', 'video'] as $type)
      $out[] = ['id' => $id, 'campaign_id' => $id, 'version_id' => $id, 'version' => $id, 'piece_id' => $id, 'file_id' => $id, 'site_id' => $id,
        'pub_id' => $id, 'job_id' => $id, 'note_id' => $id, 'type' => $type];
  return $out;
}

// SHA-256 over every table of B's DB (rows by rowid, through B's workspace PDO), plus B's rows in the app DB, B's media
// and My Data folders, and B's credit balance. No table is excluded: nothing a member read writes is bookkeeping in B.
function ab_b_state(array $ab): array {
  $wb = $ab['wb']; $uid = $ab['b']['id'];
  $db_hash = ab_in($wb, function () {
    $db = mkt_db(); $h = hash_init('sha256');
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
      try { $rows = $db->query('SELECT * FROM "' . $t . '" ORDER BY rowid')->fetchAll(PDO::FETCH_NUM); }
      catch (PDOException $e) { $rows = $db->query('SELECT * FROM "' . $t . '" ORDER BY 1')->fetchAll(PDO::FETCH_NUM); }
      hash_update($h, $t . "\0" . serialize($rows) . "\0");
    }
    return hash_final($h);
  });
  $app = [];
  foreach (['SELECT * FROM mkt_workspaces WHERE id = ?' => $wb, 'SELECT * FROM users WHERE id = ?' => $uid, 'SELECT * FROM credit_ledger WHERE user_id = ? ORDER BY id' => $uid,
    'SELECT * FROM credit_orders WHERE user_id = ? ORDER BY id' => $uid, 'SELECT * FROM mkt_oauth_states WHERE w = ?' => $wb, 'SELECT * FROM mkt_meta_users WHERE w = ?' => $wb] as $sql => $arg) {
    $st = db()->prepare($sql); $st->execute([$arg]); $app[] = $st->fetchAll(PDO::FETCH_NUM);
  }
  $st = db()->prepare('SELECT * FROM audit_log WHERE target LIKE ? ORDER BY id'); $st->execute(["w$wb%"]); $app[] = $st->fetchAll(PDO::FETCH_NUM);
  return ['db' => $db_hash, 'app' => hash('sha256', serialize($app)), 'balance' => mkt_balance($uid),
    'media' => ab_in($wb, fn() => ab_tree(mkt_ws_media_root())), 'mydata' => ab_in($wb, fn() => ab_tree(mkt_ws_mydata_root()))];
}
function ab_tree(string $root): array {
  $out = [];
  if (!is_dir($root)) return $out;
  $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
  foreach ($it as $f) if ($f->isFile()) $out[substr(str_replace('\\', '/', $f->getPathname()), strlen($root))] = sha1_file($f->getPathname());
  ksort($out);
  return $out;
}

// ---------- tests ----------

function test_ab_setup_ids_and_markers() {
  $ab = mkt_ab_setup();
  assert_eq(['campaign', 'version', 'piece', 'publication', 'job', 'website', 'file', 'note', 'video'], array_keys($ab['ids_b']));
  ab_in($ab['wb'], function () use ($ab) {
    assert_true(str_contains((string)mkt_row('SELECT caption FROM pieces WHERE id = ?', [$ab['ids_b']['piece']])['caption'], AB_MARK));
    assert_true(str_contains((string)mkt_row('SELECT name FROM campaigns WHERE id = ?', [$ab['ids_b']['campaign']])['name'], AB_MARK));
  });
  // B itself reads its own campaign by id: the ids are real
  ab_as($ab['b']);
  $r = ab_call('GET /api/mkt/my/campaign', ['id' => (string)$ab['ids_b']['campaign']]);
  assert_eq(200, $r['_status']); assert_true(str_contains(ab_json($r), AB_MARK));
}

function test_ab_get_routes_with_b_ids() {
  $ab = mkt_ab_setup();
  $routes = array_keys(mkt_member_get_routes());
  assert_true(count($routes) >= 13);
  foreach ($routes as $p) {
    foreach (ab_id_sets($ab) as $ids) {
      $get = array_map('strval', $ids) + ['dl' => '1', 'q' => AB_MARK, 'status' => '', 'month' => '2027-01'];
      $r = ab_call("GET $p", $get);
      assert_true(in_array($r['_status'], [200, 404], true), "GET $p with B ids: status {$r['_status']} " . ab_json($r));
      ab_no_mark($r, "GET $p with B ids");
      assert_eq('', $r['_out'], "GET $p output");
      foreach (['pending', 'approved'] as $s) ab_no_mark(ab_call("GET $p", ['status' => $s] + $get), "GET $p status=$s");
    }
    $r = ab_call("GET $p", ['ws' => (string)$ab['wb'], 'id' => (string)$ab['ids_b']['campaign']]);
    assert_eq(404, $r['_status'], "GET $p with ws = B"); ab_no_mark($r, "GET $p with ws = B");
  }
}

function test_ab_post_routes_with_b_ids() {
  $d = mcn_env();
  try {
    $ab = mkt_ab_setup();
    $before = ab_b_state($ab);
    $routes = array_diff(array_keys(mkt_member_post_routes()), array_keys(AB_POST_EXCLUDED));
    assert_true(count($routes) >= 20);
    foreach ($routes as $p) {
      foreach (ab_id_sets($ab) as $ids) {
        $body = $ids + ['action' => 'approve', 'note' => 'Please change the colours', 'p' => 'meta', 'page_id' => 'P1', 'confirm' => $ab['b']['name'],
          'title' => 'A title', 'body' => 'A body', 'text' => 'A new campaign for the A shop only', 'url' => 'https://alpha-two.example/', 'urls' => '',
          'pack' => 0, 'razorpay_order_id' => 'order_x', 'razorpay_payment_id' => 'pay_x', 'razorpay_signature' => 'sig'];
        $r = ab_call("POST $p", [], $body);
        ab_no_mark($r, "POST $p with B ids");
      }
      $r = ab_call("POST $p", ['ws' => (string)$ab['wb']], ['id' => $ab['ids_b']['campaign'], 'confirm' => $ab['b']['name']]);
      assert_eq(404, $r['_status'], "POST $p with ws = B"); ab_no_mark($r, "POST $p with ws = B");
    }
    // spec 6.11: B's ids on the member note and file routes answer 404, not 200 ok:false
    foreach ([['mydata-note', ['id' => $ab['ids_b']['note'], 'title' => 'A title', 'body' => 'A body'], 'Note not found.'],
              ['mydata-note-delete', ['id' => $ab['ids_b']['note']], 'Note not found.'],
              ['mydata-file-delete', ['type' => 'file', 'id' => $ab['ids_b']['file']], 'File not found.'],
              ['mydata-file-delete', ['type' => 'video', 'id' => $ab['ids_b']['video']], 'File not found.']] as [$p, $body, $msg]) {
      $r = ab_call("POST /api/mkt/my/$p", [], $body);
      assert_eq(404, $r['_status'], "$p with B's id"); assert_eq($msg, $r['msg']); ab_no_mark($r, $p);
    }
    $after = ab_b_state($ab);
    foreach (['db', 'app', 'balance', 'media', 'mydata'] as $k) assert_eq($before[$k], $after[$k], "B's $k changed");
    assert_true($before['media'] !== [] && $before['mydata'] !== [], 'B has media and My Data files to compare');
    // control: B changing its own data through the same routes does change the state, so the comparison can see a change
    ab_as($ab['b']);
    assert_eq(true, ab_call('POST /api/mkt/my/mydata-file-delete', [], ['type' => 'file', 'id' => $ab['ids_b']['file']])['ok']);
    $ctl = ab_b_state($ab);
    assert_true($ctl['db'] !== $before['db'] && $ctl['mydata'] !== $before['mydata'], 'state hash sees B changes');
  } finally { mpk_done($d); }
}

function test_ab_csrf_every_post() {
  $ab = mkt_ab_setup();
  unset($GLOBALS['TS_HEADERS_IN']['X-CSRF']);
  [$c, $want] = mkt_capture(fn() => require_csrf());
  assert_eq(403, $c); assert_eq('Session expired. Please reload the page.', $want['msg']);
  $before = ab_in($ab['wa'], fn() => [ab_max('mails'), ab_max('websites'), ab_max('mydata_notes'), ab_max('jobs')]);
  foreach (array_keys(mkt_member_post_routes()) as $p) {
    $r = ab_call("POST $p", [], ['text' => 'A campaign without a token', 'title' => 't', 'body' => 'b', 'url' => 'https://alpha-two.example/', 'p' => 'meta', 'confirm' => 'Alpha Co']);
    assert_eq(403, $r['_status'], "POST $p without X-CSRF"); assert_eq($want['msg'], $r['msg'] ?? null, "POST $p message");
  }
  $GLOBALS['TS_HEADERS_IN']['X-CSRF'] = 'wrong';
  foreach (array_keys(mkt_member_post_routes()) as $p) assert_eq(403, ab_call("POST $p", [], ['confirm' => 'Alpha Co'])['_status'], "POST $p with a wrong X-CSRF");
  assert_eq($before, ab_in($ab['wa'], fn() => [ab_max('mails'), ab_max('websites'), ab_max('mydata_notes'), ab_max('jobs')]));
  assert_eq(1, count(mkt_ws_list($ab['a']['id'])), 'workspace not deleted');
}

function test_ab_admin_routes_refuse_members() {
  $ab = mkt_ab_setup();
  // the admin login itself is public (it is how an admin gets a session); every other /api/admin/* route needs the admin
  $keys = array_filter(array_keys(routes()), fn($k) => (bool)preg_match('~^(GET|POST) /api/admin/~', $k) && $k !== 'POST /api/admin/login');
  // the owner's marketing admin routes (/api/mkt/*, workspace 0) are admin-only too
  foreach (array_keys(mkt_get_routes()) as $p) $keys[] = "GET $p";
  foreach (array_keys(mkt_post_routes()) as $p) $keys[] = "POST $p";
  assert_true(count($keys) >= 40, 'admin routes found: ' . count($keys));
  foreach (array_unique($keys) as $k) {
    $r = ab_call($k, ['w' => (string)$ab['wb'], 'id' => '1'], ['w' => $ab['wb'], 'id' => 1, 'status' => 'suspended', 'confirm' => $ab['b']['name'], 'reason' => 'Looking at it for a test']);
    assert_true(in_array($r['_status'], [401, 403], true), "$k as member: {$r['_status']}");
    ab_no_mark($r, $k);
  }
  $st = db()->prepare('SELECT status FROM mkt_workspaces WHERE id = ?'); $st->execute([$ab['wb']]); assert_eq('active', $st->fetchColumn());
}

function test_ab_act_link_cross_ws() {
  $ab = mkt_ab_setup();
  $vb = fn() => ab_in($ab['wb'], fn() => [mkt_row('SELECT status, decided_at FROM versions WHERE id = ?', [$ab['ids_b']['version']]),
    (int)mkt_db()->query('SELECT COUNT(*) FROM act_tokens WHERE used_at IS NOT NULL')->fetchColumn()]);
  $before = $vb();
  foreach ($ab['act_b'] as $action => $tok) {
    $r = ab_call('POST /api/mkt/act', [], ['t' => $tok, 'w' => (string)$ab['wa'], 'note' => 'Please change the colours']);
    assert_eq('invalid', $r['state'], "POST act $action with w = A"); ab_no_mark($r, 'POST act');
    $r = ab_call('POST /api/mkt/act', [], ['t' => $tok, 'note' => 'Please change the colours']);
    assert_eq('invalid', $r['state'], "POST act $action without w (workspace 0)");
    $r = ab_call('GET /api/mkt/act', ['t' => $tok, 'w' => (string)$ab['wa']]);
    assert_eq('invalid', $r['state'], "GET act $action with w = A"); ab_no_mark($r, 'GET act');
  }
  assert_eq($before, $vb(), "B's version unchanged");
  $r = ab_call('GET /api/mkt/act', ['t' => $ab['act_b']['approve'], 'w' => (string)$ab['wb']]);
  assert_eq('ready', $r['state']); assert_eq('approve', $r['action']); assert_true(str_contains($r['campaign'], AB_MARK));
  assert_eq($before, $vb(), 'GET only describes');
}

function test_ab_mydata_download_cross() {
  $ab = mkt_ab_setup();
  foreach (['file' => $ab['ids_b']['file'], 'video' => $ab['ids_b']['video']] as $type => $id)
    foreach (['0', '1'] as $dl) {
      $r = ab_call('GET /api/mkt/my/mydata-file', ['type' => $type, 'id' => (string)$id, 'dl' => $dl]);
      assert_eq(404, $r['_status'], "$type $id"); assert_eq('File not found.', $r['msg']);
      assert_eq('', $r['_out'], 'no file bytes'); ab_no_mark($r, "mydata-file $type");
      assert_true(!isset($r['path']), 'no path');
    }
  // B reaches the same file: the id is real
  ab_as($ab['b']);
  $r = ab_call('GET /api/mkt/my/mydata-file', ['type' => 'file', 'id' => (string)$ab['ids_b']['file']]);
  assert_eq(200, $r['_status']); assert_true(str_contains((string)file_get_contents($r['path']), AB_MARK));
}

function test_ab_media_not_listable() {
  $conf = (string)file_get_contents(__DIR__ . '/../deploy/nginx.conf');
  assert_true((bool)preg_match('#location \^~ /mkt-media/ \{(.*?)\n  \}#s', $conf, $m), 'mkt-media location');
  assert_true(str_contains($m[1], 'autoindex off;'), 'autoindex off');
  assert_true(str_contains($m[1], 'location ~ ^/mkt-media/(w[0-9]+/)?(music/|.*/\.) { return 404; }'), 'music/ and hidden files 404');
  $ab = mkt_ab_setup();
  $keys = [];
  foreach ([$ab['wa'], $ab['wb']] as $w) $keys = array_merge($keys, ab_in($w, fn() => mkt_db()->query('SELECT media_key FROM campaigns')->fetchAll(PDO::FETCH_COLUMN)));
  assert_eq(7, count($keys)); // A: 1 campaign, B: 5 fillers + 1
  foreach ($keys as $k) assert_true((bool)preg_match('/^[a-f0-9]{32,}$/', (string)$k), "media_key $k");
  // the folder on disk is the key itself, inside the workspace's own media root
  ab_in($ab['wb'], fn() => assert_true(is_file(mkt_ws_media_root() . '/' . mkt_row('SELECT media_key FROM campaigns WHERE id = ?', [$ab['ids_b']['campaign']])['media_key'] . '/p1.png')));
}

function test_ab_oauth_state_cross() {
  $d = mcn_env();
  try {
    $ab = mkt_ab_setup(); $calls = [];
    mcn_meta_fake($calls);
    ab_in($ab['wb'], fn() => mkt_conn_clear('meta'));
    ab_as($ab['b']); $s = mcn_start('meta');
    assert_eq(1, count(mcn_rows()));
    ab_as($ab['a']);
    $r = mcn_callback('meta', ['code' => 'C', 'state' => $s]);
    assert_eq('/marketing-agent/dashboard/#connections?connect_error=bad_state', $r['_redirect']);
    assert_eq([0, 0], [count($calls), count(mcn_rows())], 'no provider call, state used up');
    assert_eq([false, false], [mcn_stored($ab['wb']), ab_in($ab['wb'], fn() => mkt_secret_isset('meta_user_token'))], 'nothing stored in B');
    assert_eq('TOKEN-A-MARK', ab_in($ab['wa'], fn() => mkt_secret_get('meta_page_token')), "A's own token untouched");
    assert_eq(false, ab_in($ab['wa'], fn() => mkt_secret_isset('meta_user_token')), 'nothing stored in A');
    assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_meta_users')->fetchColumn());
    assert_eq(0, mkt_ws_current());
  } finally { mpk_done($d); }
}

function test_ab_mail_spoof_dropped() {
  $ab = mkt_ab_setup();
  mkt_setting_set('owner_emails', 'owner@example.com'); $GLOBALS['TS_MAIL_FAKE'] = [];
  $count = fn() => [ab_in($ab['wa'], fn() => [(int)mkt_db()->query("SELECT COUNT(*) FROM mails WHERE kind = 'command'")->fetchColumn(), ab_max('jobs')]),
    ab_in($ab['wb'], fn() => [(int)mkt_db()->query("SELECT COUNT(*) FROM mails WHERE kind = 'command'")->fetchColumn(), ab_max('jobs')])];
  $before = $count();
  foreach (['mail.thesunny.in; dkim=fail header.d=beta.example; dmarc=fail header.from=beta.example', 'mail.thesunny.in; dkim=pass header.d=evil.example; dmarc=fail header.from=beta.example',
    'mail.thesunny.in; spf=pass smtp.mailfrom=beta.example'] as $ar) {
    $r = mkt_route_mail(mkt_test_mail(['from' => 'b@beta.example', 'subject' => AB_MARK . ' campaign', 'headers' => ['authentication-results' => [$ar]]]));
    assert_eq('ignored', $r['kind'], $ar); assert_eq('no_auth', $r['reason'], $ar);
  }
  assert_eq($before, $count(), 'no command and no job in A or B');
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
  assert_eq(0, mkt_ws_current());
}

function test_ab_suspended_read_only() {
  $ab = mkt_ab_setup();
  // suspended through the admin route (Task 3), then back to A's own session
  admin_in();
  $GLOBALS['TS_BODY'] = ['w' => $ab['wa'], 'status' => 'suspended'];
  [$c, $r] = mkt_capture(routes()['POST /api/admin/mkt-ws-status']);
  assert_eq(200, $c, json_encode($r)); assert_eq(true, $r['ok']);
  ab_as($ab['a']);
  $before = ab_in($ab['wa'], fn() => [ab_max('mails'), ab_max('websites'), ab_max('mydata_notes'), ab_max('jobs'), mkt_setting('brand_name')]);
  $checked = 0;
  foreach (array_diff(array_keys(mkt_member_post_routes()), AB_READ_ONLY_ALLOWED) as $p) {
    $r = ab_call("POST $p", [], ['text' => 'A campaign while suspended', 'title' => 't', 'body' => 'b', 'url' => 'https://alpha-two.example/', 'p' => 'meta',
      'brand_name' => 'Changed', 'id' => $ab['ids_a']['note'], 'business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com']);
    assert_eq(403, $r['_status'], "POST $p while suspended"); assert_eq('Your workspace is read-only. Renew your plan to continue.', $r['msg'] ?? null, $p);
    $checked++;
  }
  assert_true($checked >= 17);
  assert_eq($before, ab_in($ab['wa'], fn() => [ab_max('mails'), ab_max('websites'), ab_max('mydata_notes'), ab_max('jobs'), mkt_setting('brand_name')]));
  $o = ab_call('GET /api/mkt/my/overview');
  assert_eq(200, $o['_status']); assert_eq(true, $o['read_only']);
}

function test_ab_project_state_none_403() {
  mkt_ab_setup();
  setting_set('trial_mode', 'project');
  $c = mkt_test_member('c@gamma.example');
  assert_eq('none', project_access(user_by_email('c@gamma.example'), 'marketing-agent')['state']);
  $r = ab_call('GET /api/mkt/my/overview');
  assert_eq(403, $r['_status']); assert_eq('Please start the AI Marketing Agent trial first.', $r['msg']);
  assert_eq(403, ab_call('GET /api/mkt/my/workspaces')['_status']);
  assert_eq(403, ab_call('POST /api/mkt/my/onboard', [], ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'])['_status']);
  assert_eq([], mkt_ws_list($c['id']));
}

function test_ab_rate_limits() {
  $ab = mkt_ab_setup();
  for ($i = 1; $i <= 30; $i++) assert_eq('No file received.', ab_call('POST /api/mkt/my/mydata-upload')['msg'], "upload $i");
  $r = ab_call('POST /api/mkt/my/mydata-upload');
  assert_eq(429, $r['_status']); assert_eq('Too many uploads. Please wait a while.', $r['msg']);
  // KB refresh: the first queues; once that job is done, a second within the hour is refused
  assert_eq(true, ab_call('POST /api/mkt/my/kb-refresh')['ok']);
  ab_in($ab['wa'], fn() => mkt_db()->exec("UPDATE jobs SET status = 'done' WHERE kind = 'kb_refresh'"));
  $r = ab_call('POST /api/mkt/my/kb-refresh');
  assert_eq(429, $r['_status']); assert_eq('You can refresh once an hour.', $r['msg']);
  // the setup's own brief mail is one of today's commands
  $have = ab_in($ab['wa'], fn() => (int)mkt_db()->query("SELECT COUNT(*) FROM mails WHERE kind = 'command'")->fetchColumn());
  assert_eq(1, $have);
  for ($i = $have + 1; $i <= 20; $i++) assert_eq(true, ab_call('POST /api/mkt/my/campaign-new', [], ['text' => "Campaign number $i for the shop"])['ok'], "campaign $i");
  $r = ab_call('POST /api/mkt/my/campaign-new', [], ['text' => 'Campaign number 21 for the shop']);
  assert_eq(429, $r['_status']); assert_eq('You can start 20 campaigns a day. Please try again tomorrow.', $r['msg']);
  // B's limits are its own
  ab_as($ab['b']);
  assert_eq(true, ab_call('POST /api/mkt/my/campaign-new', [], ['text' => 'B campaign for the B shop'])['ok']);
  assert_eq('No file received.', ab_call('POST /api/mkt/my/mydata-upload')['msg']);
}

function test_ab_website_handlers() {
  $ab = mkt_ab_setup();
  $o = 'https://alpha-two.example/';
  $links = array_map(fn($i) => $o . "p$i", range(1, 21));
  $r = ab_call('POST /api/mkt/my/website-add', [], ['url' => $o, 'urls' => implode("\n", $links)]);
  assert_eq(false, $r['ok']); assert_eq('You can add up to 20 product and service links.', $r['msg']);
  assert_eq(1, ab_in($ab['wa'], fn() => (int)mkt_db()->query('SELECT COUNT(*) FROM websites')->fetchColumn()), 'nothing added');
  // over 20 lines (blank lines, repeats, CRLF) but 20 distinct links: kept, exactly 20
  $lines = array_merge(array_slice($links, 0, 20), ['', '  ', $links[0], $links[5]]);
  $r = ab_call('POST /api/mkt/my/website-add', [], ['url' => $o, 'urls' => implode("\r\n", $lines)]);
  assert_eq(true, $r['ok'], json_encode($r));
  $kept = ab_in($ab['wa'], fn() => json_decode((string)mkt_row('SELECT extra_urls_json FROM websites WHERE id = ?', [$r['id']])['extra_urls_json'], true));
  assert_eq(array_slice($links, 0, 20), $kept);
  // a site id from B
  foreach (['website-verify', 'website-delete'] as $p) {
    $r = ab_call("POST /api/mkt/my/$p", [], ['id' => $ab['ids_b']['website']]);
    assert_eq(404, $r['_status'], $p); assert_eq('Website not found.', $r['msg']); ab_no_mark($r, $p);
  }
  assert_eq(6, ab_in($ab['wb'], fn() => (int)mkt_db()->query('SELECT COUNT(*) FROM websites')->fetchColumn()));
  assert_eq(null, ab_in($ab['wb'], fn() => mkt_row('SELECT checked_at FROM websites WHERE id = ?', [$ab['ids_b']['website']])['checked_at']));
  // verified_at NULL is not verified in the overview; set, it is
  ab_in($ab['wa'], fn() => mkt_setting_set('website_url', 'https://alpha.example/'));
  assert_eq(false, ab_call('GET /api/mkt/my/overview')['business']['website_verified']);
  ab_in($ab['wa'], fn() => mkt_db()->exec("UPDATE websites SET verified_at = 5 WHERE kind = 'primary'"));
  assert_eq(true, ab_call('GET /api/mkt/my/overview')['business']['website_verified']);
  ab_in($ab['wa'], fn() => mkt_db()->exec("UPDATE websites SET verified_at = NULL WHERE kind = 'primary'"));
  $sites = ab_call('GET /api/mkt/my/websites')['sites'];
  assert_eq(null, $sites[0]['verified_at']); assert_eq('primary', $sites[0]['kind']);
}

// The web side loads api/lib only (api/boot.php); the worker adds worker/lib. Every MKT_ constant the web libs use must be
// defined by the web libs, or a member route fails with "Undefined constant" in production while the test run (which loads
// the worker libs too) passes.
function test_ab_web_libs_define_used_constants() {
  $used = []; $defined = [];
  foreach (glob(__DIR__ . '/../api/lib/*.php') as $f) {
    $src = preg_replace('/([\'"])MKT_[A-Z0-9_]+\1/', '', (string)file_get_contents($f)); // $GLOBALS['MKT_...'] keys are not constants
    preg_match_all('/\bMKT_[A-Z0-9_]+\b/', $src, $m); foreach ($m[0] as $c) $used[$c] = true;
    preg_match_all('/^\s*const\s+(MKT_[A-Z0-9_]+)\s*=/m', $src, $m); foreach ($m[1] as $c) $defined[$c] = true;
  }
  assert_eq([], array_keys(array_diff_key($used, $defined)), 'MKT_ constants used in api/lib but defined only outside it');
}
