<?php
// Member websites and the ownership check. Only verified websites are crawled.

function mkt_ws_max_websites(): int { return mkt_ws_current() === 0 ? 2 : mkt_ws_limits()['mkt_max_websites']; }
function mkt_ws_max_pages(): int { return 100; }
function mkt_ws_storage_mb(): int { return mkt_ws_current() === 0 ? 500 : mkt_ws_limits()['mkt_storage_mb']; }

function mkt_site_same_origin(string $origin, string $url): bool {
  $a = parse_url($origin); $b = parse_url(trim($url));
  if (!$a || !$b || empty($b['host']) || empty($b['scheme'])) return false;
  $port = fn(array $p) => $p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80);
  return strtolower($a['scheme']) === strtolower($b['scheme']) && strtolower($a['host']) === strtolower($b['host']) && $port($a) === $port($b)
    && !isset($b['user']) && !isset($b['pass']);
}

function mkt_site_add(string $url, string $sitemap = '', array $extra_urls = []): array {
  $origin = mkt_norm_website($url);
  if ($origin === null) return ['ok' => false, 'msg' => 'Please enter a valid website address, like https://example.com.'];
  $sitemap = trim($sitemap);
  if ($sitemap !== '' && (strlen($sitemap) > 300 || !mkt_site_same_origin($origin, $sitemap))) return ['ok' => false, 'msg' => 'Sitemap must be on the same website.'];
  $urls = [];
  foreach ($extra_urls as $u) { $u = trim((string)$u); if ($u !== '') $urls[$u] = true; }
  $urls = array_keys($urls);
  if (count($urls) > 20) return ['ok' => false, 'msg' => 'You can add up to 20 product and service links.'];
  foreach ($urls as $u) if (strlen($u) > 300 || !mkt_site_same_origin($origin, $u)) return ['ok' => false, 'msg' => 'Product and service links must be on the same website.'];
  $db = mkt_db();
  $db->exec('BEGIN IMMEDIATE'); // count check and insert are one step, so two requests cannot both pass the cap
  try {
    $n = (int)$db->query('SELECT COUNT(*) FROM websites')->fetchColumn();
    if ($n >= mkt_ws_max_websites()) { $db->exec('ROLLBACK'); return ['ok' => false, 'msg' => 'You can add ' . mkt_ws_max_websites() . ' websites on your plan.']; }
    $st = $db->prepare('SELECT 1 FROM websites WHERE origin = ?'); $st->execute([$origin]);
    if ($st->fetchColumn()) { $db->exec('ROLLBACK'); return ['ok' => false, 'msg' => 'This website is already added.']; }
    $db->prepare('INSERT INTO websites (origin, kind, sitemap_url, extra_urls_json, token, created_at) VALUES (?,?,?,?,?,?)')
      ->execute([$origin, $n === 0 ? 'primary' : 'extra', $sitemap, json_encode($urls, JSON_UNESCAPED_SLASHES), bin2hex(random_bytes(12)), now()]);
    $id = (int)$db->lastInsertId();
    $db->exec('COMMIT');
    return ['ok' => true, 'id' => $id];
  } catch (Throwable $e) { try { $db->exec('ROLLBACK'); } catch (PDOException $x) {} throw $e; }
}

