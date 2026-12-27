<?php
// SSO login (sso.php), the tenant-pinned session, the alive check and the real-mode page guards. Every page request
// runs in its own php-cgi process through tv_request() (helpers.php), with a fake thesunny.in.

const TV_TOKEN = 'Abcdefghijklmnopqrstuvwxyz0123456789_-ABCDE';
const TV_NONCE = 'Nonce0123456789abcdefghijklmnopqrstuvwxyz_-';   // the browser's ts_sso_n cookie
const TV_UNAVAILABLE = 'We could not prepare your workspace. Please try again in a minute.';
const TV_SESSION_KEYS = ['alive_checked_at', 'alive_ok_at', 'grant_id', 'read_only', 'tenant_id', 'user_id', 'user_role'];

function tv_owner(int $id): array { return ['email' => "owner$id@sample-traders.example", 'name' => "Owner $id"]; }

function tv_redeem_answer(int $tenantId, array $o = []): array {
  return ['ok' => true, 'grant_id' => $o['grant_id'] ?? 40 + $tenantId, 'next' => $o['next'] ?? '', 'read_only' => $o['read_only'] ?? false,
    'user' => $o['user'] ?? ['id' => 100 + $tenantId, 'mobile' => '9000000042'] + tv_owner($tenantId),
    'tenant' => ['id' => $o['tenant_id'] ?? $tenantId, 'db' => "t{$tenantId}_tv", 'status' => $o['status'] ?? 'pending']];
}

// sign in to tenant $id through sso.php; returns the response (sid = the new session)
function tv_sso_login(int $id, array $o = [], array $get = []): array {
  $r = tv_request('sso.php', ['get' => ['t' => TV_TOKEN] + $get, 'cookies' => ['ts_sso_n' => TV_NONCE], 'central' => [
    '/api/sso/redeem' => tv_redeem_answer($id, $o), '/api/sso/provisioned' => ['ok' => true]]]);
  assert_eq('', $r['stderr'], 'sso.php stderr');
  assert_eq(302, $r['status'], 'sso.php redirects: ' . $r['body']);
  return $r;
}

// a page as tenant $sid's session; asserts a clean 200
function tv_page(string $sid, string $script, array $get = []): array {
  $r = tv_request($script, ['sid' => $sid, 'get' => $get]);
  assert_eq('', $r['stderr'], "$script stderr");
  assert_eq(200, $r['status'], "$script status: " . $r['location'] . ' ' . substr($r['body'], 0, 300));
  return $r;
}

function tv_add_customer(int $tid, string $name): void {
  $pdo = tv_pdo($tid);
  $cid = (int)$pdo->query('SELECT id FROM companies ORDER BY id LIMIT 1')->fetchColumn();
  $pdo->prepare('INSERT INTO customers (company_id, company_name) VALUES (?, ?)')->execute([$cid, $name]);
}

function tv_no_db(): array { return tv_prov()->query("SHOW DATABASES LIKE 't%\_tv'")->fetchAll(PDO::FETCH_COLUMN); }

