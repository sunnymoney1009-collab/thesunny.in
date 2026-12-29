<?php
// Poster / video renderers (Task 9): pure functions and render_piece with faked Chromium, FFmpeg and AI.
require_once __DIR__ . '/../worker/lib/render.php';

// A real PNG of $w x $h (GD), used as fake AI background and fake screenshot.
function render_png(int $w, int $h): string {
  $im = imagecreatetruecolor($w, $h);
  imagefill($im, 0, 0, imagecolorallocate($im, 30, 107, 255));
  ob_start(); imagepng($im); return ob_get_clean();
}
// Fake external commands: Chromium writes a PNG of the window size, FFmpeg writes its last argument.
function render_fake_run(?array &$calls): void {
  $calls = [];
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) use (&$calls) {
    $calls[] = $argv;
    $out = null; $w = 10; $h = 10;
    foreach ($argv as $a) {
      if (str_starts_with($a, '--screenshot=')) $out = substr($a, 13);
      if (preg_match('/^--window-size=(\d+),(\d+)$/', $a, $m)) { $w = (int)$m[1]; $h = (int)$m[2]; }
    }
    if ($out !== null) file_put_contents($out, render_png($w, $h));
    else file_put_contents(end($argv), 'MP4DATA');
    return [0, '', ''];
  };
}
function render_fake_ai(?array &$calls): void {
  $calls = [];
  $GLOBALS['MKT_AI_FAKE'] = function (string $kind, array $args) use (&$calls) {
    $calls[] = [$kind, $args];
    return match ($kind) {
      'image' => ['bytes' => render_png(64, 64), 'provider' => 'fake', 'model' => 'fake-i', 'usd' => 0.04],
      'voice' => ['bytes' => 'WAVDATA', 'ext' => 'wav', 'provider' => 'fake', 'model' => 'fake-v', 'usd' => 0.01],
      default => throw new RuntimeException("unexpected $kind"),
    };
  };
}
function render_cleanup(): void {
  unset($GLOBALS['MKT_RUN_FAKE'], $GLOBALS['MKT_AI_FAKE']);
  if (!empty($GLOBALS['TS_RENDER_MEDIA'])) { rm_tree($GLOBALS['TS_RENDER_MEDIA']); unset($GLOBALS['TS_RENDER_MEDIA']); }
}
// Campaign with version n=1 (status rendering) and the given pieces. Returns [cid, vid, key, media dir, piece ids].
function render_setup(array $pieces, string $lang = 'en', int $current = 1, string $vstatus = 'rendering'): array {
  render_cleanup();
  $GLOBALS['TS_NOW'] = 1800000000;
  $media = sys_get_temp_dir() . '/ts-media-' . bin2hex(random_bytes(6));
  mkdir($media, 0700, true);
  putenv("TS_MKT_MEDIA=$media"); $GLOBALS['TS_RENDER_MEDIA'] = $media;
  $db = mkt_db(); $key = bin2hex(random_bytes(16));
  $db->prepare("INSERT INTO campaigns (name, language, status, current_version, created_at, media_key) VALUES ('C', ?, 'draft', ?, 1, ?)")->execute([$lang, $current, $key]);
  $cid = (int)$db->lastInsertId();
  $db->prepare('INSERT INTO versions (campaign_id, n, status) VALUES (?, 1, ?)')->execute([$cid, $vstatus]);
  $vid = (int)$db->lastInsertId();
  $ids = [];
  foreach ($pieces as $p) $ids[] = render_add_piece($vid, $p);
  return [$cid, $vid, $key, $media, $ids];
}
function render_add_piece(int $vid, array $p): int {
  $visual = ($p['visual'] ?? []) + ['headline' => 'Bill faster', 'subline' => 'GST invoices in the browser', 'bg_prompt' => 'blue waves', 'screenshot' => '', 'slides' => []];
  $script = $p['script'] ?? new stdClass();
  mkt_db()->prepare('INSERT INTO pieces (version_id, platform, format, cta, visual_json, script_json, files_json, status, touched) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([$vid, 'instagram', $p['format'], $p['cta'] ?? 'Try free at thesunny.in', json_encode($visual, JSON_UNESCAPED_UNICODE), json_encode($script, JSON_UNESCAPED_UNICODE),
      $p['files'] ?? '[]', 'new', $p['touched'] ?? 1]);
  return (int)mkt_db()->lastInsertId();
}
function render_files(int $pid): array { return json_decode((string)mkt_db()->query("SELECT files_json FROM pieces WHERE id = $pid")->fetchColumn(), true); }
function render_jobs(string $kind): array { return mkt_db()->query("SELECT * FROM jobs WHERE kind = '$kind'")->fetchAll(); }
function render_chrome_sizes(array $calls): array {
  $s = [];
  foreach ($calls as $c) foreach ($c as $a) if (preg_match('/^--window-size=(\d+,\d+)$/', $a, $m)) $s[] = $m[1];
  return $s;
}
function render_scenes(int $n): array {
  $sc = [];
  for ($i = 0; $i < $n; $i++) $sc[] = ['visual' => 'v', 'text' => "Scene $i", 'voiceover' => str_repeat('word ', 2 + 3 * $i)];
  return $sc;
}

