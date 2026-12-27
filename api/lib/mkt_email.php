<?php
// Marketing agent mail to the owner: plain-text notices and the HTML approval mail.

const MKT_MAIL_FROM = 'marketing-agent@thesunny.in';
const MKT_MAIL_NAME = 'Sunny AI Marketing Agent';

function mkt_owner_emails(): array {
  $all = array_map('trim', explode(',', (string)mkt_setting('owner_emails', '')));
  return array_values(array_filter($all, fn($a) => $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)));
}

// Owner notices: clarification, approval hint, stale reply, budget, failure, confirmations. True when at least one owner got it.
function send_notice(string $subject, string $text, ?int $campaign_id = null): bool {
  $sent = 0;
  foreach (mkt_owner_emails() as $to) if (mail_send($to, $subject, $text, null, MKT_MAIL_NAME, MKT_MAIL_FROM)) $sent++;
  mkt_event('notice', $subject, $campaign_id);
  return $sent > 0;
}

const MKT_MEDIA_URL = 'https://thesunny.in/mkt-media/';
const MKT_ACT_URL = 'https://thesunny.in/marketing-agent/act.html?t=';

function mkt_format_label(string $format): string {
  $pf = ['fb' => 'Facebook', 'ig' => 'Instagram', 'yt' => 'YouTube'][substr($format, 0, 2)] ?? '';
  $kind = ['post' => 'Post', 'carousel' => 'Carousel', 'reel' => 'Reel', 'story' => 'Story', 'short' => 'Short', 'video' => 'Video'][substr($format, 3)] ?? ucfirst(substr($format, 3));
  return trim("$pf $kind");
}
function mkt_slot_label(?int $ts): string {
  if (!$ts) return '';
  return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('D j M Y, g:i A') . ' IST';
}
function mkt_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// Builds [html, text] for the approval mail of a version.
function mkt_approval_body(array $c, array $v, array $pieces, array $tok, bool $ignored): array {
  $h = 'mkt_h';
  $media = MKT_MEDIA_URL . $c['media_key'] . '/';
  $platforms = implode(', ', array_map(fn($p) => ucfirst(trim($p)), array_filter(explode(',', (string)$c['platforms']), fn($p) => trim($p) !== '')));
  $title = "{$c['name']} (v{$v['n']})";
  $links = [[$tok['approve'], 'APPROVE', '#1E6BFF'], [$tok['changes'], 'REQUEST CHANGES', '#7C5CFF'], [$tok['reject'], 'REJECT', '#0B1B3F']];
  $footer = 'Reply to this mail with changes, or press a button. Nothing is posted until you press APPROVE.';
  $notice = 'Attachments in your mail were not used.';
  $changed = (int)$v['n'] > 1 && trim((string)$v['summary']) !== '';

  $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
    . '<body style="margin:0;padding:0;background:#f3f5fa;font-family:Arial,Helvetica,sans-serif;color:#0B1B3F">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f3f5fa"><tr><td align="center" style="padding:16px 8px">'
    . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff">'
    . '<tr><td bgcolor="#0B1B3F" style="background:#0B1B3F;color:#ffffff;padding:18px 20px;font-size:13px">AI Marketing Agent &middot; Content Ready for Approval'
    . '<div style="font-size:22px;font-weight:bold;margin-top:6px">' . $h($title) . '</div></td></tr>'
    . '<tr><td style="padding:16px 20px;font-size:14px;line-height:1.5">'
    . '<b>Objective:</b> ' . $h((string)$c['objective']) . '<br><b>Audience:</b> ' . $h((string)$c['audience'])
    . '<br><b>Platforms:</b> ' . $h($platforms) . '<br><b>Version:</b> v' . (int)$v['n']
    . ($changed ? '<br><b>What changed:</b> ' . $h((string)$v['summary']) : '')
    . ($ignored ? '<p style="margin:12px 0 0;padding:8px 10px;background:#fff6e0;color:#7a5200">' . $notice . '</p>' : '')
    . '</td></tr>';
  $text = "AI Marketing Agent - Content Ready for Approval\n$title\n\nObjective: {$c['objective']}\nAudience: {$c['audience']}\nPlatforms: $platforms\nVersion: v{$v['n']}\n";
  if ($changed) $text .= "What changed: {$v['summary']}\n";
  if ($ignored) $text .= "\n$notice\n";

  foreach ($pieces as $i => $p) {
    $f = json_decode((string)$p['files_json'], true); if (!is_array($f)) $f = [];
    $label = mkt_format_label((string)$p['format']);
    $thumb = (string)($f['thumb'] ?? $f['image'] ?? '');
    $video = (string)($f['video'] ?? '');
    $slot = mkt_slot_label($p['slot_at'] !== null ? (int)$p['slot_at'] : null);
    $html .= '<tr><td style="padding:14px 20px;border-top:1px solid #e3e7f0"><div style="font-size:16px;font-weight:bold;color:#1E6BFF">' . $h($label) . '</div>'
      . '<div style="font-size:12px;color:#667">' . $h((string)$p['format']) . '</div>'
      . ($thumb !== '' ? '<img src="' . $h($media . $thumb) . '" width="280" alt="' . $h("$label preview") . '" style="display:block;width:280px;max-width:100%;height:auto;margin:8px 0;border:0">' : '')
      . '<div style="font-size:14px;line-height:1.5;margin:6px 0">' . nl2br($h((string)$p['caption']), false) . '</div>'
      . ($p['hashtags'] !== '' ? '<div style="font-size:13px;color:#7C5CFF">' . $h((string)$p['hashtags']) . '</div>' : '')
      . ($slot !== '' ? '<div style="font-size:13px;margin-top:6px"><b>Suggested:</b> ' . $h($slot) . '</div>' : '')
      . ($video !== '' ? '<div style="margin-top:6px"><a href="' . $h($media . $video) . '" style="color:#1E6BFF;font-weight:bold">Watch video</a></div>' : '')
      . '</td></tr>';
    $text .= "\n--- " . ($i + 1) . ". $label ---\n" . $p['caption'] . "\n" . ($p['hashtags'] !== '' ? $p['hashtags'] . "\n" : '')
      . ($slot !== '' ? "Suggested: $slot\n" : '') . ($thumb !== '' ? 'Preview: ' . $media . $thumb . "\n" : '') . ($video !== '' ? 'Watch video: ' . $media . $video . "\n" : '');
  }

  $html .= '<tr><td style="padding:18px 20px;border-top:1px solid #e3e7f0"><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">';
  foreach ($links as [$t, $lab, $col]) {
    $html .= '<tr><td align="center" style="padding:5px 0"><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"><tr>'
      . '<td align="center" bgcolor="' . $col . '" style="background:' . $col . ';border-radius:6px"><a href="' . MKT_ACT_URL . $h($t) . '" style="display:block;padding:14px 10px;color:#ffffff;font-size:15px;font-weight:bold;text-decoration:none">' . $lab . '</a></td></tr></table></td></tr>';
  }
  $html .= '</table></td></tr><tr><td style="padding:14px 20px;font-size:12px;color:#556;background:#f3f5fa">' . $footer . '</td></tr></table></td></tr></table></body></html>';
  $text .= "\n";
  foreach ($links as [$t, $lab]) $text .= "$lab: " . MKT_ACT_URL . $t . "\n";
  $text .= "\n$footer\n";
  return [$html, $text];
}

