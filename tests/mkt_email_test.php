<?php
// HTML mail and approval / notice emails (Task 8).

function email_setup(string $vstatus = 'rendering', int $ignored = 0, string $summary = ''): array {
  date_default_timezone_set('Asia/Kolkata');
  $GLOBALS['TS_NOW'] = strtotime('2027-01-01 10:00:00 Asia/Kolkata');
  mkt_setting_set('owner_emails', 'owner@example.com');
  $db = mkt_db();
  $key = str_repeat('ab', 16);
  $db->exec("INSERT INTO mails (message_id, kind, status, attachments_ignored) VALUES ('<m' || hex(randomblob(4)) || '@x>', 'command', 'done', $ignored)");
  $mid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO campaigns (name, objective, audience, platforms, status, current_version, created_at, media_key) VALUES ('Diwali GST', 'Get signups', 'Small shops', 'facebook,instagram', 'draft', 1, 1, '$key')");
  $cid = (int)$db->lastInsertId();
  $db->exec("UPDATE mails SET campaign_id = $cid WHERE id = $mid");
  $db->prepare("INSERT INTO versions (campaign_id, n, status, summary) VALUES (?,?,?,?)")->execute([$cid, 1, $vstatus, $summary]);
  $vid = (int)$db->lastInsertId();
  $files = json_encode(['image' => 'v1/a.png', 'thumb' => 'v1/a_t.jpg']);
  $db->prepare("INSERT INTO pieces (version_id, platform, format, caption, hashtags, slot_at, files_json) VALUES (?,?,?,?,?,?,?)")
    ->execute([$vid, 'ig', 'ig_post', "Line <b>one</b> & \"two\"\nLine 2", '#gst #sunny', strtotime('2027-01-02 19:30:00 Asia/Kolkata'), $files]);
  $files = json_encode(['image' => 'v1/b.png', 'thumb' => 'v1/b_t.jpg', 'video' => 'v1/b.mp4']);
  $db->prepare("INSERT INTO pieces (version_id, platform, format, caption, hashtags, slot_at, files_json) VALUES (?,?,?,?,?,?,?)")
    ->execute([$vid, 'ig', 'ig_reel', 'Reel caption', '#reel', strtotime('2027-01-03 18:00:00 Asia/Kolkata'), $files]);
  return [$cid, $vid, $key];
}
function email_sent(): array { return $GLOBALS['TS_MAIL_FAKE'][0] ?? []; }

