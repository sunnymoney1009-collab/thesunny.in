<?php
// The Tally connector sync endpoint api/tally.php (Task 4): key auth per tenant, throttle, tenant state from
// thesunny.in, gzip cap, hostile uploads, and the agent zip of admin/tally.php. Every request runs in its own
// php-cgi process (tv_request) with a fake thesunny.in; the fake agent below answers jobs from tests/tv/fixtures.

require_once TV_APP . '/includes/tally.php';
require_once TV_APP . '/includes/connector.php';

const TV_FIXTURES = __DIR__ . '/fixtures';
const TV_COMPANY = 'Sample Traders Pvt Ltd';

// a ready tenant with one active key; returns the full key "<tid>.<secret>"
function tv_connector_tenant(int $tid, array $o = []): string {
  if (!tv_prov()->query("SHOW DATABASES LIKE 't{$tid}\\_tv'")->fetchColumn()) tv_provision($tid, tv_owner($tid));
  $secret = bin2hex(random_bytes(24));
  tv_pdo($tid)->prepare("INSERT INTO sync_keys (name, sync_key, all_companies, active) VALUES (?, ?, 1, ?)")
    ->execute([$o['name'] ?? 'Accounts PC', $secret, $o['active'] ?? 1]);
  return "$tid.$secret";
}

function tv_state(bool $alive = true, bool $readOnly = false): array {
  return ['/api/sso/tenant-state' => ['ok' => true, 'alive' => $alive, 'read_only' => $readOnly]];
}

// One request to api/tally.php. $o: type, params, body (gzipped unless raw is given), raw, encoding (null = no
// Content-Encoding header), central, env, ip, method, get (extra query).
function tv_sync(?string $key, string $action, array $o = []): array {
  $get = ['action' => $action];
  if ($action === 'post') { $get['type'] = $o['type'] ?? 'hello'; $get['params'] = $o['params_raw'] ?? json_encode($o['params'] ?? new stdClass(), JSON_UNESCAPED_UNICODE); }
  $get = ($o['get'] ?? []) + $get;
  $headers = [];
  if ($key !== null) $headers['X-Connector-Key'] = $key;
  $enc = array_key_exists('encoding', $o) ? $o['encoding'] : 'gzip';
  if ($enc !== null) $headers['Content-Encoding'] = $enc;
  if (isset($o['ip'])) $headers['X-Real-IP'] = $o['ip'];
  $r = tv_request('api/tally.php', ['get' => $get, 'body' => $o['raw'] ?? gzencode((string)($o['body'] ?? '')), 'headers' => $headers,
    'central' => $o['central'] ?? tv_state(), 'env' => $o['env'] ?? [], 'method' => $o['method'] ?? 'POST']);
  assert_true(stripos($r['stderr'] . $r['body'], 'fatal error') === false && stripos($r['body'], 'warning:') === false, 'no PHP error: ' . $r['stderr'] . $r['body']);
  $r['json'] = json_decode($r['body'], true);
  return $r;
}

// the fixture a fake Tally answers this request with (fixtures/map.json: first rule whose markers all match)
function tv_fixture_for(string $request): string {
  foreach (json_decode((string)file_get_contents(TV_FIXTURES . '/map.json'), true) as $rule) {
    $hit = true;
    foreach ($rule['all'] as $m) if (strpos($request, $m) === false) { $hit = false; break; }
    if ($hit) return (string)file_get_contents(TV_FIXTURES . '/' . $rule['file']);
  }
  return (string)file_get_contents(TV_FIXTURES . '/empty.xml');
}

// A fake agent: start, then every job (the fixture as Tally's answer), errors per company passed to finish.
// Returns [[post, status, message], ...].
function tv_agent(string $key, array $o = []): array {
  $r = tv_sync($key, 'start', $o);
  assert_eq(200, $r['status'], 'start: ' . $r['body']);
  $queue = $r['json']['jobs']; $log = []; $errors = [];
  while ($job = array_shift($queue)) {
    assert_true(count($log) < 300, 'too many jobs');
    $params = (array)$job['params'];
    if ($job['post'] === 'finish') $params['errors'] = $errors[$params['company_id']] ?? 0;
    $x = tv_sync($key, 'post', ['type' => $job['post'], 'params' => $params, 'body' => $job['request'] === '' ? '' : tv_fixture_for($job['request'])] + $o);
    $log[] = [$job['post'], $x['status'], (string)($x['json']['message'] ?? $x['json']['error'] ?? $x['body'])];
    if ($x['status'] !== 200 || ($x['json']['ok'] ?? null) !== true) { if (isset($params['company_id'])) $errors[$params['company_id']] = ($errors[$params['company_id']] ?? 0) + 1; continue; }
    foreach ($x['json']['jobs'] ?? [] as $j) $queue[] = $j;
  }
  return $log;
}

function tv_storage_leftovers(): array {
  return array_merge(glob(TV_APP . '/storage/tin*') ?: [], glob(TV_APP . '/storage/txml*') ?: []);
}
// files the probe / unreadable-voucher handlers keep in storage/ for inspection: not left in the repo
function tv_storage_cleanup(): void {
  foreach (array_merge(glob(TV_APP . '/storage/probe_*.xml') ?: [], glob(TV_APP . '/storage/tally_unreadable.xml') ?: []) as $f) @unlink($f);
}

// everything a sync could write in a tenant, for "nothing changed" checks. $authed: leave out what every
// authenticated request writes (the key's last_seen / last_host, the cached tenant state).
function tv_snapshot(int $tid, bool $authed = false): string {
  $pdo = tv_pdo($tid);
  $out = [];
  foreach (['sync_keys', 'sync_log', 'settings', 'companies', 'customers', 'invoices', 'payments', 'tally_meta'] as $t) $out[$t] = $pdo->query("SELECT * FROM `$t` ORDER BY 1")->fetchAll();
  if ($authed) {
    foreach ($out['sync_keys'] as &$k) unset($k['last_seen'], $k['last_host']);
    unset($k);
    $out['settings'] = array_values(array_filter($out['settings'], fn($r) => $r['skey'] !== 'ts_state'));
  }
  return json_encode($out);
}

