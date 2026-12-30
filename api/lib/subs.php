<?php
// Per-project access: account trial or per-project trial (trial_mode), subscriptions rows, paid plan, usage.

function trial_mode(): string { return setting('trial_mode', 'account') === 'project' ? 'project' : 'account'; }

function sub_get(int $uid, string $slug): array|false {
  $st = db()->prepare('SELECT * FROM subscriptions WHERE user_id = ? AND project_slug = ?'); $st->execute([$uid, $slug]); return $st->fetch();
}
function days_left_to(int $ends): int { return $ends > now() ? (int)ceil(($ends - now()) / 86400) : 0; }

function project_access(array $u, string $slug): array {
  $mk = fn(string $s, ?int $ends = null, bool $can = false) => ['state' => $s, 'ends' => $ends, 'days_left' => in_array($s, ['trial', 'active'], true) && $ends ? days_left_to($ends) : 0, 'can_activate' => $can];
  $st = db()->prepare("SELECT trial_eligible FROM projects WHERE slug = ? AND kind IN ('saas','demo')"); $st->execute([$slug]); $elig = $st->fetchColumn();
  if ($elig === false || !$u['verified_at'] || $u['blocked']) return $mk('locked');
  $row = sub_get((int)$u['id'], $slug); $t = now();
  if ($row && $row['status'] === 'revoked') return $mk('revoked', (int)$row['ends']);
  if ($u['plan_id'] && (int)$u['plan_ends'] > $t) {
    $p = db()->prepare('SELECT projects_json FROM plans WHERE id = ?'); $p->execute([$u['plan_id']]);
    if (in_array($slug, json_decode((string)$p->fetchColumn(), true) ?: [], true)) return $mk('active', (int)$u['plan_ends']);
  }
  if (trial_mode() === 'account') {
    $e = (int)$u['trial_ends']; return $e > $t ? $mk('trial', $e) : $mk('expired', $e ?: null);
  }
  if (!$row) return $mk('none', null, (int)$elig === 1);
  $e = (int)$row['ends'];
  return $e > $t ? $mk($row['status'] === 'active' ? 'active' : 'trial', $e) : $mk('expired', $e);
}

function project_activate(array $u, string $slug): array {
  if (trial_mode() !== 'project') return ['ok' => true, 'msg' => 'Already open with your account trial.'];
  $st = db()->prepare("SELECT trial_eligible FROM projects WHERE slug = ? AND kind IN ('saas','demo')"); $st->execute([$slug]); $elig = $st->fetchColumn();
  if ($elig === false || (int)$elig !== 1 || !$u['verified_at'] || $u['blocked']) return ['ok' => false, 'msg' => 'This project has no free trial.'];
  if (sub_get((int)$u['id'], $slug)) return ['ok' => false, 'msg' => 'The free trial for this project was already used.'];
  $ins = db()->prepare("INSERT OR IGNORE INTO subscriptions (user_id, project_slug, status, starts, ends) VALUES (?,?,'trial',?,?)");
  $ins->execute([$u['id'], $slug, now(), now() + (int)setting('trial_days', '90') * 86400]);
  if (!$ins->rowCount()) return ['ok' => false, 'msg' => 'The free trial for this project was already used.'];
  if (isset(sso_apps()[$slug])) tenant_ensure((int)$u['id'], $slug);
  return ['ok' => true];
}

