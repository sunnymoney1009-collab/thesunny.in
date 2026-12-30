<?php
// Read-only after the trial ends (data kept), the SQL export (R1/T7), noreply mail with the 30-a-day cap, and the
// WhatsApp/SMS channels switched off in real mode. Pages run in their own php-cgi process (tv_request).

const TV_RO_MSG = 'Your free trial has ended. Your data is safe and read-only. Choose a plan on thesunny.in to keep working.';

function tv_csrf(string $sid): string { return (string)tv_page($sid, 'admin/customers.php')['session']['csrf']; }
function tv_customer_count(int $tid): int { return (int)tv_pdo($tid)->query('SELECT COUNT(*) FROM customers')->fetchColumn(); }
// the newest flash message (earlier ones stay queued until a page shows them)
function tv_flash(array $r): string { $m = array_column($r['session']['flash'] ?? [], 1); return (string)end($m); }

function test_read_only_blocks_post_allows_get() {
  $s = tv_sso_login(1, ['read_only' => true]);
  tv_add_customer(1, 'Zebra Traders');
  $cust = (int)tv_pdo(1)->query('SELECT id FROM customers LIMIT 1')->fetchColumn();
  $csrf = tv_csrf($s['sid']);
  $before = tv_customer_count(1);
  foreach ([['admin/customers.php', ['csrf' => $csrf, 'action' => 'save', 'company_name' => 'New Customer']], ['admin/customers.php', ['csrf' => 'wrong', 'action' => 'save']],
            ['admin/settings.php', ['csrf' => $csrf, 'section' => 'general', 'country_code' => '44']], ['admin/companies.php', ['csrf' => $csrf, 'action' => 'save', 'name' => 'Second']],
            ['admin/reminders.php', ['csrf' => $csrf, 'action' => 'send', 'channel' => 'email', 'ids' => [$cust], 'message' => 'Hi']],
            ['admin/tally.php', ['csrf' => $csrf, 'action' => 'new_key']], ['admin/import.php', ['csrf' => $csrf]]] as [$page, $post]) {
    $r = tv_request($page, ['sid' => $s['sid'], 'post' => $post]);
    assert_eq('', $r['stderr'], "$page stderr");
    assert_eq(403, $r['status'], "POST $page");
    assert_true(strpos($r['body'], TV_RO_MSG) !== false, "$page: message");
    assert_true(strpos($r['body'], 'https://thesunny.in/plans.html') !== false && strpos($r['body'], 'https://thesunny.in/desk.html#support') !== false, "$page: links");
  }
  foreach (['PUT', 'DELETE', 'PATCH'] as $m) assert_eq(403, tv_request('admin/customers.php', ['sid' => $s['sid'], 'method' => $m])['status'], $m);
  assert_eq($before, tv_customer_count(1), 'no customer added');
  assert_eq('', (string)tv_pdo(1)->query("SELECT svalue FROM settings WHERE skey = 'country_code'")->fetchColumn(), 'settings unchanged');
  assert_eq(1, (int)tv_pdo(1)->query('SELECT COUNT(*) FROM companies')->fetchColumn(), 'no company added');
  // a GET that would log a WhatsApp reminder is blocked too
  $r = tv_request('admin/reminders.php', ['sid' => $s['sid'], 'get' => ['wa' => $cust, 't' => $csrf]]);
  assert_eq(403, $r['status'], 'GET reminders.php?wa=');
  assert_eq(0, (int)tv_pdo(1)->query('SELECT COUNT(*) FROM reminders')->fetchColumn(), 'no reminder logged');
  // GET pages work, the SQL export too
  foreach (['admin/dashboard.php', 'admin/customers.php', 'admin/invoices.php', 'admin/reports.php', 'admin/ledger.php', 'admin/settings.php', 'admin/reminders.php',
            'admin/tally.php', 'admin/import.php', 'admin/companies.php'] as $page) tv_page($s['sid'], $page);
  $x = tv_page($s['sid'], 'export_sql.php');
  assert_true(strpos($x['body'], 'Zebra Traders') !== false, 'export works when read-only');
  // logout still works (also as a POST)
  $r = tv_request('logout.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf]]);
  assert_eq('https://thesunny.in/desk.html', $r['location'], 'logout');
  assert_eq('', $r['sid'], 'session ended');
  // not read-only: the same POST saves
  $w = tv_sso_login(1, ['status' => 'ready']);
  $r = tv_request('admin/customers.php', ['sid' => $w['sid'], 'post' => ['csrf' => tv_csrf($w['sid']), 'action' => 'save', 'company_name' => 'New Customer']]);
  assert_eq(302, $r['status'], 'POST saves when not read-only');
  assert_eq($before + 1, tv_customer_count(1), 'customer added');
}

function test_read_only_banner() {
  $s = tv_sso_login(1, ['read_only' => true]);
  foreach (['admin/dashboard.php', 'admin/customers.php', 'admin/settings.php'] as $page) {
    $r = tv_page($s['sid'], $page);
    assert_true(strpos($r['body'], TV_RO_MSG) !== false, "$page: banner text");
    assert_true(strpos($r['body'], 'href="https://thesunny.in/plans.html"') !== false, "$page: plans link");
    assert_true(strpos($r['body'], 'href="https://thesunny.in/desk.html#support"') !== false, "$page: support link");
  }
  $w = tv_sso_login(1, ['status' => 'ready']);
  assert_true(strpos(tv_page($w['sid'], 'admin/dashboard.php')['body'], TV_RO_MSG) === false, 'no banner when not read-only');
}

// Load an SQL dump into a new empty database with the mariadb client (as root on the test server).
function tv_load_dump(string $sql, string $db): void {
  $root = tv_root();
  $root->exec("DROP DATABASE IF EXISTS `$db`");
  $root->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
  $scratch = rtrim((string)getenv('TV_TEST_SCRATCH'), '/');
  $bin = (getenv('MARIADB_BIN') ?: 'C:/Program Files/MariaDB 12.3/bin') . '/mariadb.exe';
  $p = proc_open([$bin, "--defaults-extra-file=$scratch/root.cnf", '--default-character-set=utf8mb4', $db], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  fwrite($pipes[0], $sql); fclose($pipes[0]);
  $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]);
  assert_eq(0, proc_close($p), "dump loads into an empty db: $err $out");
}

