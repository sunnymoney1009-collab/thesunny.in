<?php
// Route table for /api/*. Handlers return arrays (sent as JSON) or call json_out themselves.
function routes(): array {
  $in = fn() => body();
  $admin = [];
  foreach (admin_post_routes() as $path => [$action, $fn]) $admin['POST ' . $path] = adm($action, $fn);
  foreach (padmin_post_routes() as $path => [$action, $fn]) $admin['POST ' . $path] = audited('padmin_guard', $action, $fn);
  foreach (mkt_post_routes() as $path => [$action, $fn]) $admin['POST ' . $path] = adm($action, function (...$a) use ($fn) { mkt_ws_use(0); return $fn(...$a); });
  foreach (mkt_get_routes() as $path => $fn) $admin['GET ' . $path] = function () use ($fn) { require_admin(); mkt_ws_use(0); return $fn(); };
  foreach (mkt_open_get_routes() as $path => $fn) $admin['GET ' . $path] = function () use ($fn) { mkt_ws_use(0); return $fn(); };
  foreach (mkt_open_post_routes() as $path => $fn) $admin['POST ' . $path] = function () use ($fn) { mkt_ws_use(0); return $fn(); };
  foreach (mkt_member_get_routes() as $path => $fn) $admin['GET ' . $path] = $fn;
  foreach (mkt_member_post_routes() as $path => $fn) $admin['POST ' . $path] = $fn;
  foreach (mkt_wsa_get_routes() as $path => $fn) $admin['GET ' . $path] = $fn;
  return $admin + [
    'POST /api/captcha'  => fn() => captcha_new(),
    'POST /api/signup'   => fn() => signup($in()),
    'POST /api/verify'   => fn() => verify_email((string)($in()['t'] ?? '')),
    'POST /api/otp/verify' => fn() => otp_verify($in()),
    'POST /api/otp/resend' => fn() => otp_resend($in()),
    'POST /api/login'    => fn() => login($in()),
    'POST /api/logout'   => function () { require_csrf(); return logout(); },
    'POST /api/forgot'   => fn() => forgot($in()),
    'POST /api/reset'    => fn() => reset_password($in()),
    'GET /api/me'        => fn() => me(),
    'POST /api/profile'  => function () use ($in) { $u = member_or_401(); require_csrf(); return profile_save($u, $in()); },
    'POST /api/password' => function () use ($in) { $u = member_or_401(); require_csrf(); return password_change($u, $in()); },
    'GET /api/sessions'  => fn() => ['ok' => true, 'sessions' => sessions_mine(member_or_401())],
    'POST /api/session-end' => function () use ($in) { $u = member_or_401(); require_csrf(); return session_end($u, (int)($in()['id'] ?? 0)); },
    'POST /api/sessions-end-others' => function () { $u = member_or_401(); require_csrf(); return sessions_end_others($u); },
    'GET /api/logins'    => fn() => ['ok' => true, 'logins' => logins_mine(member_or_401())],
    'POST /api/activate' => function () use ($in) { $u = member_or_401(); require_csrf(); return project_activate($u, (string)($in()['slug'] ?? '')); },
    'POST /api/open'     => function () use ($in) { $u = member_or_401(); require_csrf(); $b = $in(); return sso_open($u, (string)($b['slug'] ?? ''), (string)($b['next'] ?? '')); },
    'POST /api/sso/redeem' => fn() => sso_redeem($in()),
    'POST /api/sso/alive' => fn() => sso_alive($in()),
    'POST /api/sso/tenant-state' => fn() => sso_tenant_state($in()),
    'POST /api/sso/provisioned' => fn() => sso_provisioned($in()),
    'GET /api/tickets'   => fn() => ['ok' => true, 'tickets' => tickets_mine(member_or_401())],
    'GET /api/ticket'    => function () { $t = ticket_get(member_or_401(), (int)($_GET['id'] ?? 0)); if (!$t) json_out(['ok' => false, 'msg' => 'Ticket not found.'], 404); return ['ok' => true, 'ticket' => $t]; },
    'POST /api/ticket-new'   => function () use ($in) { $u = member_or_401(); require_csrf(); return ticket_create($u, $in()); },
    'POST /api/ticket-reply' => function () use ($in) { $u = member_or_401(); require_csrf(); $b = $in(); return ticket_reply($u, (int)($b['id'] ?? 0), (string)($b['body'] ?? '')); },
    'POST /api/ticket-close' => function () use ($in) { $u = member_or_401(); require_csrf(); return ticket_close($u, (int)($in()['id'] ?? 0)); },
    'GET /api/notifications' => fn() => notifications_mine(member_or_401()),
    'POST /api/notifications-read' => function () { $u = member_or_401(); require_csrf(); return notifications_read_all($u); },
    'GET /api/site'      => fn() => site_info(),
    'GET /api/catalogue' => fn() => catalogue(),
    'GET /api/plans'     => fn() => plans_public(),
    'GET /api/auth-check'=> fn() => auth_check((string)($_SERVER['HTTP_HOST'] ?? '')),
    'POST /api/pay/order'  => fn() => pay_order($in()),
    'POST /api/pay/verify' => fn() => pay_verify($in()),
    'POST /api/pay/webhook'=> fn() => pay_webhook((string)file_get_contents('php://input'), (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '')),
    // marketing agent approval links: public, the token is the auth. GET only describes; POST acts.
    'GET /api/mkt/act'  => function () { return mkt_act_ws($_GET['w'] ?? null) ? act_describe((string)($_GET['t'] ?? '')) : act_describe(''); },
    'POST /api/mkt/act' => function () use ($in) {
      $key = 'mkt-act:' . md5(client_ip());
      if (rate_count($key, 3600) >= 20) json_out(['ok' => false, 'state' => 'limited', 'message' => 'Too many tries. Please wait an hour.'], 429);
      rate_hit($key);
      $b = $in();
      if (!mkt_act_ws($b['w'] ?? null)) return act_do('', '', client_ip());
      return act_do((string)($b['t'] ?? ''), (string)($b['note'] ?? ''), client_ip());
    },
    // owner admin
    'POST /api/admin/login'        => fn() => admin_login($in()),
    'GET /api/admin/me'            => function () { require_admin(); return ['ok' => true, 'csrf' => current_admin()['csrf']]; },
    'GET /api/admin/plans'         => function () { require_admin(); return plans_list(); },
    'GET /api/admin/users'         => function () { require_admin(); return users_list($_GET); },
    'GET /api/admin/user'          => function () { require_admin(); return admin_user_detail((int)($_GET['id'] ?? 0)); },
    'GET /api/admin/tickets'       => function () { require_admin(); return ['ok' => true, 'tickets' => tickets_staff(null, (string)($_GET['status'] ?? ''))]; },
    'GET /api/admin/ticket'        => function () { require_admin(); $t = ticket_get_staff((int)($_GET['id'] ?? 0), null); if (!$t) json_out(['ok' => false, 'msg' => 'Ticket not found.'], 404); return ['ok' => true, 'ticket' => $t]; },
    'GET /api/admin/payments'     => function () { require_admin(); return payments_list(); },
    'GET /api/admin/mkt-usage'     => function () { require_admin(); return ['ok' => true] + mkt_admin_usage(); },
    'GET /api/admin/settings'      => function () { require_admin(); return settings_get(); },
    'GET /api/admin/projects'      => function () { require_admin(); return projects_admin(); },
    'GET /api/admin/audit'         => function () { require_admin(); return ['ok' => true, 'audit' => audit_list()]; },
    'GET /api/admin/report'        => function () { require_admin(); return ['ok' => true, 'months' => report_monthly()]; },
    'GET /api/admin/usage'         => function () { require_admin(); return ['ok' => true, 'usage' => usage_by_project()]; },
    'GET /api/admin/tenants'       => function () { require_admin(); return tenants_admin(); },
    'GET /api/admin/logins'        => function () { require_admin(); return logins_admin($_GET); },
    'GET /api/admin/users.csv'     => function () { require_admin(); return users_csv_out(); },
    // project admin (scoped to assigned projects; POSTs live in padmin_post_routes())
    'GET /api/padmin/me'       => function () { $c = require_padmin(); return ['ok' => true, 'name' => $c['user']['name'], 'slugs' => $c['slugs'], 'csrf' => $c['user']['csrf']]; },
    'GET /api/padmin/users'    => function () { return ['ok' => true, 'users' => padmin_users(require_padmin()['slugs'])]; },
    'GET /api/padmin/tickets'  => function () { return ['ok' => true, 'tickets' => tickets_staff(require_padmin()['slugs'], (string)($_GET['status'] ?? ''))]; },
    'GET /api/padmin/ticket'   => function () { $t = ticket_get_staff((int)($_GET['id'] ?? 0), require_padmin()['slugs']); if (!$t) json_out(['ok' => false, 'msg' => 'Ticket not found.'], 404); return ['ok' => true, 'ticket' => $t]; },
    'GET /api/padmin/projects' => function () { return ['ok' => true, 'projects' => padmin_projects(require_padmin()['slugs'])]; },
    // every other POST /api/admin/* route lives in admin_post_routes() and is audited by adm()
  ];
}

