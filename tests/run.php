<?php
// Tiny test runner: php tests/run.php [filter]. Every function named test_* gets a fresh in-memory DB.
require __DIR__ . '/helpers.php';
foreach (glob(__DIR__ . '/*_test.php') as $f) require_once $f;
$only = $argv[1] ?? null; $pass = 0; $fail = 0;
foreach (get_defined_functions()['user'] as $fn) {
  if (strpos($fn, 'test_') !== 0 || ($only && strpos($fn, $only) === false)) continue;
  try { reset_test_state(); $fn(); echo "PASS $fn\n"; $pass++; }
  catch (Throwable $e) { echo "FAIL $fn: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
