<?php
// Website knowledge base: the only source of facts for the marketing agent. Pages live in kb_pages
// (source 'site' = crawled, 'app' = built from the projects/plans tables); kb_fts mirrors them for search.

const KB_ORIGIN = 'https://thesunny.in/';

function kb_html_text(string $html): array {
  $title = '';
  if (preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m)) $title = kb_clean($m[1]);
  $images = [];
  if (preg_match_all('~<img\b[^>]*?\bsrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~is', $html, $mm, PREG_SET_ORDER))
    foreach ($mm as $x) { $src = trim(html_entity_decode($x[1] !== '' ? $x[1] : (($x[2] ?? '') !== '' ? $x[2] : ($x[3] ?? '')))); if ($src !== '' && strncmp($src, 'data:', 5) !== 0) $images[] = $src; }
  $body = preg_replace('~<!--.*?-->~s', ' ', $html);
  $body = preg_replace('~<(head|script|style|nav|header|footer|noscript|svg|template)\b[^>]*>.*?</\1\s*>~is', ' ', $body);
  $text = kb_clean(strip_tags(preg_replace('~<(?:br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>~i', ' ', $body)));
  return ['title' => $title, 'text' => $text, 'images' => array_values(array_unique($images))];
}
function kb_clean(string $s): string {
  $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
}

