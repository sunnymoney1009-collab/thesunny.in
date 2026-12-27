<?php
// Marketing agent: owner mail -> brief -> campaign pieces; replies -> revision. Nothing is ever published.
// campaigns.current_version holds the version number n (not the id). Times via now(), IST.

const MKT_FORMATS = ['fb_post', 'ig_post', 'ig_carousel', 'ig_reel', 'ig_story', 'fb_reel', 'fb_story', 'yt_short', 'yt_video'];
const MKT_VIDEO_FORMATS = ['ig_reel', 'fb_reel', 'yt_short', 'yt_video'];
const MKT_LENGTHS = [15, 30, 60];
const MKT_MAX_PIECES = 20;
const MKT_MAX_VIDEOS = 6;
const MKT_LANGS = ['hi', 'en', 'hinglish'];
const MKT_PLATFORMS = ['fb' => 'facebook', 'ig' => 'instagram', 'yt' => 'youtube'];

// ---------- schemas (strict: every property required, no extra keys) ----------

function mkt_obj(array $props): array {
  return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
}
function mkt_str(): array { return ['type' => 'string']; }
function mkt_piece_props(): array {
  $slide = mkt_obj(['headline' => mkt_str(), 'subline' => mkt_str()]);
  $scene = mkt_obj(['visual' => mkt_str(), 'text' => mkt_str(), 'voiceover' => mkt_str()]);
  return [
    'hook' => mkt_str(), 'caption' => mkt_str(), 'hashtags' => ['type' => 'array', 'items' => mkt_str()], 'cta' => mkt_str(),
    'slot_at' => ['type' => 'string', 'description' => 'ISO 8601 date-time in IST (Asia/Kolkata)'],
    'visual' => mkt_obj(['headline' => mkt_str(), 'subline' => mkt_str(), 'bg_prompt' => mkt_str(), 'screenshot' => mkt_str(),
      'slides' => ['type' => 'array', 'items' => $slide]]),
    'script' => mkt_obj(['length_s' => ['type' => 'integer', 'enum' => [0, 15, 30, 60]], 'scenes' => ['type' => 'array', 'items' => $scene]]),
  ];
}
function brief_schema(): array {
  return mkt_obj([
    'needs_clarification' => ['type' => 'boolean'], 'question' => mkt_str(),
    'name' => mkt_str(), 'objective' => mkt_str(), 'product' => mkt_str(), 'audience' => mkt_str(),
    'platforms' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(MKT_PLATFORMS)]],
    'formats' => ['type' => 'array', 'items' => mkt_obj(['format' => ['type' => 'string', 'enum' => MKT_FORMATS], 'count' => ['type' => 'integer']])],
    'duration_days' => ['type' => 'integer'], 'language' => ['type' => 'string', 'enum' => MKT_LANGS],
    'offer' => mkt_str(), 'deadline' => mkt_str(),
  ]);
}
function campaign_schema(): array {
  $piece = mkt_obj(['format' => ['type' => 'string', 'enum' => MKT_FORMATS]] + mkt_piece_props());
  return mkt_obj(['pieces' => ['type' => 'array', 'items' => $piece]]);
}
function revision_schema(): array {
  $change = mkt_obj(['index' => ['type' => 'integer']] + mkt_piece_props());
  return mkt_obj(['summary' => mkt_str(), 'changes' => ['type' => 'array', 'items' => $change]]);
}
function reply_intent_schema(): array {
  return mkt_obj(['intent' => ['type' => 'string', 'enum' => ['change', 'approve', 'reject', 'other']], 'note' => mkt_str()]);
}

// ---------- prompts ----------

function mkt_system_prompt(): string {
  $brand = (string)mkt_setting('brand_line', 'thesunny.in - business software by Sunny Kumar');
  $contact = (string)mkt_setting('contact_line', 'thesunny.in');
  return <<<TXT
You are the Sunny AI Marketing Agent for thesunny.in, the software of Sunny Kumar.
Brand line: $brand
Contact line: $contact

Rules (always):
1. Facts come only from the KNOWLEDGE block in the user message: product names, features, plans and prices. If a fact is not in KNOWLEDGE, leave it out.
2. Never invent prices, offers, discounts, specs, numbers, clients, testimonials, reviews, awards or certificates.
3. Mention an offer only if the owner's mail states it, and then copy it word for word.
4. Write in the brief's language: hi = Hindi in Devanagari script, en = English, hinglish = Hindi in Latin letters mixed with English.
5. Write each platform differently: Facebook longer and explanatory, Instagram short with a strong hook and hashtags, YouTube with a spoken script and a clear title. Never copy one caption to another platform.
6. Every piece has a call to action to thesunny.in and the 90-day free trial.
7. Never repeat or closely paraphrase a caption listed under DO NOT REPEAT.
8. Image prompts (bg_prompt) describe a background only: no text, letters, logos, people's faces or software UI.
9. Only use allowed formats and stay inside the limits given.
Answer only with JSON that matches the schema.
TXT;
}

