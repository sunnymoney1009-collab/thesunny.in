<?php
function test_social_tables_exist() {
  $db = mkt_db();
  $db->exec("INSERT INTO publications (piece_id, version_id, campaign_id, target) VALUES (1,1,1,'ig_image')");
  $dup = false;
  try { $db->exec("INSERT INTO publications (piece_id, version_id, campaign_id, target) VALUES (1,1,1,'ig_image')"); }
  catch (PDOException $e) { $dup = stripos($e->getMessage(), 'UNIQUE') !== false; }
  assert_true($dup, 'duplicate (piece_id,target) must fail with UNIQUE');
  assert_eq('queued', $db->query('SELECT status FROM publications')->fetchColumn());
  assert_eq(0, (int)$db->query('SELECT tries FROM publications')->fetchColumn());
  $db->exec("INSERT INTO social_posts (platform, remote_id, kind, caption) VALUES ('fb','r1','photo','hi')");
  assert_eq(0.0, (float)$db->query('SELECT score FROM social_posts')->fetchColumn());
  $db->exec("INSERT INTO mydata_notes (title, body) VALUES ('t','b')");
  assert_eq(1, (int)$db->query('SELECT active FROM mydata_notes')->fetchColumn());
  $db->exec("INSERT INTO mydata_files (kind, name, path, bytes) VALUES ('pdf','a.pdf','/x',1)");
  assert_eq('none', $db->query('SELECT text_status FROM mydata_files')->fetchColumn());
  $bad = false;
  try { $db->exec("INSERT INTO mydata_files (kind, name, path, bytes) VALUES ('exe','a','/x',1)"); } catch (PDOException $e) { $bad = true; }
  assert_true($bad, 'mydata_files.kind CHECK');
  $db->exec("INSERT INTO campaigns (name) VALUES ('c')");
  $db->exec('UPDATE campaigns SET publish_summary_at = 5');
}
function test_http_fake_used_and_no_secret_in_errors() {
  $GLOBALS['MKT_HTTP_FAKE'] = fn($m, $u, $h, $b, $t) => ['status' => 500, 'headers' => [], 'body' => 'x', 'json' => null];
  assert_eq(500, mkt_http('GET', 'https://example.test/')['status']);
  unset($GLOBALS['MKT_HTTP_FAKE']);
  try { mkt_http('GET', 'http://127.0.0.1:9/?file_url=SECRET456', ['Authorization: Bearer SECRET123'], null, 3); throw new Exception('no throw'); }
  catch (RuntimeException $e) { assert_true(strpos($e->getMessage(), 'SECRET123') === false && strpos($e->getMessage(), 'SECRET456') === false, 'secret leaked: ' . $e->getMessage()); }
}
function test_http_parses_json_and_form_body() {
  $seen = null;
  $GLOBALS['MKT_HTTP_FAKE'] = function ($m, $u, $h, $b, $t) use (&$seen) { $seen = [$m, $u, $h, $b, $t]; return ['status' => 200, 'headers' => [], 'body' => '{"a":1}', 'json' => ['a' => 1]]; };
  assert_eq(['a' => 1], mkt_http('POST', 'https://x.test/', ['X: y'], ['k' => 'v'])['json']);
  assert_eq(['POST', 'https://x.test/', ['X: y'], ['k' => 'v'], 60], $seen);
}
function test_conn_store_roundtrip() {
  assert_eq(false, mkt_conn('meta')['connected']);
  mkt_secret_set('meta_page_token', 'EAAtoken'); mkt_secret_set('google_refresh_token', '1//g');
  mkt_conn_set('meta', ['page_id' => '1', 'ig_id' => '2'], 'Page X / @x');
  $c = mkt_conn('meta');
  assert_true($c['connected'] === true);
  assert_eq('Page X / @x', $c['label']); assert_eq(['page_id' => '1', 'ig_id' => '2'], $c['ids']);
  assert_true(strpos((string)mkt_setting('conn:meta'), 'EAAtoken') === false);
  mkt_conn_clear('meta');
  assert_true(mkt_conn('meta')['connected'] === false);
  assert_true(mkt_secret_isset('meta_page_token') === false);
  assert_true(mkt_secret_isset('google_refresh_token'), 'google untouched');
  mkt_conn_clear('google');
  assert_true(mkt_secret_isset('google_refresh_token') === false);
}
function test_conn_note_records_redacted_error() {
  $GLOBALS['TS_NOW'] = 777;
  mkt_conn_set('meta', ['page_id' => '1'], 'P');
  mkt_conn_note('meta', false, 'bad EAAsecret999 ' . str_repeat('z', 400));
  $c = mkt_conn('meta');
  assert_true(strpos($c['last_error'], 'EAAsecret999') === false); assert_true(strlen($c['last_error']) <= 300);
  assert_true($c['connected'] === true);
  mkt_conn_note('meta', true);
  $c = mkt_conn('meta');
  assert_eq(777, $c['last_ok']); assert_eq('', $c['last_error']);
}
function test_redact_masks_tokens() {
  $o = mkt_redact('x EAAabc123 y access_token=zzz&b=1 ya29.a-b 1//0g-x sk-abc AIzaXy-1');
  foreach (['EAAabc123', 'zzz', 'ya29.a-b', '1//0g-x', 'sk-abc', 'AIzaXy-1'] as $s) assert_true(strpos($o, $s) === false, "leaked $s");
  assert_true(strpos($o, '&b=1') !== false);
}
