<?php
// Media fit (worker): checks a media file against the target platform's spec and converts it when it does not comply.
// Needs render.php (mkt_media_root, mkt_run) and api/lib/mkt_publish.php (MediaException). External tools only via mkt_run().

const MKT_RATIO_TOL = 0.02;
const MKT_VIDEO_MAX_BYTES = 1073741824; // 1 GB
const MKT_IMAGE_MAX_BYTES = 8388608;    // 8 MB
// kind: image | video | any. ratio: accepted [w,h] pairs (null = any); ratio_range: accepted w/h interval (instead of pairs).
// min_s / max_s: video duration limits (null = none); portrait_max_s: extra limit when the video is portrait.
const MKT_TARGET_SPECS = [
  'ig_image'    => ['kind' => 'image', 'exts' => ['jpg'], 'ratio' => [[4, 5], [1, 1]], 'ratio_range' => [0.8, 1.0], 'max_s' => null, 'min_s' => null, 'max_bytes' => MKT_IMAGE_MAX_BYTES],
  'ig_carousel' => ['kind' => 'image', 'exts' => ['jpg'], 'ratio' => [[4, 5]], 'max_s' => null, 'min_s' => null, 'max_bytes' => MKT_IMAGE_MAX_BYTES],
  'ig_story'    => ['kind' => 'any', 'exts' => ['jpg'], 'ratio' => [[9, 16]], 'max_s' => 60, 'min_s' => null, 'max_bytes' => MKT_VIDEO_MAX_BYTES],
  'ig_reel'     => ['kind' => 'video', 'ratio' => [[9, 16]], 'max_s' => 90, 'min_s' => 3, 'max_bytes' => MKT_VIDEO_MAX_BYTES],
  'fb_photo'    => ['kind' => 'image', 'exts' => ['jpg', 'png'], 'ratio' => null, 'max_s' => null, 'min_s' => null, 'max_bytes' => MKT_IMAGE_MAX_BYTES],
  'fb_reel'     => ['kind' => 'video', 'ratio' => [[9, 16]], 'max_s' => 90, 'min_s' => 3, 'max_bytes' => MKT_VIDEO_MAX_BYTES],
  'fb_story'    => ['kind' => 'any', 'exts' => ['jpg'], 'ratio' => [[9, 16]], 'max_s' => 60, 'min_s' => null, 'max_bytes' => MKT_VIDEO_MAX_BYTES],
  'yt_upload'   => ['kind' => 'video', 'ratio' => [[9, 16], [16, 9]], 'max_s' => null, 'min_s' => null, 'portrait_max_s' => 60, 'max_bytes' => MKT_VIDEO_MAX_BYTES],
];
const MKT_IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'webp'];

/** ffprobe summary of $abs: w, h, dur (s), vcodec, acodec, pix, fps, bytes. Missing values are 0 / ''. */
function media_probe(string $abs): array {
  $bin = getenv('MKT_FFPROBE') ?: 'ffprobe';
  [$code, $out, $err] = mkt_run([$bin, '-v', 'error', '-show_entries', 'format=duration,size:stream=codec_type,codec_name,width,height,pix_fmt,avg_frame_rate', '-of', 'json', $abs], 60);
  $j = $code === 0 ? json_decode($out, true) : null;
  if (!is_array($j)) throw new MediaException('Could not read the media file' . ($err !== '' ? ': ' . substr(trim($err), 0, 200) : ''));
  $v = $a = null;
  foreach ($j['streams'] ?? [] as $s) {
    if (($s['codec_type'] ?? '') === 'video' && !$v) $v = $s;
    if (($s['codec_type'] ?? '') === 'audio' && !$a) $a = $s;
  }
  if (!$v) throw new MediaException('The file has no video or image stream');
  $fps = 0.0;
  if (preg_match('~^(\d+(?:\.\d+)?)/(\d+(?:\.\d+)?)$~', (string)($v['avg_frame_rate'] ?? ''), $m) && (float)$m[2] > 0) $fps = (float)$m[1] / (float)$m[2];
  $bytes = (int)($j['format']['size'] ?? 0);
  if ($bytes <= 0) $bytes = (int)@filesize($abs);
  return ['w' => (int)($v['width'] ?? 0), 'h' => (int)($v['height'] ?? 0), 'dur' => (float)($j['format']['duration'] ?? 0),
    'vcodec' => (string)($v['codec_name'] ?? ''), 'acodec' => (string)($a['codec_name'] ?? ''), 'pix' => (string)($v['pix_fmt'] ?? ''), 'fps' => $fps, 'bytes' => $bytes];
}