function test_export_dump_contains_only_own_tables() {
  tv_sso_login(2);
  tv_add_customer(2, 'Other Tenant Customer');
  $s = tv_sso_login(1, ['status' => 'pending', 'next' => 'export']);
  assert_eq('export_sql.php', $s['location']);
  tv_add_customer(1, "Zebra Traders O'Brien \\ ₹ नमस्ते");
  tv_pdo(1)->exec("INSERT INTO settings (skey, svalue) VALUES ('nul_test', NULL), ('multi', 'line1\nline2;\r\n-- not a comment')");
  $r = tv_page($s['sid'], 'export_sql.php');
  assert_eq('attachment; filename="tview-1-' . date('Ymd') . '.sql"', $r['headers']['content-disposition'][0] ?? null, 'file name');
  assert_true(strpos($r['headers']['content-type'][0] ?? '', 'application/sql') === 0, 'content type');
  $sql = $r['body'];
  assert_true(strpos($sql, 'CREATE TABLE `customers`') !== false, 'customers table');
  assert_true(strpos($sql, 'Other Tenant Customer') === false && strpos($sql, 't2_tv') === false, 'nothing of tenant 2');
  assert_true(stripos($sql, 'CREATE DATABASE') === false && !preg_match('/^USE\s/mi', $sql) && strpos($sql, 't1_tv') === false, 'no database names');
  tv_load_dump($sql, 'tv_import_check');
  try {
    $own = tv_pdo(1)->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $imp = tv_root()->query('SHOW TABLES FROM tv_import_check')->fetchAll(PDO::FETCH_COLUMN);
    sort($own); sort($imp);
    assert_eq($own, $imp, 'same tables');
    foreach ($own as $t) {
      $a = tv_pdo(1)->query("SELECT * FROM `$t` ORDER BY 1")->fetchAll();
      $b = tv_root()->query("SELECT * FROM tv_import_check.`$t` ORDER BY 1")->fetchAll();
      assert_eq($a, $b, "rows of $t");
    }
    assert_eq("Zebra Traders O'Brien \\ ₹ नमस्ते", (string)tv_root()->query("SELECT company_name FROM tv_import_check.customers")->fetchColumn(), 'utf-8 and quotes kept');
    assert_eq(null, tv_root()->query("SELECT svalue FROM tv_import_check.settings WHERE skey = 'nul_test'")->fetchColumn(), 'NULL kept');
  } finally {
    tv_root()->exec('DROP DATABASE IF EXISTS tv_import_check');
  }
  // a POST to the export is refused (GET only); no session: to the desk
  assert_eq(405, tv_request('export_sql.php', ['sid' => $s['sid'], 'post' => ['csrf' => 'x']])['status'], 'POST export');
  assert_eq('https://thesunny.in/desk.html', tv_request('export_sql.php')['location'], 'export needs the session');
}

