<?php
// Helpers for the GST real-mode tests: clean state between tests, assertions, connections.

// gst_prov connection (no database selected), as tenant provisioning uses it.
function gst_prov(): PDO { return tenant_prov_pdo(); }

// Drop every tenant database and user, and forget per-process state (session, caches, overrides).
function gst_reset(): void {
  $pdo = gst_prov();
  $ids = range(1, 9);
  foreach ($pdo->query("SHOW DATABASES LIKE 't%\_gst'")->fetchAll(PDO::FETCH_COLUMN) as $db) {
    if (!preg_match('/^t([0-9]{1,9})_gst$/', $db, $m)) continue;
    $pdo->exec("DROP DATABASE `$db`");
    $ids[] = (int)$m[1];
  }
  foreach (array_unique($ids) as $id) $pdo->exec("DROP USER IF EXISTS 'u{$id}_gst'@'%'");
  unset($GLOBALS['GST_TENANT_PDO'], $GLOBALS['__company']);
  $_SESSION = [];
  setting('__reset');
}

function assert_eq($expected, $actual, string $msg = ''): void {
  if ($expected !== $actual) throw new Exception(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}
function assert_true($cond, string $msg = 'expected true'): void { if (!$cond) throw new Exception($msg); }
function assert_throws(callable $f, string $msg): Throwable {
  try { $f(); } catch (Throwable $e) { return $e; }
  throw new Exception("expected an exception: $msg");
}

// Run $f with db() pointed at tenant $id (as the app does after SSO), then restore.
function as_tenant(int $id, callable $f) {
  $_SESSION['tenant_id'] = $id; setting('__reset');
  try { return $f(); } finally { unset($_SESSION['tenant_id']); setting('__reset'); }
}

// ---- one HTTP request to an app script, through php-cgi ----
// gst_request('sso.php', ['get' => [...], 'post' => [...], 'sid' => <session id>, 'cookies' => [name => value],
//   'central' => [path => answer|null], 'nonce' => <the grant's nonce: redeem refuses any other n>, 'session_patch' => [...], 'env' => ['GST_MODE' => false]]) runs demos/gst-bill/app/<script> (or 'script_path')
// in a separate php-cgi process, like php-fpm would: the page's header()/exit work as on the server, and the fake
// thesunny.in answers come in through $GLOBALS['GST_CENTRAL_FAKE'] (set by request_prepend.php).
// Returns ['status', 'headers' (lower-case name => [values]), 'location', 'body', 'stderr', 'sid', 'session', 'calls'].
function gst_request(string $script, array $o = []): array {
  $file = $o['script_path'] ?? GST_APP . '/' . $script;
  $spec = tempnam(sys_get_temp_dir(), 'gstreq');
  file_put_contents($spec, json_encode(['central' => $o['central'] ?? [], 'session_patch' => $o['session_patch'] ?? []] + (isset($o['nonce']) ? ['nonce' => $o['nonce']] : [])));
  $cookies = ($o['cookies'] ?? []) + (isset($o['sid']) && $o['sid'] !== '' ? ['gstbill' => $o['sid']] : []);
  $post = isset($o['post']) ? http_build_query($o['post']) : '';
  $env = array_merge(getenv(), [
    'GATEWAY_INTERFACE' => 'CGI/1.1', 'REDIRECT_STATUS' => '200', 'SERVER_PROTOCOL' => 'HTTP/1.1',
    'REQUEST_METHOD' => isset($o['post']) ? 'POST' : 'GET', 'SCRIPT_FILENAME' => $file, 'SCRIPT_NAME' => '/' . $script,
    'QUERY_STRING' => http_build_query($o['get'] ?? []), 'REQUEST_URI' => '/' . $script . (($o['get'] ?? []) ? '?' . http_build_query($o['get']) : ''),
    'HTTP_HOST' => 'gst.thesunny.in', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'gst-test',
    'HTTP_COOKIE' => implode('; ', array_map(fn($k, $v) => "$k=" . rawurlencode($v), array_keys($cookies), $cookies)),
    'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CONTENT_LENGTH' => (string)strlen($post), 'GST_TEST_SPEC' => $spec,
  ]);
  foreach ($o['env'] ?? [] as $k => $v) { if ($v === false) unset($env[$k]); else $env[$k] = $v; }
  $cmd = [dirname(PHP_BINARY) . '/php-cgi.exe', '-n', '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_mysql',
    '-d', 'extension=openssl', '-d', 'extension=mbstring', '-d', 'session.save_path=' . session_save_path(),
    '-d', 'cgi.force_redirect=0', '-d', 'log_errors=1', '-d', 'display_errors=0', '-d', 'auto_prepend_file=' . __DIR__ . '/request_prepend.php'];
  $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($file), $env);
  fwrite($pipes[0], $post); fclose($pipes[0]);
  $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
  fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
  $res = is_file("$spec.out") ? json_decode((string)file_get_contents("$spec.out"), true) : ['session_id' => '', 'session' => [], 'calls' => []];
  @unlink($spec); @unlink("$spec.out");
  [$head, $body] = array_pad(preg_split("/\r?\n\r?\n/", $out, 2), 2, '');
  $headers = [];
  foreach (preg_split("/\r?\n/", $head) as $line) {
    if (strpos($line, ':') === false) continue;
    [$k, $v] = array_map('trim', explode(':', $line, 2));
    $headers[strtolower($k)][] = $v;
  }
  $status = isset($headers['status']) ? (int)$headers['status'][0] : (isset($headers['location']) ? 302 : 200);
  return ['status' => $status, 'headers' => $headers, 'location' => $headers['location'][0] ?? '', 'body' => $body, 'stderr' => $err,
    'sid' => $res['session_id'], 'session' => $res['session'], 'calls' => $res['calls']];
}