function kb_upsert(string $url, string $title, string $text, array $images = [], string $source = 'site'): bool {
  $db = mkt_db();
  $imgs = json_encode(array_values($images), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  $hash = hash('sha256', $title . "\n" . $text . "\n" . $imgs);
  $st = $db->prepare('SELECT hash FROM kb_pages WHERE url = ?'); $st->execute([$url]);
  $old = $st->fetchColumn();
  if ($old === $hash) { $db->prepare('UPDATE kb_pages SET fetched_at = ? WHERE url = ?')->execute([now(), $url]); return false; }
  $db->prepare('INSERT INTO kb_pages (url, title, text, hash, fetched_at, source, images_json) VALUES (?,?,?,?,?,?,?)
    ON CONFLICT(url) DO UPDATE SET title = excluded.title, text = excluded.text, hash = excluded.hash, fetched_at = excluded.fetched_at, source = excluded.source, images_json = excluded.images_json')
    ->execute([$url, $title, $text, $hash, now(), $source, $imgs]);
  if (kb_fts_on()) {
    $db->prepare('DELETE FROM kb_fts WHERE url = ?')->execute([$url]);
    $db->prepare('INSERT INTO kb_fts (url, title, text) VALUES (?,?,?)')->execute([$url, $title, $text]);
  }
  return true;
}
function kb_fts_on(): bool { return (bool)mkt_db()->query("SELECT 1 FROM sqlite_master WHERE name = 'kb_fts'")->fetchColumn(); }
function kb_delete(string $url): void {
  $db = mkt_db();
  $db->prepare('DELETE FROM kb_pages WHERE url = ?')->execute([$url]);
  if (kb_fts_on()) $db->prepare('DELETE FROM kb_fts WHERE url = ?')->execute([$url]);
}

function kb_json_list(?string $j): array {
  $a = json_decode((string)$j, true);
  if (!is_array($a)) return [];
  $out = [];
  foreach ($a as $v) $out[] = is_array($v) ? implode(' — ', array_map('strval', array_filter($v, 'is_scalar'))) : (string)$v;
  return $out;
}
function kb_rupees(int $paise): string {
  return '₹' . ($paise % 100 ? number_format($paise / 100, 2) : number_format(intdiv($paise, 100)));
}

// A stored image reference (uploads file name, /site path or full URL) -> absolute https://thesunny.in/ URL, or '' (foreign, odd).
function kb_image_url(string $ref): string {
  $ref = trim($ref);
  if ($ref === '' || strlen($ref) > 300 || str_contains($ref, '..') || preg_match('/[\x00-\x1f"\'<>\\\\?#]/', $ref)) return '';
  if (str_starts_with($ref, KB_ORIGIN)) return $ref;
  if (preg_match('~^[a-z][a-z0-9+.-]*:|^//~i', $ref)) return '';
  if ($ref[0] === '/') return rtrim(KB_ORIGIN, '/') . implode('/', array_map('rawurlencode', explode('/', $ref)));
  if (str_contains($ref, '/')) return '';
  return KB_ORIGIN . 'uploads/' . rawurlencode($ref);
}
function kb_project_images(array $p): array {
  $refs = [(string)($p['logo'] ?? '')];
  $shots = json_decode((string)($p['screenshots_json'] ?? '[]'), true);
  foreach (is_array($shots) ? $shots : [] as $s) $refs[] = is_array($s) ? (string)($s['file'] ?? '') : (is_scalar($s) ? (string)$s : '');
  return array_values(array_unique(array_filter(array_map('kb_image_url', $refs), 'strlen')));
}

function kb_from_app(PDO $app): int {
  $keep = []; $n = 0;
  foreach ($app->query('SELECT * FROM projects WHERE published = 1 ORDER BY sort, slug')->fetchAll(PDO::FETCH_ASSOC) as $p) {
    $parts = [$p['title'], $p['blurb'], $p['body']];
    foreach (['features_json' => 'Features', 'benefits_json' => 'Benefits', 'faq_json' => 'FAQ'] as $col => $label) {
      $l = kb_json_list($p[$col] ?? ''); if ($l) $parts[] = $label . ': ' . implode('; ', $l);
    }
    $url = KB_ORIGIN . 'p/' . $p['slug'];
    kb_upsert($url, (string)$p['title'], trim(preg_replace('/\s+/u', ' ', implode(' ', array_filter($parts, 'strlen')))), kb_project_images($p), 'app');
    $keep[$url] = 1; $n++;
  }
  foreach ($app->query('SELECT * FROM plans WHERE active = 1 ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC) as $pl) {
    $url = KB_ORIGIN . 'plans#' . $pl['id'];
    $text = $pl['name'] . ' plan: ' . kb_rupees((int)$pl['price_paise']) . ' for ' . (int)$pl['days'] . ' days.';
    kb_upsert($url, $pl['name'] . ' plan', $text, [], 'app');
    $keep[$url] = 1; $n++;
  }
  foreach (mkt_db()->query("SELECT url FROM kb_pages WHERE source = 'app'")->fetchAll(PDO::FETCH_COLUMN) as $u) if (!isset($keep[$u])) kb_delete($u);
  return $n;
}

function kb_sitemap_urls(string $xml): array {
  if (!preg_match_all('~<loc>\s*(.*?)\s*</loc>~is', $xml, $m)) return [];
  return array_values(array_unique(array_filter(array_map(fn($u) => trim(html_entity_decode($u, ENT_QUOTES | ENT_XML1)), $m[1]), 'strlen')));
}

// $sources: optional kb_pages.source values to search in (site, app, manual); null = everything, [] = nothing.
function kb_search(string $q, int $n = 8, ?array $sources = null): array {
  $tokens = preg_split('/\s+/u', trim(preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $q) ?? ''), -1, PREG_SPLIT_NO_EMPTY);
  $tokens = array_slice(array_values(array_unique($tokens)), 0, 12);
  if (!$tokens || $sources === []) return [];
  $sources = $sources === null ? null : array_values(array_unique(array_map('strval', $sources)));
  $in = $sources === null ? '' : ' AND p.source IN (' . implode(',', array_fill(0, count($sources), '?')) . ')';
  $db = mkt_db(); $n = max(1, min(50, $n)); $want = $n; $n += 20; // spare rows: expired manual notes are dropped below
  if (kb_fts_on()) {
    $match = implode(' OR ', array_map(fn($t) => '"' . $t . '"', $tokens));
    $st = $db->prepare('SELECT f.url, f.title, f.text FROM kb_fts f JOIN kb_pages p ON p.url = f.url WHERE kb_fts MATCH ?' . $in . ' ORDER BY bm25(kb_fts) LIMIT ' . $n);
    $st->execute(array_merge([$match], $sources ?? []));
  } else {
    $w = []; $args = [];
    foreach ($tokens as $t) { $w[] = '(p.title LIKE ? OR p.text LIKE ?)'; $args[] = $args[] = '%' . $t . '%'; }
    $st = $db->prepare('SELECT p.url, p.title, p.text FROM kb_pages p WHERE (' . implode(' OR ', $w) . ')' . $in . ' LIMIT ' . $n);
    $st->execute(array_merge($args, $sources ?? []));
  }
  $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => mydata_url_usable($r['url'])));
  return array_map(fn($r) => ['url' => $r['url'], 'title' => $r['title'], 'snippet' => mb_substr($r['text'], 0, 1200)], array_slice($rows, 0, $want));
}

