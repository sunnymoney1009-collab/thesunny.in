<?php
// Media fit per platform target (Task 4): canned ffprobe JSON through MKT_RUN_FAKE, no real ffmpeg needed.
require_once __DIR__ . '/../worker/lib/render.php';
require_once __DIR__ . '/../worker/lib/media_fit.php';

function mf_probe_json(string $kind, array $o = []): string {
  $o += ['w' => 1080, 'h' => 1920, 'dur' => 15.0, 'v' => 'h264', 'a' => 'aac', 'pix' => 'yuv420p', 'fps' => '30/1', 'bytes' => 5000000];
  $streams = [['codec_type' => 'video', 'codec_name' => $o['v'], 'width' => $o['w'], 'height' => $o['h'], 'pix_fmt' => $o['pix'], 'avg_frame_rate' => $kind === 'image' ? '0/0' : $o['fps']]];
  if ($kind === 'video' && $o['a'] !== '') $streams[] = ['codec_type' => 'audio', 'codec_name' => $o['a']];
  return json_encode(['streams' => $streams, 'format' => ['duration' => (string)$o['dur'], 'size' => (string)$o['bytes']]]);
}
// Media root with one file $rel; ffprobe answers $probe, every other command is recorded in $calls.
function mf_setup(string $rel, string $probe, ?array &$calls): void {
  render_cleanup();
  $media = sys_get_temp_dir() . '/ts-media-' . bin2hex(random_bytes(6));
  mkdir($media, 0700, true); putenv("TS_MKT_MEDIA=$media"); $GLOBALS['TS_RENDER_MEDIA'] = $media;
  mkdir(dirname("$media/$rel"), 0700, true); file_put_contents("$media/$rel", 'DATA');
  $calls = [];
  $GLOBALS['MKT_RUN_FAKE'] = function (array $argv) use (&$calls, $probe) {
    if (str_contains(basename($argv[0]), 'ffprobe')) return [0, $probe, ''];
    $calls[] = $argv; file_put_contents(end($argv), 'OUT');
    return [0, '', ''];
  };
}

function test_media_fit_keeps_compliant_file() {
  mf_setup('k/reel.mp4', mf_probe_json('video'), $calls);
  assert_eq('k/reel.mp4', media_fit('ig_reel', 'k/reel.mp4'));
  assert_eq([], $calls, 'no ffmpeg call');
  render_cleanup();
}

function test_media_fit_png_to_jpg_for_instagram() {
  mf_setup('k/post.png', mf_probe_json('image', ['w' => 1080, 'h' => 1080, 'v' => 'png', 'bytes' => 900000]), $calls);
  $out = media_fit('ig_image', 'k/post.png');
  assert_eq('k/post.ig_image.jpg', $out);
  assert_eq(1, count($calls));
  assert_true(str_contains(implode(' ', $calls[0]), 'post.png'), 'converts the source');
  assert_true(is_file(mkt_media_root() . '/' . $out), 'output exists');
  render_cleanup();
}

function test_media_fit_reencodes_wrong_codec() {
  mf_setup('k/reel.mp4', mf_probe_json('video', ['v' => 'hevc']), $calls);
  $out = media_fit('ig_reel', 'k/reel.mp4');
  assert_eq('k/reel.ig_reel.mp4', $out);
  $cmd = implode(' ', $calls[0]);
  assert_true(str_contains($cmd, 'libx264') && str_contains($cmd, 'yuv420p') && str_contains($cmd, 'aac') && str_contains($cmd, '+faststart'), $cmd);
  render_cleanup();
}

function test_media_fit_rejects_too_long_reel() {
  mf_setup('k/reel.mp4', mf_probe_json('video', ['dur' => 120]), $calls);
  try { media_fit('ig_reel', 'k/reel.mp4'); throw new Exception('no exception'); }
  catch (MediaException $e) { assert_true(str_contains($e->getMessage(), '90'), $e->getMessage()); }
  assert_eq([], $calls);
  render_cleanup();
}