// Sends the approval mail for a freshly rendered version. Throws RuntimeException when nothing could be sent (the job retries).
function send_approval(int $version_id): void {
  $db = mkt_db();
  $st = $db->prepare('SELECT * FROM versions WHERE id = ?'); $st->execute([$version_id]); $v = $st->fetch();
  if (!$v) throw new RuntimeException('send_approval: unknown version');
  $st = $db->prepare('SELECT * FROM campaigns WHERE id = ?'); $st->execute([$v['campaign_id']]); $c = $st->fetch();
  if (!$c || (int)$c['current_version'] !== (int)$v['n'] || $v['status'] !== 'rendering') {
    mkt_event('approval_skip', "v{$v['n']} not current or not rendering (status {$v['status']})", (int)$v['campaign_id']);
    return;
  }
  $owners = mkt_owner_emails();
  if (!$owners) { mkt_event('approval_fail', "v{$v['n']}: no owner email configured", (int)$c['id']); throw new RuntimeException('send_approval: no owner email'); }
  $st = $db->prepare('SELECT * FROM pieces WHERE version_id = ? ORDER BY slot_at, id'); $st->execute([$version_id]); $pieces = $st->fetchAll();
  $st = $db->prepare('SELECT COALESCE(MAX(attachments_ignored), 0) FROM mails WHERE campaign_id = ?'); $st->execute([$c['id']]);
  $ignored = (int)$st->fetchColumn() > 0;
  $tok = act_issue($version_id);
  [$html, $text] = mkt_approval_body($c, $v, $pieces, $tok, $ignored);
  $subject = "AI Marketing Agent – Content Ready for Approval [MA-{$c['id']}v{$v['n']}]";
  $first = null;
  foreach ($owners as $to) {
    $id = mail_send_html($to, $subject, $html, $text, ['from' => MKT_MAIL_FROM, 'from_name' => MKT_MAIL_NAME]);
    if ($id !== null && $first === null) $first = $id;
  }
  if ($first === null) { mkt_event('approval_fail', "v{$v['n']}: every send failed", (int)$c['id']); throw new RuntimeException('send_approval: all sends failed'); }
  $db->prepare("UPDATE versions SET status = 'sent', sent_at = ?, message_id = ? WHERE id = ? AND status = 'rendering'")->execute([now(), $first, $version_id]);
  mkt_event('approval_sent', "v{$v['n']} sent to " . count($owners) . ' owner(s)', (int)$c['id']);
}