function test_render_scene_plan_sums_to_length() {
  foreach ([15, 30, 60] as $len) {
    $d = scene_plan(render_scenes(4), $len);
    assert_eq(4, count($d), "count $len");
    assert_true(abs(array_sum($d) - ($len - 3)) < 1e-9, "sum $len: " . array_sum($d));
    foreach ($d as $x) assert_true($x >= 1.0, "every scene at least 1 s ($len)");
    assert_true($d[3] > $d[0], 'longer voiceover gets more time');
  }
  $d = scene_plan([], 15);
  assert_eq(1, count($d)); assert_true(abs($d[0] - 12) < 1e-9);
  $d = scene_plan(render_scenes(8), 15);
  assert_true(abs(array_sum($d) - 12) < 1e-9, 'eight scenes in 15 s');
}

function test_render_ass_uses_devanagari_font_for_hi() {
  $ass = ass_subtitles(['नमस्ते दोस्तों', 'GST बिल अब आसान'], [5.5, 6.5], 1080, 1920);
  assert_true(str_contains($ass, 'PlayResX: 1080') && str_contains($ass, 'PlayResY: 1920'), 'play res');
  assert_true((bool)preg_match('/^Style: Default,Noto Sans Devanagari,/m', $ass), 'hindi font');
  assert_true(str_contains($ass, 'Dialogue: 0,0:00:00.00,0:00:05.50,Default,,0,0,0,,नमस्ते दोस्तों'), 'first line timed');
  assert_true(str_contains($ass, 'Dialogue: 0,0:00:05.50,0:00:12.00,Default,,0,0,0,,GST बिल अब आसान'), 'second line timed');
  $en = ass_subtitles(["Bill {faster}\nnow", ''], [6, 6], 1920, 1080);
  assert_true((bool)preg_match('/^Style: Default,Inter,/m', $en), 'english font Inter');
  assert_true(str_contains($en, ',,Bill faster\\Nnow'), 'braces stripped, newline -> \\N');
  assert_eq(1, substr_count($en, 'Dialogue:'), 'empty line skipped');
  assert_true((bool)preg_match('/^Style: Default,Noto Sans Devanagari,/m', ass_subtitles(['Hello'], [3], 1080, 1920, 'hi')), 'lang hi forces Devanagari font');
}

function test_render_ffmpeg_args_has_subtitles_and_size() {
  $plan = ['bg' => '/w/bg.png', 'scenes' => [['overlay' => '/w/o0.png', 'dur' => 5.0], ['overlay' => '/w/o1.png', 'dur' => 7.0]],
    'endcard' => '/w/end.png', 'end_s' => 3, 'ass' => '/w/subs.ass', 'fonts' => '/app/fonts', 'length' => 15];
  $a = ffmpeg_args($plan, '/w/voice.mp3', null, '/out/v.mp4', 1080, 1920);
  $fc = $a[array_search('-filter_complex', $a, true) + 1];
  assert_true(str_contains($fc, "subtitles=filename='/w/subs.ass':fontsdir='/app/fonts'"), 'subtitles burn-in: ' . $fc);
  assert_true(str_contains($fc, 'zoompan=') && str_contains($fc, 's=1080x1920'), 'zoompan at size');
  assert_eq(2, substr_count($fc, 'zoompan='), 'one zoompan per scene');
  assert_true(str_contains($fc, 'concat=n=3:v=1:a=0'), 'scenes + end card concatenated');
  assert_true(str_contains($fc, 'd=125:') && str_contains($fc, 'd=175:'), 'frames per scene at 25 fps');
  assert_true(!str_contains($fc, 'volume=-18dB'), 'no music');
  $t = array_search('-t', array_reverse($a, true), true);
  assert_eq('15', $a[$t + 1], 'exact duration');
  foreach (['libx264', 'yuv420p', '+faststart', 'aac', '/w/voice.mp3', '/w/end.png'] as $x) assert_true(in_array($x, $a, true), "has $x");
  assert_eq('/out/v.mp4', end($a));

  $m = ffmpeg_args($plan, '/w/voice.mp3', '/m/track.mp3', '/out/v.mp4', 1080, 1920);
  $fc = $m[array_search('-filter_complex', $m, true) + 1];
  assert_true(str_contains($fc, 'volume=-18dB') && str_contains($fc, 'sidechaincompress'), 'music at -18 dB ducked');
  assert_true(in_array('/m/track.mp3', $m, true) && in_array('-stream_loop', $m, true), 'music looped');

  $s = ffmpeg_args($plan, '', null, '/out/v.mp4', 1080, 1920);
  assert_true(in_array('anullsrc=r=44100:cl=stereo', $s, true), 'silent audio when no voice');
}

