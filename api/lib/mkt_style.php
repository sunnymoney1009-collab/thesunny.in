<?php
// Old-post style text for planning: fact masking and the STYLE block. Read-only over social_posts; lives in api/lib so the web/API
// process and the worker both load it (the worker's social_import.php writes social_posts). Never facts.

const SOCIAL_MASK = '▢';

/** Hashtags in a caption, unique, in order. */
function social_hashtags(string $s): array {
  if (!preg_match("//u", $s) || preg_match_all("/#[\p{L}\p{M}\p{N}_]+/u", $s, $m) === false) return [];
  return array_values(array_unique($m[0]));
}

/** True when a hashtag carries a digit or an offer word (substring, case-insensitive): such tags are masked whole. */
function social_tag_is_fact(string $tag): bool {
  return preg_match('/[\p{Nd}\p{No}]|off|discount|offer|free|sale|cashback|deal|bogo|price|rupee|छूट|ऑफ|ऑफ़|मुफ|मुफ़|फ्री|फ़्री|सेल|प्रतिशत|डिस्काउंट|कैशबैक|निःशुल्क/iu', $tag) === 1;
}

/** preg call that never fails open: a null/false result (backtrack or JIT limit, bad UTF-8) throws. */
function social_preg(string $re, string $to, string $s): string {
  $r = preg_replace($re, $to, $s);
  if (!is_string($r)) throw new RuntimeException('preg failed');
  return $r;
}

const SOCIAL_NUKTA = ["\u{0958}" => "\u{0915}\u{093C}", "\u{0959}" => "\u{0916}\u{093C}", "\u{095A}" => "\u{0917}\u{093C}", "\u{095B}" => "\u{091C}\u{093C}",
  "\u{095C}" => "\u{0921}\u{093C}", "\u{095D}" => "\u{0922}\u{093C}", "\u{095E}" => "\u{092B}\u{093C}", "\u{095F}" => "\u{092F}\u{093C}"];

/** Replaces numbers, prices, dates and offer words with ▢. Plain hashtags stay; a hashtag with a digit or offer word becomes ▢. Fails closed: any error gives ▢. */
function mkt_mask_facts(string $s): string {
  try { return social_mask_run($s); } catch (Throwable $e) { return SOCIAL_MASK; }
}

function social_mask_run(string $s): string {
  if (!preg_match('//u', $s)) $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8'); // scrub invalid UTF-8
  if (!preg_match('//u', $s)) return SOCIAL_MASK;
  if (function_exists('normalizer_normalize') && ($n = normalizer_normalize($s, Normalizer::FORM_KC)) !== false) $s = $n; // full-width, circled, superscript digits
  else $s = preg_replace_callback('/[\x{FF01}-\x{FF5E}]/u', fn($m) => mb_chr(mb_ord($m[0], 'UTF-8') - 0xFEE0, 'UTF-8'), $s) ?? throw new RuntimeException('preg failed'); // full-width Latin
  $s = strtr($s, SOCIAL_NUKTA); // precomposed nukta letters -> base + U+093C
  $s = social_preg('/[\x{FE0F}\x{20E3}]+/u', '', $s); // keycap residue
  $parts = preg_split('/(#[\p{L}\p{M}\p{N}_]+)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
  if ($parts === false) throw new RuntimeException('preg failed');
  $months = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec)[a-z]*';
  $d = '[\p{Nd}\p{No}]';
  $dc = '[\p{Nd}\p{No},.]';
  $letter = '[\p{L}\p{M}]';
  $money = '(?:₹|rs\.?|inr|rupees?)';
  $res = [
    "/(?<!$letter)$money\s*{$d}{$dc}*/iu" => SOCIAL_MASK,                          // ₹999, Rs. 1,999, INR 500
    "/(?<!$letter){$d}{1,2}(?:st|nd|rd|th)?\s*(?:of\s+)?$months(?:\s*,?\s*{$d}{2,4})?(?!$letter)/iu" => SOCIAL_MASK, // 31 Dec, 5th January 2027
    "/(?<!$letter)$months\s+{$d}{1,2}(?:st|nd|rd|th)?(?:\s*,?\s*{$d}{4})?(?!{$d})/iu" => SOCIAL_MASK,      // Dec 31
    "/{$d}{$dc}*\s*(?:%|percent|per\s*cent|प्रतिशत|k|lakhs?|lacs?|crores?|rupees?|rs\.?|inr|₹|\/-)?/iu" => SOCIAL_MASK, // any number plus its unit
    "/₹|(?<!$letter)(?:rs\.?|inr|rupees?)(?!$letter)/iu" => SOCIAL_MASK,
    "/(?<!$letter)(?:(?:off|sale|cashback|deals?|offers?|bogo)(?!$letter)|discount\w*|free\w*|half[ -]price|buy\s+\S+\s+get)/iu" => SOCIAL_MASK,
    "/(?<!$letter)(?:छूट|ऑफ\x{093C}?र|मुफ\x{093C}?्त|फ\x{093C}?्री|सेल|प्रतिशत|डिस्काउंट|कैशबैक|निःशुल्क)/u" => SOCIAL_MASK,
    '/\/-/u' => SOCIAL_MASK,
  ];
  foreach ($parts as $i => $seg) {
    if ($i % 2 === 1) { if (social_tag_is_fact($seg)) $parts[$i] = SOCIAL_MASK; continue; } // a hashtag
    foreach ($res as $re => $to) $seg = social_preg($re, $to, $seg);
    $parts[$i] = social_preg('/▢(?:[\s,.\-\/]*▢)+/u', SOCIAL_MASK, $seg);
  }
  return implode('', $parts);
}

/** One line of untrusted text: control characters out, whitespace folded. */
function social_clean_line(string $s): string {
  $s = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $s) ?? '';
  return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
}

/** Top posts per platform (last 365 days) as masked style examples, plus recent topics. Never facts. */
function social_style_block(int $n = 8): string {
  $db = mkt_db();
  $lines = [];
  foreach (['facebook', 'instagram', 'youtube'] as $pf) {
    $st = $db->prepare("SELECT caption, hashtags FROM social_posts WHERE platform = ? AND posted_at >= ? AND TRIM(COALESCE(caption, '')) <> '' ORDER BY score DESC, posted_at DESC LIMIT ?");
    $st->execute([$pf, now() - 365 * 86400, max(1, $n)]);
    foreach ($st->fetchAll() as $r) {
      $cap = mb_substr(mkt_mask_facts(social_clean_line((string)$r['caption'])), 0, 300);
      $tags = implode(' ', array_map(fn($t) => social_tag_is_fact($t) ? SOCIAL_MASK : $t, social_hashtags((string)$r['hashtags'])));
      $lines[] = "- [$pf] $cap" . ($tags !== '' ? "  $tags" : '');
    }
  }
  $st = $db->prepare("SELECT caption FROM social_posts WHERE posted_at >= ? AND TRIM(COALESCE(caption, '')) <> '' ORDER BY posted_at DESC LIMIT 10");
  $st->execute([now() - 30 * 86400]);
  $topics = [];
  foreach ($st->fetchAll() as $r) {
    $first = social_clean_line(explode("\n", trim((string)$r['caption']))[0]);
    $first = trim(mb_substr(mkt_mask_facts($first), 0, 80));
    if ($first !== '') $topics[] = $first;
  }
  if ($topics) $lines[] = 'RECENT TOPICS (do not repeat): ' . implode(' | ', $topics);
  return implode("\n", $lines);
}
