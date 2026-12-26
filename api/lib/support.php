<?php
// Support tickets (customer + staff sides) and in-site notifications.

const SUPPORT_INBOX = 'info@thesunny.in';

function ticket_create(array $u, array $in): array {
  $subject = preg_replace('/\s*[\r\n\t]+\s*/', ' ', str_in($in, 'subject', 120));
  $body = str_in($in, 'body', 4000);
  if (mb_strlen($subject) < 3) return ['ok' => false, 'msg' => 'Please write a subject (at least 3 characters).'];
  if (mb_strlen($body) < 2) return ['ok' => false, 'msg' => 'Please write your message.'];
  $slug = str_in($in, 'project', 60);
  if ($slug !== '') {
    $st = db()->prepare('SELECT 1 FROM projects WHERE slug = ? AND published = 1'); $st->execute([$slug]);
    if (!$st->fetchColumn()) return ['ok' => false, 'msg' => 'Please choose a project from the list.'];
  } else $slug = null;
  $key = 'ticket:' . $u['id'];
  if (rate_count($key, 3600) >= 5) return ['ok' => false, 'msg' => 'Too many new tickets. Please wait a while.'];
  rate_hit($key);
  db()->prepare('INSERT INTO tickets (user_id, project_slug, subject, status, created, updated) VALUES (?,?,?,?,?,?)')
    ->execute([$u['id'], $slug, $subject, 'open', now(), now()]);
  $id = (int)db()->lastInsertId();
  ticket_msg_add($id, 'user', (int)$u['id'], $body);
  mail_send(SUPPORT_INBOX, "[Ticket #$id] $subject", "From: {$u['name']} <{$u['email']}>\nProject: " . ($slug ?? 'General') . "\n\n$body", (string)$u['email']);
  return ['ok' => true, 'id' => $id];
}

function ticket_msg_add(int $tid, string $author, int $authorId, string $body): void {
  db()->prepare('INSERT INTO ticket_msgs (ticket_id, author, author_id, body, at) VALUES (?,?,?,?,?)')->execute([$tid, $author, $authorId, $body, now()]);
  db()->prepare('UPDATE tickets SET updated = ? WHERE id = ?')->execute([now(), $tid]);
}

function tickets_mine(array $u): array {
  $st = db()->prepare('SELECT id, subject, project_slug, status, updated FROM tickets WHERE user_id = ? ORDER BY updated DESC, id DESC'); $st->execute([$u['id']]);
  return array_map(fn($r) => ['id' => (int)$r['id'], 'subject' => $r['subject'], 'project_slug' => $r['project_slug'], 'status' => $r['status'], 'updated' => (int)$r['updated']], $st->fetchAll());
}

function ticket_msgs(int $id, bool $staff): array {
  $st = db()->prepare('SELECT author, body, at FROM ticket_msgs WHERE ticket_id = ? ORDER BY id'); $st->execute([$id]);
  return array_map(fn($m) => ['author' => $m['author'] === 'user' ? ($staff ? 'Customer' : 'You') : ($staff ? 'Support' : 'Support'), 'body' => $m['body'], 'at' => (int)$m['at']], $st->fetchAll());
}

function ticket_get(array $u, int $id): ?array {
  $st = db()->prepare('SELECT id, subject, project_slug, status, created, updated FROM tickets WHERE id = ? AND user_id = ?'); $st->execute([$id, $u['id']]);
  $t = $st->fetch(); if (!$t) return null;
  return ['id' => (int)$t['id'], 'subject' => $t['subject'], 'project_slug' => $t['project_slug'], 'status' => $t['status'],
    'created' => (int)$t['created'], 'updated' => (int)$t['updated'], 'msgs' => ticket_msgs($id, false)];
}