function test_sso_redeem_pins_session_and_provisions() {
  $before = time();
  $r = tv_request('sso.php', ['sid' => 'oldsessionid0000000000000001', 'session_patch' => ['tenant_id' => 9, 'user_id' => 77, 'csrf' => 'old'],
    'get' => ['t' => TV_TOKEN], 'cookies' => ['ts_sso_n' => TV_NONCE], 'central' => [
    '/api/sso/redeem' => tv_redeem_answer(3), '/api/sso/provisioned' => ['ok' => true]]]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(302, $r['status'], $r['body']);
  assert_eq('admin/dashboard.php', $r['location']);
  assert_eq(['/api/sso/redeem', '/api/sso/provisioned'], tv_call_paths($r));
  assert_eq(['slug' => 'tview', 't' => TV_TOKEN, 'n' => TV_NONCE], $r['calls'][0]['body'], 'redeem body forwards the nonce cookie');
  assert_eq(['slug' => 'tview', 'tenant_id' => 3, 'ok' => true, 'error' => ''], $r['calls'][1]['body'], 'provisioned body');
  assert_true($r['sid'] !== '' && $r['sid'] !== 'oldsessionid0000000000000001', 'session id regenerated');
  $s = $r['session'];
  $keys = array_keys($s); sort($keys);
  assert_eq(TV_SESSION_KEYS, $keys, 'session holds exactly the SSO keys (old pinning dropped)');
  $uid = (int)tv_pdo(3)->query("SELECT id FROM users WHERE email = 'owner3@sample-traders.example' AND role = 'admin'")->fetchColumn();
  assert_true($uid > 0, 'owner provisioned in t3_tv');
  assert_eq($uid, $s['user_id']);
  assert_eq('admin', $s['user_role']);
  assert_eq(3, $s['tenant_id']);
  assert_eq(43, $s['grant_id']);
  assert_eq(false, $s['read_only']);
  assert_true($s['alive_ok_at'] >= $before && $s['alive_ok_at'] <= time(), 'alive_ok_at = now');
  assert_eq($s['alive_ok_at'], $s['alive_checked_at'], 'alive_checked_at = now');

  // the session works: the owner's own company on the dashboard, no alive call yet
  $d = tv_page($r['sid'], 'admin/dashboard.php');
  assert_true(strpos($d['body'], 'Owner 3&#039;s Company') !== false, 'own company on the dashboard');
  assert_eq([], tv_call_paths($d), 'alive not due yet');

  // tenant already ready: no provisioning report, but schema changes are re-applied (a dropped table comes back)
  tv_pdo(3)->exec('DROP TABLE stock_snaps');
  $x = tv_sso_login(3, ['status' => 'ready', 'next' => 'export', 'read_only' => true]);
  assert_eq('export_sql.php', $x['location'], 'next=export');
  assert_eq(['/api/sso/redeem'], tv_call_paths($x));
  assert_eq(true, $x['session']['read_only']);
  assert_eq($uid, $x['session']['user_id']);
  assert_true(in_array('stock_snaps', tv_pdo(3)->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'schema re-applied on SSO');
  assert_eq(1, (int)tv_pdo(3)->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'still one user');
  // any other next value goes to the dashboard (redirect targets are fixed)
  assert_eq('admin/dashboard.php', tv_sso_login(3, ['status' => 'ready', 'next' => 'https://evil.example/'])['location']);
}

function test_sso_provision_failure_503_no_exception_text() {
  $r = tv_request('sso.php', ['get' => ['t' => TV_TOKEN], 'cookies' => ['ts_sso_n' => TV_NONCE], 'session_patch' => ['tenant_id' => 1, 'user_id' => 1, 'csrf' => 'keep'],
    'central' => ['/api/sso/redeem' => tv_redeem_answer(4, ['user' => ['id' => 9, 'email' => 'not-an-email', 'name' => 'X']]), '/api/sso/provisioned' => ['ok' => true]]]);
  assert_eq(503, $r['status']);
  assert_true(strpos($r['body'], TV_UNAVAILABLE) !== false, 'message');
  assert_true(strpos($r['body'], 'Owner email') === false && strpos($r['body'], 'Exception') === false, 'no exception text shown');
  assert_eq(['/api/sso/redeem', '/api/sso/provisioned'], tv_call_paths($r));
  assert_eq(['slug' => 'tview', 'tenant_id' => 4, 'ok' => false, 'error' => 'provisioning failed: InvalidArgumentException'], $r['calls'][1]['body']);
  assert_true(strpos($r['stderr'], 'sso: provisioning tenant 4 failed') !== false, 'logged: ' . $r['stderr']);
  assert_true(!isset($r['session']['tenant_id']) && !isset($r['session']['user_id']), 'no session (stale pinning cleared)');
  assert_eq('keep', $r['session']['csrf'] ?? null, 'rest of the session untouched');
  // a "ready" tenant whose database is missing: 503 as well, nothing pinned
  $r = tv_request('sso.php', ['get' => ['t' => TV_TOKEN], 'cookies' => ['ts_sso_n' => TV_NONCE], 'central' => ['/api/sso/redeem' => tv_redeem_answer(5, ['status' => 'ready'])]]);
  assert_eq(503, $r['status']);
  assert_true(strpos($r['body'], TV_UNAVAILABLE) !== false && strpos($r['body'], 'SQLSTATE') === false, 'message, no SQL error');
  assert_true(!isset($r['session']['tenant_id']), 'no session');
}

function test_sso_bad_token_no_session() {
  $cases = [
    'refused' => ['ok' => false, 'msg' => 'Invalid or expired token.'],
    'network error' => null,
    'tenant id 0' => tv_redeem_answer(1, ['tenant_id' => 0]),
    'tenant id as string' => tv_redeem_answer(1, ['tenant_id' => '1']),
    'negative tenant id' => tv_redeem_answer(1, ['tenant_id' => -1]),
    'ok as string' => ['ok' => 'yes'] + tv_redeem_answer(1),
    'no user' => array_diff_key(tv_redeem_answer(1), ['user' => 1]),
  ];
  foreach ($cases as $what => $answer) {
    $r = tv_request('sso.php', ['sid' => 'victimsession000000000000001', 'session_patch' => ['csrf' => 'victim'], 'get' => ['t' => TV_TOKEN],
      'cookies' => ['ts_sso_n' => TV_NONCE], 'central' => ['/api/sso/redeem' => $answer, '/api/sso/provisioned' => ['ok' => true]]]);
    assert_eq('', $r['stderr'], "$what: stderr");
    assert_eq(400, $r['status'], $what);
    assert_true(strpos($r['body'], 'This sign-in link is not valid or has expired.') !== false, "$what: message");
    assert_true(!isset($r['session']['tenant_id']) && !isset($r['session']['user_id']), "$what: no session");
    assert_eq(['/api/sso/redeem'], tv_call_paths($r), "$what: no provisioning");
    assert_eq('victimsession000000000000001', $r['sid'], "$what: the browser's existing session is left alone");
  }
  // no token, or a token that is not a string: central is not even asked
  foreach ([[], ['t' => ''], ['t' => ['x']], ['t' => str_repeat('a', 101)]] as $get) {
    $r = tv_request('sso.php', ['get' => $get, 'central' => ['/api/sso/redeem' => tv_redeem_answer(1)]]);
    assert_eq(400, $r['status'], json_encode($get));
    assert_eq([], tv_call_paths($r));
  }
  assert_eq([], tv_no_db(), 'nothing provisioned');
}

function test_second_tenant_sees_only_own_customers() {
  $s1 = tv_sso_login(1);
  tv_add_customer(1, 'Zebra Traders');
  $s2 = tv_sso_login(2);
  tv_add_customer(2, 'Lotus Stores');
  $p1 = tv_page($s1['sid'], 'admin/customers.php');
  assert_true(strpos($p1['body'], 'Zebra Traders') !== false, 'tenant 1 sees its customer');
  assert_true(strpos($p1['body'], 'Lotus Stores') === false, 'tenant 1 does not see tenant 2');
  $p2 = tv_page($s2['sid'], 'admin/customers.php');
  assert_true(strpos($p2['body'], 'Lotus Stores') !== false, 'tenant 2 sees its customer');
  assert_true(strpos($p2['body'], 'Zebra Traders') === false, 'tenant 2 sees no customer of tenant 1');
  assert_true(strpos($p2['body'], 'Owner 2&#039;s Company') !== false, 'tenant 2 company');
}

function test_query_param_tenant_ignored() {
  tv_sso_login(1);
  tv_add_customer(1, 'Zebra Traders');
  $s2 = tv_sso_login(2);
  $cid1 = (int)tv_pdo(1)->query('SELECT id FROM companies LIMIT 1')->fetchColumn();
  $evil = ['tenant' => 1, 'tenant_id' => 1, 'switch_company' => $cid1 + 100, 'db' => 't1_tv'];
  $g = tv_page($s2['sid'], 'admin/customers.php', $evil);
  assert_true(strpos($g['body'], 'Zebra Traders') === false, 'GET params do not switch tenant');
  // a real POST (the session's own csrf token, so it is accepted) with tenant params: it lands in tenant 2
  $csrf = (string)tv_page($s2['sid'], 'admin/customers.php')['session']['csrf'];
  $p = tv_request('admin/customers.php', ['sid' => $s2['sid'], 'get' => ['tenant_id' => 1], 'post' => $evil + ['csrf' => $csrf, 'action' => 'save', 'company_name' => 'Posted Customer']]);
  assert_eq('', $p['stderr'], 'POST stderr');
  assert_eq(302, $p['status'], 'POST accepted: ' . $p['body']);
  assert_eq(2, $p['session']['tenant_id'], 'session still pinned to tenant 2');
  assert_eq(1, (int)tv_pdo(2)->query("SELECT COUNT(*) FROM customers WHERE company_name = 'Posted Customer'")->fetchColumn(), 'saved in tenant 2');
  assert_eq(0, (int)tv_pdo(1)->query("SELECT COUNT(*) FROM customers WHERE company_name = 'Posted Customer'")->fetchColumn(), 'not in tenant 1');
  // sso.php itself takes the tenant and next only from the redeem answer
  $s = tv_sso_login(2, ['status' => 'ready'], ['tenant' => 1, 'tenant_id' => 1, 'next' => 'export']);
  assert_eq(2, $s['session']['tenant_id']);
  assert_eq('admin/dashboard.php', $s['location'], 'next comes from the redeem answer only');
}

function test_alive_false_ends_session() {
  $s = tv_sso_login(5);
  $alive = fn(array $answer, int $age) => tv_request('admin/dashboard.php', ['sid' => $s['sid'],
    'session_patch' => ['alive_checked_at' => time() - $age, 'alive_ok_at' => time() - $age], 'central' => ['/api/sso/alive' => $answer]]);
  // checked 290 s ago: not asked again
  $r = $alive(['ok' => true, 'alive' => false, 'read_only' => false], 290);
  assert_eq(200, $r['status']);
  assert_eq([], tv_call_paths($r));
  // 300 s: asked; alive:true refreshes read_only and both times
  $r = $alive(['ok' => true, 'alive' => true, 'read_only' => true], 300);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(200, $r['status']);
  assert_eq(['/api/sso/alive'], tv_call_paths($r));
  assert_eq(['slug' => 'tview', 'grant_id' => 45], $r['calls'][0]['body']);
  assert_eq(true, $r['session']['read_only']);
  assert_true($r['session']['alive_ok_at'] >= time() - 5 && $r['session']['alive_checked_at'] >= time() - 5, 'times refreshed');
  // alive:false ends it at once
  $r = $alive(['ok' => true, 'alive' => false, 'read_only' => false], 300);
  assert_eq(302, $r['status']);
  assert_eq('https://thesunny.in/login.html', $r['location']);
  assert_eq('', $r['sid'], 'session destroyed');
  $after = tv_request('admin/dashboard.php', ['sid' => $s['sid']]);
  assert_eq('https://thesunny.in/desk.html', $after['location'], 'old cookie has no session any more');
}

function test_alive_grace_900() {
  $s = tv_sso_login(6);
  // central unreachable, last good answer 890 s ago: keep the session, remember the check
  $r = tv_request('admin/dashboard.php', ['sid' => $s['sid'], 'session_patch' => ['alive_checked_at' => time() - 300, 'alive_ok_at' => time() - 890],
    'central' => ['/api/sso/alive' => null]]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(200, $r['status']);
  assert_eq(['/api/sso/alive'], tv_call_paths($r));
  assert_true($r['session']['alive_checked_at'] >= time() - 5, 'alive_checked_at updated');
  assert_true($r['session']['alive_ok_at'] <= time() - 890, 'alive_ok_at not updated without a good answer');
  // next request within 300 s of that check: no call
  $r2 = tv_request('admin/dashboard.php', ['sid' => $s['sid'], 'central' => ['/api/sso/alive' => null]]);
  assert_eq(200, $r2['status']);
  assert_eq([], tv_call_paths($r2));
  // an error answer counts as no answer
  $r3 = tv_request('admin/dashboard.php', ['sid' => $s['sid'], 'session_patch' => ['alive_checked_at' => time() - 300, 'alive_ok_at' => time() - 600],
    'central' => ['/api/sso/alive' => ['ok' => false, 'msg' => 'Bad key']]]);
  assert_eq(200, $r3['status'], 'error answer within grace');
  // 900 s since the last good answer: the session ends
  $r4 = tv_request('admin/dashboard.php', ['sid' => $s['sid'], 'session_patch' => ['alive_checked_at' => time() - 300, 'alive_ok_at' => time() - 900],
    'central' => ['/api/sso/alive' => null]]);
  assert_eq(302, $r4['status']);
  assert_eq('https://thesunny.in/login.html', $r4['location']);
  assert_eq('', $r4['sid'], 'session destroyed');
}

// a stand-in for api/tally.php (Task 4) in a copy of the app layout: it only includes bootstrap.php
function tv_fake_tally_app(): string {
  $dir = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/fakeapp';
  if (!is_dir("$dir/api")) mkdir("$dir/api", 0700, true);
  file_put_contents("$dir/api/tally.php", '<?php require ' . var_export(TV_APP . '/includes/bootstrap.php', true) . '; echo "reached pdo=" . var_export($pdo, true);');
  return $dir;
}

function test_blocked_pages_real_mode() {
  $s = tv_sso_login(7);
  foreach (['admin/users.php', 'admin/profile.php', 'admin/devices.php'] as $page) {
    foreach (['with session' => $s['sid'], 'without session' => ''] as $how => $sid) {
      foreach (['GET' => null, 'POST' => ['csrf' => 'x', 'action' => 'save']] as $m => $post) {
        $r = tv_request($page, ['sid' => $sid] + ($post ? ['post' => $post] : []));
        assert_eq(403, $r['status'], "$m $page $how");
        assert_true(strpos($r['body'], 'Managed by your thesunny.in account') !== false, "$page $how: message");
      }
    }
  }
  // no session: every other page sends the visitor to thesunny.in
  foreach (['admin/dashboard.php', 'admin/customers.php', 'admin/tally.php', 'admin/settings.php', 'export_sql.php', 'index.php'] as $page) {
    $r = tv_request($page);
    assert_eq(302, $r['status'], $page);
    assert_eq('https://thesunny.in/desk.html', $r['location'], $page);
  }
  // the pages T3 keeps work in real mode
  foreach (['admin/tally.php', 'admin/companies.php', 'admin/settings.php', 'admin/import.php'] as $page) tv_page($s['sid'], $page);
  assert_true(strpos(tv_page($s['sid'], 'admin/export.php', ['type' => 'customers'])['body'], 'Customer') !== false, 'CSV export kept');
  $menu = tv_page($s['sid'], 'admin/dashboard.php')['body'];
  foreach (['href="users.php"', 'href="profile.php"', 'href="devices.php"'] as $link) assert_true(strpos($menu, $link) === false, "menu hides $link");
  assert_eq('admin/dashboard.php', tv_request('index.php', ['sid' => $s['sid']])['location'], 'index.php with a session');
  foreach (['' => 'without', $s['sid'] => 'with'] as $sid => $how) {
    $r = tv_request('login.php', ['sid' => $sid]);
    assert_eq('https://thesunny.in/login.html?next=https://receivables.thesunny.in/', $r['location'], "login.php $how a session");
    $r = tv_request('login.php', ['sid' => $sid, 'post' => ['email' => 'owner7@sample-traders.example', 'password' => 'x']]);
    assert_eq('https://thesunny.in/login.html?next=https://receivables.thesunny.in/', $r['location'], "POST login.php $how a session");
  }
  // a pinned tenant whose database does not exist (any more): the 503 text, never the error itself
  $r = tv_request('admin/dashboard.php', ['session_patch' => ['tenant_id' => 8, 'user_id' => 1, 'grant_id' => 1, 'alive_ok_at' => time(), 'alive_checked_at' => time()]]);
  assert_eq(503, $r['status'], 'missing tenant db');
  assert_true(strpos($r['body'], TV_UNAVAILABLE) !== false, 'message');
  assert_true(strpos($r['body'], 'SQLSTATE') === false && strpos($r['body'], 'u8_tv') === false, 'no error text');
  // the gates leave api/tally.php alone (no session, key auth in Task 4), even read-only
  $app = tv_fake_tally_app();
  $r = tv_request('api/tally.php', ['app' => $app, 'post' => ['x' => 1]]);
  assert_eq(200, $r['status'], 'api/tally.php not gated: ' . $r['location']);
  assert_eq('reached pdo=NULL', $r['body']);
  $r = tv_request('api/tally.php', ['app' => $app, 'sid' => $s['sid'], 'session_patch' => ['read_only' => true], 'post' => ['x' => 1]]);
  assert_eq(200, $r['status'], 'api/tally.php not read-only gated');
  assert_eq('reached pdo=NULL', $r['body'], 'api/tally.php gets no session tenant');
  // logout ends the session and goes to the desk
  $r = tv_request('logout.php', ['sid' => $s['sid']]);
  assert_eq('', $r['stderr'], 'logout stderr');
  assert_eq('https://thesunny.in/desk.html', $r['location'], 'logout.php');
  assert_eq('', $r['sid'], 'logout destroys the session');
  assert_eq('https://thesunny.in/desk.html', tv_request('admin/dashboard.php', ['sid' => $s['sid']])['location'], 'logged out');
}

// copy of the app whose demo config points at a tview_demo database on the test server (nothing else changed)
function tv_demo_app(): string {
  $dst = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/demoapp';
  if (!is_dir($dst)) {
    mkdir($dst, 0700, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TV_APP, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
      $to = $dst . '/' . substr(str_replace('\\', '/', $f->getPathname()), strlen(TV_APP) + 1);
      if ($f->isDir()) { if (!is_dir($to)) mkdir($to, 0700, true); } else copy($f->getPathname(), $to);
    }
    $cfg = "$dst/config/database.php";
    $n = 0;
    file_put_contents($cfg, str_replace("'thesunny-tview-db'", var_export('127.0.0.1;port=' . (int)getenv('TV_DB_PORT'), true), (string)file_get_contents($cfg), $n));
    assert_eq(1, $n, 'demo host replaced');
  }
  $root = tv_root();
  $root->exec('DROP DATABASE IF EXISTS tview_demo');
  $root->exec('CREATE DATABASE tview_demo');
  $root->exec("CREATE USER IF NOT EXISTS 'tview_demo'@'%' IDENTIFIED BY ''");
  $root->exec("GRANT ALL ON tview_demo.* TO 'tview_demo'@'%'");
  $root->exec('USE tview_demo');
  tv_migrate($root);
  $root->prepare("INSERT INTO users (name, email, password, role) VALUES ('Demo', 'demo@thesunny.in', ?, 'admin')")->execute([password_hash('Demo@2026', PASSWORD_DEFAULT)]);
  $cid = (int)$root->query('SELECT id FROM companies LIMIT 1')->fetchColumn();
  $root->exec("INSERT INTO user_companies (user_id, company_id) SELECT id, $cid FROM users");
  return $dst;
}

function test_demo_login_unchanged() {
  $app = tv_demo_app();
  $demo = ['app' => $app, 'env' => ['TVIEW_MODE' => false]];
  try {
    $r = tv_request('login.php', $demo);
    assert_eq('', $r['stderr'], 'login stderr');
    assert_eq(200, $r['status'], 'demo login page: ' . $r['location']);
    assert_true(strpos($r['body'], '<b>demo@thesunny.in</b> / <b>Demo@2026</b>') !== false, 'demo credentials shown');
    $csrf = (string)$r['session']['csrf'];
    $r = tv_request('login.php', $demo + ['sid' => $r['sid'], 'post' => ['csrf' => $csrf, 'email' => 'demo@thesunny.in', 'password' => 'Demo@2026']]);
    assert_eq('', $r['stderr'], 'login POST stderr');
    assert_eq('admin/dashboard.php', $r['location'], 'demo password login works');
    $sid = $r['sid'];
    assert_true((int)($r['session']['user_id'] ?? 0) > 0 && !isset($r['session']['tenant_id']), 'demo session, no tenant');
    $d = tv_request('admin/dashboard.php', $demo + ['sid' => $sid]);
    assert_eq(200, $d['status'], 'demo dashboard');
    assert_eq([], tv_call_paths($d), 'no thesunny.in calls in the demo');
    // the demo guard answers as before
    foreach (['admin/users.php', 'admin/profile.php', 'admin/devices.php', 'admin/tally.php', 'admin/settings.php'] as $page) {
      $g = tv_request($page, $demo + ['sid' => $sid]);
      assert_eq(403, $g['status'], "demo $page");
      assert_true(strpos($g['body'], 'Not available in the demo') !== false, "demo guard text on $page");
    }
    $g = tv_request('admin/companies.php', $demo + ['sid' => $sid, 'post' => ['csrf' => $csrf]]);
    assert_eq(403, $g['status'], 'demo companies POST');
    // no SSO and no SQL export in the demo; logout goes back to the demo login
    foreach (['sso.php' => ['t' => TV_TOKEN], 'export_sql.php' => []] as $page => $get) {
      $x = tv_request($page, $demo + ['sid' => $sid, 'get' => $get, 'central' => ['/api/sso/redeem' => tv_redeem_answer(1)]]);
      assert_eq(404, $x['status'], "demo $page");
      assert_eq([], tv_call_paths($x), "demo $page: no calls");
    }
    assert_eq('login.php', tv_request('logout.php', $demo + ['sid' => $sid])['location'], 'demo logout');
  } finally {
    tv_root()->exec('DROP DATABASE IF EXISTS tview_demo');
    tv_root()->exec("DROP USER IF EXISTS 'tview_demo'@'%'");
  }
}
