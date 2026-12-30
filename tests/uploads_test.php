<?php
// Admin image uploads: re-encode to WebP, size/type/dimension limits, logo replace, screenshot cap, safe delete.
function upl(string $name): string { return getenv('TS_UPLOADS') . '/' . $name; }
function src_path(string $ext): string { return $GLOBALS['TS_UPL_ROOT'] . '/src/' . bin2hex(random_bytes(4)) . ".$ext"; }
function make_img(int $w, int $h, string $type): string {
  $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 30, 120, 200));
  $f = src_path($type);
  match ($type) { 'png' => imagepng($im, $f), 'jpg' => imagejpeg($im, $f), 'gif' => imagegif($im, $f), 'webp' => imagewebp($im, $f) };
  return $f;
}
function make_png(int $w, int $h): string { return make_img($w, $h, 'png'); }
function make_jpeg(int $w, int $h): string { return make_img($w, $h, 'jpg'); }
function make_gif(int $w, int $h): string { return make_img($w, $h, 'gif'); }
function tmp_with(string $bytes): string { $f = src_path('png'); file_put_contents($f, $bytes); return $f; }
function store(string $f, string $role = 'shot', string $slug = 'gst-bill'): array { return image_store($f, filesize($f), $role, $slug); }

function test_upload_png_becomes_webp() {
  $r = store(make_png(800, 500)); assert_eq(true, $r['ok']);
  assert_true(preg_match('~^gst-bill-[a-f0-9]{16}\.webp$~', $r['file']) === 1, 'file name');
  assert_eq('image/webp', mime_content_type(upl($r['file']))); assert_eq(800, $r['w']); assert_eq(500, $r['h']);
  assert_eq([upl($r['file'])], glob(upl('*')), 'only the webp, no .tmp left');
}
function test_upload_webp_in_is_accepted() { assert_eq(true, store(make_img(40, 30, 'webp'))['ok']); }
function test_upload_resizes_wide_shot_to_1600() { $r = store(make_jpeg(3000, 1500)); assert_eq(1600, $r['w']); assert_eq(800, $r['h']); assert_eq([1600, 800], array_slice(getimagesize(upl($r['file'])), 0, 2)); }
function test_upload_logo_max_512() { assert_eq(512, store(make_png(1000, 1000), 'logo')['w']); }
function test_upload_rejects_fake_png() {
  $f = tmp_with("<?php echo 1; ?>"); $r = store($f);
  assert_eq(false, $r['ok']); assert_true($r['msg'] !== '', 'message'); assert_eq([], glob(upl('*')));
}
function test_upload_rejects_truncated_png() { $f = make_png(200, 200); file_put_contents($f, substr(file_get_contents($f), 0, 60)); assert_eq(false, store($f)['ok']); assert_eq([], glob(upl('*'))); }
function test_upload_rejects_too_big() { $f = make_png(100, 100); $r = image_store($f, 3 * 1024 * 1024 + 1, 'shot', 'gst-bill'); assert_eq(false, $r['ok']); assert_true(str_contains($r['msg'], '3 MB')); assert_eq([], glob(upl('*'))); }
function test_upload_rejects_svg_and_gif() { foreach ([tmp_with('<svg xmlns="http://www.w3.org/2000/svg"/>'), make_gif(10, 10)] as $f) assert_eq(false, store($f)['ok']); assert_eq([], glob(upl('*'))); }
function test_upload_rejects_over_6000_px() { assert_eq(false, store(make_png(6001, 2))['ok']); }
function test_upload_rejects_bad_role_and_slug() { $f = make_png(10, 10); assert_eq(false, store($f, 'banner')['ok']); assert_eq(false, store($f, 'shot', '../x')['ok']); assert_eq([], glob(upl('*'))); }
function test_shot_is_added_to_project() {
  $a = store(make_png(50, 40)); assert_eq(true, project_image_add('gst-bill', 'shot', $a)['ok']);
  assert_eq([['file' => $a['file'], 'w' => 50, 'h' => 40]], project_get('gst-bill')['screenshots']);
}
function test_ninth_screenshot_refused() {
  for ($i = 0; $i < 8; $i++) assert_eq(true, project_image_add('gst-bill', 'shot', store(make_png(50, 50)))['ok']);
  $ninth = store(make_png(50, 50)); $r = project_image_add('gst-bill', 'shot', $ninth);
  assert_eq(false, $r['ok']); assert_true(str_contains($r['msg'], '8'));
  assert_true(!file_exists(upl($ninth['file'])), 'refused file removed'); assert_eq(8, count(project_get('gst-bill')['screenshots']));
}
function test_logo_replace_deletes_old_file() {
  $a = store(make_png(64, 64), 'logo'); project_image_add('gst-bill', 'logo', $a);
  $b = store(make_png(64, 64), 'logo'); project_image_add('gst-bill', 'logo', $b);
  assert_true(!file_exists(upl($a['file']))); assert_true(file_exists(upl($b['file']))); assert_eq($b['file'], project_get('gst-bill')['logo']);
}
function test_image_add_unknown_project_refused() { $a = store(make_png(10, 10), 'shot', 'nope-x'); assert_eq(false, project_image_add('nope-x', 'shot', $a)['ok']); assert_true(!file_exists(upl($a['file']))); }
function test_image_add_rejects_foreign_file_name() { assert_eq(false, project_image_add('gst-bill', 'shot', ['ok' => true, 'file' => '../app.sqlite', 'w' => 1, 'h' => 1])['ok']); assert_eq(false, project_image_add('gst-bill', 'logo', ['ok' => true, 'file' => 'tview-0123456789abcdef.webp', 'w' => 1, 'h' => 1])['ok']); }
function test_image_delete_rejects_path_tricks() { assert_eq(false, project_image_delete('gst-bill', '../data/app.sqlite')['ok']); assert_eq(false, project_image_delete('gst-bill', 'gst-bill-0123456789abcdef.webp/../x')['ok']); }
function test_image_delete_removes_shot_and_file() {
  $a = store(make_png(20, 20)); $b = store(make_png(30, 30)); project_image_add('gst-bill', 'shot', $a); project_image_add('gst-bill', 'shot', $b);
  assert_eq(true, project_image_delete('gst-bill', $a['file'])['ok']);
  assert_true(!file_exists(upl($a['file']))); assert_eq([$b['file']], array_column(project_get('gst-bill')['screenshots'], 'file'));
}
function test_image_delete_removes_logo() { $a = store(make_png(20, 20), 'logo'); project_image_add('gst-bill', 'logo', $a); assert_eq(true, project_image_delete('gst-bill', $a['file'])['ok']); assert_eq(null, project_get('gst-bill')['logo']); assert_true(!file_exists(upl($a['file']))); }
function test_image_delete_needs_ownership() {
  $a = store(make_png(20, 20), 'shot', 'tview'); project_image_add('tview', 'shot', $a);
  assert_eq(false, project_image_delete('gst-bill', $a['file'])['ok']); assert_true(file_exists(upl($a['file'])), 'other project file kept');
}
function test_upload_needs_real_uploaded_file() {
  assert_eq(false, project_upload(['slug' => 'gst-bill', 'role' => 'shot'], null)['ok']);
  $f = make_png(10, 10); // not an HTTP upload: is_uploaded_file() is false
  assert_eq(false, project_upload(['slug' => 'gst-bill', 'role' => 'shot'], ['tmp_name' => $f, 'size' => filesize($f), 'error' => UPLOAD_ERR_OK])['ok']);
  assert_true(str_contains(project_upload(['slug' => 'gst-bill', 'role' => 'shot'], ['tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_INI_SIZE])['msg'], '3 MB'));
  assert_eq(false, project_upload(['slug' => 'nope-x', 'role' => 'shot'], ['tmp_name' => $f, 'size' => 1, 'error' => UPLOAD_ERR_OK])['ok']);
  assert_eq([], glob(upl('*')));
}
function test_upload_route_requires_admin() { login_as(); assert_eq(401, call('route', 'POST', '/api/admin/project-upload')['_status']); }
function test_project_admin_routes() {
  login_as(); foreach (['GET /api/admin/projects', 'POST /api/admin/project-save', 'POST /api/admin/project-image-delete'] as $r) assert_eq(401, call('route', ...explode(' ', $r))['_status'], $r);
  admin_in(); assert_true(count(call('route', 'GET', '/api/admin/projects')) >= 8);
  $GLOBALS['TS_BODY'] = base_in(['title' => 'GST Bill X']); assert_eq(true, call('route', 'POST', '/api/admin/project-save')['ok']); assert_eq('GST Bill X', project_get('gst-bill')['title']);
  $GLOBALS['TS_BODY'] = ['slug' => 'gst-bill', 'file' => '../x']; assert_eq(false, call('route', 'POST', '/api/admin/project-image-delete')['ok']);
  $GLOBALS['TS_HEADERS_IN'] = ['X-CSRF' => 'bad']; assert_eq(403, call('route', 'POST', '/api/admin/project-upload')['_status']);
}
function test_upload_post_max_exceeded_gives_size_message() {
  $keep = [$_SERVER['CONTENT_LENGTH'] ?? null, $_POST, $_FILES]; $_SERVER['CONTENT_LENGTH'] = '5000000'; $_POST = []; $_FILES = [];
  $r = project_upload([], null);
  if ($keep[0] === null) unset($_SERVER['CONTENT_LENGTH']); else $_SERVER['CONTENT_LENGTH'] = $keep[0]; $_POST = $keep[1]; $_FILES = $keep[2];
  assert_eq(false, $r['ok']); assert_eq('Image is larger than 3 MB.', $r['msg']);
}
