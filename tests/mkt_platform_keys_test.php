<?php
// Platform keys and knobs: member workspaces read provider keys and app credentials from workspace 0 (M5 Task 1).

function mpk_setup(): string {
  $d = sys_get_temp_dir() . '/ts-mpk-' . bin2hex(random_bytes(6)); mkdir($d);
  putenv("TS_MKT_DB=$d/owner.sqlite"); putenv("TS_MKT_WS_DIR=$d/ws");
  unset($GLOBALS['TS_MKT_PDO'], $GLOBALS['TS_MKT_PDO0'], $GLOBALS['TS_MKT_WS']); mkt_ws_use(0);
  return $d;
}
function mpk_done(string $d): void {
  unset($GLOBALS['TS_MKT_PDO'], $GLOBALS['TS_MKT_PDO0']); putenv('TS_MKT_DB=:memory:'); putenv('TS_MKT_WS_DIR'); mkt_ws_use(0);
  try { if (is_dir($d)) rm_tree($d); } catch (Throwable $e) {} // Windows keeps the read-only ws0 handle open; temp dir is left behind
}

function test_platform_keys_pf_reads_ws0_for_member() {
  $d = mpk_setup();
  try {
    mkt_setting_set('text_provider', 'gemini'); mkt_secret_set('anthropic_key', 'k-test-1');
    mkt_ws_use(5);
    assert_eq('gemini', mkt_pf('text_provider'));
    assert_eq('k-test-1', mkt_platform_secret('anthropic_key'));
    assert_true(mkt_platform_secret_isset('anthropic_key'));
    assert_eq(null, mkt_setting('text_provider'));
    assert_eq('dflt', mkt_pf('nope', 'dflt'));
    assert_eq('', mkt_platform_secret('nope')); assert_true(!mkt_platform_secret_isset('nope'));
  } finally { mpk_done($d); }
}
function test_platform_keys_pf_owner_unchanged() {
  mkt_ws_use(0);
  mkt_setting_set('text_provider', 'gemini'); mkt_secret_set('openai_key', 'k-own');
  assert_eq(mkt_setting('text_provider'), mkt_pf('text_provider'));
  assert_eq('dflt', mkt_pf('nope', 'dflt'));
  assert_eq('k-own', mkt_platform_secret('openai_key')); assert_eq(mkt_secret_get('openai_key'), mkt_platform_secret('openai_key'));
  assert_true(mkt_platform_secret_isset('openai_key')); assert_true(!mkt_platform_secret_isset('nope'));
  assert_eq(mkt_key(), mkt_key_for(0));
}
function test_platform_keys_member_secret_not_platform() {
  $d = mpk_setup();
  try {
    mkt_ws_use(5); mkt_secret_set('anthropic_key', 'member-own');
    assert_eq('member-own', mkt_secret_get('anthropic_key'));
    assert_eq('', mkt_platform_secret('anthropic_key')); assert_true(!mkt_platform_secret_isset('anthropic_key'));
    assert_true(mkt_key_for(5) !== mkt_key_for(0));
  } finally { mpk_done($d); }
}
function test_platform_keys_platform_secret_bad_value_throws() {
  $d = mpk_setup();
  try {
    mkt_setting_set('secret:bad', 'not-base64!!'); mkt_ws_use(5);
    $threw = false; try { mkt_platform_secret('bad'); } catch (RuntimeException $e) { $threw = true; }
    assert_true($threw, 'bad secret value must throw');
  } finally { mpk_done($d); }
}
// Reader function names used on a key, e.g. mkt_pf('graph_version', ...) -> mkt_pf.
function mpk_readers(string $file, string $key): array {
  preg_match_all('/\b(mkt_[a-z_]+)\(\s*\'' . preg_quote($key, '/') . '\'/', (string)file_get_contents(__DIR__ . '/../' . $file), $m);
  return $m[1];
}
function test_platform_keys_worker_reads_platform_only() {
  $p = (string)file_get_contents(__DIR__ . '/../worker/lib/providers.php');
  foreach (['mkt_setting(', 'mkt_secret_get(', 'mkt_secret_isset('] as $f) assert_true(!str_contains($p, $f), "providers.php still calls $f");
  $keys = ['google_client_id' => 'mkt_pf', 'google_client_secret' => 'mkt_platform_secret', 'meta_app_id' => 'mkt_pf', 'meta_app_secret' => 'mkt_platform_secret',
    'graph_version' => 'mkt_pf', 'ig_poll_secs' => 'mkt_pf', 'ig_poll_max' => 'mkt_pf'];
  $files = ['worker/lib/pub_meta.php', 'worker/lib/pub_youtube.php', 'worker/lib/social_import.php', 'api/lib/mkt_connect.php'];
  $seen = [];
  foreach ($keys as $k => $reader) foreach ($files as $f) foreach (mpk_readers($f, $k) as $fn) {
    $ok = $fn === $reader || ($reader === 'mkt_platform_secret' && $fn === 'mkt_platform_secret_isset');
    assert_true($ok, "$f reads $k with $fn"); $seen[$k] = true;
  }
  foreach (array_keys($keys) as $k) assert_true(!empty($seen[$k]), "no read of $k found");
}
function test_platform_keys_oauth_creds_member() {
  $d = mpk_setup();
  try {
    mkt_setting_set('google_client_id', 'gid-1'); mkt_secret_set('google_client_secret', 'gsec-1');
    mkt_setting_set('meta_app_id', 'mid-1'); mkt_secret_set('meta_app_secret', 'msec-1'); mkt_setting_set('graph_version', 'v25.0');
    mkt_ws_use(5);
    assert_eq(['id' => 'gid-1', 'secret' => 'gsec-1'], mkt_oauth_creds('google'));
    assert_eq(['id' => 'mid-1', 'secret' => 'msec-1'], mkt_oauth_creds('meta'));
    assert_eq('v25.0', mkt_graph_version());
  } finally { mpk_done($d); }
}
