<?php
// My Data (Task 8): notes as facts, private images and PDFs, nothing under the media root, campaign copies survive deletes.
require_once __DIR__ . '/../worker/lib/render.php';

function mydata_env(): void {
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  putenv('TS_MKT_MYDATA=' . $GLOBALS['TS_UPL_ROOT'] . '/mydata');
  $media = $GLOBALS['TS_UPL_ROOT'] . '/media'; putenv("TS_MKT_MEDIA=$media");
  if (!is_dir($media)) mkdir($media, 0777, true); // realpath() of a missing dir is false
}
function mydata_tmp(string $bytes): string { $f = $GLOBALS['TS_UPL_ROOT'] . '/src/' . bin2hex(random_bytes(4)); file_put_contents($f, $bytes); return $f; }
function mydata_png(): string { return render_png(20, 20); }
function mydata_kb(string $url): ?array { return mkt_row('SELECT * FROM kb_pages WHERE url = ?', [$url]) ?: null; }

function test_mydata_note_crud_and_kb_manual() {
  mydata_env(); admin_in();
  $r = mktadm_post('/api/mkt/mydata-note', ['title' => 'Diwali offer', 'body' => 'Annual plan 20 percent off till 31 Jan.', 'valid_until' => '2027-01-31', 'active' => true]);
  assert_eq(true, $r['ok'], json_encode($r)); $id = $r['id'];
  $kb = mydata_kb("manual:note:$id");
  assert_eq('manual', $kb['source']); assert_eq('Diwali offer', $kb['title']);
  assert_true(str_contains($kb['text'], '20 percent'));
  assert_eq(strtotime('2027-01-31 23:59:59 Asia/Kolkata'), (int)mkt_db()->query("SELECT valid_until FROM mydata_notes WHERE id = $id")->fetchColumn(), '23:59:59 IST');
  $r2 = mktadm_post('/api/mkt/mydata-note', ['id' => $id, 'title' => 'Diwali offer', 'body' => 'Changed text', 'valid_until' => null, 'active' => true]);
  assert_eq($id, $r2['id']); assert_true(str_contains(mydata_kb("manual:note:$id")['text'], 'Changed text'));
  $l = mktadm_get('/api/mkt/mydata');
  assert_eq(1, count($l['notes'])); assert_eq([], $l['files']); assert_eq(null, $l['notes'][0]['valid_until']);
  assert_eq(false, mktadm_post('/api/mkt/mydata-note', ['title' => str_repeat('a', 121), 'body' => 'x', 'active' => true])['ok'], 'title limit');
  assert_eq(false, mktadm_post('/api/mkt/mydata-note', ['title' => 't', 'body' => str_repeat('a', 4001), 'active' => true])['ok'], 'body limit');
  assert_eq(false, mktadm_post('/api/mkt/mydata-note', ['title' => 't', 'body' => 'x', 'valid_until' => '2027-02-30', 'active' => true])['ok'], 'bad date');
  // inactive leaves the KB, active again returns
  mktadm_post('/api/mkt/mydata-note', ['id' => $id, 'title' => 'T', 'body' => 'B', 'active' => false]);
  assert_eq(null, mydata_kb("manual:note:$id"));
  mktadm_post('/api/mkt/mydata-note', ['id' => $id, 'title' => 'T', 'body' => 'B', 'active' => true]);
  assert_true(mydata_kb("manual:note:$id") !== null);
  assert_eq(true, mktadm_post('/api/mkt/mydata-note-delete', ['id' => $id])['ok']);
  assert_eq(null, mydata_kb("manual:note:$id"));
  assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM mydata_notes')->fetchColumn());
  assert_eq(false, mktadm_post('/api/mkt/mydata-note-delete', ['id' => $id])['ok']);
}

function test_mydata_expired_note_removed_from_kb() {
  mydata_env();
  $id = mydata_note_save(['title' => 'Offer', 'body' => 'Free setup', 'valid_until' => '2027-01-05', 'active' => 1])['id'];
  assert_true(mydata_kb("manual:note:$id") !== null, 'valid through the whole day in IST');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 23:59:59 Asia/Kolkata'); assert_eq(0, mydata_expire());
  $GLOBALS['TS_NOW'] = strtotime('2027-01-06 00:00:00 Asia/Kolkata');
  assert_eq(1, mydata_expire()); assert_eq(null, mydata_kb("manual:note:$id"));
  // saving an already-expired note never indexes it
  $id2 = mydata_note_save(['title' => 'Old', 'body' => 'Old', 'valid_until' => '2027-01-01', 'active' => 1])['id'];
  assert_eq(null, mydata_kb("manual:note:$id2"));
  // kb_refresh runs the expiry too (the sitemap fetch fails here, which must not matter)
  kb_upsert("manual:note:$id", 'Offer', 'Free setup', [], 'manual');
  kb_refresh(fn($u) => null);
  assert_eq(null, mydata_kb("manual:note:$id"));
}

