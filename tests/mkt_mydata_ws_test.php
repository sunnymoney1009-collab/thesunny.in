<?php
// My Data for member workspaces (M2 Task 6): txt/docx/video, categories, search, preview/download, storage cap, rate limit.
require_once __DIR__ . '/mkt_mydata_test.php';

function mdw_member(string $email = 'a@x.in'): int {
  mydata_env();
  $a = mkt_test_member($email); $w = mkt_ws_create($a['id'], 'A Co');
  mkt_member_guard(false);
  return $w;
}
function mdw_docx(string $xml, string $entry = 'word/document.xml'): string {
  $f = $GLOBALS['TS_UPL_ROOT'] . '/src/' . bin2hex(random_bytes(4)) . '.docx';
  $z = new ZipArchive(); $z->open($f, ZipArchive::CREATE);
  $z->addFromString('[Content_Types].xml', '<Types/>'); $z->addFromString($entry, $xml); $z->close();
  $b = (string)file_get_contents($f); @unlink($f); return $b;
}
function mdw_store(string $bytes, string $name): array { return mydata_store(mydata_tmp($bytes), strlen($bytes), $name); }
function mdw_mp4(int $pad = 100): string { return "\0\0\0\x18ftypisom\0\0\2\0isomiso2" . str_repeat("\0", $pad); }
function mdw_count(string $t): int { return (int)mkt_db()->query("SELECT COUNT(*) FROM $t")->fetchColumn(); }

