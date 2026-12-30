<?php
// Projects catalogue model: reads (decoded lists), validated save, YouTube id parsing. Logo/screenshots belong to the upload code.

const PROJECT_KINDS = ['saas', 'demo', 'case', 'soon'];

function project_decode(array $r): array {
  $list = fn($k) => json_decode((string)$r[$k], true) ?: [];
  return [
    'slug' => $r['slug'], 'title' => $r['title'], 'kind' => $r['kind'], 'blurb' => $r['blurb'], 'body' => $r['body'],
    'logo' => $r['logo'], 'screenshots' => $list('screenshots_json'), 'video_url' => $r['video_url'],
    'features' => $list('features_json'), 'benefits' => $list('benefits_json'), 'tech' => $list('tech_json'), 'faq' => $list('faq_json'),
    'docs_url' => $r['docs_url'], 'trial_eligible' => (int)$r['trial_eligible'], 'app_host' => $r['app_host'], 'host' => $r['host'],
    'published' => (int)$r['published'], 'sort' => (int)$r['sort'], 'case' => $list('case_json'), 'updated_at' => (int)$r['updated_at'],
  ];
}

function project_get(string $slug, bool $withDrafts = false): ?array {
  $st = db()->prepare('SELECT * FROM projects WHERE slug = ?' . ($withDrafts ? '' : ' AND published = 1')); $st->execute([$slug]);
  $r = $st->fetch();
  return $r ? project_decode($r) : null;
}
function projects_public(): array { return array_map('project_decode', db()->query('SELECT * FROM projects WHERE published = 1 ORDER BY sort, slug')->fetchAll()); }
function projects_admin(): array { return array_map('project_decode', db()->query('SELECT * FROM projects ORDER BY sort, slug')->fetchAll()); }

// Video id from a YouTube watch / youtu.be / embed link; anything else (other hosts, other schemes) is null.
function youtube_id(string $url): ?string {
  $p = parse_url(trim($url));
  if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host'])) return null;
  $host = strtolower($p['host']); $path = $p['path'] ?? '';
  $id = null;
  if ($host === 'youtu.be') $id = ltrim($path, '/');
  elseif (in_array($host, ['www.youtube.com', 'youtube.com', 'm.youtube.com'], true)) {
    if ($path === '/watch') { parse_str($p['query'] ?? '', $q); $id = is_string($q['v'] ?? null) ? $q['v'] : null; }
    elseif (str_starts_with($path, '/embed/')) $id = substr($path, 7);
  }
  return is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/', $id) ? $id : null;
}

function project_lines(string $text, int $max, string $label): array|string {
  $out = [];
  foreach (preg_split('/\R/', $text) as $l) {
    $l = trim($l); if ($l === '') continue;
    if (mb_strlen($l) > 160) return "$label: each line must be 160 characters or fewer.";
    $out[] = $l;
  }
  return count($out) > $max ? "$label: at most $max lines." : $out;
}

