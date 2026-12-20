<?php
// Test helpers: load every lib, fresh in-memory DB per test, simple assertions.
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) { throw new ErrorException($msg, 0, $no, $file, $line); });
$GLOBALS['TS_TEST'] = true;
putenv('TS_DB=:memory:');
foreach (glob(__DIR__ . '/../api/lib/*.php') as $lib) require_once $lib;

function reset_test_state(): void {
  foreach (['TS_PDO', 'TS_NOW', 'TS_COOKIE_IN', 'TS_COOKIE_OUT', 'TS_HEADERS_IN', 'TS_HEADERS_OUT', 'TS_BODY', 'TS_RZP_FAKE', 'TS_RZP_CALLS'] as $k) unset($GLOBALS[$k]);
  $GLOBALS['TS_MAIL_FAKE'] = [];
  fresh_db();
}
function fresh_db(): PDO { $GLOBALS['TS_PDO'] = null; $db = db(); migrate($db); seed($db); return $db; }
function assert_eq($expected, $actual, string $msg = ''): void {
  if ($expected !== $actual) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_true($cond, string $msg = 'expected true'): void { if (!$cond) throw new Exception($msg); }