// ---- admin actions ----
function sub_check(int $uid, string $slug): ?array {
  $st = db()->prepare('SELECT 1 FROM users WHERE id = ?'); $st->execute([$uid]);
  if (!$st->fetchColumn()) return ['ok' => false, 'msg' => 'Unknown user.'];
  if (!in_array($slug, demo_slugs(), true)) return ['ok' => false, 'msg' => 'Unknown project.'];
  return null;
}
function sub_revoke(int $uid, string $slug): array {
  if ($e = sub_check($uid, $slug)) return $e;
  db()->prepare("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends) VALUES (?,?,'revoked',?,?)
    ON CONFLICT(user_id, project_slug) DO UPDATE SET status = 'revoked'")->execute([$uid, $slug, now(), now()]);
  return ['ok' => true];
}
function sub_restore(int $uid, string $slug): array {
  $st = db()->prepare("UPDATE subscriptions SET status = 'trial' WHERE user_id = ? AND project_slug = ? AND status = 'revoked'"); $st->execute([$uid, $slug]);
  return $st->rowCount() ? ['ok' => true] : ['ok' => false, 'msg' => 'No revoked subscription to restore.'];
}
function sub_extend(int $uid, string $slug, int $days): array {
  if ($days < 1 || $days > 3650) return ['ok' => false, 'msg' => 'Days must be 1–3650.'];
  if ($e = sub_check($uid, $slug)) return $e;
  db()->prepare("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends) VALUES (?,?,'trial',?,?)
    ON CONFLICT(user_id, project_slug) DO UPDATE SET ends = MAX(ends, CAST(? AS INTEGER)) + CAST(? AS INTEGER), status = CASE WHEN status = 'active' THEN 'active' ELSE 'trial' END")
    ->execute([$uid, $slug, now(), now() + $days * 86400, now(), $days * 86400]);
  return ['ok' => true];
}
function user_revoke_trial(int $uid): array {
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now(), $uid]); return ['ok' => true];
}
function sub_grant_plan(int $uid, int $planId, int $ends): void {
  $st = db()->prepare('SELECT projects_json FROM plans WHERE id = ?'); $st->execute([$planId]);
  $ins = db()->prepare("INSERT INTO subscriptions (user_id, project_slug, status, starts, ends, plan_id) VALUES (?,?,'active',?,?,?)
    ON CONFLICT(user_id, project_slug) DO UPDATE SET status = 'active', ends = excluded.ends, plan_id = excluded.plan_id");
  foreach (json_decode((string)$st->fetchColumn(), true) ?: [] as $slug) $ins->execute([$uid, $slug, now(), $ends, $planId]);
}
function admin_user_detail(int $id): array {
  $st = db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$id]); $u = $st->fetch();
  if (!$u) return ['ok' => false, 'msg' => 'Unknown user.'];
  unset($u['pass_hash']);
  $s = db()->prepare('SELECT * FROM subscriptions WHERE user_id = ? ORDER BY project_slug'); $s->execute([$id]);
  $l = db()->prepare('SELECT * FROM login_history WHERE user_id = ? ORDER BY at DESC, id DESC LIMIT 50'); $l->execute([$id]);
  $g = db()->prepare('SELECT project_slug, COUNT(*) AS days, SUM(hits) AS hits, MAX(last_at) AS last_at FROM usage WHERE user_id = ? GROUP BY project_slug ORDER BY last_at DESC'); $g->execute([$id]);
  $usage = array_map(fn($r) => ['project_slug' => $r['project_slug'], 'days' => (int)$r['days'], 'hits' => (int)$r['hits'], 'last_at' => (int)$r['last_at']], $g->fetchAll());
  return ['ok' => true, 'user' => $u, 'subs' => $s->fetchAll(), 'logins' => $l->fetchAll(), 'usage' => $usage, 'admin_slugs' => padmin_slugs($id), 'mkt' => mkt_admin_user_box($id)];
}

// ---- usage ----
function usage_touch(int $uid, string $slug): void {
  $day = date('Y-m-d', now()); $t = now();
  $st = db()->prepare('SELECT last_at FROM usage WHERE user_id = ? AND project_slug = ? AND day = ?'); $st->execute([$uid, $slug, $day]);
  $last = $st->fetchColumn();
  if ($last !== false && $t - (int)$last < 300) return; // read first: most demo requests need no write
  db()->prepare('INSERT INTO usage (user_id, project_slug, day, hits, last_at) VALUES (?,?,?,1,?)
    ON CONFLICT(user_id, project_slug, day) DO UPDATE SET hits = hits + 1, last_at = excluded.last_at WHERE last_at <= ?')->execute([$uid, $slug, $day, $t, $t - 300]);
}
function recent_projects(int $uid, int $n = 5): array {
  $st = db()->prepare('SELECT project_slug FROM usage WHERE user_id = ? GROUP BY project_slug ORDER BY MAX(last_at) DESC LIMIT ?');
  $st->bindValue(1, $uid, PDO::PARAM_INT); $st->bindValue(2, $n, PDO::PARAM_INT); $st->execute();
  return $st->fetchAll(PDO::FETCH_COLUMN);
}
