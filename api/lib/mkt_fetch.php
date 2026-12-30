<?php
// SSRF-guarded outbound fetcher for member websites: public IPs only, IP pinned, same origin, manual redirects.

function mkt_ip_public(string $ip): bool {
  $b = @inet_pton($ip);
  if ($b === false) return false;
  if (strlen($b) === 4) {
    $n = unpack('N', $b)[1]; $a = $n >> 24; $o2 = ($n >> 16) & 255;
    if ($a === 0 || $a === 10 || $a === 127) return false;
    if ($a === 100 && $o2 >= 64 && $o2 <= 127) return false;
    if ($a === 169 && $o2 === 254) return false;
    if ($a === 172 && $o2 >= 16 && $o2 <= 31) return false;
    if ($a === 192 && $o2 === 168) return false;
    if ($a === 192 && $o2 === 0 && (ord($b[2]) === 0 || ord($b[2]) === 2)) return false;
    if ($a === 198 && ($o2 === 18 || $o2 === 19)) return false;
    return $a < 224;
  }
  if (strlen($b) !== 16) return false;
  $first10 = substr($b, 0, 10);
  if ($b === str_repeat("\0", 16) || $b === str_repeat("\0", 15) . "\1") return false;
  if ($first10 === str_repeat("\0", 10) && ord($b[10]) === 255 && ord($b[11]) === 255) return mkt_ip_public(inet_ntop(substr($b, 12))); // ::ffff:a.b.c.d
  if (substr($b, 0, 12) === str_repeat("\0", 12)) return false;                          // ::/96 IPv4-compatible
  if (substr($b, 0, 12) === "\0\x64\xff\x9b" . str_repeat("\0", 8)) return mkt_ip_public(inet_ntop(substr($b, 12))); // NAT64
  if (substr($b, 0, 2) === "\x20\x02") return mkt_ip_public(inet_ntop(substr($b, 2, 4)));  // 6to4
  $f = ord($b[0]);
  if (($f & 0xFE) === 0xFC) return false;                                                  // fc00::/7
  if ($f === 0xFE && (ord($b[1]) & 0xC0) === 0x80) return false;                           // fe80::/10
  if ($f === 0xFF) return false;                                                           // multicast
  return true;
}

function mkt_resolve(string $host): array {
  if (isset($GLOBALS['MKT_DNS_FAKE'])) return array_values($GLOBALS['MKT_DNS_FAKE'][$host] ?? []);
  $host = trim($host, '[]');
  if (filter_var($host, FILTER_VALIDATE_IP)) return [$host];
  $ips = [];
  foreach (@dns_get_record($host, DNS_A) ?: [] as $r) if (!empty($r['ip'])) $ips[] = $r['ip'];
  foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
  return $ips;
}

function mkt_dns_txt(string $host): array {
  if (isset($GLOBALS['MKT_TXT_FAKE'])) return array_values($GLOBALS['MKT_TXT_FAKE'][$host] ?? []);
  $out = [];
  foreach (@dns_get_record($host, DNS_TXT) ?: [] as $r) { $t = $r['txt'] ?? (isset($r['entries']) ? implode('', $r['entries']) : ''); if ($t !== '') $out[] = $t; }
  return $out;
}

// Seconds clock for fetch deadlines and the crawl budget; tests set $GLOBALS['MKT_CLOCK_FAKE'] (float).
function mkt_clock(): float { return isset($GLOBALS['MKT_CLOCK_FAKE']) ? (float)$GLOBALS['MKT_CLOCK_FAKE'] : microtime(true); }

const MKT_FETCH_SECS = 15; // one mkt_safe_fetch, all redirect hops together

// Real transport: curl pinned to $ip, no auto-redirects, body aborted past $max, at most $timeout seconds.
function mkt_fetch_curl(string $url, string $ip, int $max, float $timeout = MKT_FETCH_SECS): array {
  $p = parse_url($url); $host = $p['host']; $port = $p['port'] ?? ($p['scheme'] === 'https' ? 443 : 80);
  $body = ''; $headers = []; $over = false;
  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
    CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT_MS => max(1, (int)ceil($timeout * 1000)), CURLOPT_CONNECTTIMEOUT_MS => max(1, (int)ceil(min($timeout, MKT_FETCH_SECS) * 1000)),
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    CURLOPT_USERAGENT => 'thesunny-mkt-site/1 (+https://thesunny.in/)',
    CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) {
      $parts = explode(':', $line, 2); if (count($parts) === 2) $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
      return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$body, &$over, $max) {
      $body .= $chunk; if (strlen($body) > $max) { $over = true; return 0; } return strlen($chunk);
    },
  ]);
  curl_exec($ch); $err = curl_errno($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $prim = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP); curl_close($ch);
  if ($err !== 0 || $over || $code === 0) return ['code' => 0, 'headers' => [], 'body' => ''];
  $a = @inet_pton($prim); $b = @inet_pton($ip);
  if ($a === false || $b === false || $a !== $b) return ['code' => 0, 'headers' => [], 'body' => ''];
  return ['code' => $code, 'headers' => $headers, 'body' => $body];
}