/** Target ratio (w/h) the file should have, or null when any ratio is fine. Keeps the source ratio when it already complies. */
function media_target_ratio(array $spec, float $s): ?float {
  if (empty($spec['ratio'])) return null;
  if (isset($spec['ratio_range'])) return max($spec['ratio_range'][0], min($spec['ratio_range'][1], $s));
  $best = null;
  foreach ($spec['ratio'] as [$w, $h]) { $r = $w / $h; if ($best === null || abs($r - $s) < abs($best - $s)) $best = $r; }
  return $best;
}

function media_ratio_ok(array $spec, float $s): bool {
  $r = media_target_ratio($spec, $s);
  if ($r === null) return true;
  return abs($r - $s) <= MKT_RATIO_TOL;
}

/** Canonical output box [W, H] nearest to ratio $r (9:16, 4:5, 1:1, 16:9). */
function media_canon_size(float $r): array {
  $best = null;
  foreach ([[1080, 1920], [1080, 1350], [1080, 1080], [1920, 1080]] as $c) if ($best === null || abs($c[0] / $c[1] - $r) < abs($best[0] / $best[1] - $r)) $best = $c;
  return $best;
}

/**
 * Filter chain giving a bounded output at ratio $r. $convert = the source ratio does not comply: crop when within 15% of $r
 * (scale to cover, then crop), else pad (scale to fit, then bars). Compliant ratio: only shrink to the canonical box, never enlarge.
 */
function media_ratio_filter(int $w, int $h, float $r, bool $convert): string {
  [$W, $H] = media_canon_size($r);
  if (!$convert) return "scale='min($W,iw)':'min($H,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1";
  if (abs($w / $h - $r) / $r <= 0.15) return "scale=$W:$H:force_original_aspect_ratio=increase,crop=$W:$H,setsar=1";
  return "scale=$W:$H:force_original_aspect_ratio=decrease,pad=$W:$H:(ow-iw)/2:(oh-ih)/2:black,setsar=1";
}

/**
 * Returns the media-relative path of a file that meets $target's spec: $rel itself when already compliant, else a converted
 * copy "<dir>/<name>.<target>.<ext>". Throws MediaException with a human reason when it cannot be fitted.
 */