// $fetch(url): ?string. Only https://thesunny.in/ URLs are ever fetched.
function kb_refresh(callable $fetch): array {
  $db = mkt_db(); $changed = 0;
  mydata_expire(); // notes past valid_until stop being facts, whatever the sitemap fetch does
  $xml = $fetch(KB_ORIGIN . 'sitemap.xml');
  if (!is_string($xml) || $xml === '') return ['changed' => 0, 'total' => (int)$db->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn()];
  $urls = array_values(array_filter(kb_sitemap_urls($xml), fn($u) => strncmp($u, KB_ORIGIN, strlen(KB_ORIGIN)) === 0));
  if (!$urls) return ['changed' => 0, 'total' => (int)$db->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn()]; // error page / index / foreign-only: keep the KB
  $appUrls =$db->query("SELECT url FROM kb_pages WHERE source = 'app'")->fetchAll(PDO::FETCH_COLUMN);
  foreach ($urls as $u) {
    if (in_array($u, $appUrls, true)) continue;
    $html = $fetch($u);
    if (!is_string($html) || $html === '') continue;
    $r = kb_html_text($html);
    $imgs = array_map(fn($s) => $s[0] === '/' && ($s[1] ?? '') !== '/' ? rtrim(KB_ORIGIN, '/') . $s : $s, $r['images']);
    if (kb_upsert($u, $r['title'], $r['text'], $imgs, 'site')) $changed++;
  }
  foreach ($db->query("SELECT url FROM kb_pages WHERE source = 'site'")->fetchAll(PDO::FETCH_COLUMN) as $u)
    if (strncmp($u, KB_ORIGIN, strlen(KB_ORIGIN)) === 0 && !in_array($u, $urls, true)) { kb_delete($u); $changed++; }
  mkt_event('kb_refresh', "KB refreshed: $changed changed");
  return ['changed' => $changed, 'total' => (int)$db->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn()];
}

// ---- Member workspaces: crawl only the workspace's own verified websites into its own kb_pages. ----

// Guess a page's type from the URL path words first, then the title words (first word that matches, left to right).
function kb_page_type(string $url, string $title): string {
  static $map = [
    'pricing' => ['pricing', 'price', 'prices', 'plan', 'plans', 'rates', 'packages'],
    'contact' => ['contact', 'contacts', 'reach', 'enquiry', 'inquiry'],
    'faq' => ['faq', 'faqs', 'questions', 'help'],
    'about' => ['about', 'company', 'story', 'team'],
    'product' => ['product', 'products', 'shop', 'store', 'catalogue', 'catalog'],
    'service' => ['service', 'services', 'solutions', 'offerings'],
    'blog' => ['blog', 'news', 'article', 'articles', 'post', 'posts'],
  ];
  $word = [];
  foreach ($map as $type => $words) foreach ($words as $w) $word[$w] = $type;
  foreach ([(string)parse_url($url, PHP_URL_PATH), $title] as $src)
    foreach (preg_split('/[^a-z0-9]+/', strtolower($src), -1, PREG_SPLIT_NO_EMPTY) as $t)
      if (isset($word[$t])) return $word[$t];
  return 'other';
}

// Disallowed path prefixes of the "User-agent: *" group. Missing or odd robots.txt disallows nothing.
function kb_robots_disallow(string $txt): array {
  $out = []; $in = false; $seen_rule = false;
  foreach (preg_split('/\R/', $txt) as $line) {
    $line = trim(preg_replace('/#.*/', '', $line));
    if ($line === '' || !str_contains($line, ':')) continue;
    [$k, $v] = array_map('trim', explode(':', $line, 2)); $k = strtolower($k);
    if ($k === 'user-agent') { if ($seen_rule) { $in = false; $seen_rule = false; } if ($v === '*') $in = true; continue; }
    $seen_rule = true;
    if ($in && $k === 'disallow' && $v !== '' && $v[0] === '/') $out[] = $v;
  }
  return $out;
}