function test_render_poster_html_classes_and_escaping() {
  $html = render_poster_html(['size' => 'story', 'headline' => 'नमस्ते <b>', 'subline' => 'a & b', 'cta' => 'Go', 'bg_path' => '/x/bg.png', 'logo_path' => '', 'lang' => 'hi', 'contact' => 'call 1']);
  assert_true(str_contains($html, 'size-story') && str_contains($html, 'bg-ai') && str_contains($html, 'lang-hi'), 'classes');
  assert_true(str_contains($html, 'नमस्ते &lt;b&gt;') && str_contains($html, 'a &amp; b'), 'escaped');
  assert_true(str_contains($html, 'Noto Sans Devanagari'), 'devanagari font');
  assert_true(str_contains($html, 'stop-color="#1E6BFF"') && str_contains($html, '>SK<'), 'inline SK brand mark when no logo');
  assert_true(str_contains($html, 'file:///x/bg.png'), 'bg as file url');
  assert_true(!str_contains($html, '{{'), 'no placeholders left');
  $shot = render_poster_html(['size' => 'post', 'headline' => 'H', 'subline' => '', 'cta' => '', 'bg_path' => '/x/s.png', 'bg_kind' => 'shot', 'logo_path' => '/x/logo.png', 'lang' => 'en', 'contact' => '']);
  assert_true(str_contains($shot, 'bg-shot') && str_contains($shot, 'file:///x/logo.png'), 'shot + logo file');
  assert_true(!str_contains($shot, '>SK<'), 'logo asset replaces brand mark');
}

function test_render_poster_runs_chromium_with_flags() {
  render_fake_run($calls);
  $dir = sys_get_temp_dir() . '/ts-rp-' . bin2hex(random_bytes(4)); mkdir($dir);
  putenv('MKT_CHROME=chromex');
  render_poster(['size' => 'thumb', 'headline' => 'H', 'subline' => '', 'cta' => '', 'bg_path' => null, 'logo_path' => '', 'lang' => 'en', 'contact' => '', 'overlay' => true], "$dir/o.png");
  putenv('MKT_CHROME');
  $a = $calls[0];
  assert_eq('chromex', $a[0]);
  foreach (['--headless=new', '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--force-device-scale-factor=1', '--window-size=1280,720', "--screenshot=$dir/o.png", '--default-background-color=00000000'] as $f)
    assert_true(in_array($f, $a, true), "flag $f");
  assert_true(str_starts_with(end($a), 'file://'), 'loads a file url');
  assert_eq([1280, 720], array_slice(getimagesize("$dir/o.png"), 0, 2));
  rm_tree($dir); render_cleanup();
}

function test_render_piece_untouched_keeps_files() {
  $v1files = json_encode(['image' => 'v1/p1.png', 'thumb' => 'v1/p1-thumb.jpg']);
  [$cid, $vid, , , [$p1]] = render_setup([['format' => 'ig_post', 'files' => $v1files]], 'en', 2);
  mkt_db()->prepare("UPDATE versions SET status = 'replaced' WHERE id = ?")->execute([$vid]);
  mkt_db()->prepare("INSERT INTO versions (campaign_id, n, status) VALUES (?, 2, 'rendering')")->execute([$cid]);
  $v2 = (int)mkt_db()->lastInsertId();
  $p2 = render_add_piece($v2, ['format' => 'ig_post', 'files' => $v1files, 'touched' => 0]);
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p2);
  assert_eq(json_decode($v1files, true), render_files($p2), 'v1 files kept');
  assert_eq(0, count($run), 'no renderer call'); assert_eq(0, count($ai), 'no AI call');
  render_cleanup();
}