// a fresh empty dir for fake mails
function tv_mail_dir(): string {
  $d = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/mail-' . bin2hex(random_bytes(4));
  mkdir($d);
  return $d;
}
function tv_mails(string $d): array { $f = glob("$d/*.txt") ?: []; sort($f); return array_map('file_get_contents', $f); }

function test_mail_from_noreply_reply_to_owner() {
  $s = tv_sso_login(1);
  $pdo = tv_pdo(1);
  // the old shared-hosting sender settings are ignored in real mode
  $pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('mail_enabled', '1'), ('mail_from', 'boss@company.example'), ('mail_reply_to', 'other@company.example')");
  $dir = tv_mail_dir();
  $csrf = tv_csrf($s['sid']);
  $r = tv_request('admin/settings.php', ['sid' => $s['sid'], 'env' => ['TV_MAIL_FAKE_DIR' => $dir],
    'post' => ['csrf' => $csrf, 'action' => 'test', 'section' => 'email', 'channel' => 'email', 'to' => 'buyer@example.com']]);
  assert_eq('', $r['stderr'], 'stderr');
  assert_eq(302, $r['status'], $r['body']);
  assert_true(strpos(tv_flash($r), 'Test sent.') === 0, 'sent: ' . tv_flash($r));
  $m = tv_mails($dir);
  assert_eq(1, count($m), 'one mail written');
  [$head, $body] = explode("\n\n", $m[0], 2);
  assert_eq("From: noreply@thesunny.in\nTo: buyer@example.com\nSubject: Test email - Owner 1's Company\nReply-To: owner1@sample-traders.example", $head, 'headers');
  assert_true(strpos($body, "Test message from Owner 1's Company TVIEW PRO") !== false, 'body');
  // a reminder by email (Reminders page) goes the same way and is logged
  tv_add_customer(1, 'Zebra Traders');
  $pdo->exec("UPDATE customers SET email = 'zebra@example.com'");
  $cust = (int)$pdo->query('SELECT id FROM customers LIMIT 1')->fetchColumn();
  $r = tv_request('admin/reminders.php', ['sid' => $s['sid'], 'env' => ['TV_MAIL_FAKE_DIR' => $dir],
    'post' => ['csrf' => $csrf, 'action' => 'send', 'channel' => 'email', 'ids' => [$cust], 'subject' => 'Payment due', 'message' => 'Dear {customer}, please pay.']]);
  assert_eq('', $r['stderr'], 'reminder stderr');
  assert_eq('Email: 1 sent.', tv_flash($r), 'reminder flash');
  $m = tv_mails($dir);
  assert_eq(2, count($m), 'second mail written');
  // (file names sort by second, then at random: pick the reminder mail by its recipient)
  $rem = (string)current(array_filter($m, fn($x) => strpos($x, "\nTo: zebra@example.com\n") !== false));
  assert_true(strpos($rem, "From: noreply@thesunny.in\nTo: zebra@example.com\nSubject: Payment due\nReply-To: owner1@sample-traders.example\n\nDear Zebra Traders, please pay.") === 0, "reminder mail: $rem");
  assert_eq('Sent', (string)$pdo->query("SELECT status FROM reminders WHERE channel = 'email'")->fetchColumn(), 'reminder logged');
}

