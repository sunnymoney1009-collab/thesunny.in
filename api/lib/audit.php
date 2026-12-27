<?php
// Audit trail of every admin / project-admin POST action.

function audit(string $actor, string $action, string $target = ''): void {
  db()->prepare('INSERT INTO audit_log (actor, action, target, ip, at) VALUES (?,?,?,?,?)')
    ->execute([mb_substr($actor, 0, 60), mb_substr($action, 0, 60), mb_substr($target, 0, 200), client_ip(), now()]);
}
function audit_list(): array {
  return db()->query('SELECT id, actor, action, target, ip, at FROM audit_log ORDER BY id DESC LIMIT 500')->fetchAll();
}

// 'key=value' of the first of id, user_id, slug, plan_id present in the request (multipart falls back to $_POST).
function audit_target(): string {
  $b = body() + $_POST;
  foreach (['id', 'user_id', 'slug', 'plan_id', 'version_id', 'piece_id'] as $k) if (isset($b[$k]) && is_scalar($b[$k]) && (string)$b[$k] !== '') return "$k=" . $b[$k];
  return '';
}

// Wraps a POST handler: $guard() enforces access and returns the actor string; a result with ok === true is audited.
// Task 6 reuses this with a project-admin guard (actor "padmin:<uid>").
function audited(callable $guard, string $action, callable $fn): callable {
  return function () use ($guard, $action, $fn) {
    $actor = $guard();
    $target = audit_target();
    $r = $fn();
    if (is_array($r) && ($r['ok'] ?? null) === true) audit($actor, $action, $target);
    return $r;
  };
}
function adm(string $action, callable $fn): callable {
  return audited(function (): string { require_admin(true); return 'admin:' . current_admin()['id']; }, $action, $fn);
}

function user_set_role(int $uid, string $role, array $slugs): array {
  $st = db()->prepare('SELECT 1 FROM users WHERE id = ?'); $st->execute([$uid]);
  if (!$st->fetchColumn()) return ['ok' => false, 'msg' => 'User not found.'];
  if (!in_array($role, ['customer', 'project_admin'], true)) return ['ok' => false, 'msg' => 'Role must be customer or project_admin.'];
  $slugs = $role === 'customer' ? [] : array_values(array_unique($slugs));
  if (array_diff($slugs, demo_slugs())) return ['ok' => false, 'msg' => 'Pick only SaaS or demo projects.'];
  $db = db(); $db->beginTransaction();
  $db->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $uid]);
  $db->prepare('DELETE FROM project_admins WHERE user_id = ?')->execute([$uid]);
  $ins = $db->prepare('INSERT INTO project_admins (user_id, project_slug) VALUES (?,?)');
  foreach ($slugs as $s) $ins->execute([$uid, $s]);
  $db->commit();
  return ['ok' => true];
}