function test_render_piece_stale_version_skips() {
  [$cid, , , , [$p]] = render_setup([['format' => 'ig_post']], 'en', 2);
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p);
  assert_eq([], render_files($p)); assert_eq(0, count($run)); assert_eq(0, count($ai));
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'render_skip' AND campaign_id = $cid")->fetchColumn());
  assert_eq(0, count(render_jobs('send_approval')));
  [, , , , [$p]] = render_setup([['format' => 'ig_post']], 'en', 1, 'sent');
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p);
  assert_eq([], render_files($p), 'not rendering -> skip'); assert_eq(0, count($run));
  render_cleanup();
}

function test_render_piece_post_writes_files_and_queues_approval_once() {
  [, $vid, $key, $media, [$a, $b]] = render_setup([['format' => 'ig_post'], ['format' => 'fb_story']]);
  render_fake_run($run); render_fake_ai($ai);
  render_piece($a);
  $f = render_files($a);
  assert_eq("v1/p$a.png", $f['image']); assert_eq("v1/p$a-thumb.jpg", $f['thumb']); assert_true(!isset($f['video']));
  assert_eq([1080, 1080], array_slice(getimagesize("$media/$key/{$f['image']}"), 0, 2), 'poster size');
  assert_eq(540, getimagesize("$media/$key/{$f['thumb']}")[0], 'thumb 540 wide');
  assert_eq(['1080,1080'], render_chrome_sizes($run));
  assert_eq(0, count(render_jobs('send_approval')), 'not ready yet');
  assert_eq('image', $ai[0][0]);
  assert_true(str_contains($ai[0][1]['prompt'], 'no text') && str_contains($ai[0][1]['prompt'], 'no logos') && str_contains($ai[0][1]['prompt'], 'blue waves'), 'bg prompt rules');
  assert_eq('1024x1024', $ai[0][1]['size']);
  render_piece($b);
  assert_eq(['1080,1080', '1080,1920'], render_chrome_sizes($run));
  $j = render_jobs('send_approval');
  assert_eq(1, count($j), 'approval queued when ready');
  assert_eq(['version_id' => $vid], json_decode($j[0]['payload_json'], true));
  render_piece($b); // a retried job must not queue a second approval
  assert_eq(1, count(render_jobs('send_approval')));
  assert_eq('rendered', mkt_db()->query("SELECT status FROM pieces WHERE id = $a")->fetchColumn());
  render_cleanup();
}

function test_render_piece_carousel_slides() {
  [, , , , [$p]] = render_setup([['format' => 'ig_carousel', 'visual' => ['slides' => [['headline' => 'One', 'subline' => 'a'], ['headline' => 'Two', 'subline' => 'b'], ['headline' => 'Three', 'subline' => 'c']]]]]);
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p);
  $f = render_files($p);
  assert_eq(["v1/p$p-s1.png", "v1/p$p-s2.png", "v1/p$p-s3.png"], $f['slides']);
  assert_eq($f['slides'][0], $f['image']);
  assert_eq(['1080,1350', '1080,1350', '1080,1350'], render_chrome_sizes($run));
  assert_eq(1, count(array_filter($ai, fn($c) => $c[0] === 'image')), 'one AI background per piece and size');
  render_cleanup();
}

function test_render_piece_reel_builds_video() {
  mkt_setting_set('contact_line', 'Call +91 99999 00000');
  [, , $key, $media, [$p]] = render_setup([['format' => 'ig_reel', 'script' => ['length_s' => 15, 'scenes' => render_scenes(3)]]], 'hi');
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p);
  $f = render_files($p);
  assert_eq("v1/p$p.mp4", $f['video']); assert_eq("v1/p$p.png", $f['image']); assert_eq("v1/p$p-thumb.jpg", $f['thumb']);
  assert_eq('MP4DATA', file_get_contents("$media/$key/{$f['video']}"));
  assert_eq(540, getimagesize("$media/$key/{$f['thumb']}")[0]);
  $voice = array_values(array_filter($ai, fn($c) => $c[0] === 'voice'));
  assert_eq(1, count($voice), 'one voice call');
  assert_eq('hi', $voice[0][1]['lang']);
  assert_true(str_contains($voice[0][1]['text'], trim(render_scenes(3)[2]['voiceover'])), 'all lines joined');
  assert_eq(1, count(array_filter($ai, fn($c) => $c[0] === 'image')), 'one background for cover and scenes');
  $ff = array_values(array_filter($run, fn($a) => $a[0] === 'ffmpeg'));
  assert_eq(1, count($ff));
  $t = array_keys($ff[0], '-t', true);
  assert_eq('15', $ff[0][end($t) + 1]);
  assert_true(!in_array('-stream_loop', $ff[0], true), 'no music asset -> voice only');
  // cover + 3 scene overlays + end card, all 1080x1920
  assert_eq(array_fill(0, 5, '1080,1920'), render_chrome_sizes($run));
  // a retried job reuses the cached background and voice: no new AI spend
  mkt_db()->exec("UPDATE pieces SET files_json = '[]' WHERE id = $p");
  render_piece($p);
  assert_eq(2, count(array_filter($ai, fn($c) => $c[0] !== 'json')), 'no extra AI calls on retry');
  render_cleanup();
}

