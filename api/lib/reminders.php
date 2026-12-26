<?php
// Daily reminder mails: 7 days left, 1 day left, just ended. Each once per end date (mail_log key "<kind>:<end>").

function reminders_run(): array {
  if (setting('reminders', 'on') === 'off') return ['sent' => 0];
  $sent = 0; $t = now(); $perProject = trial_mode() === 'project';
  $users = db()->query('SELECT * FROM users WHERE verified_at IS NOT NULL AND blocked = 0')->fetchAll();
  foreach ($users as $u) {
    $end = max((int)$u['trial_ends'], (int)$u['plan_ends']); if (!$end) continue;
    $left = $end - $t;
    $what = ($u['plan_id'] && (int)$u['plan_ends'] === $end) ? 'plan' : 'trial';
    if ($what === 'trial' && $perProject) continue; // project mode: the account trial opens nothing, per-project mails below
    if ($left > 6 * 86400 && $left <= 7 * 86400) [$kind, $subject] = ['7d', "Your thesunny.in $what ends in 7 days"];
    elseif ($left > 0 && $left <= 86400)       [$kind, $subject] = ['1d', "Your thesunny.in $what ends tomorrow"];
    elseif ($left <= 0 && $left > -86400)      [$kind, $subject] = ['expired', 'Your thesunny.in access has ended'];
    else continue;
    $ins = db()->prepare('INSERT OR IGNORE INTO mail_log (user_id, kind, sent_at) VALUES (?,?,?)');
    $ins->execute([$u['id'], "$kind:$end", $t]);
    if (!$ins->rowCount()) continue;
    $body = $kind === 'expired'
      ? "Hi {$u['name']},\n\nYour access to the thesunny.in project demos has ended.\nPick a plan to open them again:\nhttps://thesunny.in/plans.html\n\nThank you for trying them!\n— Sunny Kumar\n"
      : "Hi {$u['name']},\n\nA reminder: your thesunny.in $what ends on " . date('d M Y', $end) . ".\nTo keep using the project demos, choose a plan:\nhttps://thesunny.in/plans.html\n\nYour desk: https://thesunny.in/desk.html\n— Sunny Kumar\n";
    if (mail_send($u['email'], $subject, $body)) $sent++;
  }
  if ($perProject) $sent += reminders_projects($t);
  return ['sent' => $sent];
}

// Project mode: one mail per trial subscription and window; mail_log kind "<7d|1d|expired>:<slug>:<ends>".
function reminders_projects(int $t): int {
  $sent = 0;
  $rows = db()->query("SELECT s.*, u.name, u.email, p.title FROM subscriptions s JOIN users u ON u.id = s.user_id JOIN projects p ON p.slug = s.project_slug
    WHERE s.status IN ('trial','expired') AND u.verified_at IS NOT NULL AND u.blocked = 0")->fetchAll();
  foreach ($rows as $r) {
    $end = (int)$r['ends']; $left = $end - $t;
    if ($left > 6 * 86400 && $left <= 7 * 86400)  [$kind, $subject] = ['7d', "Your {$r['title']} trial ends in 7 days"];
    elseif ($left > 0 && $left <= 86400)        [$kind, $subject] = ['1d', "Your {$r['title']} trial ends tomorrow"];
    elseif ($left <= 0 && $left > -86400)       [$kind, $subject] = ['expired', "Your {$r['title']} trial has ended"];
    else continue;
    $ins = db()->prepare('INSERT OR IGNORE INTO mail_log (user_id, kind, sent_at) VALUES (?,?,?)');
    $ins->execute([$r['user_id'], "$kind:{$r['project_slug']}:$end", $t]);
    if (!$ins->rowCount()) continue;
    $body = $kind === 'expired'
      ? "Hi {$r['name']},

Your free trial of {$r['title']} has ended.
Pick a plan to open it again:
https://thesunny.in/plans.html
— Sunny Kumar
"
      : "Hi {$r['name']},

A reminder: your {$r['title']} trial ends on " . date('d M Y', $end) . ".
To keep using it, choose a plan:
https://thesunny.in/plans.html

Your desk: https://thesunny.in/desk.html
— Sunny Kumar
";
    if (mail_send($r['email'], $subject, $body)) $sent++;
  }
  return $sent;
}
