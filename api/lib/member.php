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
  foreach (db()->query("SELECT slug, title, host FROM projects WHERE kind = 'demo' ORDER BY sort") as $p)
    $projects[] = $p + ['allowed' => allowed($u, $p['slug'])];
  return ['ok' => true, 'name' => $u['name'], 'email' => $u['email'], 'status' => user_status($u), 'plan' => $plan, 'projects' => $projects, 'csrf' => $u['csrf']];
}

function catalogue(): array {
  $rows = db()->query("SELECT slug, title, kind, blurb, image, host FROM projects WHERE kind IN ('demo','case') ORDER BY sort")->fetchAll();
  return ['ok' => true, 'projects' => $rows];
}

function plans_public(): array {
  $titles = db()->query('SELECT slug, title FROM projects')->fetchAll(PDO::FETCH_KEY_PAIR);
  $out = [];
  foreach (db()->query('SELECT id, name, price_paise, days, projects_json FROM plans WHERE active = 1 ORDER BY sort, id') as $p) {
    $slugs = json_decode($p['projects_json'], true) ?: [];
    $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'price_rupees' => $p['price_paise'] % 100 ? round($p['price_paise'] / 100, 2) : intdiv((int)$p['price_paise'], 100),
              'price_paise' => (int)$p['price_paise'], 'days' => (int)$p['days'], 'projects' => array_values(array_filter(array_map(fn($s) => $titles[$s] ?? null, $slugs)))];
  }
  return ['ok' => true, 'plans' => $out, 'online' => pay_online()];
}
