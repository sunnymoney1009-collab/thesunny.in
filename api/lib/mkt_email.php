<?php
// Marketing agent mail to the owner: plain-text notices and the HTML approval mail.

const MKT_MAIL_FROM = 'marketing-agent@thesunny.in';
const MKT_MAIL_NAME = 'Sunny AI Marketing Agent';

function mkt_owner_emails(): array {
  $all = array_map('trim', explode(',', (string)mkt_setting('owner_emails', '')));
  return array_values(array_filter($all, fn($a) => $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)));
}

// Who receives agent mail: the owner list for workspace 0; for a member only the workspace user's verified registered email.
function mkt_notice_to(): array {
  $w = mkt_ws_current();
  if ($w === 0) return mkt_owner_emails();
  $uid = mkt_ws_user($w);
  if ($uid === null) return [];
  $st = db()->prepare('SELECT email, verified_at FROM users WHERE id = ?'); $st->execute([$uid]); $u = $st->fetch();
  if (!$u || $u['verified_at'] === null || !filter_var((string)$u['email'], FILTER_VALIDATE_EMAIL)) return [];
  return [(string)$u['email']];
}
// From display name: fixed for workspace 0; "<brand> via Sunny AI" for a member, with no header-breaking characters.
function mkt_mail_from_name(): string {
  if (mkt_ws_current() === 0) return MKT_MAIL_NAME;
  $n = trim((string)preg_replace('/\s+/u', ' ', str_replace(["\r", "\n", '"', '<', '>'], ' ', (string)mkt_brand()['name'])));
  $n = trim(mb_substr($n, 0, 60));
  return ($n === '' ? MKT_MAIL_NAME : $n) . ' via Sunny AI';
}
// Subject tag that routes a reply back to its version.
function mkt_tag(int $cid, int $n): string { $w = mkt_ws_current(); return $w === 0 ? "[MA-{$cid}v{$n}]" : "[MA{$w}-{$cid}v{$n}]"; }
// Approval link: workspace 0 keeps the original link; a member link names its workspace.
function mkt_act_url(string $tok): string { $w = mkt_ws_current(); return $w === 0 ? MKT_ACT_URL . $tok : "https://thesunny.in/marketing-agent/act.html?w=$w&t=$tok"; }

// Owner notices: clarification, approval hint, stale reply, budget, failure, confirmations. True when at least one owner got it.
function send_notice(string $subject, string $text, ?int $campaign_id = null): bool {
  $sent = 0;
  foreach (mkt_notice_to() as $to) if (mail_send($to, $subject, $text, null, mkt_mail_from_name(), MKT_MAIL_FROM)) $sent++;
  mkt_event('notice', $subject, $campaign_id);
  return $sent > 0;
}

