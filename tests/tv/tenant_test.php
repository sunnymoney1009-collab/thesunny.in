<?php
// TVIEW real mode: tenant names/password, provisioning (db + user + schema + owner + company), isolation,
// demo config unchanged without TVIEW_MODE, seed refusal, .htaccess hygiene (Ruling T8).

const TV_OWNER = ['email' => 'owner@sample-traders.example', 'name' => 'Asha Rao'];

function tv_tables(PDO $pdo): array { return $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN); }
function tv_count(PDO $pdo, string $table): int { return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn(); }
// Every table schema.sql creates.
function tv_schema_tables(): array {
  preg_match_all('/^CREATE TABLE (\w+)/m', (string)file_get_contents(TV_ROOT . '/schema.sql'), $m);
  return $m[1];
}
function tv_assert_ready(int $tid): PDO {
  $pdo = tv_pdo($tid);
  assert_eq("t{$tid}_tv", $pdo->query('SELECT DATABASE()')->fetchColumn(), 'connected to own db');
  $have = tv_tables($pdo);
  foreach (tv_schema_tables() as $t) assert_true(in_array($t, $have, true), "table $t exists");
  assert_eq(1, tv_count($pdo, 'users'), 'one user');
  assert_eq(1, tv_count($pdo, 'companies'), 'one company');
  $u = $pdo->query('SELECT * FROM users')->fetch();
  assert_eq(TV_OWNER['email'], $u['email']);
  assert_eq(TV_OWNER['name'], $u['name']);
  assert_eq('admin', $u['role']);
  assert_eq(1, (int)$u['active']);
  assert_true(password_get_info($u['password'])['algo'] !== null, 'password is a hash');
  assert_true(!password_verify('admin123', $u['password']) && !password_verify('', $u['password']), 'password is unusable');
  $c = $pdo->query('SELECT * FROM companies')->fetch();
  assert_eq("Asha Rao's Company", $c['name']);
  assert_eq(1, (int)$c['active']);
  assert_eq(0, (int)$c['owner_user_id'], 'shared company (admin sees it)');
  foreach (['customers', 'invoices', 'payments', 'reminders', 'sync_keys', 'gst_docs'] as $t) assert_eq(0, tv_count($pdo, $t), "$t empty");
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM user_companies WHERE user_id = ' . (int)$u['id'] . ' AND company_id = ' . (int)$c['id'])->fetchColumn(), 'owner linked to company');
  // the v3 ALTERs ran: invoices are per company and the old global invoice_no unique key is gone
  assert_true((bool)$pdo->query("SHOW COLUMNS FROM invoices LIKE 'company_id'")->fetchColumn(), 'invoices.company_id');
  assert_true((bool)$pdo->query("SHOW COLUMNS FROM sync_log LIKE 'key_id'")->fetchColumn(), 'sync_log.key_id');
  assert_eq(false, $pdo->query("SHOW INDEX FROM invoices WHERE Key_name = 'uq_invoice_no'")->fetch(), 'uq_invoice_no dropped');
  assert_eq('+05:30', $pdo->query('SELECT @@session.time_zone')->fetchColumn());
  return $pdo;
}

function test_names_and_password_stable(): void {
  assert_eq(['db' => 't7_tv', 'user' => 'u7_tv'], tv_names(7));
  assert_eq(['db' => 't123456789_tv', 'user' => 'u123456789_tv'], tv_names(123456789));
  assert_throws(fn() => tv_names(0), 'tenant 0');
  assert_throws(fn() => tv_names(-3), 'negative tenant');
  assert_throws(fn() => tv_names(1234567890), 'more than 9 digits');
  $p = tv_password('t7_tv');
  assert_true((bool)preg_match('/^[0-9a-f]{32}$/', $p), 'password is 32 lowercase hex');
  assert_eq($p, tv_password('t7_tv'), 'stable');
  $key = trim((string)file_get_contents(getenv('TV_SECRETS_DIR') . '/tv-master.key'));
  assert_eq(substr(hash_hmac('sha256', 't7_tv', $key), 0, 32), $p, 'HMAC-SHA256(db, tv-master.key)');
  assert_true($p !== tv_password('t8_tv'), 'differs per tenant');
  assert_throws(fn() => tv_password('t7_gst'), 'not a tv db name');
  assert_throws(fn() => tv_password('t7_tv`; DROP'), 'injection');
  $c = $GLOBALS['TV_CONFIG'];
  assert_eq('tview', $c['slug']);
  assert_eq('receivables.thesunny.in', $c['host']);
  assert_eq('thesunny.in', $c['central_host']);
  assert_eq('127.0.0.1', $c['db_host']);
  assert_eq((int)getenv('TV_DB_PORT'), $c['db_port']);
  assert_eq(getenv('TV_SECRETS_DIR'), $c['secrets']);
  assert_eq('http://thesunny-web', $c['central']);
  assert_true(defined('TVIEW_REAL') && !defined('TVIEW_DEMO'), 'real mode defines TVIEW_REAL only');
}