function test_render_piece_music_and_yt_thumb() {
  [, , $key, $media, [$p]] = render_setup([['format' => 'yt_video', 'script' => ['length_s' => 30, 'scenes' => render_scenes(2)]]]);
  mkdir("$media/music"); file_put_contents("$media/music/t.mp3", 'MP3');
  mkt_db()->exec("INSERT INTO assets (kind, name, path) VALUES ('music', 'Track', 'music/t.mp3')");
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p);
  $f = render_files($p);
  assert_eq("v1/p$p-yt.png", $f['yt_thumb']);
  assert_eq([1280, 720], array_slice(getimagesize("$media/$key/{$f['yt_thumb']}"), 0, 2));
  $sizes = render_chrome_sizes($run);
  assert_true(in_array('1280,720', $sizes, true) && in_array('1920,1080', $sizes, true), 'wide + yt thumb');
  $ff = array_values(array_filter($run, fn($a) => $a[0] === 'ffmpeg'))[0];
  assert_true(in_array("$media/music/t.mp3", $ff, true), 'music mixed');
  mkt_setting_set('music_on', '0');
  mkt_db()->exec("UPDATE pieces SET files_json = '[]' WHERE id = $p");
  render_fake_run($run);
  render_piece($p);
  $ff = array_values(array_filter($run, fn($a) => $a[0] === 'ffmpeg'))[0];
  assert_true(!in_array("$media/music/t.mp3", $ff, true), 'music off');
  render_cleanup();
}

function test_render_screenshot_bg_from_uploads() {
  $up = getenv('TS_UPLOADS');
  file_put_contents("$up/shot.png", render_png(40, 30));
  [, , , , [$p]] = render_setup([['format' => 'ig_post', 'visual' => ['screenshot' => 'https://thesunny.in/uploads/shot.png']]]);
  render_fake_run($run); render_fake_ai($ai);
  render_piece($p);
  assert_eq(0, count($ai), 'screenshot used, no AI background');
  assert_eq("$up/shot.png", render_bg('https://thesunny.in/uploads/shot.png', '', 'post', sys_get_temp_dir(), $p, null)[0]);
  foreach (['https://thesunny.in/uploads/../secret/mkt.key', 'https://thesunny.in/uploads/missing.png', 'https://evil.example/uploads/shot.png'] as $bad) {
    [$path, $kind] = render_bg($bad, 'waves', 'post', sys_get_temp_dir() . '/ts-bgc-' . bin2hex(random_bytes(4)), $p, null);
    assert_eq('ai', $kind, "fallback for $bad");
    assert_true(!str_contains($path, 'secret'), 'no traversal');
  }
  render_cleanup();
}

function test_render_mkt_run_real_process() {
  unset($GLOBALS['MKT_RUN_FAKE']);
  [$code, $out] = mkt_run([PHP_BINARY, '-r', 'echo "a b";'], 20);
  assert_eq(0, $code); assert_eq('a b', $out);
  $t = microtime(true);
  [$code] = mkt_run([PHP_BINARY, '-r', 'sleep(10);'], 1);
  assert_true($code !== 0, 'timeout gives non-zero code');
  assert_true(microtime(true) - $t < 6, 'killed after timeout');
}

