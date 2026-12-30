<?php
// Selectable sources, the FACTS-only rule and "check this" flags (Task 10). Needs mkt_plan_test.php helpers.

function src_page(string $url, string $title, string $text, string $source = 'site'): void { kb_upsert($url, $title, $text, [], $source); }
function src_post(string $pf, string $id, string $caption, float $score = 1.0): void {
  mkt_db()->prepare('INSERT INTO social_posts (platform, remote_id, kind, caption, hashtags, permalink, posted_at, likes, comments, views, score, fetched_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([$pf, $id, 'post', $caption, implode(' ', social_hashtags($caption)), '', now() - 86400, 5, 1, 0, $score, now()]);
}
function src_ctx(array $sources, string $q = 'tally gst zorbaflex'): string { return mkt_context($q, null, $sources); }

function test_sources_default_all_and_brief_narrowing() {
  plan_setup();
  plan_fake(['brief' => plan_brief(['sources' => ['manual']])]);
  $vid = make_brief(plan_mail('Campaign from my data only'));
  assert_eq(['manual'], json_decode(mkt_db()->query("SELECT brief_json FROM versions WHERE id = $vid")->fetchColumn(), true)['sources']);
  mkt_setting_set('src_manual', '0');
  plan_fake(['brief' => plan_brief(['sources' => ['manual']])]);
  $vid = make_brief(plan_mail('Campaign again'));
  assert_eq(['site', 'social'], json_decode(mkt_db()->query("SELECT brief_json FROM versions WHERE id = $vid")->fetchColumn(), true)['sources']);
  mkt_setting_set('src_site', '0'); mkt_setting_set('src_social', '0');
  assert_eq(['site'], mkt_resolve_sources(['manual']), 'nothing enabled -> website');
}
function test_sources_brief_prompt_explains_names_and_default_is_all() {
  plan_setup();
  plan_fake(['brief' => plan_brief()], $calls);
  $vid = make_brief(plan_mail('Normal campaign'));
  assert_true(str_contains($calls[0]['prompt'], 'site = the website') && str_contains($calls[0]['prompt'], 'manual = '), 'plain-words line');
  assert_eq(['site', 'social', 'manual'], json_decode(mkt_db()->query("SELECT brief_json FROM versions WHERE id = $vid")->fetchColumn(), true)['sources'], 'AI gave none: all enabled');
  assert_true(str_contains(mkt_system_prompt(), 'Prices, offers, discounts, dates, features and certifications may come only from FACTS. Never take them from STYLE.'));
}
function test_sources_settings_defaults_and_save() {
  assert_eq('1', mkt_settings_get()['settings']['src_social']);
  assert_true(mkt_settings_save(['src_site' => '0', 'src_manual' => false])['ok']);
  assert_eq(['social'], mkt_enabled_sources());
  assert_true(!mkt_settings_save(['src_site' => 'maybe'])['ok']);
}

function test_context_facts_and_style_split() {
  plan_setup();
  src_page('https://thesunny.in/projects/gst-bill', 'GST Bill', 'Zorbaflex tally gst billing in the browser');
  mydata_note_save(['title' => 'Zorbaflex note', 'body' => 'Zorbaflex manual fact MANUALFACT', 'valid_until' => '', 'active' => 1]);
  src_post('instagram', 'p1', 'Zorbaflex friendly tone STYLEWORD #tally');
  $all = src_ctx(['site', 'social', 'manual']);
  assert_true(str_contains($all, 'FACTS (the only source of facts):') && str_contains($all, 'MANUALFACT') && str_contains($all, 'billing in the browser'));
  assert_true(str_contains($all, 'STYLE (old posts: tone, hashtags, what worked — never facts; ▢ marks hidden numbers/offers):') && str_contains($all, 'STYLEWORD'));
  assert_true(strpos($all, 'FACTS (') < strpos($all, 'STYLE ('));
  $site = src_ctx(['site']);
  assert_true(!str_contains($site, 'STYLE (') && !str_contains($site, 'STYLEWORD') && !str_contains($site, 'MANUALFACT') && str_contains($site, 'billing in the browser'));
  $man = src_ctx(['manual']);
  assert_true(str_contains($man, 'MANUALFACT') && !str_contains($man, 'billing in the browser') && !str_contains($man, 'STYLE ('));
  $soc = src_ctx(['social']);
  assert_true(str_contains($soc, 'STYLEWORD') && !str_contains($soc, 'MANUALFACT') && !str_contains($soc, 'billing in the browser'));
  assert_true(str_contains($soc, '(no matching pages'), 'no facts when only style is selected');
}
function test_context_visuals_only_with_manual_source() {
  plan_setup();
  mkt_db()->exec("INSERT INTO mydata_files (kind, name, path, bytes, created_at) VALUES ('image', 'Shop front', 'x.jpg', 1, 1)");
  assert_true(str_contains(src_ctx(['site', 'manual']), 'VISUALS: mydata:1'));
  assert_true(!str_contains(src_ctx(['site', 'social']), 'mydata:1'));
}
function test_context_facts_out_matches_block() {
  plan_setup();
  src_page('https://thesunny.in/projects/gst-bill', 'GST Bill', 'Plans from 1999 per year zorbaflex');
  src_ctx(['site']);
  mkt_context('zorbaflex', null, ['site'], $facts);
  assert_true(str_contains($facts, 'Plans from 1999 per year') && !str_contains($facts, '[1]'));
}
function test_context_excludes_expired_note() {
  plan_setup();
  $id = mydata_note_save(['title' => 'Zorbaflex sale', 'body' => 'Zorbaflex EXPIREDNOTE', 'valid_until' => '2027-01-05', 'active' => 1])['id'];
  assert_true(str_contains(src_ctx(['manual']), 'EXPIREDNOTE'), 'live while valid');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-06 12:00:00 Asia/Kolkata');
  assert_true(!str_contains(src_ctx(['manual']), 'EXPIREDNOTE') && !str_contains(src_ctx(['site', 'manual']), 'EXPIREDNOTE'), 'expired note never a fact');
}
function test_kb_search_source_filter() {
  src_page('https://thesunny.in/a', 'Alpha', 'quokka alpha page');
  kb_upsert('manual:note:9', 'Beta', 'quokka beta note', [], 'manual');
  mydata_note_save(['title' => 'Gamma', 'body' => 'quokka gamma', 'valid_until' => '', 'active' => 1]);
  assert_eq(['https://thesunny.in/a'], array_column(kb_search('quokka', 8, ['site', 'app']), 'url'));
  assert_eq(1, count(kb_search('quokka', 8, ['manual'])));
  assert_eq([], kb_search('quokka', 8, []));
  assert_true(count(kb_search('quokka')) >= 2, 'null = all sources');
}
function test_style_never_shows_unmasked_price() {
  plan_setup();
  src_post('instagram', 'p1', "Diwali offer ₹999 only! Rs. 1,999 now, 20% off, 31 Oct #offer50 #tally\nSecond line");
  $ctx = src_ctx(['site', 'social', 'manual']);
  assert_true(str_contains($ctx, '▢'), 'masked');
  foreach (['999', '1,999', '20%', 'offer50', '31 Oct'] as $leak) assert_true(!str_contains($ctx, $leak), "leaked $leak");
  assert_true(str_contains($ctx, '#tally'), 'plain hashtag kept');
}
function test_style_old_posts_only_through_masked_block() {
  // Nothing else in planning may read social_posts: only mkt_style.php (masked) and the importer touch the table.
  $hits = [];
  foreach (array_merge(glob(__DIR__ . '/../api/lib/*.php'), glob(__DIR__ . '/../worker/lib/*.php'), glob(__DIR__ . '/../worker/*.php')) as $f)
    if (preg_match('/\bsocial_posts\b/', file_get_contents($f))) $hits[] = basename($f);
  sort($hits);
  $ok = ['mkt_admin.php', 'mkt_db.php', 'mkt_deletion.php', 'mkt_style.php', 'social_import.php'];
  assert_eq([], array_values(array_diff($hits, $ok)), 'unexpected reader of social_posts: ' . implode(',', array_diff($hits, $ok)));
  // and the plan prompts carry only masked text, even when planning runs for real
  plan_setup();
  src_post('facebook', 'f1', 'Special ₹4999 deal STYLEONLY');
  plan_fake(['brief' => plan_brief(), 'campaign' => ['pieces' => [plan_piece('ig_post')]]], $calls);
  plan_campaign(make_brief(plan_mail('Plan a campaign')));
  foreach ($calls as $c) assert_true(!str_contains($c['prompt'], '4999'), 'raw price in a prompt');
  assert_true(str_contains($calls[1]['prompt'], 'STYLEONLY'));
}

function test_fact_flags_detects_unknown_numbers() {
  assert_eq(['₹999', '20%'], mkt_fact_flags('Only ₹999, 20% off in 2026', 'Founded 2026. Free trial'));
  assert_eq([], mkt_fact_flags('No numbers here', 'x'));
  assert_eq(['₹999', '20%', '2026'], mkt_fact_flags('Only ₹999, 20% off in 2026', ''));
}
function test_fact_flags_normalises_amounts_digits_and_units() {
  assert_eq([], mkt_fact_flags('Just Rs. 1,999 a year', 'Plan costs ₹1999 per year'));
  assert_eq([], mkt_fact_flags('INR 1999 only', 'Rs 1,999'));
  assert_eq([], mkt_fact_flags('सिर्फ ₹१९९९ में', 'price ₹1999'));
  assert_eq([], mkt_fact_flags('1,00,000 users', '100000 users'));
  assert_eq(['₹999'], mkt_fact_flags('999 rupees', ''));
  assert_eq(['5 lakh', '10k'], mkt_fact_flags('Save 5 lakh and 10k', 'nothing'));
  assert_eq(['20%'], mkt_fact_flags('20 percent off', '30%'));
  assert_eq(['1.5'], mkt_fact_flags('Version 1.5 is here', 'v 1.6 is not'));
}
function test_fact_flags_ignores_markers_urls_and_known_hashtags() {
  assert_eq([], mkt_fact_flags("1. Fast\n2. Simple\n3) Cheap", ''));
  assert_eq(['10'], mkt_fact_flags("Top 10 reasons\n1. Fast", ''), 'only the 1-digit list markers go');
  assert_eq([], mkt_fact_flags('See https://thesunny.in/p/2026/offer-500 now', ''));
  assert_eq([], mkt_fact_flags('Join #gst2026 today', 'Our tag #GST2026 is used'));
  assert_eq(['2026'], mkt_fact_flags('Join #gst2026 today', 'no such tag'));
  assert_eq([], mkt_fact_flags('Step 1️⃣ then go', ''));
}
function test_fact_flags_unique_ordered_capped() {
  assert_eq(['₹5', '7'], mkt_fact_flags('₹5 or ₹5 or 7 or 7', ''));
  $many = implode(' ', range(100, 130));
  $f = mkt_fact_flags($many, '');
  assert_eq(10, count($f)); assert_eq('100', $f[0]); assert_eq('109', $f[9]);
}

function test_fact_flags_stored_on_pieces_after_plan_and_revise() {
  plan_setup();
  src_page('https://thesunny.in/projects/gst-bill', 'GST Bill', 'GST Bill makes GST invoices in the browser from ₹1999 a year');
  $vid = plan_make([plan_piece('ig_post', ['hook' => 'Big hook', 'visual' => ['headline' => 'Head', 'subline' => '', 'bg_prompt' => '', 'screenshot' => '', 'slides' => []], 'caption' => 'GST Bill for ₹999 only, or Rs. 1,999 a year, 20% off. Start your 90-day free trial']), plan_piece('fb_post', ['hook' => 'H', 'visual' => ['headline' => 'Head', 'subline' => '', 'bg_prompt' => '', 'screenshot' => '', 'slides' => []], 'caption' => 'Plain'])],
    ['offer' => '']);
  $rows = mkt_db()->query("SELECT caption, flags_json FROM pieces WHERE version_id = $vid ORDER BY id")->fetchAll();
  assert_eq(['₹999', '20%'], json_decode($rows[0]['flags_json'], true), 'known 1999 and the mandatory 90-day trial are not flagged');
  assert_eq([], json_decode($rows[1]['flags_json'], true));
  // revise: the changed piece is re-checked, the untouched one keeps its flags
  plan_fake(['revision' => ['summary' => 'x', 'changes' => [plan_piece('ig_post', ['index' => 0, 'hook' => 'H', 'visual' => ['headline' => 'Head', 'subline' => '', 'bg_prompt' => '', 'screenshot' => '', 'slides' => []], 'caption' => 'Now ₹1999 and 50% off'])]]]);
  $v2 = revise($vid, 'change it');
  $r2 = mkt_db()->query("SELECT flags_json FROM pieces WHERE version_id = $v2 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
  $flags = array_map(fn($j) => json_decode($j, true), $r2);
  assert_true(in_array(['50%'], $flags, true) && in_array([], $flags, true), json_encode($flags));
}
function src_piece_plain(string $format, string $caption): array {
  return plan_piece($format, ['hook' => 'H', 'visual' => ['headline' => 'Head', 'subline' => '', 'bg_prompt' => '', 'screenshot' => '', 'slides' => []], 'caption' => $caption]);
}
function src_flags(int $vid): array { return json_decode(mkt_db()->query("SELECT flags_json FROM pieces WHERE version_id = $vid ORDER BY id LIMIT 1")->fetchColumn(), true); }
function test_fact_flags_offer_stated_in_owner_mail_is_not_flagged() {
  plan_setup();
  plan_fake(['brief' => plan_brief(['offer' => '20% off till 31 Oct']), 'campaign' => ['pieces' => [src_piece_plain('ig_post', 'Diwali special: 20% off till 31 Oct')]]]);
  $vid = make_brief(plan_mail('Make a Diwali campaign with 20% off till 31 Oct'));
  plan_campaign($vid);
  assert_eq([], src_flags($vid));
}
function test_fact_flags_brief_offer_not_in_mail_is_flagged() {
  plan_setup();
  plan_fake(['brief' => plan_brief(['offer' => '20% off']), 'campaign' => ['pieces' => [src_piece_plain('ig_post', 'Diwali special: 20% off')]]]);
  $vid = make_brief(plan_mail('Make a Diwali campaign'));
  plan_campaign($vid);
  assert_eq(['20%'], src_flags($vid), 'the AI invented the offer; the mail is silent');
}
function test_fact_flags_revise_note_is_owner_words() {
  plan_setup();
  $vid = plan_make([src_piece_plain('ig_post', 'Plain')]);
  plan_fake(['revision' => ['summary' => 'x', 'changes' => [src_piece_plain('ig_post', 'Now 15% off') + ['index' => 0]]]]);
  $v2 = revise($vid, 'add a 15% discount line');
  assert_eq([], src_flags($v2));
  plan_fake(['revision' => ['summary' => 'x', 'changes' => [src_piece_plain('ig_post', 'Now 45% off') + ['index' => 0]]]]);
  $v3 = revise($v2, 'make it punchier');
  assert_eq(['45%'], src_flags($v3));
}
function test_fact_flags_unit_needs_unit_in_facts() {
  assert_eq(['₹2020', '2020%'], mkt_fact_flags('Only ₹2020 or 2020% now', 'Founded 2020'));
  assert_eq([], mkt_fact_flags('Founded in 2020', 'Founded 2020 with ₹2020 plan'), 'bare copy number matches any unit');
  assert_eq([], mkt_fact_flags('Only ₹2020', 'Plan 2020 rupees'));
}
function test_fact_flags_hashtag_needs_boundary_match() {
  assert_eq(['20'], mkt_fact_flags('Join #gst20', 'Our tag #gst2026 is used'));
  assert_eq([], mkt_fact_flags('Join #gst2026', 'Our tag #gst2026, thanks'));
}
function test_sources_all_off_brief_context_matches_fallback() {
  plan_setup();
  foreach (['src_site', 'src_social', 'src_manual'] as $k) mkt_setting_set($k, '0');
  src_post('instagram', 'p1', 'STYLEWORD post');
  plan_fake(['brief' => plan_brief()], $calls);
  $vid = make_brief(plan_mail('Campaign'));
  assert_true(!str_contains($calls[0]['prompt'], 'STYLEWORD'));
  assert_eq(['site'], json_decode(mkt_db()->query("SELECT brief_json FROM versions WHERE id = $vid")->fetchColumn(), true)['sources']);
}
function test_approval_mail_shows_sources_and_flags() {
  [$cid, $vid] = email_setup();
  mkt_db()->prepare('UPDATE versions SET brief_json = ? WHERE id = ?')->execute([json_encode(['sources' => ['site', 'social', 'manual']]), $vid]);
  mkt_db()->prepare('UPDATE pieces SET flags_json = ? WHERE id = (SELECT MIN(id) FROM pieces WHERE version_id = ?)')->execute([json_encode(['₹999', '<b>20%</b>']), $vid]);
  send_approval($vid);
  $m = email_sent(); $all = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  assert_true(str_contains($all, 'Sources: website, old posts (style), my data'), 'text line');
  assert_true(str_contains($all, '⚠ Check this: ₹999, <b>20%</b> (not found in your website or My Data)') || str_contains($all, 'Check this: ₹999, &lt;b&gt;20%&lt;/b&gt;'), 'flags');
  assert_true(str_contains($all, '&lt;b&gt;20%&lt;/b&gt;') && !str_contains(str_replace('\\/', '/', (string)$m[4]), '<b>20%</b>'), 'html escaped');
  assert_eq(1, substr_count((string)$m[4], 'Check this'), 'only the flagged piece');
  // narrowed sources: only those are listed
  [, $vid2] = email_setup();
  mkt_db()->prepare('UPDATE versions SET brief_json = ? WHERE id = ?')->execute([json_encode(['sources' => ['manual']]), $vid2]);
  $GLOBALS['TS_MAIL_FAKE'] = [];
  send_approval($vid2);
  assert_true(str_contains(json_encode(email_sent(), JSON_UNESCAPED_UNICODE), 'Sources: my data') && !str_contains(json_encode(email_sent()), 'old posts'));
}
function test_campaign_view_returns_flags_and_sources() {
  [$cid, $vid] = email_setup();
  mkt_db()->prepare('UPDATE versions SET brief_json = ? WHERE id = ?')->execute([json_encode(['sources' => ['site', 'manual']]), $vid]);
  mkt_db()->prepare('UPDATE pieces SET flags_json = ? WHERE version_id = ?')->execute([json_encode(['20%']), $vid]);
  $r = mkt_campaign($cid);
  assert_eq(['site', 'manual'], $r['versions'][0]['sources']);
  assert_eq(['20%'], $r['versions'][0]['pieces'][0]['flags']);
  assert_true(!isset($r['versions'][0]['brief_json']) && !isset($r['versions'][0]['pieces'][0]['flags_json']));
}