const MKT_SOURCE_LABELS = ['site' => 'website', 'social' => 'old posts (style)', 'manual' => 'my data'];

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
  $member = mkt_ws_current() !== 0; $brandName = $member ? trim((string)mkt_brand()['name']) : '';
  if ($member && $brandName === '') $brandName = MKT_MAIL_NAME; // same fallback as mkt_mail_from_name
  $media = mkt_ws_media_url_base() . $c['media_key'] . '/';
  $platforms = implode(', ', array_map(fn($p) => ucfirst(trim($p)), array_filter(explode(',', (string)$c['platforms']), fn($p) => trim($p) !== '')));
  $title = "{$c['name']} (v{$v['n']})";
  $links = [[$tok['approve'], 'APPROVE', '#1E6BFF'], [$tok['changes'], 'REQUEST CHANGES', '#7C5CFF'], [$tok['reject'], 'REJECT', '#0B1B3F']];
  $footer = 'Reply to this mail with changes, or press a button. Nothing is posted until you press APPROVE.';
  $notice = 'Attachments in your mail were not used.';
  $sources = implode(', ', array_map(fn($s) => MKT_SOURCE_LABELS[$s], mkt_brief_sources(json_decode((string)$v['brief_json'], true) ?: [])));
  $changed = (int)$v['n'] > 1 && trim((string)$v['summary']) !== '';

  $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
    . '<body style="margin:0;padding:0;background:#f3f5fa;font-family:Arial,Helvetica,sans-serif;color:#0B1B3F">'
    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#f3f5fa"><tr><td align="center" style="padding:16px 8px">'
    . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff">'
    . '<tr><td bgcolor="#0B1B3F" style="background:#0B1B3F;color:#ffffff;padding:18px 20px;font-size:13px">' . ($member ? $h($brandName) . ' · Content Ready for Approval' : 'AI Marketing Agent &middot; Content Ready for Approval')
    . '<div style="font-size:22px;font-weight:bold;margin-top:6px">' . $h($title) . '</div></td></tr>'
    . '<tr><td style="padding:16px 20px;font-size:14px;line-height:1.5">'
    . '<b>Objective:</b> ' . $h((string)$c['objective']) . '<br><b>Audience:</b> ' . $h((string)$c['audience'])
    . '<br><b>Platforms:</b> ' . $h($platforms) . '<br><b>Sources:</b> ' . $h($sources) . '<br><b>Version:</b> v' . (int)$v['n']
    . ($changed ? '<br><b>What changed:</b> ' . $h((string)$v['summary']) : '')
    . ($ignored ? '<p style="margin:12px 0 0;padding:8px 10px;background:#fff6e0;color:#7a5200">' . $notice . '</p>' : '')
    . '</td></tr>';
  $text = ($member ? "$brandName - " : 'AI Marketing Agent - ') . "Content Ready for Approval\n$title\n\nObjective: {$c['objective']}\nAudience: {$c['audience']}\nPlatforms: $platforms\nSources: $sources\nVersion: v{$v['n']}\n";
  if ($changed) $text .= "What changed: {$v['summary']}\n";
  if ($ignored) $text .= "\n$notice\n";

  foreach ($pieces as $i => $p) {
    $f = json_decode((string)$p['files_json'], true); if (!is_array($f)) $f = [];
    $label = mkt_format_label((string)$p['format']);
    $thumb = (string)($f['thumb'] ?? $f['image'] ?? '');
    $video = (string)($f['video'] ?? '');
    $fl = mkt_flags_list($p['flags_json'] ?? '[]');
    $flags = $fl ? '⚠ Check this: ' . implode(', ', $fl) . ' (not found in your website or My Data)' : '';
    $slot = mkt_slot_label($p['slot_at'] !== null ? (int)$p['slot_at'] : null);
    $html .= '<tr><td style="padding:14px 20px;border-top:1px solid #e3e7f0"><div style="font-size:16px;font-weight:bold;color:#1E6BFF">' . $h($label) . '</div>'
      . '<div style="font-size:12px;color:#667">' . $h((string)$p['format']) . '</div>'
      . ($thumb !== '' ? '<img src="' . $h($media . $thumb) . '" width="280" alt="' . $h("$label preview") . '" style="display:block;width:280px;max-width:100%;height:auto;margin:8px 0;border:0">' : '')
      . '<div style="font-size:14px;line-height:1.5;margin:6px 0">' . nl2br($h((string)$p['caption']), false) . '</div>'
      . ($p['hashtags'] !== '' ? '<div style="font-size:13px;color:#7C5CFF">' . $h((string)$p['hashtags']) . '</div>' : '')
      . ($flags !== '' ? '<div style="font-size:13px;margin-top:6px;padding:6px 8px;background:#fff6e0;color:#7a5200">' . $h($flags) . '</div>' : '')
      . ($slot !== '' ? '<div style="font-size:13px;margin-top:6px"><b>Suggested:</b> ' . $h($slot) . '</div>' : '')
      . ($video !== '' ? '<div style="margin-top:6px"><a href="' . $h($media . $video) . '" style="color:#1E6BFF;font-weight:bold">Watch video</a></div>' : '')
      . '</td></tr>';
    $text .= "\n--- " . ($i + 1) . ". $label ---\n" . $p['caption'] . "\n" . ($p['hashtags'] !== '' ? $p['hashtags'] . "\n" : '')
      . ($flags !== '' ? "$flags\n" : '') . ($slot !== '' ? "Suggested: $slot\n" : '') . ($thumb !== '' ? 'Preview: ' . $media . $thumb . "\n" : '') . ($video !== '' ? 'Watch video: ' . $media . $video . "\n" : '');
  }

  $html .= '<tr><td style="padding:18px 20px;border-top:1px solid #e3e7f0"><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">';
  foreach ($links as [$t, $lab, $col]) {
    $html .= '<tr><td align="center" style="padding:5px 0"><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"><tr>'
      . '<td align="center" bgcolor="' . $col . '" style="background:' . $col . ';border-radius:6px"><a href="' . $h(mkt_act_url($t)) . '" style="display:block;padding:14px 10px;color:#ffffff;font-size:15px;font-weight:bold;text-decoration:none">' . $lab . '</a></td></tr></table></td></tr>';
  }
  $html .= '</table></td></tr><tr><td style="padding:14px 20px;font-size:12px;color:#556;background:#f3f5fa">' . $footer . '</td></tr></table></td></tr></table></body></html>';
  $text .= "\n";
  foreach ($links as [$t, $lab]) $text .= "$lab: " . mkt_act_url($t) . "\n";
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
  $owners = mkt_notice_to();
  if (!$owners) { mkt_event('approval_fail', "v{$v['n']}: no recipient email available", (int)$c['id']); throw new RuntimeException('send_approval: no owner email'); }
  $st = $db->prepare('SELECT * FROM pieces WHERE version_id = ? ORDER BY slot_at, id'); $st->execute([$version_id]); $pieces = $st->fetchAll();
  $st = $db->prepare('SELECT COALESCE(MAX(attachments_ignored), 0) FROM mails WHERE campaign_id = ?'); $st->execute([$c['id']]);
  $ignored = (int)$st->fetchColumn() > 0;
  $tok = act_issue($version_id);
  [$html, $text] = mkt_approval_body($c, $v, $pieces, $tok, $ignored);
  $subject = 'AI Marketing Agent – Content Ready for Approval ' . mkt_tag((int)$c['id'], (int)$v['n']);
  $first = null;
  foreach ($owners as $to) {
    $id = mail_send_html($to, $subject, $html, $text, ['from' => MKT_MAIL_FROM, 'from_name' => mkt_mail_from_name()]);
    if ($id !== null && $first === null) $first = $id;
  }
  if ($first === null) { mkt_event('approval_fail', "v{$v['n']}: every send failed", (int)$c['id']); throw new RuntimeException('send_approval: all sends failed'); }
  $db->prepare("UPDATE versions SET status = 'sent', sent_at = ?, message_id = ? WHERE id = ? AND status = 'rendering'")->execute([now(), $first, $version_id]);
  mkt_event('approval_sent', "v{$v['n']} sent to " . count($owners) . ' owner(s)', (int)$c['id']);
}

