<?php
// Test helpers: load every lib, fresh in-memory DB per test, simple assertions.
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException($msg, 0, $no, $file, $line); });
$GLOBALS['TS_TEST'] = true;
putenv('TS_DB=:memory:');
putenv('TS_MKT_DB=:memory:');
foreach (glob(__DIR__ . '/../api/lib/*.php') as $lib) require_once $lib;

function reset_test_state(): void {
  foreach (['TS_PDO', 'TS_NOW', 'TS_COOKIE_IN', 'TS_COOKIE_OUT', 'TS_COOKIE_OPT', 'TS_HEADERS_IN', 'TS_HEADERS_OUT', 'TS_BODY', 'TS_RZP_FAKE', 'TS_RZP_CALLS', 'TS_MKT_PDO', 'TS_MKT_PDO0', 'TS_MKT_WS', 'MKT_JOB_ID', 'MKT_HTTP_FAKE', 'MKT_DNS_FAKE', 'MKT_FETCH_FAKE', 'MKT_TXT_FAKE', 'MKT_CLOCK_FAKE', 'MKT_STOP', 'MKT_DISPATCH_FAKE'] as $k) unset($GLOBALS[$k]);
  $GLOBALS['TS_MAIL_FAKE'] = []; $_GET = [];
  fresh_uploads();
  putenv('TS_MKT_WS_DIR=' . $GLOBALS['TS_UPL_ROOT'] . '/mkt');
  fresh_mkt_key();
  fresh_db();
  mkt_ws_use(0);
}
// Fresh temp root per test: <root>/up is TS_UPLOADS, <root>/src holds source images; the previous root is removed.
function fresh_uploads(): void {
  if (!empty($GLOBALS['TS_UPL_ROOT'])) rm_tree($GLOBALS['TS_UPL_ROOT']);
  $root = sys_get_temp_dir() . '/ts-upl-' . bin2hex(random_bytes(6));
  mkdir("$root/up", 0700, true); mkdir("$root/src", 0700);
  putenv("TS_UPLOADS=$root/up"); $GLOBALS['TS_UPL_ROOT'] = $root;
}
// Fresh 32-byte key file per test for marketing secrets; the previous one is removed.
function fresh_mkt_key(): void {
  if (!empty($GLOBALS['TS_MKT_KEYFILE']) && is_file($GLOBALS['TS_MKT_KEYFILE'])) unlink($GLOBALS['TS_MKT_KEYFILE']);
  $f = sys_get_temp_dir() . '/ts-mktkey-' . bin2hex(random_bytes(6));
  file_put_contents($f, random_bytes(32));
  putenv("TS_MKT_KEY=$f"); putenv('TS_MKT_DB=:memory:'); $GLOBALS['TS_MKT_KEYFILE'] = $f;
}
function rm_tree(string $d): void {
  if (!is_dir($d)) return;
  foreach (array_diff(scandir($d), ['.', '..']) as $e) { $p = "$d/$e"; is_dir($p) ? rm_tree($p) : unlink($p); }
  rmdir($d);
}
register_shutdown_function(function () { if (!empty($GLOBALS['TS_MKT_KEYFILE']) && is_file($GLOBALS['TS_MKT_KEYFILE'])) unlink($GLOBALS['TS_MKT_KEYFILE']); if (!empty($GLOBALS['TS_UPL_ROOT'])) rm_tree($GLOBALS['TS_UPL_ROOT']); });
function fresh_db(): PDO { $GLOBALS['TS_PDO'] = null; $db = db(); migrate($db); seed($db); return $db; }
function assert_eq($expected, $actual, string $msg = ''): void {
  if ($expected !== $actual) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_true($cond, string $msg = 'expected true'): void { if (!$cond) throw new Exception($msg); }

// Valid project_save input for gst-bill, merged with overrides (shared by project/page/upload tests).
function base_in(array $over = []): array {
  return array_merge([
    'slug' => 'gst-bill', 'title' => 'GST Bill', 'kind' => 'demo', 'blurb' => 'GST invoices in the browser.', 'body' => "Long text.\n\nSecond paragraph.",
    'features' => "Invoices\nCustomers\nItems\nReports", 'benefits' => "Faster billing", 'tech' => "PHP\nMySQL\nJavaScript",
    'faq' => 'Is it free? :: Yes.', 'video_url' => '', 'docs_url' => '', 'trial_eligible' => 1, 'app_host' => '', 'host' => 'bill.thesunny.in',
    'published' => 1, 'sort' => 1,
  ], $over);
}
// The pre-Phase-2 projects table with the 8 original seed rows, in a fresh in-memory DB that becomes the active db().
function old_shape_db_with_rows(): PDO {
  $GLOBALS['TS_PDO'] = null; $db = db();
  $db->exec("CREATE TABLE projects (slug TEXT PRIMARY KEY, title TEXT NOT NULL, kind TEXT NOT NULL CHECK (kind IN ('demo','case','soon')),
    blurb TEXT NOT NULL DEFAULT '', image TEXT, host TEXT, sort INTEGER NOT NULL DEFAULT 0)");
  $ins = $db->prepare('INSERT INTO projects (slug, title, kind, blurb, image, host, sort) VALUES (?,?,?,?,?,?,?)');
  foreach ([['gst-bill', 'GST Bill', 'demo', 'b', null, 'bill.thesunny.in', 1], ['tally-web', 'Tally Web', 'demo', 'b', null, 'tally.thesunny.in', 2],
    ['hrms', 'HRMS & Payroll', 'demo', 'b', null, 'hrms.thesunny.in', 3], ['endosmart-erp', 'EndoSmart ERP', 'demo', 'b', null, 'erp.thesunny.in', 4],
    ['tview', 'TVIEW Receivables', 'demo', 'b', null, 'tview.thesunny.in', 5], ['remote-portal', 'Remote Access Portal', 'case', 'b', null, null, 10],
    ['tally-backup', 'Automated Tally Backup', 'case', 'b', null, null, 11], ['mail-migration', 'Company Mail Server → Cloud', 'case', 'b', null, null, 12]] as $r) $ins->execute($r);
  return $db;
}

// Marketing member helpers: a verified trial member logged in (cookie + CSRF header set); json_out is caught.
function mkt_test_member(string $email): array {
  signed_up_verified($email); call('login', ['email' => $email, 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
  $u = user_by_email(norm_email($email));
  $st = db()->prepare('SELECT csrf FROM sessions WHERE id_hash = ?'); $st->execute([hash('sha256', $GLOBALS['TS_COOKIE_IN']['ts_sess'])]);
  $csrf = (string)$st->fetchColumn();
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => $csrf];
  db()->exec("UPDATE projects SET published = 1 WHERE slug = 'marketing-agent'");
  return ['id' => (int)$u['id'], 'email' => $email, 'csrf' => $csrf];
}
// Gives a member a paid marketing plan so tests can use more than the Free/trial limits (1 website).
function mkt_test_plan(int $uid, array $limits = ['mkt_max_websites' => 2]): void {
  $cols = implode(', ', array_keys($limits));
  db()->prepare("INSERT INTO plans (name, price_paise, days, projects_json, active, sort, $cols) VALUES ('TestMkt', 100, 30, '[\"marketing-agent\"]', 1, 50" . str_repeat(',?', count($limits)) . ')')->execute(array_values($limits));
  $pid = (int)db()->lastInsertId(); $ends = now() + 86400 * 30;
  db()->prepare('UPDATE users SET plan_id = ?, plan_ends = ? WHERE id = ?')->execute([$pid, $ends, $uid]);
  db()->prepare("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends, plan_id) VALUES (?, 'marketing-agent', 'active', ?, ?, ?)
    ON CONFLICT(user_id, project_slug) DO UPDATE SET status = 'active', ends = excluded.ends, plan_id = excluded.plan_id")->execute([$uid, now(), $ends, $pid]);
}
function mkt_capture(callable $fn): array {
  try { $r = $fn(); return [200, is_array($r) ? $r : []]; } catch (JsonOut $j) { return [$j->status, $j->data]; }
}
