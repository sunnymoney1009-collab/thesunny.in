<?php
// Marketing agent mail ingest: only authenticated mail from the owner (workspace 0) or a verified member (their own workspace) is acted on. Times via now().

const MKT_CMD_PER_DAY = 10;
const MKT_REPLY_PER_DAY = 20;
const MKT_MEMBER_CMD_PER_DAY = 20; // per member workspace, shared by mailed commands and the dashboard "New campaign"

// Out-of-office, bounces and list mail (RFC 3834 Auto-Submitted, Precedence, X-Autoreply / X-Autorespond): never acted on, so no mail loop.
function mkt_is_auto(array $headers): bool {
  foreach ((array)($headers['auto-submitted'] ?? []) as $v) if (strtolower(trim(explode(';', (string)$v)[0])) !== 'no') return true;
  foreach ((array)($headers['precedence'] ?? []) as $v) if (in_array(strtolower(trim((string)$v)), ['bulk', 'junk', 'auto_reply', 'list'], true)) return true;
  return isset($headers['x-autoreply']) || isset($headers['x-autorespond']);
}

// From header -> the one address in it, lower-case; '' when it holds a comment, more than one address or a stray quote.
// A quoted display name may contain anything ("Sunny (Work), Owner" <a@b>).
function mkt_addr(string $from): string {
  $s = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $from);
  if ($s === null || str_contains($s, '(') || str_contains($s, ')') || substr_count($s, '"') % 2 !== 0 || preg_match('/"[^"]/', str_replace('""', '', $s))) return '';
  $s = str_replace('""', ' ', $s);
  if (str_contains($s, ',') || str_contains($s, ';') || substr_count($s, '@') !== 1) return '';
  $n = preg_match_all('/<([^<>]*)>/', $s, $m);
  if ($n > 1 || substr_count($s, '<') !== $n || substr_count($s, '>') !== $n) return '';
  $addr = trim($n === 1 ? $m[1][0] : $s);
  if (preg_match('/\s/', $addr)) return '';
  return strtolower($addr);
}

// Header value without "quoted strings" and (comments), which may hold anything (also ';' and fake results).
function mkt_hdr_clean(string $v): string {
  $v = (string)preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $v);
  for ($i = 0; $i < 10; $i++) { $n = (string)preg_replace('/\([^()]*\)/', ' ', $v); if ($n === $v) break; $v = $n; }
  return $v;
}

// Owner mail sent through our own Mailcow with SMTP AUTH (465/587) gets no Authentication-Results (rspamd skips
// authenticated mail). It is trusted only when the top hops, which our server writes, show it:
//   Return-Path (dovecot, = envelope sender) is the owner;
//   Received #1 is dovecot's LMTP hop with (envelope-from <owner>);
//   Received #2 is exactly Mailcow's anonymized submission line "from [127.0.0.1] (localhost [127.0.0.1]) by localhost
//   (Mailerdaemon) with ESMTPSA id ...". Mail from the internet (port 25, no AUTH) always has postfix's own
//   "with ESMTP(S)" line there, and Mailcow (reject_authenticated_sender_login_mismatch) lets a logged-in user use
//   only their own address as envelope sender. Setting trust_local_submit = 0 turns this off.
function mkt_local_submit_ok(string $addr, array $headers): bool {
  if ((string)mkt_setting('trust_local_submit', '1') !== '1') return false;
  $rp = array_values((array)($headers['return-path'] ?? []));
  if (!$rp || strtolower(trim((string)$rp[0], " \t<>")) !== $addr) return false;
  $rc = array_values((array)($headers['received'] ?? []));
  if (count($rc) < 2) return false;
  $lmtp = preg_replace('/\s+/', ' ', (string)$rc[0]); $sub = preg_replace('/\s+/', ' ', (string)$rc[1]);
  if (!preg_match('/\swith LMTP\b/i', $lmtp) || !preg_match('/\(envelope-from <([^<>\s]+)>\)/i', $lmtp, $m) || strtolower($m[1]) !== $addr) return false;
  return (bool)preg_match('/^from \[127\.0\.0\.1\] \(localhost \[127\.0\.0\.1\]\) by localhost \(Mailerdaemon\) with ESMTPSA id [0-9A-Za-z]+ /', trim($sub) . ' ');
}