function test_email_approval_subject_exact() {
  [$cid, $vid] = email_setup();
  send_approval($vid);
  assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
  assert_eq("AI Marketing Agent – Content Ready for Approval [MA-{$cid}v1]", email_sent()[1]);
  assert_eq('owner@example.com', email_sent()[0]);
  $v = mkt_db()->query("SELECT * FROM versions WHERE id = $vid")->fetch();
  assert_eq('sent', $v['status']); assert_eq(now(), (int)$v['sent_at']);
}
function test_email_buttons_have_three_distinct_tokens() {
  [, $vid] = email_setup();
  send_approval($vid);
  $html = email_sent()[4];
  preg_match_all('#https://thesunny\.in/marketing-agent/act\.html\?t=([A-Za-z0-9_-]{43})#', $html, $m);
  assert_eq(3, count(array_unique($m[1])));
  foreach (['APPROVE' => '#1E6BFF', 'REQUEST CHANGES' => '#7C5CFF', 'REJECT' => '#0B1B3F'] as $label => $col) {
    assert_true((bool)preg_match('~bgcolor="' . $col . '"[^>]*>.*?' . $label . '~si', $html), "button $label $col");
  }
  $text = email_sent()[2];
  foreach ($m[1] as $t) assert_true(str_contains($text, "act.html?t=$t"), 'text has link');
  assert_true(str_contains($html, 'Reply to this mail with changes, or press a button. Nothing is posted until you press APPROVE.'));
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM act_tokens WHERE action='approve' AND used_at IS NULL")->fetchColumn());
}
function test_email_caption_html_escaped() {
  [, $vid, $key] = email_setup();
  send_approval($vid);
  $html = email_sent()[4];
  assert_true(!str_contains($html, '<b>one</b>'));
  assert_true(str_contains($html, 'Line &lt;b&gt;one&lt;/b&gt; &amp; &quot;two&quot;<br'));
  assert_true(str_contains($html, "https://thesunny.in/mkt-media/$key/v1/a_t.jpg"));
  assert_true(str_contains($html, 'Instagram Reel'));
  assert_true(str_contains($html, 'Sat 2 Jan 2027, 7:30 PM IST'));
  assert_eq(1, substr_count($html, 'Watch video'));
  assert_true(str_contains($html, "https://thesunny.in/mkt-media/$key/v1/b.mp4"));
}
function test_email_message_id_saved_for_reply_matching() {
  [, $vid] = email_setup();
  send_approval($vid);
  $mid = mkt_db()->query("SELECT message_id FROM versions WHERE id = $vid")->fetchColumn();
  assert_true((bool)preg_match('/^<[0-9a-f]+@thesunny\.in>$/', $mid));
  assert_eq($mid, email_sent()[5]);
}
function test_email_mail_under_200kb_no_attachments() {
  [, $vid] = email_setup();
  send_approval($vid);
  assert_true(strlen(email_sent()[4]) + strlen(email_sent()[2]) < 200 * 1024);
  assert_true(!str_contains(email_sent()[4], 'data:image'));
}
function test_email_attachments_notice_shown() {
  [, $vid] = email_setup('rendering', 2);
  send_approval($vid);
  assert_true(str_contains(email_sent()[4], 'Attachments in your mail were not used'));
  assert_true(str_contains(email_sent()[2], 'Attachments in your mail were not used'));
  $GLOBALS['TS_MAIL_FAKE'] = [];
  [, $vid2] = email_setup('rendering', 0);
  send_approval($vid2);
  assert_true(!str_contains(email_sent()[4], 'Attachments in your mail'));
}
function test_email_stale_version_skipped() {
  [, $vid] = email_setup('sent');
  send_approval($vid);
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
  [$cid, $vid2] = email_setup();
  mkt_db()->exec("UPDATE campaigns SET current_version = 2 WHERE id = $cid");
  send_approval($vid2);
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
}
function test_email_no_owner_throws_and_stays_rendering() {
  [, $vid] = email_setup();
  mkt_setting_set('owner_emails', '');
  $threw = false;
  try { send_approval($vid); } catch (RuntimeException $e) { $threw = true; }
  assert_true($threw);
  assert_eq('rendering', mkt_db()->query("SELECT status FROM versions WHERE id = $vid")->fetchColumn());
}
function test_email_mail_send_html_structure_and_injection() {
  $GLOBALS['TS_MAIL_FAKE'] = [];
  $id = mail_send_html('a@example.com', "Hi\r\nBcc: x@y.z", '<p>x</p>', 'x', ['reply_to' => 'r@example.com']);
  assert_true((bool)preg_match('/^<[0-9a-f]+@thesunny\.in>$/', $id));
  $f = $GLOBALS['TS_MAIL_FAKE'][0];
  assert_eq(['a@example.com', 'r@example.com'], [$f[0], $f[3]]);
  assert_true(!preg_match('/[\r\n]/', $f[1]));
  assert_eq('<p>x</p>', $f[4]); assert_eq($id, $f[5]);
}
function test_email_notice_still_plain() {
  mkt_setting_set('owner_emails', 'a@example.com, b@example.com');
  send_notice('S', 'T');
  assert_eq(2, count($GLOBALS['TS_MAIL_FAKE']));
}
function test_email_in_reply_to_keeps_brackets_and_blocks_injection() {
  unset($GLOBALS['TS_MAIL_FAKE']); $GLOBALS['TS_MAIL_RAW'] = [];
  mail_send_html('a@example.com', 'S', '<p>x</p>', 'x', ['in_reply_to' => '<abc@x>']);
  mail_send_html('a@example.com', 'S', '<p>x</p>', 'x', ['in_reply_to' => 'abc@x']);
  mail_send_html('a@example.com', 'S', '<p>x</p>', 'x', ['in_reply_to' => "<abc@x>\r\nBcc: evil@y.z"]);
  $raw = $GLOBALS['TS_MAIL_RAW']; unset($GLOBALS['TS_MAIL_RAW']);
  assert_eq(3, count($raw));
  foreach ([$raw[0], $raw[1]] as $m) {
    assert_true(str_contains($m, "\r\nIn-Reply-To: <abc@x>\r\n")); assert_true(str_contains($m, "\r\nReferences: <abc@x>\r\n"));
  }
  foreach ($raw as $m) assert_true(str_contains($m, "\r\n\r\n"), 'CRLF header/body separator');
  assert_true(!preg_match('/^Bcc:/mi', explode("\r\n\r\n", $raw[2], 2)[0]), 'no injected header');
}

// ---------- M4 Task 2: workspace-aware mail out ----------

// A member with a workspace, brand and a rendering version #1 in it. Leaves that workspace selected. Workspace 0 gets owner_emails first.
function wsmail_member(string $email, string $brand, string $contact, string $uname = 'A'): array {
  mkt_ws_use(0); mkt_setting_set('owner_emails', 'owner@example.in');
  $m = mkt_test_member($email); $w = mkt_ws_create($m['id'], $brand);
  mkt_ws_use($w);
  mkt_setting_set('brand_name', $brand); mkt_setting_set('contact_email', $contact);
  [$cid, $vid, $key] = email_setup();
  mkt_setting_set('owner_emails', 'ignored-in-member@example.com');
  $GLOBALS['TS_MAIL_FAKE'] = [];
  return [$w, $cid, $vid, $key, $m];
}