function tv_throttle_file(string $ip): string { return TV_APP . '/storage/tally-auth/' . sha1($ip); }
function tv_clear_throttle(): void { foreach (glob(TV_APP . '/storage/tally-auth/*') ?: [] as $f) @unlink($f); }

function test_start_returns_companies_job() {
  $key = tv_connector_tenant(1);
  $r = tv_sync($key, 'start');
  assert_eq(200, $r['status'], $r['body']);
  assert_true(strpos($r['headers']['content-type'][0] ?? '', 'application/json') === 0, 'json content type');
  assert_eq(true, $r['json']['ok']);
  assert_eq(1, count($r['json']['jobs']), 'one job');
  assert_eq('hello', $r['json']['jobs'][0]['post']);
  assert_true(strpos($r['json']['jobs'][0]['request'], '<ID>TVCompanyList</ID>') !== false, 'companies request');
  assert_eq(['/api/sso/tenant-state'], tv_call_paths($r), 'tenant state asked');
  assert_eq(['slug' => 'tview', 'tenant_id' => 1], $r['calls'][0]['body'], 'tenant-state body');
  // no browser session: the endpoint never starts one (the test harness itself starts one in request_prepend.php)
  foreach (['api/tally.php', 'includes/connector.php'] as $src) {
    $code = (string)file_get_contents(TV_APP . '/' . $src);
    foreach (['session_start', 'bootstrap.php', 'auth.php', '$_SESSION'] as $bad) assert_true(strpos($code, $bad) === false, "$src does not use $bad");
  }
  $k = tv_pdo(1)->query('SELECT last_seen, last_host FROM sync_keys')->fetch();
  assert_true($k['last_seen'] !== null, 'last_seen updated');
  assert_eq('127.0.0.1', $k['last_host'], 'last_host = the caller');
  // non-POST
  assert_eq(405, tv_sync($key, 'start', ['method' => 'GET'])['status'], 'GET');
  assert_eq(400, tv_sync($key, 'nope')['status'], 'unknown action');
}

function test_full_cycle_from_fixtures_creates_company_customers_invoices() {
  try {
    $key = tv_connector_tenant(1);
    $log = tv_agent($key);
    foreach ($log as [$post, $status, $msg]) assert_eq(200, $status, "$post: $msg");
    $posts = array_column($log, 0);
    foreach (['hello', 'company_info', 'masters', 'probe', 'seller_gstin', 'vouchers', 'inventory', 'finish'] as $t) assert_true(in_array($t, $posts, true), "job $t ran");
    $pdo = tv_pdo(1);
    $co = $pdo->query("SELECT * FROM companies WHERE tally_name = " . $pdo->quote(TV_COMPANY))->fetch();
    assert_true((bool)$co, 'company added from Tally');
    assert_eq('OK (full sync)', $co['last_sync_status']);
    assert_eq('27AAACS1234A1Z5', $co['gstin'], 'company GSTIN');
    assert_eq('2026-12-01', $co['books_from']);
    $cid = (int)$co['id'];
    $cust = $pdo->query("SELECT tally_name FROM customers WHERE company_id = $cid AND tally_name IS NOT NULL ORDER BY tally_name")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(['Om Sai Distributors', 'Shree Ganesh Enterprises', 'राम ट्रेडर्स'], $cust, 'customers');
    $inv = $pdo->query("SELECT invoice_no, grand_total, paid_amount, status, is_sale FROM invoices WHERE company_id = $cid AND source = 'tally' ORDER BY invoice_no")->fetchAll();
    assert_eq(['ST/001', 'ST/002', 'ST/003'], array_column($inv, 'invoice_no'), 'invoices');
    assert_eq(['11800.00', '5900.00', '2360.00'], array_column($inv, 'grand_total'), 'amounts');
    assert_eq(['Partially Paid', 'Unpaid', 'Unpaid'], array_column($inv, 'status'), 'status');
    $pay = $pdo->query("SELECT p.amount, p.is_collection, i.invoice_no FROM payments p LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.company_id = $cid")->fetchAll();
    assert_eq(1, count($pay), 'one receipt');
    assert_eq(['5000.00', 1, 'ST/001'], [(string)$pay[0]['amount'], (int)$pay[0]['is_collection'], $pay[0]['invoice_no']], 'receipt against ST/001');
    assert_eq('20060.00', (string)$pdo->query("SELECT SUM(amount) FROM daily_sales WHERE company_id = $cid")->fetchColumn(), 'daily sales');
    assert_eq(2, (int)$pdo->query("SELECT COUNT(*) FROM stock_items WHERE company_id = $cid")->fetchColumn(), 'stock items');
    $k = $pdo->query('SELECT last_companies, last_seen FROM sync_keys')->fetch();
    assert_eq(TV_COMPANY, $k['last_companies']);
    assert_true($k['last_seen'] !== null, 'last_seen');
    assert_eq(0, (int)$pdo->query("SELECT COUNT(*) FROM sync_log WHERE level = 'error'")->fetchColumn(), 'no error in the sync log');
    assert_eq([], tv_storage_leftovers(), 'no temp files left in storage/');
    // a second run (quick sync) changes nothing
    foreach (tv_agent($key) as [$post, $status, $msg]) assert_eq(200, $status, "2nd run $post: $msg");
    assert_eq(3, (int)$pdo->query("SELECT COUNT(*) FROM invoices WHERE company_id = $cid")->fetchColumn(), 'still 3 invoices');
    assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE company_id = $cid")->fetchColumn(), 'still 1 receipt');
  } finally {
    tv_storage_cleanup();
  }
}

