<?php
function test_mkt_db_throws_without_workspace() {
  unset($GLOBALS['TS_MKT_WS'], $GLOBALS['TS_MKT_PDO']);
  try { mkt_db(); throw new Exception('no throw'); } catch (RuntimeException $e) { assert_eq('no marketing workspace selected', $e->getMessage()); }
}
function test_mkt_ws_zero_paths_unchanged() {
  mkt_ws_use(0);
  assert_eq(':memory:', mkt_ws_db_path());                      // TS_MKT_DB from helpers
  putenv('TS_MKT_MEDIA=/m'); putenv('TS_MKT_MYDATA=/d');
  assert_eq('/m', mkt_ws_media_root()); assert_eq('/d', mkt_ws_mydata_root());
  assert_eq(MKT_MEDIA_URL . 'abcdefgh12/x.png', mkt_media_url('abcdefgh12', 'x.png'));
  putenv('TS_MKT_MEDIA'); putenv('TS_MKT_MYDATA');
}
function test_mkt_ws_paths_switch_together() {
  mkt_ws_use(3);
  assert_eq(mkt_ws_dir() . '/w3.sqlite', mkt_ws_db_path());
  assert_true(is_dir(mkt_ws_dir()), 'ws dir created');
  putenv('TS_MKT_MEDIA=/m'); putenv('TS_MKT_MYDATA=/d');
  assert_eq('/m/w3', mkt_ws_media_root()); assert_eq('/d/w3', mkt_ws_mydata_root());
  assert_eq(MKT_MEDIA_URL . 'w3/abcdefgh12/x.png', mkt_media_url('abcdefgh12', 'x.png'));
  putenv('TS_MKT_MEDIA'); putenv('TS_MKT_MYDATA');
}
function test_mkt_ws_switch_resets_pdo() {
  mkt_ws_use(1); mkt_setting_set('brand_name', 'A');
  mkt_ws_use(2); assert_eq(null, mkt_setting('brand_name'));
  mkt_ws_use(1); assert_eq('A', mkt_setting('brand_name'));
}
function test_mkt_ws_key_differs_per_workspace() {
  mkt_ws_use(1); mkt_secret_set('meta_token', 'tok-A');
  $row = mkt_db()->query("SELECT value FROM settings WHERE key = 'secret:meta_token'")->fetchColumn();
  mkt_ws_use(2); mkt_setting_set('secret:meta_token', $row);
  try { mkt_secret_get('meta_token'); throw new Exception('decrypted with wrong key'); } catch (RuntimeException $e) {}
  mkt_ws_use(0); assert_eq('', mkt_secret_get('meta_token'));
}
function test_mkt_ws_use_rejects_negative() {
  try { mkt_ws_use(-1); throw new Exception('accepted -1'); } catch (InvalidArgumentException $e) {}
}
