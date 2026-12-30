<?php
// My Data: the owner's own notes (facts), private images (visuals) and PDFs (text only). Everything lives in marketing.sqlite
// plus /var/www/data/mydata/ (never under the media root; members download through the session-guarded mydata-file route, the owner has none). Loaded by the web side and the worker.

const MKT_MYDATA_MAX = 10 * 1024 * 1024;
const MKT_MYDATA_TITLE_MAX = 120;
const MKT_MYDATA_BODY_MAX = 4000;
const MKT_MYDATA_PDF_CHARS = 100000;
const MKT_MYDATA_VIDEO_MAX = 50 * 1024 * 1024;
const MKT_MYDATA_DOCX_XML_MAX = 5 * 1024 * 1024;
const MKT_MYDATA_TYPES_MSG = 'Allowed: JPG, PNG, WebP, PDF, TXT, DOCX, MP4 or MOV.';
const MKT_MYDATA_TYPES_MSG_WS0 = 'Only JPG, PNG, WebP or PDF files are allowed.'; // owner route, as before M2
const MKT_NOTE_CATEGORIES = ['product', 'service', 'offer', 'business', 'instruction', 'guideline', 'faq', 'reference'];
const MKT_DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

function mydata_root(): string {
  $d = mkt_ws_mydata_root();
  if (!is_dir($d)) @mkdir($d, 0750, true);
  return $d;
}

// 'YYYY-MM-DD' -> 23:59:59 IST of that day (unix), or null when it is not a real date.
function mydata_ist_end(string $date): ?int {
  $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Kolkata'));
  $e = DateTimeImmutable::getLastErrors();
  if (!$d || ($e && ($e['warning_count'] || $e['error_count'])) || $d->format('Y-m-d') !== $date) return null;
  return $d->setTime(23, 59, 59)->getTimestamp();
}
function mydata_ist_date(int $ts): string {
  return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d');
}

// A note is a usable fact only while it is active and not past valid_until.
function mydata_note_usable(array $n): bool {
  return (int)$n['active'] === 1 && ($n['valid_until'] === null || (int)$n['valid_until'] >= now());
}
// False for a manual:note:<id> page whose note is gone, inactive or expired (other urls are always fine). Guards kb_search between nightly runs.
function mydata_url_usable(string $url): bool {
  if (!preg_match('/^manual:note:(\d+)$/', $url, $m)) return true;
  $n = mkt_row('SELECT * FROM mydata_notes WHERE id = ?', [(int)$m[1]]);
  return $n && mydata_note_usable($n);
}
function mydata_note_sync(array $n): void {
  $url = 'manual:note:' . (int)$n['id'];
  if (mydata_note_usable($n)) kb_upsert($url, (string)$n['title'], trim((string)$n['title'] . "\n" . (string)$n['body']), [], 'manual');
  else kb_delete($url);
}

function mydata_note_save(array $in): array {
  $title = trim(is_string($in['title'] ?? null) ? $in['title'] : '');
  $body = trim(is_string($in['body'] ?? null) ? $in['body'] : '');
  if ($title === '') return mkt_admin_fail('Give the note a title.');
  if ($body === '') return mkt_admin_fail('The note is empty.');
  if (mb_strlen($title) > MKT_MYDATA_TITLE_MAX) return mkt_admin_fail('Title is longer than ' . MKT_MYDATA_TITLE_MAX . ' characters.');
  if (mb_strlen($body) > MKT_MYDATA_BODY_MAX) return mkt_admin_fail('Note is longer than ' . MKT_MYDATA_BODY_MAX . ' characters.');
  $until = null;
  if (isset($in['valid_until']) && $in['valid_until'] !== '') {
    $until = is_string($in['valid_until']) ? mydata_ist_end($in['valid_until']) : null;
    if ($until === null) return mkt_admin_fail('Valid-until must be a date like 2027-03-31.');
  }
  $cat = null;
  if (array_key_exists('category', $in)) {
    $cat = is_string($in['category']) ? $in['category'] : '';
    if (!in_array($cat, MKT_NOTE_CATEGORIES, true)) return mkt_admin_fail('Please choose a category.');
  }
  $active = empty($in['active']) || $in['active'] === 'false' ? 0 : 1;
  $id = (int)($in['id'] ?? 0); $t = now(); $db = mkt_db();
  if ($id > 0) {
    if (!mkt_row('SELECT id FROM mydata_notes WHERE id = ?', [$id])) return mkt_admin_fail('Note not found.');
    $db->prepare('UPDATE mydata_notes SET title = ?, body = ?, valid_until = ?, active = ?, updated_at = ? WHERE id = ?')->execute([$title, $body, $until, $active, $t, $id]);
    if ($cat !== null) $db->prepare('UPDATE mydata_notes SET category = ? WHERE id = ?')->execute([$cat, $id]);
  } else {
    $db->prepare('INSERT INTO mydata_notes (title, body, valid_until, active, created_at, updated_at, category) VALUES (?,?,?,?,?,?,?)')->execute([$title, $body, $until, $active, $t, $t, $cat ?? 'business']);
    $id = (int)$db->lastInsertId();
  }
  mydata_note_sync(['id' => $id, 'title' => $title, 'body' => $body, 'valid_until' => $until, 'active' => $active]);
  return ['ok' => true, 'id' => $id];
}