function test_utf8_names_byte_exact() {
  try {
    $key = tv_connector_tenant(2);
    foreach (tv_agent($key) as [$post, $status, $msg]) assert_eq(200, $status, "$post: $msg");
    $pdo = tv_pdo(2);
    $name = "\u{0930}\u{093E}\u{092E} \u{091F}\u{094D}\u{0930}\u{0947}\u{0921}\u{0930}\u{094D}\u{0938}"; // राम ट्रेडर्स
    $c = $pdo->query("SELECT id, company_name, tally_name, contact_name, address FROM customers WHERE tally_name = " . $pdo->quote($name))->fetch();
    assert_true((bool)$c, 'Hindi customer found');
    assert_eq(bin2hex($name), bin2hex($c['company_name']), 'company_name bytes');
    assert_eq(bin2hex($name), bin2hex($c['tally_name']), 'tally_name bytes');
    assert_eq('श्री राम शर्मा', $c['contact_name']);
    assert_eq('मुख्य बाज़ार, नाशिक', $c['address']);
    $desc = (string)$pdo->query("SELECT description FROM invoices WHERE invoice_no = 'ST/002'")->fetchColumn();
    assert_eq('Sales ST/002 - ₹ 5,900 - राम ट्रेडर्स का ऑर्डर', $desc, 'narration with ₹ and Hindi');
    assert_eq('Received ₹ 5,000 by NEFT', (string)$pdo->query('SELECT remarks FROM payments')->fetchColumn(), '₹ in the receipt');
    // the same text sent as UTF-16 (Tally can answer that way) arrives as the same UTF-8
    $cid = (int)$pdo->query("SELECT id FROM companies WHERE tally_name = " . $pdo->quote(TV_COMPANY))->fetchColumn();
    $xml = "\xFF\xFE" . mb_convert_encoding((string)file_get_contents(TV_FIXTURES . '/ledgers.xml'), 'UTF-16LE', 'UTF-8');
    $r = tv_sync($key, 'post', ['type' => 'masters', 'params' => ['company_id' => $cid, 'part' => 'ledgers'], 'body' => $xml]);
    assert_eq(200, $r['status'], $r['body']);
    assert_eq(bin2hex($name), bin2hex((string)$pdo->query("SELECT company_name FROM customers WHERE id = {$c['id']}")->fetchColumn()), 'UTF-16 answer, same bytes');
    assert_eq(3, (int)$pdo->query("SELECT COUNT(*) FROM customers WHERE company_id = $cid AND tally_name IS NOT NULL")->fetchColumn(), 'no duplicate customer');
  } finally {
    tv_storage_cleanup();
  }
}

function test_key_other_tenant_prefix_401_no_write() {
  $k1 = tv_connector_tenant(1);
  $k2 = tv_connector_tenant(2);
  [, $s1] = explode('.', $k1);
  [, $s2] = explode('.', $k2);
  $before = [1 => tv_snapshot(1), 2 => tv_snapshot(2)];
  foreach (['2.' . $s1 => "tenant 1's secret with tenant 2's id", '1.' . $s2 => "tenant 2's secret with tenant 1's id", $s1 => 'bare secret'] as $key => $what) {
    foreach (['start' => [], 'post' => ['type' => 'hello', 'body' => tv_fixture_for(tally_req_companies())]] as $action => $o) {
      $r = tv_sync($key, $action, $o);
      assert_eq(401, $r['status'], "$what ($action)");
      assert_eq(false, $r['json']['ok'] ?? null, "$what: json");
      assert_eq([], tv_call_paths($r), "$what: thesunny.in not asked");
      assert_true(strpos($r['body'], $s1) === false && strpos($r['body'], $s2) === false && stripos($r['body'], 'SQLSTATE') === false, "$what: nothing revealed");
    }
    tv_clear_throttle();
  }
  assert_eq($before[1], tv_snapshot(1), 'tenant 1 unchanged');
  assert_eq($before[2], tv_snapshot(2), 'tenant 2 unchanged');
  assert_eq(0, (int)tv_pdo(2)->query('SELECT COUNT(*) FROM companies WHERE tally_name IS NOT NULL')->fetchColumn(), 'no company in tenant 2');
  // each key works in its own tenant only
  assert_eq(200, tv_sync($k1, 'start')['status'], 'key 1 in tenant 1');
  assert_eq(200, tv_sync($k2, 'start')['status'], 'key 2 in tenant 2');
  // a tenant whose database does not exist yet: 401, nothing created
  $r = tv_sync('5.' . $s1, 'start');
  assert_eq(401, $r['status'], 'tenant without a database');
  assert_true(stripos($r['body'], 'SQLSTATE') === false && strpos($r['body'], 'u5_tv') === false, 'no error text');
  assert_eq(['t1_tv', 't2_tv'], tv_no_db(), 'no database created');
}

function test_inactive_and_regenerated_key_401() {
  $off = tv_connector_tenant(1, ['active' => 0]);
  $key = tv_connector_tenant(1, ['name' => 'Second PC']);
  $before = tv_snapshot(1);
  assert_eq(401, tv_sync($off, 'start')['status'], 'inactive key');
  assert_eq($before, tv_snapshot(1), 'nothing written');
  assert_eq(200, tv_sync($key, 'start')['status'], 'active key');
  // regenerate (admin/tally.php regen_key): the old secret stops working, the new one works
  $new = bin2hex(random_bytes(24));
  tv_pdo(1)->prepare("UPDATE sync_keys SET sync_key = ? WHERE name = 'Second PC'")->execute([$new]);
  assert_eq(401, tv_sync($key, 'start')['status'], 'regenerated: old key');
  assert_eq(200, tv_sync("1.$new", 'start')['status'], 'regenerated: new key');
  // switched off after use, then deleted
  tv_pdo(1)->exec("UPDATE sync_keys SET active = 0 WHERE name = 'Second PC'");
  assert_eq(401, tv_sync("1.$new", 'start')['status'], 'switched off');
  tv_pdo(1)->exec("DELETE FROM sync_keys WHERE name = 'Second PC'");
  assert_eq(401, tv_sync("1.$new", 'start')['status'], 'deleted');
}