function kb_path_disallowed(string $path, array $disallow): bool {
  foreach ($disallow as $d) if (str_starts_with($path, $d)) return true;
  return false;
}

function kb_fetch_html(string $url, string $origin, ?float $until = null, ?string &$refused = null): ?array {
  $r = mkt_safe_fetch($url, $origin, 2097152, $until, $refused);
  if (!$r || $r['code'] !== 200 || $r['body'] === '' || !preg_match('~html~i', $r['type'])) return null;
  return $r;
}

// Same-origin, fragment-free, unique URLs from a list of raw URLs/hrefs resolved against $base.
function kb_same_origin_urls(array $raw, string $origin, string $base): array {
  $out = [];
  foreach ($raw as $u) {
    $u = trim(html_entity_decode((string)$u));
    if ($u === '' || strlen($u) > 300 || preg_match('~^(mailto|tel|javascript|data):~i', $u)) continue;
    $abs = mkt_url_resolve_ref($base, preg_replace('/#.*/', '', $u));
    if ($abs === null || $abs === '' || !mkt_site_same_origin($origin, $abs)) continue;
    $out[$abs] = true;
  }
  return array_keys($out);
}

// URLs worth crawling on one site: its extra links, then sitemap(s), else the home page and its links.
// Returns null when nothing could be read at all (so the caller keeps the pages it already has). Fetches stop at $until;
// $redirect gets the origin a refused cross-origin redirect pointed to (else null).
function kb_site_urls(array $site, array $disallow, ?float $until = null, ?string &$redirect = null): ?array {
  $origin = $site['origin']; $found = []; $redirect = null; $ref = null;
  $extra = json_decode((string)$site['extra_urls_json'], true);
  $sm = trim((string)$site['sitemap_url']) !== '' ? $site['sitemap_url'] : $origin . 'sitemap.xml';
  $reachable = false; $map = [];
  $r = mkt_safe_fetch($sm, $origin, 2097152, $until, $ref); $redirect = $ref;
  if ($r && $r['code'] === 200) {
    $reachable = true; $xml = $r['body'];
    if (stripos($xml, '<sitemapindex') !== false) {
      $children = array_slice(kb_same_origin_urls(kb_sitemap_urls($xml), $origin, $sm), 0, 5);
      foreach ($children as $c) { $cr = mkt_safe_fetch($c, $origin, 2097152, $until); if ($cr && $cr['code'] === 200) $map = array_merge($map, kb_same_origin_urls(kb_sitemap_urls($cr['body']), $origin, $c)); }
    } else $map = kb_same_origin_urls(kb_sitemap_urls($xml), $origin, $sm);
  }
  if (!$map) {
    $home = kb_path_disallowed("/", $disallow) ? null : kb_fetch_html($origin, $origin, $until, $ref);
    $redirect ??= $ref;
    if ($home) {
      $reachable = true;
      preg_match_all('~<a\b[^>]*?\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~is', $home['body'], $m, PREG_SET_ORDER);
      $hrefs = array_map(fn($x) => $x[1] !== '' ? $x[1] : ($x[2] ?? ''), $m);
      $map = array_merge([$origin], kb_same_origin_urls($hrefs, $origin, $home['url']));
    }
  }
  $found = array_merge(kb_same_origin_urls(is_array($extra) ? $extra : [], $origin, $origin), $map);
  if (!$reachable && !$found) return null;
  $out = [];
  foreach ($found as $u) {
    $path = (string)(parse_url($u, PHP_URL_PATH) ?: '/');
    if (kb_path_disallowed($path, $disallow)) continue;
    $out[$u] = true;
  }
  return array_keys($out);
}

const KB_WS_BUDGET_SECS = 150; // one member crawl holds the single worker at most this long (plus the fetch in flight)
const KB_ERR_UNREACHABLE = 'We could not read your home page or sitemap.';
const KB_ERR_ROBOTS = 'Your robots.txt blocks all pages.';
const KB_ERR_NO_PAGES = 'No pages could be read from your website.';
function kb_redirect_msg(string $to): string { return "Your site redirects to $to. Please add that address instead."; }

