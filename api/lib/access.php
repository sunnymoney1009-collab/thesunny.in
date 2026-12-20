<?php
// Who may open which demo: verified, not blocked, and inside the trial (all demos) or a paid plan (its listed demos).
const DEMO_HOSTS = ['bill' => 'gst-bill', 'tally' => 'tally-web', 'hrms' => 'hrms', 'erp' => 'endosmart-erp', 'tview' => 'tview'];

function host_slug(string $host): ?string {
  $h = strtolower(preg_replace('/:\d+$/', '', trim($host)));
  if (!preg_match('/^([a-z0-9-]+)\.thesunny\.in$/', $h, $m)) return null;
  return DEMO_HOSTS[$m[1]] ?? null;
}

function user_status(array $u): array {
  $t = now(); $trial = (int)($u['trial_ends'] ?? 0); $plan = (int)($u['plan_ends'] ?? 0);
  if (!$u['verified_at']) $state = 'unverified';
  elseif ($u['blocked']) $state = 'blocked';
  elseif ($u['plan_id'] && $plan > $t) $state = 'active';
  elseif ($trial > $t) $state = 'trial';
  else $state = 'expired';
  $ends = $state === 'active' ? $plan : ($state === 'trial' ? $trial : (max($trial, $plan) ?: null));
  $left = $ends && $ends > $t ? (int)ceil(($ends - $t) / 86400) : 0;
  return ['state' => $state, 'ends' => $ends, 'days_left' => $left];
}

function demo_slugs(): array { return db()->query("SELECT slug FROM projects WHERE kind = 'demo' ORDER BY sort")->fetchAll(PDO::FETCH_COLUMN); }

function allowed(array $u, string $slug): bool {
  if (!in_array($slug, demo_slugs(), true) || !$u['verified_at'] || $u['blocked']) return false;
  $t = now();
  if ($u['plan_id'] && (int)$u['plan_ends'] > $t) {
    $st = db()->prepare('SELECT projects_json FROM plans WHERE id = ?'); $st->execute([$u['plan_id']]);
    if (in_array($slug, json_decode((string)$st->fetchColumn(), true) ?: [], true)) return true;
  }
  return (int)$u['trial_ends'] > $t;
}

// nginx auth_request target: 204 allowed, 401 not logged in, 403 not allowed. Never cached.
function auth_check(string $host): never {
  header_out('Cache-Control', 'no-store');
  $u = current_user();
  if (!$u) json_out(['ok' => false], 401);
  $slug = host_slug($host);
  json_out(['ok' => $slug && allowed($u, $slug)], $slug && allowed($u, $slug) ? 204 : 403);
}
