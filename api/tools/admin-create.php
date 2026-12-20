<?php
// Create (or reset) the owner admin. Run on the server inside the php container:
//   docker exec -it thesunny-php php /var/www/api/tools/admin-create.php <user>
// Asks for the password (not echoed) and prints the otpauth:// link for Google Authenticator.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../boot.php';
$user = $argv[1] ?? '';
if (!preg_match('/^[a-z0-9._-]{3,40}$/i', $user)) { fwrite(STDERR, "usage: admin-create.php <user>\n"); exit(1); }
$ask = function (string $label): string { fwrite(STDOUT, $label); @shell_exec('stty -echo'); $v = trim((string)fgets(STDIN)); @shell_exec('stty echo'); fwrite(STDOUT, "\n"); return $v; };
$p1 = $ask('New admin password (12+ chars): '); $p2 = $ask('Repeat password: ');
if ($p1 !== $p2 || strlen($p1) < 12) { fwrite(STDERR, "Passwords differ or shorter than 12 characters.\n"); exit(1); }
$secret = b32_random();
db()->prepare('INSERT INTO admin (user, pass_hash, totp_secret) VALUES (?,?,?) ON CONFLICT(user) DO UPDATE SET pass_hash = excluded.pass_hash, totp_secret = excluded.totp_secret')
    ->execute([$user, password_hash($p1, PASSWORD_DEFAULT), $secret]);
db()->prepare('DELETE FROM sessions WHERE is_admin = 1')->execute();
echo "Admin '$user' saved.\nAdd this to Google Authenticator (Enter a setup key, time based):\n  Account: thesunny.in:$user\n  Key:     $secret\n"
   . "or open this link on the phone: otpauth://totp/thesunny.in:$user?secret=$secret&issuer=thesunny.in\n";
