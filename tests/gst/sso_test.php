<?php
// SSO login (sso.php), the tenant-pinned session, the alive check and the real-mode page guards. Every page request
// runs in its own php-cgi process through gst_request() (helpers.php), with a fake thesunny.in.

const TOKEN = 'Abcdefghijklmnopqrstuvwxyz0123456789_-ABCDE';
const NONCE = 'Nonce0123456789abcdefghijklmnopqrstuvwxyz_-';   // the browser's ts_sso_n cookie (R7)

function redeem_answer(int $tenantId, array $o = []): array {
  return ['ok' => true, 'grant_id' => $o['grant_id'] ?? 40 + $tenantId, 'next' => $o['next'] ?? '', 'read_only' => $o['read_only'] ?? false,
    'user' => $o['user'] ?? ['id' => 100 + $tenantId, 'email' => "owner$tenantId@example.com", 'name' => "Owner $tenantId", 'mobile' => '9000000042'],
    'tenant' => ['id' => $o['tenant_id'] ?? $tenantId, 'db' => "t{$tenantId}_gst", 'status' => $o['status'] ?? 'pending']];
}

// sign in to tenant $id through sso.php; returns the response (sid = the new session)
function sso_login(int $id, array $o = [], array $get = []): array {
  $r = gst_request('sso.php', ['get' => ['t' => TOKEN] + $get, 'cookies' => ['ts_sso_n' => NONCE], 'nonce' => NONCE, 'central' => [
    '/api/sso/redeem' => redeem_answer($id, $o), '/api/sso/provisioned' => ['ok' => true]]]);
  assert_eq('', $r['stderr'], 'sso.php stderr');
  assert_eq(302, $r['status'], 'sso.php redirects: ' . $r['body']);
  return $r;
}

function call_paths(array $r): array { return array_column($r['calls'], 'path'); }