function mydata_note_delete(int $id): array {
  if (!mkt_row('SELECT id FROM mydata_notes WHERE id = ?', [$id])) return mkt_admin_fail('Note not found.');
  mkt_db()->prepare('DELETE FROM mydata_notes WHERE id = ?')->execute([$id]);
  kb_delete("manual:note:$id");
  return ['ok' => true];
}

// Nightly (from kb_refresh): expired or inactive notes leave the knowledge base, and so do rows of notes that no longer exist.
function mydata_expire(): int {
  $db = mkt_db(); $n = 0;
  $live = [];
  foreach ($db->query('SELECT * FROM mydata_notes')->fetchAll() as $note) {
    if (mydata_note_usable($note)) { $live['manual:note:' . $note['id']] = 1; continue; }
    $url = 'manual:note:' . $note['id'];
    if (mkt_row('SELECT url FROM kb_pages WHERE url = ?', [$url])) { kb_delete($url); $n++; }
  }
  foreach ($db->query("SELECT url FROM kb_pages WHERE url LIKE 'manual:note:%'")->fetchAll(PDO::FETCH_COLUMN) as $u) if (!isset($live[$u])) { kb_delete($u); $n++; }
  return $n;
}

// Display text only: no path parts, no control or markup characters, at most 120 characters. The disk name is never derived from it.
function mydata_clean_name(string $orig): string {
  $b = basename(str_replace('\\', '/', $orig));
  $b = preg_replace('/[\x00-\x1f\x7f<>"\'&]+/u', '', $b) ?? '';
  $b = trim(mb_substr($b, 0, 120));
  return $b !== '' ? $b : 'file';
}

function mydata_notes_shape(array $notes): array {
  foreach ($notes as &$n) {
    $n['expired'] = $n['valid_until'] !== null && (int)$n['valid_until'] < now();
    $n['valid_until'] = $n['valid_until'] === null ? null : mydata_ist_date((int)$n['valid_until']);
    $n['active'] = (int)$n['active'] === 1;
  }
  unset($n);
  return $notes;
}
const MYDATA_NOTE_COLS = 'id, title, body, category, valid_until, active, created_at, updated_at';
const MYDATA_FILE_COLS = 'id, kind, doc_type, name, bytes, text_status, created_at'; // never the disk path

function mydata_list(): array {
  $notes = mydata_notes_shape(mkt_db()->query('SELECT ' . MYDATA_NOTE_COLS . ' FROM mydata_notes ORDER BY id DESC')->fetchAll());
  $files = mkt_db()->query('SELECT ' . MYDATA_FILE_COLS . ' FROM mydata_files ORDER BY id DESC')->fetchAll();
  $videos = mkt_db()->query('SELECT id, name, bytes, created_at FROM mydata_videos ORDER BY id DESC')->fetchAll();
  return ['ok' => true, 'notes' => $notes, 'files' => $files, 'videos' => $videos];
}

// Bytes used by this workspace's files and videos (notes are text in the database and not counted).
function mydata_ws_usage_bytes(): int {
  $db = mkt_db();
  return (int)$db->query('SELECT COALESCE(SUM(bytes), 0) FROM mydata_files')->fetchColumn() + (int)$db->query('SELECT COALESCE(SUM(bytes), 0) FROM mydata_videos')->fetchColumn();
}