function test_mydata_txt_and_docx_become_facts() {
  mdw_member();
  $t = "Diwali offer: 20% off\nBook before 31 Jan.";
  $r = mdw_store($t, 'offer.txt'); assert_true($r['ok'], json_encode($r));
  $row = mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$r['id']]);
  assert_eq('pdf', $row['kind']); assert_eq('txt', $row['doc_type']); assert_eq('done', $row['text_status']);
  assert_true((bool)preg_match('/^[a-f0-9]{32}\.txt$/', $row['path']));
  $kb = mydata_kb('manual:pdf:' . $r['id']); assert_eq('manual', $kb['source']); assert_true(str_contains($kb['text'], '20% off'));
  assert_eq(0, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind = 'mydata_pdf'")->fetchColumn(), 'no job for txt');
  $xml = '<w:document><w:body><w:p><w:r><w:t>Hello</w:t></w:r><w:r><w:t xml:space="preserve"> there &amp; co</w:t></w:r></w:p><w:p><w:r><w:t>World</w:t></w:r></w:p></w:body></w:document>';
  $d = mdw_store(mdw_docx($xml), 'price list.docx'); assert_true($d['ok'], json_encode($d));
  $row = mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$d['id']]);
  assert_eq('docx', $row['doc_type']); assert_eq('done', $row['text_status']); assert_eq('pdf', $row['kind']);
  assert_eq("Hello there & co\nWorld", mydata_kb('manual:pdf:' . $d['id'])['text']);
  $l = mdw_store("\xe9bad caf\xe9 text", 'old.txt'); assert_eq('Text files must be UTF-8.', $l['msg']);
}
function test_mydata_docx_bomb_rejected() {
  mdw_member();
  $r = mdw_store(mdw_docx('<w:document>' . str_repeat('<w:t>a</w:t>', 500000) . '</w:document>'), 'bomb.docx');
  assert_eq(false, $r['ok']); assert_eq('This Word file could not be read.', $r['msg']); assert_eq(0, mdw_count('mydata_files'));
  assert_eq([], glob(mydata_root() . '/*'));
}
function test_mydata_not_docx_zip_rejected() {
  mdw_member();
  $r = mdw_store(mdw_docx('<x/>', 'other.xml'), 'fake.docx');
  assert_eq('This Word file could not be read.', $r['msg']); assert_eq(0, mdw_count('mydata_files'));
  $r = mdw_store(mdw_docx('<x/>', 'a.txt'), 'noext.zip'); assert_eq('Allowed: JPG, PNG, WebP, PDF, TXT, DOCX, MP4 or MOV.', $r['msg']);
}
function test_mydata_video_upload_and_limits() {
  mdw_member();
  $r = mdw_store(mdw_mp4(), '../clip "one".mp4'); assert_true($r['ok'], json_encode($r)); assert_eq('video', $r['kind']);
  $v = mkt_row('SELECT * FROM mydata_videos WHERE id = ?', [$r['id']]);
  assert_true((bool)preg_match('/^[a-f0-9]{32}\.mp4$/', $v['path'])); assert_true(!str_contains($v['name'], '"'));
  assert_true(is_file(mydata_file_path($v)));
  assert_eq(0, mdw_count('mydata_files'));
  $mov = "\0\0\0\x14ftypqt  \0\0\0\0qt  " . str_repeat("\0", 50);
  assert_true(str_ends_with(mkt_row('SELECT path FROM mydata_videos WHERE id = ?', [mdw_store($mov, 'a.mov')['id']])['path'], '.mov'));
  assert_eq('File is larger than 50 MB.', mdw_store(mdw_mp4(51 * 1048576), 'big.mp4')['msg']);
  assert_eq('File is larger than 10 MB.', mdw_store(str_repeat('a', 11 * 1048576), 'big.txt')['msg']);
  assert_eq('Allowed: JPG, PNG, WebP, PDF, TXT, DOCX, MP4 or MOV.', mdw_store("\0\0\0\x18ftxxisom" . str_repeat("\0", 50), 'x.mp4')['msg']);
  assert_eq(2, mdw_count('mydata_videos'));
}
function test_mydata_storage_cap_member_only() {
  $w = mdw_member();
  $cap = mkt_ws_storage_mb() * 1048576; assert_eq(500, mkt_ws_storage_mb());
  mkt_db()->prepare("INSERT INTO mydata_videos (name, path, bytes, created_at) VALUES ('v', 'x', ?, 1)")->execute([$cap - 100]);
  assert_eq($cap - 100, mydata_ws_usage_bytes());
  $png = mydata_png();
  $r = mdw_store($png, 'a.png'); assert_eq(false, $r['ok']); assert_eq('Your storage is full (500 MB). Delete some files first.', $r['msg']);
  mkt_ws_use(0);
  mkt_db()->prepare("INSERT INTO mydata_videos (name, path, bytes, created_at) VALUES ('v', 'x', ?, 1)")->execute([$cap * 2]);
  assert_true(mdw_store($png, 'a.png')['ok'], 'workspace 0 is not capped');
}
function test_mydata_note_category_and_search() {
  mdw_member();
  $r = mydata_note_save(['title' => 'Festive', 'body' => 'Diwali discount on all plans', 'category' => 'offer']); assert_true($r['ok']);
  assert_eq('offer', mkt_row('SELECT category FROM mydata_notes WHERE id = ?', [$r['id']])['category']);
  assert_eq('Please choose a category.', mydata_note_save(['title' => 'T', 'body' => 'B', 'category' => 'nope'])['msg']);
  assert_eq('Please choose a category.', mydata_note_save(['title' => 'T', 'body' => 'B', 'category' => ''])['msg']);
  assert_eq('business', mkt_row('SELECT category FROM mydata_notes WHERE id = ?', [mydata_note_save(['title' => 'T', 'body' => 'B'])['id']])['category']);
  $f = mdw_store("Our DIWALI brochure text", 'brochure.txt');
  mdw_store(mdw_mp4(), 'diwali-reel.mp4');
  $s = mydata_search('diwali');
  assert_eq(1, count($s['notes'])); assert_eq('offer', $s['notes'][0]['category']);
  assert_eq([$f['id']], array_map(fn($x) => (int)$x['id'], $s['files']));
  assert_eq(1, count($s['videos']));
  assert_eq(['notes' => [], 'files' => [], 'videos' => []], mydata_search('zzz%'));
  mydata_note_save(['title' => 'Stock', 'body' => 'We hold 1000 units']);
  assert_eq(1, count(mydata_search('1000')['notes']), 'sanity');
  assert_eq(0, count(mydata_search('100%')['notes']), '% is literal');
  assert_eq(0, count(mydata_search('10_0')['notes']), '_ is literal');
  $g = mkt_mcall('GET /api/mkt/my/mydata'); assert_true($g['ok']); assert_eq(3, count($g['notes'])); assert_eq(1, count($g['videos']));
  $_GET['q'] = 'diwali'; $g = mkt_mcall('GET /api/mkt/my/mydata'); assert_eq(1, count($g['notes'])); assert_eq(1, count($g['files']));
}
function test_mydata_file_send_isolated() {
  $wa = mdw_member('a@x.in');
  $r = mdw_store(mydata_png(), 'logo "x".png'); $id = $r['id'];
  $_GET['type'] = 'file'; $_GET['id'] = (string)$id; $_GET['dl'] = '0';
  $o = mkt_mcall('GET /api/mkt/my/mydata-file');
  assert_eq(200, $o['_status']); assert_eq('image/png', $o['headers']['Content-Type']); assert_eq('nosniff', $o['headers']['X-Content-Type-Options']);
  assert_eq('sandbox', $o['headers']['Content-Security-Policy']); assert_true(str_starts_with($o['headers']['Content-Disposition'], 'inline;'));
  assert_true(!str_contains($o['headers']['Content-Disposition'], '"x"'), 'quotes stripped'); assert_true(is_file($o['path']));
  $_GET['dl'] = '1'; $o = mkt_mcall('GET /api/mkt/my/mydata-file'); assert_true(str_starts_with($o['headers']['Content-Disposition'], 'attachment;'));
  $_GET['type'] = 'video'; $o = mkt_mcall('GET /api/mkt/my/mydata-file'); assert_eq(404, $o['_status']); assert_eq('File not found.', $o['msg']);
  $b = mkt_test_member('b@x.in'); mkt_ws_create($b['id'], 'B Co');
  $_GET['type'] = 'file'; $_GET['id'] = (string)$id; unset($_GET['ws']);
  $o = mkt_mcall('GET /api/mkt/my/mydata-file'); assert_eq(404, $o['_status']); assert_eq('File not found.', $o['msg']);
}
function test_mydata_member_delete_removes_everything() {
  mdw_member();
  $t = mdw_store('some words', 'a.txt'); $v = mdw_store(mdw_mp4(), 'a.mp4');
  $tp = mydata_file_path(mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$t['id']])); $vp = mydata_file_path(mkt_row('SELECT * FROM mydata_videos WHERE id = ?', [$v['id']]));
  assert_true($tp !== '' && $vp !== '');
  assert_true(mkt_mcall('POST /api/mkt/my/mydata-file-delete', ['type' => 'file', 'id' => $t['id']])['ok']);
  assert_true(mkt_mcall('POST /api/mkt/my/mydata-file-delete', ['type' => 'video', 'id' => $v['id']])['ok']);
  assert_true(!is_file($tp) && !is_file($vp)); assert_eq(0, mdw_count('mydata_files')); assert_eq(0, mdw_count('mydata_videos'));
  assert_eq(null, mydata_kb('manual:pdf:' . $t['id']));
  assert_eq(false, mkt_mcall('POST /api/mkt/my/mydata-file-delete', ['type' => 'video', 'id' => $v['id']])['ok']);
  $n = mkt_mcall('POST /api/mkt/my/mydata-note', ['title' => 'T', 'body' => 'B', 'category' => 'faq']); assert_true($n['ok']);
  assert_true(mkt_mcall('POST /api/mkt/my/mydata-note-delete', ['id' => $n['id']])['ok']);
}
function test_mydata_upload_rate_limit() {
  $w = mdw_member();
  for ($i = 0; $i < 29; $i++) rate_hit("mkt-upload:w$w");
  $_FILES = [];
  $r1 = mkt_mcall('POST /api/mkt/my/mydata-upload');
  assert_eq(200, $r1['_status']); assert_eq('No file received.', $r1['msg']); // a real call: counted, not limited yet
  assert_eq(30, rate_count("mkt-upload:w$w", 3600));
  $r2 = mkt_mcall('POST /api/mkt/my/mydata-upload');
  assert_eq(429, $r2['_status']); assert_eq('Too many uploads. Please wait a while.', $r2['msg']);
  assert_eq(30, rate_count("mkt-upload:w$w", 3600), 'refused calls are not counted');
}
function test_mydata_member_big_image_rejected_cleanly() {
  mdw_member();
  $im = imagecreate(5000, 4000); imagecolorallocate($im, 10, 20, 30); ob_start(); imagepng($im); $png = ob_get_clean();
  assert_true(strlen($png) < 200000, 'tiny file, huge pixel count');
  $r = mdw_store($png, 'huge.png');
  assert_eq(false, $r['ok']); assert_eq('Image is too large (16 megapixels max). Please resize it.', $r['msg']);
  assert_eq(0, mdw_count('mydata_files')); assert_eq([], glob(mydata_root() . '/*'));
  assert_eq('This image could not be read.', mdw_store(substr(mydata_png(), 0, 40), 'broken.png')['msg']);
}
function test_mydata_ws0_image_stored_unchanged() {
  mydata_env(); mkt_ws_use(0);
  $png = mydata_png() . 'trailing-bytes';
  $r = mdw_store($png, 'a.png'); assert_true($r['ok']);
  $p = mydata_file_path(mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$r['id']]));
  assert_eq($png, file_get_contents($p), 'no re-encode for the owner');
}
function test_mydata_docx_actual_size_over_declared_is_rejected() {
  mdw_member();
  $zip = mdw_docx('<w:document>' . str_repeat('<w:t>a</w:t>', 500000) . '</w:document>');
  // patch the central directory entry of word/document.xml: declared uncompressed size -> 100 bytes
  $cd = strpos($zip, "PK\x01\x02");
  while ($cd !== false && substr($zip, $cd + 46, 17) !== 'word/document.xml') $cd = strpos($zip, "PK\x01\x02", $cd + 1);
  assert_true($cd !== false);
  $zip = substr_replace($zip, pack('V', 100), $cd + 24, 4);
  $tmp = mydata_tmp($zip); $z = new ZipArchive(); $z->open($tmp);
  assert_eq(100, $z->statName('word/document.xml')['size'], 'declared size is the lie'); $z->close();
  $r = mdw_store($zip, 'lie.docx');
  assert_eq('This Word file could not be read.', $r['msg']); assert_eq(0, mdw_count('mydata_files'));
}

