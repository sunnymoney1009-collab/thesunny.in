<?php
// IMAP intake for marketing-agent@thesunny.in (worker only). webklex/php-imap is used inside imap_poll() /
// imap_raw_of() only (no top-level `use`), so the pure parts below load and are tested without vendor.
//
// TLS: the worker reaches Dovecot over the internal Mailcow docker network as "dovecot-mailcow:993". The
// certificate is issued for the public mail host name, not the container name, so validation is off by
// default (MKT_IMAP_VERIFY=0). Set MKT_IMAP_VERIFY=1 together with MKT_IMAP_HOST=<cert host name> to verify.
require_once __DIR__ . '/dispatch.php';

const MKT_IMAP_PROCESSED = 'Processed';
const MKT_IMAP_IGNORED = 'Ignored';
const MKT_IMAP_BATCH = 50;          // messages per poll at most
const MKT_IMAP_TEXT_MAX = 100000;   // characters of body text passed on

function imap_config(): array {
  $pass = (string)getenv('MKT_IMAP_PASS');
  if ($pass === '') throw new RuntimeException('MKT_IMAP_PASS is not set');
  return [
    'host' => getenv('MKT_IMAP_HOST') ?: 'dovecot-mailcow', 'port' => 993, 'encryption' => 'ssl',
    'validate_cert' => (getenv('MKT_IMAP_VERIFY') ?: '0') === '1',
    'username' => getenv('MKT_IMAP_USER') ?: 'marketing-agent@thesunny.in', 'password' => $pass,
    'protocol' => 'imap', 'authentication' => null,
  ];
}
// For logs: never includes the password.
function imap_describe(array $c): string {
  return $c['username'] . '@' . $c['host'] . ':' . $c['port'] . ' ' . $c['encryption'] . ' verify=' . ($c['validate_cert'] ? '1' : '0');
}

// Raw header block -> lower-case name => values in message order (topmost first). Folded lines are joined.
function imap_parse_headers(string $raw): array {
  $raw = str_replace(["\r\n", "\r"], "\n", $raw);
  $end = strpos($raw, "\n\n");
  if ($end !== false) $raw = substr($raw, 0, $end);
  $raw = preg_replace('/\n[ \t]+/', ' ', $raw);
  $h = [];
  foreach (explode("\n", $raw) as $line) {
    $i = strpos($line, ':');
    if ($i === false || $i === 0) continue;
    $name = strtolower(trim(substr($line, 0, $i)));
    if ($name === '' || preg_match('/[^\x21-\x7e]/', $name)) continue;
    $h[$name][] = trim(substr($line, $i + 1));
  }
  return $h;
}

function imap_to_utf8(string $bytes, string $cs): string {
  $cs = strtoupper(trim(preg_replace('/\*.*$/', '', $cs)));
  if ($cs !== '' && !in_array($cs, ['UTF-8', 'UTF8', 'US-ASCII', 'ASCII'], true)) {
    try { return mb_scrub(mb_convert_encoding($bytes, 'UTF-8', $cs), 'UTF-8'); } catch (Throwable $e) {}
    if (function_exists('iconv')) {
      try { $r = @iconv($cs, 'UTF-8//IGNORE', $bytes); if (is_string($r)) return mb_scrub($r, 'UTF-8'); } catch (Throwable $e) {}
    }
  }
  return mb_scrub($bytes, 'UTF-8');
}

