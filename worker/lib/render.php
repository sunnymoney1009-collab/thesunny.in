<?php
// Renderers (worker): branded poster PNGs via headless Chromium and MP4 videos via FFmpeg.
// No vendor requires here, so tests can load it. Needs the mkt_* libs (mkt_db, mkt_ai, mkt_jobs, mkt_plan) and now().
// External commands go only through mkt_run() (argv array, no shell); tests fake it with $GLOBALS['MKT_RUN_FAKE'].

const MKT_SIZES = ['post' => [1080, 1080], 'slide' => [1080, 1350], 'story' => [1080, 1920], 'wide' => [1920, 1080], 'thumb' => [1280, 720]];
const MKT_AI_SIZES = ['post' => '1024x1024', 'slide' => '1024x1536', 'story' => '1024x1536', 'wide' => '1536x1024', 'thumb' => '1536x1024'];
const MKT_END_S = 3;
const MKT_FPS = 25;
const MKT_THUMB_W = 540;

// ---------- helpers ----------

function mkt_media_root(): string { return mkt_ws_media_root(); }
function mkt_fonts_dir(): string { return rtrim(getenv('MKT_FONTS') ?: '/app/fonts', '/\\'); }

/** Runs $argv (no shell). Returns [exit code, stdout, stderr]; a timeout kills the process and gives code 124. */
function mkt_run(array $argv, int $timeout): array {
  $fake = $GLOBALS['MKT_RUN_FAKE'] ?? null;
  if (is_callable($fake)) { $r = $fake($argv); return is_array($r) ? $r + [0, '', ''] : [0, '', '']; }
  // stdout / stderr go to temp files: no pipe deadlock, and it works the same on Windows (no select() on pipes there).
  $fo = tempnam(sys_get_temp_dir(), 'mkro'); $fe = tempnam(sys_get_temp_dir(), 'mkre');
  $p = @proc_open(array_map('strval', $argv), [0 => ['pipe', 'r'], 1 => ['file', $fo, 'w'], 2 => ['file', $fe, 'w']], $pipes, null, null, ['bypass_shell' => true]);
  if (!is_resource($p)) { mkt_unlink($fo); mkt_unlink($fe); return [127, '', 'could not start ' . $argv[0]]; }
  fclose($pipes[0]);
  $end = microtime(true) + $timeout; $code = null; $note = '';
  while (true) {
    $st = proc_get_status($p);
    if (!$st['running']) { $code = $st['exitcode']; break; }
    if (microtime(true) > $end) { proc_terminate($p, 9); $note = "\ntimeout after {$timeout}s"; $code = 124; break; }
    usleep(50000);
  }
  $c = proc_close($p);
  if ($code === null || $code === -1) $code = $c;
  $out = (string)file_get_contents($fo); $err = (string)file_get_contents($fe) . $note;
  mkt_unlink($fo); mkt_unlink($fe);
  return [(int)$code, $out, $err];
}

function mkt_file_url(string $path): string {
  $p = str_replace('\\', '/', $path);
  $parts = array_map(fn($s) => preg_match('/^[A-Za-z]:$/', $s) ? $s : rawurlencode($s), explode('/', $p));
  return 'file://' . (str_starts_with($p, '/') ? '' : '/') . implode('/', $parts);
}

function mkt_tmpdir(string $prefix): string {
  $d = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));
  if (!mkdir($d, 0700, true)) throw new RuntimeException("cannot create $d");
  return $d;
}
function mkt_unlink(string $f): void { if (is_file($f)) unlink($f); }
function mkt_rmdir(string $d): void {
  if (!is_dir($d)) return;
  foreach (array_diff(scandir($d), ['.', '..']) as $e) { $p = "$d/$e"; is_dir($p) ? mkt_rmdir($p) : @unlink($p); } // best effort: on Windows Chrome helpers may still hold files
  @rmdir($d);
}

/** Poster size key for a piece format. */
function render_size_for(string $format): string {
  return match ($format) {
    'fb_post', 'ig_post' => 'post',
    'ig_carousel' => 'slide',
    'yt_video' => 'wide',
    default => 'story', // ig_story, fb_story, ig_reel, fb_reel, yt_short
  };
}

// ---------- poster ----------

