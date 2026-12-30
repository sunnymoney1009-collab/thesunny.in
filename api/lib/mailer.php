<?php
// Plain-text mail through the local Mailcow postfix (internal docker network, port 25).
const MAIL_FROM = 'info@thesunny.in';
const SMTP_HOST = 'postfix-mailcow';
const SMTP_PORT = 25;

function mail_enc(string $s): string { return '=?UTF-8?B?' . base64_encode($s) . '?='; }

function mail_send(string $to, string $subject, string $textBody, ?string $replyTo = null, string $fromName = 'thesunny.in', string $from = MAIL_FROM): bool {
  if (isset($GLOBALS['TS_MAIL_FAKE']) && is_array($GLOBALS['TS_MAIL_FAKE'])) { $GLOBALS['TS_MAIL_FAKE'][] = [$to, $subject, $textBody, $replyTo]; return true; }
  $fakeDir = getenv('TS_MAIL_FAKE_DIR'); // local dev / E2E only, never set on a server
  if (is_string($fakeDir) && $fakeDir !== '' && is_dir($fakeDir)) {
    static $seq = 0; $seq++;
    $name = sprintf('%s/%s-%04d-%s.txt', rtrim($fakeDir, '/\\'), date('Ymd-His'), $seq, bin2hex(random_bytes(3)));
    return file_put_contents($name, "To: $to\nSubject: $subject\nReply-To: " . ($replyTo ?? '') . "\n\n$textBody\n") !== false;
  }
  $to = preg_replace('/[\r\n<>]/', '', $to);
  $body = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $textBody));
  $body = preg_replace('/^\./m', '..', $body); // SMTP dot-stuffing
  $headers = 'From: ' . mail_enc($fromName) . " <$from>\r\nTo: <$to>\r\n"
    . ($replyTo ? 'Reply-To: <' . preg_replace('/[\r\n<>]/', '', $replyTo) . ">\r\n" : '')
    . 'Subject: ' . mail_enc($subject) . "\r\nDate: " . date('r') . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@thesunny.in>\r\n"
    . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
  $r = smtp_send($from, $to, $headers . "\r\n" . $body);
  if ($r !== true) { error_log("thesunny mail to $to: $r"); return false; }
  return true;
}

// minimal SMTP client; returns true or an error string
function smtp_send(string $from, string $to, string $data) {
  $s = @stream_socket_client('tcp://' . SMTP_HOST . ':' . SMTP_PORT, $en, $es, 10);
  if (!$s) return "connect: $es";
  stream_set_timeout($s, 15);
  $read = function () use ($s) { $r = ''; while (($l = fgets($s, 1024)) !== false) { $r .= $l; if (isset($l[3]) && $l[3] === ' ') break; } return $r; };
  $cmd = function ($c, $want) use ($s, $read) { if ($c !== null) fwrite($s, $c . "\r\n"); $r = $read(); return (int)substr($r, 0, 3) === $want ? true : trim($r); };
  foreach ([[null, 220], ['EHLO thesunny-web', 250], ["MAIL FROM:<$from>", 250], ["RCPT TO:<$to>", 250], ['DATA', 354]] as [$c, $w]) {
    $r = $cmd($c, $w); if ($r !== true) { fclose($s); return "smtp: $r"; }
  }
  fwrite($s, $data . "\r\n.\r\n"); $r = $read();
  fwrite($s, "QUIT\r\n"); fclose($s);
  return (int)substr($r, 0, 3) === 250 ? true : 'smtp data: ' . trim($r);
}