function mydata_like(string $q): string { return '%' . addcslashes($q, '%_\\') . '%'; }
// Case-insensitive search over notes, file and video names, and the text of documents. At most 50 of each.
function mydata_search(string $q): array {
  $q = trim($q); $db = mkt_db();
  if ($q === '') return ['notes' => [], 'files' => [], 'videos' => []];
  $like = mydata_like($q);
  $st = $db->prepare('SELECT ' . MYDATA_NOTE_COLS . " FROM mydata_notes WHERE title LIKE ? ESCAPE '\\' OR body LIKE ? ESCAPE '\\' ORDER BY id DESC LIMIT 50");
  $st->execute([$like, $like]); $notes = mydata_notes_shape($st->fetchAll());
  $ids = [];
  $st = $db->prepare("SELECT url FROM kb_pages WHERE url LIKE 'manual:pdf:%' AND text LIKE ? ESCAPE '\\' LIMIT 500"); $st->execute([$like]);
  foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) if (preg_match('/^manual:pdf:(\d+)$/', $u, $m)) $ids[] = (int)$m[1];
  $in = $ids ? ' OR id IN (' . implode(',', $ids) . ')' : '';
  $st = $db->prepare('SELECT ' . MYDATA_FILE_COLS . " FROM mydata_files WHERE name LIKE ? ESCAPE '\\'$in ORDER BY id DESC LIMIT 50");
  $st->execute([$like]); $files = $st->fetchAll();
  $st = $db->prepare("SELECT id, name, bytes, created_at FROM mydata_videos WHERE name LIKE ? ESCAPE '\\' ORDER BY id DESC LIMIT 50");
  $st->execute([$like]);
  return ['notes' => $notes, 'files' => $files, 'videos' => $st->fetchAll()];
}