// Member workspaces only (current workspace DB). Returns ['changed', 'total', 'skipped'].
// Stops early when the budget is used up or the worker is stopping: sites not finished keep their pages.
// A site where no page could be read keeps its pages (outage); a robots.txt that blocks "/" empties the site on purpose.
// Each crawled site gets websites.last_error ('' on success).
function kb_refresh_ws(): array {
  if (mkt_ws_current() === 0) throw new LogicException('kb_refresh_ws is for member workspaces only');
  $db = mkt_db(); $changed = 0; $skipped = 0; $left = mkt_ws_max_pages();
  $until = mkt_clock() + KB_WS_BUDGET_SECS; $stopped = false;
  mydata_expire();
  $sites = $db->query('SELECT * FROM websites WHERE verified_at IS NOT NULL ORDER BY CASE kind WHEN \'primary\' THEN 0 ELSE 1 END, id')->fetchAll();
  $keep = []; $keepOrigins = [];
  $halt = function () use (&$stopped, $until): bool { if (!empty($GLOBALS['MKT_STOP']) || mkt_clock() >= $until) $stopped = true; return $stopped; };
  $err = fn(array $s, string $e) => $db->prepare('UPDATE websites SET last_error = ? WHERE id = ?')->execute([$e, (int)$s['id']]);
  foreach ($sites as $s) {
    $origin = $s["origin"];
    if ($left <= 0 || $halt()) { $keepOrigins[$origin] = true; continue; } // cap or budget used up: no fetch, existing pages stay
    $rref = null;
    $rb = mkt_safe_fetch($origin . 'robots.txt', $origin, 2097152, $until, $rref);
    $dis = $rb && $rb['code'] === 200 ? kb_robots_disallow($rb['body']) : [];
    if (kb_path_disallowed('/', $dis)) { $err($s, KB_ERR_ROBOTS); continue; } // reachable but empty: its pages are purged below
    $urls = kb_site_urls($s, $dis, $until, $redirect);
    $redirect ??= $rref;
    if ($halt()) { $keepOrigins[$origin] = true; continue; }
    if ($urls === null) { $keepOrigins[$origin] = true; $err($s, $redirect !== null ? kb_redirect_msg($redirect) : KB_ERR_UNREACHABLE); continue; }
    $ok = 0;
    foreach ($urls as $u) {
      if ($left <= 0 || $halt()) break;
      $left--; $keep[$u] = true;
      $r = kb_fetch_html($u, $origin, $until);
      if (!$r) { $skipped++; continue; }
      $ok++;
      $p = kb_html_text($r['body']);
      $imgs = [];
      foreach ($p['images'] as $src) { $abs = mkt_url_resolve_ref($r['url'], $src); if ($abs !== null && preg_match('~^https?://~i', $abs) && strlen($abs) <= 500) $imgs[] = $abs; }
      if (kb_upsert($u, $p['title'], $p['text'], array_values(array_unique($imgs)), 'site')) $changed++;
      $db->prepare('UPDATE kb_pages SET page_type = ? WHERE url = ?')->execute([kb_page_type($u, $p['title']), $u]);
    }
    if ($stopped) { $keepOrigins[$origin] = true; if ($ok) $err($s, ''); continue; } // unvisited URLs keep their pages
    if ($ok === 0) { $keepOrigins[$origin] = true; $err($s, $redirect !== null ? kb_redirect_msg($redirect) : KB_ERR_NO_PAGES); continue; }
    $err($s, '');
  }
  $origins = array_column($sites, 'origin');
  foreach ($db->query("SELECT url FROM kb_pages WHERE source = 'site'")->fetchAll(PDO::FETCH_COLUMN) as $u) {
    if (isset($keep[$u])) continue;
    $o = null; foreach ($origins as $x) if (mkt_site_same_origin($x, $u)) $o = $x;
    if ($o !== null && isset($keepOrigins[$o])) continue;
    kb_delete($u); $changed++;
  }
  mkt_event('kb_refresh', "KB refreshed: $changed changed" . ($stopped ? ' (stopped early)' : ''));
  return ['changed' => $changed, 'total' => (int)$db->query('SELECT COUNT(*) FROM kb_pages')->fetchColumn(), 'skipped' => $skipped];
}