function mkt_url_resolve_ref(string $base, string $loc): ?string {
  if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $loc)) return $loc;
  $p = parse_url($base); if (!$p || empty($p['host'])) return null;
  $auth = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
  if (str_starts_with($loc, '//')) return $p['scheme'] . ':' . $loc;
  if (str_starts_with($loc, '/')) return $auth . $loc;
  $dir = preg_replace('#[^/]*$#', '', $p['path'] ?? '/'); if ($dir === '') $dir = '/';
  $path = $dir . $loc; $out = [];
  $q = ''; if (($i = strpos($path, '?')) !== false) { $q = substr($path, $i); $path = substr($path, 0, $i); }
  foreach (explode('/', $path) as $seg) { if ($seg === '..') array_pop($out); elseif ($seg !== '.') $out[] = $seg; }
  $r = implode('/', $out); return $auth . ($r === '' || $r[0] !== '/' ? '/' . $r : $r) . $q;
}

// Plain LDH hostname (non-numeric TLD) or canonical IP literal; anything curl might normalise differently is refused.
function mkt_host_ok(string $h): bool {
  $t = trim($h, '[]');
  if (filter_var($t, FILTER_VALIDATE_IP)) return true;
  return (bool)preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9-]*[a-z][a-z0-9-]*$/', $h) && !str_contains($h, '_');
}

// $deadline (mkt_clock() seconds) caps the whole fetch; default and maximum is MKT_FETCH_SECS from now. When a redirect is
// refused because it leaves the origin, $refused gets the target's origin (e.g. https://www.abc.com/), else null.
function mkt_safe_fetch(string $url, string $origin, int $max_bytes = 2097152, ?float $deadline = null, ?string &$refused = null): ?array {
  $refused = null;
  $cap = mkt_clock() + MKT_FETCH_SECS;
  $deadline = $deadline === null ? $cap : min($deadline, $cap);
  $ohost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
  $os = parse_url($origin); $oscheme = strtolower($os['scheme'] ?? '');
  if ($ohost === '' || !in_array($oscheme, ['http', 'https'], true)) return null;
  $oport = $os['port'] ?? ($oscheme === 'https' ? 443 : 80); $prev_scheme = '';
  for ($hop = 0; $hop <= 5; $hop++) {
    $p = parse_url($url);
    if (!$p || empty($p['host']) || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || isset($p['user']) || isset($p['pass'])) return null;
    $host = strtolower($p['host']); $scheme = strtolower($p['scheme']);
    $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);
    $upgrade = $oscheme === 'http' && $oport === 80 && $scheme === 'https' && $port === 443;
    if ($host !== $ohost || (!($scheme === $oscheme && $port === $oport) && !$upgrade)) {
      if ($hop > 0 && mkt_host_ok($host)) $refused = $scheme . '://' . $host . (isset($p['port']) ? ':' . (int)$p['port'] : '') . '/';
      return null;
    }
    if (!mkt_host_ok($host)) return null;
    if ($prev_scheme === 'https' && $scheme === 'http') return null;
    $prev_scheme = $scheme;
    $ips = mkt_resolve($host);
    if (!$ips) return null;
    foreach ($ips as $ip) if (!mkt_ip_public($ip)) return null;
    $left = $deadline - mkt_clock();
    if ($left <= 0) return null;
    $r = isset($GLOBALS['MKT_FETCH_FAKE']) ? ($GLOBALS['MKT_FETCH_FAKE'])($url, $ips[0], $left) : mkt_fetch_curl($url, $ips[0], $max_bytes, $left);
    $code = (int)$r['code']; $h = $r['headers'] ?? [];
    if (in_array($code, [301, 302, 303, 307, 308], true) && !empty($h['location'])) {
      if ($hop === 5) return null;
      $next = mkt_url_resolve_ref($url, $h['location']);
      if ($next === null) return null;
      $url = $next; continue;
    }
    if ($code === 0 || strlen((string)$r['body']) > $max_bytes) return null;
    return ['code' => $code, 'body' => (string)$r['body'], 'url' => $url, 'type' => (string)($h['content-type'] ?? '')];
  }
  return null;
}