function ticket_reply(array $u, int $id, string $body): array {
  $body = trim(mb_substr($body, 0, 4000));
  if (mb_strlen($body) < 2) return ['ok' => false, 'msg' => 'Please write your message.'];
  $st = db()->prepare('SELECT subject FROM tickets WHERE id = ? AND user_id = ?'); $st->execute([$id, $u['id']]);
  $subject = $st->fetchColumn();
  if ($subject === false) return ['ok' => false, 'msg' => 'Ticket not found.'];
  $key = 'ticketmsg:' . $u['id'];
  if (rate_count($key, 3600) >= 30) return ['ok' => false, 'msg' => 'Too many messages. Please wait a while.'];
  rate_hit($key);
  ticket_msg_add($id, 'user', (int)$u['id'], $body);
  db()->prepare("UPDATE tickets SET status = 'open' WHERE id = ?")->execute([$id]);
  mail_send(SUPPORT_INBOX, "[Ticket #$id] $subject", "From: {$u['name']} <{$u['email']}>\n\n$body", (string)$u['email']);
  return ['ok' => true];
}

function ticket_close(array $u, int $id): array {
  $st = db()->prepare("UPDATE tickets SET status = 'closed', updated = ? WHERE id = ? AND user_id = ?"); $st->execute([now(), $id, $u['id']]);
  return $st->rowCount() ? ['ok' => true] : ['ok' => false, 'msg' => 'Ticket not found.'];
}

// ---- staff side. $slugs: null = all projects (super admin); array = only those projects (General tickets excluded).
function staff_scope(?array $slugs, string $col = 't.project_slug'): array {
  if ($slugs === null) return ['', []];
  if (!$slugs) return [' AND 0', []];
  return [" AND $col IN (" . implode(',', array_fill(0, count($slugs), '?')) . ')', array_values($slugs)];
}

function tickets_staff(?array $slugs, string $status = ''): array {
  [$w, $p] = staff_scope($slugs);
  if (in_array($status, ['open', 'answered', 'closed'], true)) { $w .= ' AND t.status = ?'; $p[] = $status; }
  $st = db()->prepare("SELECT t.id, t.subject, t.project_slug, t.status, t.updated, u.name, u.email FROM tickets t JOIN users u ON u.id = t.user_id WHERE 1=1$w ORDER BY t.updated DESC, t.id DESC LIMIT 500");
  $st->execute($p);
  return array_map(fn($r) => ['id' => (int)$r['id'], 'subject' => $r['subject'], 'project_slug' => $r['project_slug'], 'status' => $r['status'], 'updated' => (int)$r['updated'], 'name' => $r['name'], 'email' => $r['email']], $st->fetchAll());
}

function ticket_get_staff(int $id, ?array $slugs): ?array {
  [$w, $p] = staff_scope($slugs);
  $st = db()->prepare("SELECT t.*, u.name, u.email FROM tickets t JOIN users u ON u.id = t.user_id WHERE t.id = ?$w"); $st->execute(array_merge([$id], $p));
  $t = $st->fetch(); if (!$t) return null;
  return ['id' => (int)$t['id'], 'subject' => $t['subject'], 'project_slug' => $t['project_slug'], 'status' => $t['status'], 'created' => (int)$t['created'],
    'updated' => (int)$t['updated'], 'user_id' => (int)$t['user_id'], 'name' => $t['name'], 'email' => $t['email'], 'msgs' => ticket_msgs($id, true)];
}

function ticket_reply_staff(int $id, string $body, string $author, int $authorId, ?array $slugs): array {
  $body = trim(mb_substr($body, 0, 4000));
  if (mb_strlen($body) < 2) return ['ok' => false, 'msg' => 'Please write your message.'];
  if (!in_array($author, ['admin', 'padmin'], true)) return ['ok' => false, 'msg' => 'Not allowed.'];
  $t = ticket_get_staff($id, $slugs);
  if (!$t) return ['ok' => false, 'msg' => 'Ticket not found.'];
  ticket_msg_add($id, $author, $authorId, $body);
  db()->prepare("UPDATE tickets SET status = 'answered' WHERE id = ?")->execute([$id]);
  mail_send((string)$t['email'], "Reply to your ticket #$id", "Hello {$t['name']},\n\n$body\n\nYou can see the whole conversation and reply here:\nhttps://thesunny.in/desk.html#tickets\n\nthesunny.in support");
  notify((int)$t['user_id'], "Support replied to your ticket #$id", '/desk.html#tickets');
  return ['ok' => true];
}

