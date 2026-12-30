<?php
// Approval tokens for the marketing agent (Task 7). Opening a link (act_describe) is read-only; only act_do changes state.
// No HTTP specifics here: the route closures (and the dashboard) call these functions.

const MKT_ACT_TTL = 604800;                       // 7 days
const MKT_ACT_ACTIONS = ['approve', 'changes', 'reject'];

// Selects the workspace an approval link belongs to: absent w is the owner workspace; a member w must be a plain positive
// integer naming an active workspace. False for anything else (the caller answers as for a bad token, touching no DB).
function mkt_act_ws($w): bool {
  if ($w === null || $w === '') { if ($w === '') return false; mkt_ws_use(0); return true; }
  if (!is_string($w) && !is_int($w)) return false;
  $w = (string)$w;
  if (!ctype_digit($w) || strlen($w) > 9 || (int)$w <= 0) return false;
  $st = db()->prepare("SELECT 1 FROM mkt_workspaces WHERE id = ? AND status = 'active'"); $st->execute([(int)$w]);
  if (!$st->fetchColumn()) return false;
  mkt_ws_use((int)$w);
  return true;
}

function act_hash(string $tok): string { return hash('sha256', $tok); }

// Issues one token per action for this version. Older unused tokens of the campaign stop working.
function act_issue(int $version_id): array {
  $db = mkt_db(); $t = now();
  $cid = (int)$db->query('SELECT campaign_id FROM versions WHERE id = ' . (int)$version_id)->fetchColumn();
  if ($cid === 0) throw new RuntimeException('act_issue: unknown version');
  $db->prepare('UPDATE act_tokens SET expires = ? WHERE used_at IS NULL AND expires > ? AND version_id IN (SELECT id FROM versions WHERE campaign_id = ?)')->execute([$t, $t, $cid]);
  $ins = $db->prepare('INSERT INTO act_tokens (hash, version_id, action, expires) VALUES (?,?,?,?)');
  $out = [];
  foreach (MKT_ACT_ACTIONS as $a) {
    $tok = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $ins->execute([act_hash($tok), $version_id, $a, $t + MKT_ACT_TTL]);
    $out[$a] = $tok;
  }
  return $out;
}