// Plain text of a .docx: only word/document.xml is read, declared and actual size both capped at 5 MB. null when it is not a usable Word file.
function mydata_docx_text(string $path): ?string {
  $z = new ZipArchive();
  if ($z->open($path) !== true) return null;
  try {
    $st = $z->statName('word/document.xml');
    if (!$st || $st['size'] > MKT_MYDATA_DOCX_XML_MAX) return null;
    $h = $z->getStream('word/document.xml');
    if (!$h) return null;
    $xml = (string)stream_get_contents($h, MKT_MYDATA_DOCX_XML_MAX + 1); fclose($h);
  } finally { $z->close(); }
  if (strlen($xml) > MKT_MYDATA_DOCX_XML_MAX) return null;
  $paras = [];
  foreach (explode('</w:p>', $xml) as $p) {
    if (!preg_match_all('~<w:t(?:\s[^>]*)?>(.*?)</w:t>~s', $p, $m)) continue;
    $paras[] = html_entity_decode(implode('', $m[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
  }
  $text = mydata_clean_text(implode("\n", $paras));
  return $text === '' ? null : $text;
}
function mydata_clean_text(string $t): string {
  $t = trim(preg_replace('/[ \t]+\n/', "\n", preg_replace('/[^\P{C}\n\t]+/u', ' ', $t) ?? ''));
  return mb_substr($t, 0, MKT_MYDATA_PDF_CHARS);
}

// EXIF Orientation (tag 0x0112) of a JPEG, read from the first APP1 "Exif" segment; 1 (as stored) for anything else.
// No ext-exif in the image: a small bounds-checked parser of both byte orders. Never throws.
function mydata_jpeg_orientation(string $b): int {
  try {
    $n = strlen($b);
    if ($n < 4 || substr($b, 0, 2) !== "\xFF\xD8") return 1;
    $i = 2;
    while ($i + 4 <= $n && $b[$i] === "\xFF") {
      $m = ord($b[$i + 1]);
      if ($m === 0xDA || $m === 0xD9) return 1;                      // image data starts: no EXIF before it
      $len = unpack('n', substr($b, $i + 2, 2))[1];
      if ($len < 2 || $i + 2 + $len > $n) return 1;
      if ($m === 0xE1 && $len >= 16 && substr($b, $i + 4, 6) === "Exif\0\0") {
        $t = substr($b, $i + 10, $len - 8); $tn = strlen($t);
        $bo = substr($t, 0, 2);
        if ($bo !== 'MM' && $bo !== 'II') return 1;
        $u16 = fn(int $o) => $o + 2 <= $tn ? unpack($bo === 'MM' ? 'n' : 'v', substr($t, $o, 2))[1] : null;
        $u32 = fn(int $o) => $o + 4 <= $tn ? unpack($bo === 'MM' ? 'N' : 'V', substr($t, $o, 4))[1] : null;
        if ($u16(2) !== 42) return 1;
        $ifd = $u32(4); if ($ifd === null || $ifd < 8) return 1;
        $cnt = $u16($ifd); if ($cnt === null) return 1;
        for ($k = 0; $k < min($cnt, 200); $k++) {
          $e = $ifd + 2 + 12 * $k;
          if ($u16($e) !== 0x0112) continue;
          if ($u16($e + 2) !== 3) return 1;                            // SHORT
          $v = $u16($e + 8);
          return is_int($v) && $v >= 1 && $v <= 8 ? $v : 1;
        }
        return 1;
      }
      $i += 2 + $len;
    }
  } catch (Throwable $e) {}
  return 1;
}

// Turns a gd image the way its EXIF Orientation says, so the stored (metadata-free) copy displays upright.
function mydata_orient(GdImage $im, int $o): GdImage {
  if ($o === 2) imageflip($im, IMG_FLIP_HORIZONTAL);
  elseif ($o === 4) imageflip($im, IMG_FLIP_VERTICAL);
  elseif ($o === 5) imageflip($im, IMG_FLIP_VERTICAL);
  elseif ($o === 7) imageflip($im, IMG_FLIP_HORIZONTAL);
  $deg = match ($o) { 3 => 180, 5, 6, 7 => 270, 8 => 90, default => 0 }; // gd turns counter-clockwise
  if ($deg) { $r = @imagerotate($im, $deg, 0); if ($r instanceof GdImage) return $r; }
  return $im;
}

// Members only: re-encodes with gd (drops metadata and anything appended to the file). Dimensions are checked by the caller before this decodes.
// A JPEG's EXIF Orientation is applied first (the metadata that carried it is dropped).
function mydata_reencode(string $tmp, string $ext, string $dest): bool {
  $raw = (string)@file_get_contents($tmp);
  try { $im = @imagecreatefromstring($raw); } catch (Throwable $e) { return false; }
  if (!$im) return false;
  if ($ext === 'jpg') { try { $im = mydata_orient($im, mydata_jpeg_orientation($raw)); } catch (Throwable $e) {} }
  imagesavealpha($im, true);
  $ok = match ($ext) { 'jpg' => imagejpeg($im, $dest, 85), 'webp' => imagewebp($im, $dest, 85), default => imagepng($im, $dest) };
  if (!$ok) @unlink($dest);
  return (bool)$ok;
}

function mydata_store(string $tmp, int $size, string $orig): array {
  if ($tmp === '' || !is_file($tmp) || $size <= 0) return mkt_admin_fail('No file received.');
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
  $member = mkt_ws_current() > 0; // workspace 0 keeps exactly the pre-M2 types, limit and messages
  $video = $member && ($mime === 'video/mp4' || $mime === 'video/quicktime');
  $max = $video ? MKT_MYDATA_VIDEO_MAX : MKT_MYDATA_MAX;
  if ($size > $max || filesize($tmp) > $max) return mkt_admin_fail('File is larger than ' . intdiv($max, 1048576) . ' MB.');
  $named_docx = strtolower(pathinfo($orig, PATHINFO_EXTENSION)) === 'docx';
  [$kind, $ext, $doc] = match (true) {
    $mime === 'image/jpeg' => ['image', 'jpg', ''], $mime === 'image/png' => ['image', 'png', ''], $mime === 'image/webp' => ['image', 'webp', ''],
    $mime === 'application/pdf' => ['pdf', 'pdf', 'pdf'], !$member => ['', '', ''], $mime === 'text/plain' => ['pdf', 'txt', 'txt'],
    $mime === MKT_DOCX_MIME || ($mime === 'application/zip' && $named_docx) => ['pdf', 'docx', 'docx'],
    $mime === 'video/mp4' => ['video', 'mp4', ''], $mime === 'video/quicktime' => ['video', 'mov', ''],
    default => ['', '', ''],
  };
  if ($kind === '') return mkt_admin_fail($member ? MKT_MYDATA_TYPES_MSG : MKT_MYDATA_TYPES_MSG_WS0);
  if ($kind === 'video') { $fh = @fopen($tmp, 'rb'); $head = $fh ? (string)fread($fh, 8) : ''; if ($fh) fclose($fh); if (substr($head, 4, 4) !== 'ftyp') return mkt_admin_fail(MKT_MYDATA_TYPES_MSG); }
  if (mkt_ws_current() > 0 && mydata_ws_usage_bytes() + max($size, filesize($tmp)) > mkt_ws_storage_mb() * 1048576)
    return mkt_admin_fail('Your storage is full (' . mkt_ws_storage_mb() . ' MB). Delete some files first.');
  $text = null;
  if ($doc === 'txt') {
    $raw = (string)file_get_contents($tmp);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) return mkt_admin_fail('Text files must be UTF-8.');
    $text = mydata_clean_text($raw);
    if ($text === '') return mkt_admin_fail('This text file is empty.');
  } elseif ($doc === 'docx') {
    $text = mydata_docx_text($tmp);
    if ($text === null) return mkt_admin_fail('This Word file could not be read.');
  }
  $dir = mydata_root();
  if (!is_dir($dir)) return mkt_admin_fail('My Data folder is not available.');
  $file = bin2hex(random_bytes(16)) . '.' . $ext;
  $reenc = $kind === 'image' && $member;
  if ($reenc) {
    $dim = @getimagesize($tmp);
    if (!$dim || $dim[0] < 1 || $dim[1] < 1) return mkt_admin_fail('This image could not be read.');
    if ($dim[0] * $dim[1] > 16000000) return mkt_admin_fail('Image is too large (16 megapixels max). Please resize it.');
  }
  $db = mkt_db();
  // Member workspaces: usage check, file move and insert are one step, so two uploads cannot both slip under the cap.
  if ($member) $db->exec('BEGIN IMMEDIATE');
  $moved = false;
  try {
    if ($member && mydata_ws_usage_bytes() + max($size, filesize($tmp)) > mkt_ws_storage_mb() * 1048576) {
      $db->exec('ROLLBACK'); return mkt_admin_fail('Your storage is full (' . mkt_ws_storage_mb() . ' MB). Delete some files first.');
    }
    if ($reenc) {
      if (!mydata_reencode($tmp, $ext, "$dir/$file")) { if ($member) $db->exec('ROLLBACK'); return mkt_admin_fail('This image could not be read.'); }
      @unlink($tmp);
    } elseif (!@move_uploaded_file($tmp, "$dir/$file") && !(!empty($GLOBALS['TS_TEST']) && @rename($tmp, "$dir/$file"))) {
      if ($member) $db->exec('ROLLBACK'); return mkt_admin_fail('Could not save the file.');
    }
    $moved = true;
    @chmod("$dir/$file", 0640);
    $bytes = filesize("$dir/$file");
    if ($kind === 'video') {
      $db->prepare('INSERT INTO mydata_videos (name, path, bytes, created_at) VALUES (?,?,?,?)')->execute([mydata_clean_name($orig), $file, $bytes, now()]);
      $vid = (int)$db->lastInsertId();
      if ($member) $db->exec('COMMIT');
      return ['ok' => true, 'id' => $vid, 'kind' => 'video'];
    }
    $db->prepare('INSERT INTO mydata_files (kind, doc_type, name, path, bytes, text_status, created_at) VALUES (?,?,?,?,?,?,?)')
      ->execute([$kind, $doc, mydata_clean_name($orig), $file, $bytes, $doc === 'pdf' ? 'queued' : ($text !== null ? 'done' : 'none'), now()]);
    $id = (int)$db->lastInsertId();
    if ($member) $db->exec('COMMIT');
  } catch (Throwable $e) {
    if ($member) { try { $db->exec('ROLLBACK'); } catch (PDOException $x) {} }
    if ($moved && is_file("$dir/$file")) unlink("$dir/$file"); // the row never landed, so the file must not stay
    throw $e;
  }
  if ($doc === 'pdf') job_add('mydata_pdf', ['file_id' => $id]);
  if ($text !== null) kb_upsert("manual:pdf:$id", mydata_clean_name($orig), $text, [], 'manual');
  return ['ok' => true, 'id' => $id, 'kind' => $kind];
}
function mydata_upload($f): array {
  $mb = mkt_ws_current() > 0 ? 50 : 10;
  if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) return mkt_admin_fail("File is larger than $mb MB.");
  if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) return mkt_admin_fail('No file received.');
  if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) return mkt_admin_fail("File is larger than $mb MB.");
  if ($f['error'] !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) return mkt_admin_fail('No file received.');
  return mydata_store($f['tmp_name'], (int)($f['size'] ?? 0), (string)($f['name'] ?? ''));
}