function test_mydata_upload_rejects_other_types_and_size() {
  mydata_env(); admin_in();
  foreach (['gif' => "GIF89a" . str_repeat("\0", 50), 'php' => '<?php echo 1;', 'exe' => "MZ" . str_repeat("\0", 100)] as $k => $bytes)
    assert_eq(false, mydata_store(mydata_tmp($bytes), strlen($bytes), "x.$k")['ok'], $k);
  $png = mydata_png();
  $big = mydata_tmp($png . str_repeat('A', MKT_MYDATA_MAX));
  assert_eq(false, mydata_store($big, filesize($big), 'big.png')['ok'], 'over 10 MB');
  assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM mydata_files')->fetchColumn());
  assert_eq(true, mydata_store(mydata_tmp($png), strlen($png), 'a.png')['ok']);
  foreach (['pdf' => "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"] as $bytes) assert_eq(true, mydata_store(mydata_tmp($bytes), strlen($bytes), 'b.pdf')['ok']);
  // the route refuses anything that is not a real HTTP upload
  $_FILES = ['file' => ['name' => 'a.png', 'tmp_name' => mydata_tmp($png), 'error' => 0, 'size' => strlen($png)]];
  assert_eq(false, mktadm_post('/api/mkt/mydata-upload', [])['ok']); $_FILES = [];
}

function test_mydata_files_stored_outside_media() {
  mydata_env();
  $png = mydata_png(); $r = mydata_store(mydata_tmp($png), strlen($png), '../../etc/<b>passwd</b>.png');
  $row = mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$r['id']]);
  assert_true((bool)preg_match('/^[a-f0-9]{32}\.png$/', $row['path']), 'random name');
  $abs = mydata_root() . '/' . $row['path'];
  assert_true(is_file($abs));
  assert_true(!str_starts_with(realpath($abs), realpath(mkt_admin_media_root()) . DIRECTORY_SEPARATOR) && !str_starts_with(realpath($abs), realpath(mkt_media_root()) . DIRECTORY_SEPARATOR), 'outside the media root');
  assert_true(!str_contains($row['name'], '/') && !str_contains($row['name'], '<') && mb_strlen($row['name']) <= 120, 'display name is path-free and markup-free');
  assert_eq(120, mb_strlen(mydata_clean_name(str_repeat('é', 300))));
  admin_in();
  assert_true(!isset(mktadm_get('/api/mkt/mydata')['files'][0]['path']), 'list never shows the disk path');
}

function test_mydata_pdf_job_indexes_text() {
  mydata_env();
  $pdf = "%PDF-1.4\n" . str_repeat('x', 40);
  $id = mydata_store(mydata_tmp($pdf), strlen($pdf), 'Price list.pdf')['id'];
  $job = mkt_db()->query("SELECT * FROM jobs WHERE kind = 'mydata_pdf'")->fetch();
  assert_eq(['file_id' => $id], json_decode($job['payload_json'], true));
  assert_eq('queued', mkt_row('SELECT text_status FROM mydata_files WHERE id = ?', [$id])['text_status']);
  $calls = [];
  $GLOBALS['MKT_RUN_FAKE'] = function (array $a) use (&$calls) { $calls[] = $a; return [0, "Plan A  Rs 999\n" . str_repeat('y', 150000), '']; };
  try { mkt_dispatch(['kind' => 'mydata_pdf', 'payload' => ['file_id' => $id]]); } finally { unset($GLOBALS['MKT_RUN_FAKE']); }
  assert_eq(['pdftotext', '-layout', '-l', '30'], array_slice($calls[0], 0, 4));
  assert_eq('-', end($calls[0])); assert_true(str_ends_with($calls[0][4], '.pdf'));
  $kb = mydata_kb("manual:pdf:$id");
  assert_eq(['manual', 'Price list.pdf'], [$kb['source'], $kb['title']]);
  assert_eq(100000, mb_strlen($kb['text'])); assert_true(str_starts_with($kb['text'], 'Plan A'));
  assert_eq('done', mkt_row('SELECT text_status FROM mydata_files WHERE id = ?', [$id])['text_status']);
  // a PDF with no text ends 'failed' and indexes nothing
  $GLOBALS['MKT_RUN_FAKE'] = fn(array $a) => [1, '', 'bad'];
  try { mydata_pdf($id); } finally { unset($GLOBALS['MKT_RUN_FAKE']); }
  assert_eq('failed', mkt_row('SELECT text_status FROM mydata_files WHERE id = ?', [$id])['text_status']);
  // deleting the file removes the KB page and the private file
  $abs = mydata_root() . '/' . mkt_row('SELECT path FROM mydata_files WHERE id = ?', [$id])['path'];
  assert_eq(true, mydata_file_delete($id)['ok']);
  assert_eq(null, mydata_kb("manual:pdf:$id")); assert_true(!is_file($abs));
  mydata_pdf($id); // job for a deleted file: no error
}