function mkt_brand_svg(): string {
  $b = mkt_brand(); [$c1, $c2, $c3] = $b['colors'];
  $ini = htmlspecialchars($b['initials'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  return '<svg class="logo" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><defs><linearGradient id="skg" x1="0" y1="0" x2="1" y2="1">'
    . '<stop offset="0" stop-color="' . $c2 . '"/><stop offset="1" stop-color="' . $c3 . '"/></linearGradient></defs>'
    . '<rect x="2" y="2" width="60" height="60" rx="14" fill="' . $c1 . '" stroke="rgba(255,255,255,.25)" stroke-width="1.5"/>'
    . '<text x="32" y="42" text-anchor="middle" font-family="Inter,Arial,Helvetica,sans-serif" font-weight="800" font-size="26" fill="url(#skg)">' . $ini . '</text></svg>';
}

/** The poster HTML for $spec (see render_poster). Optional keys: bg_kind 'ai'|'shot', overlay (bool), endcard (bool). */
function render_poster_html(array $spec): string {
  $size = (string)($spec['size'] ?? 'post');
  if (!isset(MKT_SIZES[$size])) throw new InvalidArgumentException("unknown poster size $size");
  [$w, $h] = MKT_SIZES[$size];
  $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
  $bg = (string)($spec['bg_path'] ?? '');
  $kind = $bg === '' ? 'none' : (($spec['bg_kind'] ?? 'ai') === 'shot' ? 'shot' : 'ai');
  $mode = !empty($spec['endcard']) ? 'endcard' : (!empty($spec['overlay']) ? 'overlay' : 'poster');
  $head = (string)($spec['headline'] ?? '');
  $classes = ["size-$size", "bg-$kind", "mode-$mode", 'lang-' . (($spec['lang'] ?? 'en') === 'hi' ? 'hi' : 'en')];
  if (mb_strlen($head) > 60) $classes[] = 'long';
  $font = '';
  $inter = mkt_fonts_dir() . '/inter.woff2';
  if (is_file($inter))
    $font = '@font-face { font-family: "Inter"; src: url(data:font/woff2;base64,' . base64_encode((string)file_get_contents($inter)) . ') format("woff2"); font-weight: 100 900; font-style: normal; }';
  $logo = (string)($spec['logo_path'] ?? '');
  $tpl = (string)file_get_contents(__DIR__ . '/../templates/poster.html');
  return strtr($tpl, [
    '{{LANG}}' => ($spec['lang'] ?? 'en') === 'hi' ? 'hi' : 'en', '{{FONT_FACE}}' => $font, '{{W}}' => (string)$w, '{{H}}' => (string)$h,
    '{{CLASSES}}' => implode(' ', $classes),
    '{{BG}}' => $bg !== '' ? '<img src="' . $e(mkt_file_url($bg)) . '" alt="">' : '',
    '{{LOGO}}' => $logo !== '' ? '<img class="logo" src="' . $e(mkt_file_url($logo)) . '" alt="">' : mkt_brand_svg(),
    '{{HEADLINE}}' => $e($head), '{{SUBLINE}}' => $e($spec['subline'] ?? ''), '{{CTA}}' => $e($spec['cta'] ?? ''), '{{CONTACT}}' => $e($spec['contact'] ?? ''),
  ]);
}

/**
 * Renders a poster PNG. $spec = [size, headline, subline, cta, bg_path|null, logo_path, lang, contact] (+ bg_kind, overlay, endcard).
 * Overlays get a transparent background. Throws RuntimeException when Chromium fails.
 */
function render_poster(array $spec, string $out_png): void {
  [$w, $h] = MKT_SIZES[(string)($spec['size'] ?? '')] ?? throw new InvalidArgumentException('unknown poster size');
  $tmp = mkt_tmpdir('mkt-poster-');
  try {
    $html = "$tmp/poster.html";
    file_put_contents($html, render_poster_html($spec));
    mkt_unlink($out_png);
    $argv = [getenv('MKT_CHROME') ?: 'chromium-browser', '--headless=new', '--no-sandbox', '--disable-gpu', '--hide-scrollbars',
      '--force-device-scale-factor=1', "--window-size=$w,$h", '--no-first-run', '--no-default-browser-check', "--user-data-dir=$tmp/profile"];
    if (!empty($spec['overlay'])) $argv[] = '--default-background-color=00000000';
    $argv[] = "--screenshot=$out_png";
    $argv[] = mkt_file_url($html);
    [$code, , $err] = mkt_run($argv, 60);
    if (!is_file($out_png) || filesize($out_png) === 0) throw new RuntimeException("chromium failed ($code): " . mb_substr(trim($err), -500));
    mkt_fit_png($out_png, $w, $h);
  } finally { mkt_rmdir($tmp); }
}

// Some Chromium builds screenshot a few pixels off the window size: put the image on an exact W x H canvas.
function mkt_fit_png(string $png, int $w, int $h): void {
  $sz = is_file($png) ? getimagesize($png) : false;
  if (!$sz || ($sz[0] === $w && $sz[1] === $h) || !function_exists('imagecreatefrompng')) return;
  $src = imagecreatefrompng($png);
  $dst = imagecreatetruecolor($w, $h);
  imagealphablending($dst, false); imagesavealpha($dst, true);
  imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
  imagecopy($dst, $src, 0, 0, 0, 0, min($w, $sz[0]), min($h, $sz[1]));
  imagepng($dst, $png);
}

/** JPEG thumbnail $width px wide from a PNG/JPEG. */
function render_thumb(string $src, string $out, int $width = MKT_THUMB_W): void {
  $data = (string)file_get_contents($src);
  $im = $data !== '' ? imagecreatefromstring($data) : false;
  if (!$im) throw new RuntimeException("cannot read image $src");
  $t = imagescale($im, $width, -1, IMG_BICUBIC);
  if (!$t || !imagejpeg($t, $out, 86)) throw new RuntimeException("cannot write thumbnail $out");
}

// ---------- video ----------

/** Scene durations (seconds) proportional to the voiceover length, at least 1 s each, summing exactly to $seconds - 3. */
function scene_plan(array $scenes, int $seconds): array {
  $total = max(1, $seconds - MKT_END_S) * 100; // centiseconds
  $n = count($scenes);
  if ($n === 0) return [$total / 100];
  $min = min(100, intdiv($total, $n));
  $rest = $total - $min * $n;
  $wts = [];
  foreach ($scenes as $s) $wts[] = max(1, mb_strlen(trim((string)($s['voiceover'] ?? '') ?: (string)($s['text'] ?? ''))));
  $sum = array_sum($wts); $cs = []; $rem = [];
  foreach ($wts as $i => $wt) { $x = $rest * $wt / $sum; $cs[$i] = $min + (int)floor($x); $rem[$i] = $x - floor($x); }
  arsort($rem);
  $left = $total - array_sum($cs);
  foreach (array_keys($rem) as $i) { if ($left <= 0) break; $cs[$i]++; $left--; }
  $out = array_map(fn($c) => $c / 100, $cs);
  $out[$n - 1] = ($seconds - MKT_END_S) - array_sum(array_slice($out, 0, $n - 1)); // float rounding goes to the last scene
  return $out;
}

function mkt_ass_time(float $s): string {
  $cs = (int)round($s * 100);
  return sprintf('%d:%02d:%02d.%02d', intdiv($cs, 360000), intdiv($cs, 6000) % 60, intdiv($cs, 100) % 60, $cs % 100);
}

/** ASS subtitles: one line per scene, timed by $durations. Font Noto Sans Devanagari for Hindi, Inter otherwise. */
function ass_subtitles(array $lines, array $durations, int $w, int $h, ?string $lang = null): string {
  $hi = $lang === 'hi' || ($lang === null && preg_match('/\p{Devanagari}/u', implode(' ', $lines)));
  $font = $hi ? 'Noto Sans Devanagari' : 'Inter';
  $fs = (int)round(min($w, $h) * 0.05);
  $mv = (int)round($h * ($h > $w ? 0.14 : 0.08));
  $mh = (int)round($w * 0.07);
  $ass = "[Script Info]\nScriptType: v4.00+\nPlayResX: $w\nPlayResY: $h\nWrapStyle: 0\nScaledBorderAndShadow: yes\n\n"
    . "[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
    . "Style: Default,$font,$fs,&H00FFFFFF,&H00FFFFFF,&H003F1B0B,&H803F1B0B,-1,0,0,0,100,100,0,0,1,4,1,2,$mh,$mh,$mv,1\n\n"
    . "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
  $t = 0.0;
  foreach ($lines as $i => $line) {
    $d = (float)($durations[$i] ?? 0);
    $txt = trim(str_replace(["\r\n", "\r", "\n"], '\N', str_replace(['{', '}'], '', (string)$line)));
    if ($txt !== '' && $d > 0) $ass .= 'Dialogue: 0,' . mkt_ass_time($t) . ',' . mkt_ass_time($t + $d) . ",Default,,0,0,0,,$txt\n";
    $t += $d;
  }
  return $ass;
}

// Quote a path for an FFmpeg filter option value.
function mkt_ff_path(string $p): string { return "'" . str_replace(['\\', "'", ':'], ['/', "'\\''", '\\:'], $p) . "'"; }

/**
 * FFmpeg argv. $plan = [bg, scenes => [[overlay, dur]], endcard, end_s, ass, fonts, length].
 * Each scene: background with slow zoom + transparent text overlay; then the end card; subtitles burned in.
 * Audio: voice (or silence), music at -18 dB ducked under the voice. H.264 yuv420p + AAC, exact duration.
 */
function ffmpeg_args(array $plan, string $voice, ?string $music, string $out, int $w, int $h): array {
  $fps = MKT_FPS; $len = (int)$plan['length'];
  $a = [getenv('MKT_FFMPEG') ?: 'ffmpeg', '-y', '-hide_banner', '-loglevel', 'error'];
  $f = []; $in = 0; $segs = []; $cum = 0.0;
  foreach ($plan['scenes'] as $i => $sc) {
    $dur = (float)$sc['dur'];
    $frames = (int)round(($cum + $dur) * $fps) - (int)round($cum * $fps);
    $cum += $dur;
    $bi = $in++; $a = array_merge($a, ['-i', (string)$plan['bg']]);
    $oi = $in++; $a = array_merge($a, ['-loop', '1', '-framerate', (string)$fps, '-t', sprintf('%.2f', $frames / $fps), '-i', (string)$sc['overlay']]);
    // alternate zoom in / zoom out per scene
    $z = $i % 2 === 0 ? "min(1+0.0009*on,1.18)" : "max(1.18-0.0009*on,1)";
    $f[] = "[$bi:v]scale=" . ($w * 2) . ':' . ($h * 2) . ':force_original_aspect_ratio=increase,crop=' . ($w * 2) . ':' . ($h * 2)
      . ",zoompan=z='$z':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':d=$frames:s={$w}x{$h}:fps=$fps,setsar=1[z$i]";
    $f[] = "[z$i][$oi:v]overlay=0:0:shortest=1,format=yuv420p,trim=end_frame=$frames,setpts=PTS-STARTPTS[s$i]";
    $segs[] = "[s$i]";
  }
  $end = (int)($plan['end_s'] ?? MKT_END_S);
  $ei = $in++; $a = array_merge($a, ['-loop', '1', '-framerate', (string)$fps, '-t', (string)$end, '-i', (string)$plan['endcard']]);
  $f[] = "[$ei:v]scale=$w:$h,setsar=1,format=yuv420p,trim=end_frame=" . ($end * $fps) . ',setpts=PTS-STARTPTS[se]';
  $segs[] = '[se]';
  $f[] = implode('', $segs) . 'concat=n=' . count($segs) . ':v=1:a=0[vc]';
  $f[] = '[vc]subtitles=filename=' . mkt_ff_path((string)$plan['ass']) . ':fontsdir=' . mkt_ff_path((string)$plan['fonts']) . ',format=yuv420p[v]';

  $vi = $in++;
  $a = $voice !== '' ? array_merge($a, ['-i', $voice]) : array_merge($a, ['-f', 'lavfi', '-i', 'anullsrc=r=44100:cl=stereo']);
  if ($music !== null && $music !== '') {
    $mi = $in++; $a = array_merge($a, ['-stream_loop', '-1', '-i', $music]);
    $f[] = "[$vi:a]aformat=sample_rates=44100:channel_layouts=stereo,apad,asplit=2[vo1][vo2]";
    $f[] = "[$mi:a]aformat=sample_rates=44100:channel_layouts=stereo,volume=-18dB[mv]";
    $f[] = '[mv][vo1]sidechaincompress=threshold=0.03:ratio=6:attack=20:release=400[duck]';
    $f[] = '[vo2][duck]amix=inputs=2:duration=first:normalize=0[a]';
  } else {
    $f[] = "[$vi:a]aformat=sample_rates=44100:channel_layouts=stereo,apad[a]";
  }
  return array_merge($a, ['-filter_complex', implode(';', $f), '-map', '[v]', '-map', '[a]',
    '-c:v', 'libx264', '-preset', 'medium', '-crf', '21', '-pix_fmt', 'yuv420p', '-r', (string)$fps,
    '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-movflags', '+faststart', '-t', (string)$len, $out]);
}

// ---------- backgrounds and assets ----------

// Workspace 0 keeps its named colours; members get their own hex values.
function mkt_bg_colour_names(): string {
  [$c1, $c2, $c3] = mkt_brand()['colors'];
  return mkt_ws_current() === 0 ? "navy $c1, electric blue $c2 and purple $c3" : "$c1, $c2 and $c3";
}

function mkt_bg_prompt(string $prompt): string {
  $p = trim($prompt);
  if ($p === '') {
    if (mkt_ws_current() === 0) $p = 'soft flowing shapes in navy blue, electric blue and purple light';
    else { [$c1, $c2, $c3] = mkt_brand()['colors']; $p = "soft flowing shapes in $c1, $c2 and $c3 light"; } // never the owner's colours
  }
  return "Abstract background image for a marketing poster: $p. Brand colours " . mkt_bg_colour_names() . ". "
    . 'Abstract background only: no text, no letters, no numbers, no logos, no UI, no screens, no people.';
}

/**
 * Background for a poster: [path, 'shot'|'ai']. 'mydata:<id>' uses that private My Data image (copied to <version>/.src/). A https://thesunny.in/uploads/<file> (or /uploads/<file>) screenshot is used when that file exists
 * (basename only); otherwise an AI background, cached per (piece, size) in $cache_dir.
 */
function render_bg(string $screenshot, string $prompt, string $size, string $cache_dir, int $piece_id, ?int $cid): array {
  if (preg_match('/^mydata:(\d{1,9})\z/', $screenshot, $m)) {
    // My Data image: copied into this campaign's own (non-public) .src folder, so deleting it later does not break the post.
    $copy = mydata_copy_to((int)$m[1], dirname($cache_dir) . '/.src');
    if ($copy !== '') return [$copy, 'shot'];
    mkt_event('mydata_missing', "My Data image {$m[1]} not found for piece $piece_id: using an AI background", $cid);
    if (function_exists('mkt_log')) mkt_log("render: My Data image {$m[1]} missing for piece $piece_id, AI background used");
  }
  if (preg_match('#^(?:https://thesunny\.in)?/uploads/([^?\#]+)$#', $screenshot, $m)) {
    $name = basename(rawurldecode($m[1]));
    $file = rtrim(getenv('TS_UPLOADS') ?: '/var/www/uploads', '/\\') . '/' . $name;
    if ($name !== '' && $name !== '.' && $name !== '..' && is_file($file)) return [$file, 'shot'];
  }
  $ai = MKT_AI_SIZES[$size];
  $file = "$cache_dir/bg-p$piece_id-$ai.png";
  if (is_file($file) && filesize($file) > 0) return [$file, 'ai'];
  if (!is_dir($cache_dir)) mkdir($cache_dir, 0755, true);
  $bytes = ai_image(mkt_bg_prompt($prompt), $ai, $cid);
  if ($bytes === '') throw new RuntimeException('AI returned an empty background');
  file_put_contents($file, $bytes);
  return [$file, 'ai'];
}

function mkt_asset_path(string $kind): string {
  $st = mkt_db()->prepare('SELECT path FROM assets WHERE kind = ? ORDER BY id LIMIT 1'); $st->execute([$kind]);
  $rel = (string)$st->fetchColumn();
  if ($rel === '' || str_contains($rel, '..')) return '';
  $p = mkt_media_root() . '/' . ltrim($rel, '/');
  return is_file($p) ? $p : '';
}

// ---------- render_piece ----------

/**
 * Renders one piece into <media>/<media_key>/v<n>/ and fills pieces.files_json {image, thumb, video?, slides?, yt_thumb?}.
 * Skips stale pieces (version not current or not 'rendering'); touched=0 pieces keep their files.
 * Queues send_approval once the whole version is ready.
 */
function render_piece(int $piece_id): void {
  $p = mkt_row('SELECT * FROM pieces WHERE id = ?', [$piece_id]);
  if (!$p) throw new RuntimeException("piece $piece_id not found");
  if ((int)$p['touched'] === 0) return;
  $v = mkt_row('SELECT * FROM versions WHERE id = ?', [(int)$p['version_id']]);
  $c = $v ? mkt_row('SELECT * FROM campaigns WHERE id = ?', [(int)$v['campaign_id']]) : null;
  if (!$v || !$c) throw new RuntimeException("piece $piece_id has no version or campaign");
  $cid = (int)$c['id'];
  if ((int)$c['current_version'] !== (int)$v['n'] || $v['status'] !== 'rendering') {
    mkt_event('render_skip', "Piece $piece_id skipped: v{$v['n']} is not current or not rendering ({$v['status']})", $cid);
    return;
  }
  $key = (string)$c['media_key'];
  if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) throw new RuntimeException("campaign $cid has no valid media key");
  $rel = 'v' . (int)$v['n'];
  $dir = mkt_media_root() . "/$key/$rel";
  if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new RuntimeException("cannot create $dir");

  $format = (string)$p['format'];
  $visual = json_decode((string)$p['visual_json'], true) ?: [];
  $script = json_decode((string)$p['script_json'], true) ?: [];
  $size = render_size_for($format);
  $lang = $c['language'] === 'hi' ? 'hi' : 'en';
  $brand = mkt_brand();
  $logo = '';
  if ($brand['logo_file_id'] !== null) {
    $lrow = mkt_row('SELECT * FROM mydata_files WHERE id = ?', [$brand['logo_file_id']]);
    if ($lrow && $lrow['kind'] === 'image') $logo = mydata_file_path($lrow); // '' when the file is missing: initials badge
  }
  $base = ['logo_path' => $logo !== '' ? $logo : mkt_asset_path('logo'), 'lang' => $lang, 'contact' => $brand['contact_line'], 'cta' => (string)$p['cta']];
  $shot = (string)($visual['kind'] ?? '') === 'ai_bg' ? '' : (string)($visual['screenshot'] ?? $visual['url'] ?? '');
  $prompt = (string)($visual['bg_prompt'] ?? $visual['prompt'] ?? '');
  $cache = "$dir/.bg";
  $bgFor = fn(string $sz) => render_bg($shot, $prompt, $sz, $cache, $piece_id, $cid);
  $poster = function (string $sz, string $file, string $head, string $sub, array $extra = []) use ($bgFor, $base, $dir) {
    [$bg, $kind] = $bgFor($sz);
    render_poster(['size' => $sz, 'headline' => $head, 'subline' => $sub, 'bg_path' => $bg, 'bg_kind' => $kind] + $extra + $base, "$dir/$file");
  };
  $head = (string)($visual['headline'] ?? '') ?: (string)$p['hook'];
  $sub = (string)($visual['subline'] ?? '');
  $id = "p$piece_id";
  $files = [];

  if ($format === 'ig_carousel') {
    $slides = array_values(array_filter((array)($visual['slides'] ?? []), 'is_array')) ?: [['headline' => $head, 'subline' => $sub]];
    foreach ($slides as $i => $sl) {
      $name = "$id-s" . ($i + 1) . '.png';
      $poster('slide', $name, (string)($sl['headline'] ?? ''), (string)($sl['subline'] ?? ''));
      $files['slides'][] = "$rel/$name";
    }
    $files = ['image' => $files['slides'][0], 'thumb' => "$rel/$id-thumb.jpg"] + $files;
    render_thumb("$dir/$id-s1.png", "$dir/$id-thumb.jpg");
  } else {
    $poster($size, "$id.png", $head, $sub);
    render_thumb("$dir/$id.png", "$dir/$id-thumb.jpg");
    $files = ['image' => "$rel/$id.png", 'thumb' => "$rel/$id-thumb.jpg"];
    if ($format === 'yt_video') {
      $poster('thumb', "$id-yt.png", $head, '', ['cta' => '']);
      $files['yt_thumb'] = "$rel/$id-yt.png";
    }
    if (in_array($format, MKT_VIDEO_FORMATS, true)) {
      render_video($p, $c, $script, $size, $bgFor, $base, "$dir/$id.mp4", $cache);
      $files['video'] = "$rel/$id.mp4";
    }
  }

  $json = json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  mkt_tx(function () use ($piece_id, $json, $v, $cid, $format) {
    $db = mkt_db();
    $db->prepare("UPDATE pieces SET files_json = ?, status = 'rendered' WHERE id = ?")->execute([$json, $piece_id]);
    mkt_event('rendered', "Piece $piece_id ($format) rendered", $cid);
    $vid = (int)$v['id'];
    $cur = mkt_row('SELECT v.status, v.n, c.current_version FROM versions v JOIN campaigns c ON c.id = v.campaign_id WHERE v.id = ?', [$vid]);
    if (!$cur || $cur['status'] !== 'rendering' || (int)$cur['current_version'] !== (int)$cur['n'] || !version_ready($vid)) return;
    $st = $db->prepare("SELECT COUNT(*) FROM jobs WHERE kind = 'send_approval' AND status IN ('queued','running') AND json_extract(payload_json, '$.version_id') = CAST(? AS INTEGER)");
    $st->execute([$vid]);
    if ((int)$st->fetchColumn() === 0) job_add('send_approval', ['version_id' => $vid]);
  });
}

/** Builds the MP4 for a video piece: scene overlays + end card (Chromium), voice (AI), subtitles (ASS), FFmpeg. */
function render_video(array $p, array $c, array $script, string $size, callable $bgFor, array $base, string $out, string $cache): void {
  [$w, $h] = MKT_SIZES[$size];
  $len = (int)($script['length_s'] ?? 0);
  if (!in_array($len, MKT_LENGTHS, true)) $len = mkt_snap_length($len ?: 30);
  $scenes = array_values(array_filter((array)($script['scenes'] ?? []), 'is_array'));
  if (!$scenes) $scenes = [['text' => (string)$p['hook'], 'voiceover' => (string)$p['hook']]];
  $durs = scene_plan($scenes, $len);
  $tmp = mkt_tmpdir('mkt-video-');
  try {
    [$bg] = $bgFor($size);
    $plan = ['bg' => $bg, 'scenes' => [], 'end_s' => MKT_END_S, 'fonts' => mkt_fonts_dir(), 'length' => $len, 'ass' => "$tmp/subs.ass", 'endcard' => "$tmp/end.png"];
    foreach ($scenes as $i => $sc) {
      render_poster(['size' => $size, 'headline' => (string)($sc['text'] ?? ''), 'subline' => '', 'bg_path' => null, 'overlay' => true] + $base, "$tmp/o$i.png");
      $plan['scenes'][] = ['overlay' => "$tmp/o$i.png", 'dur' => $durs[$i]];
    }
    render_poster(['size' => $size, 'headline' => (string)$p['cta'] ?: (mkt_ws_current() === 0 ? 'Start your 90-day free trial' : 'Ask for ' . mkt_brand()['cta_text']), 'subline' => '', 'cta' => '', 'bg_path' => null, 'endcard' => true] + $base, "$tmp/end.png");
    $lines = array_map(fn($s) => trim((string)($s['voiceover'] ?? '')), $scenes);
    file_put_contents($plan['ass'], ass_subtitles($lines, $durs, $w, $h, $base['lang']));
    $voice = '';
    $said = trim(implode(' ', array_filter($lines, fn($l) => $l !== '')));
    if ($said !== '') {
      // cached next to the backgrounds, so a retried job does not pay for the voice again
      $stem = "$cache/voice-p{$p['id']}-" . substr(sha1($said . '|' . $c['language']), 0, 16);
      $voice = (glob("$stem.*") ?: [''])[0];
      if ($voice === '' || filesize($voice) === 0) {
        $bytes = ai_voice($said, (string)$c['language'], (int)$c['id']);
        if (!is_dir($cache)) mkdir($cache, 0755, true);
        $voice = "$stem." . (preg_replace('/[^a-z0-9]/', '', ai_voice_ext()) ?: 'mp3');
        file_put_contents($voice, $bytes);
      }
    }
    $music = mkt_setting('music_on', '1') === '1' ? mkt_asset_path('music') : '';
    mkt_unlink($out);
    [$code, , $err] = mkt_run(ffmpeg_args($plan, $voice, $music !== '' ? $music : null, $out, $w, $h), 300);
    if ($code !== 0 || !is_file($out) || filesize($out) === 0) throw new RuntimeException("ffmpeg failed ($code): " . mb_substr(trim($err), -800));
  } finally { mkt_rmdir($tmp); }
}