function test_malformed_key_401() {
  $key = tv_connector_tenant(1);
  [, $s] = explode('.', $key);
  $bad = [null, '', 'abc', '1.', "1." . substr($s, 0, 47), "1.{$s}0", '1.' . strtoupper($s), "0.$s", "1234567890.$s", " 1.$s", "1.$s ", "-1.$s",
    '1.' . str_repeat('g', 48), "01.$s x", "1:$s", "1..$s", "1.$s\n", "1.$s.1"];
  $before = tv_snapshot(1);
  foreach ($bad as $i => $k) {
    if ($i % 8 === 0) tv_clear_throttle();
    $r = tv_sync($k, 'start');
    assert_eq(401, $r['status'], 'key ' . var_export($k, true));
    assert_eq([], tv_call_paths($r), 'no central call for ' . var_export($k, true));
  }
  assert_eq($before, tv_snapshot(1), 'nothing written');
  tv_clear_throttle();
  assert_eq(200, tv_sync($key, 'start')['status'], 'the right key still works');
}

function test_ten_failures_then_429() {
  $key = tv_connector_tenant(1);
  [, $s] = explode('.', $key);
  for ($i = 1; $i <= 10; $i++) assert_eq(401, tv_sync('1.' . bin2hex(random_bytes(24)), 'start', ['ip' => '203.0.113.7'])['status'], "failure $i");
  assert_true(is_file(tv_throttle_file('203.0.113.7')), 'throttle file named by sha1(ip)');
  $before = tv_snapshot(1);
  $r = tv_sync($key, 'start', ['ip' => '203.0.113.7']);
  assert_eq(429, $r['status'], '11th try, even with the right key');
  assert_eq(false, $r['json']['ok'] ?? null);
  assert_eq([], tv_call_paths($r), '429 before thesunny.in');
  assert_eq(429, tv_sync('garbage', 'start', ['ip' => '203.0.113.7'])['status'], 'still blocked');
  assert_eq($before, tv_snapshot(1), 'nothing written while blocked');
  // another IP is not affected
  assert_eq(200, tv_sync($key, 'start', ['ip' => '198.51.100.20'])['status'], 'other IP');
  // a success does not reset the count
  for ($i = 1; $i <= 5; $i++) tv_sync("1.$s" . 'x', 'start', ['ip' => '198.51.100.30']);
  assert_eq(200, tv_sync($key, 'start', ['ip' => '198.51.100.30'])['status'], 'success in between');
  for ($i = 1; $i <= 5; $i++) assert_eq(401, tv_sync('nope', 'start', ['ip' => '198.51.100.30'])['status'], "failure 5+$i");
  assert_eq(429, tv_sync($key, 'start', ['ip' => '198.51.100.30'])['status'], '10 failures in all');
  // failures older than 15 minutes no longer count
  $f = tv_throttle_file('203.0.113.7');
  $old = array_map(fn($t) => $t - 901, json_decode((string)file_get_contents($f), true));
  file_put_contents($f, json_encode($old));
  assert_eq(200, tv_sync($key, 'start', ['ip' => '203.0.113.7'])['status'], 'window over');
  // 403 (tenant state) is not an auth failure
  tv_clear_throttle();
  tv_pdo(1)->exec("DELETE FROM settings WHERE skey = 'ts_state'");
  for ($i = 1; $i <= 11; $i++) assert_eq(403, tv_sync($key, 'start', ['ip' => '203.0.113.9', 'central' => tv_state(false)])['status'], "403 $i");
  tv_pdo(1)->exec("DELETE FROM settings WHERE skey = 'ts_state'");
  assert_eq(200, tv_sync($key, 'start', ['ip' => '203.0.113.9'])['status'], '403s are not counted');
}

