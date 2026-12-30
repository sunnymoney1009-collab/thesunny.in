<?php
// Task 7 (M5): owner "Platform (all customers)" settings. Uses the mktadm_* helpers from mkt_admin_test.php (same runner process).
function test_mktplat_owner_platform_settings_save() {
  mktadm_setup(); admin_in();
  $ok = ['mkt_meta_review' => 'approved', 'mkt_google_review' => 'pending', 'mkt_yt_units_day' => 1000, 'mkt_yt_owner_share' => 0, 'mkt_meta_insight_scopes' => '1'];
  assert_eq(true, mktadm_post('/api/mkt/settings', $ok)['ok']);
  assert_eq(['approved', 'pending', '1000', '0', '1'], [mkt_setting('mkt_meta_review'), mkt_setting('mkt_google_review'), mkt_setting('mkt_yt_units_day'), mkt_setting('mkt_yt_owner_share'), mkt_setting('mkt_meta_insight_scopes')]);
  assert_eq(true, mktadm_post('/api/mkt/settings', ['mkt_yt_units_day' => '1000000', 'mkt_yt_owner_share' => '6', 'mkt_meta_insight_scopes' => '0'])['ok']);
  assert_eq(['1000000', '6', '0'], [mkt_setting('mkt_yt_units_day'), mkt_setting('mkt_yt_owner_share'), mkt_setting('mkt_meta_insight_scopes')]);
  foreach ([['mkt_meta_review', 'maybe'], ['mkt_google_review', ''], ['mkt_google_review', true], ['mkt_yt_units_day', 999], ['mkt_yt_units_day', 1000001], ['mkt_yt_units_day', 'many'],
            ['mkt_yt_owner_share', -1], ['mkt_yt_owner_share', 7], ['mkt_yt_owner_share', 2.5], ['mkt_meta_insight_scopes', '2'], ['mkt_meta_insight_scopes', 'yes']] as [$k, $v]) {
    $r = mktadm_post('/api/mkt/settings', [$k => $v]);
    assert_eq(false, $r['ok'], "$k=" . json_encode($v));
    assert_true(strpos((string)($r['msg'] ?? ''), $k) !== false, "message names $k");
  }
  assert_eq(['approved', 'pending', '1000000', '6', '0'], [mkt_setting('mkt_meta_review'), mkt_setting('mkt_google_review'), mkt_setting('mkt_yt_units_day'), mkt_setting('mkt_yt_owner_share'), mkt_setting('mkt_meta_insight_scopes')], 'bad input changes nothing');
}
function test_mktplat_owner_settings_get_includes_platform() {
  mktadm_setup(); admin_in();
  $s = mktadm_get('/api/mkt/settings')['settings'];
  assert_eq(['pending', 'pending', '10000', '3', '0'], [$s['mkt_meta_review'], $s['mkt_google_review'], $s['mkt_yt_units_day'], $s['mkt_yt_owner_share'], $s['mkt_meta_insight_scopes']]);
}
