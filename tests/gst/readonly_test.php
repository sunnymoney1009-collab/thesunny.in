<?php
// Read-only after the trial ends (data kept), export, mail through thesunny.in SMTP, share links per tenant (R6),
// and the small real-mode fixes from the Task 6 review. Pages run in their own php-cgi process (gst_request).

const RO_MSG = 'Your free trial has ended. Your data is safe and read-only. Choose a plan on thesunny.in to keep working.';
const SHARE_T1 = '0123456789abcdef0123456789abcdef';

// an active sales invoice (and a purchase bill) in tenant $id's first company; returns the invoice id
function tenant_doc(int $id, string $token = SHARE_T1, string $number = 'INV-0001'): int {
  return as_tenant($id, function () use ($token, $number) {
    $cid = (int)val('SELECT id FROM companies LIMIT 1');
    q("INSERT INTO docs (company_id, type, fy, seq, number, date, party_name, total, share_token) VALUES (?, 'invoice', '26-27', 1, ?, CURDATE(), 'Zebra Traders', 1180, ?)",
      [$cid, $number, $token]);
    $docId = (int)db()->lastInsertId();
    q("INSERT INTO docs (company_id, type, fy, seq, number, date, party_name, total, share_token) VALUES (?, 'purchase', '26-27', 1, 'PB-1', CURDATE(), 'Supplier', 50, ?)",
      [$cid, str_repeat('e', 32)]);
    return $docId;
  });
}

// the session's csrf token (made by any page render)
function session_csrf(string $sid): string {
  $r = gst_request('dashboard.php', ['sid' => $sid]);
  assert_eq(200, $r['status'], 'dashboard for csrf');
  return (string)$r['session']['csrf'];
}

function party_count(int $id): int { return as_tenant($id, fn() => (int)val('SELECT COUNT(*) FROM parties')); }

