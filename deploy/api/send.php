<?php
// thesunny.in contact letter -> info@thesunny.in (local Mailcow delivery over the internal docker network).
// Anti-spam: signed maths captcha (HMAC, secret only on the server), honeypot field, minimum fill time, per-IP rate limit, strict validation, header-injection safe.
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

const TO       = 'info@thesunny.in';
const FROM     = 'website@thesunny.in';
const SMTP     = 'postfix-mailcow';
const PORT     = 25;
const RL_DIR   = '/tmp/thesunny-rl';
const RL_MAX   = 5;      // letters per IP
const RL_WIN   = 3600;   // per hour
const KEY_FILE = '/run/secrets/captcha.key'; // random secret, mounted read-only, never in the web root
const CAP_TTL  = 1800;   // captcha valid for 30 min

function out($ok, $msg, $code = 200) { http_response_code($code); echo json_encode(['ok' => $ok, 'msg' => $msg]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(false, 'POST only', 405);

function cap_key() { $k = @file_get_contents(KEY_FILE); if (!$k || strlen(trim($k)) < 32) { error_log('thesunny: captcha key missing'); out(false, 'Form is not available right now. Please email info@thesunny.in.', 503); } return trim($k); }
function cap_sig($ans, $exp, $nonce) { return hash_hmac('sha256', "$ans|$exp|$nonce", cap_key()); }

// 1) new captcha question
if (($_POST['action'] ?? '') === 'captcha') {
  $a = random_int(2, 9); $b = random_int(1, 9);
  $exp = time() + CAP_TTL; $nonce = bin2hex(random_bytes(8));
  echo json_encode(['q' => "$a + $b", 'token' => "$exp.$nonce." . cap_sig($a + $b, $exp, $nonce)]); exit;
}

$ip = $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$f  = fn($k, $max) => trim(mb_substr((string)($_POST[$k] ?? ''), 0, $max));

// honeypot + fill time (bots get a fake success)
if ($f('website', 200) !== '') out(true, 'sent');
$ts = (int)($_POST['ts'] ?? 0);
if ($ts > 0 && (time() * 1000 - $ts) < 3000) out(true, 'sent');

// captcha check (before anything else is processed)
$tok = explode('.', (string)($_POST['ctoken'] ?? ''));
$ans = preg_replace('/\D/', '', (string)($_POST['captcha'] ?? ''));
if (count($tok) !== 3 || $ans === '' || (int)$tok[0] < time() || !hash_equals(cap_sig((int)$ans, (int)$tok[0], $tok[1]), $tok[2])) {
  http_response_code(422); echo json_encode(['ok' => false, 'msg' => 'The quick sum was not right (or it expired). Please try the new one.', 'newcap' => true]); exit;
}
// one use per token
@mkdir(RL_DIR, 0700, true);
$used = RL_DIR . '/cap-' . preg_replace('/[^a-f0-9]/', '', $tok[1]);
if (file_exists($used)) { http_response_code(422); echo json_encode(['ok' => false, 'msg' => 'Please answer the new sum.', 'newcap' => true]); exit; }
@touch($used);
foreach (glob(RL_DIR . '/cap-*') ?: [] as $u) if (filemtime($u) < time() - CAP_TTL - 60) @unlink($u);

$name  = preg_replace('/[\r\n\t]+/', ' ', $f('name', 80));
$email = $f('email', 120);
$phone = preg_replace('/[^0-9+\-() ]/', '', $f('phone', 25));
$topic = preg_replace('/[\r\n\t]+/', ' ', $f('topic', 60));
$msg   = $f('message', 5000);

if (mb_strlen($name) < 2)                          out(false, 'Please write your name.', 422);
if (!filter_var($email, FILTER_VALIDATE_EMAIL))    out(false, 'Please give a valid email to reply to.', 422);
if (mb_strlen($msg) < 10)                          out(false, 'Please write a little more in the letter (10+ characters).', 422);
if (preg_match_all('#https?://#i', $msg) > 3)      out(false, 'Too many links in the message.', 422);

// rate limit per IP
@mkdir(RL_DIR, 0700, true);
$rf = RL_DIR . '/' . md5($ip);
$hits = array_filter(array_map('intval', @file($rf, FILE_IGNORE_NEW_LINES) ?: []), fn($t) => $t > time() - RL_WIN);
if (count($hits) >= RL_MAX) out(false, 'Too many letters from your network. Please email info@thesunny.in directly.', 429);
$hits[] = time();
@file_put_contents($rf, implode("\n", $hits));

// build the mail
$enc = fn($s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
$subject = '[thesunny.in] ' . ($topic ?: 'Enquiry') . ' - ' . $name;
$body = "New letter from the thesunny.in contact page\r\n"
      . "------------------------------------------\r\n"
      . "Name   : $name\r\nEmail  : $email\r\nPhone  : " . ($phone ?: '-') . "\r\nTopic  : " . ($topic ?: '-') . "\r\n"
      . "Time   : " . date('d-M-Y H:i') . " IST\r\nIP     : $ip\r\n"
      . "------------------------------------------\r\n\r\n" . str_replace(["\r\n", "\r"], "\n", $msg) . "\r\n\r\n-- \r\nReply to this mail to answer $name directly.\r\n";
$body = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body));
$body = preg_replace('/^\./m', '..', $body); // SMTP dot-stuffing

$headers = "From: " . $enc('thesunny.in website') . " <" . FROM . ">\r\n"
         . "To: <" . TO . ">\r\n"
         . "Reply-To: " . $enc($name) . " <$email>\r\n"
         . "Subject: " . $enc($subject) . "\r\n"
         . "Date: " . date('r') . "\r\n"
         . "Message-ID: <" . bin2hex(random_bytes(12)) . "@thesunny.in>\r\n"
         . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n"
         . "X-Website-Form: thesunny.in/contact\r\n";

// minimal SMTP client
function smtp_send($from, $to, $data) {
  $s = @stream_socket_client('tcp://' . SMTP . ':' . PORT, $en, $es, 10);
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

$r = smtp_send(FROM, TO, $headers . "\r\n" . $body);
if ($r !== true) { error_log("thesunny send.php: $r"); out(false, 'Sorry, the letter could not be posted right now. Please email info@thesunny.in.', 502); }
out(true, 'sent');