// True when the page's <head> carries <meta name="thesunny-verify" content="<token>"> (either attribute order, either quote).
function mkt_site_meta_has_token(string $html, string $token): bool {
  if (!preg_match('~<head\b[^>]*>(.*?)</head\s*>~is', $html, $h)) return false;
  $head = preg_replace('~<!--.*?-->~s', '', $h[1]);
  if (!preg_match_all('~<meta\b[^>]*>~i', $head, $tags)) return false;
  foreach ($tags[0] as $tag) {
    $at = [];
    if (preg_match_all('~([a-z][a-z0-9:_-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $tag, $m, PREG_SET_ORDER))
      foreach ($m as $x) $at[strtolower($x[1])] = $x[3] ?? $x[2];
    if (strtolower($at['name'] ?? '') === 'thesunny-verify' && isset($at['content']) && hash_equals($token, trim($at['content']))) return true;
  }
  return false;
}

function mkt_site_verify(int $id): array {
  $db = mkt_db();
  $st = $db->prepare('SELECT * FROM websites WHERE id = ?'); $st->execute([$id]);
  $s = $st->fetch();
  if (!$s) return ['ok' => false, 'msg' => 'Website not found.'];
  $key = 'mkt-verify:w' . mkt_ws_current();
  if (rate_count($key, 3600) >= 10) return ['ok' => false, 'msg' => 'Too many checks. Please try again in an hour.'];
  rate_hit($key);
  $method = null;
  $r = mkt_safe_fetch($s['origin'], $s['origin'], 2097152, null, $moved);
  if ($method === null && $moved === null && $r && $r['code'] === 200 && mkt_site_meta_has_token((string)$r['body'], $s['token'])) $method = 'meta';
  if ($method === null) { // DNS first for a redirected site: a matching TXT proves ownership whatever the home page does
    $want = 'thesunny-verify=' . $s['token'];
    foreach (mkt_dns_txt((string)parse_url($s['origin'], PHP_URL_HOST)) as $t) if (hash_equals($want, trim((string)$t, " \t\"")) ) { $method = 'dns'; break; }
  }
  if ($method === null && $moved !== null) { // the redirect is not followed (same origin only): the member adds the address it points to
    $msg = kb_redirect_msg($moved);
    $db->prepare('UPDATE websites SET checked_at = ?, last_error = ? WHERE id = ?')->execute([now(), $msg, $id]);
    return ['ok' => false, 'msg' => $msg];
  }
  if ($method === null) {
    $msg = 'We could not find the code on your home page or in your DNS yet.';
    $db->prepare('UPDATE websites SET checked_at = ?, last_error = ? WHERE id = ?')->execute([now(), $msg, $id]);
    return ['ok' => false, 'msg' => $msg];
  }
  $db->prepare("UPDATE websites SET verified_at = ?, method = ?, checked_at = ?, last_error = '' WHERE id = ?")->execute([now(), $method, now(), $id]);
  return ['ok' => true, 'method' => $method];
}

function mkt_site_delete(int $id): array {
  $db = mkt_db();
  $st = $db->prepare('SELECT kind, origin FROM websites WHERE id = ?'); $st->execute([$id]);
  $row = $st->fetch(); $k = $row ? $row['kind'] : false;
  if ($k === false) return ['ok' => false, 'msg' => 'Website not found.'];
  if ($k === 'primary' && (int)$db->query('SELECT COUNT(*) FROM websites')->fetchColumn() > 1) return ['ok' => false, 'msg' => 'Remove the other websites first.'];
  $db->prepare('DELETE FROM websites WHERE id = ?')->execute([$id]);
  // its crawled pages go too (origin ends in '/', so shop.abc.com.evil.com is not a prefix match); notes and documents stay
  $db->prepare("DELETE FROM kb_pages WHERE source = 'site' AND substr(url, 1, length(?)) = ?")->execute([$row['origin'], $row['origin']]);
  return ['ok' => true];
}

function mkt_sites_list(): array {
  $rows = mkt_db()->query("SELECT * FROM websites ORDER BY CASE kind WHEN 'primary' THEN 0 ELSE 1 END, id")->fetchAll();
  foreach ($rows as &$r) {
    $r['id'] = (int)$r['id'];
    $r['extra_urls'] = json_decode($r['extra_urls_json'], true) ?: [];
    $r['verify_meta'] = '<meta name="thesunny-verify" content="' . $r['token'] . '">';
    $r['verify_txt'] = 'thesunny-verify=' . $r['token'];
  }
  return ['ok' => true, 'sites' => $rows, 'max' => mkt_ws_max_websites()];
}

function mkt_kb_origins(): array {
  if (mkt_ws_current() === 0) return [KB_ORIGIN];
  return array_column(mkt_db()->query('SELECT origin FROM websites WHERE verified_at IS NOT NULL ORDER BY id')->fetchAll(), 'origin');
}

function mkt_member_sites(array $g): array { return mkt_sites_list(); }
function mkt_member_site_add(array $g): array {
  $in = body();
  $urls = preg_split('~\R~', (string)($in['urls'] ?? '')) ?: [];
  return mkt_site_add((string)($in['url'] ?? ''), (string)($in['sitemap_url'] ?? ''), $urls);
}
// A site id that is not in the guard's workspace is 404 (spec 6.11); the owner routes keep their 200 replies.
function mkt_member_site_id(): int {
  $id = (int)(body()['id'] ?? 0);
  if (!mkt_row('SELECT id FROM websites WHERE id = ?', [$id])) json_out(['ok' => false, 'msg' => 'Website not found.'], 404);
  return $id;
}
function mkt_member_site_verify(array $g): array { return mkt_site_verify(mkt_member_site_id()); }
function mkt_member_site_delete(array $g): array { return mkt_site_delete(mkt_member_site_id()); }

function mkt_url_in_origins(string $u): bool {
  foreach (mkt_kb_origins() as $o) if (str_starts_with($u, $o)) return true;
  return false;
}

function mkt_member_kb_list(array $g): array {
  $rows = mkt_db()->query("SELECT url, title, page_type, fetched_at FROM kb_pages WHERE source = 'site' ORDER BY url")->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$r) $r['fetched_at'] = (int)$r['fetched_at'];
  return ['ok' => true, 'pages' => $rows];
}
// Queues one kb_refresh job (the worker crawls); once an hour per workspace. A refresh already waiting uses no slot.
function mkt_member_kb_refresh(array $g): array {
  if ((int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'kb_refresh' AND status IN ('queued','running')")->fetchColumn() > 0)
    return ['ok' => true, 'msg' => 'A refresh is already queued.'];
  $key = 'mkt-kbrefresh:w' . mkt_ws_current();
  if (rate_count($key, 3600) >= 1) json_out(['ok' => false, 'msg' => 'You can refresh once an hour.'], 429);
  rate_hit($key);
  return mkt_kb_refresh_queue();
}
