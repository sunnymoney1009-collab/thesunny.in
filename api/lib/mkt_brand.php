<?php
// Brand of the current workspace. Workspace 0 (the owner) keeps today's thesunny.in text and colours; members use their own settings.

const MKT_BRAND_KEYS = ['brand_name', 'brand_desc', 'audience', 'tone', 'cta_text', 'contact_email', 'whatsapp', 'brand_color1', 'brand_color2', 'default_lang', 'brand_logo'];

// One line: newlines and runs of whitespace become single spaces.
function mkt_oneline(string $s): string { return trim((string)preg_replace('/\s+/u', ' ', $s)); }

// Prompt-safe text: flattened to one line for members; workspace 0's own settings stay exactly as the owner typed them.
function mkt_brand_flat(string $s): string { return mkt_ws_current() === 0 ? $s : mkt_oneline($s); }

function mkt_brand_host(string $url): string {
  $h = parse_url($url, PHP_URL_HOST);
  return is_string($h) ? strtolower($h) : '';
}

function mkt_brand_mix(string $a, string $b): string {
  $m = [];
  for ($i = 1; $i <= 5; $i += 2) $m[] = (int)round((hexdec(substr($a, $i, 2)) + hexdec(substr($b, $i, 2))) / 2);
  return sprintf('#%02X%02X%02X', ...$m);
}

function mkt_brand(): array {
  $set = fn(string $k, string $d = '') => (string)mkt_setting($k, $d);
  $lang = $set('default_lang', MKT_SETTING_DEFAULTS['default_lang']);
  if (mkt_ws_current() === 0) {
    return ['intro' => 'thesunny.in, the software of Sunny Kumar', 'cta_target' => 'thesunny.in', 'cta_text' => 'the 90-day free trial', 'cta_fact' => '90-day free trial',
      'brand_line' => $set('brand_line', MKT_SETTING_DEFAULTS['brand_line']), 'contact_line' => $set('contact_line', MKT_SETTING_DEFAULTS['contact_line']),
      'audience' => '', 'tone' => '', 'name' => 'thesunny.in', 'colors' => ['#0B1B3F', '#1E6BFF', '#7C5CFF'], 'initials' => 'SK', 'logo_file_id' => null, 'lang' => $lang];
  }
  $name = mkt_oneline($set('brand_name'));
  $host = mkt_brand_host($set('website_url'));
  $desc = mkt_oneline($set('brand_desc'));
  $email = mkt_oneline($set('contact_email'));
  $c1 = $set('brand_color1', '#1F2937'); $c2 = $set('brand_color2', '#2563EB');
  if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $c1)) $c1 = '#1F2937';
  if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $c2)) $c2 = '#2563EB';
  $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
  $initials = '';
  foreach (array_slice($words, 0, 2) as $w) $initials .= mb_strtoupper(mb_substr($w, 0, 1));
  $cta = mkt_oneline($set('cta_text')) ?: 'a free demo';
  $logo = (int)$set('brand_logo');
  return ['intro' => $name, 'cta_target' => $host !== '' ? $host : $name, 'cta_text' => $cta, 'cta_fact' => $cta,
    'brand_line' => $name . ($desc !== '' ? ' - ' . mb_substr($desc, 0, 120) : ''),
    'contact_line' => $host . ($email !== '' ? ' | ' . $email : ''),
    'audience' => mkt_oneline($set('audience')), 'tone' => mkt_oneline($set('tone')), 'name' => $name,
    'colors' => [strtoupper($c1), strtoupper($c2), mkt_brand_mix($c1, $c2)], 'initials' => $initials, 'logo_file_id' => $logo > 0 ? $logo : null, 'lang' => $lang];
}

function mkt_brand_saved(): array {
  $o = [];
  foreach (MKT_BRAND_KEYS as $k) $o[$k] = (string)mkt_setting($k, '');
  if ($o['default_lang'] === '') $o['default_lang'] = 'en';
  return $o;
}

function mkt_brand_get(): array { return ['ok' => true, 'brand' => mkt_brand_saved(), 'resolved' => mkt_brand()]; }

// $only: member partial update, only these keys are validated and written (null = all keys, as for the owner).
function mkt_brand_save(array $in, ?array $only = null): array {
  $on = fn(string $k) => $only === null || in_array($k, $only, true);
  $bad = fn(string $m) => ['ok' => false, 'msg' => $m];
  $s = fn(string $k) => trim((string)($in[$k] ?? ''));
  $one = fn(string $k) => mkt_oneline($s($k));
  $v = ['brand_name' => $one('brand_name'), 'brand_desc' => $s('brand_desc'), 'audience' => $one('audience'), 'tone' => $one('tone'), 'cta_text' => $one('cta_text'),
    'contact_email' => $one('contact_email'), 'whatsapp' => $one('whatsapp'), 'brand_color1' => $one('brand_color1'), 'brand_color2' => $one('brand_color2'),
    'default_lang' => $one('default_lang') ?: 'en', 'brand_logo' => $one('brand_logo')];
  $len = fn(string $x) => mb_strlen($x);
  if ($on('brand_name') && ($len($v['brand_name']) < 2 || $len($v['brand_name']) > 80)) return $bad('Brand name must be 2 to 80 characters.');
  if ($on('brand_desc') && $len($v['brand_desc']) > 600) return $bad('Description is too long (600 characters max).');
  if ($on('audience') && $len($v['audience']) > 200) return $bad('Audience is too long (200 characters max).');
  if ($on('tone') && $len($v['tone']) > 80) return $bad('Tone is too long (80 characters max).');
  if ($on('cta_text') && ($len($v['cta_text']) < 2 || $len($v['cta_text']) > 80)) return $bad('Call-to-action text must be 2 to 80 characters.');
  if ($on('contact_email') && $v['contact_email'] !== '' && (!filter_var($v['contact_email'], FILTER_VALIDATE_EMAIL) || $len($v['contact_email']) > 120)) return $bad('Please enter a valid contact email.');
  if ($on('whatsapp') && $v['whatsapp'] !== '' && (!preg_match('/^[0-9+ ]+$/', $v['whatsapp']) || strlen($v['whatsapp']) > 20)) return $bad('Please enter a valid WhatsApp number.');
  foreach (['brand_color1', 'brand_color2'] as $k)
    if ($on($k) && $v[$k] !== '' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $v[$k])) return $bad('Colour must look like #1A2B3C.');
  if ($on('default_lang') && !in_array($v['default_lang'], ['en', 'hi', 'hinglish'], true)) return $bad('Please choose a language.');
  if (!$on('brand_logo')) {}
  elseif ($v['brand_logo'] !== '' && $v['brand_logo'] !== '0') {
    $row = ctype_digit($v['brand_logo']) ? mkt_row("SELECT id FROM mydata_files WHERE id = ? AND kind = 'image'", [(int)$v['brand_logo']]) : null;
    if (!$row) return $bad('Logo must be one of your My Data images.');
  } else $v['brand_logo'] = '';
  foreach ($v as $k => $val) if ($on($k)) mkt_setting_set($k, $val);
  return ['ok' => true];
}

function mkt_member_brand_get(array $g): array { return mkt_brand_get(); }
function mkt_member_brand_save(array $g): array {
  $r = mkt_brand_save(body(), array_values(array_intersect(MKT_BRAND_KEYS, array_keys(body()))));
  if (!$r['ok']) json_out($r, 422);
  return $r;
}
