<?php
// Container-only renderer tests: real Chromium, FFmpeg and ffprobe. Run inside the worker container:
//   php worker/tests/render_test.php [filter]
// Self-contained: temp TS_MKT_DB / TS_MKT_MEDIA, fake AI (GD background PNG, generated WAV voice). Nothing is sent anywhere.
error_reporting(E_ALL);
set_error_handler(function ($no, $msg, $file, $line) {
  if (!(error_reporting() & $no)) return false; // respect @
  throw new ErrorException($msg, 0, $no, $file, $line);
});
$lib = getenv('MKT_API_LIB') ?: __DIR__ . '/../../api/lib';
foreach (glob("$lib/*.php") as $f) require_once $f;
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/media_fit.php';

$ROOT = sys_get_temp_dir() . '/mkt-render-test-' . bin2hex(random_bytes(4));
mkdir("$ROOT/media", 0700, true); mkdir("$ROOT/out", 0700, true); mkdir("$ROOT/up", 0700, true);
mkt_ws_use(0);
putenv("TS_MKT_DB=$ROOT/marketing.sqlite"); putenv("TS_MKT_MEDIA=$ROOT/media"); putenv("TS_UPLOADS=$ROOT/up");
register_shutdown_function(fn() => getenv('KEEP') ? print("kept $ROOT\n") : mkt_rmdir($ROOT));

function t_ok($cond, string $msg): void { if (!$cond) throw new Exception($msg); }
function t_png(int $w, int $h): string {
  $im = imagecreatetruecolor($w, $h);
  for ($y = 0; $y < $h; $y++) imageline($im, 0, $y, $w, $y, imagecolorallocate($im, 11 + (int)(19 * $y / $h), 27 + (int)(80 * $y / $h), 63 + (int)(192 * $y / $h)));
  ob_start(); imagepng($im); return ob_get_clean();
}
// 16-bit mono PCM WAV with a quiet tone.
function t_wav(float $seconds, int $rate = 22050): string {
  $n = (int)($seconds * $rate); $pcm = '';
  for ($i = 0; $i < $n; $i++) $pcm .= pack('v', (int)(3000 * sin(2 * M_PI * 220 * $i / $rate)) & 0xFFFF);
  return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm;
}
function t_fake_ai(): void {
  $GLOBALS['MKT_AI_FAKE'] = fn(string $kind, array $a) => match ($kind) {
    'image' => ['bytes' => t_png(...array_map('intval', explode('x', $a['size']))), 'provider' => 'fake', 'model' => 'fake', 'usd' => 0],
    'voice' => ['bytes' => t_wav(9.0), 'ext' => 'wav', 'provider' => 'fake', 'model' => 'fake', 'usd' => 0],
  };
}
function t_spec(string $size, string $head, array $over = []): array {
  return $over + ['size' => $size, 'headline' => $head, 'subline' => '', 'cta' => '', 'bg_path' => null, 'logo_path' => '', 'lang' => 'en', 'contact' => 'thesunny.in'];
}
// Fraction of pixels in box [x0,y0,x1,y1] that differ between two same-size PNGs; and the bounding box of all differences.
function t_diff(string $a, string $b, ?array $box = null): array {
  $A = imagecreatefrompng($a); $B = imagecreatefrompng($b);
  $w = imagesx($A); $h = imagesy($A);
  [$x0, $y0, $x1, $y1] = $box ?? [0, 0, $w, $h];
  $n = 0; $bb = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
  for ($y = $y0; $y < $y1; $y += 1) for ($x = $x0; $x < $x1; $x += 1) {
    if (imagecolorat($A, $x, $y) !== imagecolorat($B, $x, $y)) { $n++; $bb = [min($bb[0], $x), min($bb[1], $y), max($bb[2], $x + 1), max($bb[3], $y + 1)]; }
  }
  return [$n / max(1, ($x1 - $x0) * ($y1 - $y0)), $bb[2] < 0 ? null : $bb];
}

