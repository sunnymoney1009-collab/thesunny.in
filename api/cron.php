<?php
// Daily job (host crontab): docker exec thesunny-php php /var/www/api/cron.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/boot.php';
$r = reminders_run();
db()->prepare('DELETE FROM sessions WHERE expires < ?')->execute([now()]);
db()->prepare('DELETE FROM tokens WHERE expires < ?')->execute([now() - 7 * 86400]);
db()->prepare('DELETE FROM rate WHERE ts < ?')->execute([now() - 86400]);
db()->prepare("UPDATE subscriptions SET status='expired' WHERE status='trial' AND ends < ?")->execute([now()]);
db()->prepare('DELETE FROM login_history WHERE at < ?')->execute([now() - 90 * 86400]);
echo date('Y-m-d H:i') . " reminders sent: {$r['sent']}\n";
// Marketing workspace life cycle (M6): lapse clock / 180-day warning / 210-day deletion, then purge of 30-day-old final copies.
try { $ls = mkt_ws_lapse_sweep(); echo 'marketing lapse sweep: ' . json_encode($ls) . "\n"; }
catch (Throwable $e) { error_log('cron lapse sweep failed: ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 120)); }
try { echo 'marketing trash purged: ' . mkt_ws_purge_due() . "\n"; }
catch (Throwable $e) { error_log('cron trash purge failed: ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 120)); }