// Workspace 0's owner addresses, lower-case, as the sender check and the router read them.
function mkt_owner_addrs(): array { return array_filter(array_map('trim', explode(',', strtolower((string)mkt_setting('owner_emails', ''))))); }

// The allowed sender list: owner_emails for workspace 0, the member's verified registered email for w > 0.
// Local-submit trust is for workspace 0 only.
function mkt_sender_ok(string $from, array $headers): array {
  $addr = mkt_addr($from);
  $w = mkt_ws_current();
  $allowed = $w === 0 ? mkt_owner_addrs() : array_map(fn($e) => strtolower(trim((string)$e)), mkt_notice_to());
  if ($addr === '' || !in_array($addr, $allowed, true)) return ['ok' => false, 'reason' => 'not_owner'];
  if ($w === 0 && mkt_local_submit_ok($addr, $headers)) return ['ok' => true, 'reason' => 'ok'];
  return mkt_mail_auth_ok($addr, $headers) ? ['ok' => true, 'reason' => 'ok'] : ['ok' => false, 'reason' => 'no_auth'];
}

// $headers: lower-case header name => array of values, topmost (added last by our server) first.
// Only the topmost Authentication-Results (with our authserv-id) and topmost X-Spamd-Result are trusted.
// Any dmarc result other than pass rejects; dmarc=pass (header.from) or dkim=pass (header.d) must name the From domain.
function mkt_mail_auth_ok(string $addr, array $headers): bool {
  $domain = substr($addr, strrpos($addr, '@') + 1);
  $ar =array_values((array)($headers['authentication-results'] ?? []));
  $top = isset($ar[0]) ? mkt_hdr_clean((string)$ar[0]) : '';
  $segs = explode(';', $top);
  $id = strtolower(trim((string)array_shift($segs)));
  $pass = false;
  if ($top !== '' && $id === strtolower((string)mkt_setting('auth_serv_id', 'mail.thesunny.in'))) {
    foreach ($segs as $seg) {
      $seg = trim($seg);
      if (preg_match('/^dmarc\s*=\s*([a-z]+)/i', $seg, $r)) {
        if (strtolower($r[1]) !== 'pass') return false;
        if (preg_match('/\sheader\.from\s*=\s*([^\s;]+)/i', $seg, $m) && strtolower($m[1]) === $domain) $pass = true;
      } elseif (preg_match('/^dkim\s*=\s*pass\b/i', $seg) && preg_match('/\sheader\.d\s*=\s*([^\s;]+)/i', $seg, $m) && strtolower($m[1]) === $domain) $pass = true;
    }
  }
  if ($pass) return true;
  // rspamd fallback: the symbol itself (start of the list or after ';'), for the From domain; never a copy inside another symbol's options
  $sp = array_values((array)($headers['x-spamd-result'] ?? []));
  $s = isset($sp[0]) ? (string)$sp[0] : '';
  if ($s !== '' && !preg_match('/DMARC_(?:POLICY_(?:REJECT|QUARANTINE|SOFTFAIL)|NA|BAD_POLICY|DNSFAIL)\b/', $s)
      && preg_match('/(?:^|;)\s*DMARC_POLICY_ALLOW\([^)]*\)\[' . preg_quote($domain, '/') . '[,\]]/i', $s)) return true;
  return false;
}

function mkt_strip_quote(string $text): string {
  $lines = preg_split('/\r\n|\r|\n/', $text);
  $out = [];
  foreach ($lines as $i => $l) {
    $prevBlank = $i > 0 && trim($lines[$i - 1]) === '';
    $next = $lines[$i + 1] ?? '';
    if (preg_match('/^On .+wrote:\s*$/u', $l) || (strncmp($l, 'On ', 3) === 0 && preg_match('/wrote:\s*$/u', $next))
        || preg_match('/^\d{1,2} .+ को .+ ने लिखा:/u', $l)
        || preg_match('/^-----Original Message-----/i', $l)
        || ($prevBlank && preg_match('/^From: .+$/', $l))
        || ($l !== '' && $l[0] === '>')) break;
    $out[] = $l;
  }
  return rtrim(implode("\n", $out));
}

