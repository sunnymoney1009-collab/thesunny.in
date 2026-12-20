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
  ];
}

function route(string $method, string $path): array {
  $path = '/' . trim(parse_url($path, PHP_URL_PATH) ?? '', '/');
  $r = routes();
  if (isset($r["$method $path"])) return $r["$method $path"]();
  foreach (array_keys($r) as $k) if (explode(' ', $k, 2)[1] === $path) json_out(['ok' => false, 'msg' => 'Method not allowed'], 405);
  json_out(['ok' => false, 'msg' => 'Not found'], 404);
}
