<?php
// Admin reports: monthly funnel, per-project usage, login history, users CSV.

function report_monthly(): array {
  $tz = new DateTimeZone('Asia/Kolkata');
  $cur = (new DateTimeImmutable('@' . now()))->setTimezone($tz)->modify('first day of this month')->setTime(0, 0);
  $cnt = db()->prepare('SELECT COUNT(*) FROM users WHERE created_at >= ? AND created_at < ?');
  $ver = db()->prepare('SELECT COUNT(*) FROM users WHERE verified_at >= ? AND verified_at < ?');
  $pay = db()->prepare("SELECT COUNT(*), COALESCE(SUM(amount_paise), 0) FROM payments WHERE status = 'paid' AND created_at >= ? AND created_at < ?");
  $out = [];
  for ($i = 11; $i >= 0; $i--) {
    $s = $cur->modify("-$i months"); $e = $s->modify('+1 month'); $r = [$s->getTimestamp(), $e->getTimestamp()];
    $cnt->execute($r); $ver->execute($r); $pay->execute($r); [$n, $paise] = $pay->fetch(PDO::FETCH_NUM);
    $out[] = ['month' => $s->format('Y-m'), 'signups' => (int)$cnt->fetchColumn(), 'verified' => (int)$ver->fetchColumn(),
      'paid' => (int)$n, 'revenue_rupees' => $paise % 100 ? $paise / 100 : intdiv((int)$paise, 100)];
  }
  return $out;
}

function usage_by_project(): array {
  $st = db()->prepare('SELECT project_slug AS slug, COUNT(DISTINCT user_id) AS users, COALESCE(SUM(hits), 0) AS hits,
    COUNT(DISTINCT CASE WHEN last_at >= ? THEN user_id END) AS active_7d FROM usage GROUP BY project_slug ORDER BY project_slug');
  $st->execute([now() - 7 * 86400]);
  return array_map(fn($r) => ['slug' => $r['slug'], 'users' => (int)$r['users'], 'hits' => (int)$r['hits'], 'active_7d' => (int)$r['active_7d']], $st->fetchAll());
}

function logins_admin(array $q): array {
  $s = str_in($q, 'q', 80); $sql = 'SELECT id, user_id, email, ok, reason, ip, ua, at FROM login_history'; $args = [];
  if ($s !== '') { $sql .= ' WHERE email LIKE ?'; $args[] = "%$s%"; }
  $st = db()->prepare($sql . ' ORDER BY id DESC LIMIT 500'); $st->execute($args);
  return ['ok' => true, 'logins' => $st->fetchAll()];
}

function csv_cell(mixed $v): string {
  $s = (string)$v;
  if ($s !== '' && strpbrk($s[0], "=+-@\t\r") !== false) $s = "'" . $s;
  return preg_match('/[",\r\n]/', $s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
}
function users_csv(): string {
  $d = fn($t) => $t ? date('Y-m-d', (int)$t) : '';
  $rows = [['id', 'name', 'email', 'mobile', 'role', 'state', 'trial_ends', 'plan', 'plan_ends', 'created']];
  $q = db()->query('SELECT u.*, p.name AS plan_name FROM users u LEFT JOIN plans p ON p.id = u.plan_id ORDER BY u.id');
  foreach ($q->fetchAll() as $u)
    $rows[] = [$u['id'], $u['name'], $u['email'], $u['mobile'] ?? '', $u['role'] ?? 'customer', user_status($u)['state'], $d($u['trial_ends']), $u['plan_name'] ?? '', $d($u['plan_ends']), $d($u['created_at'])];
  return implode("\r\n", array_map(fn($r) => implode(',', array_map('csv_cell', $r)), $rows)) . "\r\n";
}
function users_csv_out(): never {
  text_out(users_csv(), 'text/csv; charset=utf-8', ['Content-Disposition' => 'attachment; filename="thesunny-users-' . date('Y-m-d', now()) . '.csv"', 'Cache-Control' => 'no-store']);
}
