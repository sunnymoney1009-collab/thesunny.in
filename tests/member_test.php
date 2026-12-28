<?php
function login_as(string $email = 'sunny@mail.com'): void {
  signed_up_verified($email); call('login', ['email' => $email, 'password' => 'secret123']);
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $GLOBALS['TS_COOKIE_OUT']['ts_sess']];
}
function test_me_logged_out_401() { assert_eq(401, call('me')['_status']); }
function test_me_shows_days_left() {
  $GLOBALS['TS_NOW'] = 1800000000; login_as(); $m = call('me');
  assert_eq('trial', $m['status']['state']); assert_eq(90, $m['status']['days_left']);
  assert_eq(5, count($m['projects'])); assert_eq(true, $m['projects'][0]['allowed']);
  assert_eq('bill.thesunny.in', $m['projects'][0]['host']); assert_true(strlen($m['csrf']) === 32, 'csrf');
  assert_eq(null, $m['plan']);
}
function test_me_expired_projects_locked() {
  login_as(); db()->exec('UPDATE users SET trial_ends = 1');
  $m = call('me'); assert_eq('expired', $m['status']['state']); assert_eq(false, $m['projects'][0]['allowed']);
}
function test_catalogue_has_no_excluded_projects() {
  $c = call('catalogue'); $all = json_encode($c);
  assert_true(!preg_match('/MarketLens|PDF|Samanvay/i', $all), 'excluded shown');
  assert_eq(['gst-bill', 'tally-web', 'hrms', 'endosmart-erp', 'tview', 'remote-portal', 'tally-backup', 'mail-migration'], array_column($c['projects'], 'slug'));
}
function test_plans_public_rupees() {
  db()->exec("UPDATE plans SET active = 0 WHERE name = 'Yearly'");
  $p = call('plans_public')['plans']; assert_eq(1, count($p)); assert_eq('Monthly', $p[0]['name']); assert_eq(499, $p[0]['price_rupees']);
  assert_eq(5, count($p[0]['projects']));
}
function test_route_unknown_404() { assert_eq(404, call('route', 'GET', '/api/nope')['_status']); }
function test_route_logout_needs_csrf() { login_as(); $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad']; assert_eq(403, call('route', 'POST', '/api/logout')['_status']); }
function test_route_get_on_post_only_405() { assert_eq(405, call('route', 'GET', '/api/login')['_status']); }
function test_me_hides_draft_saas_without_host() {
  login_as(); db()->exec("INSERT INTO projects (slug, title, kind, host, published, sort) VALUES ('draft-x', 'Draft X', 'saas', NULL, 0, 99)");
  $slugs = array_column(call('me')['projects'], 'slug');
  assert_true(!in_array('draft-x', $slugs, true), 'draft listed');
  assert_eq(5, count($slugs));
}
function test_me_has_open_url_for_marketing_agent() {
  db()->exec("UPDATE projects SET published = 1 WHERE slug = 'marketing-agent'");
  $u = mkt_test_member('a@x.in'); $m = me();
  $p = array_values(array_filter($m['projects'], fn($p) => $p['slug'] === 'marketing-agent'))[0];
  assert_eq('/marketing-agent/dashboard/', $p['open_url']);
}
