<?php
// Brief, campaign plan, revision and reply handling (Task 6). AI is faked per task name.

function plan_fake(array $byTask, ?array &$calls = null): void {
  $calls = [];
  $GLOBALS['MKT_AI_FAKE'] = function (string $kind, array $args) use ($byTask, &$calls) {
    $calls[] = $args;
    $d = $byTask[$args['task']] ?? null;
    if ($d === null) throw new RuntimeException('unexpected AI task ' . $args['task']);
    return ['data' => is_callable($d) ? $d($args) : $d, 'provider' => 'fake', 'model' => 'fake', 'in' => 0, 'out' => 0, 'usd' => 0.0];
  };
}
function plan_setup(): void {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-05 10:00:00 Asia/Kolkata');
  $GLOBALS['TS_MAIL_FAKE'] = [];
  mkt_setting_set('owner_emails', 'owner@example.com, second@example.com');
}
function plan_mail(string $text, string $kind = 'command', ?int $version_id = null): int {
  static $n = 0; $n++;
  mkt_db()->prepare("INSERT INTO mails (message_id, from_addr, subject, received, status, kind, text, version_id) VALUES (?,?,?,?,'new',?,?,?)")
    ->execute(["<plan$n@x>", 'owner@example.com', 'Campaign', now(), $kind, $text, $version_id]);
  return (int)mkt_db()->lastInsertId();
}
function plan_brief(array $o = []): array {
  return $o + ['needs_clarification' => false, 'question' => '', 'name' => 'GST Bill Diwali', 'objective' => 'More trial signups for GST Bill',
    'product' => 'GST Bill', 'audience' => 'Small shop owners', 'platforms' => ['facebook', 'instagram'],
    'formats' => [['format' => 'ig_post', 'count' => 2]], 'duration_days' => 7, 'language' => 'en', 'offer' => '', 'deadline' => ''];
}
function plan_piece(string $format, array $o = []): array {
  static $n = 0; $n++;
  return $o + ['format' => $format, 'hook' => "Hook $n", 'caption' => "Caption $n", 'hashtags' => ['gst', '#billing'], 'cta' => 'Start your 90-day free trial at thesunny.in',
    'slot_at' => '2027-01-07T19:30:00', 'visual' => ['headline' => "Head $n", 'subline' => 'Sub', 'bg_prompt' => 'abstract blue', 'screenshot' => '', 'slides' => []],
    'script' => ['length_s' => 0, 'scenes' => []]];
}
function plan_jobs(string $kind): array {
  $st = mkt_db()->prepare('SELECT payload_json FROM jobs WHERE kind = ? ORDER BY id'); $st->execute([$kind]);
  return array_map(fn($j) => json_decode($j, true), $st->fetchAll(PDO::FETCH_COLUMN));
}
// make_brief + plan_campaign with the given pieces; returns the version id.
function plan_make(array $pieces, array $brief = []): int {
  plan_fake(['brief' => plan_brief($brief), 'campaign' => ['pieces' => $pieces]]);
  $vid = make_brief(plan_mail('Make a GST Bill campaign for Diwali on Instagram and Facebook'));
  plan_campaign($vid);
  return $vid;
}

