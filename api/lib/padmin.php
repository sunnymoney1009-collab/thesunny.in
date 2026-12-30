<?php
// Project admin: a member account scoped to assigned projects. Role and slugs are re-read from the DB on every request.

function padmin_slugs(int $uid): array {
  $st = db()->prepare('SELECT project_slug FROM project_admins WHERE user_id = ? ORDER BY project_slug'); $st->execute([$uid]);
  return $st->fetchAll(PDO::FETCH_COLUMN);
}

function require_padmin(bool $post = false): array {
  $u = current_user();
  if (!$u) json_out(['ok' => false, 'msg' => 'Please log in.'], 401);
  $slugs = $u['role'] === 'project_admin' && $u['verified_at'] && !$u['blocked'] ? padmin_slugs((int)$u['id']) : [];
  if (!$slugs) json_out(['ok' => false, 'msg' => 'Project admin access needed.'], 403);
  if ($post) require_csrf();
  return ['user' => $u, 'slugs' => $slugs];
}

// Users of the given projects (R6: a subscriptions row or a usage row). Only the fields and projects the padmin may see.
function padmin_users(array $slugs): array {
  if (!$slugs) return [];
  $in = implode(',', array_fill(0, count($slugs), '?'));
  $st = db()->prepare("SELECT u.* FROM users u WHERE u.id IN (SELECT user_id FROM subscriptions WHERE project_slug IN ($in) UNION SELECT user_id FROM usage WHERE project_slug IN ($in)) ORDER BY u.id LIMIT 1000");
  $st->execute(array_merge($slugs, $slugs));
  $sub = db()->prepare("SELECT 1 FROM subscriptions WHERE user_id = ? AND project_slug = ? UNION SELECT 1 FROM usage WHERE user_id = ? AND project_slug = ?");
  $out = [];
  foreach ($st->fetchAll() as $u) {
    $mine = []; $access = [];
    foreach ($slugs as $s) {
      $sub->execute([$u['id'], $s, $u['id'], $s]);
      if (!$sub->fetchColumn()) continue;
      $mine[] = $s; $a = project_access($u, $s); $access[$s] = ['state' => $a['state'], 'ends' => $a['ends'], 'days_left' => $a['days_left']];
    }
    $out[] = ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'mobile' => $u['mobile'] ?? null, 'created_at' => (int)$u['created_at'], 'projects' => $mine, 'access' => $access];
  }
  return $out;
}

function padmin_projects(array $slugs): array {
  return array_values(array_filter(projects_admin(), fn($p) => in_array($p['slug'], $slugs, true)));
}

// Only page text comes from $in; kind, hosts, flags and sort are copied from the stored row.
function padmin_project_save(array $slugs, array $in): array {
  $slug = is_string($in['slug'] ?? null) ? $in['slug'] : '';
  $st = db()->prepare('SELECT * FROM projects WHERE slug = ?'); $st->execute([$slug]); $cur = $st->fetch();
  if (!in_array($slug, $slugs, true) || !$cur) return ['ok' => false, 'msg' => 'Not your project.'];
  $safe = ['slug' => $slug];
  foreach (['title', 'blurb', 'body', 'features', 'benefits', 'tech', 'faq', 'video_url', 'docs_url'] as $k) $safe[$k] = is_string($in[$k] ?? null) ? $in[$k] : '';
  foreach (['kind', 'trial_eligible', 'app_host', 'host', 'published', 'sort'] as $k) $safe[$k] = $cur[$k];
  return project_save($safe);
}

function padmin_guard(): string { return 'padmin:' . require_padmin(true)['user']['id']; }

// Every POST /api/padmin/* route: path => [audit action, handler]. Each handler re-checks its slug against the padmin's own list.
function padmin_post_routes(): array {
  $in = fn() => body();
  $str = fn($v) => is_string($v) ? $v : '';
  $ctx = fn() => require_padmin();   // re-read inside the handler (cheap) so the slug list is always fresh
  return [
    '/api/padmin/ticket-reply' => ['ticket-reply', function () use ($in, $str, $ctx) { $c = $ctx(); $b = $in(); return ticket_reply_staff((int)($b['id'] ?? 0), $str($b['body'] ?? null), 'padmin', (int)$c['user']['id'], $c['slugs']); }],
    '/api/padmin/ticket-status' => ['ticket-status', function () use ($in, $str, $ctx) { $c = $ctx(); $b = $in(); return ticket_status_staff((int)($b['id'] ?? 0), $str($b['status'] ?? null), $c['slugs']); }],
    '/api/padmin/project-save' => ['project-save', function () use ($in, $ctx) { return padmin_project_save($ctx()['slugs'], $in()); }],
    '/api/padmin/project-upload' => ['project-upload', function () use ($str, $ctx) {
      if (!in_array($str($_POST['slug'] ?? null), $ctx()['slugs'], true)) return ['ok' => false, 'msg' => 'Not your project.'];
      return project_upload($_POST, $_FILES['image'] ?? null);
    }],
    '/api/padmin/project-image-delete' => ['project-image-delete', function () use ($in, $str, $ctx) {
      $b = $in(); if (!in_array($str($b['slug'] ?? null), $ctx()['slugs'], true)) return ['ok' => false, 'msg' => 'Not your project.'];
      return project_image_delete($str($b['slug'] ?? null), $str($b['file'] ?? null));
    }],
  ];
}