function test_sso_redeem_starts_pinned_session_and_provisions() {
  $before = time();
  $r = gst_request('sso.php', ['sid' => 'oldsessionid0000000000000001', 'get' => ['t' => TOKEN], 'cookies' => ['ts_sso_n' => NONCE], 'nonce' => NONCE, 'central' => [
    '/api/sso/redeem' => redeem_answer(3), '/api/sso/provisioned' => ['ok' => true]]]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(302, $r['status']);
  assert_eq('dashboard.php', $r['location']);
  assert_eq(['/api/sso/redeem', '/api/sso/provisioned'], call_paths($r));
  assert_eq(['slug' => 'gst-bill', 't' => TOKEN, 'n' => NONCE], $r['calls'][0]['body'], 'redeem body forwards the nonce cookie');
  assert_eq(['slug' => 'gst-bill', 'tenant_id' => 3, 'ok' => true, 'error' => ''], $r['calls'][1]['body'], 'provisioned body');
  assert_true($r['sid'] !== '' && $r['sid'] !== 'oldsessionid0000000000000001', 'session id regenerated');
  $s = $r['session'];
  $uid = (int)tenant_pdo(3)->query("SELECT id FROM users WHERE email = 'owner3@example.com' AND role = 'admin'")->fetchColumn();
  assert_true($uid > 0, 'owner provisioned in t3_gst');
  assert_eq($uid, $s['uid']);
  assert_eq(3, $s['tenant_id']);
  assert_eq(43, $s['grant_id']);
  assert_eq(false, $s['read_only']);
  assert_true($s['alive_ok_at'] >= $before && $s['alive_ok_at'] <= time(), 'alive_ok_at = now');
  assert_eq($s['alive_ok_at'], $s['alive_checked_at'], 'alive_checked_at = now (R2)');

  // the session works: the dashboard of the owner's company, no alive call yet
  $d = gst_request('dashboard.php', ['sid' => $r['sid']]);
  assert_eq('', $d['stderr'], 'dashboard stderr');
  assert_eq(200, $d['status']);
  assert_true(strpos($d['body'], 'Owner 3&#039;s business') !== false, 'own company on the dashboard');
  assert_eq([], call_paths($d), 'alive not due yet');
  assert_true(!is_dir(dirname(GST_APP) . '/gstbill_backups') && !is_dir(GST_APP . '/storage'), 'no shared backup folder in real mode');

  // tenant already ready: no provisioning; next=export goes to backup.php; read_only is taken from redeem
  $x = sso_login(3, ['status' => 'ready', 'next' => 'export', 'read_only' => true]);
  assert_eq('backup.php', $x['location']);
  assert_eq(['/api/sso/redeem'], call_paths($x));
  assert_eq(true, $x['session']['read_only']);
  assert_eq($uid, $x['session']['uid']);
  // any other next value goes to the dashboard (redirect targets are fixed)
  assert_eq('dashboard.php', sso_login(3, ['status' => 'ready', 'next' => 'https://evil.example/'])['location']);
}

function test_sso_provision_failure_reports_and_shows_503() {
  // the browser still has an older session pinned to tenant 1: it is cleared before provisioning tenant 4
  $r = gst_request('sso.php', ['get' => ['t' => TOKEN], 'session_patch' => ['tenant_id' => 1, 'uid' => 1, 'csrf' => 'keep'], 'central' => [
    '/api/sso/redeem' => redeem_answer(4, ['user' => ['id' => 9, 'email' => 'not-an-email', 'name' => 'X', 'mobile' => '']]),
    '/api/sso/provisioned' => ['ok' => true]]]);
  assert_eq(503, $r['status']);
  assert_true(strpos($r['body'], 'We could not prepare your workspace. Please try again in a minute.') !== false, 'message');
  assert_eq(['/api/sso/redeem', '/api/sso/provisioned'], call_paths($r));
  // thesunny.in gets a generic error; the raw message stays in the error log
  assert_eq(['slug' => 'gst-bill', 'tenant_id' => 4, 'ok' => false, 'error' => 'provisioning failed: InvalidArgumentException'], $r['calls'][1]['body']);
  assert_true(strpos($r['stderr'], 'sso: provisioning tenant 4 failed: Owner email is not valid.') !== false, 'raw message logged: ' . $r['stderr']);
  assert_true(!isset($r['session']['tenant_id']) && !isset($r['session']['uid']), 'no session (stale tenant cleared)');
  assert_eq('keep', $r['session']['csrf'] ?? null, 'rest of the session untouched');
}

function test_sso_bad_token_shows_error_no_session() {
  $cases = [
    'refused' => ['ok' => false, 'msg' => 'Invalid or expired token.'],
    'network error' => null,
    'tenant id 0' => redeem_answer(1, ['tenant_id' => 0]),
    'tenant id as string' => redeem_answer(1, ['tenant_id' => '1']),
    'negative tenant id' => redeem_answer(1, ['tenant_id' => -1]),
  ];
  foreach ($cases as $what => $answer) {
    $r = gst_request('sso.php', ['get' => ['t' => TOKEN], 'central' => ['/api/sso/redeem' => $answer]]);
    assert_eq('', $r['stderr'], "$what: stderr");
    assert_eq(400, $r['status'], $what);
    assert_true(strpos($r['body'], 'This sign-in link is not valid or has expired.') !== false, "$what: message");
    assert_true(!isset($r['session']['tenant_id']) && !isset($r['session']['uid']), "$what: no session");
    assert_eq(['/api/sso/redeem'], call_paths($r), "$what: no provisioning");
  }
  // no token at all: central is not even asked
  $r = gst_request('sso.php', ['central' => ['/api/sso/redeem' => redeem_answer(1)]]);
  assert_eq(400, $r['status']);
  assert_eq([], call_paths($r));
  assert_eq([], gst_prov()->query("SHOW DATABASES LIKE 't%\_gst'")->fetchAll(PDO::FETCH_COLUMN), 'nothing provisioned');
}

// R7: a token link opened in another browser (no ts_sso_n cookie, or that browser's own different one) is refused
function test_sso_nonce_cookie_must_match_grant() {
  foreach (['no cookie' => [], 'other cookie' => ['ts_sso_n' => 'Other0123456789abcdefghijklmnopqrstuvwxyz_-'], 'empty cookie' => ['ts_sso_n' => '']] as $what => $cookies) {
    $r = gst_request('sso.php', ['sid' => 'victimsession000000000000001', 'session_patch' => ['csrf' => 'victim'], 'get' => ['t' => TOKEN], 'cookies' => $cookies, 'nonce' => NONCE,
      'central' => ['/api/sso/redeem' => redeem_answer(1), '/api/sso/provisioned' => ['ok' => true]]]);
    assert_eq(400, $r['status'], $what);
    assert_true(strpos($r['body'], 'This sign-in link is not valid or has expired.') !== false, "$what: message");
    assert_eq(['/api/sso/redeem'], call_paths($r), "$what: refused at redeem, nothing provisioned");
    assert_eq($cookies['ts_sso_n'] ?? '', $r['calls'][0]['body']['n'], "$what: the browser's own cookie is forwarded");
    assert_true(!isset($r['session']['tenant_id']) && !isset($r['session']['uid']), "$what: no session");
    assert_eq('victimsession000000000000001', $r['sid'], "$what: the browser's existing session is left alone");
  }
  assert_eq([], gst_prov()->query("SHOW DATABASES LIKE 't%\_gst'")->fetchAll(PDO::FETCH_COLUMN), 'nothing provisioned');
}

// a customer of tenant 1 with a party "Zebra Traders"
function tenant1_with_party(): array {
  $s1 = sso_login(1);
  as_tenant(1, function () {
    $cid = (int)val('SELECT id FROM companies LIMIT 1');
    q("INSERT INTO parties (company_id, type, name) VALUES (?, 'customer', 'Zebra Traders')", [$cid]);
  });
  return $s1;
}

function test_second_tenant_sees_only_own_data() {
  $s1 = tenant1_with_party();
  $s2 = sso_login(2);
  $p1 = gst_request('parties.php', ['sid' => $s1['sid'], 'get' => ['t' => 'customer']]);
  assert_eq(200, $p1['status']);
  assert_true(strpos($p1['body'], 'Zebra Traders') !== false, 'tenant 1 sees its party');
  $p2 = gst_request('parties.php', ['sid' => $s2['sid'], 'get' => ['t' => 'customer']]);
  assert_eq('', $p2['stderr'], 'stderr');
  assert_eq(200, $p2['status']);
  assert_true(strpos($p2['body'], 'Owner 2&#039;s business') !== false, 'tenant 2 page');
  assert_true(strpos($p2['body'], 'Zebra Traders') === false, 'tenant 2 sees no party of tenant 1');
  assert_eq(0, as_tenant(2, fn() => (int)val('SELECT COUNT(*) FROM parties')), 'tenant 2 database has no parties');
}

function test_query_param_tenant_is_ignored() {
  tenant1_with_party();
  $s2 = sso_login(2);
  $cid1 = as_tenant(1, fn() => (int)val('SELECT id FROM companies LIMIT 1'));
  $evil = ['t' => 'customer', 'tenant' => 1, 'tenant_id' => 1, 'company' => $cid1, 'db' => 't1_gst'];
  $g = gst_request('parties.php', ['sid' => $s2['sid'], 'get' => $evil]);
  assert_eq(200, $g['status']);
  assert_true(strpos($g['body'], 'Zebra Traders') === false, 'GET params do not switch tenant');
  // a real POST (the session's own csrf token, so it is accepted) with tenant/company params: it lands in tenant 2
  $csrf = (string)$g['session']['csrf'];
  $p = gst_request('parties.php', ['sid' => $s2['sid'], 'get' => $evil, 'post' => $evil + ['csrf' => $csrf, 'name' => 'Posted Party', 'type' => 'customer', 'state_code' => '07']]);
  assert_eq('', $p['stderr'], 'POST stderr');
  assert_eq(302, $p['status'], 'POST accepted: ' . $p['body']);
  assert_true(in_array(['ok', 'Customer added.'], $p['session']['flash'] ?? [], true), 'party saved');
  assert_eq(2, $p['session']['tenant_id'], 'session still pinned to tenant 2');
  assert_eq(1, as_tenant(2, fn() => (int)val("SELECT COUNT(*) FROM parties WHERE name = 'Posted Party'")), 'saved in tenant 2');
  assert_eq(0, as_tenant(1, fn() => (int)val("SELECT COUNT(*) FROM parties WHERE name = 'Posted Party'")), 'not in tenant 1');
  $l = gst_request('parties.php', ['sid' => $s2['sid'], 'get' => $evil]);
  assert_true(strpos($l['body'], 'Zebra Traders') === false && strpos($l['body'], 'Posted Party') !== false, 'tenant 2 list after the POST');
  // sso.php itself takes the tenant only from the redeem answer
  $s = sso_login(2, ['status' => 'ready'], ['tenant' => 1, 'tenant_id' => 1, 'next' => 'export']);
  assert_eq(2, $s['session']['tenant_id']);
  assert_eq('dashboard.php', $s['location'], 'next comes from the redeem answer only');
}

function test_alive_false_ends_session() {
  $s = sso_login(5);
  $alive = fn(array $answer, int $age) => gst_request('dashboard.php', ['sid' => $s['sid'],
    'session_patch' => ['alive_checked_at' => time() - $age, 'alive_ok_at' => time() - $age], 'central' => ['/api/sso/alive' => $answer]]);
  // checked 290 s ago: not asked again (a margin: the request runs a moment later in another process)
  $r = $alive(['ok' => true, 'alive' => false, 'read_only' => false], 290);
  assert_eq(200, $r['status']);
  assert_eq([], call_paths($r));
  // 300 s: asked; alive:true refreshes read_only and both times
  $r = $alive(['ok' => true, 'alive' => true, 'read_only' => true], 300);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(200, $r['status']);
  assert_eq(['/api/sso/alive'], call_paths($r));
  assert_eq(['slug' => 'gst-bill', 'grant_id' => 45], $r['calls'][0]['body']);
  assert_eq(true, $r['session']['read_only']);
  assert_true($r['session']['alive_ok_at'] >= time() - 5 && $r['session']['alive_checked_at'] >= time() - 5, 'times refreshed');
  // alive:false ends it at once
  $r = $alive(['ok' => true, 'alive' => false, 'read_only' => false], 300);
  assert_eq(302, $r['status']);
  assert_eq('https://thesunny.in/login.html', $r['location']);
  assert_eq('', $r['sid'], 'session destroyed');
  $after = gst_request('dashboard.php', ['sid' => $s['sid']]);
  assert_eq('https://thesunny.in/desk.html', $after['location'], 'old cookie has no session any more');
}

function test_alive_network_error_grace_900() {
  $s = sso_login(6);
  // central unreachable, last good answer 890 s ago (a margin for the request's own clock): keep the session, remember the check
  $r = gst_request('dashboard.php', ['sid' => $s['sid'], 'session_patch' => ['alive_checked_at' => time() - 300, 'alive_ok_at' => time() - 890],
    'central' => ['/api/sso/alive' => null]]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(200, $r['status']);
  assert_eq(['/api/sso/alive'], call_paths($r));
  assert_true($r['session']['alive_checked_at'] >= time() - 5, 'alive_checked_at updated');
  assert_true($r['session']['alive_ok_at'] <= time() - 890, 'alive_ok_at not updated without a good answer');
  // next request within 300 s of that check: no call
  $r2 = gst_request('dashboard.php', ['sid' => $s['sid'], 'central' => ['/api/sso/alive' => null]]);
  assert_eq(200, $r2['status']);
  assert_eq([], call_paths($r2));
  // 900 s since the last good answer: the session ends
  $r3 = gst_request('dashboard.php', ['sid' => $s['sid'], 'session_patch' => ['alive_checked_at' => time() - 300, 'alive_ok_at' => time() - 900],
    'central' => ['/api/sso/alive' => null]]);
  assert_eq(302, $r3['status']);
  assert_eq('https://thesunny.in/login.html', $r3['location']);
  assert_eq('', $r3['sid'], 'session destroyed');
}

function test_blocked_pages_in_real_mode() {
  $s = sso_login(7);
  foreach (['users.php', 'profile.php', 'install.php', 'backups.php', 'cron_backup.php'] as $page) {
    foreach (['with session' => $s['sid'], 'without session' => ''] as $how => $sid) {
      $r = gst_request($page, ['sid' => $sid]);
      assert_eq(403, $r['status'], "$page $how");
      assert_true(strpos($r['body'], 'Managed by your thesunny.in account') !== false, "$page $how: message");
    }
  }
  // no session: every other page sends the visitor to thesunny.in
  // (view.php is the public share page: readonly_test.php covers it)
  foreach (['dashboard.php', 'parties.php', 'backup.php', 'index.php'] as $page) {
    $r = gst_request($page);
    assert_eq(302, $r['status'], $page);
    assert_eq('https://thesunny.in/desk.html', $r['location'], $page);
  }
  $r = gst_request('login.php');
  assert_eq('https://thesunny.in/login.html?next=https://gst.thesunny.in/', $r['location'], 'login.php');
  $r = gst_request('login.php', ['sid' => $s['sid']]);
  assert_eq('https://thesunny.in/login.html?next=https://gst.thesunny.in/', $r['location'], 'login.php with a session');
  $r = gst_request('logout.php', ['sid' => $s['sid']]);
  assert_eq('', $r['stderr'], 'logout stderr');
  assert_eq('https://thesunny.in/desk.html', $r['location'], 'logout.php');
  assert_eq('', $r['sid'], 'logout destroys the session');
  assert_eq('https://thesunny.in/desk.html', gst_request('dashboard.php', ['sid' => $s['sid']])['location'], 'logged out');
}

function test_demo_mode_login_unchanged() {
  $demo = ['env' => ['GST_MODE' => false]];
  // login.php goes the demo way: straight to the demo database (not reachable here), no thesunny.in redirect
  $r = gst_request('login.php', $demo);
  assert_true(strpos($r['location'], 'thesunny.in') === false, 'no SSO redirect in the demo');
  assert_true(strpos($r['stderr'], 'thesunny-bill-db') !== false, 'login.php uses the demo database: ' . $r['stderr']);
  // demo guard pages answer as before
  $r = gst_request('profile.php', $demo);
  assert_eq(403, $r['status']);
  assert_eq('Not available in the demo.', $r['body']);
  $r = gst_request('logout.php', $demo);
  assert_eq('login.php', $r['location']);
  // no SSO in the demo
  $r = gst_request('sso.php', $demo + ['get' => ['t' => TOKEN], 'central' => ['/api/sso/redeem' => redeem_answer(1)]]);
  assert_eq(404, $r['status']);
  assert_eq([], call_paths($r));
}

function test_seed_refuses_real_mode() {
  tenant_provision(8, OWNER);
  $p = proc_open([PHP_BINARY, '-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_mysql', '-d', 'extension=mbstring',
    dirname(GST_APP) . '/seed.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), ['GST_MODE' => 'real']));
  $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]);
  $rc = proc_close($p);
  assert_eq(1, $rc, 'exit code');
  assert_eq('', $out);
  assert_eq("Refusing: seed.php only runs in the demo (GST_MODE=real).\n", $err);
  assert_eq(1, (int)tenant_pdo(8)->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'tenant data untouched');
}
