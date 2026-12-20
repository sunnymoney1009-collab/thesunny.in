<?php
// RFC 6238 TOTP (SHA1, 6 digits, 30 s) for the admin's 2-step login (Google Authenticator compatible).
const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function b32_random(int $bytes = 20): string { return b32_encode(random_bytes($bytes)); }
function b32_encode(string $bin): string {
  $bits = ''; foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
  $out = ''; foreach (str_split($bits, 5) as $chunk) $out .= B32[bindec(str_pad($chunk, 5, '0'))];
  return $out;
}
function b32_decode(string $b32): string {
  $bits = ''; foreach (str_split(strtoupper(rtrim($b32, '='))) as $c) { $i = strpos(B32, $c); if ($i === false) return ''; $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT); }
  $out = ''; foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
  return $out;
}
function totp_now(string $b32secret, ?int $t = null): string {
  $counter = intdiv($t ?? now(), 30);
  $h = hash_hmac('sha1', pack('N*', 0, $counter), b32_decode($b32secret), true);
  $o = ord($h[19]) & 0xf;
  $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
  return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}
function totp_verify(string $b32, string $code, int $window = 1): bool {
  if (!preg_match('/^\d{6}$/', $code)) return false;
  for ($i = -$window; $i <= $window; $i++) if (hash_equals(totp_now($b32, now() + $i * 30), $code)) return true;
  return false;
}
