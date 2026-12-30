<?php
function test_project_row_seeded_hidden() {
  $p = db()->query("SELECT kind, host, published, trial_eligible FROM projects WHERE slug = 'marketing-agent'")->fetch();
  assert_eq(['kind' => 'saas', 'host' => 'thesunny.in', 'published' => 0, 'trial_eligible' => 1], array_map(fn($v) => is_numeric($v) ? (int)$v : $v, $p));
}
function test_ws_create_limit_one() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co');
  try { mkt_ws_create($a['id'], 'A2'); throw new Exception('no limit'); } catch (DomainException $e) { assert_eq('limit', $e->getMessage()); }
}
function test_member_guard_other_users_ws_404() {
  $a = mkt_test_member('a@x.in'); $wa = mkt_ws_create($a['id'], 'A Co');
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B Co');
  $_GET['ws'] = (string)$wa;
  [$code, $body] = mkt_capture(fn() => mkt_member_guard(false));
  assert_eq(404, $code); assert_eq('Workspace not found.', $body['msg']);
}
function test_member_guard_deleted_ws_404() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A Co');
  db()->prepare("UPDATE mkt_workspaces SET status = 'deleted', deleted_at = ? WHERE id = ?")->execute([now(), $w]);
  $_GET['ws'] = (string)$w;
  assert_eq(404, mkt_capture(fn() => mkt_member_guard(false))[0]);
}
function test_member_guard_no_ws_needs_onboarding() {
  mkt_test_member('a@x.in');
  [$code, $body] = mkt_capture(fn() => mkt_member_guard(false));
  assert_eq(409, $code); assert_eq('onboarding', $body['need']);
}
function test_member_guard_selects_own_ws_and_isolates() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A Co');
  $g = mkt_member_guard(false); assert_eq($w, $g['ws']); assert_eq($w, mkt_ws_current());
  mkt_setting_set('brand_name', 'A Co'); mkt_ws_use(0); assert_eq(null, mkt_setting('brand_name'));
}
function test_member_guard_post_needs_csrf() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co'); unset($GLOBALS['TS_HEADERS_IN']['X-CSRF']);
  assert_eq(403, mkt_capture(fn() => mkt_member_guard(true))[0]);
}
function test_member_guard_expired_is_read_only() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co');
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  $GLOBALS['TS_HEADERS_IN']['X-CSRF'] = $a['csrf'];
  $route = mkt_member_route(fn() => ['ok' => true], true);
  [$code, $body] = mkt_capture($route);
  assert_eq(403, $code); assert_eq('Your workspace is read-only. Renew your plan to continue.', $body['msg']);
}
function test_owner_routes_select_ws0() {
  unset($GLOBALS['TS_MKT_WS']);
  $r = routes()['GET /api/mkt/act'];
  $_GET['t'] = 'nope'; mkt_capture($r);
  assert_eq(0, mkt_ws_current());
}