// Every POST /api/admin/* route except login. path => [audit action, handler]; adm() guards and audits each one.
function admin_post_routes(): array {
  $in = fn() => body();
  return [
    '/api/admin/logout' => ['logout', function () { return admin_logout(); }],
    '/api/admin/plan-save' => ['plan-save', function () use ($in) { return plan_save($in()); }],
    '/api/admin/plan-toggle' => ['plan-toggle', function () use ($in) { return plan_toggle((int)($in()['id'] ?? 0)); }],
    '/api/admin/user-extend' => ['user-extend', function () use ($in) { $b = $in(); return user_extend_trial((int)($b['id'] ?? 0), (int)($b['days'] ?? 0)); }],
    '/api/admin/user-plan' => ['user-plan', function () use ($in) { $b = $in(); return user_set_plan((int)($b['id'] ?? 0), (int)($b['plan_id'] ?? 0)); }],
    '/api/admin/user-block' => ['user-block', function () use ($in) { $b = $in(); return user_block((int)($b['id'] ?? 0), !empty($b['on'])); }],
    '/api/admin/user-resend' => ['user-resend', function () use ($in) { return user_resend_verify((int)($in()['id'] ?? 0)); }],
    '/api/admin/sub-revoke' => ['sub-revoke', function () use ($in) { $b = $in(); return sub_revoke((int)($b['id'] ?? 0), (string)($b['slug'] ?? '')); }],
    '/api/admin/sub-restore' => ['sub-restore', function () use ($in) { $b = $in(); return sub_restore((int)($b['id'] ?? 0), (string)($b['slug'] ?? '')); }],
    '/api/admin/sub-extend' => ['sub-extend', function () use ($in) { $b = $in(); return sub_extend((int)($b['id'] ?? 0), (string)($b['slug'] ?? ''), (int)($b['days'] ?? 0)); }],
    '/api/admin/user-revoke-trial' => ['user-revoke-trial', function () use ($in) { return user_revoke_trial((int)($in()['id'] ?? 0)); }],
    '/api/admin/ticket-reply' => ['ticket-reply', function () use ($in) { $b = $in(); return ticket_reply_staff((int)($b['id'] ?? 0), (string)($b['body'] ?? ''), 'admin', 0, null); }],
    '/api/admin/ticket-status' => ['ticket-status', function () use ($in) { $b = $in(); return ticket_status_staff((int)($b['id'] ?? 0), (string)($b['status'] ?? ''), null); }],
    '/api/admin/notify' => ['notify', function () use ($in) { $b = $in(); $uid = (int)($b['user_id'] ?? 0); return notify($uid > 0 ? $uid : null, (string)($b['text'] ?? ''), (string)($b['link'] ?? '')); }],
    '/api/admin/payment-add' => ['payment-add', function () use ($in) { return payment_add_manual($in()); }],
    '/api/admin/mkt-credit' => ['mkt-credit', function () use ($in) {
      $b = $in(); $uid = (int)($b['user_id'] ?? 0);
      if (!mkt_user_row($uid)) return ['ok' => false, 'msg' => 'Unknown user.'];
      $d = $b['delta'] ?? ''; if (!is_scalar($d) || !preg_match('/^-?\d{1,7}$/', trim((string)$d))) return ['ok' => false, 'msg' => 'Credits must be a whole number from -1000000 to 1000000, not 0.'];
      return mkt_credit_admin($uid, (int)$d, is_string($b['note'] ?? null) ? $b['note'] : '');
    }],
    '/api/admin/settings' => ['settings', function () use ($in) { return settings_save($in()); }],
    '/api/admin/project-save' => ['project-save', function () use ($in) { return project_save($in()); }],
    '/api/admin/project-upload' => ['project-upload', function () { return project_upload($_POST, $_FILES['image'] ?? null); }],
    '/api/admin/project-image-delete' => ['project-image-delete', function () use ($in) {
      $b = $in(); $str = fn($v) => is_string($v) ? $v : '';
      return project_image_delete($str($b['slug'] ?? null), $str($b['file'] ?? null));
    }],
    '/api/admin/tenant-delete' => ['tenant-delete', function () use ($in) { $b = $in(); return tenant_delete_request((int)($b['id'] ?? 0), (string)($b['confirm'] ?? '')); }],
    '/api/admin/user-role' => ['user-role', function () use ($in) { $b = $in(); return user_set_role((int)($b['id'] ?? 0), (string)($b['role'] ?? ''), array_values(array_filter((array)($b['projects'] ?? []), 'is_string'))); }],
  ] + mkt_wsa_post_routes();
}

function route(string $method, string $path): array {
  $path = '/' . trim(parse_url($path, PHP_URL_PATH) ?? '', '/');
  $r = routes();
  if (isset($r["$method $path"])) return $r["$method $path"]();
  foreach (array_keys($r) as $k) if (explode(' ', $k, 2)[1] === $path) json_out(['ok' => false, 'msg' => 'Method not allowed'], 405);
  json_out(['ok' => false, 'msg' => 'Not found'], 404);
}