function test_read_only_tenant_403() {
  $key = tv_connector_tenant(1);
  $before = tv_snapshot(1);
  foreach (['start' => [], 'post' => ['type' => 'hello', 'body' => tv_fixture_for(tally_req_companies())]] as $action => $o) {
    $r = tv_sync($key, $action, $o + ['central' => tv_state(true, true)]);
    assert_eq(403, $r['status'], "read-only $action");
    assert_eq(false, $r['json']['ok'] ?? null);
    assert_true(stripos((string)($r['json']['error'] ?? ''), 'read-only') !== false, 'says read-only: ' . $r['body']);
  }
  $pdo = tv_pdo(1);
  assert_eq(0, (int)$pdo->query('SELECT COUNT(*) FROM companies WHERE tally_name IS NOT NULL')->fetchColumn(), 'no company synced');
  assert_eq(null, $pdo->query('SELECT last_seen FROM sync_keys')->fetchColumn(), 'last_seen not written');
  $st = json_decode((string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'ts_state'")->fetchColumn(), true);
  assert_eq(['alive' => true, 'read_only' => true], ['alive' => $st['alive'], 'read_only' => $st['read_only']], 'answer cached');
  assert_true(abs($st['at'] - time()) < 30, 'cached now');
  // within 300 s the cached answer holds (no new call); after it, central's new answer counts
  $r = tv_sync($key, 'start', ['central' => tv_state()]);
  assert_eq(403, $r['status'], 'cache within 300 s');
  assert_eq([], tv_call_paths($r), 'no call within 300 s');
  $pdo->prepare("UPDATE settings SET svalue = ? WHERE skey = 'ts_state'")->execute([json_encode(['at' => time() - 301] + $st)]);
  $r = tv_sync($key, 'start', ['central' => tv_state()]);
  assert_eq(200, $r['status'], 'plan bought: sync works again');
  assert_eq(['/api/sso/tenant-state'], tv_call_paths($r));
}

function test_revoked_tenant_403() {
  $key = tv_connector_tenant(1);
  assert_eq(200, tv_sync($key, 'start')['status'], 'alive');
  $pdo = tv_pdo(1);
  $st = json_decode((string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'ts_state'")->fetchColumn(), true);
  // revoked / deleted on thesunny.in: the next check (at most 300 s later) refuses the sync
  $pdo->prepare("UPDATE settings SET svalue = ? WHERE skey = 'ts_state'")->execute([json_encode(['at' => time() - 300] + $st)]);
  $before = tv_snapshot(1);
  $r = tv_sync($key, 'post', ['type' => 'hello', 'body' => tv_fixture_for(tally_req_companies()), 'central' => tv_state(false)]);
  assert_eq(403, $r['status'], 'revoked');
  assert_eq(['/api/sso/tenant-state'], tv_call_paths($r));
  assert_eq(0, (int)$pdo->query('SELECT COUNT(*) FROM companies WHERE tally_name IS NOT NULL')->fetchColumn(), 'nothing synced');
  assert_eq(json_decode($before, true)['sync_keys'], json_decode(tv_snapshot(1), true)['sync_keys'], 'key row unchanged');
  // the refusal is cached too: thesunny.in is not asked again for 300 s
  $r = tv_sync($key, 'start', ['central' => tv_state(true)]);
  assert_eq(403, $r['status'], 'cached refusal');
  assert_eq([], tv_call_paths($r));
}

function test_central_down_uses_cache_until_900() {
  $key = tv_connector_tenant(1);
  $pdo = tv_pdo(1);
  // never had an answer and thesunny.in is down: refused
  $r = tv_sync($key, 'start', ['central' => ['/api/sso/tenant-state' => null]]);
  assert_eq(403, $r['status'], 'no answer yet');
  assert_eq(['/api/sso/tenant-state'], tv_call_paths($r));
  // a good answer, then central down: the last answer holds for 900 s
  assert_eq(200, tv_sync($key, 'start')['status']);
  $set = function (int $age) use ($pdo) {
    $pdo->prepare("UPDATE settings SET svalue = ? WHERE skey = 'ts_state'")->execute([json_encode(['at' => time() - $age, 'alive' => true, 'read_only' => false])]);
  };
  foreach (['down' => null, 'error answer' => ['ok' => false, 'error' => 'unauthorized'], 'no alive field' => ['ok' => true]] as $how => $answer) {
    $set(400);
    $r = tv_sync($key, 'start', ['central' => ['/api/sso/tenant-state' => $answer]]);
    assert_eq(200, $r['status'], "$how, last answer 400 s old");
    assert_eq(['/api/sso/tenant-state'], tv_call_paths($r), "$how: asked");
    $set(890);
    assert_eq(200, tv_sync($key, 'start', ['central' => ['/api/sso/tenant-state' => $answer]])['status'], "$how, 890 s");
    $set(901);
    assert_eq(403, tv_sync($key, 'start', ['central' => ['/api/sso/tenant-state' => $answer]])['status'], "$how, 901 s");
  }
  // the failed calls did not move the time of the last good answer
  $set(400);
  tv_sync($key, 'start', ['central' => ['/api/sso/tenant-state' => null]]);
  $st = json_decode((string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'ts_state'")->fetchColumn(), true);
  assert_true(time() - $st['at'] >= 400, 'at kept');
  // back up: a fresh answer
  $r = tv_sync($key, 'start');
  assert_eq(200, $r['status']);
  $st = json_decode((string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'ts_state'")->fetchColumn(), true);
  assert_true(time() - $st['at'] < 30, 'fresh answer cached');
  // a garbage cache is ignored, never trusted
  $pdo->exec("UPDATE settings SET svalue = 'not json' WHERE skey = 'ts_state'");
  assert_eq(403, tv_sync($key, 'start', ['central' => ['/api/sso/tenant-state' => null]])['status'], 'bad cache + central down');
}

function test_gzip_bomb_413_no_storage_leftover() {
  assert_eq(512 * 1024 * 1024, tally_inflate_cap(), 'production cap 512 MB');
  putenv('TV_TEST_INFLATE_CAP=' . (1 << 40));
  try { assert_eq(512 * 1024 * 1024, tally_inflate_cap(), 'the test hook cannot raise the cap'); } finally { putenv('TV_TEST_INFLATE_CAP'); }
  $key = tv_connector_tenant(1);
  $before = tv_snapshot(1);
  $cap = ['TV_TEST_INFLATE_CAP' => (string)(1 << 20)];
  $bomb = gzencode(str_repeat("\0", 8 << 20), 9);   // 8 MB of zeros in a few KB
  assert_true(strlen($bomb) < 100000, 'small bomb');
  foreach (['hello' => [], 'vouchers' => ['company_id' => 1, 'from' => '2026-12-01', 'to' => '2026-12-31']] as $type => $params) {
    $r = tv_sync($key, 'post', ['type' => $type, 'params' => $params, 'raw' => $bomb, 'env' => $cap]);
    assert_eq(413, $r['status'], "bomb ($type): " . $r['body']);
    assert_eq(false, $r['json']['ok'] ?? null);
    assert_eq([], tv_storage_leftovers(), "no temp file left ($type)");
  }
  // XML just over the cap is refused too; under it is accepted
  $xml = tv_fixture_for(tally_req_companies());
  $big = str_replace('</ENVELOPE>', '<PAD>' . str_repeat('x', 1 << 20) . '</PAD></ENVELOPE>', $xml);
  assert_eq(413, tv_sync($key, 'post', ['type' => 'hello', 'body' => $big, 'env' => $cap])['status'], 'over the cap');
  assert_eq(200, tv_sync($key, 'post', ['type' => 'hello', 'body' => $xml, 'env' => $cap])['status'], 'under the cap');
  // a plain (not gzipped) body is capped as well
  assert_eq(413, tv_sync($key, 'post', ['type' => 'hello', 'raw' => $big, 'encoding' => null, 'env' => $cap])['status'], 'plain over the cap');
  assert_eq([], tv_storage_leftovers(), 'no temp file left');
  assert_eq(json_decode($before, true)['invoices'], json_decode(tv_snapshot(1), true)['invoices'], 'nothing imported');
}

function test_bad_gzip_400() {
  $key = tv_connector_tenant(1);
  $gz = gzencode(tv_fixture_for(tally_req_companies()));
  foreach (['not gzip' => 'this is not gzip at all, just text', 'binary garbage' => random_bytes(4000), 'cut short' => substr($gz, 0, (int)(strlen($gz) / 2)),
            'bad checksum' => substr($gz, 0, -8) . "\0\0\0\0" . substr($gz, -4), 'empty' => ''] as $what => $raw) {
    $r = tv_sync($key, 'post', ['type' => 'hello', 'raw' => $raw]);
    assert_eq(400, $r['status'], "$what: " . $r['body']);
    assert_eq(false, $r['json']['ok'] ?? null, "$what: json");
    assert_eq([], tv_storage_leftovers(), "$what: no temp file left");
  }
  // garbage that is not even claimed to be gzip: a 4xx from the XML reader, no PHP error
  $r = tv_sync($key, 'post', ['type' => 'hello', 'raw' => "\x01\x02 garbage <<< not xml", 'encoding' => null]);
  assert_true($r['status'] >= 400 && $r['status'] < 500, 'plain garbage 4xx: ' . $r['status']);
  $r = tv_sync($key, 'post', ['type' => 'vouchers', 'params' => ['company_id' => 1, 'from' => '2026-12-01', 'to' => '2026-12-31'], 'body' => "<ENVELOPE><VOUCHER>broken"]);
  assert_true($r['status'] >= 400 && $r['status'] < 500, 'broken xml 4xx: ' . $r['status']);
  assert_eq([], tv_storage_leftovers(), 'no temp file left');
  assert_eq(0, (int)tv_pdo(1)->query('SELECT COUNT(*) FROM companies WHERE tally_name IS NOT NULL')->fetchColumn(), 'nothing synced');
}

function test_xxe_entity_not_expanded() {
  $marker = 'XXE-SECRET-' . bin2hex(random_bytes(6));
  $secret = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/xxe-secret.txt';
  file_put_contents($secret, $marker);
  $url = 'file:///' . ltrim(str_replace('\\', '/', $secret), '/');
  $xml = '<?xml version="1.0"?><!DOCTYPE ENVELOPE [<!ENTITY xxe SYSTEM "' . $url . '">]>'
    . '<ENVELOPE><BODY><DATA><COLLECTION><COMPANY NAME="Sample Traders Pvt Ltd"><NAME>&xxe;</NAME><BOOKSFROM>20261201</BOOKSFROM></COMPANY>'
    . '<COMPANY><NAME>&xxe;</NAME></COMPANY></COLLECTION></DATA></BODY></ENVELOPE>';
  // the parsers themselves never load the entity (LIBXML_NONET, no LIBXML_NOENT)
  $x = tally_load_xml($xml);
  assert_true(strpos((string)json_encode(tally_parse_companies($xml)), $marker) === false && strpos($x->asXML(), $marker) === false, 'tally_load_xml does not expand');
  $f = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/xxe.xml';
  file_put_contents($f, $xml);
  foreach (tally_each($f, ['COMPANY']) as $c) assert_true(strpos((string)$c->asXML() . tally_name_of($c), $marker) === false, 'tally_each does not expand');
  // the endpoint refuses any DOCTYPE outright: 400, nothing stored
  $key = tv_connector_tenant(1);
  $cid = (int)tv_pdo(1)->query('SELECT id FROM companies LIMIT 1')->fetchColumn();
  tv_pdo(1)->prepare('UPDATE companies SET tally_name = ? WHERE id = ?')->execute([TV_COMPANY, $cid]);
  $ledgers = str_replace('<ENVELOPE>', '<!DOCTYPE ENVELOPE [<!ENTITY xxe SYSTEM "' . $url . '">]><ENVELOPE>', str_replace('Om Sai Distributors', '&xxe;', (string)file_get_contents(TV_FIXTURES . '/ledgers.xml')));
  $utf16 = "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
  foreach ([['hello', [], $xml], ['company_info', ['part' => 'basic'], $xml], ['masters', ['company_id' => $cid, 'part' => 'ledgers'], $ledgers], ['hello', [], $utf16],
            ['hello', [], '<!doctype ENVELOPE SYSTEM "' . $url . '"><ENVELOPE><COMPANY NAME="A"/></ENVELOPE>']] as [$type, $params, $body]) {
    $r = tv_sync($key, 'post', ['type' => $type, 'params' => $params, 'body' => $body]);
    assert_eq(400, $r['status'], "$type with a DOCTYPE: " . $r['body']);
    assert_true(strpos($r['body'], $marker) === false, 'not in the answer');
  }
  assert_eq([], tv_storage_leftovers(), 'no temp file left');
  $pdo = tv_pdo(1);
  foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    assert_true(strpos((string)json_encode($pdo->query("SELECT * FROM `$t`")->fetchAll()), $marker) === false, "the file content is not in $t");
  }
  assert_eq(0, (int)$pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn(), 'no customer imported');
}

function test_unknown_type_400() {
  $key = tv_connector_tenant(1);
  $before = tv_snapshot(1, true);
  foreach (['nope', '', 'HELLO', '../hello', 'hello ', 'tally_handle_hello', 'start'] as $type) {
    $r = tv_sync($key, 'post', ['type' => $type, 'body' => tv_fixture_for(tally_req_companies())]);
    assert_eq(400, $r['status'], 'type ' . var_export($type, true));
    assert_eq(false, $r['json']['ok'] ?? null);
  }
  foreach (['{bad json', '"a string"', '5', 'null'] as $p) assert_eq(400, tv_sync($key, 'post', ['type' => 'hello', 'params_raw' => $p, 'body' => '<ENVELOPE/>'])['status'], "params $p");
  // bad params for a known type
  assert_eq(400, tv_sync($key, 'post', ['type' => 'company_info', 'params' => ['part' => 'other'], 'body' => '<ENVELOPE></ENVELOPE>'])['status'], 'company_info part');
  assert_eq(400, tv_sync($key, 'post', ['type' => 'probe', 'params' => ['probe_company' => 1, 'variant' => 'Z', 'from' => '2026-11-01', 'to' => '2026-11-30'], 'body' => '<ENVELOPE></ENVELOPE>'])['status'], 'probe variant');
  assert_eq(400, tv_sync($key, 'post', ['type' => 'vouchers', 'params' => ['company_id' => 1, 'from' => 'x', 'to' => '2026-11-30'], 'body' => '<ENVELOPE></ENVELOPE>'])['status'], 'voucher dates');
  // a company that does not exist, or that the key may not sync
  assert_eq(403, tv_sync($key, 'post', ['type' => 'finish', 'params' => ['company_id' => 999, 'full' => 1, 'errors' => 0]])['status'], 'unknown company');
  assert_eq(403, tv_sync($key, 'post', ['type' => 'masters', 'params' => ['part' => 'groups'], 'body' => '<ENVELOPE></ENVELOPE>'])['status'], 'no company');
  assert_eq($before, tv_snapshot(1, true), 'nothing written');
  tv_pdo(1)->exec('UPDATE sync_keys SET all_companies = 0');
  assert_eq(403, tv_sync($key, 'post', ['type' => 'finish', 'params' => ['company_id' => 1, 'full' => 1, 'errors' => 0]])['status'], 'company not given to the key');
  tv_pdo(1)->exec('INSERT INTO sync_key_companies (key_id, company_id) SELECT id, 1 FROM sync_keys');
  $r = tv_sync($key, 'post', ['type' => 'finish', 'params' => ['company_id' => 1, 'full' => 0, 'errors' => 2]]);
  assert_eq(200, $r['status'], 'finish: ' . $r['body']);
  assert_eq(['message' => 'Completed with 2 error(s)', 'ok' => true], $r['json']);
  assert_eq([], tv_storage_leftovers(), 'no temp file left');
}

function test_demo_mode_404() {
  $r = tv_request('api/tally.php', ['get' => ['action' => 'start'], 'body' => gzencode('x'), 'env' => ['TVIEW_MODE' => false], 'headers' => ['X-Connector-Key' => '1.' . str_repeat('a', 48)]]);
  assert_eq(404, $r['status'], 'demo POST');
  assert_eq('', $r['body'], 'no body detail');
  assert_eq([], tv_call_paths($r), 'no call');
  $r = tv_request('api/tally.php', ['env' => ['TVIEW_MODE' => false]]);
  assert_eq(404, $r['status'], 'demo GET');
  assert_eq('', $r['body']);
  assert_true(!is_dir(TV_APP . '/storage/tally-auth') || !glob(TV_APP . '/storage/tally-auth/*'), 'no throttle file in the demo');
}

function test_admin_zip_config_has_https_server_and_prefixed_key() {
  $s = tv_sso_login(3);
  $csrf = tv_csrf($s['sid']);
  $r = tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'create_key', 'name' => 'Accounts PC', 'all_companies' => '1']]);
  assert_eq(302, $r['status'], 'key created: ' . $r['body']);
  $row = tv_pdo(3)->query('SELECT * FROM sync_keys')->fetch();
  assert_true((bool)preg_match('/^[0-9a-f]{48}$/', $row['sync_key']), 'the DB keeps the secret part');
  $full = '3.' . $row['sync_key'];
  $page = tv_page($s['sid'], 'admin/tally.php')['body'];
  assert_true(strpos($page, $full) !== false, 'the key column shows <tid>.<secret>');
  assert_true(strpos($page, 'https://receivables.thesunny.in') !== false, 'server shown');
  // the download needs the CSRF token
  $r = tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => 'wrong', 'action' => 'download', 'key_id' => $row['id']], 'ext' => ['zip']]);
  assert_true(($r['headers']['content-type'][0] ?? '') !== 'application/zip', 'no zip without csrf');
  $r = tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'download', 'key_id' => $row['id']], 'ext' => ['zip']]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(200, $r['status'], 'download');
  assert_eq('application/zip', $r['headers']['content-type'][0] ?? '', 'a zip: ' . substr($r['body'], 0, 300));
  $zipFile = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/agent.zip';
  file_put_contents($zipFile, $r['body']);
  $x = tv_php(tv_script('<?php $z = new ZipArchive(); if ($z->open($argv[1]) !== true) exit(1); $o = [];'
    . ' for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); $o[$n] = $z->getFromIndex($i); } echo json_encode($o);'), [], [$zipFile], ['zip']);
  assert_eq(0, $x['code'], 'zip opens: ' . $x['err']);
  $files = json_decode($x['out'], true);
  $cfgName = array_values(array_filter(array_keys($files), fn($n) => basename($n) === 'config.json'));
  assert_eq(['thesunnyTallyConnector/config.json'], $cfgName, 'config.json in the zip folder: ' . implode(', ', array_keys($files)));
  $cfg = json_decode($files[$cfgName[0]], true);
  assert_eq(['server' => 'https://receivables.thesunny.in', 'key' => $full, 'tally_port' => 9000], $cfg, 'config.json');
  assert_eq([], glob(TV_APP . '/storage/agent*') ?: [], 'zip temp file removed');
  // the downloaded key works on the endpoint
  assert_eq(200, tv_sync($cfg['key'], 'start')['status'], 'key from the zip');
  // regenerate: the zip key stops working
  $r = tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'regen_key', 'key_id' => $row['id']]]);
  assert_eq(302, $r['status'], 'regenerate');
  assert_eq(401, tv_sync($cfg['key'], 'start')['status'], 'old zip key after regenerate');
}