// Runs a member route like the dispatcher does: body set, CSRF header already on the session; returns result plus _status.
function mkt_mcall(string $route, array $body = []): array {
  $GLOBALS['TS_BODY'] = $body;
  [$code, $data] = mkt_capture(routes()[$route]);
  return $data + ['_status' => $code];
}
function test_onboard_website_normalise() {
  assert_eq('https://abc.com/', mkt_norm_website('ABC.com/about?x=1#y'));
  assert_eq('http://abc.co.in/', mkt_norm_website(' http://abc.co.in. '));
  foreach (['ftp://abc.com', 'https://127.0.0.1', 'http://[::1]/', 'https://localhost', 'intranet', '', str_repeat('a', 200) . '.com'] as $bad)
    assert_eq(null, mkt_norm_website($bad), $bad);
}
function test_onboard_creates_ws_with_settings() {
  $a = mkt_test_member('a@x.in');
  $r = mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'ABC Technologies', 'category' => 'Software & IT', 'country' => 'India', 'website_url' => 'abc.com']);
  assert_true($r['ok']); mkt_ws_use($r['ws']);
  assert_eq('ABC Technologies', mkt_setting('brand_name')); assert_eq('https://abc.com/', mkt_setting('website_url'));
  assert_eq('Software & IT', mkt_setting('business_category')); assert_eq('India', mkt_setting('country'));
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'onboard'")->fetchColumn());
  assert_eq(1, (int)db()->query("SELECT COUNT(*) FROM audit_log WHERE action = 'mkt-ws-create' AND target = 'w" . $r['ws'] . "'")->fetchColumn());
  mkt_ws_use(0); assert_eq(null, mkt_setting('brand_name'));
}
function test_onboard_validation_and_limit() {
  mkt_test_member('a@x.in');
  assert_eq('Please choose a business category.', mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Spam', 'country' => 'India', 'website_url' => 'abc.com'])['msg']);
  assert_eq('Business name must be 2 to 80 characters.', mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'A', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'])['msg']);
  assert_eq('Please enter your country.', mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'In1', 'website_url' => 'abc.com'])['msg']);
  assert_eq('Please enter a valid website address, like https://example.com.', mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'localhost'])['msg']);
  assert_true(mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'])['ok']);
  assert_eq('You already have a workspace.', mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB2', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abd.com'])['msg']);
}
function test_onboard_rate_limited() {
  $a = mkt_test_member('a@x.in');
  for ($i = 0; $i < 5; $i++) rate_hit('mkt-onboard:' . $a['id']);
  assert_eq(429, mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'])['_status']);
}
function test_member_overview_only_own_counts() {
  $a = mkt_test_member('a@x.in'); $wa = mkt_ws_create($a['id'], 'A'); mkt_ws_use($wa);
  mkt_db()->exec("INSERT INTO campaigns (name, created_at) VALUES ('a1', 1)");
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B');
  $o = mkt_mcall('GET /api/mkt/my/overview');
  assert_eq('B', $o['ws']['name']); assert_eq(0, $o['campaigns']);
  assert_eq(['meta' => false, 'google' => false], $o['connections']); assert_eq(false, $o['read_only']); assert_eq(100, $o['credits']);
}
function test_member_workspaces_lists_only_own() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A');
  $r = mkt_mcall('GET /api/mkt/my/workspaces'); assert_eq('A', $r['workspaces'][0]['name']); assert_eq(1, $r['max']); assert_eq('trial', $r['access']['state']);
  mkt_test_member('b@x.in');
  assert_eq([], mkt_mcall('GET /api/mkt/my/workspaces')['workspaces']);
}
function test_member_routes_all_need_login() {
  $paths = [];
  foreach (array_keys(mkt_member_get_routes()) as $p) $paths[] = "GET $p";
  foreach (array_keys(mkt_member_post_routes()) as $p) $paths[] = "POST $p";
  assert_true(count($paths) >= 3);
  $GLOBALS['TS_COOKIE_IN'] = []; $GLOBALS['TS_HEADERS_IN'] = [];
  foreach ($paths as $p) assert_eq(401, mkt_capture(routes()[$p])[0], $p);
}
function test_member_guard_array_ws_404() {
  $a = mkt_test_member('a@x.in'); mkt_ws_create($a['id'], 'A Co');
  $_GET['ws'] = ['1'];
  assert_eq(404, mkt_capture(fn() => mkt_member_guard(false))[0]);
}
function test_member_ws_create_trims_name() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], "  A Co \n");
  assert_eq('A Co', mkt_ws_list($a['id'])[0]['name']);
  assert_true(!db()->inTransaction());
}

