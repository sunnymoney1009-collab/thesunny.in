<?php
// Worker dispatcher, job runner, KB schedule and the pure IMAP helpers (Task 10). No vendor, no network, no IMAP server.
require_once __DIR__ . '/../worker/lib/dispatch.php';
require_once __DIR__ . '/../worker/lib/imap.php';

// Records every lib call the dispatcher makes; $ret maps function name => return value or Throwable to throw.
function dispatch_fake(array $ret = []): array {
  $GLOBALS['MKT_LOG'] = [];
  $calls = new ArrayObject();
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) use ($ret, $calls) {
    $calls[] = [$fn, $args];
    $r = $ret[$fn] ?? null;
    if ($r instanceof Throwable) throw $r;
    return $r;
  };
  return [$calls];
}
function dispatch_unfake(): void { unset($GLOBALS['MKT_DISPATCH_FAKE'], $GLOBALS['MKT_LOG']); putenv('TS_APP_DB'); }
function dispatch_tmp_app_db(): string {
  $f = sys_get_temp_dir() . '/ts-app-' . bin2hex(random_bytes(6)) . '.sqlite';
  $p = new PDO('sqlite:' . $f); $p->exec('CREATE TABLE t (x INTEGER)'); $p = null;
  putenv("TS_APP_DB=$f");
  return $f;
}
function dispatch_job(string $kind, array $payload): array { return ['id' => 1, 'kind' => $kind, 'payload' => $payload]; }

function test_dispatch_maps_every_type() {
  [$calls] = dispatch_fake(['make_brief' => 7, 'kb_refresh' => ['changed' => 0, 'total' => 0], 'kb_from_app' => 0, 'handle_reply' => 'revised', 'revise' => 9, 'plan_campaign' => 8]);
  $app = dispatch_tmp_app_db();
  try {
    $cases = [
      ['make_brief', ['mail_id' => 3], [['make_brief', [3]], ['plan_campaign', [7]]]],
      ['render_piece', ['piece_id' => 4], [['render_piece', [4]]]],
      ['send_approval', ['version_id' => 5], [['send_approval', [5]]]],
      ['reply', ['mail_id' => 6, 'version_id' => 5], [['handle_reply', [6, 5]]]],
      ['revise', ['version_id' => 5, 'note' => 'Make it blue'], [['revise', [5, 'Make it blue']]]],
      ['notify_fail', ['job_id' => 12, 'err' => 'boom'], null],
    ];
    foreach ($cases as [$kind, $payload, $want]) {
      $calls->exchangeArray([]);
      mkt_dispatch(dispatch_job($kind, $payload));
      if ($want !== null) { assert_eq($want, $calls->getArrayCopy(), $kind); continue; }
      assert_eq(1, count($calls), $kind);
      [$fn, $args] = $calls[0];
      assert_eq('send_notice', $fn); assert_eq('AI Marketing Agent – job failed', $args[0]); assert_eq(null, $args[2]);
      assert_true(str_contains($args[1], '#12') && str_contains($args[1], 'boom'), 'notice names job and error');
    }
    $calls->exchangeArray([]);
    mkt_dispatch(dispatch_job('kb_refresh', []));
    assert_eq(['kb_refresh', 'kb_from_app'], array_column($calls->getArrayCopy(), 0));
    assert_true(is_callable($calls[0][1][0]), 'kb_refresh gets a fetcher');
    assert_true($calls[1][1][0] instanceof PDO, 'kb_from_app gets a PDO');
    // make_brief that needs clarification (null) does not plan
    [$calls] = dispatch_fake(['make_brief' => null]);
    mkt_dispatch(dispatch_job('make_brief', ['mail_id' => 3]));
    assert_eq([['make_brief', [3]]], $calls->getArrayCopy());
  } finally { dispatch_unfake(); @unlink($app); }
}

