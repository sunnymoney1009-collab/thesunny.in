<?php
// PHP 8.3 (the server) PDO::inTransaction() does not see a transaction begun with exec('BEGIN ...'); 8.5 (local) does.
// Db83 acts like 8.3 so these tests pin the server behaviour on any PHP.
class Db83 extends PDO { public function inTransaction(): bool { return false; } }

function test_db_begin_immediate_joins_an_open_transaction_on_php83() {
  $db = new Db83('sqlite::memory:');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec('CREATE TABLE t (x INTEGER)');
  assert_true(db_begin_immediate($db) === true, 'first call begins');
  assert_true(db_begin_immediate($db) === false, 'second call joins the open transaction');
  $db->exec('INSERT INTO t VALUES (1)');
  $db->exec('COMMIT');
  assert_true(db_begin_immediate($db) === true, 'after COMMIT a new one begins');
  db_rollback_quiet($db);
  db_rollback_quiet($db); // nothing open: no error
  assert_eq(1, (int)$db->query('SELECT COUNT(*) FROM t')->fetchColumn());
}

function test_tx_helpers_do_not_rely_on_inTransaction_for_exec_begun_transactions() {
  $src = file_get_contents(__DIR__ . '/../api/lib/mkt_credits.php');
  assert_true(str_contains($src, 'db_begin_immediate(db())'), 'mkt_credit_tx uses db_begin_immediate');
  foreach (['mkt_act.php', 'mkt_publish.php'] as $f)
    assert_true(!str_contains(file_get_contents(__DIR__ . '/../api/lib/' . $f), "if (\$db->inTransaction()) \$db->exec('ROLLBACK')"), "$f rolls back without inTransaction()");
}