// RFC 2047 encoded words -> UTF-8. Adjacent words of one charset are joined before conversion (a character
// may be split across two base64 words); whitespace between encoded words is dropped.
function imap_mime_decode(string $s): string {
  if (!preg_match_all('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', $s, $mm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) return mb_scrub($s, 'UTF-8');
  $out = ''; $pos = 0; $buf = ''; $bufCs = null;
  $flush = function () use (&$out, &$buf, &$bufCs) { if ($bufCs !== null) $out .= imap_to_utf8($buf, $bufCs); $buf = ''; $bufCs = null; };
  foreach ($mm as $m) {
    [$whole, $off] = $m[0];
    $gap = substr($s, $pos, $off - $pos);
    if ($gap !== '' && ($bufCs === null || trim($gap) !== '')) { $flush(); $out .= mb_scrub($gap, 'UTF-8'); }
    $cs = strtoupper(preg_replace('/\*.*$/', '', $m[1][0]));
    $bytes = strtoupper($m[2][0]) === 'B' ? (string)base64_decode($m[3][0]) : quoted_printable_decode(str_replace('_', ' ', $m[3][0]));
    if ($bufCs !== null && $bufCs !== $cs) $flush();
    $bufCs = $cs; $buf .= $bytes;
    $pos = $off + strlen($whole);
  }
  $flush();
  return $out . mb_scrub(substr($s, $pos), 'UTF-8');
}

function imap_html_text(string $html): string {
  $t = preg_replace('~<(head|style|script)\b[^>]*>.*?</\1\s*>~is', '', $html);
  $t = preg_replace('~<br\s*/?>~i', "\n", $t);
  $t = preg_replace('~</(p|div|tr|li|h[1-6]|blockquote)\s*>~i', "\n", $t);
  $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $t = preg_replace("/[ \t]+/u", ' ', str_replace("\xc2\xa0", ' ', $t));
  $t = preg_replace("/ *\n */u", "\n", $t);
  return trim(preg_replace("/\n{3,}/", "\n\n", $t));
}

/**
 * Plain message array -> mkt_route_mail() / mkt_ingest() input.
 * $raw = [uid => int, header => raw header block, text => text body, html => html body, attachments => int].
 */
function imap_build_message(array $raw): array {
  $h = imap_parse_headers((string)($raw['header'] ?? ''));
  $first = fn(string $k) => (string)($h[$k][0] ?? '');
  $mid = $first('message-id');
  if ($mid === '') $mid = 'noid-' . sha1((string)($raw['uid'] ?? '') . $first('date') . $first('from'));
  $text = (string)($raw['text'] ?? ''); $html = (string)($raw['html'] ?? '');
  if (trim($text) === '' && trim($html) !== '') $text = imap_html_text($html);
  return [
    'message_id' => mb_substr($mid, 0, 500), 'from' => imap_mime_decode($first('from')), 'subject' => imap_mime_decode($first('subject')),
    'text' => mb_substr(mb_scrub($text, 'UTF-8'), 0, MKT_IMAP_TEXT_MAX), 'html' => $html, 'headers' => $h,
    'in_reply_to' => $first('in-reply-to'), 'attachments' => max(0, (int)($raw['attachments'] ?? 0)),
  ];
}

// Ingests one message; returns the folder it goes to, or null to leave it unseen in INBOX for the next poll.
// Never throws. Only a permanent reject (bad input: InvalidArgumentException / ValueError) goes to Ignored on an error;
// anything else (busy database, disk) is treated as transient and retried.
function imap_handle(array $raw): ?string {
  $uid = (int)($raw['uid'] ?? 0);
  try {
    $r = mkt_call('mkt_route_mail', imap_build_message($raw));
    $kind = (string)($r['kind'] ?? 'ignored'); $reason = (string)($r['reason'] ?? ''); $w = (int)($r['ws'] ?? 0);
    if ($kind === 'ignored' && $reason === 'duplicate') {
      // the earlier copy's kind is in the workspace the mail was routed to
      mkt_ws_use($w);
      try { $st = mkt_db()->prepare('SELECT kind FROM mails WHERE id = ?'); $st->execute([(int)($r['mail_id'] ?? 0)]); $kind = (string)($st->fetchColumn() ?: 'ignored'); }
      finally { mkt_ws_use(0); }
    }
    mkt_log("imap: uid $uid -> w$w " . ($r['kind'] ?? '?') . " ($reason) mail #" . (int)($r['mail_id'] ?? 0));
    return in_array($kind, ['command', 'reply'], true) ? MKT_IMAP_PROCESSED : MKT_IMAP_IGNORED;
  } catch (InvalidArgumentException | ValueError $e) {
    mkt_log("imap: uid $uid rejected, moved to Ignored: " . mkt_err($e));
    return MKT_IMAP_IGNORED;
  } catch (Throwable $e) {
    mkt_log("imap: uid $uid failed, left in INBOX for the next poll: " . mkt_err($e));
    return null;
  }
}

// ---------- webklex/php-imap (container only) ----------

function imap_raw_of($msg): array {
  $hdr = $msg->getHeader();
  return [
    'uid' => (int)$msg->getUid(), 'header' => is_object($hdr) && isset($hdr->raw) ? (string)$hdr->raw : '',
    'text' => (string)$msg->getTextBody(), 'html' => (string)$msg->getHTMLBody(), 'attachments' => (int)$msg->getAttachments()->count(),
  ];
}

function imap_folder($client, string $name, array &$have) {
  if (isset($have[$name])) return $have[$name];
  $f = $client->getFolder($name);
  if (!$f) { $f = $client->createFolder($name, true); mkt_log("imap: created folder $name"); }
  return $have[$name] = $f;
}

// INBOX unseen -> mkt_route_mail -> move to Processed / Ignored. Returns the number of messages handled.
function imap_poll(): int {
  if (!class_exists('Webklex\PHPIMAP\ClientManager') && is_file(__DIR__ . '/../vendor/autoload.php')) require_once __DIR__ . '/../vendor/autoload.php';
  $cfg = imap_config();
  $client = (new \Webklex\PHPIMAP\ClientManager())->make($cfg);
  $client->connect();
  $n = 0; $have = [];
  try {
    $inbox = $client->getFolder('INBOX');
    if (!$inbox) throw new RuntimeException('INBOX not found for ' . imap_describe($cfg));
    $msgs = $inbox->query()->unseen()->leaveUnread()->setFetchOrder('asc')->limit(MKT_IMAP_BATCH)->get();
    foreach ($msgs as $msg) {
      $uid = 0;
      try { $raw = imap_raw_of($msg); $uid = $raw['uid']; $folder = imap_handle($raw); }
      catch (Throwable $e) { mkt_log('imap: could not read a message: ' . mkt_err($e)); $folder = MKT_IMAP_IGNORED; }
      if ($folder === null) continue; // transient: stays unseen in INBOX (the query leaves mail unread)
      try { imap_folder($client, $folder, $have); $msg->move($folder); }
      catch (Throwable $e) { mkt_log("imap: uid $uid move to $folder failed: " . mkt_err($e)); }
      $n++;
    }
    try { $client->expunge(); } catch (Throwable $e) {}
  } finally {
    try { $client->disconnect(); } catch (Throwable $e) {}
  }
  return $n;
}