function mkt_ist(int $ts): string {
  return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d\TH:i:sP');
}

function mkt_recent_captions(?int $exclude_campaign = null): array {
  $st = mkt_db()->prepare("SELECT DISTINCT p.caption FROM pieces p JOIN versions v ON v.id = p.version_id
    WHERE p.created_at >= ? AND p.caption <> '' AND v.campaign_id IS NOT ? ORDER BY p.id DESC LIMIT 60");
  $st->execute([now() - 30 * 86400, $exclude_campaign]);
  return $st->fetchAll(PDO::FETCH_COLUMN);
}

// KNOWLEDGE, DO NOT REPEAT and the format rules; shared by the brief, campaign and revision prompts.
function mkt_context(string $search, ?int $exclude_campaign = null): string {
  $kb = kb_search($search, 8);
  $k = '';
  foreach ($kb as $i => $r) $k .= '[' . ($i + 1) . '] ' . $r['title'] . ' - ' . $r['url'] . "\n" . $r['snippet'] . "\n\n";
  if ($k === '') $k = "(no matching pages: do not state any product facts beyond the brand line)\n";
  $vis = '';
  foreach (mkt_db()->query("SELECT title, images_json FROM kb_pages WHERE source = 'app' AND images_json NOT IN ('', '[]') ORDER BY title")->fetchAll() as $r)
    foreach ((array)json_decode((string)$r['images_json'], true) as $u)
      if (is_string($u) && str_starts_with($u, KB_ORIGIN) && substr_count($vis, "\n") < 40) $vis .= "VISUALS: $u — {$r['title']}\n";
  if ($vis === '') $vis = "(no product images: use screenshot '')\n";
  $caps = mkt_recent_captions($exclude_campaign);
  $d = $caps ? implode("\n", array_map(fn($c) => '- ' . str_replace("\n", ' ', mb_substr($c, 0, 300)), $caps)) : '(none)';
  $formats = implode(', ', MKT_FORMATS);
  $videos = implode(', ', MKT_VIDEO_FORMATS);
  $max = MKT_MAX_PIECES; $maxv = MKT_MAX_VIDEOS;
  return <<<TXT
KNOWLEDGE (the only source of facts):
$k
PRODUCT IMAGES (real logos and screenshots; visual.screenshot must be one of these URLs exactly, or ''):
$vis
DO NOT REPEAT (the agent's own captions from the last 30 days):
$d

FORMATS (exact strings, nothing else): $formats
- fb_post, ig_post: image 1080x1080
- ig_carousel: 3 to 10 slides of 1080x1350 (visual.slides)
- ig_story, fb_story: image 1080x1920
- ig_reel, fb_reel, yt_short: video 1080x1920
- yt_video: video 1920x1080 with a 1280x720 thumbnail
Video formats ($videos): script.length_s is 15, 30 or 60 seconds, with 3 to 8 scenes (on-screen text and a voiceover line each). Other formats: script.length_s 0 and no scenes.
LIMITS: at most $max pieces and at most $maxv videos per campaign.
TXT;
}

// ---------- normalising AI output ----------

function mkt_snap_length(int $s): int {
  $best = MKT_LENGTHS[0];
  foreach (MKT_LENGTHS as $l) if (abs($s - $l) < abs($s - $best)) $best = $l;
  return $best;
}
function mkt_parse_slot($s): ?int {
  $s = trim((string)$s);
  if ($s === '') return null;
  try { return (new DateTimeImmutable($s, new DateTimeZone('Asia/Kolkata')))->getTimestamp(); } catch (Exception $e) { return null; }
}
function mkt_hashtags($h): string {
  $list = is_array($h) ? $h : preg_split('/[\s,]+/u', (string)$h);
  $out = [];
  foreach ($list as $t) {
    $t = preg_replace('/[\s#,]+/u', '', (string)$t);
    if ($t !== '' && !in_array('#' . $t, $out, true)) $out[] = '#' . mb_substr($t, 0, 60);
  }
  return implode(' ', array_slice($out, 0, 30));
}
function mkt_clip($s, int $n): string { return mb_substr(trim((string)$s), 0, $n); }

// AI piece -> pieces row fields. $base (a pieces row) fills anything the AI left out.
function mkt_norm_piece(string $format, array $p, ?array $base = null): array {
  $bv = $base ? (json_decode($base['visual_json'], true) ?: []) : [];
  $bs = $base ? (json_decode($base['script_json'], true) ?: []) : [];
  $v = is_array($p['visual'] ?? null) ? $p['visual'] + $bv : $bv;
  $shot = (string)($v['screenshot'] ?? '');
  $visual = ['headline' => mkt_clip($v['headline'] ?? '', 160), 'subline' => mkt_clip($v['subline'] ?? '', 240),
    'bg_prompt' => mkt_clip($v['bg_prompt'] ?? '', 600), 'screenshot' => kb_image_url($shot), 'slides' => []];
  if ($format === 'ig_carousel') foreach (array_slice((array)($v['slides'] ?? []), 0, 10) as $sl)
    if (is_array($sl)) $visual['slides'][] = ['headline' => mkt_clip($sl['headline'] ?? '', 160), 'subline' => mkt_clip($sl['subline'] ?? '', 240)];
  $script = new stdClass();
  if (in_array($format, MKT_VIDEO_FORMATS, true)) {
    $s = is_array($p['script'] ?? null) ? $p['script'] + $bs : $bs;
    $scenes = [];
    foreach (array_slice((array)($s['scenes'] ?? []), 0, 8) as $sc)
      if (is_array($sc)) $scenes[] = ['visual' => mkt_clip($sc['visual'] ?? '', 400), 'text' => mkt_clip($sc['text'] ?? '', 200), 'voiceover' => mkt_clip($sc['voiceover'] ?? '', 400)];
    $script = ['length_s' => mkt_snap_length((int)($s['length_s'] ?? 0) ?: 30), 'scenes' => $scenes];
  }
  $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
  return [
    'platform' => MKT_PLATFORMS[substr($format, 0, 2)], 'format' => $format,
    'hook' => mkt_clip($p['hook'] ?? ($base['hook'] ?? ''), 200), 'caption' => mkt_clip($p['caption'] ?? ($base['caption'] ?? ''), 2200),
    'hashtags' => array_key_exists('hashtags', $p) ? mkt_hashtags($p['hashtags']) : (string)($base['hashtags'] ?? ''),
    'cta' => mkt_clip($p['cta'] ?? ($base['cta'] ?? ''), 200),
    'slot_at' => array_key_exists('slot_at', $p) ? mkt_parse_slot($p['slot_at']) : ($base['slot_at'] ?? null),
    'visual_json' => json_encode($visual, $j), 'script_json' => json_encode($script, $j),
  ];
}

function mkt_piece_insert(int $version_id, array $f, int $touched, string $files, string $status, int $created): int {
  mkt_db()->prepare('INSERT INTO pieces (version_id, platform, format, hook, caption, hashtags, cta, slot_at, visual_json, script_json, files_json, status, touched, created_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$version_id, $f['platform'], $f['format'], $f['hook'], $f['caption'], $f['hashtags'], $f['cta'], $f['slot_at'], $f['visual_json'], $f['script_json'], $files, $status, $touched, $created]);
  return (int)mkt_db()->lastInsertId();
}

function mkt_tx(callable $fn) {
  $db = mkt_db();
  $db->beginTransaction();
  try { $r = $fn(); $db->commit(); return $r; } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

function mkt_row(string $sql, array $args): ?array {
  $st = mkt_db()->prepare($sql); $st->execute($args);
  $r = $st->fetch();
  return $r ?: null;
}

// ---------- brief ----------

function make_brief(int $mail_id): ?int {
  $mail = mkt_row('SELECT * FROM mails WHERE id = ?', [$mail_id]);
  if (!$mail) throw new RuntimeException("mail $mail_id not found");
  if ($mail['campaign_id']) { // retried job: the campaign already exists
    $v = mkt_row('SELECT id FROM versions WHERE campaign_id = ? ORDER BY n LIMIT 1', [(int)$mail['campaign_id']]);
    if ($v) return (int)$v['id'];
  }
  $text = (string)$mail['text'];
  $def = (string)mkt_setting('default_lang', 'en');
  if (!in_array($def, MKT_LANGS, true)) $def = 'en';
  $prompt = "TASK: Turn the owner's mail into a campaign brief.\n"
    . "- If the mail is too vague to plan (no product or service, or no goal), set needs_clarification true and ask ONE short question in `question`. Otherwise needs_clarification false and question ''.\n"
    . "- language: the language the mail asks for; else hi if the mail is mainly in Devanagari, hinglish if Hindi in Latin letters, else $def (the default language).\n"
    . "- offer: only an offer the mail states, word for word; else ''. deadline: ISO date or ''.\n"
    . "- formats: how many pieces of each allowed format; platforms: facebook, instagram, youtube.\n\n"
    . 'OWNER MAIL (subject: ' . $mail['subject'] . "):\n<<<\n$text\n>>>\n\n" . mkt_context($mail['subject'] . ' ' . $text);
  $b = ai_json('brief', mkt_system_prompt(), $prompt, brief_schema());

  if (!empty($b['needs_clarification'])) {
    $q = trim((string)($b['question'] ?? '')) ?: 'Which product or service should this campaign promote, and what is its goal?';
    send_notice('Question about your campaign mail: ' . mkt_clip($mail['subject'], 120),
      "Before I make this campaign I need one detail:\n\n$q\n\nPlease send the command again with this detail added.\n\nYour mail:\n" . mkt_clip($text, 1500));
    mkt_db()->prepare("UPDATE mails SET status = 'clarify' WHERE id = ?")->execute([$mail_id]);
    return null;
  }

  $lang = in_array($b['language'] ?? '', MKT_LANGS, true) ? $b['language'] : (preg_match('/\p{Devanagari}/u', $text) ? 'hi' : $def);
  $b['language'] = $lang;
  $platforms = array_values(array_intersect(array_values(MKT_PLATFORMS), (array)($b['platforms'] ?? [])));
  $name = mkt_clip($b['name'] ?? '', 120) ?: (mkt_clip($b['objective'] ?? '', 80) ?: (mkt_clip($mail['subject'], 80) ?: 'Campaign'));
  return mkt_tx(function () use ($b, $lang, $platforms, $name, $mail_id) {
    $db = mkt_db();
    $db->prepare("INSERT INTO campaigns (name, objective, audience, platforms, language, status, current_version, created_at, media_key) VALUES (?,?,?,?,?,'draft',1,?,?)")
      ->execute([$name, mkt_clip($b['objective'] ?? '', 500), mkt_clip($b['audience'] ?? '', 500), implode(',', $platforms), $lang, now(), bin2hex(random_bytes(16))]);
    $cid = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO versions (campaign_id, n, brief_json, status) VALUES (?, 1, ?, 'generating')")
      ->execute([$cid, json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $vid = (int)$db->lastInsertId();
    $db->prepare("UPDATE mails SET campaign_id = ?, status = 'briefed' WHERE id = ?")->execute([$cid, $mail_id]);
    mkt_event('brief', "Brief for \"$name\" ($lang)", $cid);
    return $vid;
  });
}

// ---------- campaign plan ----------

function mkt_version_ctx(int $version_id): array {
  $v = mkt_row('SELECT * FROM versions WHERE id = ?', [$version_id]);
  if (!$v) throw new RuntimeException("version $version_id not found");
  $c = mkt_row('SELECT * FROM campaigns WHERE id = ?', [(int)$v['campaign_id']]);
  $m = mkt_row("SELECT subject, text FROM mails WHERE campaign_id = ? AND kind = 'command' ORDER BY id LIMIT 1", [(int)$v['campaign_id']]) ?? ['subject' => '', 'text' => ''];
  return [$v, $c, $m];
}

// Cost of planning and rendering a brief: one campaign call, a background per piece (two for yt_video), a voice per video.
function mkt_brief_estimate(array $b): float {
  $n = 0; $v = 0; $yt = 0;
  foreach ((array)($b['formats'] ?? []) as $f) {
    if (!is_array($f) || !in_array($fmt = (string)($f['format'] ?? ''), MKT_FORMATS, true)) continue;
    $k = max(0, min(MKT_MAX_PIECES, (int)($f['count'] ?? 0)));
    $n += $k;
    if (in_array($fmt, MKT_VIDEO_FORMATS, true)) $v += $k;
    if ($fmt === 'yt_video') $yt += $k;
  }
  $n = max(1, min($n, MKT_MAX_PIECES)); $v = min($v, MKT_MAX_VIDEOS, $n);
  return ai_estimate(1, $n + min($yt, $v), $v);
}

function plan_campaign(int $version_id): int {
  [$v, $c, $m] = mkt_version_ctx($version_id);
  $cid = (int)$c['id'];
  $have = (int)mkt_row('SELECT COUNT(*) AS n FROM pieces WHERE version_id = ?', [$version_id])['n'];
  if ($have > 0) return $have; // retried job: pieces and their render jobs were committed together
  // spec §11: estimate before starting; a campaign that cannot be finished is not started (the owner always gets a reply)
  $est = mkt_brief_estimate(json_decode((string)$v['brief_json'], true) ?: []);
  $left = budget_left_usd();
  if ($left < $est) {
    mkt_db()->prepare("UPDATE versions SET status = 'failed' WHERE id = ?")->execute([$version_id]);
    mkt_event('budget_stop', sprintf('Not planned: needs about %.2f USD, %.2f USD left this month', $est, max(0, $left)), $cid);
    send_notice('AI Marketing Agent – monthly AI budget too low: ' . mkt_clip($c['name'], 100),
      sprintf("The campaign \"%s\" needs about %.2f USD of AI calls, but only %.2f USD of this month's AI budget (Rs %s) is left, so it was not made.\n\n"
        . "Raise the monthly budget in the marketing dashboard settings and send the command again, or ask for fewer pieces.",
        $c['name'], $est, max(0, $left), mkt_setting('budget_inr_month', '3000')), $cid);
    return 0;
  }
  $today = mkt_ist(now());
  $prompt = "TASK: Write the campaign pieces for this brief, each written for its own platform.\n"
    . "- Follow the brief's counts per format, inside the LIMITS. Write in language: {$c['language']}.\n"
    . "- slot_at: a suggested posting date-time in IST (ISO 8601), from $today within the campaign's duration or deadline.\n"
    . "- hashtags: words without spaces. cta: to thesunny.in and the 90-day free trial.\n"
    . "- visual: headline and subline for the poster; bg_prompt for an AI background (no text); screenshot: one URL from PRODUCT IMAGES (VISUALS lines) that fits the piece, or ''.\n\n"
    . "BRIEF:\n" . $v['brief_json'] . "\n\nOWNER MAIL:\n<<<\n" . $m['text'] . "\n>>>\n\n" . mkt_context($m['subject'] . ' ' . $m['text']);
  $out = ai_json('campaign', mkt_system_prompt(), $prompt, campaign_schema(), $cid);

  $keep = []; $videos = 0; $overV = 0; $overN = 0;
  foreach ((array)($out['pieces'] ?? []) as $p) {
    if (!is_array($p)) continue;
    $f = (string)($p['format'] ?? '');
    if (!in_array($f, MKT_FORMATS, true)) { mkt_event('plan_dropped', 'Dropped a piece with unknown format "' . mkt_clip($f, 40) . '"', $cid); continue; }
    $isV = in_array($f, MKT_VIDEO_FORMATS, true);
    if ($isV && $videos >= MKT_MAX_VIDEOS) { $overV++; continue; }
    if (count($keep) >= MKT_MAX_PIECES) { $overN++; continue; }
    if ($isV) $videos++;
    $keep[] = mkt_norm_piece($f, $p);
  }
  if ($overV || $overN) mkt_event('plan_capped', "Dropped $overV videos over the limit of " . MKT_MAX_VIDEOS . " and $overN pieces over the limit of " . MKT_MAX_PIECES, $cid);
  if (!$keep) {
    mkt_db()->prepare("UPDATE versions SET status = 'failed' WHERE id = ?")->execute([$version_id]);
    send_notice('Campaign could not be planned: ' . $c['name'], "The AI returned no usable pieces for \"{$c['name']}\". Please send the command again with the formats you want.", $cid);
    return 0;
  }
  return mkt_tx(function () use ($keep, $version_id, $cid) {
    foreach ($keep as $f) job_add('render_piece', ['piece_id' => mkt_piece_insert($version_id, $f, 1, '[]', 'new', now())]);
    mkt_db()->prepare("UPDATE versions SET status = 'rendering' WHERE id = ?")->execute([$version_id]);
    mkt_event('planned', count($keep) . ' pieces planned', $cid);
    return count($keep);
  });
}

function version_ready(int $version_id): bool {
  $r = mkt_row("SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN files_json NOT IN ('', '[]', '{}') THEN 1 ELSE 0 END), 0) AS done FROM pieces WHERE version_id = ?", [$version_id]);
  return (int)$r['total'] > 0 && (int)$r['total'] === (int)$r['done'];
}

// ---------- replies ----------

function mkt_decided(array $c, array $v): bool {
  return in_array($c['status'], ['approved', 'rejected'], true) || in_array($v['status'], ['approved', 'rejected'], true) || !empty($v['decision']);
}

// revise() may build on a base whose only decision is "changes" (REQUEST CHANGES button / dashboard regenerate).
function mkt_revisable(array $c, array $v): bool {
  if (in_array($c['status'], ['approved', 'rejected'], true) || in_array($v['status'], ['approved', 'rejected'], true)) return false;
  return empty($v['decision']) || $v['decision'] === 'changes';
}

function handle_reply(int $mail_id, int $version_id): string {
  $mail = mkt_row('SELECT * FROM mails WHERE id = ?', [$mail_id]);
  if (!$mail) throw new RuntimeException("mail $mail_id not found");
  $v = mkt_row('SELECT * FROM versions WHERE id = ?', [$version_id]);
  if (!$v) throw new RuntimeException("version $version_id not found");
  $c = mkt_row('SELECT * FROM campaigns WHERE id = ?', [(int)$v['campaign_id']]);
  $cid = (int)$c['id'];
  $setMail = fn(string $s) => mkt_db()->prepare('UPDATE mails SET status = ?, campaign_id = ? WHERE id = ?')->execute([$s, $cid, $mail_id]);
  $tag = "{$c['name']} v{$v['n']}";

  $latest = (int)mkt_row('SELECT MAX(n) AS n FROM versions WHERE campaign_id = ?', [$cid])['n'];
  if (mkt_decided($c, $v) || $latest > (int)$v['n']) {
    $why = mkt_decided($c, $v) ? "This campaign was already decided (" . ($v['decision'] ?: $c['status']) . "). Your reply changed nothing."
      : "This was replaced by v$latest. Your reply changed nothing; please reply to the v$latest approval mail instead.";
    send_notice("Reply not used - $tag", $why, $cid);
    $setMail('stale');
    return 'stale';
  }

  $text = trim((string)$mail['text']);
  $intent = 'other';
  if (mb_strlen($text) >= 3) {
    $sys = "You classify the owner's reply to a marketing approval mail. It may be in English, Hindi or Hinglish.\n"
      . "approve: it only agrees (ok, yes, approved, looks good, go ahead, theek hai, sahi hai, haan).\n"
      . "reject: it only refuses (no, cancel, drop it, mat karo).\n"
      . "change: it asks for any change, even when it also says ok.\nother: anything else.\n"
      . 'note: the requested change in one line, or empty. Answer only with JSON that matches the schema.';
    $r = ai_json('reply_intent', $sys, "REPLY:\n<<<\n$text\n>>>", reply_intent_schema(), $cid);
    $intent = in_array($r['intent'] ?? '', ['change', 'approve', 'reject', 'other'], true) ? $r['intent'] : 'other';
  }
  if ($intent === 'change' || ($intent === 'other' && mb_strlen($text) >= 3)) {
    job_add('revise', ['version_id' => $version_id, 'note' => $text]);
    mkt_event('reply_change', "Change request for $tag", $cid);
    $setMail('revise');
    return 'revise';
  }
  send_notice("Please use the buttons - $tag",
    "Please press APPROVE / REJECT in the approval mail or on the dashboard — replies cannot approve.\n\nNothing has changed. To ask for changes, reply with what should change.", $cid);
  mkt_event('reply_hint', "Approval hint sent ($intent) for $tag", $cid);
  $setMail('hint');
  return 'approval_hint';
}

// ---------- revision ----------

function revise(int $version_id, string $note): int {
  $given = mkt_row('SELECT * FROM versions WHERE id = ?', [$version_id]);
  if (!$given) throw new RuntimeException("version $version_id not found");
  $cid = (int)$given['campaign_id'];
  $base = mkt_row('SELECT * FROM versions WHERE campaign_id = ? ORDER BY n DESC LIMIT 1', [$cid]);
  if ((int)$base['id'] !== $version_id) mkt_event('revise_rebased', "Change for v{$given['n']} applied on top of v{$base['n']}", $cid);
  [, $c, $m] = mkt_version_ctx((int)$base['id']);
  if (!mkt_revisable($c, $base)) {
    send_notice('Change not made - ' . $c['name'], "This campaign was already decided ({$c['status']}). Nothing was changed.", $cid);
    return (int)$base['id'];
  }
  $st = mkt_db()->prepare('SELECT * FROM pieces WHERE version_id = ? ORDER BY slot_at, id'); $st->execute([(int)$base['id']]);
  $pieces = $st->fetchAll();

  $list = [];
  foreach ($pieces as $i => $p) $list[] = ['index' => $i, 'format' => $p['format'], 'hook' => $p['hook'], 'caption' => $p['caption'], 'hashtags' => $p['hashtags'],
    'cta' => $p['cta'], 'slot_at' => $p['slot_at'] ? mkt_ist((int)$p['slot_at']) : '', 'visual' => json_decode($p['visual_json'], true), 'script' => json_decode($p['script_json'], true)];
  $prompt = "TASK: The owner asked for changes to version {$base['n']} of this campaign.\n"
    . "- Change only the pieces the request is about. Return in `changes` only those pieces, by index, with all their fields as they should be now.\n"
    . "- summary: one line saying what changed. Keep the language: {$c['language']}. Format stays the same.\n\n"
    . "CHANGE REQUEST:\n<<<\n$note\n>>>\n\nBRIEF:\n{$base['brief_json']}\n\nCURRENT PIECES:\n"
    . json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n\n"
    . "ORIGINAL OWNER MAIL:\n<<<\n{$m['text']}\n>>>\n\n" . mkt_context($note . ' ' . $m['text'], $cid);
  $out = ai_json('revision', mkt_system_prompt(), $prompt, revision_schema(), $cid);
  $changes = [];
  foreach ((array)($out['changes'] ?? []) as $ch)
    if (is_array($ch) && isset($ch['index']) && is_int($ch['index']) && isset($pieces[$ch['index']])) $changes[$ch['index']] = $ch;
  $summary = mkt_clip($out['summary'] ?? '', 500);

  return mkt_tx(function () use ($base, $pieces, $changes, $note, $summary, $cid) {
    $db = mkt_db(); $n = (int)$base['n'] + 1;
    $db->prepare("INSERT INTO versions (campaign_id, n, brief_json, status, note, summary) VALUES (?,?,?,'rendering',?,?)")
      ->execute([$cid, $n, $base['brief_json'], mkt_clip($note, 2000), $summary]);
    $vid = (int)$db->lastInsertId();
    $render = [];
    foreach ($pieces as $i => $p) {
      if (isset($changes[$i])) $render[] = mkt_piece_insert($vid, mkt_norm_piece($p['format'], $changes[$i], $p), 1, '[]', 'new', now());
      // a base piece not rendered yet (its render job belongs to the base version) is rendered again for this version
      elseif (in_array(trim((string)$p['files_json']), ['', '[]', '{}'], true)) $render[] = mkt_piece_insert($vid, $p, 1, '[]', 'new', (int)$p['created_at']);
      else mkt_piece_insert($vid, $p, 0, $p['files_json'], $p['status'], (int)$p['created_at']);
    }
    foreach ($render as $pid) job_add('render_piece', ['piece_id' => $pid]);
    if (version_ready($vid)) job_add('send_approval', ['version_id' => $vid]);
    $db->prepare("UPDATE versions SET status = 'replaced' WHERE id = ?")->execute([(int)$base['id']]);
    $db->prepare('UPDATE campaigns SET current_version = ? WHERE id = ?')->execute([$n, $cid]);
    mkt_event('revised', "v$n: " . count($changes) . ' pieces changed, ' . count($render) . ' to render' . ($summary !== '' ? " - $summary" : ''), $cid);
    return $vid;
  });
}