function test_dispatch_budget_exception_notifies_once_and_stops() {
  $GLOBALS['TS_NOW'] = strtotime('2026-12-10 12:00:00 Asia/Kolkata');
  mkt_setting_set('owner_emails', 'owner@example.com');
  $GLOBALS['MKT_LOG'] = [];
  // render_piece hits the cap; send_notice is the real one (mail goes to TS_MAIL_FAKE)
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) {
    if ($fn === 'render_piece') throw new BudgetException('Monthly AI budget used up (0.00 USD left, 0.05 needed).');
    return $fn(...$args);
  };
  try {
    $a = job_add('render_piece', ['piece_id' => 1]); $b = job_add('render_piece', ['piece_id' => 2]);
    assert_eq(false, mkt_run_job(job_claim()), 'budget stop is not done');
    mkt_run_job(job_claim());
    foreach ([$a, $b] as $id) assert_eq('failed', mkt_db()->query("SELECT status FROM jobs WHERE id = $id")->fetchColumn());
    assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'notify_fail'")->fetchColumn());
    $budget = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'budget')));
    assert_eq(1, count($budget), 'one budget notice per month');
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
    assert_eq('2026-12', mkt_setting('budget_notice_month'));
    $GLOBALS['TS_NOW'] = strtotime('2027-01-01 00:30:00 Asia/Kolkata'); // new IST month
    job_add('render_piece', ['piece_id' => 3]); mkt_run_job(job_claim());
    assert_eq(2, count($GLOBALS['TS_MAIL_FAKE']));
    assert_eq('2027-01', mkt_setting('budget_notice_month'));
  } finally { dispatch_unfake(); }
}

function test_dispatch_unknown_job_type_throws() {
  dispatch_fake();
  try {
    $threw = false;
    try { mkt_dispatch(dispatch_job('publish_facebook', [])); } catch (InvalidArgumentException $e) { $threw = str_contains($e->getMessage(), 'publish_facebook'); }
    assert_true($threw, 'unknown type must throw');
    $GLOBALS['TS_NOW'] = 1000;
    $id = job_add('nope', []);
    assert_eq(false, mkt_run_job(job_claim()));
    $r = mkt_db()->query("SELECT * FROM jobs WHERE id = $id")->fetch();
    assert_eq('queued', $r['status']); assert_eq(1, (int)$r['tries']);
    assert_true(str_contains($r['error'], 'nope'), 'error stored');
  } finally { dispatch_unfake(); }
}

function test_dispatch_failure_stores_message_without_trace() {
  dispatch_fake(['send_approval' => new RuntimeException("smtp down\n#0 /app/x.php(12): secret_fn()")]);
  try {
    $GLOBALS['TS_NOW'] = 1000;
    $id = job_add('send_approval', ['version_id' => 1]);
    mkt_run_job(job_claim());
    $err = mkt_db()->query("SELECT error FROM jobs WHERE id = $id")->fetchColumn();
    assert_true(str_starts_with($err, 'smtp down'), 'message kept');
    assert_true(!str_contains($err, "\n"), 'one line');
    assert_true(strlen($err) <= 500, 'short');
    assert_true(count($GLOBALS['MKT_LOG']) >= 1 && !str_contains(implode('', $GLOBALS['MKT_LOG']), "\n"), 'logged one line');
  } finally { dispatch_unfake(); }
}

function test_dispatch_recover_running_jobs_on_start() {
  $GLOBALS['TS_NOW'] = 1000;
  $id = job_add('render_piece', ['piece_id' => 1]); job_claim();
  $q = job_add('render_piece', ['piece_id' => 2]);
  $GLOBALS['MKT_LOG'] = [];
  try { assert_eq(1, mkt_jobs_recover()); } finally { unset($GLOBALS['MKT_LOG']); }
  $r = mkt_db()->query("SELECT * FROM jobs WHERE id = $id")->fetch();
  assert_eq('queued', $r['status']); assert_eq(1, (int)$r['tries']);
  assert_eq(0, (int)mkt_db()->query("SELECT tries FROM jobs WHERE id = $q")->fetchColumn());
}