// ---- final-review fix wave ----

// Real mode keeps no Tally dumps in the shared storage/ dir (one storage for every tenant): the sync log line is enough.
function test_real_mode_keeps_no_tally_dumps() {
  try {
    tv_storage_cleanup();
    tv_provision(1, tv_owner(1));
    $pdo = tv_pdo(1);
    $cid = (int)$pdo->query('SELECT id FROM companies ORDER BY id LIMIT 1')->fetchColumn();
    $f = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/probe.xml';
    file_put_contents($f, '<ENVELOPE><VOUCHER><DATE>20261105</DATE></VOUCHER></ENVELOPE>');
    $r = tally_handle_probe($pdo, $cid, 'A', '2026-11-01', '2026-11-30', $f);
    assert_true(strpos($r['message'], 'PROBE A') === 0, 'probe ran: ' . $r['message']);
    assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM sync_log WHERE message LIKE 'PROBE A%'")->fetchColumn(), 'probe logged');
    // the unreadable-voucher path keeps its copy through the same helper
    tally_keep_for_inspection('tally_unreadable.xml', '<VOUCHER>x</VOUCHER>');
    assert_eq([], array_merge(glob(TV_APP . '/storage/probe_*.xml') ?: [], glob(TV_APP . '/storage/tally_unreadable.xml') ?: []), 'no dump in storage/');
    $src = (string)file_get_contents(TV_APP . '/includes/tally.php');
    assert_eq(0, preg_match('/file_put_contents\([^;]*storage\/(probe_|tally_unreadable)/', $src), 'every dump goes through tally_keep_for_inspection');
  } finally {
    tv_storage_cleanup();
  }
}