function project_save(array $in): array {
  $fail = fn($m) => ['ok' => false, 'msg' => $m];
  $s = fn($k) => trim((string)($in[$k] ?? ''));
  $slug = $s('slug');
  if (!preg_match('/^[a-z0-9-]{2,40}$/', $slug)) return $fail('Slug must be 2-40 characters: lowercase letters, digits and dashes.');
  $title = $s('title'); $len = mb_strlen($title);
  if ($len < 2 || $len > 80) return $fail('Title must be 2-80 characters.');
  $kind = $s('kind');
  if (!in_array($kind, PROJECT_KINDS, true)) return $fail('Unknown project kind.');
  $blurb = $s('blurb'); if (mb_strlen($blurb) > 240) return $fail('Short description is at most 240 characters.');
  $body = trim((string)($in['body'] ?? '')); if (mb_strlen($body) > 4000) return $fail('Long description is at most 4000 characters.');
  $lists = [];
  foreach (['features' => ['Features', 20], 'benefits' => ['Benefits', 20], 'tech' => ['Technology', 20]] as $k => [$label, $max]) {
    $r = project_lines((string)($in[$k] ?? ''), $max, $label);
    if (is_string($r)) return $fail($r);
    $lists[$k] = $r;
  }
  $faq = [];
  foreach (preg_split('/\R/', (string)($in['faq'] ?? '')) as $i => $l) {
    if (trim($l) === '') continue;
    $parts = explode(' :: ', $l, 2);
    if (count($parts) !== 2) return $fail('FAQ line ' . ($i + 1) . ' needs the form: question :: answer');
    [$q, $a] = [trim($parts[0]), trim($parts[1])];
    if ($q === '' || $a === '') continue;
    if (mb_strlen($q) > 160 || mb_strlen($a) > 600) return $fail('FAQ: question up to 160 and answer up to 600 characters.');
    $faq[] = ['q' => $q, 'a' => $a];
  }
  if (count($faq) > 15) return $fail('FAQ: at most 15 entries.');
  $video = $s('video_url');
  if ($video !== '' && youtube_id($video) === null) return $fail('Video must be a YouTube link.');
  $docs = $s('docs_url');
  if ($docs !== '' && (!str_starts_with($docs, 'https://') || !filter_var($docs, FILTER_VALIDATE_URL) || strlen($docs) > 300)) return $fail('Docs link must be a valid https:// URL.');
  $hosts = [];
  foreach (['app_host', 'host'] as $k) {
    $h = strtolower($s($k));
    if ($h !== '' && !preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $h)) return $fail('Host must be a domain name like app.example.com.');
    $hosts[$k] = $h === '' ? null : $h;
  }
  db()->prepare("INSERT INTO projects (slug, title, kind, blurb, body, video_url, features_json, benefits_json, tech_json, faq_json, docs_url, trial_eligible, app_host, host, published, sort, updated_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ON CONFLICT(slug) DO UPDATE SET title=excluded.title, kind=excluded.kind, blurb=excluded.blurb, body=excluded.body, video_url=excluded.video_url,
      features_json=excluded.features_json, benefits_json=excluded.benefits_json, tech_json=excluded.tech_json, faq_json=excluded.faq_json, docs_url=excluded.docs_url,
      trial_eligible=excluded.trial_eligible, app_host=excluded.app_host, host=excluded.host, published=excluded.published, sort=excluded.sort, updated_at=excluded.updated_at")
    ->execute([$slug, $title, $kind, $blurb, $body, $video === '' ? null : $video, json_encode($lists['features'], JSON_UNESCAPED_UNICODE), json_encode($lists['benefits'], JSON_UNESCAPED_UNICODE),
      json_encode($lists['tech'], JSON_UNESCAPED_UNICODE), json_encode($faq, JSON_UNESCAPED_UNICODE), $docs === '' ? null : $docs, empty($in['trial_eligible']) ? 0 : 1,
      $hosts['app_host'], $hosts['host'], empty($in['published']) ? 0 : 1, (int)($in['sort'] ?? 0), now()]);
  return ['ok' => true, 'slug' => $slug];
}

// Attach a stored image (from image_store) to a project: logo replaces the old one (its file is deleted), shots append up to 8.
// On refusal the just-stored file is removed so nothing is orphaned on disk.
function project_image_add(string $slug, string $role, array $stored): array {
  if (empty($stored['ok'])) return ['ok' => false, 'msg' => (string)($stored['msg'] ?? 'Image was not saved.')];
  $file = (string)($stored['file'] ?? '');
  if (!preg_match(UPLOAD_FILE_RE, $file) || !str_starts_with($file, "$slug-")) return ['ok' => false, 'msg' => 'Invalid image file.'];
  $fail = function (string $m) use ($file) { upload_unlink($file); return ['ok' => false, 'msg' => $m]; };
  if (!in_array($role, ['logo', 'shot'], true)) return $fail('Image role must be logo or shot.');
  $p = project_get($slug, true);
  if (!$p) return $fail('Unknown project.');
  if ($role === 'logo') {
    db()->prepare('UPDATE projects SET logo = ?, updated_at = ? WHERE slug = ?')->execute([$file, now(), $slug]);
    if ($p['logo'] && $p['logo'] !== $file) upload_unlink($p['logo']);
    return ['ok' => true, 'logo' => $file];
  }
  $shots = $p['screenshots'];
  if (count($shots) >= 8) return $fail('At most 8 screenshots per project. Delete one first.');
  $shots[] = ['file' => $file, 'w' => (int)$stored['w'], 'h' => (int)$stored['h']];
  db()->prepare('UPDATE projects SET screenshots_json = ?, updated_at = ? WHERE slug = ?')->execute([json_encode($shots), now(), $slug]);
  return ['ok' => true, 'screenshots' => $shots];
}

// Remove an image from a project's logo or screenshots and delete it from disk. The file must belong to that project.
function project_image_delete(string $slug, string $file): array {
  $fail = fn($m) => ['ok' => false, 'msg' => $m];
  if (!preg_match(UPLOAD_FILE_RE, $file)) return $fail('Invalid image file.');
  $p = project_get($slug, true);
  if (!$p) return $fail('Unknown project.');
  if ($p['logo'] === $file) {
    db()->prepare('UPDATE projects SET logo = NULL, updated_at = ? WHERE slug = ?')->execute([now(), $slug]);
  } else {
    $shots = array_values(array_filter($p['screenshots'], fn($s) => !is_array($s) || ($s['file'] ?? null) !== $file));
    if (count($shots) === count($p['screenshots'])) return $fail('That image does not belong to this project.');
    db()->prepare('UPDATE projects SET screenshots_json = ?, updated_at = ? WHERE slug = ?')->execute([json_encode($shots), now(), $slug]);
  }
  upload_unlink($file);
  return ['ok' => true];
}
