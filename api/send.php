<?php
// thesunny.in contact letter -> info@thesunny.in (local Mailcow delivery over the internal docker network).
// Anti-spam: signed maths captcha (lib/captcha.php), honeypot field, minimum fill time, per-IP rate limit, strict validation, header-injection safe.
require __DIR__ . '/boot.php';
header('X-Content-Type-Options: nosniff');

const TO     = 'info@thesunny.in';
const RL_MAX = 5;      // letters per IP
const RL_WIN = 3600;   // per hour

$out = fn($ok, $msg, $code = 200) => json_out(['ok' => $ok, 'msg' => $msg], $code);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(false, 'POST only', 405);
$in = body();

// 1) new captcha question
if (($in['action'] ?? '') === 'captcha') json_out(captcha_new());

$ip = client_ip();
$f  = fn($k, $max) => str_in($in, $k, $max);

// honeypot + fill time (bots get a fake success)
if ($f('website', 200) !== '') $out(true, 'sent');
$ts = (int)($in['ts'] ?? 0);
if ($ts > 0 && (time() * 1000 - $ts) < 3000) $out(true, 'sent');

// captcha check (before anything else is processed); one use per token
if (!captcha_check((string)($in['captcha'] ?? ''), (string)($in['ctoken'] ?? '')))
  json_out(['ok' => false, 'msg' => 'The quick sum was not right (or it expired). Please try the new one.', 'newcap' => true], 422);

$name  = preg_replace('/[\r\n\t]+/', ' ', $f('name', 80));
$email = $f('email', 120);
$phone = preg_replace('/[^0-9+\-() ]/', '', $f('phone', 25));
$topic = preg_replace('/[\r\n\t]+/', ' ', $f('topic', 60));
$msg   = $f('message', 5000);

if (mb_strlen($name) < 2)                          $out(false, 'Please write your name.', 422);
if (!filter_var($email, FILTER_VALIDATE_EMAIL))    $out(false, 'Please give a valid email to reply to.', 422);
if (mb_strlen($msg) < 10)                          $out(false, 'Please write a little more in the letter (10+ characters).', 422);
if (preg_match_all('#https?://#i', $msg) > 3)      $out(false, 'Too many links in the message.', 422);

// rate limit per IP (rate table)
$db = db(); $key = 'letter:' . md5($ip);
$db->prepare('DELETE FROM rate WHERE key = ? AND ts < ?')->execute([$key, time() - RL_WIN]);
$c = $db->prepare('SELECT COUNT(*) FROM rate WHERE key = ?'); $c->execute([$key]);
if ((int)$c->fetchColumn() >= RL_MAX) $out(false, 'Too many letters from your network. Please email info@thesunny.in directly.', 429);
$db->prepare('INSERT INTO rate (key, ts) VALUES (?, ?)')->execute([$key, time()]);

$subject = '[thesunny.in] ' . ($topic ?: 'Enquiry') . ' - ' . $name;
$body = "New letter from the thesunny.in contact page\n"
      . "------------------------------------------\n"
      . "Name   : $name\nEmail  : $email\nPhone  : " . ($phone ?: '-') . "\nTopic  : " . ($topic ?: '-') . "\n"
      . "Time   : " . date('d-M-Y H:i') . " IST\nIP     : $ip\n"
      . "------------------------------------------\n\n" . str_replace(["\r\n", "\r"], "\n", $msg) . "\n\n-- \nReply to this mail to answer $name directly.\n";

if (!mail_send(TO, $subject, $body, $email, 'thesunny.in website', 'website@thesunny.in'))
  $out(false, 'Sorry, the letter could not be posted right now. Please email info@thesunny.in.', 502);
$out(true, 'sent');