// Absolute path of a stored file, or '' when the row has an odd name or the file is gone.
function mydata_file_path(array $row): string {
  $name = (string)$row['path'];
  if (!preg_match('/^[a-f0-9]{32}\.(jpg|png|webp|pdf|txt|docx|mp4|mov)$/', $name)) return '';
  $p = mydata_root() . '/' . $name;
  return is_file($p) ? $p : '';
}

// Streams a stored file (type 'file' or 'video') for preview or download. Under TS_TEST it throws a JsonOut with the headers and path.
function mydata_file_send(string $type, int $id, bool $download): never {
  $row = $type === 'video' ? mkt_row('SELECT * FROM mydata_videos WHERE id = ?', [$id]) : ($type === 'file' ? mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$id]) : null);
  $p = $row ? mydata_file_path($row) : '';
  if ($p === '') json_out(['ok' => false, 'msg' => 'File not found.'], 404);
  $ct = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'txt' => 'text/plain; charset=utf-8',
    'docx' => MKT_DOCX_MIME, 'mp4' => 'video/mp4', 'mov' => 'video/quicktime'][pathinfo($p, PATHINFO_EXTENSION)] ?? 'application/octet-stream';
  $clean = trim(preg_replace('/[\x00-\x1f\x7f"\\\\\/]+/u', '', (string)$row['name']) ?? '') ?: 'file';
  $ascii = preg_replace('/[^\x20-\x7e]/', '_', $clean);
  $h = ['Content-Type' => $ct, 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => 'sandbox', 'Cache-Control' => 'private, no-store',
    'Content-Disposition' => ($download ? 'attachment' : 'inline') . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($clean)];
  if (!empty($GLOBALS['TS_TEST'])) json_out(['ok' => true, 'path' => $p, 'headers' => $h]);
  header('Content-Length: ' . filesize($p));
  foreach ($h as $k => $v) header("$k: $v");
  readfile($p);
  exit;
}