function ticket_status_staff(int $id, string $status, ?array $slugs): array {
  if (!in_array($status, ['open', 'answered', 'closed'], true)) return ['ok' => false, 'msg' => 'Unknown status.'];
  if (!ticket_get_staff($id, $slugs)) return ['ok' => false, 'msg' => 'Ticket not found.'];
  db()->prepare('UPDATE tickets SET status = ?, updated = ? WHERE id = ?')->execute([$status, now(), $id]);
  return ['ok' => true];
}

// ---- notifications
function notify_link_ok(string $l): bool {
  if ($l === '') return true;
  if (preg_match('/[\s\\\\<>"\']/', $l)) return false;
  if ($l[0] === '/') return !str_starts_with($l, '//');
  return (bool)preg_match('#^https://([a-z0-9-]+\.)?thesunny\.in(/[^\s]*)?$#i', $l);
}

function notify(?int $uid, string $text, string $link = ''): array {
  $text = trim(preg_replace('/\s*[\r\n]+\s*/', ' ', $text));
  if ($text === '' || mb_strlen($text) > 200) return ['ok' => false, 'msg' => 'Text must be 1 to 200 characters.'];
  if (!notify_link_ok($link)) return ['ok' => false, 'msg' => 'Link must be a thesunny.in address.'];
  if ($uid !== null) {
    $st = db()->prepare('SELECT 1 FROM users WHERE id = ?'); $st->execute([$uid]);
    if (!$st->fetchColumn()) return ['ok' => false, 'msg' => 'User not found.'];
  }
  db()->prepare('INSERT INTO notifications (user_id, text, link, created) VALUES (?,?,?,?)')->execute([$uid, $text, $link, now()]);
  return ['ok' => true];
}

const NOTIF_VISIBLE = '(n.user_id = :u OR (n.user_id IS NULL AND n.created >= :c))';

function notifications_mine(array $u): array {
  $st = db()->prepare('SELECT n.id, n.text, n.link, n.created, (r.notification_id IS NOT NULL) AS is_read FROM notifications n
    LEFT JOIN notification_reads r ON r.notification_id = n.id AND r.user_id = :u WHERE ' . NOTIF_VISIBLE . ' ORDER BY n.created DESC, n.id DESC LIMIT 30');
  $st->execute([':u' => $u['id'], ':c' => (int)$u['created_at']]);
  $items = array_map(fn($r) => ['id' => (int)$r['id'], 'text' => $r['text'], 'link' => $r['link'], 'created' => (int)$r['created'], 'read' => (bool)$r['is_read']], $st->fetchAll());
  return ['ok' => true, 'items' => $items, 'unread' => notifications_unread($u)];
}

function notifications_unread(array $u): int {
  $st = db()->prepare('SELECT COUNT(*) FROM notifications n WHERE ' . NOTIF_VISIBLE . ' AND NOT EXISTS (SELECT 1 FROM notification_reads r WHERE r.notification_id = n.id AND r.user_id = :u)');
  $st->execute([':u' => $u['id'], ':c' => (int)$u['created_at']]);
  return (int)$st->fetchColumn();
}

function notifications_read_all(array $u): array {
  db()->prepare('INSERT OR IGNORE INTO notification_reads (user_id, notification_id) SELECT :u, n.id FROM notifications n WHERE ' . NOTIF_VISIBLE)
    ->execute([':u' => $u['id'], ':c' => (int)$u['created_at']]);
  return ['ok' => true];
}
