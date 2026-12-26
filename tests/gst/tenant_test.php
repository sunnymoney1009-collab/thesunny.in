<?php
// Per-tenant MariaDB database + user, idempotent provisioning, isolation, demo config untouched.

const OWNER = ['email' => 'asha@example.com', 'name' => 'Asha Verma', 'mobile' => '9000000042'];

function test_names_and_password_stable() {
  assert_eq(['db' => 't7_gst', 'user' => 'u7_gst'], tenant_names(7));
  assert_eq(['db' => 't123456789_gst', 'user' => 'u123456789_gst'], tenant_names(123456789));
  assert_throws(fn() => tenant_names(0), 'id 0');
  assert_throws(fn() => tenant_names(-3), 'negative id');
  assert_throws(fn() => tenant_names(1234567890), 'id longer than 9 digits');
  $p = tenant_password('t7_gst');
  assert_true((bool)preg_match('/^[0-9a-f]{32}$/', $p), 'password is 32 hex chars');
  assert_eq($p, tenant_password('t7_gst'), 'same db -> same password');
  assert_true($p !== tenant_password('t8_gst'), 'other db -> other password');
  $key = trim(file_get_contents(getenv('GST_SECRETS_DIR') . '/gst-master.key'));
  assert_eq(substr(hash_hmac('sha256', 't7_gst', $key), 0, 32), $p, 'Ruling P3 HMAC');
  assert_throws(fn() => tenant_password('t7_gst`; DROP DATABASE x; --'), 'bad db name');
  assert_throws(fn() => tenant_password('gstbill_demo'), 'non-tenant db name');
}

function test_provision_creates_db_user_schema_owner_company() {
  tenant_provision(3, OWNER);
  $pdo = tenant_pdo(3);
  assert_eq('t3_gst', $pdo->query('SELECT DATABASE()')->fetchColumn());
  assert_eq('u3_gst', explode('@', (string)$pdo->query('SELECT CURRENT_USER()')->fetchColumn())[0]);
  $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
  foreach (['users', 'settings', 'companies', 'company_settings', 'docs', 'items', 'parties', 'login_log'] as $t) assert_true(in_array($t, $tables, true), "table $t");
  assert_eq('24', $pdo->query("SELECT v FROM settings WHERE k = 'db_version'")->fetchColumn(), 'migrated to latest');
  $u = $pdo->query('SELECT * FROM users')->fetchAll(PDO::FETCH_ASSOC);
  assert_eq(1, count($u));
  assert_eq('asha@example.com', $u[0]['email']);
  assert_eq('Asha Verma', $u[0]['name']);
  assert_eq('9000000042', $u[0]['phone']);
  assert_eq('admin', $u[0]['role']);
  assert_true(!password_verify('', $u[0]['password_hash']) && strlen($u[0]['password_hash']) > 20, 'unusable password hash');
  $c = $pdo->query('SELECT * FROM companies')->fetchAll(PDO::FETCH_ASSOC);
  assert_eq(1, count($c));
  assert_eq("Asha Verma's business", $c[0]['name']);
  assert_eq((int)$u[0]['id'], (int)$c[0]['owner_user_id']);
  assert_eq((int)$c[0]['id'], (int)$u[0]['company_id'], 'owner works in the company');
  $s = $pdo->query("SELECT k, v FROM company_settings WHERE company_id = {$c[0]['id']}")->fetchAll(PDO::FETCH_KEY_PAIR);
  assert_eq("Asha Verma's business", $s['company_name']);
  assert_eq('asha@example.com', $s['email']);
  assert_eq('9000000042', $s['phone']);
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM user_companies')->fetchColumn());
  assert_true(!isset($GLOBALS['GST_TENANT_PDO']), 'override removed after provisioning');
}

function test_provision_twice_is_idempotent() {
  tenant_provision(4, OWNER);
  tenant_provision(4, OWNER);
  $pdo = tenant_pdo(4);
  assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(), 'one admin');
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'one user');
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn(), 'one company');
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM user_companies')->fetchColumn());
}

function test_provision_resumes_after_partial() {
  // a first attempt that died right after CREATE DATABASE (no user, no tables)
  gst_prov()->exec('CREATE DATABASE `t5_gst`');
  tenant_provision(5, OWNER);
  $pdo = tenant_pdo(5);
  assert_eq('24', $pdo->query("SELECT v FROM settings WHERE k = 'db_version'")->fetchColumn());
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn());
  // a second attempt that died after the tables (user + schema, no owner yet)
  $pdo->exec('DELETE FROM user_companies'); $pdo->exec('DELETE FROM companies'); $pdo->exec('DELETE FROM company_settings'); $pdo->exec('DELETE FROM users');
  tenant_provision(5, OWNER);
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn());
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn());
}