function test_render_bg_accepts_relative_uploads_path_and_norm_keeps_it() {
  $up = getenv('TS_UPLOADS');
  file_put_contents("$up/shot.webp", render_png(40, 30));
  render_fake_ai($ai);
  try {
    assert_eq(['' . "$up/shot.webp", 'shot'], render_bg('/uploads/shot.webp', '', 'post', sys_get_temp_dir(), 1, null));
    $f = mkt_norm_piece('ig_post', ['visual' => ['screenshot' => '/uploads/shot.webp']]);
    assert_eq('https://thesunny.in/uploads/shot.webp', json_decode($f['visual_json'], true)['screenshot']);
    $f = mkt_norm_piece('ig_post', ['visual' => ['screenshot' => '//evil.example/x.png']]);
    assert_eq('', json_decode($f['visual_json'], true)['screenshot']);
  } finally { render_cleanup(); }
}

// ---------- M4 Task 4: brand logo checks, member default background prompt ----------
// Run fake that also records whether each poster used the initials badge (inline SVG) or an <img> logo.
function render_fake_run_logo(?array &$calls, ?array &$logos): void {
  render_fake_run($calls); $inner = $GLOBALS['MKT_RUN_FAKE']; $logos = [];
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) use ($inner, &$logos) {
    foreach ($argv as $a) if (str_starts_with($a, '--user-data-dir=')) {
      $html = (string)@file_get_contents(dirname(substr($a, 16)) . '/poster.html');
      $logos[] = str_contains($html, '<svg class="logo"') ? 'badge' : (str_contains($html, '<img class="logo"') ? 'img' : '?');
    }
    return $inner($argv);
  };
}
function test_render_ignores_non_image_logo() {
  mydata_env();
  $a = mkt_test_member('logo@x.in'); $w = mkt_ws_create($a['id'], 'Acme Tools'); mkt_ws_use($w);
  mkt_setting_set('brand_name', 'Acme Tools');
  try {
    $name = str_repeat('a', 32) . '.pdf';
    file_put_contents(mydata_root() . "/$name", '%PDF-1.4');
    mkt_db()->prepare("INSERT INTO mydata_files (kind, name, path, bytes, created_at) VALUES ('pdf', 'doc.pdf', ?, 8, 1)")->execute([$name]);
    $pdf = (int)mkt_db()->lastInsertId();
    mkt_db()->prepare("INSERT INTO mydata_files (kind, name, path, bytes, created_at) VALUES ('image', 'gone.png', ?, 8, 1)")->execute([str_repeat('b', 32) . '.png']);
    $gone = (int)mkt_db()->lastInsertId();
    foreach ([$pdf, $gone] as $id) {
      mkt_setting_set('brand_logo', (string)$id);
      [, , , , [$p]] = render_setup([['format' => 'ig_post']]);
      render_fake_run_logo($run, $logos); render_fake_ai($ai);
      render_piece($p);
      assert_eq('rendered', mkt_db()->query("SELECT status FROM pieces WHERE id = $p")->fetchColumn());
      assert_eq(['badge'], $logos, "logo $id");
    }
    // a real image logo is still used
    $img = str_repeat('c', 32) . '.png';
    file_put_contents(mydata_root() . "/$img", render_png(20, 20));
    mkt_db()->prepare("INSERT INTO mydata_files (kind, name, path, bytes, created_at) VALUES ('image', 'logo.png', ?, 8, 1)")->execute([$img]);
    mkt_setting_set('brand_logo', (string)mkt_db()->lastInsertId());
    [, , , , [$p]] = render_setup([['format' => 'ig_post']]);
    render_fake_run_logo($run, $logos); render_fake_ai($ai);
    render_piece($p);
    assert_eq(['img'], $logos, 'image logo');
  } finally { render_cleanup(); mkt_ws_use(0); }
}
function test_member_default_bg_prompt_no_owner_colours() {
  $owner = mkt_bg_prompt('');
  assert_true(str_contains($owner, 'soft flowing shapes in navy blue, electric blue and purple light'), 'ws0 default unchanged');
  $a = mkt_test_member('bg@x.in'); $w = mkt_ws_create($a['id'], 'Acme Tools'); mkt_ws_use($w);
  mkt_setting_set('brand_color1', '#112233'); mkt_setting_set('brand_color2', '#445566');
  [$c1, $c2, $c3] = mkt_brand()['colors'];
  $p = mkt_bg_prompt('');
  assert_true(str_contains($p, "soft flowing shapes in $c1, $c2 and $c3 light"), $p);
  assert_true(!str_contains($p, 'navy'), 'no owner colours');
  assert_true(str_contains(mkt_bg_prompt('red dots'), 'red dots'), 'own prompt kept');
  mkt_ws_use(0);
  assert_eq($owner, mkt_bg_prompt(''));
}