function test_provision_creates_db_user_schema_owner_company(): void {
  tv_provision(3, TV_OWNER);
  assert_eq(['t3_tv'], tv_prov()->query("SHOW DATABASES LIKE 't3\\_tv'")->fetchAll(PDO::FETCH_COLUMN));
  tv_assert_ready(3);
  assert_throws(fn() => tv_provision(3, ['email' => 'not-an-email', 'name' => 'X']), 'bad owner email');
}

function test_provision_twice_is_idempotent(): void {
  tv_provision(3, TV_OWNER);
  tv_provision(3, TV_OWNER);
  $pdo = tv_assert_ready(3);
  tv_migrate($pdo);
  tv_migrate($pdo);
  tv_assert_ready(3);
}

function test_provision_resumes_after_partial(): void {
  // a crash after CREATE DATABASE: the db exists with no tables and no user
  tv_prov()->exec('CREATE DATABASE `t4_tv` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
  tv_provision(4, TV_OWNER);
  $pdo = tv_assert_ready(4);
  // a crash part-way through the schema: later tables missing, owner rows already written
  $pdo->exec('DROP TABLE stock_snaps');
  $pdo->exec('DROP TABLE sync_key_companies');
  tv_provision(4, TV_OWNER);
  tv_assert_ready(4);
  // a crash before the owner rows were written
  $pdo->exec('DELETE FROM user_companies');
  $pdo->exec('DELETE FROM users');
  $pdo->exec('DELETE FROM companies');
  tv_provision(4, TV_OWNER);
  tv_assert_ready(4);
}

function test_tenant_user_cannot_use_other_tenant_db(): void {
  tv_provision(5, TV_OWNER);
  tv_provision(6, ['email' => 'other@example-stores.example', 'name' => 'Ravi Menon']);
  $a = tv_pdo(5);
  assert_throws(fn() => $a->query('SELECT COUNT(*) FROM `t6_tv`.users'), 'u5 reads t6');
  assert_throws(fn() => $a->exec("INSERT INTO `t6_tv`.settings (skey, svalue) VALUES ('x', 'y')"), 'u5 writes t6');
  assert_throws(fn() => $a->exec('CREATE DATABASE `t56_tv`'), 'u5 creates another db');
  $c = $GLOBALS['TV_CONFIG'];
  assert_throws(fn() => new PDO('mysql:host=' . $c['db_host'] . ';port=' . $c['db_port'] . ';dbname=t6_tv', 'u5_tv', tv_password('t5_tv')), 'u5 connects to t6');
  assert_throws(fn() => new PDO('mysql:host=' . $c['db_host'] . ';port=' . $c['db_port'] . ';dbname=t6_tv', 'u6_tv', tv_password('t5_tv')), 'u6 with t5 password');
  assert_eq('Ravi Menon', tv_pdo(6)->query('SELECT name FROM users')->fetchColumn());
  assert_eq('Asha Rao', $a->query('SELECT name FROM users')->fetchColumn());
}

// Real mode in bootstrap.php: $pdo comes from tv_pdo() for the pinned tenant, never from the demo config.
function test_bootstrap_real_mode_pdo_from_pinned_tenant(): void {
  tv_provision(3, TV_OWNER);
  $sess = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/sess';
  $app = var_export(TV_APP, true);
  $code = '<?php session_save_path(' . var_export($sess, true) . '); session_start();' . "\n"
    . 'if (($argv[1] ?? "") !== "") $GLOBALS["TV_TENANT_ID"] = (int)$argv[1];' . "\n"
    . "require $app . '/includes/bootstrap.php';\n"
    . 'echo $pdo === null ? "null" : $pdo->query("SELECT DATABASE()")->fetchColumn();';
  $f = tv_script($code);
  $r = tv_php($f, [], ['3']);
  assert_eq('t3_tv', $r['out'], 'pinned tenant db; stderr: ' . $r['err']);
  $r = tv_php($f, [], ['']);
  assert_eq('null', $r['out'], 'no tenant pinned, no PDO; stderr: ' . $r['err']);
}

function test_demo_config_unchanged_without_env(): void {
  $src = (string)file_get_contents(TV_APP . '/config/database.php');
  $demo = <<<'PHP'
$host = 'thesunny-tview-db';
$db   = 'tview_demo';
$user = 'tview_demo';
$pass = trim((string)@file_get_contents('/run/secrets/tview-db.pass'));
$charset = 'utf8mb4';
const TVIEW_DEMO = true;

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    $pdo->exec("SET time_zone = '+05:30'");
} catch (PDOException $e) {
    exit("Database connection failed.");
}
PHP;
  assert_true(strpos(str_replace("\r\n", "\n", $src), $demo) !== false, 'demo branch kept verbatim');
  assert_true(strpos($src, "getenv('TVIEW_MODE') === 'real'") !== false, 'real mode only for TVIEW_MODE=real');
  // Run the config with TVIEW_MODE unset (and set to something else), the host pointed at 127.0.0.1 so nothing
  // leaves this machine: the demo connection is attempted (and fails here), TVIEW_DEMO is defined, nothing real.
  $copy = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/scripts/database-demo.php';
  if (!is_dir(dirname($copy))) mkdir(dirname($copy), 0700, true);
  $n = 0;
  file_put_contents($copy, str_replace("'thesunny-tview-db'", "'127.0.0.1'", $src, $n));
  assert_eq(1, $n, 'one demo host');
  $f = tv_script('<?php register_shutdown_function(function () { echo "|demo=" . (int)defined("TVIEW_DEMO") . " real=" . (int)defined("TVIEW_REAL")'
    . ' . " cfg=" . (int)isset($GLOBALS["TV_CONFIG"]) . " tenant=" . (int)function_exists("tv_pdo"); });' . "\n"
    . 'require ' . var_export($copy, true) . ';');
  foreach ([false, 'demo', 'REAL'] as $mode) {
    $r = tv_php($f, ['TVIEW_MODE' => $mode]);
    assert_eq('Database connection failed.|demo=1 real=0 cfg=0 tenant=0', $r['out'], 'demo behaviour with TVIEW_MODE=' . var_export($mode, true));
  }
}

