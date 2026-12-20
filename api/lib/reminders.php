<?php
// Daily reminder mails: 7 days left, 1 day left, just ended. Each once per end date (mail_log key "<kind>:<end>").

function reminders_run(): array {
  if (setting('reminders', 'on') === 'off') return ['sent' => 0];
  $sent = 0; $t = now();
  $users = db()->query('SELECT * FROM users WHERE verified_at IS NOT NULL AND blocked = 0')->fetchAll();
  foreach ($users as $u) {
    $end = max((int)$u['trial_ends'], (int)$u['plan_ends']); if (!$end) continue;
    $left = $end - $t;
    $what = ($u['plan_id'] && (int)$u['plan_ends'] === $end) ? 'plan' : 'trial';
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
  return ['sent' => $sent];
}
