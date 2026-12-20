<?php
// Stateless maths captcha: question + HMAC-signed token. Secret key file is outside the web root.
const CAP_TTL = 1800; // 30 min

function cap_key(): string {
  $f = getenv('TS_CAPTCHA_KEY') ?: '/run/secrets/captcha.key';
  $k = trim((string)@file_get_contents($f));
  if (strlen($k) < 32) { error_log('thesunny: captcha key missing'); json_out(['ok' => false, 'msg' => 'Form is not available right now. Please email info@thesunny.in.'], 503); }
  return $k;
}

function cap_sig(int $ans, int $exp, string $nonce): string { return hash_hmac('sha256', "$ans|$exp|$nonce", cap_key()); }

function captcha_new(): array {
  $a = random_int(2, 9); $b = random_int(1, 9);
  $exp = now() + CAP_TTL; $nonce = bin2hex(random_bytes(8));
  return ['q' => "$a + $b", 'token' => "$exp.$nonce." . cap_sig($a + $b, $exp, $nonce)];
}

// true only for the right answer, before expiry, and only once per token
function captcha_check(string $answer, string $token): bool {
  $t = explode('.', $token);
  $ans = preg_replace('/\D/', '', $answer);
  if (count($t) !== 3 || $ans === '' || !ctype_xdigit($t[1]) || (int)$t[0] < now()) return false;
  if (!hash_equals(cap_sig((int)$ans, (int)$t[0], $t[1]), $t[2])) return false;
  $db = db();
  $db->prepare('DELETE FROM rate WHERE key LIKE ? AND ts < ?')->execute(['cap:%', now() - CAP_TTL - 60]);
  $used = $db->prepare('SELECT 1 FROM rate WHERE key = ?'); $used->execute(['cap:' . $t[1]]);
  if ($used->fetchColumn()) return false;
  $db->prepare('INSERT INTO rate (key, ts) VALUES (?, ?)')->execute(['cap:' . $t[1], now()]);
  return true;
}