function test_dispatch_kb_schedule_daily_0200_ist() {
  $kb = fn() => (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh'")->fetchColumn();
  $GLOBALS['TS_NOW'] = strtotime('2026-12-26 01:59:00 Asia/Kolkata');
  assert_eq(false, mkt_kb_schedule()); assert_eq(0, $kb());
  $GLOBALS['TS_NOW'] = strtotime('2026-12-26 02:00:00 Asia/Kolkata');
  assert_eq(true, mkt_kb_schedule()); assert_eq(1, $kb());
  $GLOBALS['TS_NOW'] = strtotime('2026-12-26 23:00:00 Asia/Kolkata');
  assert_eq(false, mkt_kb_schedule()); assert_eq(1, $kb());
  $GLOBALS['TS_NOW'] = strtotime('2026-12-27 01:00:00 Asia/Kolkata');
  assert_eq(false, mkt_kb_schedule());
  $GLOBALS['TS_NOW'] = strtotime('2026-12-27 03:10:00 Asia/Kolkata'); // worker was down at 02:00: catch up
  assert_eq(true, mkt_kb_schedule()); assert_eq(2, $kb());
  assert_eq('2026-12-27', mkt_setting('kb_refresh_date'));
}

function test_dispatch_kb_fetch_only_thesunny() {
  foreach (['https://evil.com/', 'http://thesunny.in/', 'https://thesunny.in.evil.com/x', 'https://thesunny.in@evil.com/', 'ftp://thesunny.in/', ''] as $u)
    assert_eq(null, mkt_kb_fetch($u), $u);
}

function test_dispatch_app_pdo_is_read_only() {
  $f = dispatch_tmp_app_db();
  try {
    $p = mkt_app_pdo();
    assert_eq(0, (int)$p->query('SELECT COUNT(*) FROM t')->fetchColumn());
    $threw = false;
    try { $p->exec('INSERT INTO t VALUES (1)'); } catch (PDOException $e) { $threw = true; }
    assert_true($threw, 'write must fail');
    $p = null;
    putenv('TS_APP_DB=' . sys_get_temp_dir() . '/ts-missing-' . bin2hex(random_bytes(4)) . '.sqlite');
    $threw = false;
    try { mkt_app_pdo(); } catch (RuntimeException $e) { $threw = true; }
    assert_true($threw, 'missing app db must throw, not create a file');
  } finally { dispatch_unfake(); @unlink($f); }
}

// ---------- IMAP (pure parts) ----------

function imap_test_raw(array $o = []): array {
  $hdr = "Return-Path: <owner@example.com>\r\n"
    . "Authentication-Results: mail.thesunny.in;\r\n\tdkim=pass header.d=example.com;\r\n\tdmarc=pass header.from=example.com\r\n"
    . "X-Spamd-Result: default: False [-1.0 / 15.0];\r\n DMARC_POLICY_ALLOW(-0.5)[example.com]\r\n"
    . "Received: from top\r\n"
    . "Authentication-Results: evil.example; dmarc=pass header.from=example.com\r\n"
    . "Received: from bottom\r\n"
    . "Message-ID: <abc123@mail.example.com>\r\n"
    . "In-Reply-To: <v1@thesunny.in>\r\n"
    . "Date: Fri, 25 Dec 2026 10:00:00 +0530\r\n"
    . "From: =?UTF-8?B?4KS44KSo4KWA?= <owner@example.com>\r\n"
    . "Subject: =?UTF-8?B?4KSm4KWA4KS14KS+4KSy4KWAIOCkleCliOCkruCl?=\r\n =?UTF-8?B?jeCkquClh+CkqA==?=\r\n"; // split mid-character
  return $o + ['uid' => 42, 'header' => $hdr, 'text' => "Hello\r\n", 'html' => '<p>Hello</p>', 'attachments' => 2];
}

function test_imap_headers_lowercase_topmost_first_unfolded() {
  $h = imap_parse_headers(imap_test_raw()['header']);
  assert_eq(['from top', 'from bottom'], $h['received']);
  assert_eq(2, count($h['authentication-results']));
  assert_eq('mail.thesunny.in; dkim=pass header.d=example.com; dmarc=pass header.from=example.com', $h['authentication-results'][0]);
  assert_true(str_contains($h['x-spamd-result'][0], 'DMARC_POLICY_ALLOW'), 'folded x-spamd joined');
  assert_true(!isset($h['Subject']), 'names are lower-case');
  assert_eq([], imap_parse_headers(''));
}

function test_imap_build_message_fields() {
  $m = imap_build_message(imap_test_raw());
  assert_eq('<abc123@mail.example.com>', $m['message_id']);
  assert_eq('दीवाली कैम्पेन', $m['subject'], 'MIME subject decoded, adjacent words joined');
  assert_eq('सनी <owner@example.com>', $m['from']);
  assert_eq('owner@example.com', mkt_addr($m['from']));
  assert_eq('<v1@thesunny.in>', $m['in_reply_to'], 'brackets kept');
  assert_eq("Hello\r\n", $m['text']);
  assert_eq('<p>Hello</p>', $m['html']);
  assert_eq(2, $m['attachments']);
  assert_eq('mail.thesunny.in', strtok($m['headers']['authentication-results'][0], ';'), 'topmost auth result first');
  foreach (['message_id', 'from', 'subject', 'text', 'html', 'headers', 'in_reply_to', 'attachments'] as $k) assert_true(array_key_exists($k, $m), "has $k");
}

function test_imap_build_message_stable_id_without_message_id() {
  $raw = imap_test_raw();
  $raw['header'] = preg_replace('/^Message-ID:.*\r\n/mi', '', $raw['header']);
  $a = imap_build_message($raw); $b = imap_build_message($raw);
  assert_eq('noid-' . sha1('42' . 'Fri, 25 Dec 2026 10:00:00 +0530' . '=?UTF-8?B?4KS44KSo4KWA?= <owner@example.com>'), $a['message_id']);
  assert_eq($a['message_id'], $b['message_id'], 'stable');
  $raw['uid'] = 43;
  assert_true(imap_build_message($raw)['message_id'] !== $a['message_id'], 'differs per uid');
}

function test_imap_build_message_html_only_and_q_encoding() {
  $raw = imap_test_raw(['text' => "  \r\n", 'html' => '<html><head><style>p{color:red}</style></head><body><p>Make a <b>Diwali</b> &amp; New Year campaign</p><p>Thanks<br>Sunny</p></body></html>']);
  $raw['header'] = preg_replace('/^Subject:.*(\r\n [^\r\n]*)*\r\n/mi', "Subject: =?ISO-8859-1?Q?Caf=E9_promo?= now\r\n", $raw['header']);
  $m = imap_build_message($raw);
  assert_eq('Café promo now', $m['subject']);
  assert_true(str_contains($m['text'], 'Make a Diwali & New Year campaign'), 'html text used: ' . $m['text']);
  assert_true(str_contains($m['text'], "Thanks\nSunny"), 'br becomes newline');
  assert_true(!str_contains($m['text'], 'color:red'), 'style dropped');
}

function test_imap_mime_decode_edge_cases() {
  assert_eq('plain subject', imap_mime_decode('plain subject'));
  assert_eq('a b', imap_mime_decode('=?utf-8?q?a?= b'));
  assert_eq('ab', imap_mime_decode('=?utf-8?q?a?= =?utf-8?q?b?='));
  assert_eq('hello world', imap_mime_decode('=?UTF-8?Q?hello_world?='));
  // a Devanagari character split across two base64 words (bytes split mid-character)
  $bytes = 'दी'; $p1 = base64_encode(substr($bytes, 0, 2)); $p2 = base64_encode(substr($bytes, 2));
  assert_eq('दी', imap_mime_decode("=?UTF-8?B?$p1?= =?UTF-8?B?$p2?="));
  assert_true(mb_check_encoding(imap_mime_decode('=?x-unknown-cs?B?' . base64_encode("\xff\xfe") . '?='), 'UTF-8'), 'unknown charset still valid UTF-8');
  assert_true(mb_check_encoding(imap_mime_decode("raw \xff bytes"), 'UTF-8'), 'raw 8-bit scrubbed');
}

function test_imap_handle_ingests_and_picks_folder() {
  $GLOBALS['TS_NOW'] = 100000; $GLOBALS['MKT_LOG'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com');
  try {
    assert_eq('Processed', imap_handle(imap_test_raw(['uid' => 1])));
    $mail = mkt_db()->query('SELECT * FROM mails')->fetch();
    assert_eq('command', $mail['kind']); assert_eq('दीवाली कैम्पेन', $mail['subject']); assert_eq(2, (int)$mail['attachments_ignored']);
    assert_eq('make_brief', mkt_db()->query('SELECT kind FROM jobs')->fetchColumn());
    assert_eq('Processed', imap_handle(imap_test_raw(['uid' => 1])), 'duplicate of a processed mail stays in Processed');
    $raw = imap_test_raw(['uid' => 2]);
    $raw['header'] = str_replace(['owner@example.com', '<abc123@'], ['stranger@evil.com', '<other@'], $raw['header']);
    assert_eq('Ignored', imap_handle($raw));
    assert_eq(1, (int)mkt_db()->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
    // a transient error (busy database) leaves the mail in INBOX, unseen, for the next poll; it is logged and the poll goes on
    $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $a) { throw new PDOException('SQLSTATE[HY000]: database is locked'); };
    assert_eq(null, imap_handle(imap_test_raw(['uid' => 3])));
    assert_true(str_contains(implode("\n", $GLOBALS['MKT_LOG']), 'database is locked'), 'error logged');
    $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $a) { throw new RuntimeException('disk full'); };
    assert_eq(null, imap_handle(imap_test_raw(['uid' => 4])), 'any non-validation error is retried');
    // a message that can never be ingested (bad input) goes to Ignored
    $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $a) { throw new InvalidArgumentException('bad message'); };
    assert_eq('Ignored', imap_handle(imap_test_raw(['uid' => 5])));
  } finally { dispatch_unfake(); }
}