// ---------- M2 final review ----------
function test_mydata_ws0_keeps_pre_m2_types_and_message() {
  mydata_env(); mkt_ws_use(0);
  $old = 'Only JPG, PNG, WebP or PDF files are allowed.';
  assert_eq($old, mdw_store('some words', 'a.txt')['msg']);
  assert_eq($old, mdw_store(mdw_docx('<w:document><w:p><w:t>Hi</w:t></w:p></w:document>'), 'a.docx')['msg']);
  assert_eq($old, mdw_store(mdw_mp4(), 'a.mp4')['msg']);
  assert_eq(0, mdw_count('mydata_files')); assert_eq(0, mdw_count('mydata_videos'));
  $big = mdw_mp4(MKT_MYDATA_MAX);
  assert_eq('File is larger than 10 MB.', mdw_store($big, 'big.mp4')['msg']);
}
// A gd JPEG with an EXIF APP1 (Orientation only) spliced in after SOI. $order 'MM' or 'II'.
function mdw_jpeg_orient(int $w, int $h, int $orient, string $order = 'MM'): string {
  $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 50, 50));
  ob_start(); imagejpeg($im, null, 90); $jpg = ob_get_clean();
  $p16 = fn(int $v) => $order === 'MM' ? pack('n', $v) : pack('v', $v);
  $p32 = fn(int $v) => $order === 'MM' ? pack('N', $v) : pack('V', $v);
  $tiff = $order . $p16(42) . $p32(8) . $p16(1) . $p16(0x0112) . $p16(3) . $p32(1) . $p16($orient) . "\0\0" . $p32(0);
  $app1 = "Exif\0\0" . $tiff;
  return "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
}
function test_mydata_member_jpeg_exif_orientation_applied() {
  mdw_member();
  foreach (['MM', 'II'] as $order) {
    $r = mdw_store(mdw_jpeg_orient(40, 20, 6, $order), "phone-$order.jpg"); assert_true($r['ok'], $order);
    $d = getimagesize(mydata_file_path(mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$r['id']])));
    assert_eq([20, 40], [$d[0], $d[1]], "rotated ($order)");
  }
  $r = mdw_store(mdw_jpeg_orient(40, 20, 1), 'plain.jpg');
  $d = getimagesize(mydata_file_path(mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$r['id']])));
  assert_eq([40, 20], [$d[0], $d[1]], 'orientation 1 untouched');
  foreach ([2, 3, 4, 5, 7, 8] as $o) assert_eq(in_array($o, [5, 7, 8], true) ? [20, 40] : [40, 20], (function () use ($o) {
    $r = mdw_store(mdw_jpeg_orient(40, 20, $o), "o$o.jpg"); $d = getimagesize(mydata_file_path(mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$r['id']]))); return [$d[0], $d[1]];
  })(), "orientation $o");
}
function test_mydata_exif_orientation_parser_never_throws() {
  assert_eq(6, mydata_jpeg_orientation(mdw_jpeg_orient(4, 2, 6)));
  assert_eq(8, mydata_jpeg_orientation(mdw_jpeg_orient(4, 2, 8, 'II')));
  assert_eq(1, mydata_jpeg_orientation(mdw_jpeg_orient(4, 2, 9)), 'out of range');
  assert_eq(1, mydata_jpeg_orientation(''));
  assert_eq(1, mydata_jpeg_orientation("\xFF\xD8\xFF\xE1\xFF\xFFExif\0\0MM"));
  assert_eq(1, mydata_jpeg_orientation("\xFF\xD8\xFF\xE1\0\x10Exif\0\0MM\0\x2A\xFF\xFF\xFF\xFF"));
  $good = mdw_jpeg_orient(4, 2, 6);
  for ($i = 4; $i < 40; $i++) mydata_jpeg_orientation(substr($good, 0, $i)); // truncated anywhere: no warning, no throw
  assert_eq(1, mydata_jpeg_orientation(random_bytes(64)));
}

// M4 Task 4: deleting the file that is the brand logo clears the brand_logo setting.
function test_brand_logo_cleared_on_file_delete() {
  mdw_member();
  $a = mdw_store(mydata_png(), 'a.png'); $b = mdw_store(mydata_png(), 'b.png');
  mkt_setting_set('brand_logo', (string)$a['id']);
  assert_true(mkt_mcall('POST /api/mkt/my/mydata-file-delete', ['type' => 'file', 'id' => $b['id']])['ok']);
  assert_eq((string)$a['id'], mkt_setting('brand_logo'), 'other file leaves it');
  assert_true(mkt_mcall('POST /api/mkt/my/mydata-file-delete', ['type' => 'file', 'id' => $a['id']])['ok']);
  assert_eq('', mkt_setting('brand_logo'));
}
