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