function test_imap_config_from_env_without_secrets_in_log() {
  foreach (['MKT_IMAP_HOST', 'MKT_IMAP_USER', 'MKT_IMAP_PASS', 'MKT_IMAP_VERIFY'] as $k) putenv($k);
  $threw = false;
  try { imap_config(); } catch (RuntimeException $e) { $threw = true; }
  assert_true($threw, 'no password -> error');
  putenv('MKT_IMAP_PASS=s3cr3t-pw');
  try {
    $c = imap_config();
    assert_eq('dovecot-mailcow', $c['host']); assert_eq(993, $c['port']); assert_eq('ssl', $c['encryption']);
    assert_eq('marketing-agent@thesunny.in', $c['username']); assert_eq('s3cr3t-pw', $c['password']); assert_eq(false, $c['validate_cert']);
    putenv('MKT_IMAP_VERIFY=1'); putenv('MKT_IMAP_HOST=mail.thesunny.in');
    $c = imap_config();
    assert_eq(true, $c['validate_cert']); assert_eq('mail.thesunny.in', $c['host']);
    assert_true(!str_contains(imap_describe($c), 's3cr3t'), 'describe has no password');
  } finally { foreach (['MKT_IMAP_HOST', 'MKT_IMAP_USER', 'MKT_IMAP_PASS', 'MKT_IMAP_VERIFY'] as $k) putenv($k); }
}