function mydata_video_delete(int $id): array {
  $row = mkt_row('SELECT * FROM mydata_videos WHERE id = ?', [$id]);
  if (!$row) return mkt_admin_fail('File not found.');
  $p = mydata_file_path($row);
  if ($p !== '') @unlink($p);
  mkt_db()->prepare('DELETE FROM mydata_videos WHERE id = ?')->execute([$id]);
  return ['ok' => true];
}

// ---------- member routes (/api/mkt/my/mydata*) ----------
function mkt_member_mydata_list(array $g): array {
  $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
  $r = $q !== '' ? ['ok' => true] + mydata_search($q) : mydata_list();
  return $r + ['usage' => mydata_ws_usage_bytes(), 'cap' => mkt_ws_storage_mb() * 1048576, 'categories' => MKT_NOTE_CATEGORIES];
}
// Member routes: an id that is not in the member's workspace answers 404 (spec 6.11); the owner routes keep their 200 ok:false.
function mkt_member_mydata_note(array $g): array {
  $in = body(); $id = (int)($in['id'] ?? 0);
  if ($id > 0 && !mkt_row('SELECT id FROM mydata_notes WHERE id = ?', [$id])) json_out(['ok' => false, 'msg' => 'Note not found.'], 404);
  return mydata_note_save($in);
}
function mkt_member_mydata_note_delete(array $g): array {
  $id = (int)(body()['id'] ?? 0);
  if (!mkt_row('SELECT id FROM mydata_notes WHERE id = ?', [$id])) json_out(['ok' => false, 'msg' => 'Note not found.'], 404);
  return mydata_note_delete($id);
}
function mkt_member_mydata_upload(array $g): array {
  $key = 'mkt-upload:w' . mkt_ws_current();
  if (rate_count($key, 3600) >= 30) json_out(['ok' => false, 'msg' => 'Too many uploads. Please wait a while.'], 429);
  rate_hit($key);
  return mydata_upload($_FILES['file'] ?? null);
}
function mkt_member_mydata_file_delete(array $g): array {
  $in = body(); $id = (int)($in['id'] ?? 0);
  $tbl = ['video' => 'mydata_videos', 'file' => 'mydata_files'][$in['type'] ?? ''] ?? null;
  if ($tbl !== null && !mkt_row("SELECT id FROM $tbl WHERE id = ?", [$id])) json_out(['ok' => false, 'msg' => 'File not found.'], 404);
  return ($in['type'] ?? '') === 'video' ? mydata_video_delete($id) : (($in['type'] ?? '') === 'file' ? mydata_file_delete($id) : mkt_admin_fail('File not found.'));
}
function mkt_member_mydata_file(array $g): array {
  mydata_file_send(is_string($_GET['type'] ?? null) ? $_GET['type'] : '', is_string($_GET['id'] ?? null) ? (int)$_GET['id'] : 0, ($_GET['dl'] ?? '') === '1');
}
// Removes the row, its knowledge-base page (PDF) and the private file. Copies already made into campaigns stay.
// A brand logo pointing at this file is cleared (the brand falls back to the initials badge).
function mydata_file_delete(int $id): array {
  $row = mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$id]);
  if (!$row) return mkt_admin_fail('File not found.');
  $p = mydata_file_path($row);
  if ($p !== '') @unlink($p);
  mkt_db()->prepare('DELETE FROM mydata_files WHERE id = ?')->execute([$id]);
  kb_delete("manual:pdf:$id");
  if (mkt_setting('brand_logo') === (string)$id) mkt_setting_set('brand_logo', '');
  return ['ok' => true];
}

