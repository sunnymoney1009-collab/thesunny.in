<?php
// One HTTP function for every call to Meta/Google. Tests set $GLOBALS['MKT_HTTP_FAKE'] = fn($method, $url, $headers, $body, $timeout).
// Errors never carry header values or URLs (query strings can hold tokens or file_url).

function mkt_http(string $method, string $url, array $headers = [], $body = null, int $timeout = 60): array {
  if (!empty($GLOBALS['MKT_HTTP_FAKE']) && is_callable($GLOBALS['MKT_HTTP_FAKE'])) return ($GLOBALS['MKT_HTTP_FAKE'])($method, $url, $headers, $body, $timeout);
  if (!function_exists('curl_init')) throw new RuntimeException('curl extension missing');
  $json = false;
  foreach ($headers as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'application/json') !== false) $json = true;
  if (is_array($body)) $body = $json ? json_encode($body) : http_build_query($body);
  $got = [];
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => strtoupper($method), CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(15, $timeout), CURLOPT_HTTPHEADER => $headers,
    CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$got) {
      $p = strpos($line, ':');
      if ($p > 0) $got[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
      return strlen($line);
    },
  ]);
  if ($body !== null && $body !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  $raw = curl_exec($ch);
  if ($raw === false) {
    $err = (string)curl_error($ch); $code = curl_errno($ch);
    throw new RuntimeException(strtoupper($method) . ' request failed (curl ' . $code . '): ' . mkt_redact(preg_replace('~https?://\S+~', '[url]', $err)));
  }
  $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $j = json_decode((string)$raw, true);
  return ['status' => $status, 'headers' => $got, 'body' => (string)$raw, 'json' => is_array($j) ? $j : null];
}