function mkt_ignore(array $m, string $reason, string $auth = '', int $attach = 0): array {
  $db = mkt_db();
  $mid = (string)$m['message_id'];
  // a From the check refused (comment, two addresses) is kept as written, for the log
  $fa = mkt_addr((string)($m['from'] ?? '')) ?: mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($m['from'] ?? ''))), 0, 200);
  $db->prepare("INSERT OR IGNORE INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, attachments_ignored, text, reason) VALUES (?,?,?,?,?,'ignored','ignored',?,?,?)")
    ->execute([$mid, $fa, (string)($m['subject'] ?? ''), now(), $auth, $attach, '', $reason]);
  $id = (int)$db->query('SELECT id FROM mails WHERE message_id = ' . $db->quote($mid))->fetchColumn();
  mkt_event('mail_' . $reason, 'Ignored mail from ' . $fa . ': ' . $reason);
  return ['kind' => 'ignored', 'mail_id' => $id, 'reason' => $reason];
}

function mkt_ingest(array $m): array {
  $db = mkt_db();
  $mid = trim((string)($m['message_id'] ?? ''));
  if ($mid === '') $mid = 'gen:' . sha1(($m['from'] ?? '') . ($m['subject'] ?? '') . ($m['text'] ?? '') . now());
  $m['message_id'] = $mid;
  $dup = $db->prepare('SELECT id FROM mails WHERE message_id = ?'); $dup->execute([$mid]);
  $dupId = $dup->fetchColumn();
  if ($dupId) return ['kind' => 'ignored', 'mail_id' => (int)$dupId, 'reason' => 'duplicate'];

  $headers = (array)($m['headers'] ?? []);
  $auth = trim(implode(' | ', array_map('strval', (array)($headers['authentication-results'] ?? []))));
  $attach = max(0, (int)($m['attachments'] ?? 0));
  if (mkt_is_auto($headers)) return mkt_ignore($m, 'auto_reply', $auth, $attach);
  $chk = mkt_sender_ok((string)($m['from'] ?? ''), $headers);
  if (!$chk['ok']) return mkt_ignore($m, $chk['reason'], $auth, $attach);
  $w = mkt_ws_current();
  if ($w > 0) {
    $uid = mkt_ws_user($w);
    if ($uid === null || mkt_member_read_only($uid, $w)) return mkt_ignore($m, 'read_only', $auth, $attach);
  }

  $subject = (string)($m['subject'] ?? '');
  $version = null;
  if ($w === 0) {
    if (preg_match('/\[MA-(\d+)v(\d+)\]/', $subject, $t)) {
      $st = $db->prepare('SELECT id FROM versions WHERE campaign_id = ? AND n = ?'); $st->execute([(int)$t[1], (int)$t[2]]);
      $version = $st->fetchColumn() ?: null;
    }
  } elseif (preg_match_all('/\[MA(\d+)-(\d+)v(\d+)\]/', $subject, $tt, PREG_SET_ORDER)) {
    // a member tag counts only for this workspace
    foreach ($tt as $t) if ($t[1] === (string)$w) {
      $st = $db->prepare('SELECT id FROM versions WHERE campaign_id = ? AND n = ?'); $st->execute([(int)$t[2], (int)$t[3]]);
      $version = $st->fetchColumn() ?: null;
      break;
    }
  }
  $irt = trim((string)($m['in_reply_to'] ?? ''));
  if ($version === null && $irt !== '') {
    $st = $db->prepare('SELECT id FROM versions WHERE message_id = ?'); $st->execute([$irt]);
    $version = $st->fetchColumn() ?: null;
  }
  $isReplyTag = $version !== null;
  if (!$isReplyTag && preg_match($w === 0 ? '/\[MA-\d+v\d+\]/' : '/\[MA\d*-\d+v\d+\]/', $subject)) return mkt_ignore($m, 'unknown_version', $auth, $attach);

  $text = mkt_strip_quote((string)($m['text'] ?? ''));
  // daily caps: commands (cost) and replies (a mail loop must not make endless revisions)
  $cnt = $db->prepare('SELECT COUNT(*) FROM mails WHERE kind = ? AND received >= ?'); $cnt->execute([$isReplyTag ? 'reply' : 'command', now() - 86400]);
  $used = (int)$cnt->fetchColumn();
  if (!$isReplyTag && $used >= ($w === 0 ? MKT_CMD_PER_DAY : MKT_MEMBER_CMD_PER_DAY)) return mkt_ignore($m, 'rate', $auth, $attach);
  if ($isReplyTag && $used >= MKT_REPLY_PER_DAY) return mkt_ignore($m, 'reply_cap', $auth, $attach);
  $kind = $isReplyTag ? 'reply' : 'command';
  // mail row and its job together: a busy database leaves neither, so the retried poll is not taken for a duplicate
  $id = mkt_tx(function () use ($db, $mid, $m, $subject, $auth, $kind, $attach, $text, $isReplyTag, $version) {
    $db->prepare("INSERT INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, attachments_ignored, text, reason, version_id) VALUES (?,?,?,?,?,'new',?,?,?,'ok',?)")
      ->execute([$mid, mkt_addr((string)$m['from']), $subject, now(), $auth, $kind, $attach, $text, $isReplyTag ? (int)$version : null]);
    $id = (int)$db->lastInsertId();
    if ($isReplyTag) job_add('reply', ['mail_id' => $id, 'version_id' => (int)$version]);
    else job_add('make_brief', ['mail_id' => $id]);
    return $id;
  });
  return ['kind' => $kind, 'mail_id' => $id, 'reason' => 'ok'];
}