function act_row(string $tok): ?array {
  if ($tok === '' || strlen($tok) > 100) return null;
  $st = mkt_db()->prepare('SELECT t.id AS tid, t.action, t.expires, t.used_at, v.id AS vid, v.n, v.status AS vstatus, c.id AS cid, c.name, c.status AS cstatus, c.current_version,
      (SELECT COUNT(*) FROM pieces p WHERE p.version_id = v.id) AS pieces
    FROM act_tokens t JOIN versions v ON v.id = t.version_id JOIN campaigns c ON c.id = v.campaign_id WHERE t.hash = ?');
  $st->execute([act_hash($tok)]);
  return $st->fetch() ?: null;
}

// Read-only. Order: invalid, used, replaced, decided, expired, ready.
function act_describe(string $tok): array {
  $r = act_row($tok);
  if (!$r) return ['ok' => true, 'state' => 'invalid', 'action' => '', 'campaign' => '', 'version' => 0, 'pieces' => 0, 'message' => 'This link is not valid.'];
  $base = ['ok' => true, 'action' => $r['action'], 'campaign' => $r['name'], 'version' => (int)$r['n'], 'pieces' => (int)$r['pieces']];
  $state = function (string $s, string $m) use ($base) { return $base + ['state' => $s, 'message' => $m]; };
  if ($r['used_at'] !== null) return $state('used', 'This link has already been used.');
  if ((int)$r['current_version'] !== (int)$r['n']) return $state('replaced', 'Replaced by v' . (int)$r['current_version'] . '. Please use the buttons in the newer mail.');
  if (in_array($r['cstatus'], ['approved', 'rejected'], true)) return $state('decided', 'This campaign is already ' . $r['cstatus'] . '.');
  if (now() >= (int)$r['expires']) return $state('expired', 'This link has expired.');
  if ($r['vstatus'] !== 'sent') return $state('decided', 'This version is no longer waiting for a decision.');
  $what = ['approve' => 'Approve', 'changes' => 'Request changes to', 'reject' => 'Reject'][$r['action']] ?? $r['action'];
  return $state('ready', "$what {$r['name']} v{$r['n']}?");
}

// Acts only when the token is ready. Never throws for bad input; returns ok=false with the state instead.
// $actor goes to the audit log: 'mkt-mail' for the mailed link, 'admin:<id>' for the dashboard.
function act_do(string $tok, string $note = '', string $ip = '', string $actor = 'mkt-mail'): array {
  $note = trim($note);
  $len = mb_strlen($note);
  $d = act_describe($tok);
  if (!empty($GLOBALS['MKT_ACT_RACE']) && $d['state'] === 'ready') ($GLOBALS['MKT_ACT_RACE'])(); // test hook: simulate a change between check and claim
  if ($d['state'] !== 'ready') return ['ok' => false, 'state' => $d['state'], 'message' => $d['message']];
  $action = $d['action'];
  if ($action === 'changes' && ($len < 3 || $len > 2000)) return ['ok' => false, 'state' => 'ready', 'message' => 'Please describe the changes you want (3 to 2000 characters).'];
  if ($len > 2000) $note = mb_substr($note, 0, 2000);

  $db = mkt_db(); $t = now();
  $db->exec('BEGIN IMMEDIATE');
  try {
    // re-check inside the lock: a newer version, a decision or expiry may have landed since the first check
    $d2 = act_describe($tok);
    if ($d2['state'] !== 'ready') { $db->exec('ROLLBACK'); return ['ok' => false, 'state' => $d2['state'], 'message' => $d2['message']]; }
    $r = act_row($tok);
    // claim the token atomically: a double click or a second scanner loses here
    $claim = $db->prepare('UPDATE act_tokens SET used_at = ?, ip = ? WHERE id = ? AND used_at IS NULL AND expires > ?');
    $claim->execute([$t, $ip, $r['tid'], $t]);
    if ($claim->rowCount() !== 1) { $db->exec('ROLLBACK'); return ['ok' => false, 'state' => 'used', 'message' => 'This link has already been used.']; }
    $db->prepare('UPDATE act_tokens SET used_at = ?, ip = ? WHERE version_id = ? AND used_at IS NULL')->execute([$t, $ip, $r['vid']]);
    $vstatus = ['approve' => 'approved', 'changes' => 'changes_requested', 'reject' => 'rejected'][$action];
    $db->prepare('UPDATE versions SET status = ?, decided_at = ?, decision = ?, note = ? WHERE id = ?')
      ->execute([$vstatus, $t, $action, $note === '' ? null : $note, $r['vid']]);
    if ($action === 'approve') $db->prepare("UPDATE campaigns SET status = 'approved' WHERE id = ?")->execute([$r['cid']]);
    if ($action === 'approve') pub_enqueue((int)$r['vid']);
    if ($action === 'reject') $db->prepare("UPDATE campaigns SET status = 'rejected' WHERE id = ?")->execute([$r['cid']]);
    if ($action === 'changes') job_add('revise', ['version_id' => (int)$r['vid'], 'note' => $note]);
    $db->exec('COMMIT');
  } catch (Throwable $e) { if ($db->inTransaction()) $db->exec('ROLLBACK'); throw $e; }

  // the decision is committed: a busy app.sqlite must not turn it into an error page
  try { audit($actor, 'mkt-' . $action, 'version=' . (int)$r['vid']); } catch (Throwable $e) {
    error_log('mkt act: audit failed: ' . get_class($e));
    try { mkt_event('audit_fail', "Audit entry for v{$r['n']} $action failed (" . get_class($e) . ')', (int)$r['cid']); } catch (Throwable $e2) {}
  }
  $tag = "{$r['name']} v{$r['n']}";
  // member approve: every row by_hand (no platform review approved yet) -> the summary with the files goes out now;
  // otherwise rows are queued and pub_after sends the summary once they are final, as for the owner
  $hand = $action === 'approve' && mkt_ws_current() > 0 && pub_campaign_final((int)$r['cid']);
  // member approve where some rows post and others went by_hand: say both
  $mixed = $action === 'approve' && mkt_ws_current() > 0 && !$hand
    && mkt_row("SELECT 1 FROM publications WHERE campaign_id = ? AND status = 'by_hand' LIMIT 1", [(int)$r['cid']]);
  [$subj, $text, $msg] = match ($action) {
    'approve' => $mixed
      ? ["Approved: $tag", "Approved: $tag. Some pieces are posting to your connected accounts now; the rest are ready to post by hand. You will get a mail with the links and the files.", 'Approved. Some pieces are posting now and the rest are ready to post by hand: you will get a mail with the links and the files.']
      : (!$hand
      ? ["Approved: $tag", "Approved: $tag. Posting to your connected accounts now; you will get a mail with the links.", "Approved. Posting now: you will get a mail with the links."]
      : ["Approved: $tag", "Approved: $tag. Your pieces are ready to post by hand; the next mail has the files.", 'Approved. Your pieces are ready to post by hand: you will get a mail with the files.']),
    'changes' => ["Changes received: $tag", 'Changes received; a new version will follow.', 'Changes received. A new version will follow by mail.'],
    default => ["Rejected: $tag", 'Rejected.', 'Rejected. Thank you.'],
  };
  try { send_notice('AI Marketing Agent – ' . $subj . ' ' . mkt_tag((int)$r['cid'], (int)$r['n']), $text, (int)$r['cid']); } catch (Throwable $e) { // the decision is already stored; record the failure without secrets
    error_log('mkt act: confirmation mail failed: ' . get_class($e));
    mkt_event('notice_fail', 'Confirmation mail failed (' . get_class($e) . ')', (int)$r['cid']);
  }
  if ($hand) {
    try { send_publish_summary((int)$r['cid']); } catch (Throwable $e) {
      error_log('mkt act: publish summary failed: ' . get_class($e));
      try { mkt_event('publish_summary_fail', 'Summary mail failed (' . get_class($e) . ')', (int)$r['cid']); } catch (Throwable $e2) {}
    }
  }
  return ['ok' => true, 'state' => 'done', 'action' => $action, 'message' => $msg];
}
