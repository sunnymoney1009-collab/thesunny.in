<?php
// Member-facing data: my account, the project catalogue, public plans.

function me(): array {
  $u = current_user();
  if (!$u) json_out(['ok' => false, 'msg' => 'Please log in.'], 401);
  $plan = null;
  if ($u['plan_id']) {
    $st = db()->prepare('SELECT name FROM plans WHERE id = ?'); $st->execute([$u['plan_id']]);
    $plan = ['name' => (string)$st->fetchColumn(), 'ends' => (int)$u['plan_ends']];
  }
  $projects = [];
  $ts = db()->prepare('SELECT project_slug, status FROM tenants WHERE user_id = ?'); $ts->execute([$u['id']]); $tenants = $ts->fetchAll(PDO::FETCH_KEY_PAIR); // read only: me() never creates tenants
  foreach (db()->query("SELECT slug, title, host, app_host, blurb, trial_eligible FROM projects WHERE kind IN ('saas','demo') AND published = 1 AND host IS NOT NULL AND host <> '' ORDER BY sort") as $p) {
    $sso = isset(sso_apps()[$p['slug']]) && (string)$p['app_host'] !== ''; // real app only once the admin has set app_host
    $projects[] = $p + ['sso' => $sso, 'tenant_status' => $sso ? ($tenants[$p['slug']] ?? null) : null, 'open_url' => $p['slug'] === 'marketing-agent' ? '/marketing-agent/dashboard/' : null, 'allowed' => allowed($u, $p['slug']), 'access' => project_access($u, $p['slug'])];
  }
  return ['ok' => true, 'name' => $u['name'], 'email' => $u['email'], 'status' => user_status($u), 'plan' => $plan, 'mobile' => (string)($u['mobile'] ?? ''), 'role' => (string)($u['role'] ?? 'customer'), 'trial_mode' => trial_mode(), 'trial_days' => (int)setting('trial_days', '90'),
    'unread' => function_exists('notifications_unread') ? notifications_unread($u) : 0, 'recent' => recent_projects((int)$u['id']), 'projects' => $projects, 'csrf' => $u['csrf']];
}

function catalogue(): array {
  $rows = db()->query("SELECT slug, title, kind, blurb, logo AS image, host FROM projects WHERE kind IN ('saas','demo','case') AND published = 1 ORDER BY sort")->fetchAll();
  return ['ok' => true, 'projects' => $rows];
}

function plans_public(): array {
  $titles = db()->query('SELECT slug, title FROM projects')->fetchAll(PDO::FETCH_KEY_PAIR);
  $out = [];
  foreach (db()->query('SELECT id, name, price_paise, days, projects_json FROM plans WHERE active = 1 AND is_trial_plan = 0 ORDER BY sort, id') as $p) {
    $slugs = json_decode($p['projects_json'], true) ?: [];
    $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'price_rupees' => $p['price_paise'] % 100 ? round($p['price_paise'] / 100, 2) : intdiv((int)$p['price_paise'], 100),
              'price_paise' => (int)$p['price_paise'], 'days' => (int)$p['days'], 'projects' => array_values(array_filter(array_map(fn($s) => $titles[$s] ?? null, $slugs)))];
  }
  return ['ok' => true, 'plans' => $out, 'online' => pay_online()];
}

// Public site settings (no login): the owner's WhatsApp number for the floating button.
function site_info(): array { return ['ok' => true, 'whatsapp' => whatsapp_number()]; }