// Old throttle files (other IPs, long expired) are pruned; reads take a shared lock.
function test_throttle_prune_old_files() {
  $dir = dirname(connector_throttle_file('192.0.2.1'));
  $old = $dir . '/' . sha1('192.0.2.50'); $new = $dir . '/' . sha1('192.0.2.51');
  file_put_contents($old, json_encode([time() - 90000])); touch($old, time() - 90000);
  file_put_contents($new, json_encode([time() - 60])); touch($new, time() - 3600);
  connector_prune_throttle();
  assert_true(!is_file($old), 'a file older than 1 day is removed');
  assert_true(is_file($new), 'a recent file stays');
  assert_eq(1, count(connector_failures('192.0.2.51')), 'the recent failure still counts');
  $src = (string)file_get_contents(TV_APP . '/includes/connector.php');
  assert_true((bool)preg_match('/function connector_count_failure.*?connector_prune_throttle\(/s', $src), 'count_failure prunes now and then');
  assert_true((bool)preg_match('/function connector_failures.*?LOCK_SH.*?\n}/s', $src), 'reads take LOCK_SH');
  tv_clear_throttle();
}

// The real-mode agent zip: one top folder thesunnyTallyConnector/, so "Extract All" to C:\ gives
// C:\thesunnyTallyConnector\install.bat; the page and README say the same.
function test_real_zip_install_path_matches_readme() {
  $s = tv_sso_login(3);
  $csrf = tv_csrf($s['sid']);
  tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'create_key', 'name' => 'Accounts PC', 'all_companies' => '1']]);
  $row = tv_pdo(3)->query('SELECT * FROM sync_keys')->fetch();
  $r = tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'download', 'key_id' => $row['id']], 'ext' => ['zip']]);
  assert_eq('application/zip', $r['headers']['content-type'][0] ?? '', 'a zip');
  assert_true(strpos($r['headers']['content-disposition'][0] ?? '', 'filename="thesunnyTallyConnector-Accounts-PC.zip"') !== false, 'zip name: ' . ($r['headers']['content-disposition'][0] ?? ''));
  $zipFile = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/agent2.zip';
  file_put_contents($zipFile, $r['body']);
  $x = tv_php(tv_script('<?php $z = new ZipArchive(); if ($z->open($argv[1]) !== true) exit(1); $o = [];'
    . ' for ($i = 0; $i < $z->numFiles; $i++) { $n = $z->getNameIndex($i); $o[$n] = $z->getFromIndex($i); } echo json_encode($o);'), [], [$zipFile], ['zip']);
  $files = json_decode($x['out'], true);
  foreach (array_keys($files) as $n) assert_true((bool)preg_match('#^thesunnyTallyConnector/[^/]+$#', $n), "entry $n in thesunnyTallyConnector/");
  assert_true(isset($files['thesunnyTallyConnector/install.bat'], $files['thesunnyTallyConnector/README.txt']), 'install.bat and README.txt');
  $readme = $files['thesunnyTallyConnector/README.txt'];
  assert_true(strpos($readme, 'C:\\thesunnyTallyConnector\\install.bat') !== false, 'README names the installed path');
  assert_true((bool)preg_match('/type C:\\\\ /', $readme), 'README: extract to C:\\');
  $page = tv_page($s['sid'], 'admin/tally.php')['body'];
  assert_true(strpos($page, 'C:\\thesunnyTallyConnector\\install.bat') !== false, 'page names the installed path');
  assert_true(strpos($page, 'TviewSync') === false, 'no TviewSync on the real page');
}