function media_fit(string $target, string $rel): string {
  $spec = MKT_TARGET_SPECS[$target] ?? null;
  if (!$spec) throw new MediaException("Unknown media target $target");
  if ($rel === '' || str_contains($rel, "\0") || str_starts_with($rel, '/') || str_contains($rel, '\\') || in_array('..', explode('/', $rel), true))
    throw new MediaException('Invalid media path');
  $abs = mkt_media_root() . '/' . $rel;
  if (!is_file($abs)) throw new MediaException("Media file not found: $rel");
  $p = media_probe($abs);
  if ($p['w'] <= 0 || $p['h'] <= 0) throw new MediaException('Could not read the media size');
  $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
  $isImage = in_array($ext, MKT_IMAGE_EXTS, true);
  $s = $p['w'] / $p['h'];
  $fitRel = preg_replace('~\.[^./]+$~', '', $rel) . ".$target.";
  $ff = getenv('MKT_FFMPEG') ?: 'ffmpeg';

  if ($isImage) {
    if ($spec['kind'] === 'video') throw new MediaException("$target needs a video, but the file is an image");
    $okExt = in_array($ext === 'jpeg' ? 'jpg' : $ext, $spec['exts'] ?? ['jpg'], true);
    $cap = min($spec['max_bytes'], MKT_IMAGE_MAX_BYTES);
    $ratioOk = media_ratio_ok($spec, $s);
    if ($okExt && $ratioOk && $p['bytes'] <= $cap) return $rel;
    $out = $fitRel . 'jpg';
    $r = media_target_ratio($spec, $s);
    $vfArgs = $r === null ? [] : ['-vf', media_ratio_filter($p['w'], $p['h'], $r, !$ratioOk)];
    foreach ([2, 6, 12] as $q) { // quality ladder until it fits the size cap
      [$code, , $err] = mkt_run([$ff, '-y', '-hide_banner', '-loglevel', 'error', '-i', $abs, ...$vfArgs, '-frames:v', '1', '-q:v', (string)$q, mkt_media_root() . '/' . $out], 120);
      if ($code !== 0) throw new MediaException('Image conversion failed: ' . substr(trim($err), 0, 200));
      if ((int)@filesize(mkt_media_root() . '/' . $out) <= $cap) return $out;
    }
    throw new MediaException('Image is larger than ' . intdiv($cap, 1048576) . ' MB even after compression');
  }

  if ($spec['kind'] === 'image') throw new MediaException("$target needs an image, but the file is a video");
  $ratioOk = media_ratio_ok($spec, $s);
  $r = media_target_ratio($spec, $s) ?? $s; // output ratio
  $maxS = $spec['max_s'];
  if (!empty($spec['portrait_max_s']) && $r < 1 && $p['dur'] > $spec['portrait_max_s'] + 0.5) {
    // Over the Short limit: a converted video goes to 16:9 instead; an already-9:16 one cannot be a Short, so reject it.
    if ($ratioOk) throw new MediaException(sprintf('Video is %.0f s; a vertical YouTube Short allows at most %d s', $p['dur'], $spec['portrait_max_s']));
    $r = 16 / 9;
  } elseif (!empty($spec['portrait_max_s']) && $r < 1) $maxS = $spec['portrait_max_s'];
  if ($maxS !== null && $p['dur'] > $maxS + 0.5) throw new MediaException(sprintf('Video is %.0f s; %s allows at most %d s', $p['dur'], $target, $maxS));
  if ($spec['min_s'] !== null && $p['dur'] < $spec['min_s']) throw new MediaException(sprintf('Video is %.1f s; %s needs at least %d s', $p['dur'], $target, $spec['min_s']));
  $codecOk = $p['vcodec'] === 'h264' && $p['acodec'] === 'aac' && $p['pix'] === 'yuv420p' && $p['fps'] <= 30.01 && $ext === 'mp4';
  if ($codecOk && $ratioOk && $p['bytes'] <= $spec['max_bytes']) return $rel;

  $out = $fitRel . 'mp4';
  $vf = media_ratio_filter($p['w'], $p['h'], $r, !$ratioOk || abs($r - $s) > MKT_RATIO_TOL);
  $argv = [$ff, '-y', '-hide_banner', '-loglevel', 'error', '-i', $abs];
  if ($p['acodec'] === '') array_push($argv, '-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo', '-shortest'); // silent track: AAC is required
  array_push($argv, '-vf', $vf, '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-r', '30', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', mkt_media_root() . '/' . $out);
  [$code, , $err] = mkt_run($argv, 900);
  if ($code !== 0) throw new MediaException('Video conversion failed: ' . substr(trim($err), 0, 200));
  if ((int)@filesize(mkt_media_root() . '/' . $out) > $spec['max_bytes']) throw new MediaException('Video is larger than 1 GB after conversion');
  return $out;
}
