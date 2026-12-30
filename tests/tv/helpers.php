<?php
// Helpers for the TVIEW real-mode tests: clean state between tests, assertions, sub-processes.

// tv_prov connection (no database selected), as tenant provisioning uses it.
function tv_prov(): PDO { return tv_prov_pdo(); }

// Only ever drop on the harness's own throwaway server: 127.0.0.1 and the scratch dir run.sh made.
function tv_assert_scratch_db(): void {
  if (getenv('TV_DB_HOST') !== '127.0.0.1' || (string)getenv('TV_TEST_SCRATCH') === '' || ($GLOBALS['TV_CONFIG']['db_host'] ?? '') !== '127.0.0.1') {
    fwrite(STDERR, "Refusing to reset: TV_DB_HOST must be 127.0.0.1 and TV_TEST_SCRATCH set (run through tests/tv/run.sh).\n");
    exit(2);
  }
}

// Drop every tenant database and user, and forget per-process overrides.
function tv_reset(): void {
  tv_assert_scratch_db();
  $pdo = tv_prov();
  $ids = range(1, 9);
  foreach ($pdo->query("SHOW DATABASES LIKE 't%\_tv'")->fetchAll(PDO::FETCH_COLUMN) as $db) {
    if (!preg_match('/^t([0-9]{1,9})_tv$/', $db, $m)) continue;
    $pdo->exec("DROP DATABASE `$db`");
    $ids[] = (int)$m[1];
  }
  foreach (array_unique($ids) as $id) $pdo->exec("DROP USER IF EXISTS 'u{$id}_tv'@'%'");
  unset($GLOBALS['TV_TENANT_ID']);
  $_SESSION = [];
  // the connector's failed-auth throttle files (app/storage/tally-auth): every request of the tests comes from one IP
  foreach (glob(TV_APP . '/storage/tally-auth/*') ?: [] as $t) @unlink($t);
  if (is_dir(TV_APP . '/storage/tally-auth')) @rmdir(TV_APP . '/storage/tally-auth');
}

function assert_eq($expected, $actual, string $msg = ''): void {
  if ($expected !== $actual) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_true($cond, string $msg = 'expected true'): void { if (!$cond) throw new Exception($msg); }
function assert_throws(callable $f, string $msg): Throwable {
  try { $f(); } catch (Throwable $e) { return $e; }
  throw new Exception("expected an exception: $msg");
}

// Run a PHP file in a separate CLI process. $env: name => value, or false to remove it from the environment.
// $extraExt: more extensions to load (e.g. ['curl']). Returns ['code', 'out', 'err'].
function tv_php(string $file, array $env = [], array $args = [], array $extraExt = []): array {
  $e = getenv();
  foreach ($env as $k => $v) { if ($v === false) unset($e[$k]); else $e[$k] = (string)$v; }
  $cmd = [PHP_BINARY, '-d', 'extension_dir=' . ini_get('extension_dir')];
  foreach (array_merge(['pdo_mysql', 'openssl', 'mbstring'], $extraExt) as $x) array_push($cmd, '-d', "extension=$x");
  $cmd = array_merge($cmd, [$file], $args);
  $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($file), $e);
  fclose($pipes[0]);
  $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]);
  return ['code' => proc_close($p), 'out' => (string)$out, 'err' => (string)$err];
}

// A throwaway PHP script in the scratch dir (removed by run.sh).
function tv_script(string $code): string {
  $dir = rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/scripts';
  if (!is_dir($dir)) mkdir($dir, 0700, true);
  $f = $dir . '/s' . bin2hex(random_bytes(6)) . '.php';
  file_put_contents($f, $code);
  return $f;
}

// root on the throwaway server (run.sh keeps its password in the scratch dir): only for checks tv_prov may not run.
function tv_root(): PDO {
  return tv_connect('root', trim((string)file_get_contents(rtrim((string)getenv('TV_TEST_SCRATCH'), '/') . '/root.pass')));
}