function test_plan_brief_creates_campaign_v1_with_language_hi() {
  plan_setup();
  try {
    plan_fake(['brief' => plan_brief(['language' => 'hi', 'name' => 'दिवाली ऑफर'])], $calls);
    $mid = plan_mail('दिवाली के लिए GST Bill का प्रचार बनाओ');
    $vid = make_brief($mid);
    assert_true(is_int($vid) && $vid > 0, 'version id');
    $v = mkt_db()->query("SELECT * FROM versions WHERE id = $vid")->fetch();
    assert_eq(1, (int)$v['n']); assert_eq('generating', $v['status']);
    assert_eq('hi', json_decode($v['brief_json'], true)['language']);
    $c = mkt_db()->query('SELECT * FROM campaigns WHERE id = ' . (int)$v['campaign_id'])->fetch();
    assert_eq('hi', $c['language']); assert_eq('draft', $c['status']); assert_eq('दिवाली ऑफर', $c['name']);
    assert_eq(1, (int)$c['current_version']);
    assert_true((bool)preg_match('/^[0-9a-f]{32}$/', (string)$c['media_key']), 'media_key');
    assert_eq((int)$c['id'], (int)mkt_db()->query("SELECT campaign_id FROM mails WHERE id = $mid")->fetchColumn());
    assert_eq('brief', $calls[0]['task']);
    assert_true(str_contains($calls[0]['prompt'], 'दिवाली के लिए GST Bill'), 'mail text in prompt');
    assert_eq(false, $calls[0]['schema']['additionalProperties']);
    // a retried job does not create a second campaign
    assert_eq($vid, make_brief($mid));
    assert_eq(1, (int)mkt_db()->query('SELECT COUNT(*) FROM campaigns')->fetchColumn());
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_vague_mail_sends_clarification_no_campaign() {
  plan_setup();
  try {
    plan_fake(['brief' => plan_brief(['needs_clarification' => true, 'question' => 'Which product should the campaign promote?'])]);
    assert_eq(null, make_brief(plan_mail('do some marketing')));
    assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM campaigns')->fetchColumn());
    assert_eq(0, (int)mkt_db()->query('SELECT COUNT(*) FROM versions')->fetchColumn());
    $sent = $GLOBALS['TS_MAIL_FAKE'];
    assert_eq(['owner@example.com', 'second@example.com'], array_column($sent, 0));
    assert_true(str_contains($sent[0][2], 'Which product should the campaign promote?'), 'question in mail');
    assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'notice'")->fetchColumn());
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_caps_20_pieces_6_videos_and_snaps_length() {
  plan_setup();
  try {
    $pieces = [];
    for ($i = 0; $i < 8; $i++) $pieces[] = plan_piece('ig_reel', ['script' => ['length_s' => 25, 'scenes' => [['visual' => 'v', 'text' => 't', 'voiceover' => 'vo']]]]);
    for ($i = 0; $i < 20; $i++) $pieces[] = plan_piece($i % 2 ? 'fb_post' : 'ig_carousel');
    $vid = plan_make($pieces);
    $rows = mkt_db()->query("SELECT * FROM pieces WHERE version_id = $vid ORDER BY id")->fetchAll();
    assert_eq(20, count($rows));
    $videos = array_values(array_filter($rows, fn($r) => $r['format'] === 'ig_reel'));
    assert_eq(6, count($videos));
    assert_eq(30, json_decode($videos[0]['script_json'], true)['length_s']);
    assert_eq('instagram', $rows[0]['platform']);
    assert_eq(1, (int)$rows[0]['touched']); assert_eq('[]', $rows[0]['files_json']);
    assert_eq('#gst #billing', $rows[0]['hashtags']);
    assert_eq(strtotime('2027-01-07 19:30:00 Asia/Kolkata'), (int)$rows[0]['slot_at']);
    assert_eq(20, count(plan_jobs('render_piece')));
    assert_eq((int)$rows[0]['id'], plan_jobs('render_piece')[0]['piece_id']);
    assert_eq('rendering', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
    assert_true((int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'plan_capped'")->fetchColumn() >= 1, 'cap event');
    // snapping
    assert_eq(15, mkt_snap_length(5)); assert_eq(15, mkt_snap_length(22)); assert_eq(30, mkt_snap_length(23));
    assert_eq(60, mkt_snap_length(46)); assert_eq(60, mkt_snap_length(300));
    assert_eq(false, version_ready($vid));
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_unknown_format_dropped() {
  plan_setup();
  try {
    $vid = plan_make([plan_piece('tiktok_video'), plan_piece('ig_story'), plan_piece('linkedin_post'), plan_piece('yt_video', ['script' => ['length_s' => 60, 'scenes' => []]])]);
    $fmts = mkt_db()->query("SELECT format FROM pieces WHERE version_id = $vid ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    assert_eq(['ig_story', 'yt_video'], $fmts);
    assert_eq(2, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind = 'plan_dropped'")->fetchColumn());
    assert_eq(2, count(plan_jobs('render_piece')));
    assert_eq(MKT_FORMATS, ['fb_post', 'ig_post', 'ig_carousel', 'ig_reel', 'ig_story', 'fb_reel', 'fb_story', 'yt_short', 'yt_video']);
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_prompt_contains_knowledge_and_recent_captions() {
  plan_setup();
  try {
    kb_upsert('https://thesunny.in/projects/gst-bill', 'GST Bill', 'GST Bill makes GST invoices in the browser with e-way bills.');
    // an old campaign: one caption inside 30 days, one older
    $old = plan_make([plan_piece('ig_post', ['caption' => 'Recent caption about invoices']), plan_piece('fb_post', ['caption' => 'Ancient caption from long ago'])]);
    mkt_db()->exec("UPDATE pieces SET created_at = " . (now() - 31 * 86400) . " WHERE caption = 'Ancient caption from long ago'");
    $calls = [];
    plan_fake(['brief' => plan_brief(), 'campaign' => ['pieces' => [plan_piece('ig_post')]]], $calls);
    plan_campaign(make_brief(plan_mail('New GST Bill campaign please')));
    $p = $calls[1]['prompt'];
    assert_eq('campaign', $calls[1]['task']);
    assert_true(str_contains($p, 'FACTS (the only source of facts)'), 'facts block');
    assert_true(str_contains($p, 'GST Bill makes GST invoices in the browser'), 'kb snippet');
    assert_true(str_contains($p, 'https://thesunny.in/projects/gst-bill'), 'kb url');
    assert_true(str_contains($p, 'DO NOT REPEAT'), 'do not repeat block');
    assert_true(str_contains($p, 'Recent caption about invoices'), 'recent caption');
    assert_true(!str_contains($p, 'Ancient caption from long ago'), 'old caption excluded');
    assert_true(str_contains($p, 'New GST Bill campaign please'), 'mail text');
    assert_true(str_contains($p, 'ig_carousel') && str_contains($p, '20') && str_contains($p, '6'), 'formats and limits');
    $s = $calls[1]['system'];
    assert_eq(mkt_system_prompt(), $s);
    assert_true(str_contains($s, 'FACTS') && str_contains($s, '90-day free trial') && str_contains($s, 'thesunny.in'), 'brand rules');
    // knowledge also reaches the brief prompt
    assert_true(str_contains($calls[0]['prompt'], 'GST Bill makes GST invoices'), 'kb in brief prompt');
    foreach ([brief_schema(), campaign_schema(), revision_schema(), reply_intent_schema()] as $sc) assert_eq(false, $sc['additionalProperties']);
    assert_true($old > 0);
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_reply_ok_never_approves() {
  plan_setup();
  try {
    $vid = plan_make([plan_piece('ig_post')]);
    mkt_db()->exec("UPDATE versions SET status = 'sent' WHERE id = $vid");
    $cid = (int)mkt_db()->query("SELECT campaign_id FROM versions WHERE id = $vid")->fetchColumn();
    $GLOBALS['TS_MAIL_FAKE'] = [];
    foreach (['approve' => 'theek hai, approved', 'reject' => 'no, cancel this one', 'other' => 'ok'] as $intent => $text) {
      plan_fake(['reply_intent' => ['intent' => $intent, 'note' => '']]);
      assert_eq('approval_hint', handle_reply(plan_mail($text, 'reply', $vid), $vid), $intent);
    }
    assert_eq('sent', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
    assert_eq('draft', mkt_db()->query("SELECT status FROM campaigns WHERE id = $cid")->fetchColumn());
    assert_eq(0, count(plan_jobs('revise')));
    assert_eq(1, (int)mkt_db()->query('SELECT COUNT(*) FROM versions')->fetchColumn());
    assert_eq(6, count($GLOBALS['TS_MAIL_FAKE'])); // 3 hints x 2 owners
    assert_true(str_contains($GLOBALS['TS_MAIL_FAKE'][0][2], 'APPROVE') && str_contains($GLOBALS['TS_MAIL_FAKE'][0][2], 'replies cannot approve'), 'hint text');
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_reply_change_creates_v2_touching_only_listed_pieces() {
  plan_setup();
  try {
    $v1 = plan_make([plan_piece('ig_post'), plan_piece('fb_post'), plan_piece('ig_reel', ['script' => ['length_s' => 15, 'scenes' => [['visual' => 'a', 'text' => 'b', 'voiceover' => 'c']]]])]);
    mkt_db()->exec("UPDATE pieces SET files_json = '{\"image\":\"x/1.png\"}' WHERE version_id = $v1");
    mkt_db()->exec("UPDATE versions SET status = 'sent' WHERE id = $v1");
    assert_true(version_ready($v1), 'v1 rendered');
    plan_fake(['reply_intent' => ['intent' => 'change', 'note' => 'shorter fb caption']]);
    $mid = plan_mail('Make the Facebook caption shorter', 'reply', $v1);
    assert_eq('revise', handle_reply($mid, $v1));
    $jobs = plan_jobs('revise');
    assert_eq([['version_id' => $v1, 'note' => 'Make the Facebook caption shorter']], $jobs);

    $calls = [];
    $new = plan_piece('fb_post', ['caption' => 'Short FB caption', 'hashtags' => ['gst']]);
    plan_fake(['revision' => ['summary' => 'Shortened the Facebook caption', 'changes' => [['index' => 1] + $new, ['index' => 99] + $new]]], $calls);
    $before = count(plan_jobs('render_piece'));
    $v2 = revise($v1, 'Make the Facebook caption shorter');
    assert_true($v2 !== $v1);
    assert_true(str_contains($calls[0]['prompt'], 'Make the Facebook caption shorter') && str_contains($calls[0]['prompt'], 'Caption'), 'revision prompt');
    $vr = mkt_db()->query("SELECT * FROM versions WHERE id = $v2")->fetch();
    assert_eq(2, (int)$vr['n']); assert_eq('rendering', $vr['status']); assert_eq('Make the Facebook caption shorter', $vr['note']);
    assert_eq('replaced', mkt_db()->query("SELECT status FROM versions WHERE id = $v1")->fetchColumn());
    assert_eq(2, (int)mkt_db()->query('SELECT current_version FROM campaigns WHERE id = ' . (int)$vr['campaign_id'])->fetchColumn());
    $p = mkt_db()->query("SELECT * FROM pieces WHERE version_id = $v2 ORDER BY id")->fetchAll();
    assert_eq(3, count($p));
    assert_eq([0, 1, 0], array_map(fn($r) => (int)$r['touched'], $p));
    assert_eq('Short FB caption', $p[1]['caption']); assert_eq('#gst', $p[1]['hashtags']); assert_eq('[]', $p[1]['files_json']);
    assert_eq('{"image":"x/1.png"}', $p[0]['files_json']); assert_eq('{"image":"x/1.png"}', $p[2]['files_json']);
    assert_eq(15, json_decode($p[2]['script_json'], true)['length_s']);
    $r = array_slice(plan_jobs('render_piece'), $before);
    assert_eq([['piece_id' => (int)$p[1]['id']]], $r);
    assert_eq(false, version_ready($v2));
    mkt_db()->exec("UPDATE pieces SET files_json = '{\"image\":\"x/2.png\"}' WHERE id = " . (int)$p[1]['id']);
    assert_true(version_ready($v2), 'untouched pieces count as rendered');
    // v1 pieces untouched by the revision
    assert_eq(3, (int)mkt_db()->query("SELECT COUNT(*) FROM pieces WHERE version_id = $v1 AND files_json = '{\"image\":\"x/1.png\"}'")->fetchColumn());
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_reply_to_old_version_is_stale() {
  plan_setup();
  try {
    $v1 = plan_make([plan_piece('ig_post')]);
    plan_fake(['revision' => ['summary' => 's', 'changes' => [['index' => 0] + plan_piece('ig_post')]]]);
    $v2 = revise($v1, 'new colours');
    $GLOBALS['TS_MAIL_FAKE'] = [];
    plan_fake(['reply_intent' => ['intent' => 'change', 'note' => 'x']]);
    assert_eq('stale', handle_reply(plan_mail('change the headline', 'reply', $v1), $v1));
    assert_true(str_contains($GLOBALS['TS_MAIL_FAKE'][0][2], 'replaced by v2'), 'names v2');
    assert_eq(0, count(plan_jobs('revise')));
    // a decided campaign: replies to the current version are stale too
    mkt_db()->exec("UPDATE versions SET status = 'approved', decision = 'approved' WHERE id = $v2");
    mkt_db()->exec("UPDATE campaigns SET status = 'approved'");
    $GLOBALS['TS_MAIL_FAKE'] = [];
    assert_eq('stale', handle_reply(plan_mail('change the headline', 'reply', $v2), $v2));
    assert_true(str_contains($GLOBALS['TS_MAIL_FAKE'][0][2], 'already decided'), 'decided text');
    assert_eq(0, count(plan_jobs('revise')));
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_reply_revise_twice_builds_on_latest_version() {
  plan_setup();
  try {
    $v1 = plan_make([plan_piece('ig_post'), plan_piece('fb_post')]);
    mkt_db()->exec("UPDATE pieces SET files_json = '{\"image\":\"x/1.png\"}' WHERE version_id = $v1");
    plan_fake(['revision' => ['summary' => 's', 'changes' => []]]);
    $before = count(plan_jobs('render_piece'));
    $v2 = revise($v1, 'one');
    // everything rendered and nothing touched -> nothing to render -> approval mail queued directly
    assert_true(version_ready($v2), 'v2 ready');
    assert_eq([['version_id' => $v2]], plan_jobs('send_approval'));
    assert_eq($before, count(plan_jobs('render_piece')));
    $v3 = revise($v1, 'two'); // a second queued revise for v1 must not collide with v2
    assert_eq(3, (int)mkt_db()->query("SELECT n FROM versions WHERE id = $v3")->fetchColumn());
    assert_eq('replaced', mkt_db()->query("SELECT status FROM versions WHERE id = $v2")->fetchColumn());
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_reply_revise_on_unrendered_base_rerenders_its_pieces() {
  plan_setup();
  try {
    // two change replies to v1 queued before either runs; v1 piece 0 rendered, piece 1 not yet
    $v1 = plan_make([plan_piece('ig_post'), plan_piece('fb_post')]);
    $p1 = mkt_db()->query("SELECT id FROM pieces WHERE version_id = $v1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    mkt_db()->exec("UPDATE pieces SET files_json = '{\"image\":\"x/1.png\"}' WHERE id = " . (int)$p1[0]);
    plan_fake(['revision' => ['summary' => 's', 'changes' => [['index' => 0] + plan_piece('ig_post', ['caption' => 'New IG'])]]]);
    $v2 = revise($v1, 'one');
    assert_eq([1, 1], array_map(fn($r) => (int)$r['touched'], mkt_db()->query("SELECT touched FROM pieces WHERE version_id = $v2 ORDER BY id")->fetchAll()), 'v2: changed + unrendered copy');
    plan_fake(['revision' => ['summary' => 's', 'changes' => []]]);
    $before = count(plan_jobs('render_piece'));
    $v3 = revise($v1, 'two'); // builds on v2, whose pieces are still unrendered
    $p3 = mkt_db()->query("SELECT * FROM pieces WHERE version_id = $v3 ORDER BY id")->fetchAll();
    assert_eq([1, 1], array_map(fn($r) => (int)$r['touched'], $p3));
    assert_eq(['[]', '[]'], array_column($p3, 'files_json'));
    assert_eq('New IG', $p3[0]['caption']);
    assert_eq(array_map(fn($r) => ['piece_id' => (int)$r['id']], $p3), array_slice(plan_jobs('render_piece'), $before));
    assert_eq([], plan_jobs('send_approval'), 'no approval mail for unrendered pieces');
    assert_eq(false, version_ready($v3));
    mkt_db()->exec("UPDATE pieces SET files_json = '{\"image\":\"x/3.png\"}' WHERE version_id = $v3");
    assert_true(version_ready($v3), 'v3 completes once its renders run');
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}

function test_plan_brief_uses_default_lang_setting() {
  plan_setup();
  try {
    mkt_setting_set('default_lang', 'hinglish');
    plan_fake(['brief' => plan_brief(['language' => 'xx'])], $calls);
    $vid = make_brief(plan_mail('Make a GST Bill campaign'));
    assert_true(str_contains($calls[0]['prompt'], 'else hinglish (the default language)'), 'prompt names the default');
    assert_eq('hinglish', mkt_db()->query("SELECT c.language FROM campaigns c JOIN versions v ON v.campaign_id = c.id WHERE v.id = $vid")->fetchColumn(), 'invalid AI language -> default');
  } finally { unset($GLOBALS['MKT_AI_FAKE']); }
}