// ---------- final review: budget ----------
function test_budget_estimate_before_plan_stops_with_notice() {
  plan_setup(); $GLOBALS['MKT_LOG'] = [];
  mkt_setting_set('usd_inr', '85'); mkt_setting_set('budget_inr_month', '42.5'); // 0.50 USD: enough for the brief call, not for 12 pieces
  $brief = plan_brief(['formats' => [['format' => 'ig_post', 'count' => 10], ['format' => 'ig_reel', 'count' => 2]]]);
  plan_fake(['brief' => $brief, 'campaign' => ['pieces' => [plan_piece('ig_post')]]], $calls);
  $mid = plan_mail('Make a big GST Bill campaign');
  try {
    $est = mkt_brief_estimate($brief);
    assert_eq(round(MKT_AI_EST['json'] + 12 * MKT_AI_EST['image'] + 2 * MKT_AI_EST['voice'], 4), round($est, 4), 'estimate');
    job_add('make_brief', ['mail_id' => $mid]);
    assert_true(mkt_run_job(job_claim()), 'job done');
    assert_eq(['brief'], array_column($calls, 'task'), 'no campaign call');
    assert_eq(0, count(plan_jobs('render_piece')));
    assert_eq('failed', mkt_db()->query('SELECT status FROM versions')->fetchColumn());
    $b = array_values(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'budget')));
    assert_eq(2, count($b), 'notice to both owners');
    assert_true(str_contains($b[0][2], 'USD'), 'notice gives the numbers');
    // a second command the same month gets its own notice (owner always gets a reply)
    $GLOBALS['TS_MAIL_FAKE'] = [];
    job_add('make_brief', ['mail_id' => plan_mail('Another campaign')]);
    mkt_run_job(job_claim());
    assert_eq(2, count(array_filter($GLOBALS['TS_MAIL_FAKE'], fn($m) => str_contains($m[1], 'budget'))));
  } finally { unset($GLOBALS['MKT_AI_FAKE'], $GLOBALS['MKT_LOG']); }
}

