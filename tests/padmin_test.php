<?php
function padm_login(array $slugs = ['hrms'], string $email = 'pa@mail.com'): int {
  login_as($email); $id = (int)user_by_email($email)['id'];
  call('user_set_role', $id, 'project_admin', $slugs);
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => call('me')['csrf']];
  return $id;
}
function padm_ticket(int $uid, ?string $slug, string $subj = 'Help'): int {
  db()->prepare("INSERT INTO tickets (user_id, project_slug, subject, status, created, updated) VALUES (?,?,?,'open',?,?)")->execute([$uid, $slug, $subj, now(), now()]);
  $id = (int)db()->lastInsertId();
  db()->prepare("INSERT INTO ticket_msgs (ticket_id, author, author_id, body, at) VALUES (?, 'user', ?, 'hello there', ?)")->execute([$id, $uid, now()]);
  return $id;
}
function padm_post(string $p, array $b = []): array { $GLOBALS['TS_BODY'] = $b; return call('route', 'POST', "/api/padmin/$p"); }
function padm_aud(): array { return db()->query('SELECT actor, action, target FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_NUM); }

function test_padmin_logged_out_401() { assert_eq(401, call('route', 'GET', '/api/padmin/me')['_status']); }
function test_customer_gets_403() {
  login_as(); $r = call('route', 'GET', '/api/padmin/me'); assert_eq(403, $r['_status']); assert_eq('Project admin access needed.', $r['msg']);
}
function test_padmin_without_projects_403() {
  login_as(); $id = (int)user_by_email('sunny@mail.com')['id']; db()->exec("UPDATE users SET role = 'project_admin' WHERE id = $id");
  assert_eq(403, call('route', 'GET', '/api/padmin/me')['_status']);
}
function test_blocked_padmin_403() {
  $id = padm_login(); db()->exec("UPDATE users SET blocked = 1 WHERE id = $id");
  assert_eq(403, call('route', 'GET', '/api/padmin/users')['_status']);
}
function test_padmin_role_revoked_takes_effect_at_once() {
  $id = padm_login(); assert_eq(true, call('route', 'GET', '/api/padmin/me')['ok']);
  call('user_set_role', $id, 'customer', []); assert_eq(403, call('route', 'GET', '/api/padmin/me')['_status']);
}
function test_padmin_me() {
  padm_login(['hrms', 'tview']); $r = call('route', 'GET', '/api/padmin/me');
  assert_eq(['hrms', 'tview'], $r['slugs']); assert_eq(32, strlen($r['csrf'])); assert_eq('Sunny', $r['name']);
}
function test_padmin_sees_only_own_project_users() {
  $a = mkuser(['email' => 'a@x.co']); $b = mkuser(['email' => 'b@x.co']); $c = mkuser(['email' => 'c@x.co']); $d = mkuser(['email' => 'd@x.co']);
  db()->exec("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends) VALUES ({$a['id']}, 'hrms', 'trial', 1, " . (now() + 999) . "), ({$a['id']}, 'tview', 'trial', 1, 2), ({$b['id']}, 'tview', 'trial', 1, 2)");
  db()->exec("INSERT INTO usage (user_id, project_slug, day, hits, last_at) VALUES ({$c['id']}, 'hrms', '2026-12-01', 1, 1)");
  padm_login(['hrms']);
  $r = call('route', 'GET', '/api/padmin/users'); $ids = array_column($r['users'], 'id'); sort($ids);
  assert_eq([(int)$a['id'], (int)$c['id']], $ids);
  $ua = array_values(array_filter($r['users'], fn($u) => $u['id'] === (int)$a['id']))[0];
  assert_eq(['hrms'], $ua['projects']); assert_eq(['hrms'], array_keys($ua['access']));
  assert_eq(['id', 'name', 'email', 'mobile', 'created_at', 'projects', 'access'], array_keys($ua));
  assert_true(!str_contains(json_encode($r), 'tview') && !str_contains(json_encode($r), 'pass_hash'));
}
function test_padmin_tickets_scoped() {
  $u = mkuser(['email' => 'cust@x.co']); $mine = padm_ticket((int)$u['id'], 'hrms'); $other = padm_ticket((int)$u['id'], 'tview'); $gen = padm_ticket((int)$u['id'], null);
  padm_login(['hrms']);
  assert_eq([$mine], array_column(call('route', 'GET', '/api/padmin/tickets')['tickets'], 'id'));
  $_GET['id'] = $mine; assert_eq(true, call('route', 'GET', '/api/padmin/ticket')['ok']);
  foreach ([$other, $gen] as $t) { $_GET['id'] = $t; assert_eq(404, call('route', 'GET', '/api/padmin/ticket')['_status']);
    assert_eq(false, padm_post('ticket-reply', ['id' => $t, 'body' => 'hi there'])['ok']);
    assert_eq(false, padm_post('ticket-status', ['id' => $t, 'status' => 'closed'])['ok']); }
  assert_eq(true, padm_post('ticket-reply', ['id' => $mine, 'body' => 'hi there'])['ok']);
  assert_eq('padmin', db()->query("SELECT author FROM ticket_msgs WHERE ticket_id = $mine ORDER BY id DESC LIMIT 1")->fetchColumn());
  assert_eq(true, padm_post('ticket-status', ['id' => $mine, 'status' => 'closed'])['ok']);
  assert_eq('open', db()->query("SELECT status FROM tickets WHERE id = $other")->fetchColumn());
  unset($_GET['id']);
}
function test_padmin_projects_only_own() {
  padm_login(['hrms']); assert_eq(['hrms'], array_column(call('route', 'GET', '/api/padmin/projects')['projects'], 'slug'));
}
function test_padmin_save_other_project_refused() {
  padm_login(['hrms']); $before = db()->query("SELECT title FROM projects WHERE slug = 'gst-bill'")->fetchColumn();
  $r = padm_post('project-save', base_in(['title' => 'Hacked']));
  assert_eq([false, 'Not your project.'], [$r['ok'], $r['msg']]);
  assert_eq($before, db()->query("SELECT title FROM projects WHERE slug = 'gst-bill'")->fetchColumn());
  assert_eq(false, padm_post('project-save', base_in(['slug' => 'brand-new', 'title' => 'New one']))['ok']);
}
function test_padmin_cannot_change_kind_hosts_flags() {
  padm_login(['gst-bill']); $old = db()->query("SELECT kind, host, app_host, published, trial_eligible, sort FROM projects WHERE slug = 'gst-bill'")->fetch(PDO::FETCH_ASSOC);
  $r = padm_post('project-save', base_in(['title' => 'New Title', 'blurb' => 'New blurb.', 'kind' => 'case', 'host' => 'evil.com', 'app_host' => 'x.evil.com', 'published' => 0, 'trial_eligible' => 0, 'sort' => 99]));
  assert_eq(true, $r['ok'], $r['msg'] ?? '');
  $new = db()->query("SELECT kind, host, app_host, published, trial_eligible, sort FROM projects WHERE slug = 'gst-bill'")->fetch(PDO::FETCH_ASSOC);
  assert_eq($old, $new);
  $t = db()->query("SELECT title, blurb FROM projects WHERE slug = 'gst-bill'")->fetch(PDO::FETCH_ASSOC);
  assert_eq(['New Title', 'New blurb.'], [$t['title'], $t['blurb']]);
}
function test_padmin_upload_other_project_refused() {
  padm_login(['hrms']);
  $_POST = ['slug' => 'gst-bill', 'role' => 'shot']; $r = padm_post('project-upload');
  assert_eq([false, 'Not your project.'], [$r['ok'], $r['msg']]);
  $_POST = ['slug' => 'hrms', 'role' => 'shot']; $r = padm_post('project-upload'); assert_eq('No image received.', $r['msg']);
  $_POST = [];
}
function test_padmin_image_delete_other_project_refused() {
  padm_login(['hrms']);
  $r = padm_post('project-image-delete', ['slug' => 'gst-bill', 'file' => 'gst-bill-abc.webp']); assert_eq([false, 'Not your project.'], [$r['ok'], $r['msg']]);
  assert_eq('Invalid image file.', padm_post('project-image-delete', ['slug' => 'hrms', 'file' => 'x'])['msg']);
}
function test_padmin_post_audited() {
  $id = padm_login(['hrms']); $u = mkuser(['email' => 'cust@x.co']); $t = padm_ticket((int)$u['id'], 'hrms');
  padm_post('ticket-reply', ['id' => $t, 'body' => 'hi there']); padm_post('ticket-status', ['id' => $t, 'status' => 'closed']);
  padm_post('project-save', base_in(['slug' => 'gst-bill'])); // refused: not audited
  padm_post('project-save', base_in(['slug' => 'hrms', 'host' => 'hrms.thesunny.in']));
  $a = "padmin:$id";
  assert_eq([[$a, 'ticket-reply', "id=$t"], [$a, 'ticket-status', "id=$t"], [$a, 'project-save', 'slug=hrms']], padm_aud());
}
function test_padmin_post_needs_csrf_and_login() {
  padm_login(['hrms']); $GLOBALS['TS_HEADERS_IN'] = [];
  assert_eq(403, padm_post('ticket-reply', ['id' => 1, 'body' => 'hi there'])['_status']); assert_eq(0, count(padm_aud()));
}
function test_every_padmin_post_route_is_in_the_audited_map() {
  $map = array_keys(padmin_post_routes()); $n = 0;
  foreach (array_keys(routes()) as $k) {
    if (strpos($k, 'POST /api/padmin/') !== 0) continue;
    $n++; assert_true(in_array(substr($k, 5), $map, true), "$k not in padmin_post_routes");
  }
  assert_eq(count($map), $n); assert_true($n >= 5);
}
function test_padmin_cannot_reach_admin_routes() {
  padm_login(['hrms']);
  foreach (['users', 'tickets', 'projects', 'audit', 'payments', 'settings'] as $p) assert_eq(401, call('route', 'GET', "/api/admin/$p")['_status'], $p);
  assert_eq(401, call('route', 'POST', '/api/admin/project-save')['_status']);
}