// ---- final-review fixes ----
function mkt_unpublish(): void { db()->exec("UPDATE projects SET published = 0 WHERE slug = 'marketing-agent'"); }
function test_unpublished_project_gated_for_members() {
  mkt_test_member('a@x.in'); mkt_unpublish();
  $r = mkt_mcall('GET /api/mkt/my/workspaces');
  assert_eq(403, $r['_status']); assert_eq('AI Marketing Agent is not available yet.', $r['msg']);
  $r = mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com']);
  assert_eq(403, $r['_status']); assert_eq('AI Marketing Agent is not available yet.', $r['msg']);
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_workspaces')->fetchColumn());
}
function test_unpublished_project_beta_email_passes() {
  mkt_test_member('Beta@x.in'); mkt_unpublish();
  setting_set('mkt_beta_emails', ' other@x.in , BETA@X.IN ');
  assert_eq(200, mkt_mcall('GET /api/mkt/my/workspaces')['_status']);
  assert_true(mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'])['ok']);
}
function test_published_project_needs_no_beta_email() {
  mkt_test_member('a@x.in'); setting_set('mkt_beta_emails', 'z@x.in');
  assert_eq(200, mkt_mcall('GET /api/mkt/my/workspaces')['_status']);
}
function test_ws_ids_never_reused() {
  $a = mkt_test_member('a@x.in'); $w = mkt_ws_create($a['id'], 'A');
  db()->prepare('DELETE FROM mkt_workspaces WHERE id = ?')->execute([$w]);
  $b = mkt_test_member('b@x.in');
  assert_true(mkt_ws_create($b['id'], 'B') > $w);
}
function test_ws_create_refuses_existing_file() {
  $a = mkt_test_member('a@x.in');
  $dir = mkt_ws_dir(); @mkdir($dir, 0777, true);
  $next = (int)db()->query('SELECT COALESCE(MAX(seq),0) FROM sqlite_sequence WHERE name = \'mkt_workspaces\'')->fetchColumn() + 1;
  file_put_contents("$dir/w$next.sqlite", 'x');
  try { mkt_ws_create($a['id'], 'A'); throw new Exception('no throw'); }
  catch (RuntimeException $e) { assert_eq('workspace file already exists', $e->getMessage()); }
  assert_eq(0, (int)db()->query('SELECT COUNT(*) FROM mkt_workspaces')->fetchColumn());
  assert_true(!db()->inTransaction());
  @unlink("$dir/w$next.sqlite");
}
function test_onboard_failure_marks_row_deleted_and_allows_retry() {
  $a = mkt_test_member('a@x.in');
  $dir = mkt_ws_dir(); $bak = $dir . '.bak';
  if (is_dir($dir)) rename($dir, $bak);
  file_put_contents($dir, 'not a folder');
  $body = ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com'];
  $threw = false;
  try { mkt_mcall('POST /api/mkt/my/onboard', $body); } catch (Throwable $e) { $threw = true; }
  unlink($dir); if (is_dir($bak)) rename($bak, $dir);
  assert_true($threw);
  assert_eq([], mkt_ws_list($a['id']));
  $row = db()->query('SELECT status, deleted_at FROM mkt_workspaces')->fetch();
  assert_eq('deleted', $row['status']); assert_true((int)$row['deleted_at'] > 0);
  assert_true(!db()->inTransaction());
  assert_true(mkt_mcall('POST /api/mkt/my/onboard', $body)['ok']);
  mkt_ws_use(0);
}
function test_onboard_expired_without_workspace_message() {
  $a = mkt_test_member('a@x.in');
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  $r = mkt_mcall('POST /api/mkt/my/onboard', ['business_name' => 'AB', 'category' => 'Retail', 'country' => 'India', 'website_url' => 'abc.com']);
  assert_eq(403, $r['_status']); assert_eq('Please renew your plan to set up a workspace.', $r['msg']);
}

// ---- M6 task 2: member deletes own workspace; admin-viewed notice ----
function mkt_wsdel_setup(string $email = 'a@x.in', string $name = 'A Co'): array {
  $a = mkt_test_member($email); $w = mkt_ws_create($a['id'], $name); unset($_GET['ws']);
  return [$a, $w];
}
function test_member_ws_delete_needs_exact_name() {
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B Co');
  [$a, $w] = mkt_wsdel_setup();
  foreach (['a co', '', 'B Co'] as $bad) {
    $r = mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => $bad]);
    assert_eq(422, $r['_status']); assert_eq('Type your workspace name exactly to delete it.', $r['msg']);
  }
  assert_eq(422, mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => ['A Co']])['_status']);
  assert_eq(1, count(mkt_ws_list($a['id'])));
  $r = mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => '  A Co  ']);
  assert_eq(200, $r['_status']); assert_eq(true, $r['ok']);
  $st = db()->prepare('SELECT status FROM mkt_workspaces WHERE id = ?'); $st->execute([$w]); assert_eq('deleted', $st->fetchColumn());
  $GLOBALS['TS_BODY'] = [];
  [$c, $d] = mkt_capture(routes()['GET /api/mkt/my/workspaces']);
  assert_eq(200, $c); assert_eq([], $d['workspaces']);
  $n = db()->prepare("SELECT COUNT(*) FROM audit_log WHERE actor = ? AND target LIKE ?"); $n->execute(['user:' . $a['id'], "w$w%"]);
  assert_true((int)$n->fetchColumn() >= 1);
}
function test_member_ws_delete_read_only_allowed() {
  [$a, $w] = mkt_wsdel_setup();
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $a['id']]);
  assert_eq(true, mkt_member_read_only($a['id'], $w));
  $r = mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => 'A Co']);
  assert_eq(200, $r['_status']); assert_eq(true, $r['ok']);
}
function test_member_ws_delete_csrf() {
  [$a, $w] = mkt_wsdel_setup(); unset($GLOBALS['TS_HEADERS_IN']['X-CSRF']);
  assert_eq(403, mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => 'A Co'])['_status']);
  assert_eq(1, count(mkt_ws_list($a['id'])));
}
function test_member_ws_delete_rate() {
  [$a, $w] = mkt_wsdel_setup();
  for ($i = 0; $i < 5; $i++) assert_eq(422, mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => 'nope'])['_status']);
  assert_eq(429, mkt_mcall('POST /api/mkt/my/workspace-delete', ['confirm' => 'A Co'])['_status']);
  assert_eq(1, count(mkt_ws_list($a['id'])));
}
function test_overview_admin_viewed_at() {
  [$a, $w] = mkt_wsdel_setup();
  $GLOBALS['TS_BODY'] = [];
  $ov = fn() => mkt_capture(routes()['GET /api/mkt/my/overview'])[1];
  $r = $ov(); assert_eq(true, array_key_exists('admin_viewed_at', $r)); assert_eq(null, $r['admin_viewed_at']);
  audit('admin:1', 'mkt-content-view', 'w' . ($w + 10) . ': other workspace');
  audit('admin:1', 'mkt-content-view', 'w' . ($w * 10 + 1) . ': prefix lookalike');
  audit('admin:1', 'mkt-content-view', "w{$w}1: same prefix");
  assert_eq(null, $ov()['admin_viewed_at']);
  audit('admin:1', 'mkt-content-view', "w$w: support ticket 12");
  $at = (int)db()->query("SELECT at FROM audit_log WHERE target = 'w$w: support ticket 12'")->fetchColumn();
  assert_eq($at, $ov()['admin_viewed_at']);
}
