<?php
// Route table for /api/*. Handlers return arrays (sent as JSON) or call json_out themselves.
function routes(): array {
  $in = fn() => body();
  return [
    'POST /api/captcha'  => fn() => captcha_new(),
    'POST /api/signup'   => fn() => signup($in()),
    'POST /api/verify'   => fn() => verify_email((string)($in()['t'] ?? '')),
    'POST /api/login'    => fn() => login($in()),
    'POST /api/logout'   => function () { require_csrf(); return logout(); },
    'POST /api/forgot'   => fn() => forgot($in()),
    'POST /api/reset'    => fn() => reset_password($in()),
    'GET /api/me'        => fn() => me(),
    'GET /api/catalogue' => fn() => catalogue(),
    'GET /api/plans'     => fn() => plans_public(),
    'GET /api/auth-check'=> fn() => auth_check((string)($_SERVER['HTTP_HOST'] ?? '')),
    'POST /api/pay/order'  => fn() => pay_order($in()),
    'POST /api/pay/verify' => fn() => pay_verify($in()),
    'POST /api/pay/webhook'=> fn() => pay_webhook((string)file_get_contents('php://input'), (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '')),
    // owner admin
    'POST /api/admin/login'        => fn() => admin_login($in()),
    'POST /api/admin/logout'       => function () { require_admin(true); return admin_logout(); },
    'GET /api/admin/me'            => function () { require_admin(); return ['ok' => true, 'csrf' => current_admin()['csrf']]; },
    'GET /api/admin/plans'         => function () { require_admin(); return plans_list(); },
    'POST /api/admin/plan-save'    => function () use ($in) { require_admin(true); return plan_save($in()); },
    'POST /api/admin/plan-toggle'  => function () use ($in) { require_admin(true); return plan_toggle((int)($in()['id'] ?? 0)); },
    'GET /api/admin/users'         => function () { require_admin(); return users_list($_GET); },
    'POST /api/admin/user-extend'  => function () use ($in) { require_admin(true); $b = $in(); return user_extend_trial((int)($b['id'] ?? 0), (int)($b['days'] ?? 0)); },
    'POST /api/admin/user-plan'    => function () use ($in) { require_admin(true); $b = $in(); return user_set_plan((int)($b['id'] ?? 0), (int)($b['plan_id'] ?? 0)); },
    'POST /api/admin/user-block'   => function () use ($in) { require_admin(true); $b = $in(); return user_block((int)($b['id'] ?? 0), !empty($b['on'])); },
    'POST /api/admin/user-resend'  => function () use ($in) { require_admin(true); return user_resend_verify((int)($in()['id'] ?? 0)); },
    'GET /api/admin/payments'      => function () { require_admin(); return payments_list(); },
    'POST /api/admin/payment-add'  => function () use ($in) { require_admin(true); return payment_add_manual($in()); },
    'GET /api/admin/settings'      => function () { require_admin(); return settings_get(); },
    'POST /api/admin/settings'     => function () use ($in) { require_admin(true); return settings_save($in()); },
  ];
}

function route(string $method, string $path): array {
  $path = '/' . trim(parse_url($path, PHP_URL_PATH) ?? '', '/');
  $r = routes();
  if (isset($r["$method $path"])) return $r["$method $path"]();
  foreach (array_keys($r) as $k) if (explode(' ', $k, 2)[1] === $path) json_out(['ok' => false, 'msg' => 'Method not allowed'], 405);
  json_out(['ok' => false, 'msg' => 'Not found'], 404);
}