function test_poster_each_size() {
  global $ROOT;
  $bg = "$ROOT/bg.png"; file_put_contents($bg, t_png(1024, 1024));
  foreach (MKT_SIZES as $size => [$w, $h]) {
    foreach ([null, $bg] as $i => $b) {
      $out = "$ROOT/out/$size-$i.png";
      render_poster(t_spec($size, 'GST bills in 30 seconds', ['bg_path' => $b, 'subline' => 'Invoices in your browser', 'cta' => 'Try free']), $out);
      $sz = getimagesize($out);
      t_ok($sz[0] === $w && $sz[1] === $h, "$size: expected {$w}x{$h}, got {$sz[0]}x{$sz[1]}");
    }
  }
  $o = "$ROOT/out/overlay.png";
  render_poster(t_spec('story', 'Scene text', ['overlay' => true]), $o);
  $im = imagecreatefrompng($o);
  t_ok(((imagecolorat($im, 5, 1900) >> 24) & 0x7F) === 127, 'overlay background is transparent');
}

function test_poster_hindi_glyphs() {
  global $ROOT;
  $hi = "$ROOT/out/hi.png"; $empty = "$ROOT/out/hi-empty.png"; $tofu = "$ROOT/out/hi-tofu.png";
  render_poster(t_spec('post', 'नमस्ते', ['lang' => 'hi']), $hi);
  render_poster(t_spec('post', '', ['lang' => 'hi']), $empty);
  // Unassigned code points: no font has them, so Chromium draws missing-glyph boxes (tofu) of similar size.
  render_poster(t_spec('post', str_repeat("\u{0378}", 4), ['lang' => 'hi']), $tofu);
  [, $box] = t_diff($hi, $empty);
  t_ok($box !== null, 'Hindi headline drew nothing');
  [$ink] = t_diff($hi, $empty, $box);
  t_ok($ink >= 0.02, sprintf('only %.1f%% of the text box differs from the background', $ink * 100));
  [, $tbox] = t_diff($tofu, $empty);
  $u = $tbox ? [min($box[0], $tbox[0]), min($box[1], $tbox[1]), max($box[2], $tbox[2]), max($box[3], $tbox[3])] : $box;
  [$vsTofu] = t_diff($hi, $tofu, $u);
  if (getenv("DEBUG")) printf("ink %.1f%%, vs tofu %.1f%%
", $ink * 100, $vsTofu * 100);
  t_ok($vsTofu >= 0.02, sprintf('Hindi render looks like tofu boxes (%.1f%% differs)', $vsTofu * 100));
  // and the Devanagari font is installed
  [, $fc] = mkt_run(['fc-list', ':lang=hi', 'family'], 20);
  t_ok(str_contains($fc, 'Noto Sans Devanagari'), 'Noto Sans Devanagari not installed: ' . trim($fc));
}

function t_reel(bool $music, string $lang): array {
  global $ROOT;
  t_fake_ai();
  $GLOBALS['TS_MKT_PDO'] = null; unset($GLOBALS['TS_MKT_PDO']);
  $db = mkt_db();
  $db->exec('DELETE FROM assets'); $db->exec("DELETE FROM jobs");
  mkt_setting_set('contact_line', 'hello@thesunny.in');
  if ($music) {
    file_put_contents("$ROOT/media/track.wav", t_wav(6.0));
    $db->exec("INSERT INTO assets (kind, name, path) VALUES ('music', 'Track', 'track.wav')");
  }
  $key = bin2hex(random_bytes(16));
  $db->prepare("INSERT INTO campaigns (name, language, status, current_version, created_at, media_key) VALUES ('T', ?, 'draft', 1, ?, ?)")->execute([$lang, now(), $key]);
  $cid = (int)$db->lastInsertId();
  $db->prepare("INSERT INTO versions (campaign_id, n, status) VALUES (?, 1, 'rendering')")->execute([$cid]);
  $vid = (int)$db->lastInsertId();
  $text = $lang === 'hi' ? ['नमस्ते दोस्तों', 'GST बिल अब आसान', 'आज ही शुरू करें'] : ['Bills in seconds', 'Works in your browser', 'Start today'];
  $scenes = array_map(fn($t) => ['visual' => 'office', 'text' => $t, 'voiceover' => "$t. $t."], $text);
  $db->prepare("INSERT INTO pieces (version_id, platform, format, cta, visual_json, script_json, touched) VALUES (?, 'instagram', 'ig_reel', ?, ?, ?, 1)")
    ->execute([$vid, $lang === 'hi' ? '90 दिन मुफ़्त ट्रायल' : 'Free 90-day trial', json_encode(['headline' => $text[0], 'subline' => $text[1], 'bg_prompt' => 'waves', 'screenshot' => '', 'slides' => []]),
      json_encode(['length_s' => 15, 'scenes' => $scenes])]);
  $pid = (int)$db->lastInsertId();
  render_piece($pid);
  $files = json_decode((string)$db->query("SELECT files_json FROM pieces WHERE id = $pid")->fetchColumn(), true);
  t_ok(!empty($files['video']), 'no video in files_json');
  t_ok((int)$db->query("SELECT COUNT(*) FROM jobs WHERE kind = 'send_approval'")->fetchColumn() === 1, 'send_approval not queued');
  return [getenv('TS_MKT_MEDIA') . "/$key/" . $files['video'], getenv('TS_MKT_MEDIA') . "/$key/" . $files['thumb']];
}
function t_probe(string $mp4): array {
  [$code, $out, $err] = mkt_run([getenv('MKT_FFPROBE') ?: 'ffprobe', '-v', 'error', '-show_entries', 'format=duration:stream=codec_type,codec_name,width,height,pix_fmt', '-of', 'json', $mp4], 60);
  t_ok($code === 0, "ffprobe failed: $err");
  return json_decode($out, true);
}
function t_check_reel(array $p): void {
  $d = (float)$p['format']['duration'];
  t_ok(abs($d - 15) <= 0.3, "duration $d, want 15±0.3");
  $v = array_values(array_filter($p['streams'], fn($s) => $s['codec_type'] === 'video'))[0] ?? null;
  t_ok($v && (int)$v['width'] === 1080 && (int)$v['height'] === 1920, 'video not 1080x1920');
  t_ok($v['codec_name'] === 'h264' && $v['pix_fmt'] === 'yuv420p', "video {$v['codec_name']} {$v['pix_fmt']}");
  t_ok((bool)array_filter($p['streams'], fn($s) => $s['codec_type'] === 'audio' && $s['codec_name'] === 'aac'), 'no AAC audio stream');
}

function test_reel_15s() {
  [$mp4, $thumb] = t_reel(false, 'hi');
  t_check_reel(t_probe($mp4));
  t_ok(getimagesize($thumb)[0] === 540, 'thumb not 540 wide');
}

function test_reel_15s_with_music() {
  [$mp4] = t_reel(true, 'en');
  t_check_reel(t_probe($mp4));
}

function test_media_fit_real_reel() {
  [$mp4] = t_reel(false, 'en');
  $rel = substr($mp4, strlen(getenv('TS_MKT_MEDIA')) + 1);
  t_ok(media_fit('ig_reel', $rel) === $rel, 'Phase 1 reel should already meet the ig_reel spec');
}

function test_media_fit_real_wide_to_reel() {
  $dir = getenv('TS_MKT_MEDIA') . '/fit'; @mkdir($dir, 0700, true);
  [$code, , $err] = mkt_run([getenv('MKT_FFMPEG') ?: 'ffmpeg', '-y', '-hide_banner', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc=size=1920x1080:rate=25:duration=4',
    '-f', 'lavfi', '-i', 'sine=frequency=440:duration=4', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', "$dir/wide.mp4"], 120);
  t_ok($code === 0, "ffmpeg testsrc failed: $err");
  $out = media_fit('ig_reel', 'fit/wide.mp4');
  t_ok($out === 'fit/wide.ig_reel.mp4', "unexpected output $out");
  $p = t_probe("$dir/wide.ig_reel.mp4");
  $v = array_values(array_filter($p['streams'], fn($s) => $s['codec_type'] === 'video'))[0];
  t_ok((int)$v['width'] === 1080 && (int)$v['height'] === 1920, "got {$v['width']}x{$v['height']}, want 1080x1920");
}

$only = $argv[1] ?? null; $pass = 0; $fail = 0;
foreach (get_defined_functions()['user'] as $fn) {
  if (!str_starts_with($fn, 'test_') || ($only && !str_contains($fn, $only))) continue;
  $t = microtime(true);
  try { $fn(); echo "PASS $fn (" . round(microtime(true) - $t, 1) . "s)\n"; $pass++; }
  catch (Throwable $e) { echo "FAIL $fn: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; $fail++; }
}
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