function test_read_only_blocks_post_allows_get() {
  $s = sso_login(1, ['read_only' => true]);
  $docId = tenant_doc(1);
  $csrf = session_csrf($s['sid']);
  $before = party_count(1);
  // POSTs: 403 with the message, nothing written, with or without a valid csrf token
  foreach ([['parties.php', ['csrf' => $csrf, 'name' => 'New Party', 'type' => 'customer', 'state_code' => '07']], ['parties.php', ['csrf' => 'wrong', 'name' => 'X']],
            ['settings.php', ['csrf' => $csrf, 'company_name' => 'Hacked']], ['doc_view.php', ['csrf' => $csrf, 'id' => $docId, 'action' => 'cancel']],
            ['companies.php', ['csrf' => $csrf, 'action' => 'create', 'name' => 'Second']], ['send.php', ['csrf' => $csrf, 'id' => $docId, 'ch' => 'whatsapp', 'phone' => '9000000000']]] as [$page, $post]) {
    $r = gst_request($page, ['sid' => $s['sid'], 'post' => $post]);
    assert_eq('', $r['stderr'], "$page stderr");
    assert_eq(403, $r['status'], "POST $page");
    assert_true(strpos($r['body'], RO_MSG) !== false, "$page: message");
    assert_true(strpos($r['body'], 'https://thesunny.in/plans.html') !== false && strpos($r['body'], 'https://thesunny.in/desk.html#support') !== false, "$page: links");
  }
  assert_eq($before, party_count(1), 'no party added');
  assert_eq("Owner 1's business", as_tenant(1, fn() => (string)val("SELECT v FROM company_settings WHERE k = 'company_name'")), 'settings unchanged');
  assert_eq('active', as_tenant(1, fn() => (string)val('SELECT status FROM docs WHERE id = ?', [$docId])), 'doc not cancelled');
  assert_eq(1, as_tenant(1, fn() => (int)val('SELECT COUNT(*) FROM companies')), 'no company added');
  // GET pages work
  foreach (['dashboard.php' => [], 'parties.php' => ['t' => 'customer'], 'docs.php' => ['type' => 'invoice'], 'reports.php' => [], 'doc_view.php' => ['id' => $docId],
            'settings.php' => [], 'import.php' => [], 'login_activity.php' => [], 'send.php' => ['id' => $docId]] as $page => $get) {
    $r = gst_request($page, ['sid' => $s['sid'], 'get' => $get]);
    assert_eq('', $r['stderr'], "$page stderr");
    assert_eq(200, $r['status'], "GET $page");
  }
  // GET handlers that write: a print format picked on the bill is shown but not saved; a one-click WhatsApp send is blocked
  $r = gst_request('doc_view.php', ['sid' => $s['sid'], 'get' => ['id' => $docId, 'fmt' => 'pos80']]);
  assert_eq(200, $r['status'], 'doc_view fmt');
  assert_eq('', as_tenant(1, fn() => (string)val('SELECT fmt FROM docs WHERE id = ?', [$docId])), 'fmt not saved in read-only');
  $r = gst_request('send.php', ['sid' => $s['sid'], 'get' => ['id' => $docId, 'ch' => 'whatsapp', 'quick' => 1]]);
  assert_eq(403, $r['status'], 'quick send blocked');
  assert_eq(0, as_tenant(1, fn() => (int)val('SELECT COUNT(*) FROM doc_shares')), 'no share logged');
  // logout.php still works, also as a POST
  $r = gst_request('logout.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf]]);
  assert_eq('https://thesunny.in/desk.html', $r['location'], 'logout POST');
  assert_eq('', $r['sid'], 'logged out');

  // not read-only (or the flag lifted by alive): the same POST writes
  $w = sso_login(1, ['status' => 'ready', 'read_only' => false]);
  $csrf = session_csrf($w['sid']);
  $r = gst_request('parties.php', ['sid' => $w['sid'], 'post' => ['csrf' => $csrf, 'name' => 'New Party', 'type' => 'customer', 'state_code' => '07']]);
  assert_eq(302, $r['status'], 'POST accepted when not read-only: ' . $r['body']);
  assert_eq($before + 1, party_count(1), 'party added');
  $r = gst_request('doc_view.php', ['sid' => $w['sid'], 'get' => ['id' => $docId, 'fmt' => 'pos80']]);
  assert_eq('pos80', as_tenant(1, fn() => (string)val('SELECT fmt FROM docs WHERE id = ?', [$docId])), 'fmt saved when not read-only');
  // alive turns a session read-only within 300 s
  $r = gst_request('parties.php', ['sid' => $w['sid'], 'post' => ['csrf' => $csrf, 'name' => 'Late Party', 'type' => 'customer', 'state_code' => '07'],
    'session_patch' => ['alive_checked_at' => time() - 300], 'central' => ['/api/sso/alive' => ['ok' => true, 'alive' => true, 'read_only' => true]]]);
  assert_eq(403, $r['status'], 'read-only after alive');
  assert_eq($before + 1, party_count(1), 'late party not added');
}

function test_read_only_export_works() {
  tenant1_with_party();
  $s2 = sso_login(2);
  as_tenant(2, fn() => q("INSERT INTO parties (company_id, type, name) VALUES (1, 'customer', 'Other Tenant Party')"));
  $s = sso_login(1, ['status' => 'ready', 'next' => 'export', 'read_only' => true]);
  assert_eq('backup.php', $s['location']);
  $r = gst_request('backup.php', ['sid' => $s['sid']]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(200, $r['status']);
  assert_true(strpos($r['headers']['content-type'][0] ?? '', 'application/sql') === 0, 'sql download');
  assert_true((bool)preg_match('/^attachment; filename="gstbill_company1_\d{8}_\d{6}\.sql"$/', $r['headers']['content-disposition'][0] ?? ''), 'file name');
  assert_true(strpos($r['body'], "-- company 1: Owner 1's business") !== false, 'own company');
  assert_true(strpos($r['body'], 'Zebra Traders') !== false, 'own party in the export');
  assert_true(strpos($r['body'], 'Other Tenant Party') === false, 'no other tenant data');
  // the whole own database (all own companies)
  $r = gst_request('backup.php', ['sid' => $s['sid'], 'get' => ['all' => '1']]);
  assert_eq(200, $r['status']);
  assert_true(strpos($r['body'], 'CREATE TABLE `parties`') !== false && strpos($r['body'], 'Zebra Traders') !== false, 'full export');
  assert_true(strpos($r['body'], 'Other Tenant Party') === false, 'full export: no other tenant data');
  unset($s2);
}

function test_banner_shown_read_only() {
  $s = sso_login(1, ['read_only' => true]);
  foreach (['dashboard.php' => [], 'parties.php' => ['t' => 'customer'], 'settings.php' => []] as $page => $get) {
    $r = gst_request($page, ['sid' => $s['sid'], 'get' => $get]);
    assert_eq(200, $r['status'], $page);
    assert_true(strpos($r['body'], RO_MSG) !== false, "$page: banner text");
    assert_true(strpos($r['body'], 'href="https://thesunny.in/plans.html"') !== false, "$page: plans link");
    assert_true(strpos($r['body'], 'href="https://thesunny.in/desk.html#support"') !== false, "$page: support link");
  }
  $w = sso_login(1, ['status' => 'ready']);
  $r = gst_request('dashboard.php', ['sid' => $w['sid']]);
  assert_eq(200, $r['status']);
  assert_true(strpos($r['body'], RO_MSG) === false, 'no banner when not read-only');
}

// a fresh empty dir for fake mails
function fake_mail_dir(): string {
  $d = sys_get_temp_dir() . '/gstmail-' . bin2hex(random_bytes(4));
  mkdir($d);
  return $d;
}
function rm_dir(string $d): void { foreach (glob("$d/*") ?: [] as $f) unlink($f); rmdir($d); }

function test_real_mail_from_noreply_reply_to_owner() {
  $s = sso_login(1);
  $docId = tenant_doc(1);
  as_tenant(1, fn() => set_setting('email', 'accounts@company.example', (int)val('SELECT id FROM companies LIMIT 1')));
  $csrf = session_csrf($s['sid']);
  $dir = fake_mail_dir();
  try {
    $r = gst_request('send.php', ['sid' => $s['sid'], 'env' => ['GST_MAIL_FAKE_DIR' => $dir],
      'post' => ['csrf' => $csrf, 'id' => $docId, 'ch' => 'email', 'email' => 'buyer@example.com', 'subject' => 'Invoice INV-0001', 'message' => "Dear Zebra,\nyour bill."]]);
    assert_eq('', $r['stderr'], 'stderr');
    assert_eq(302, $r['status'], $r['body']);
    assert_eq('doc_view.php?id=' . $docId, $r['location']);
    assert_true(in_array(['ok', 'Email sent to buyer@example.com.'], $r['session']['flash'] ?? [], true), 'sent flash');
    $files = glob("$dir/*.txt");
    assert_eq(1, count($files), 'one mail written');
    $m = file_get_contents($files[0]);
    [$head, $body] = explode("\n\n", $m, 2);
    assert_eq("From: noreply@thesunny.in\nTo: buyer@example.com\nSubject: Invoice INV-0001\nReply-To: owner1@example.com", $head, 'headers');
    assert_true(strpos($body, 'https://gst.thesunny.in/view.php?t=1-' . SHARE_T1) !== false, 'tenant share link in the mail');
    assert_true(strpos($body, 'your bill.') !== false, 'message text');
    assert_eq(1, as_tenant(1, fn() => (int)val("SELECT COUNT(*) FROM doc_shares WHERE channel = 'email'")), 'send logged');
  } finally { rm_dir($dir); }
}

// R13: real mode sends at most 30 emails per tenant per rolling 24 h (shared Mailcow); over it nothing is sent
function test_real_mail_daily_cap_per_tenant() {
  $s = sso_login(1);
  $docId = tenant_doc(1);
  // 29 sent in the last 24 h (across companies) + 5 older ones that no longer count
  as_tenant(1, function () use ($docId) {
    for ($i = 0; $i < 29; $i++) q("INSERT INTO doc_shares (company_id, doc_id, channel, recipient, created_at) VALUES (999, ?, 'email', 'x@example.com', NOW() - INTERVAL 23 HOUR)", [$docId]);
    for ($i = 0; $i < 5; $i++) q("INSERT INTO doc_shares (company_id, doc_id, channel, recipient, created_at) VALUES (999, ?, 'email', 'x@example.com', NOW() - INTERVAL 25 HOUR)", [$docId]);
    for ($i = 0; $i < 3; $i++) q("INSERT INTO doc_shares (company_id, doc_id, channel, recipient) VALUES (999, ?, 'whatsapp', '919999999999')", [$docId]);
  });
  $csrf = session_csrf($s['sid']);
  $dir = fake_mail_dir();
  $post = ['csrf' => $csrf, 'id' => $docId, 'ch' => 'email', 'email' => 'buyer@example.com', 'message' => 'Hi'];
  try {
    $r = gst_request('send.php', ['sid' => $s['sid'], 'env' => ['GST_MAIL_FAKE_DIR' => $dir], 'post' => $post]);
    assert_eq(302, $r['status'], $r['body']);
    assert_eq(1, count(glob("$dir/*.txt")), 'the 30th email is sent');
    $r = gst_request('send.php', ['sid' => $s['sid'], 'env' => ['GST_MAIL_FAKE_DIR' => $dir], 'post' => $post]);
    assert_eq('', $r['stderr'], 'stderr');
    assert_eq(302, $r['status'], $r['body']);
    assert_eq(1, count(glob("$dir/*.txt")), 'the 31st email is not sent');
    assert_true(in_array(['err', 'Daily email limit reached (30 per day). Please try again tomorrow or download the PDF.'], $r['session']['flash'] ?? [], true), 'limit flash');
    assert_eq(30, as_tenant(1, fn() => (int)val("SELECT COUNT(*) FROM doc_shares WHERE channel = 'email' AND created_at > NOW() - INTERVAL 1 DAY")), 'nothing logged over the cap');
    // the cap is per tenant: tenant 2 still sends
    $s2 = sso_login(2); $doc2 = tenant_doc(2);
    $r = gst_request('send.php', ['sid' => $s2['sid'], 'env' => ['GST_MAIL_FAKE_DIR' => $dir],
      'post' => ['csrf' => session_csrf($s2['sid']), 'id' => $doc2, 'ch' => 'email', 'email' => 'buyer@example.com', 'message' => 'Hi']]);
    assert_eq(2, count(glob("$dir/*.txt")), 'other tenant not capped');
  } finally { rm_dir($dir); }
}

// the SMTP dialogue of smtp_send_mail against a one-connection fake server (php -r), not the fake dir
function test_smtp_dialogue_with_server() {
  require_once GST_APP . '/inc/smtp.php';
  $srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
  $port = (int)substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
  fclose($srv);
  $log = tempnam(sys_get_temp_dir(), 'smtp');
  $code = '$s=stream_socket_server("tcp://127.0.0.1:' . $port . '");$c=stream_socket_accept($s,10);$t="";fwrite($c,"220 hi\r\n");$data=false;'
    . 'while(($l=fgets($c))!==false){$t.=$l;if($data){if($l===".\r\n"){$data=false;fwrite($c,"250 queued\r\n");}continue;}'
    . 'if(strpos($l,"DATA")===0){$data=true;fwrite($c,"354 go\r\n");}elseif(strpos($l,"QUIT")===0){fwrite($c,"221 bye\r\n");break;}else fwrite($c,"250 ok\r\n");}'
    . 'file_put_contents($argv[1],$t);';
  $p = proc_open([PHP_BINARY, '-n', '-r', $code, $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  try {
    $ok = false;
    for ($i = 0; $i < 40 && !$ok; $i++) { usleep(100000); $ok = smtp_deliver('127.0.0.1', $port, 'buyer@example.com', 'Bill 1 – ₹', '<p>Hello<br>.dot</p>', "owner@example.com\r\nBcc: x@evil.example", 'Asha & Co'); }
    assert_true($ok, 'delivered');
  } finally { fclose($pipes[1]); fclose($pipes[2]); proc_close($p); }
  $t = (string)file_get_contents($log);
  unlink($log);
  assert_true(strpos($t, "MAIL FROM:<noreply@thesunny.in>\r\n") !== false, 'envelope from noreply');
  assert_true(strpos($t, "RCPT TO:<buyer@example.com>\r\n") !== false, 'envelope to');
  assert_true(strpos($t, 'From: =?UTF-8?B?' . base64_encode('Asha & Co') . "?= <noreply@thesunny.in>\r\n") !== false, 'From header');
  assert_true(strpos($t, "Reply-To: <owner@example.com>\r\n") !== false, 'Reply-To header, CR/LF stripped');
  assert_true(strpos($t, "\r\nBcc:") === false, 'no header injection');
  assert_true(strpos($t, 'Subject: =?UTF-8?B?' . base64_encode('Bill 1 – ₹') . "?=\r\n") !== false, 'Subject encoded');
  assert_true(strpos($t, base64_encode('<p>Hello<br>.dot</p>')) !== false || strpos($t, chunk_split(base64_encode('<p>Hello<br>.dot</p>'))) !== false, 'html body');
  assert_true(strpos($t, "QUIT\r\n") !== false, 'quit');
  // bad recipient or reply-to: nothing sent
  assert_eq(false, smtp_send_mail('not an email', 'x', 'y', 'owner@example.com'), 'bad to');
}

function test_demo_mail_still_blocked() {
  $dir = fake_mail_dir();
  try {
    $r = gst_request('send.php', ['env' => ['GST_MODE' => false, 'GST_MAIL_FAKE_DIR' => $dir], 'post' => ['ch' => 'email', 'id' => 1, 'email' => 'buyer@example.com']]);
    assert_eq(403, $r['status']);
    assert_eq('Not available in the demo.', $r['body']);
    assert_eq([], glob("$dir/*"), 'no mail written');
  } finally { rm_dir($dir); }
}

// R6: share links (view.php, QR codes) carry the tenant: view.php?t=<tenantId>-<share_token>
function test_share_link_real_mode_per_tenant() {
  $s1 = sso_login(1);
  $docId = tenant_doc(1);
  $s2 = sso_login(2);
  tenant_doc(2, str_repeat('b', 32), 'T2-INV');
  // the app builds links with the tenant prefix (doc page and QR)
  $r = gst_request('doc_view.php', ['sid' => $s1['sid'], 'get' => ['id' => $docId]]);
  assert_eq(200, $r['status']);
  assert_true(strpos($r['body'], 'view.php?t=1-' . SHARE_T1) !== false, 'doc page shows the tenant link');
  // no session: tenant 1's link works, read-only, without any session tenant
  $v = gst_request('view.php', ['get' => ['t' => '1-' . SHARE_T1]]);
  assert_eq('', $v['stderr'], 'stderr');
  assert_eq(200, $v['status'], 'tenant 1 link works');
  assert_true(strpos($v['body'], 'INV-0001') !== false && strpos($v['body'], 'Owner 1&#039;s business') !== false, 'tenant 1 doc');
  assert_true(strpos($v['body'], 'data-qr="https://gst.thesunny.in/view.php?t=1-' . SHARE_T1 . '"') !== false, 'QR on the public page carries the tenant');
  assert_true(!isset($v['session']['tenant_id']), 'view.php sets no session tenant');
  assert_eq([], call_paths($v), 'no central call');
  // a visitor signed in to tenant 2 opens tenant 1's link: tenant 1's doc, own session untouched, no alive check.
  // Tenant 1's owner has another session_ver than the visitor's sv, and the visitor's session has a company picked:
  // if view.php looked the visitor's uid up in tenant 1 it would sign them out of tenant 2 (Task 7 review).
  as_tenant(1, fn() => q('UPDATE users SET session_ver = 5'));
  $d = gst_request('dashboard.php', ['sid' => $s2['sid'], 'session_patch' => ['company' => 1]]);
  assert_eq(200, $d['status'], 'tenant 2 dashboard before');
  assert_true($d['session']['sv'] !== 5 && $d['session']['company'] === 1 && $d['session']['tenant_id'] === 2, 'visitor session set up');
  $file = session_save_path() . '/sess_' . $s2['sid'];
  $raw = file_get_contents($file);
  $v = gst_request('view.php', ['sid' => $s2['sid'], 'get' => ['t' => '1-' . SHARE_T1]]);
  assert_eq('', $v['stderr'], 'stderr with a visitor session');
  assert_eq(200, $v['status']);
  assert_true(strpos($v['body'], 'INV-0001') !== false && strpos($v['body'], 'T2-INV') === false, 'link tenant, not session tenant');
  assert_eq([], call_paths($v), 'no alive check on view.php');
  assert_eq($raw, file_get_contents($file), 'session file not written by view.php');
  $after = gst_request('dashboard.php', ['sid' => $s2['sid']]);
  assert_eq(200, $after['status'], 'still signed in to tenant 2');
  assert_eq([$d['session']['uid'], 1, 2], [$after['session']['uid'] ?? null, $after['session']['company'] ?? null, $after['session']['tenant_id'] ?? null], 'uid, company, tenant_id kept');
  // tenant 2's id with tenant 1's token, a purchase bill, and malformed tokens: the same not-found page
  $bad = ['2-' . SHARE_T1, '1-' . str_repeat('e', 32), SHARE_T1, '0-' . SHARE_T1, '01-' . SHARE_T1, '-' . SHARE_T1, '1-' . SHARE_T1 . 'a',
          '1-' . strtoupper(SHARE_T1), '1234567890-' . SHARE_T1, '9-' . SHARE_T1, "1-" . SHARE_T1 . "\n", ' 1-' . SHARE_T1, '1_' . SHARE_T1, ''];
  foreach ($bad as $t) {
    $v = gst_request('view.php', ['get' => ['t' => $t]]);
    assert_eq('', $v['stderr'], var_export($t, true) . ': stderr');
    assert_eq(404, $v['status'], var_export($t, true));
    assert_eq('<p style="font-family:sans-serif;padding:30px">This link is not valid or has expired.</p>', $v['body'], var_export($t, true) . ': page');
  }
  $v = gst_request('view.php', ['get' => ['t' => ['1-' . SHARE_T1]]]);
  assert_eq(404, $v['status'], 'array token');
  // demo: the old bare token form, untouched (it goes to the demo database, not reachable here); the tenant form is not found
  $d = gst_request('view.php', ['env' => ['GST_MODE' => false], 'get' => ['t' => SHARE_T1]]);
  assert_true(strpos($d['stderr'], 'thesunny-bill-db') !== false, 'demo looks the bare token up in the demo database');
  $d = gst_request('view.php', ['env' => ['GST_MODE' => false], 'get' => ['t' => '1-' . SHARE_T1]]);
  assert_eq(404, $d['status'], 'demo: tenant form not found');
}

// the import upload's temp file name carries the tenant (company ids repeat across tenants)
function test_import_temp_file_per_tenant() {
  $s1 = sso_login(1);
  $s2 = sso_login(2);
  $token = str_repeat('a', 24);
  $data = json_encode(['kind' => 'tables', 'source' => 'CSV / text file', 'file' => 'x.csv', 'opts' => ['what' => 'parties', 'party_type' => 'customer', 'doc_type' => 'invoice', 'item_kind' => 'goods', 'pay_dir' => 'in', 'dupes' => 'skip'],
    'tables' => ['Sheet1' => [['Name', 'Phone'], ['Acme Imports', '9000000001']]]]);
  $f1 = sys_get_temp_dir() . "/gstbill_imp_t1_1_$token.json";
  $old = sys_get_temp_dir() . "/gstbill_imp_1_$token.json";
  file_put_contents($f1, $data);
  try {
    $r = gst_request('import.php', ['sid' => $s1['sid'], 'get' => ['t' => $token]]);
    assert_eq('', $r['stderr'], 'stderr');
    assert_eq(200, $r['status'], 'tenant 1 finds its upload');
    assert_true(strpos($r['body'], 'Acme Imports') !== false, 'preview');
    $r = gst_request('import.php', ['sid' => $s2['sid'], 'get' => ['t' => $token]]);
    assert_eq(302, $r['status'], "tenant 2 (also company 1) does not see tenant 1's upload");
    assert_eq('import.php', $r['location']);
    unlink($f1);
    file_put_contents($old, $data);
    $r = gst_request('import.php', ['sid' => $s1['sid'], 'get' => ['t' => $token]]);
    assert_eq(302, $r['status'], 'the name without a tenant is not used in real mode');
  } finally { @unlink($f1); @unlink($old); }
}

// users.php, profile.php and backups.php answer 403 in real mode: no links to them
function test_real_mode_hides_blocked_links() {
  $s = sso_login(1);
  foreach (['dashboard.php', 'settings.php'] as $page) {
    $r = gst_request($page, ['sid' => $s['sid']]);
    assert_eq(200, $r['status'], $page);
    foreach (['users.php', 'profile.php', 'backups.php'] as $link) assert_true(strpos($r['body'], 'href="' . $link) === false, "$page links to $link");
    assert_true(strpos($r['body'], 'href="logout.php"') !== false, "$page: logout still there");
  }
  assert_true(strpos($r['body'], 'href="backup.php"') !== false, 'settings: own backup download still there');
}

// R8: in read-only mode the company switch (session only, own companies only) still works; adding one does not
function test_read_only_company_switch_allowed() {
  $s = sso_login(1, ['read_only' => true]);
  $second = as_tenant(1, function () {
    $owner = (int)val("SELECT id FROM users WHERE role = 'admin' LIMIT 1");
    return create_company('Second Shop', $owner, 'owner1@example.com');
  });
  $csrf = session_csrf($s['sid']);
  $r = gst_request('companies.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'switch', 'id' => $second, 'back' => 'parties.php?t=customer']]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(302, $r['status'], 'switch accepted: ' . $r['body']);
  assert_eq('parties.php?t=customer', $r['location']);
  assert_eq($second, $r['session']['company'], 'session company switched');
  $d = gst_request('dashboard.php', ['sid' => $s['sid']]);
  assert_true(strpos($d['body'], 'Second Shop') !== false && strpos($d['body'], RO_MSG) !== false, 'working in the second company, still read-only');
  // a company that is not the tenant's own: refused by companies.php itself, session company unchanged
  $r = gst_request('companies.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'switch', 'id' => 999]]);
  assert_eq('dashboard.php', $r['location']);
  assert_eq($second, $r['session']['company'], 'unknown company not taken');
  // the switch still needs the csrf token, and other company actions stay blocked
  $r = gst_request('companies.php', ['sid' => $s['sid'], 'post' => ['csrf' => 'wrong', 'action' => 'switch', 'id' => 1]]);
  assert_eq(400, $r['status'], 'csrf still checked');
  $r = gst_request('companies.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'create', 'name' => 'Third']]);
  assert_eq(403, $r['status'], 'create blocked');
  assert_eq(2, as_tenant(1, fn() => (int)val('SELECT COUNT(*) FROM companies')), 'no company added');
}