function test_media_fit_crops_wrong_ratio_video() {
  mf_setup('k/wide.mp4', mf_probe_json('video', ['w' => 1920, 'h' => 1080]), $calls);
  $out = media_fit('fb_reel', 'k/wide.mp4');
  assert_eq('k/wide.fb_reel.mp4', $out);
  assert_true(str_contains(implode(' ', $calls[0]), 'crop=') || str_contains(implode(' ', $calls[0]), 'pad='), 'crop/pad filter');
  render_cleanup();
}

function test_media_fit_rejects_video_for_image_target() {
  mf_setup('k/reel.mp4', mf_probe_json('video'), $calls);
  try { media_fit('ig_image', 'k/reel.mp4'); throw new Exception('no exception'); }
  catch (MediaException $e) { assert_true(str_contains($e->getMessage(), 'image'), $e->getMessage()); }
  render_cleanup();
}

function test_media_fit_rejects_path_escape() {
  mf_setup('k/reel.mp4', mf_probe_json('video'), $calls);
  try { media_fit('ig_reel', '../etc/passwd'); throw new Exception('no exception'); }
  catch (MediaException $e) { assert_true(true); }
  render_cleanup();
}

function mf_vf(array $call): string { $i = array_search('-vf', $call, true); return $i === false ? '' : $call[$i + 1]; }

function test_media_fit_pad_filter_is_canonical() {
  mf_setup('k/wide.mp4', mf_probe_json('video', ['w' => 1920, 'h' => 1080]), $calls);
  media_fit('ig_reel', 'k/wide.mp4');
  assert_eq('scale=1080:1920:force_original_aspect_ratio=decrease,pad=1080:1920:(ow-iw)/2:(oh-ih)/2:black,setsar=1', mf_vf($calls[0]));
  render_cleanup();
}

function test_media_fit_crop_filter_is_canonical() {
  mf_setup('k/tall.png', mf_probe_json('image', ['w' => 700, 'h' => 1000, 'v' => 'png', 'bytes' => 100000]), $calls);
  media_fit('ig_image', 'k/tall.png');
  assert_eq('scale=1080:1350:force_original_aspect_ratio=increase,crop=1080:1350,setsar=1', mf_vf($calls[0]));
  render_cleanup();
}

function test_media_fit_odd_width_uses_canonical_pad() {
  mf_setup('k/odd.mp4', mf_probe_json('video', ['w' => 1081, 'h' => 1080]), $calls);
  media_fit('ig_reel', 'k/odd.mp4');
  assert_eq('scale=1080:1920:force_original_aspect_ratio=decrease,pad=1080:1920:(ow-iw)/2:(oh-ih)/2:black,setsar=1', mf_vf($calls[0]));
  render_cleanup();
}

function test_media_fit_compliant_ratio_only_shrinks() {
  mf_setup('k/big.mp4', mf_probe_json('video', ['w' => 2160, 'h' => 3840, 'v' => 'hevc']), $calls);
  media_fit('ig_reel', 'k/big.mp4');
  assert_eq("scale='min(1080,iw)':'min(1920,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1", mf_vf($calls[0]));
  render_cleanup();
}

function test_media_fit_story_image_uses_image_size_cap() {
  mf_setup('k/s.jpg', mf_probe_json('image', ['w' => 1080, 'h' => 1920, 'v' => 'mjpeg', 'bytes' => 9 * 1048576]), $calls);
  assert_eq('k/s.ig_story.jpg', media_fit('ig_story', 'k/s.jpg'));
  assert_eq(1, count($calls), 'oversized story jpg is re-encoded');
  render_cleanup();
}

function test_media_fit_yt_square_over_60s_goes_16x9() {
  mf_setup('k/sq.mp4', mf_probe_json('video', ['w' => 1080, 'h' => 1080, 'dur' => 90]), $calls);
  media_fit('yt_upload', 'k/sq.mp4');
  assert_true(str_contains(mf_vf($calls[0]), 'pad=1920:1080'), mf_vf($calls[0]));
  render_cleanup();
}

function test_media_fit_yt_vertical_over_60s_rejected() {
  mf_setup('k/v.mp4', mf_probe_json('video', ['dur' => 90]), $calls);
  try { media_fit('yt_upload', 'k/v.mp4'); throw new Exception('no exception'); }
  catch (MediaException $e) { assert_true(str_contains($e->getMessage(), '60'), $e->getMessage()); }
  render_cleanup();
}