// ---------- Phase 2: publish summary, "now posted" and reconnect mails ----------

const MKT_PUB_PLATFORM_LABEL = ['meta' => 'Facebook/Instagram', 'google' => 'YouTube'];

function pub_target_label(string $format): string {
  return isset(MKT_PUB_TARGETS[$format]) ? mkt_format_label($format) : ucfirst(str_replace('_', ' ', $format));
}
function mkt_pub_status_label(array $r): string {
  if ($r['status'] === 'failed' && str_starts_with((string)$r['note'], MKT_PUB_SAVED_FAIL)) return 'Posted (status not saved, do not Retry)';
  if ($r['status'] === 'failed' && (str_starts_with((string)$r['note'], MKT_PUB_MAYBE) || str_starts_with((string)$r['note'], MKT_PUB_INTERRUPTED))) return 'Check before Retry';
  return ['posted' => 'Posted', 'failed' => 'Failed', 'skipped' => 'Skipped', 'cancelled' => 'Cancelled', 'by_hand' => 'Post by hand'][$r['status']] ?? ucfirst((string)$r['status']);
}

// Sends the summary once, when every row is final. publish_summary_at is set only after a mail went out.
// Never lists container_id, remote ids or any token: only target, status, permalink and the note.
function send_publish_summary(int $campaign_id): void {
  $c = mkt_row('SELECT * FROM campaigns WHERE id = ?', [$campaign_id]);
  if (!$c || $c['publish_summary_at'] !== null) return;
  $rows = pub_rows($campaign_id);
  if (!$rows) return;
  $n = (int)$c['current_version'];
  $posted = count(array_filter($rows, fn($r) => $r['status'] === 'posted'));
  $done = count(array_filter($rows, fn($r) => in_array($r['status'], ['posted', 'by_hand'], true)));
  $by_hand = count(array_filter($rows, fn($r) => $r['status'] === 'by_hand'));
  // a member summary says Posted when anything posted, Ready to post by hand when a row is by_hand, else Not posted
  $member = mkt_ws_current() > 0;
  $word = $member ? ($posted > 0 ? 'Posted' : ($by_hand > 0 ? 'Ready to post by hand' : 'Not posted'))
    : ($done === count($rows) ? 'Posted' : ($posted > 0 ? 'Partly posted' : 'Not posted'));
  $subject = "AI Marketing Agent – $word: {$c['name']} " . mkt_tag((int)$c['id'], $n);
  $text = ($member && $posted === 0 ? ($by_hand > 0 ? "Your pieces for {$c['name']} are ready to post by hand."
      : "Your pieces for {$c['name']} could not be posted. Connect the account in the Connections tab of your dashboard, then press Retry on each piece.")
    : "Posting finished for {$c['name']}.") . "\n\n";
  $html = '<h2 style="margin:0 0 12px">' . $word . ': ' . mkt_h($c['name']) . '</h2><ul style="padding-left:18px">';
  $hand = [];
  foreach ($rows as $r) {
    $label = pub_target_label((string)$r['format']); $st = mkt_pub_status_label($r);
    $note = trim((string)($r['note'] ?: ($r['status'] === 'failed' ? $r['error'] : '')));
    $link = (string)$r['permalink'];
    $text .= "- $label: $st" . ($link !== '' ? " $link" : '') . ($note !== '' ? " ($note)" : '') . "\n";
    $html .= '<li><b>' . mkt_h($label) . '</b>: ' . mkt_h($st) . ($link !== '' ? ' <a href="' . mkt_h($link) . '">' . mkt_h($link) . '</a>' : '')
      . ($note !== '' ? ' <i>(' . mkt_h($note) . ')</i>' : '') . '</li>';
    if ($r['status'] === 'by_hand') $hand[] = [$r, $label];
  }
  $html .= '</ul>';
  if ($hand) {
    $text .= "\nPost by hand:\n"; $html .= '<h3>Post by hand</h3><ul style="padding-left:18px">';
    foreach ($hand as [$r, $label]) {
      $pc = mkt_row('SELECT caption, files_json FROM pieces WHERE id = ?', [$r['piece_id']]) ?: [];
      $urls = mkt_piece_urls((string)$c['media_key'], (string)($pc['files_json'] ?? ''));
      $flat = array_values(array_filter(array_merge(array_filter($urls, 'is_string'), (array)($urls['slides'] ?? [])), 'is_string'));
      $cap = trim((string)($pc['caption'] ?? ''));
      $text .= "- $label" . ($cap !== '' ? ": $cap" : '') . "\n";
      $html .= '<li><b>' . mkt_h($label) . '</b>' . ($cap !== '' ? '<br>' . nl2br(mkt_h($cap)) : '');
      foreach ($flat as $u) { $text .= "  $u\n"; $html .= '<br><a href="' . mkt_h($u) . '">' . mkt_h($u) . '</a>'; }
      $html .= '</li>';
    }
    $html .= '</ul>';
  }
  $sent = 0;
  foreach (mkt_notice_to() as $to) if (mail_send_html($to, $subject, $html, $text, ['from' => MKT_MAIL_FROM, 'from_name' => mkt_mail_from_name()]) !== null) $sent++;
  if (!$sent) { mkt_event('publish_summary_fail', 'no summary mail could be sent', $campaign_id); return; }
  mkt_db()->prepare('UPDATE campaigns SET publish_summary_at = ? WHERE id = ? AND publish_summary_at IS NULL')->execute([now(), $campaign_id]);
  mkt_event('publish_summary', 'summary sent', $campaign_id);
}

