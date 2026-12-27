<?php
function mkt_has_fts5(): bool {
  foreach (mkt_db()->query('PRAGMA compile_options')->fetchAll(PDO::FETCH_COLUMN) as $o) if (stripos($o, 'FTS5') !== false) return true;
  return false;
}
function test_mkt_schema_has_all_tables() {
  $have = mkt_db()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
  $want = ['mails', 'campaigns', 'versions', 'pieces', 'act_tokens', 'jobs', 'kb_pages', 'assets', 'ai_calls', 'settings', 'events'];
  if (mkt_has_fts5()) $want[] = 'kb_fts';
  foreach ($want as $t) assert_true(in_array($t, $have, true), "missing table $t");
  foreach ([['campaigns', 'media_key'], ['versions', 'message_id'], ['pieces', 'touched'], ['mails', 'kind'], ['mails', 'attachments_ignored']] as [$t, $c])
    assert_true(in_array($c, array_column(mkt_db()->query("PRAGMA table_info($t)")->fetchAll(), 'name'), true), "missing column $t.$c");
}
function test_mkt_mail_kind_check() {
  $ins = mkt_db()->prepare("INSERT INTO mails (message_id, kind) VALUES (?, ?)");
  $ins->execute(['<a@x>', 'command']);
  try { $ins->execute(['<b@x>', 'bogus']); throw new Exception('check not enforced'); } catch (PDOException $e) {}
}
function test_mkt_setting_roundtrip() {
  assert_eq('d', mkt_setting('nope', 'd'));
  mkt_setting_set('budget_inr_month', '3000'); mkt_setting_set('budget_inr_month', '4000');
  assert_eq('4000', mkt_setting('budget_inr_month'));
}
function test_mkt_secret_roundtrip_and_ciphertext() {
  assert_eq('', mkt_secret_get('anthropic_key'));
  assert_true(!mkt_secret_isset('anthropic_key'));
  mkt_secret_set('anthropic_key', 'sk-ant-123');
  assert_eq('sk-ant-123', mkt_secret_get('anthropic_key'));
  assert_true(mkt_secret_isset('anthropic_key'));
  $raw = mkt_db()->query("SELECT value FROM settings WHERE key = 'secret:anthropic_key'")->fetchColumn();
  assert_true($raw !== false && strpos($raw, 'sk-ant-123') === false, 'plaintext leaked');
  mkt_secret_set('anthropic_key', 'sk-ant-123');
  assert_true($raw !== mkt_db()->query("SELECT value FROM settings WHERE key = 'secret:anthropic_key'")->fetchColumn(), 'iv must be random');
}
function test_mkt_secret_missing_keyfile_throws() {
  putenv('TS_MKT_KEY=' . sys_get_temp_dir() . '/ts-no-such-key-' . bin2hex(random_bytes(4)));
  try { mkt_secret_set('x', 'y'); throw new Exception('no throw'); } catch (RuntimeException $e) {}
}
function test_mkt_secret_tampered_throws() {
  mkt_secret_set('k', 'v');
  $v = mkt_setting('secret:k'); $raw = base64_decode($v); $raw[strlen($raw) - 1] = $raw[strlen($raw) - 1] ^ "\x01";
  mkt_setting_set('secret:k', base64_encode($raw));
  try { mkt_secret_get('k'); throw new Exception('no throw'); } catch (RuntimeException $e) {}
}
function test_mkt_event_logged() {
  $GLOBALS['TS_NOW'] = 1000;
  mkt_event('mail', 'got command', 7); mkt_event('info', 'hello');
  $r = mkt_db()->query('SELECT * FROM events ORDER BY id')->fetchAll();
  assert_eq(2, count($r));
  assert_eq(7, (int)$r[0]['campaign_id']); assert_eq('mail', $r[0]['kind']); assert_eq('got command', $r[0]['text']); assert_eq(1000, (int)$r[0]['at']);
  assert_eq(null, $r[1]['campaign_id']);
}

function test_mkt_add_column_tolerates_a_racing_migration() {
  $db = mkt_db();
  // another process added the column after our PRAGMA check: the ALTER fails with "duplicate column" and is re-checked
  mkt_add_column($db, 'mails', 'text', "TEXT NOT NULL DEFAULT ''");
  mkt_add_column($db, 'pieces', 'extra_test_col', 'INTEGER');
  assert_true(in_array('extra_test_col', array_column($db->query('PRAGMA table_info(pieces)')->fetchAll(), 'name'), true), 'new column added');
  $threw = false;
  try { mkt_add_column($db, 'no_such_table', 'x', 'INTEGER'); } catch (PDOException $e) { $threw = true; }
  assert_true($threw, 'other errors still throw');
}