// Real mode: the agent always runs every 15 minutes (install.bat), so the interval is not a setting there.
function test_real_interval_setting_hidden_online_uses_15() {
  $s = tv_sso_login(3);
  $csrf = tv_csrf($s['sid']);
  $pdo = tv_pdo(3);
  $pdo->exec("REPLACE INTO settings (skey, svalue) VALUES ('tally_interval_minutes', '5')");
  $pdo->prepare("INSERT INTO sync_keys (name, sync_key, all_companies, active, last_seen) VALUES ('Accounts PC', ?, 1, 1, NOW() - INTERVAL 30 MINUTE)")->execute([bin2hex(random_bytes(24))]);
  $page = tv_page($s['sid'], 'admin/tally.php')['body'];
  assert_true(strpos($page, 'name="tally_interval_minutes"') === false, 'no interval field');
  assert_true(strpos($page, '● Online') !== false, 'seen 30 minutes ago: online with a 15-minute interval');
  $r = tv_request('admin/tally.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'settings', 'tally_quick_months' => '2', 'tally_full_hours' => '12']]);
  assert_eq(302, $r['status'], 'settings saved');
  assert_eq('5', (string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'tally_interval_minutes'")->fetchColumn(), 'interval not changed');
  assert_eq('2', (string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'tally_quick_months'")->fetchColumn(), 'other settings saved');
}