// Short mail when a row posts after the summary already went out (Retry).
function send_publish_late(int $pub_id): void {
  $r = mkt_row('SELECT b.*, p.format, c.name FROM publications b JOIN pieces p ON p.id = b.piece_id JOIN campaigns c ON c.id = b.campaign_id WHERE b.id = ?', [$pub_id]);
  if (!$r || $r['status'] !== 'posted') return;
  $text = pub_target_label((string)$r['format']) . " is now posted for {$r['name']}.\n" . ($r['permalink'] ? $r['permalink'] . "\n" : '')
    . ($r['note'] ? "Note: {$r['note']}\n" : '');
  send_notice("AI Marketing Agent – Now posted: {$r['name']}", $text, (int)$r['campaign_id']);
}

// Owner: reconnect under Settings. Member: send_notice mails the member address; they reconnect under Connections.
function send_reconnect(string $p, string $err): bool {
  $name = MKT_PUB_PLATFORM_LABEL[$p] ?? ucfirst($p);
  $member = mkt_ws_current() > 0;
  $where = $member ? 'Reconnect it on your dashboard under Connections' : 'Reconnect it in the marketing dashboard under Settings';
  $text = "The $name connection stopped working, so posting to it failed.\n\nReason: " . mb_substr(mkt_redact($err), 0, 300)
    . "\n\n$where, then press Retry on the failed posts.\n\nYou get this mail at most once a day per platform.";
  return send_notice("AI Marketing Agent – reconnect $name " . ($member ? 'in Connections' : 'in Settings'), $text, null);
}