// ---- one HTTP request to an app script, through php-cgi ----
// tv_request('admin/dashboard.php', ['get' => [...], 'post' => [...], 'sid' => <session id>, 'central' => [path => answer|null],
//   'session_patch' => [...], 'env' => ['TVIEW_MODE' => false], 'app' => <another app dir>,
//   'body' => <raw request body>, 'headers' => [name => value], 'ext' => [more extensions, e.g. 'zip']]) runs <app>/<script> in its own
// php-cgi process, like php-fpm would: header()/exit work as on the server, and the fake thesunny.in answers come in
// through $GLOBALS['TV_CENTRAL_FAKE'] (set by request_prepend.php).
// Returns ['status', 'headers' (lower-case name => [values]), 'location', 'body', 'stderr', 'sid', 'session', 'calls'].
function tv_request(string $script, array $o = []): array {
  if (getenv('TV_TRACE')) fwrite(STDERR, "REQ $script\n");   // debugging aid: TV_TRACE=1 sh tests/tv/run.sh
  $file = ($o['app'] ?? TV_APP) . '/' . $script;
  $spec = tempnam(sys_get_temp_dir(), 'tvreq');
  file_put_contents($spec, json_encode(['central' => $o['central'] ?? [], 'session_patch' => $o['session_patch'] ?? []]));
  $cookies = ($o['cookies'] ?? []) + (isset($o['sid']) && $o['sid'] !== '' ? [session_name() => $o['sid']] : []);
  $raw = array_key_exists('body', $o);
  $post = $raw ? (string)$o['body'] : (isset($o['post']) ? http_build_query($o['post']) : '');
  $qs = http_build_query($o['get'] ?? []);
  $env = array_merge(getenv(), [
    'GATEWAY_INTERFACE' => 'CGI/1.1', 'REDIRECT_STATUS' => '200', 'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REQUEST_METHOD' => $o['method'] ?? (isset($o['post']) || $raw ? 'POST' : 'GET'), 'SCRIPT_FILENAME' => $file, 'SCRIPT_NAME' => '/' . $script,
    'PHP_SELF' => '/' . $script, 'QUERY_STRING' => $qs, 'REQUEST_URI' => '/' . $script . ($qs !== '' ? '?' . $qs : ''),
    'HTTP_HOST' => 'receivables.thesunny.in', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'tv-test',
    'HTTP_COOKIE' => implode('; ', array_map(fn($k, $v) => "$k=" . rawurlencode($v), array_keys($cookies), $cookies)),
    'CONTENT_TYPE' => $raw ? 'application/octet-stream' : 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => (string)strlen($post), 'TV_TEST_SPEC' => $spec,
  ]);
  foreach ($o['headers'] ?? [] as $k => $v) $env['HTTP_' . strtoupper(str_replace('-', '_', $k))] = (string)$v;
  foreach ($o['env'] ?? [] as $k => $v) { if ($v === false) unset($env[$k]); else $env[$k] = (string)$v; }
  $cmd = [dirname(PHP_BINARY) . '/php-cgi.exe', '-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_mysql',
    '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'session.save_path=' . session_save_path(),
    '-d', 'cgi.force_redirect=0', '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'error_reporting=' . E_ALL,
    '-d', 'auto_prepend_file=' . __DIR__ . '/request_prepend.php'];
  foreach ($o['ext'] ?? [] as $x) array_push($cmd, '-d', "extension=$x");
  $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($file), $env);
  fwrite($pipes[0], $post); fclose($pipes[0]);
  $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
  $res = is_file("$spec.out") ? json_decode((string)file_get_contents("$spec.out"), true) : ['session_id' => '', 'session' => [], 'calls' => []];
  @unlink($spec); @unlink("$spec.out");
  [$head, $body] = array_pad(preg_split("/\r?\n\r?\n/", (string)$out, 2), 2, '');
  $headers = [];
  foreach (preg_split("/\r?\n/", $head) as $line) {
    if (strpos($line, ':') === false) continue;
    [$k, $v] = array_map('trim', explode(':', $line, 2));
    $headers[strtolower($k)][] = $v;
  }
  $status = isset($headers['status']) ? (int)$headers['status'][0] : (isset($headers['location']) ? 302 : 200);
  return ['status' => $status, 'headers' => $headers, 'location' => $headers['location'][0] ?? '', 'body' => $body, 'stderr' => (string)$err,
    'sid' => $res['session_id'] ?? '', 'session' => $res['session'] ?? [], 'calls' => $res['calls'] ?? []];
}

function tv_call_paths(array $r): array { return array_column($r['calls'], 'path'); }