function test_mail_daily_cap_30() {
  tv_sso_login(1);
  tv_sso_login(2);
  require_once TV_APP . '/includes/smtp.php';
  $dir = tv_mail_dir();
  putenv("TV_MAIL_FAKE_DIR=$dir");
  try {
    $GLOBALS['pdo'] = tv_pdo(1);
    for ($i = 1; $i <= 30; $i++) assert_true(tv_smtp_send('buyer@example.com', "Bill $i", 'Hi', 'owner1@sample-traders.example'), "mail $i sent");
    assert_eq(false, tv_smtp_send('buyer@example.com', 'Bill 31', 'Hi', 'owner1@sample-traders.example'), 'the 31st mail is refused');
    assert_eq('Daily mail limit reached (30)', tv_smtp_error());
    assert_eq(30, count(tv_mails($dir)), '30 files');
    // the cap is per tenant: tenant 2 still sends
    $GLOBALS['pdo'] = tv_pdo(2);
    assert_true(tv_smtp_send('buyer@example.com', 'Bill', 'Hi', 'owner2@sample-traders.example'), 'other tenant not capped');
    // a bad address is refused and not counted
    assert_eq(false, tv_smtp_send('not an email', 'x', 'y', 'owner2@sample-traders.example'), 'bad to');
    assert_eq(31, count(tv_mails($dir)));
    // the next day the count starts again
    $GLOBALS['pdo'] = tv_pdo(1);
    $GLOBALS['pdo']->exec("UPDATE settings SET svalue = REPLACE(svalue, '" . date('Y-m-d') . "', '" . date('Y-m-d', time() - 86400) . "') WHERE skey = 'ts_mail_day'");
    assert_true(tv_smtp_send('buyer@example.com', 'Next day', 'Hi', 'owner1@sample-traders.example'), 'new day');
  } finally {
    putenv('TV_MAIL_FAKE_DIR');
    unset($GLOBALS['pdo']);
  }
  // through the web: the 31st gives the message
  $s = tv_sso_login(2, ['status' => 'ready']);
  tv_pdo(2)->exec("INSERT INTO settings (skey, svalue) VALUES ('ts_mail_day', '" . date('Y-m-d') . "|30') ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
  $r = tv_request('admin/settings.php', ['sid' => $s['sid'], 'env' => ['TV_MAIL_FAKE_DIR' => $dir],
    'post' => ['csrf' => tv_csrf($s['sid']), 'action' => 'test', 'section' => 'email', 'channel' => 'email', 'to' => 'buyer@example.com']]);
  assert_true(strpos(tv_flash($r), 'Daily mail limit reached (30)') !== false, 'flash: ' . tv_flash($r));
  assert_eq(32, count(tv_mails($dir)), 'nothing more written');
}

// The SMTP dialogue of tv_smtp_send against a one-connection fake server (php -r), not the fake dir.
function test_smtp_dialogue_with_server() {
  tv_sso_login(1);
  require_once TV_APP . '/includes/smtp.php';
  $srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
  $port = (int)substr(strrchr(stream_socket_get_name($srv, false), ':'), 1);
  fclose($srv);
  $log = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/smtp.log';
  $code = '$s=stream_socket_server("tcp://127.0.0.1:' . $port . '");$c=stream_socket_accept($s,10);$t="";fwrite($c,"220 hi\r\n");$data=false;'
    . 'while(($l=fgets($c))!==false){$t.=$l;if($data){if($l===".\r\n"){$data=false;fwrite($c,"250 queued\r\n");}continue;}'
    . 'if(strpos($l,"DATA")===0){$data=true;fwrite($c,"354 go\r\n");}elseif(strpos($l,"QUIT")===0){fwrite($c,"221 bye\r\n");break;}else fwrite($c,"250 ok\r\n");}'
    . 'file_put_contents($argv[1],$t);';
  $p = proc_open([PHP_BINARY, '-n', '-r', $code, $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  try {
    $ok = false;
    for ($i = 0; $i < 40 && !$ok; $i++) { usleep(100000); $ok = tv_smtp_deliver('127.0.0.1', $port, 'buyer@example.com', 'Bill 1 – ₹', "Hello\n.dot line", "owner@example.com\r\nBcc: x@evil.example", 'Asha & Co'); }
    assert_true($ok, 'delivered');
  } finally { fclose($pipes[1]); fclose($pipes[2]); proc_close($p); }
  $t = (string)file_get_contents($log);
  assert_true(strpos($t, "MAIL FROM:<noreply@thesunny.in>\r\n") !== false, 'envelope from noreply');
  assert_true(strpos($t, "RCPT TO:<buyer@example.com>\r\n") !== false, 'envelope to');
  assert_true(strpos($t, 'From: =?UTF-8?B?' . base64_encode('Asha & Co') . "?= <noreply@thesunny.in>\r\n") !== false, 'From header');
  assert_true(strpos($t, "Reply-To: <owner@example.com>\r\n") !== false, 'Reply-To header, CR/LF stripped');
  assert_true(strpos($t, "\r\nBcc:") === false, 'no header injection');
  assert_true(strpos($t, 'Subject: =?UTF-8?B?' . base64_encode('Bill 1 – ₹') . "?=\r\n") !== false, 'Subject encoded');
  assert_true(strpos(str_replace("\r\n", '', $t), base64_encode("Hello\n.dot line")) !== false, 'body');
  assert_true(strpos($t, "QUIT\r\n") !== false, 'quit');
}

// Messaging helpers in a separate CLI process: real (TVIEW_MODE=real config) or demo (no config: as the demo includes it).
function tv_messaging_probe(int $tid, bool $real): array {
  $app = var_export(TV_APP, true);
  $code = '<?php ' . ($real ? "require $app . '/config/database.php'; \$pdo = tv_pdo((int)\$argv[1]);"
      : "\$pdo = new PDO('mysql:host=127.0.0.1;port=' . getenv('TV_DB_PORT') . ';dbname=t' . (int)\$argv[1] . '_tv;charset=utf8mb4', 'u' . (int)\$argv[1] . '_tv', getenv('TV_PROBE_PASS'),"
        . " [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);")
    . "\nrequire_once $app . '/includes/functions.php'; require_once $app . '/includes/messaging.php';\n"
    . 'set_company((int)$pdo->query("SELECT id FROM companies LIMIT 1")->fetchColumn());'
    . '$t = microtime(true); [$ok, $info] = http_api_send("wa", "919000000000", "hi", "X");'
    . 'echo json_encode(["real" => defined("TVIEW_REAL"), "wa" => channel_ready("whatsapp"), "sms" => channel_ready("sms"), "email" => channel_ready("email"), "api" => [$ok, $info], "secs" => microtime(true) - $t]);';
  $r = tv_php(tv_script($code), ['TVIEW_MODE' => $real ? 'real' : false, 'TV_PROBE_PASS' => tv_password("t{$tid}_tv")], [(string)$tid], ['curl']);
  $j = json_decode($r['out'], true);
  assert_true(is_array($j), 'probe output: ' . $r['out'] . ' ' . $r['err']);
  return $j;
}

function test_whatsapp_sms_off_in_real_mode() {
  $s = tv_sso_login(1);
  // a tenant-set provider URL that would be an SSRF from the server (nothing listens on port 9)
  tv_pdo(1)->exec("INSERT INTO settings (skey, svalue) VALUES ('wa_enabled', '1'), ('wa_url', 'http://127.0.0.1:9/hook?m={mobile}'), ('sms_enabled', '1'),
    ('sms_url', 'http://127.0.0.1:9/sms'), ('mail_enabled', '1'), ('mail_from', 'boss@company.example')");
  $real = tv_messaging_probe(1, true);
  assert_eq(true, $real['real']);
  assert_eq(false, $real['wa'], 'WhatsApp off');
  assert_eq(false, $real['sms'], 'SMS off');
  assert_eq(true, $real['email'], 'email on (noreply)');
  assert_eq([false, 'WhatsApp and SMS sending is not available here.'], $real['api'], 'no HTTP call in real mode');
  // the demo (no TVIEW_MODE) keeps the old behaviour: the channels are ready and the HTTP API is tried
  $demo = tv_messaging_probe(1, false);
  assert_eq(false, $demo['real']);
  assert_eq(true, $demo['wa'], 'demo WhatsApp as before');
  assert_eq(true, $demo['sms'], 'demo SMS as before');
  assert_true($demo['api'][0] === false && strpos($demo['api'][1], 'Connection error') === 0, 'demo tries the provider: ' . json_encode($demo['api']));
  // pages: the Settings test send and the Reminders send refuse WhatsApp/SMS
  $csrf = tv_csrf($s['sid']);
  foreach (['whatsapp', 'sms'] as $ch) {
    $r = tv_request('admin/settings.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'test', 'section' => $ch, 'channel' => $ch, 'to' => '9000000000']]);
    assert_eq('', $r['stderr'], "$ch stderr");
    assert_true(strpos(tv_flash($r), 'Test FAILED. WhatsApp and SMS sending is not available here.') === 0, "$ch test: " . tv_flash($r));
    $r = tv_request('admin/reminders.php', ['sid' => $s['sid'], 'post' => ['csrf' => $csrf, 'action' => 'send', 'channel' => $ch, 'ids' => [1], 'message' => 'Hi']]);
    assert_true(strpos(tv_flash($r), 'is not configured') !== false, "$ch reminders: " . tv_flash($r));
  }
}