function test_tenant_user_cannot_use_other_tenant_db() {
  tenant_provision(1, OWNER);
  tenant_provision(2, ['email' => 'ravi@example.com', 'name' => 'Ravi', 'mobile' => '']);
  $cfg = $GLOBALS['CONFIG'];
  $u1 = new PDO("mysql:host={$cfg['db_host']};port={$cfg['db_port']};charset=utf8mb4", 'u1_gst', tenant_password('t1_gst'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $u1->exec('USE t1_gst');
  assert_eq(1, (int)$u1->query('SELECT COUNT(*) FROM users')->fetchColumn(), 'own db works');
  assert_throws(fn() => $u1->exec('USE t2_gst'), 'u1_gst USE t2_gst');
  assert_throws(fn() => $u1->query('SELECT email FROM t2_gst.users'), 'u1_gst reads t2_gst.users');
  assert_throws(fn() => $u1->exec('CREATE DATABASE t9_gst'), 'u1_gst creates another tenant db');
  assert_throws(fn() => $u1->exec('CREATE DATABASE t1xgst'), 'grant is literal: `_` is not a wildcard');
  // the other tenant's password does not open this tenant's user
  assert_throws(fn() => new PDO("mysql:host={$cfg['db_host']};port={$cfg['db_port']}", 'u1_gst', tenant_password('t2_gst')), 'u1_gst with t2 password');
  assert_throws(fn() => new PDO("mysql:host={$cfg['db_host']};port={$cfg['db_port']};dbname=t2_gst", 'u1_gst', tenant_password('t1_gst')), 'u1_gst connect to t2_gst');
}

function test_db_follows_session_tenant_without_cross_cache() {
  tenant_provision(1, OWNER);
  tenant_provision(2, ['email' => 'ravi@example.com', 'name' => 'Ravi', 'mobile' => '']);
  assert_eq('asha@example.com', as_tenant(1, fn() => val('SELECT email FROM users')));
  assert_eq('ravi@example.com', as_tenant(2, fn() => val('SELECT email FROM users')), 'tenant 2 does not get the cached tenant 1 PDO');
  assert_eq('u1_gst', as_tenant(1, fn() => explode('@', (string)val('SELECT CURRENT_USER()'))[0]));
  assert_eq('Ravi\'s business', as_tenant(2, fn() => setting('company_name', '') ?: val('SELECT name FROM companies')));
  assert_throws(fn() => db(), 'no tenant in session -> no database');
  $_SESSION['tenant_id'] = '0'; assert_throws(fn() => db(), 'tenant id 0'); unset($_SESSION['tenant_id']);
}

function test_demo_config_unchanged_without_env() {
  $expected = [
    'db_host' => 'thesunny-bill-db',
    'db_name' => 'gstbill_demo',
    'db_user' => 'gstbill_demo',
    'db_pass' => trim((string)@file_get_contents('/run/secrets/bill-db.pass')),
    'debug' => false,
    'demo' => true,
    'demo_email' => 'demo@thesunny.in',
    'demo_pass' => 'Demo@2026',
  ];
  putenv('GST_MODE');
  try {
    assert_eq($expected, require GST_APP . '/config.php', 'GST_MODE unset');
    putenv('GST_MODE=demo');
    assert_eq($expected, require GST_APP . '/config.php', 'GST_MODE=demo');
    putenv('GST_MODE=REAL');
    assert_eq($expected, require GST_APP . '/config.php', 'only exactly "real" switches');
  } finally { putenv('GST_MODE=real'); }
  $real = require GST_APP . '/config.php';
  assert_eq(['mode' => 'real', 'demo' => false, 'db_host' => '127.0.0.1', 'db_port' => (int)getenv('GST_DB_PORT'), 'secrets' => getenv('GST_SECRETS_DIR'),
    'central' => getenv('GST_CENTRAL_URL') ?: 'http://thesunny-web', 'central_host' => 'thesunny.in', 'slug' => 'gst-bill', 'debug' => false], $real);
}

// R5: provisioning holds GET_LOCK('prov_t<id>') for its whole run, so a double-click on Open cannot make the second
// provision fail; sequential runs under the lock still give one admin and one company, and the lock is released.
function test_provision_under_lock_twice_one_admin_company() {
  $other = gst_prov();
  assert_eq(1, (int)$other->query("SELECT GET_LOCK('prov_t5', 0)")->fetchColumn(), 'another tenant\'s lock is held');
  tenant_provision(4, OWNER);
  tenant_provision(4, OWNER);
  $pdo = tenant_pdo(4);
  assert_eq(1, (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn(), 'one admin');
  assert_eq(1, (int)$pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn(), 'one company');
  assert_eq(1, (int)$other->query("SELECT IS_FREE_LOCK('prov_t4')")->fetchColumn(), 'lock released after provisioning');
  // a failing run releases the lock too
  gst_prov()->exec('CREATE DATABASE `t6_gst`');
  gst_prov()->exec('CREATE TABLE `t6_gst`.users (id INT)');   // wrong table: the schema step fails
  assert_throws(fn() => tenant_provision(6, OWNER), 'broken schema');
  assert_eq(1, (int)$other->query("SELECT IS_FREE_LOCK('prov_t6')")->fetchColumn(), 'lock released after a failure');
  $other->query("SELECT RELEASE_LOCK('prov_t5')");
}