function test_seed_refuses_real_mode(): void {
  tv_provision(3, TV_OWNER);
  $r = tv_php(TV_ROOT . '/seed.php', ['TVIEW_MODE' => 'real']);
  assert_eq(1, $r['code'], 'exit code; out: ' . $r['out']);
  assert_true(strpos($r['err'], 'Refusing') !== false, 'says why: ' . $r['err']);
  assert_eq('', $r['out']);
  tv_assert_ready(3);
}

function test_htaccess_has_no_origin_verify(): void {
  $h = (string)file_get_contents(TV_APP . '/.htaccess');
  assert_true(strpos($h, 'X-Origin-Verify') === false, 'X-Origin-Verify removed');
  assert_true(strpos($h, 'RequireAny') === false, 'origin lock block removed');
  assert_true(strpos($h, 'Options -Indexes') !== false && strpos($h, 'Require all denied') !== false, 'rest of .htaccess kept');
}

// The tenant user's grant covers its own database only: `t5\_tv` with the `_` escaped, so no wildcard match.
function test_grants_cover_only_own_db(): void {
  tv_provision(5, TV_OWNER);
  $grants = tv_root()->query("SHOW GRANTS FOR 'u5_tv'@'%'")->fetchAll(PDO::FETCH_COLUMN);
  assert_eq(2, count($grants), 'usage + one database grant: ' . implode(' | ', $grants));
  assert_true(strpos($grants[0], 'GRANT USAGE ON *.* TO `u5_tv`@`%`') === 0, 'no global rights: ' . $grants[0]);
  assert_eq('GRANT ALL PRIVILEGES ON `t5\_tv`.* TO `u5_tv`@`%`', $grants[1], 'own database only');
}

// tv_migrate runs only CREATE TABLE among CREATE statements; anything else is refused before it runs.
function test_migrate_refuses_other_create(): void {
  tv_provision(5, TV_OWNER);
  $pdo = tv_pdo(5);
  foreach (["CREATE USER 'x5'@'%'", 'CREATE DATABASE t55_tv', 'CREATE TRIGGER tr BEFORE INSERT ON settings FOR EACH ROW SET NEW.svalue = 1',
            'CREATE TEMPORARY TABLE tmp1 (id INT)', 'CREATE OR REPLACE TABLE settings (id INT)', 'CREATE VIEW v1 AS SELECT 1'] as $st) {
    $e = assert_throws(fn() => tv_migrate($pdo, [$st]), $st);
    assert_eq('schema.sql: only CREATE TABLE is allowed', $e->getMessage(), $st);
  }
  assert_eq([], tv_root()->query("SELECT user FROM mysql.user WHERE user = 'x5'")->fetchAll(), 'no user made');
  assert_true(!in_array('t55_tv', tv_prov()->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), true), 'no database made');
  tv_migrate($pdo, ['CREATE TABLE extra_t (id INT)']);
  tv_migrate($pdo, ['CREATE TABLE extra_t (id INT)']);
  assert_true(in_array('extra_t', tv_tables($pdo), true), 'CREATE TABLE still runs, idempotent');
}

// The runner refuses (before any drop) unless it is on the harness's own 127.0.0.1 server with the scratch dir.
function test_runner_refuses_other_db_host(): void {
  tv_provision(5, TV_OWNER);
  foreach ([['TV_DB_HOST' => 'thesunny-tv-db'], ['TV_DB_HOST' => false], ['TV_DB_HOST' => 'localhost'], ['TV_TEST_SCRATCH' => false]] as $env) {
    $r = tv_php(__DIR__ . '/run.php', $env, ['no_such_test']);
    assert_eq(2, $r['code'], 'refused: ' . json_encode($env) . ' ' . $r['out']);
    assert_true(strpos($r['err'], 'Run through tests/tv/run.sh') !== false, 'says why');
  }
  assert_eq('Asha Rao', tv_pdo(5)->query('SELECT name FROM users')->fetchColumn(), 'nothing dropped');
}
