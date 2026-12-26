<?php
// Admin image uploads: PNG/JPEG/WebP in, re-encoded with GD to WebP (original bytes never kept), random name, served at /uploads/.

const UPLOAD_MAX_BYTES = 3 * 1024 * 1024;
const UPLOAD_MAX_PX = 6000;
const UPLOAD_WIDTHS = ['logo' => 512, 'shot' => 1600];
const UPLOAD_FILE_RE = '/^[a-z0-9-]+-[a-f0-9]{16}\.webp$/';

function uploads_dir(): string { return rtrim(getenv('TS_UPLOADS') ?: '/var/www/uploads', '/\\'); }

// GD calls may warn on broken files; treat warnings/exceptions as "not an image".
function gd_try(callable $fn): mixed { try { return @$fn(); } catch (Throwable) { return false; } }

function image_store(string $tmpPath, int $size, string $role, string $slug): array {
  $fail = fn($m) => ['ok' => false, 'msg' => $m];
  if (!isset(UPLOAD_WIDTHS[$role])) return $fail('Image role must be logo or shot.');
  if (!preg_match('/^[a-z0-9-]{2,40}$/', $slug)) return $fail('Unknown project.');
  if ($size <= 0 || $tmpPath === '' || !is_file($tmpPath)) return $fail('No image received.');
  if ($size > UPLOAD_MAX_BYTES || filesize($tmpPath) > UPLOAD_MAX_BYTES) return $fail('Image is larger than 3 MB.');
  $info = gd_try(fn() => getimagesize($tmpPath));
  $types = [IMAGETYPE_PNG => 'imagecreatefrompng', IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_WEBP => 'imagecreatefromwebp'];
  if (!is_array($info) || !isset($types[$info[2]])) return $fail('Only PNG, JPEG or WebP images are allowed.');
  [$w, $h] = $info;
  if ($w < 1 || $h < 1 || $w > UPLOAD_MAX_PX || $h > UPLOAD_MAX_PX) return $fail('Image must be at most 6000 x 6000 pixels.');
  // A 6000x6000 truecolor bitmap is ~144 MB in GD; make room for source + scaled copy.
  $lim = ini_get('memory_limit');
  if ($lim !== '-1' && ini_parse_quantity($lim) < 400 * 1024 * 1024) ini_set('memory_limit', '400M');
  $src = gd_try(fn() => $types[$info[2]]($tmpPath));
  if (!$src instanceof GdImage) return $fail('The image file is damaged or not a real image.');
  if (!imageistruecolor($src)) imagepalettetotruecolor($src);
  $max = UPLOAD_WIDTHS[$role];
  [$nw, $nh] = $w > $max ? [$max, max(1, (int)round($h * $max / $w))] : [$w, $h];
  $dst = imagecreatetruecolor($nw, $nh);
  imagealphablending($dst, false); imagesavealpha($dst, true);
  imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
  imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
  unset($src);
  $dir = uploads_dir();
  if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return $fail('Upload folder is not available.');
  $file = $slug . '-' . bin2hex(random_bytes(8)) . '.webp';
  $tmp = "$dir/$file.tmp";
  $ok = gd_try(fn() => imagewebp($dst, $tmp, 85));
  unset($dst);
  if (!$ok || !@rename($tmp, "$dir/$file")) { if (is_file($tmp)) @unlink($tmp); return $fail('Could not save the image.'); }
  @chmod("$dir/$file", 0644);
  return ['ok' => true, 'file' => $file, 'w' => $nw, 'h' => $nh];
}

function upload_unlink(string $file): void {
  if (preg_match(UPLOAD_FILE_RE, $file) && is_file(uploads_dir() . "/$file")) @unlink(uploads_dir() . "/$file");
}

// Route glue for POST /api/admin/project-upload (multipart: slug, role, image).
function project_upload(array $in, mixed $f): array {
  $fail = fn($m) => ['ok' => false, 'msg' => $m];
  // post_max_size exceeded: PHP drops the whole body, so $_POST and $_FILES are both empty.
  if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) return $fail('Image is larger than 3 MB.');
  $slug = is_string($in['slug'] ?? null) ? $in['slug'] : ''; $role = is_string($in['role'] ?? null) ? $in['role'] : '';
  if (!isset(UPLOAD_WIDTHS[$role])) return $fail('Image role must be logo or shot.');
  if (!preg_match('/^[a-z0-9-]{2,40}$/', $slug) || !project_get($slug, true)) return $fail('Unknown project.');
  if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) return $fail('No image received.');
  if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return $fail('Image is larger than 3 MB.');
  if ($f['error'] !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) return $fail('No image received.');
  $r = image_store($f['tmp_name'], (int)($f['size'] ?? 0), $role, $slug);
  return $r['ok'] ? project_image_add($slug, $role, $r) : $r;
}
