<?php
// TVIEW real-mode test runner: php tests/tv/run.php [filter]. Started by tests/tv/run.sh, which supplies a
// throwaway MariaDB (port 3318) and a scratch secrets dir. Every test_* function in tests/tv/*_test.php starts
// with no tenant databases or users (tv_reset() drops every t<N>_tv / u<N>_tv it can see).
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) {
  if (!(error_reporting() & $no)) return false;   // respect @
  throw new ErrorException($msg, 0, $no, $file, $line);
});
// The harness drops every t<N>_tv database it sees: only ever on run.sh's own throwaway server (127.0.0.1 + scratch dir).
if (getenv('TVIEW_MODE') !== 'real' || !getenv('TV_DB_PORT') || !getenv('TV_SECRETS_DIR') || getenv('TV_DB_HOST') !== '127.0.0.1' || !getenv('TV_TEST_SCRATCH')) {
  fwrite(STDERR, "Run through tests/tv/run.sh (needs TVIEW_MODE=real, TV_DB_HOST=127.0.0.1, TV_DB_PORT, TV_SECRETS_DIR, TV_TEST_SCRATCH).\n"); exit(2);
}
define('TV_ROOT', dirname(__DIR__, 2) . '/demos/tview');
define('TV_APP', TV_ROOT . '/app');
// The real-mode config only (bootstrap.php would start a session in the repo's storage dir; the bootstrap
// wiring is tested in a separate process with its own session dir).
require TV_APP . '/config/database.php';
require_once TV_APP . '/includes/functions.php';
require __DIR__ . '/helpers.php';
foreach (glob(__DIR__ . '/*_test.php') as $f) require_once $f;

$only = $argv[1] ?? null; $pass = 0; $fail = 0;
foreach (get_defined_functions()['user'] as $fn) {
  if (strpos($fn, 'test_') !== 0 || ($only && strpos($fn, $only) === false)) continue;
  try { tv_reset(); $fn(); echo "PASS $fn\n"; $pass++; }
  catch (Throwable $e) { echo "FAIL $fn: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
try { tv_reset(); } catch (Throwable $e) { echo "cleanup failed: " . $e->getMessage() . "\n"; $fail++; }
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