function test_budget_exception_fails_job_for_retry_without_notify_fail() {
  $GLOBALS['TS_NOW'] = strtotime('2026-12-10 12:00:00 Asia/Kolkata');
  mkt_setting_set('owner_emails', 'owner@example.com');
  $GLOBALS['MKT_LOG'] = [];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) {
    if (in_array($fn, ['render_piece', 'make_brief'], true)) throw new BudgetException('Monthly AI budget used up (0.00 USD left, 0.05 needed).');
    return $fn(...$args);
  };
  try {
    $a = job_add('render_piece', ['piece_id' => 1]);
    assert_eq(false, mkt_run_job(job_claim()));
    assert_eq('failed', mkt_db()->query("SELECT status FROM jobs WHERE id = $a")->fetchColumn());
    assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'notify_fail'")->fetchColumn());
    assert_eq(true, mkt_job_retry($a)['ok'], 'dashboard retry works');
    assert_eq('queued', mkt_db()->query("SELECT status FROM jobs WHERE id = $a")->fetchColumn());
    mkt_run_job(job_claim());
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']), 'render budget notice once per month');
    foreach ([1, 2] as $i) { job_add('make_brief', ['mail_id' => $i]); mkt_run_job(job_claim()); }
    assert_eq(3, count($GLOBALS['TS_MAIL_FAKE']), 'make_brief: a notice per command');
  } finally { dispatch_unfake(); }
}

function test_budget_notice_month_saved_only_after_send() {
  $GLOBALS['TS_NOW'] = strtotime('2026-12-10 12:00:00 Asia/Kolkata');
  $GLOBALS['MKT_LOG'] = [];
  $GLOBALS['MKT_DISPATCH_FAKE'] = function (string $fn, array $args) {
    if ($fn === 'render_piece') throw new BudgetException('Monthly AI budget used up.');
    return $fn(...$args);
  };
  try {
    job_add('render_piece', ['piece_id' => 1]); mkt_run_job(job_claim()); // no owner address: nothing can be sent
    assert_eq(null, mkt_setting('budget_notice_month'));
    mkt_setting_set('owner_emails', 'owner@example.com');
    job_add('render_piece', ['piece_id' => 2]); mkt_run_job(job_claim());
    assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
    assert_eq('2026-12', mkt_setting('budget_notice_month'));
  } finally { dispatch_unfake(); }
}

// providers.php is not loaded in tests (it would replace the "AI runs in the worker only" guard): check its source.
function test_providers_campaign_task_gets_32k_tokens_and_streams() {
  $src = file_get_contents(__DIR__ . '/../worker/lib/providers.php');
  assert_true((bool)preg_match("/MKT_TASK_MAX_TOKENS = \['campaign' => 32000\]/", $src), 'campaign cap 32000');
  assert_true(str_contains($src, 'MKT_TASK_MAX_TOKENS[$task] ?? 16000'), 'per-task cap used');
  assert_true(str_contains($src, '->beta->messages->createStream(') && str_contains($src, 'MessageAccumulator::forBetaMessages()'), 'long answers stream');
  assert_true(str_contains($src, 'provider_gemini_json($system, $prompt, $schema, $max)'), 'gemini gets the same cap');
}