// Member workspace for a sender, or 0: the address must be a verified, unblocked user with an active or suspended
// workspace (suspended ones are logged as read_only there). Choice: a [MA<w>-...] tag naming one of their own
// workspaces, else a [Brand name] subject part equal to one of their workspace names, else their lowest workspace id.
function mkt_route_ws(string $addr, string $subject): int {
  $st = db()->prepare('SELECT id FROM users WHERE email = ? AND verified_at IS NOT NULL AND blocked = 0'); $st->execute([norm_email($addr)]);
  $uid = $st->fetchColumn();
  if ($uid === false) return 0;
  $ws = array_values(array_filter(mkt_ws_list((int)$uid), fn($r) => in_array($r['status'], ['active', 'suspended'], true)));
  if (!$ws) return 0;
  if (preg_match_all('/\[MA(\d+)-\d+v\d+\]/', $subject, $mm)) foreach ($mm[1] as $n) foreach ($ws as $r) if ((string)$r['id'] === $n) return $r['id'];
  if (preg_match_all('/\[([^\[\]]*)\]/u', $subject, $mm)) foreach ($mm[1] as $part) {
    $p = mb_strtolower(trim($part));
    if ($p !== '') foreach ($ws as $r) if (mb_strtolower(trim($r['name'])) === $p) return $r['id'];
  }
  return $ws[0]['id'];
}

// Inbound mail (read in workspace 0) -> mkt_ingest in the workspace of its verified sender. Routing uses only the
// angle address (mkt_addr), never the display name. An owner_emails address always goes to workspace 0.
// Returns mkt_ingest's result plus 'ws'; always ends in workspace 0.
function mkt_route_mail(array $m): array {
  mkt_ws_use(0);
  $addr = mkt_addr((string)($m['from'] ?? ''));
  $w = ($addr === '' || in_array($addr, mkt_owner_addrs(), true)) ? 0 : mkt_route_ws($addr, (string)($m['subject'] ?? ''));
  if ($w === 0) return mkt_ingest($m) + ['ws' => 0];
  mkt_ws_use($w);
  try { return mkt_ingest($m) + ['ws' => $w]; } finally { mkt_ws_use(0); }
}
