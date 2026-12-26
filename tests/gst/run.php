<?php
// GST Bill real-mode test runner: php tests/gst/run.php [filter]. Started by tests/gst/run.sh, which supplies a
// throwaway MariaDB and secrets dir. Every test_* function in tests/gst/*_test.php starts with no tenant
// databases or users (gst_reset() drops every t<N>_gst / u<N>_gst it can see).
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) {
  if (!(error_reporting() & $no)) return false;   // respect @ (config.php reads a secret file that is absent here)
  throw new ErrorException($msg, 0, $no, $file, $line);
});
if (getenv('GST_MODE') !== 'real' || !getenv('GST_DB_PORT') || !getenv('GST_SECRETS_DIR')) {
  fwrite(STDERR, "Run through tests/gst/run.sh (needs GST_MODE=real, GST_DB_PORT, GST_SECRETS_DIR).\n"); exit(2);
}
$_SERVER['HTTP_HOST'] = 'gst.thesunny.in';
$_SERVER['SCRIPT_NAME'] = '/index.php';
define('GST_APP', dirname(__DIR__, 2) . '/demos/gst-bill/app');
require GST_APP . '/inc/bootstrap.php';
require __DIR__ . '/helpers.php';
foreach (glob(__DIR__ . '/*_test.php') as $f) require_once $f;

$only = $argv[1] ?? null; $pass = 0; $fail = 0;
foreach (get_defined_functions()['user'] as $fn) {
  if (strpos($fn, 'test_') !== 0 || ($only && strpos($fn, $only) === false)) continue;
  try { gst_reset(); $fn(); echo "PASS $fn\n"; $pass++; }
  catch (Throwable $e) { echo "FAIL $fn: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
try { gst_reset(); } catch (Throwable $e) { echo "cleanup failed: " . $e->getMessage() . "\n"; $fail++; }
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