function test_member_approval_mail_goes_to_member_only() {
  [$w, $cid, $vid, $key, $m] = wsmail_member('a-mail@x.in', 'Acme Tools', 'hi@acme.example');
  send_approval($vid);
  assert_eq(1, count($GLOBALS['TS_MAIL_FAKE']));
  $mail = $GLOBALS['TS_MAIL_FAKE'][0];
  assert_eq('a-mail@x.in', $mail[0]);
  assert_true(str_contains($mail[1], "[MA$w-"), $mail[1]);
  assert_true(str_contains($mail[4], "act.html?w=$w&amp;t="), 'act link');
  assert_true(str_contains($mail[4], "https://thesunny.in/mkt-media/w$w/$key/"), 'media base');
  assert_true(str_contains($mail[4], 'Acme Tools · Content Ready for Approval'), 'header');
  assert_eq('Acme Tools via Sunny AI', mkt_mail_from_name());
}
function test_owner_approval_mail_unchanged() {
  [$cid, $vid, $key] = email_setup();
  send_approval($vid);
  $mail = email_sent();
  assert_true(str_ends_with($mail[1], "[MA-{$cid}v1]"), $mail[1]);
  assert_true(str_contains($mail[4], 'act.html?t='), 'owner link'); assert_true(!str_contains($mail[4], 'w=1'), 'no w=');
  assert_true(str_contains($mail[4], "https://thesunny.in/mkt-media/$key/"), 'owner media');
  assert_true(str_contains($mail[4], 'AI Marketing Agent &middot; Content Ready for Approval'), 'owner header');
  assert_eq('Sunny AI Marketing Agent', mkt_mail_from_name());
  assert_eq("[MA-3v2]", mkt_tag(3, 2));
}
function test_member_notice_never_to_owner() {
  [$w, , , , $m] = wsmail_member('a-notice@x.in', 'Acme Tools', 'hi@acme.example');
  assert_eq(true, send_notice('x', 'y'));
  assert_eq(1, count($GLOBALS['TS_MAIL_FAKE'])); assert_eq('a-notice@x.in', $GLOBALS['TS_MAIL_FAKE'][0][0]);
  assert_eq("[MA$w-4v2]", mkt_tag(4, 2));
  $GLOBALS['TS_MAIL_FAKE'] = [];
  db()->prepare('UPDATE users SET verified_at = NULL WHERE id = ?')->execute([$m['id']]);
  assert_eq([], mkt_notice_to());
  assert_eq(false, send_notice('x', 'y'));
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
}
function test_from_name_header_safe() {
  wsmail_member('a-from@x.in', "Acme \"Tools\"\r\nBcc: x@evil.example" . str_repeat('é', 80), 'hi@acme.example');
  $n = mkt_mail_from_name();
  assert_true(!preg_match('/[\r\n"<>]/', $n), 'unsafe chars');
  assert_true(mb_strlen($n) <= 74, mb_strlen($n)); assert_true(str_ends_with($n, ' via Sunny AI'), $n);
  mkt_setting_set('brand_name', '');
  assert_eq('Sunny AI Marketing Agent via Sunny AI', mkt_mail_from_name());
}
function test_cross_brand_mail_no_leak() {
  [$w1, , $v1] = wsmail_member('a-leak@x.in', 'Acme Tools', 'hi@acme.example');
  send_approval($v1); send_notice('n', 'body');
  $mailsA = $GLOBALS['TS_MAIL_FAKE'];
  [$w2, , $v2] = wsmail_member('b-leak@x.in', 'Bolt Bikes', 'hi@bolt.example');
  send_approval($v2); send_notice('n', 'body');
  $mailsB = $GLOBALS['TS_MAIL_FAKE'];
  assert_eq(2, count($mailsA)); assert_eq(2, count($mailsB));
  foreach ($mailsA as $x) assert_eq('a-leak@x.in', $x[0]); foreach ($mailsB as $x) assert_eq('b-leak@x.in', $x[0]);
  $flat = fn($ms) => json_encode($ms);
  foreach (['Bolt', 'bolt.example', 'b-leak@x.in'] as $s) assert_true(!str_contains($flat($mailsA), $s), "A leaks $s");
  foreach (['Acme', 'acme.example', 'a-leak@x.in'] as $s) assert_true(!str_contains($flat($mailsB), $s), "B leaks $s");
  foreach ([$mailsA, $mailsB] as $ms) foreach ($ms as $m) assert_true(!str_contains(json_encode($m), 'Sunny Kumar'), 'owner brand');
}

// M4 Task 4 (carry-over): an empty member brand name falls back to the agent name in the approval header and text.
function test_member_approval_mail_empty_brand_falls_back() {
  [$w, $cid, $vid] = wsmail_member('a-empty@x.in', '', 'hi@acme.example');
  send_approval($vid);
  $mail = $GLOBALS['TS_MAIL_FAKE'][0];
  assert_true(str_contains($mail[4], 'Sunny AI Marketing Agent · Content Ready for Approval'), 'header fallback');
  assert_true(!str_contains($mail[4], '> · Content Ready'), 'no empty name');
  assert_true(str_starts_with($mail[2], 'Sunny AI Marketing Agent - Content Ready for Approval'), substr($mail[2], 0, 60));
  assert_eq('Sunny AI Marketing Agent via Sunny AI', mkt_mail_from_name());
  mkt_ws_use(0);
}