// Posting hosts live only in the publishers and the connect/import code. Only these files may name them, and each exempt file
// still may not name the other platform's upload host. Nothing publishes except through pub_run (approve -> publish job).
function test_no_publish_without_approve_grep() {
  $root = dirname(__DIR__); $files = [];
  foreach (['api', 'worker'] as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$d", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
      $p = str_replace(DIRECTORY_SEPARATOR, '/', $f->getPathname());
      if (!str_contains($p, '/vendor/') && preg_match('/\.(php|js|sh|json|ya?ml|conf|ini)$|Dockerfile/', $p)) $files[] = $p;
    }
  }
  assert_true(count($files) >= 30, 'scanned ' . count($files) . ' files');
  $graph = 'graph\.facebook\.com|instagram\.com'; $upload = 'googleapis\.com/upload/youtube|youtube\.googleapis\.com/upload|upload\.youtube';
  foreach ($files as $f) {
    $re = match (basename($f)) {
      'pub_youtube.php' => $graph,
      'mkt_connect.php', 'pub_meta.php', 'social_import.php' => $upload,
      default => "$graph|$upload",
    };
    $src = file_get_contents($f);
    assert_eq(0, preg_match("~$re~i", $src), "social API host in $f");
    // a publish job is queued only by the approve/retry/fail paths (mkt_publish.php) and by the worker (pub_run.php: claim re-queue + orphan sweep)
    if (!in_array(basename($f), ['mkt_publish.php', 'pub_run.php'], true))
      assert_eq(0, preg_match("~job_add\(\s*'publish'~", preg_replace('~//[^\n]*~', '', $src)), "job_add publish in $f");
    // the publishers are called only from pub_run
    if (!in_array(basename($f), ['pub_run.php', 'pub_meta.php', 'pub_youtube.php'], true))
      assert_eq(0, preg_match('~(?<!function )\b(meta_publish|yt_publish)\b(?!_)~', preg_replace('~//[^\n]*~', '', $src)), "publisher referenced in $f");
  }
}
function test_kb_schedule_date_saved_only_after_the_job_is_queued() {
  $GLOBALS['TS_NOW'] = strtotime('2026-12-26 03:00:00 Asia/Kolkata');
  mkt_db()->exec('ALTER TABLE jobs RENAME TO jobs_gone'); // queueing fails
  $threw = false;
  try { mkt_kb_schedule(); } catch (PDOException $e) { $threw = true; }
  assert_true($threw, 'queue failure surfaces');
  assert_eq(null, mkt_setting('kb_refresh_date'), 'date not saved, so the next loop tries again');
  mkt_db()->exec('ALTER TABLE jobs_gone RENAME TO jobs');
  assert_eq(true, mkt_kb_schedule());
  assert_eq('2026-12-26', mkt_setting('kb_refresh_date'));
}

function test_imap_handle_duplicate_member_mail() {
  dispatch_unfake(); // a fake left by an earlier test would answer for mkt_route_mail
  $GLOBALS['TS_NOW'] = 100000; $GLOBALS['MKT_LOG'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com');
  $m = mkt_test_member('a@acme.example'); mkt_ws_create($m['id'], 'Acme Tools'); mkt_ws_use(0);
  $raw = imap_test_raw(['uid' => 7]);
  $raw['header'] = str_replace(['owner@example.com', '=example.com', '[example.com]'], ['a@acme.example', '=acme.example', '[acme.example]'], $raw['header']);
  try {
    assert_eq('Processed', imap_handle($raw));
    assert_eq(0, mkt_ws_current());
    assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM mails')->fetchColumn(), 'nothing in ws0');
    assert_eq('Processed', imap_handle($raw), 'duplicate kind looked up in ws1');
    assert_eq(0, mkt_ws_current());
    mkt_ws_use(1);
    assert_eq(1, (int)mkt_db()->query('SELECT COUNT(*) FROM mails')->fetchColumn());
    mkt_ws_use(0);
  } finally { mkt_ws_use(0); dispatch_unfake(); }
}
