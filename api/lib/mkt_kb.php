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

function kb_search(string $q, int $n = 8): array {
  $tokens = preg_split('/\s+/u', trim(preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $q) ?? ''), -1, PREG_SPLIT_NO_EMPTY);
  $tokens = array_slice(array_values(array_unique($tokens)), 0, 12);
  if (!$tokens) return [];
  $db = mkt_db(); $n = max(1, min(50, $n));
  if (kb_fts_on()) {
    $match = implode(' OR ', array_map(fn($t) => '"' . $t . '"', $tokens));
    $st = $db->prepare('SELECT f.url, f.title, f.text FROM kb_fts f WHERE kb_fts MATCH ? ORDER BY bm25(kb_fts) LIMIT ' . $n);
    $st->execute([$match]);
  } else {
    $w = []; $args = [];
    foreach ($tokens as $t) { $w[] = '(title LIKE ? OR text LIKE ?)'; $args[] = $args[] = '%' . $t . '%'; }
    $st = $db->prepare('SELECT url, title, text FROM kb_pages WHERE ' . implode(' OR ', $w) . ' LIMIT ' . $n);
    $st->execute($args);
  }
  return array_map(fn($r) => ['url' => $r['url'], 'title' => $r['title'], 'snippet' => mb_substr($r['text'], 0, 1200)], $st->fetchAll(PDO::FETCH_ASSOC));
}

// $fetch(url): ?string. Only https://thesunny.in/ URLs are ever fetched.
function kb_refresh(callable $fetch): array {
  $db = mkt_db(); $changed = 0;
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
