<?php
// Small HTTP helpers. In tests (TS_TEST) json_out throws JsonOut instead of printing + exiting.

final class JsonOut extends Exception {
  public function __construct(public array $data, public int $status = 200) { parent::__construct(json_encode($data)); }
}

function now(): int { return $GLOBALS['TS_NOW'] ?? time(); }

function json_out(array $data, int $code = 200): never {
  if (!empty($GLOBALS['TS_TEST'])) throw new JsonOut($data, $code);
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

function body(): array {
  if (isset($GLOBALS['TS_BODY'])) return $GLOBALS['TS_BODY'];
  $ct = $_SERVER['CONTENT_TYPE'] ?? '';
  if (stripos($ct, 'application/json') !== false) {
    $j = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($j) ? $j : [];
  }
  return $_POST;
}

function client_ip(): string { return $_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'; }

function str_in(array $in, string $k, int $max = 200): string { return trim(mb_substr((string)($in[$k] ?? ''), 0, $max)); }

function header_out(string $name, string $value): void {
  if (!empty($GLOBALS['TS_TEST'])) { $GLOBALS['TS_HEADERS_OUT'][$name] = $value; return; }
  header("$name: $value");
}

final class TextOut extends Exception {
  public function __construct(public string $text, public string $type, public array $headers = []) { parent::__construct($text); }
}
// Plain-text response (CSV export). In tests it throws TextOut carrying body, type and headers.
function text_out(string $body, string $type, array $headers = []): never {
  if (!empty($GLOBALS['TS_TEST'])) throw new TextOut($body, $type, $headers);
  header("Content-Type: $type");
  foreach ($headers as $k => $v) header("$k: $v");
  echo $body;
  exit;
}