function test_mydata_image_copied_into_campaign() {
  [$cid, $vid, $key, $media, [$p]] = render_setup([['format' => 'ig_post', 'visual' => ['screenshot' => 'mydata:1']]]);
  putenv('TS_MKT_MYDATA=' . $media . '-private');
  $png = mydata_png(); $r = mydata_store(mydata_tmp($png), strlen($png), 'shop.png');
  assert_eq(1, $r['id']);
  assert_true(str_contains(mydata_visual_lines(), 'VISUALS: mydata:1 — shop.png'), 'listed as a visual');
  assert_true(str_contains(mkt_context('x'), 'VISUALS: mydata:1 — shop.png'));
  assert_eq('mydata:1', json_decode(mkt_norm_piece('ig_post', ['visual' => ['screenshot' => 'mydata:1']])['visual_json'], true)['screenshot']);
  assert_eq('', json_decode(mkt_norm_piece('ig_post', ['visual' => ['screenshot' => 'mydata:x']])['visual_json'], true)['screenshot']);
  render_fake_run($run); render_fake_ai($ai);
  try {
    render_piece($p);
    assert_eq(0, count($ai), 'My Data image used, no AI background');
    $copies = glob("$media/$key/v1/.src/mydata-1-*.png"); assert_eq(1, count($copies)); $copy = $copies[0];
    $stored = mydata_root() . '/' . mkt_row('SELECT path FROM mydata_files WHERE id = ?', [1])['path'];
    assert_true(is_file($stored));
    assert_true(is_file($copy), 'copied into the campaign folder');
    assert_eq('rendered', mkt_row('SELECT status FROM pieces WHERE id = ?', [$p])['status']);
    mydata_file_delete(1);
    assert_true(is_file($copy), 'campaign copy survives the delete');
    assert_true(!is_file($stored), 'private file gone');
    // a deleted source falls back to an AI background (and is logged as an event)
    $GLOBALS['MKT_LOG'] = [];
    [$bg, $kind] = render_bg('mydata:1', 'waves', 'post', "$media/$key/v1/.bg2", $p, $cid);
    assert_eq('ai', $kind);
    assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'mydata_missing'")->fetchColumn());
    assert_eq(1, count($GLOBALS['MKT_LOG']), 'logged');
  } finally { unset($GLOBALS['MKT_LOG']); render_cleanup(); rm_tree($media . '-private'); }
}

function test_mydata_routes_require_admin() {
  mktadm_setup();
  foreach (['GET /api/mkt/mydata', 'POST /api/mkt/mydata-note', 'POST /api/mkt/mydata-note-delete', 'POST /api/mkt/mydata-upload', 'POST /api/mkt/mydata-file-delete'] as $k) {
    assert_true(isset(routes()[$k]), "$k exists");
    [$m, $p] = explode(' ', $k, 2);
    assert_eq(401, call('route', $m, $p)['_status'], "$k needs the owner session");
  }
}

function test_mydata_expired_note_not_returned_before_nightly_refresh() {
  mydata_env();
  $id = mydata_note_save(['title' => 'Zorbaflex offer', 'body' => 'Zorbaflex free setup', 'valid_until' => '2027-01-05', 'active' => 1])['id'];
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 23:59:59 Asia/Kolkata');
  assert_eq(["manual:note:$id"], array_column(kb_search('Zorbaflex'), 'url'));
  assert_true(str_contains(mkt_context('Zorbaflex'), 'Zorbaflex free setup'));
  $GLOBALS['TS_NOW'] = strtotime('2027-01-06 00:00:01 Asia/Kolkata');
  assert_true(mydata_kb("manual:note:$id") !== null, 'still in kb_pages: no refresh ran');
  assert_eq([], kb_search('Zorbaflex'), 'kb_search skips the expired note');
  assert_true(!str_contains(mkt_context('Zorbaflex'), 'Zorbaflex free setup'));
  // inactive notes are skipped too, even if a stale page lingers
  $id2 = mydata_note_save(['title' => 'Quuxo', 'body' => 'Quuxo text', 'active' => 1])['id'];
  mkt_db()->exec("UPDATE mydata_notes SET active = 0 WHERE id = $id2");
  assert_eq([], kb_search('Quuxo'));
}