// Worker job: PDF -> text -> kb_pages (source 'manual'). A bad PDF ends as text_status 'failed' (no job retry).
function mydata_pdf(int $file_id): void {
  $row = mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$file_id]);
  if (!$row || $row['kind'] !== 'pdf' || !in_array($row['doc_type'], ['', 'pdf'], true)) return; // deleted meanwhile, or text already read
  $set = fn(string $s) => mkt_db()->prepare('UPDATE mydata_files SET text_status = ? WHERE id = ?')->execute([$s, $file_id]);
  $p = mydata_file_path($row);
  if ($p === '') { $set('failed'); return; }
  [$code, $out] = mkt_run(['pdftotext', '-layout', '-l', '30', $p, '-'], 60);
  $text = trim(preg_replace('/[ \t]+\n/', "\n", preg_replace('/[^\P{C}\n\t]+/u', ' ', (string)$out) ?? ''));
  $text = mb_substr($text, 0, MKT_MYDATA_PDF_CHARS);
  if ($code !== 0 || $text === '') { $set('failed'); return; }
  if (!mkt_row('SELECT id FROM mydata_files WHERE id = ?', [$file_id])) return; // deleted while pdftotext ran
  kb_upsert("manual:pdf:$file_id", (string)$row['name'], $text, [], 'manual');
  $set('done');
}

// The one place that lists My Data images as pickable visuals. Task 10 keeps this block only when the 'manual' source is selected.
function mydata_visual_lines(int $max = 20): string {
  $out = '';
  foreach (mkt_db()->query("SELECT id, name FROM mydata_files WHERE kind = 'image' ORDER BY id DESC LIMIT " . (int)$max)->fetchAll() as $r)
    $out .= 'VISUALS: mydata:' . (int)$r['id'] . ' — ' . str_replace(["\r", "\n"], ' ', (string)$r['name']) . "\n";
  return $out;
}

// 'mydata:<id>' -> a copy of the private image inside $src_dir (a campaign's .src folder), or '' when the file is gone.
function mydata_copy_to(int $id, string $src_dir): string {
  $row = mkt_row("SELECT * FROM mydata_files WHERE id = ? AND kind = 'image'", [$id]);
  $p = $row ? mydata_file_path($row) : '';
  if ($p === '') return '';
  if (!is_dir($src_dir) && !@mkdir($src_dir, 0755, true) && !is_dir($src_dir)) return '';
  $hash = substr((string)sha1_file($p), 0, 10); // content in the name: a reused id never picks up an older image
  $dest = "$src_dir/mydata-$id-$hash." . pathinfo($p, PATHINFO_EXTENSION);
  if (!is_file($dest) && !@copy($p, $dest)) return '';
  return $dest;
}
