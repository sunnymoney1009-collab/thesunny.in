<?php
function mkt_test_mail(array $o = []): array {
  static $n = 0; $n++;
  return $o + ['message_id' => "<m$n@x>", 'from' => 'owner@example.com', 'subject' => 'New campaign', 'text' => 'Make a Diwali campaign',
    'html' => '', 'headers' => ['authentication-results' => ['mail.thesunny.in; dmarc=pass header.from=example.com']], 'in_reply_to' => '', 'attachments' => 0];
}
function mkt_test_setup(): void { $GLOBALS['TS_NOW'] = 100000; $GLOBALS['TS_MAIL_FAKE'] = []; mkt_setting_set('owner_emails', 'owner@example.com'); }
function mkt_test_jobs(): int { return (int)mkt_db()->query('SELECT COUNT(*) FROM jobs')->fetchColumn(); }

function test_forged_owner_without_auth_ignored() {
  mkt_test_setup();
  $r = mkt_ingest(mkt_test_mail(['headers' => []]));
  assert_eq('ignored', $r['kind']); assert_eq('no_auth', $r['reason']);
  assert_eq(0, mkt_test_jobs()); assert_eq(0, count($GLOBALS['TS_MAIL_FAKE']));
  $r2 = mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => ['mail.thesunny.in; dkim=pass header.d=evil.com; dmarc=fail']]]));
  assert_eq('no_auth', $r2['reason']);
}
function test_stranger_with_dmarc_pass_ignored() {
  mkt_test_setup();
  $r = mkt_ingest(mkt_test_mail(['from' => 'stranger@evil.com']));
  assert_eq('ignored', $r['kind']); assert_eq('not_owner', $r['reason']); assert_eq(0, mkt_test_jobs());
}
function test_owner_with_dmarc_pass_is_command() {
  mkt_test_setup();
  $r = mkt_ingest(mkt_test_mail(['from' => 'Owner <OWNER@Example.com>']));
  assert_eq('command', $r['kind']); assert_eq('ok', $r['reason']);
  $j = mkt_db()->query('SELECT * FROM jobs')->fetch();
  assert_eq('make_brief', $j['kind']); assert_eq(['mail_id' => $r['mail_id']], json_decode($j['payload_json'], true));
  assert_eq('command', mkt_db()->query('SELECT kind FROM mails WHERE id=' . $r['mail_id'])->fetchColumn());
}
function test_owner_with_dkim_aligned_ok() {
  mkt_test_setup();
  $h = ['authentication-results' => ['mail.thesunny.in; dkim=pass header.d=example.com']];
  assert_eq('command', mkt_ingest(mkt_test_mail(['headers' => $h]))['kind']);
}
function test_owner_with_rspamd_header_ok() {
  mkt_test_setup();
  $r = mkt_ingest(mkt_test_mail(['headers' => ['x-spamd-result' => ['default: False [-1.2 / 15.0]; DMARC_POLICY_ALLOW(-0.5)[example.com]']]]));
  assert_eq('command', $r['kind']);
}
function test_duplicate_message_id_ignored() {
  mkt_test_setup();
  $m = mkt_test_mail(); mkt_ingest($m);
  $r = mkt_ingest($m);
  assert_eq('ignored', $r['kind']); assert_eq('duplicate', $r['reason']); assert_eq(1, mkt_test_jobs());
}
function test_eleventh_command_in_a_day_ignored() {
  mkt_test_setup();
  for ($i = 0; $i < 10; $i++) assert_eq('command', mkt_ingest(mkt_test_mail())['kind']);
  $r = mkt_ingest(mkt_test_mail());
  assert_eq('ignored', $r['kind']); assert_eq('rate', $r['reason']); assert_eq(10, mkt_test_jobs());
  assert_eq(1, (int)mkt_db()->query("SELECT COUNT(*) FROM events WHERE kind='mail_rate'")->fetchColumn());
  $GLOBALS['TS_NOW'] += 86401;
  assert_eq('command', mkt_ingest(mkt_test_mail())['kind']);
}
function test_reply_by_subject_tag_and_by_in_reply_to() {
  mkt_test_setup();
  mkt_db()->exec("INSERT INTO campaigns (id, name) VALUES (7, 'c')");
  mkt_db()->exec("INSERT INTO versions (id, campaign_id, n, message_id) VALUES (70, 7, 2, '<appr@thesunny.in>')");
  $r = mkt_ingest(mkt_test_mail(['subject' => 'Re: AI Marketing Agent [MA-7v2]', 'text' => "Make it shorter\n\nOn Mon, X wrote:\n> old"]));
  assert_eq('reply', $r['kind']);
  $j = mkt_db()->query("SELECT payload_json FROM jobs WHERE kind='reply'")->fetchColumn();
  assert_eq(['mail_id' => $r['mail_id'], 'version_id' => 70], json_decode($j, true));
  assert_eq('Make it shorter', mkt_db()->query('SELECT text FROM mails WHERE id=' . $r['mail_id'])->fetchColumn());
  $r2 = mkt_ingest(mkt_test_mail(['subject' => 'Re: hello', 'in_reply_to' => '<appr@thesunny.in>']));
  assert_eq('reply', $r2['kind']);
  $r3 = mkt_ingest(mkt_test_mail(['subject' => 'Re: x [MA-7v9]']));
  assert_eq('ignored', $r3['kind']); assert_eq('unknown_version', $r3['reason']);
}
function test_strip_quote_gmail_en_hi_outlook_and_gt() {
  $top = "Change the headline\nThanks";
  $samples = [
    "$top\n\nOn Mon, 21 Dec 2026 at 10:00, Sunny <a@b.com> wrote:\n> quoted\n> more",
    "$top\n\n21 दिसंबर 2026 को 10:00 am, Sunny <a@b.com> ने लिखा:\n> quoted",
    "$top\n\n-----Original Message-----\nFrom: x\nSent: y\nquoted",
    "$top\n\nFrom: Sunny <a@b.com>\nSent: Monday\nTo: me\nquoted",
    "$top\n> quoted line\n> another\nafter",
  ];
  foreach ($samples as $i => $s) assert_eq($top, mkt_strip_quote($s), "sample $i");
  assert_eq("a\nb", mkt_strip_quote("a\nb"));
}
function test_hindi_encoded_subject_kept() {
  mkt_test_setup();
  $subj = 'दिवाली अभियान बनाओ';
  $r = mkt_ingest(mkt_test_mail(['subject' => $subj, 'text' => 'हिंदी में पोस्ट बनाओ']));
  assert_eq('command', $r['kind']);
  assert_eq($subj, mkt_db()->query('SELECT subject FROM mails WHERE id=' . $r['mail_id'])->fetchColumn());
  assert_eq('हिंदी में पोस्ट बनाओ', mkt_db()->query('SELECT text FROM mails WHERE id=' . $r['mail_id'])->fetchColumn());
}
function test_attachments_counted_and_second_command_independent() {
  mkt_test_setup();
  $a = mkt_ingest(mkt_test_mail(['attachments' => 2]));
  $b = mkt_ingest(mkt_test_mail());
  assert_eq(2, (int)mkt_db()->query('SELECT attachments_ignored FROM mails WHERE id=' . $a['mail_id'])->fetchColumn());
  assert_eq(2, (int)mkt_db()->query("SELECT COUNT(*) FROM jobs WHERE kind='make_brief'")->fetchColumn());
  assert_true($a['mail_id'] !== $b['mail_id']);
}
function test_forged_angle_display_name_rejected() {
  mkt_test_setup();
  $h = ['authentication-results' => ['mail.thesunny.in; dmarc=pass header.from=evil.com']];
  $r = mkt_ingest(mkt_test_mail(['from' => '"<owner@example.com>" <attacker@evil.com>', 'headers' => $h]));
  assert_eq('ignored', $r['kind']); assert_eq(0, mkt_test_jobs());
  assert_eq('not_owner', mkt_ingest(mkt_test_mail(['from' => '<owner@example.com> <attacker@evil.com>', 'headers' => $h]))['reason']);
  assert_eq('attacker@evil.com', mkt_addr('"<owner@example.com>" <attacker@evil.com>'));
}
function test_dmarc_pass_for_other_header_from_not_enough() {
  mkt_test_setup();
  $h = ['authentication-results' => ['mail.thesunny.in; dmarc=pass header.from=evil.com']];
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => $h]))['reason']);
}
function test_forged_auth_results_below_real_one_ignored() {
  mkt_test_setup();
  $h = ['authentication-results' => ['mail.thesunny.in; dmarc=fail header.from=example.com', 'x; dmarc=pass header.from=example.com']];
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => $h]))['reason']);
}
function test_wrong_authserv_id_is_no_auth() {
  mkt_test_setup();
  $h = ['authentication-results' => ['evil.example; dmarc=pass header.from=example.com']];
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => $h]))['reason']);
  mkt_setting_set('auth_serv_id', 'EVIL.example');
  assert_eq('command', mkt_ingest(mkt_test_mail(['headers' => $h]))['kind']);
}
function test_only_topmost_spamd_result_trusted() {
  mkt_test_setup();
  $h = ['x-spamd-result' => ['default: False [1 / 15]', 'DMARC_POLICY_ALLOW(-0.5)']];
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => $h]))['reason']);
}

// ---------- final review: sender check hardening ----------
function test_spamd_symbol_forged_inside_options_rejected() {
  mkt_test_setup();
  $forged = 'default: False [1.0 / 15.0]; FROM_NEQ_ENVFROM(0.00)[owner@gmail.com,DMARC_POLICY_ALLOW@evil.test]; R_SPF_ALLOW(-0.2)[+ip4:1.2.3.4]';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['x-spamd-result' => [$forged]]]))['reason']);
  $forged2 = 'default: False [1.0 / 15.0]; FROM_NEQ_ENVFROM(0.00)[x,DMARC_POLICY_ALLOW(-0.5)[example.com,none]]';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['x-spamd-result' => [$forged2]]]))['reason'], 'symbol after a comma is an option');
  $other = 'default: False [-1.0 / 15.0]; DMARC_POLICY_ALLOW(-0.5)[evil.test,none]';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['x-spamd-result' => [$other]]]))['reason'], 'allow for another domain');
  $both = 'default: False [1.0 / 15.0]; DMARC_POLICY_ALLOW(-0.5)[example.com,none]; DMARC_POLICY_REJECT(2.0)[example.com,reject]';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['x-spamd-result' => [$both]]]))['reason'], 'any DMARC failure symbol rejects');
  $real = "default: False [-1.2 / 15.0];\n\tDMARC_POLICY_ALLOW(-0.50)[Example.COM,none]; R_DKIM_ALLOW(-0.20)[example.com:s=a]";
  assert_eq('command', mkt_ingest(mkt_test_mail(['headers' => ['x-spamd-result' => [$real]]]))['kind'], 'real symbol, domain case-insensitive');
}
function test_auth_results_quoted_dmarc_pass_not_trusted() {
  mkt_test_setup();
  $ar = 'mail.thesunny.in; dkim=none; spf=pass smtp.mailfrom="x;dmarc=pass header.from=example.com"@evil.test';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => [$ar]]]))['reason']);
  $ar2 = 'mail.thesunny.in; spf=pass smtp.mailfrom=a@evil.test (dmarc=pass header.from=example.com)';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => [$ar2]]]))['reason'], 'comment ignored');
  $ar3 = 'mail.thesunny.in; spf=pass reason="dmarc=pass header.from=example.com"';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => [$ar3]]]))['reason'], 'quoted value ignored');
  $ok = 'mail.thesunny.in; dkim=pass (2048-bit key; unprotected) header.d=example.com header.s=s1; dmarc=pass (p=none; dis=none) header.from=example.com';
  assert_eq('command', mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => [$ok]]]))['kind'], 'comments with ; do not split');
}
function test_auth_results_pass_then_fail_rejected() {
  mkt_test_setup();
  $ar = 'mail.thesunny.in; dmarc=pass header.from=example.com; dmarc=fail header.from=example.com';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => [$ar]]]))['reason']);
  $ar2 = 'mail.thesunny.in; dkim=pass header.d=example.com; dmarc=fail (p=reject) header.from=example.com';
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => ['authentication-results' => [$ar2]]]))['reason'], 'dkim pass does not beat dmarc fail');
}
function test_from_with_comment_or_two_addresses_refused() {
  mkt_test_setup();
  foreach (['attacker@evil.test (<owner@example.com>)', 'owner@example.com (attacker@evil.test)', 'Owner (work) <owner@example.com>',
            'owner@example.com, attacker@evil.test', 'attacker@evil.test owner@example.com', '"unbalanced <owner@example.com>'] as $from) {
    assert_eq('', mkt_addr($from), $from);
    assert_eq('not_owner', mkt_ingest(mkt_test_mail(['from' => $from]))['reason'], $from);
  }
  assert_eq('owner@example.com', mkt_addr('"Sunny (Work), Owner" <owner@example.com>'), 'quoted display name may hold anything');
  assert_eq('owner@example.com', mkt_addr('owner@example.com'));
}

// ---------- final review: auto-reply / loop guard ----------
function test_auto_replies_and_bulk_mail_ignored() {
  mkt_test_setup();
  $auth = ['authentication-results' => ['mail.thesunny.in; dmarc=pass header.from=example.com']];
  foreach ([['auto-submitted' => ['auto-replied']], ['auto-submitted' => ['Auto-Generated; owner-email="x@y"']], ['precedence' => ['bulk']], ['precedence' => ['Junk']],
            ['precedence' => ['auto_reply']], ['precedence' => ['list']], ['x-autoreply' => ['yes']], ['x-autorespond' => ['1']]] as $h) {
    $r = mkt_ingest(mkt_test_mail(['headers' => $auth + $h]));
    assert_eq('ignored', $r['kind'], json_encode($h)); assert_eq('auto_reply', $r['reason'], json_encode($h));
    assert_eq('auto_reply', mkt_db()->query('SELECT reason FROM mails WHERE id = ' . $r['mail_id'])->fetchColumn());
  }
  assert_eq(0, mkt_test_jobs());
  assert_eq('command', mkt_ingest(mkt_test_mail(['headers' => $auth + ['auto-submitted' => ['no'], 'precedence' => ['normal']]]))['kind'], 'Auto-Submitted: no is a person');
}
function test_reply_daily_cap() {
  mkt_test_setup();
  $db = mkt_db();
  $db->exec("INSERT INTO campaigns (name, status, current_version, created_at) VALUES ('C', 'draft', 1, 1)");
  $cid = (int)$db->lastInsertId();
  $db->exec("INSERT INTO versions (campaign_id, n, status) VALUES ($cid, 1, 'sent')");
  for ($i = 0; $i < MKT_REPLY_PER_DAY; $i++) assert_eq('reply', mkt_ingest(mkt_test_mail(['subject' => "Re: x [MA-{$cid}v1]"]))['kind']);
  $r = mkt_ingest(mkt_test_mail(['subject' => "Re: x [MA-{$cid}v1]"]));
  assert_eq('ignored', $r['kind']); assert_eq('reply_cap', $r['reason']);
  $GLOBALS['TS_NOW'] += 86401;
  assert_eq('reply', mkt_ingest(mkt_test_mail(['subject' => "Re: x [MA-{$cid}v1]"]))['kind'], 'next day');
}
function test_imap_passes_auto_headers_to_ingest() {
  $raw = imap_test_raw();
  $raw['header'] = "Auto-Submitted: auto-replied\r\nPrecedence: bulk\r\nX-Autoreply: yes\r\n" . $raw['header'];
  $m = imap_build_message($raw);
  assert_eq(['auto-replied'], $m['headers']['auto-submitted']); assert_eq(['bulk'], $m['headers']['precedence']); assert_eq(['yes'], $m['headers']['x-autoreply']);
}

// Owner mail sent through our own Mailcow with SMTP AUTH (465/587): rspamd adds no Authentication-Results.
// Real header order (topmost first) as seen on the server 2026-12-27.
function mkt_test_local_hdrs(string $env = 'owner@example.com', string $sub = ''): array {
  return [
    'return-path' => ["<$env>"],
    'delivered-to' => ['agent@example.com'],
    'received' => [
      "from mail.endoliteindia.in ([172.22.1.253]) by 7a8a13887b80 with LMTP id UGArBvWNMGuGDQEAC4Hd8w (envelope-from <$env>) for <agent@example.com>; Sun, 27 Dec 2026 09:33:01 +0530",
      $sub !== '' ? $sub : 'from [127.0.0.1] (localhost [127.0.0.1]) by localhost (Mailerdaemon) with ESMTPSA id DB93913D1AB for <agent@example.com>; Sun, 27 Dec 2026 09:32:59 +0530 (IST)',
    ],
  ];
}
function test_owner_local_authenticated_submit_is_command() {
  mkt_test_setup();
  $r = mkt_ingest(mkt_test_mail(['from' => 'S U N N Y <owner@example.com>', 'headers' => mkt_test_local_hdrs()]));
  assert_eq('command', $r['kind']); assert_eq('ok', $r['reason']);
}
function test_local_submit_other_envelope_rejected() {
  mkt_test_setup();
  $r = mkt_ingest(mkt_test_mail(['headers' => mkt_test_local_hdrs('staff@example.com')]));
  assert_eq('no_auth', $r['reason']); assert_eq(0, mkt_test_jobs());
}
function test_port25_inbound_with_fake_esmtpsa_below_rejected() {
  mkt_test_setup();
  $h = mkt_test_local_hdrs('owner@example.com', 'from evil.test (unknown [203.0.113.9]) by mail.endoliteindia.in (Postfix) with ESMTPS id AB12 for <agent@example.com>; Sun, 27 Dec 2026 09:32:59 +0530 (IST)');
  $h['received'][] = 'from [127.0.0.1] (localhost [127.0.0.1]) by localhost (Mailerdaemon) with ESMTPSA id FAKE1 for <agent@example.com>; x';
  $r = mkt_ingest(mkt_test_mail(['headers' => $h]));
  assert_eq('no_auth', $r['reason']);
  // a HELO that imitates the anonymized submission header is still not the exact server line
  $h2 = mkt_test_local_hdrs('owner@example.com', 'from [127.0.0.1] (unknown [203.0.113.9]) by localhost (Mailerdaemon) with ESMTPSA id X for <agent@example.com>; x');
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => $h2]))['reason']);
}
function test_local_submit_return_path_mismatch_rejected() {
  mkt_test_setup();
  $h = mkt_test_local_hdrs(); $h['return-path'] = ['<staff@example.com>'];
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => $h]))['reason']);
}
function test_local_submit_can_be_switched_off() {
  mkt_test_setup(); mkt_setting_set('trust_local_submit', '0');
  assert_eq('no_auth', mkt_ingest(mkt_test_mail(['headers' => mkt_test_local_hdrs()]))['reason']);
}

// ---------- M4 Task 3: inbound mail routing per workspace ----------
const RT_AR = 'mail.thesunny.in; dkim=pass header.d=acme.example; dmarc=pass header.from=acme.example';
function rt_mail(array $o = []): array { return mkt_test_mail($o + ['from' => 'a@acme.example', 'headers' => ['authentication-results' => [RT_AR]]]); }
// Workspace 0 with owner_emails, member A (a@acme.example, verified) with workspace "Acme Tools". Leaves workspace 0 selected.
function rt_setup(array $limits = []): array {
  mkt_test_setup(); mkt_setting_set('owner_emails', 'owner@example.com,owner@example.in');
  $m = mkt_test_member('a@acme.example');
  if ($limits) mkt_test_plan($m['id'], $limits);
  $w = mkt_ws_create($m['id'], 'Acme Tools');
  mkt_ws_use(0); $GLOBALS['TS_MAIL_FAKE'] = [];
  return [$m, $w];
}
// Runs $fn inside workspace $w and returns to workspace 0.
function rt_in(int $w, callable $fn) { mkt_ws_use($w); try { return $fn(); } finally { mkt_ws_use(0); } }
function rt_count(int $w, string $sql): int { return (int)rt_in($w, fn() => mkt_db()->query($sql)->fetchColumn()); }

function test_member_mail_routes_to_own_workspace() {
  [, $w] = rt_setup();
  assert_eq(1, $w);
  $ws0 = rt_count(0, 'SELECT COUNT(*) FROM mails');
  $r = mkt_route_mail(rt_mail());
  assert_eq(1, $r['ws']); assert_eq('command', $r['kind']); assert_eq('ok', $r['reason']);
  assert_eq(1, rt_count(1, 'SELECT COUNT(*) FROM mails'));
  assert_eq(1, rt_count(1, "SELECT COUNT(*) FROM jobs WHERE kind = 'make_brief'"));
  assert_eq('a@acme.example', rt_in(1, fn() => mkt_db()->query('SELECT from_addr FROM mails')->fetchColumn()));
  assert_eq($ws0, rt_count(0, 'SELECT COUNT(*) FROM mails'), 'no new ws0 mails row');
  assert_eq(0, rt_count(0, 'SELECT COUNT(*) FROM jobs'));
  assert_eq(0, mkt_ws_current(), 'ends in workspace 0');
}
function test_member_mail_dmarc_fail_dropped() {
  rt_setup();
  $r = mkt_route_mail(rt_mail(['headers' => ['authentication-results' => ['mail.thesunny.in; dkim=pass header.d=acme.example; dmarc=fail header.from=acme.example']]]));
  assert_eq(1, $r['ws']); assert_eq('ignored', $r['kind']); assert_eq('no_auth', $r['reason']);
  assert_eq('no_auth', rt_in(1, fn() => mkt_db()->query('SELECT reason FROM mails')->fetchColumn()), 'row in ws1');
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM jobs'));
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
  assert_eq(0, mkt_ws_current());
}
function test_member_mail_dkim_other_domain_dropped() {
  rt_setup();
  $r = mkt_route_mail(rt_mail(['headers' => ['authentication-results' => ['mail.thesunny.in; dkim=pass header.d=evil.example']]]));
  assert_eq(1, $r['ws']); assert_eq('no_auth', $r['reason']);
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM jobs'));
}
function test_member_local_submit_not_trusted() {
  rt_setup();
  // the owner fixture passes in ws0 ...
  assert_eq('command', mkt_route_mail(mkt_test_mail(['from' => 'owner@example.com', 'headers' => mkt_test_local_hdrs()]))['kind']);
  // ... the same headers with A's address do not
  $r = mkt_route_mail(rt_mail(['headers' => mkt_test_local_hdrs('a@acme.example')]));
  assert_eq(1, $r['ws']); assert_eq('no_auth', $r['reason']);
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM jobs'));
}
function test_display_name_address_not_used() {
  rt_setup();
  $r = mkt_route_mail(rt_mail(['from' => '"owner@example.in" <a@acme.example>']));
  assert_eq(1, $r['ws']); assert_eq('command', $r['kind']);
  assert_eq(0, rt_count(0, 'SELECT COUNT(*) FROM jobs'));
  // and the reverse: a member address in the display name does not route an owner-domain stranger to the member
  $r2 = mkt_route_mail(mkt_test_mail(['from' => '"a@acme.example" <stranger@evil.example>', 'headers' => ['authentication-results' => ['mail.thesunny.in; dmarc=pass header.from=evil.example']]]));
  assert_eq(0, $r2['ws']); assert_eq('not_owner', $r2['reason']);
  assert_eq(1, rt_count(1, 'SELECT COUNT(*) FROM mails'));
}
function test_owner_address_wins_over_member() {
  mkt_test_setup(); mkt_setting_set('owner_emails', 'owner@example.com');
  $m = mkt_test_member('owner@example.com'); mkt_ws_create($m['id'], 'Owner Co'); mkt_ws_use(0);
  $r = mkt_route_mail(mkt_test_mail());
  assert_eq(0, $r['ws']); assert_eq('command', $r['kind']);
  assert_eq(1, rt_count(0, "SELECT COUNT(*) FROM jobs WHERE kind = 'make_brief'"));
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM mails'));
}
function test_unknown_sender_stays_ws0_not_owner() {
  rt_setup();
  $r = mkt_route_mail(mkt_test_mail(['from' => 'stranger@evil.example', 'headers' => ['authentication-results' => ['mail.thesunny.in; dmarc=pass header.from=evil.example']]]));
  assert_eq(0, $r['ws']); assert_eq('ignored', $r['kind']); assert_eq('not_owner', $r['reason']);
  assert_eq('not_owner', rt_in(0, fn() => mkt_db()->query('SELECT reason FROM mails')->fetchColumn()));
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM mails'));
  // an empty / refused From also stays in ws0
  assert_eq(0, mkt_route_mail(mkt_test_mail(['from' => 'a@acme.example, x@y.example']))['ws']);
}
function test_unverified_member_not_routed() {
  [$m] = rt_setup();
  db()->prepare('UPDATE users SET verified_at = NULL WHERE id = ?')->execute([$m['id']]);
  $r = mkt_route_mail(rt_mail());
  assert_eq(0, $r['ws']); assert_eq('not_owner', $r['reason']);
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM mails'));
  // a blocked member is not routed either
  db()->prepare('UPDATE users SET verified_at = 1, blocked = 1 WHERE id = ?')->execute([$m['id']]);
  assert_eq(0, mkt_route_mail(rt_mail())['ws']);
}
function test_member_brand_subject_picks_workspace() {
  [$m] = rt_setup(['mkt_max_brands' => 2]);
  $w2 = mkt_ws_create($m['id'], 'Bolt Bikes'); mkt_ws_use(0);
  assert_eq(2, $w2);
  $r = mkt_route_mail(rt_mail(['subject' => '[ bolt bikes ] Diwali post']));
  assert_eq(2, $r['ws']); assert_eq('command', $r['kind']);
  assert_eq(1, rt_count(2, "SELECT COUNT(*) FROM jobs WHERE kind = 'make_brief'"));
  $r2 = mkt_route_mail(rt_mail(['subject' => 'Diwali post']));
  assert_eq(1, $r2['ws']);
  $r3 = mkt_route_mail(rt_mail(['subject' => '[Other Brand] Diwali post']));
  assert_eq(1, $r3['ws'], 'unknown brand part: lowest workspace');
  // a deleted workspace is never chosen, also not by its name
  db()->exec("UPDATE mkt_workspaces SET status = 'deleted' WHERE id = 2");
  assert_eq(1, mkt_route_mail(rt_mail(['subject' => '[Bolt Bikes] again']))['ws']);
}
function test_member_reply_tag_routes_by_ws() {
  [$m] = rt_setup(['mkt_max_brands' => 2]);
  $w2 = mkt_ws_create($m['id'], 'Bolt Bikes');
  rt_in($w2, function () {
    mkt_db()->exec("INSERT INTO campaigns (id, name, status, current_version, created_at) VALUES (1, 'C', 'draft', 1, 1)");
    mkt_db()->exec("INSERT INTO versions (id, campaign_id, n, status) VALUES (10, 1, 1, 'sent')");
  });
  $r = mkt_route_mail(rt_mail(['subject' => 'Re: x [MA2-1v1]']));
  assert_eq(2, $r['ws']); assert_eq('reply', $r['kind']);
  assert_eq(['mail_id' => $r['mail_id'], 'version_id' => 10], json_decode((string)rt_in(2, fn() => mkt_db()->query("SELECT payload_json FROM jobs WHERE kind = 'reply'")->fetchColumn()), true));
  // an owner-style tag in a member mail does not resolve
  $r2 = mkt_route_mail(rt_mail(['subject' => 'Re: x [MA-1v1] [Bolt Bikes]']));
  assert_eq(2, $r2['ws']); assert_eq('ignored', $r2['kind']); assert_eq('unknown_version', $r2['reason']);
  assert_eq(0, mkt_ws_current());
}
function test_member_tag_of_foreign_ws_not_used() {
  rt_setup();
  signed_up_verified('b@bolt.example'); $b = user_by_email('b@bolt.example');
  db()->prepare("INSERT INTO mkt_workspaces (id, user_id, name, created_at) VALUES (9, ?, 'Bolt Bikes', 1)")->execute([$b['id']]);
  $r = mkt_route_mail(rt_mail(['subject' => 'Re: x [MA9-1v1]']));
  assert_eq(1, $r['ws']); assert_eq('ignored', $r['kind']); assert_eq('unknown_version', $r['reason']);
  assert_true(!file_exists(mkt_ws_dir() . '/w9.sqlite'), 'nothing written in ws9');
  // B's brand name in A's subject does not pick B's workspace either
  assert_eq(1, mkt_route_mail(rt_mail(['subject' => '[Bolt Bikes] post']))['ws']);
  assert_true(!file_exists(mkt_ws_dir() . '/w9.sqlite'), 'still nothing in ws9');
}
function test_member_command_cap_shared_with_dashboard() {
  rt_setup();
  $ins = function (int $n, int $from) { rt_in(1, function () use ($n, $from) {
    $st = mkt_db()->prepare("INSERT INTO mails (message_id, from_addr, subject, received, auth_result, status, kind, text, reason) VALUES (?, 'a@acme.example', 's', ?, ?, 'new', 'command', 't', 'ok')");
    for ($i = 0; $i < $n; $i++) $st->execute(["<old" . ($from + $i) . "@x>", now() - 100, ($from + $i) < 5 ? 'dashboard' : 'x']);
  }); };
  $ins(15, 0);
  assert_eq('command', mkt_route_mail(rt_mail())['kind'], 'the owner cap of 10 does not apply to members');
  $ins(4, 15);
  assert_eq(20, rt_count(1, "SELECT COUNT(*) FROM mails WHERE kind = 'command'"));
  assert_eq(5, rt_count(1, "SELECT COUNT(*) FROM mails WHERE auth_result = 'dashboard'"));
  $r = mkt_route_mail(rt_mail());
  assert_eq(1, $r['ws']); assert_eq('ignored', $r['kind']); assert_eq('rate', $r['reason']);
  assert_eq(MKT_MEMBER_CMD_PER_DAY, 20);
}
function test_owner_cap_still_10() {
  mkt_test_setup();
  for ($i = 0; $i < 10; $i++) assert_eq('command', mkt_route_mail(mkt_test_mail())['kind']);
  $r = mkt_route_mail(mkt_test_mail());
  assert_eq(0, $r['ws']); assert_eq('rate', $r['reason']); assert_eq(10, mkt_test_jobs());
}
function test_member_read_only_mail_ignored() {
  [$m, $w] = rt_setup();
  db()->exec("UPDATE mkt_workspaces SET status = 'suspended' WHERE id = $w");
  $r = mkt_route_mail(rt_mail());
  assert_eq(1, $r['ws']); assert_eq('ignored', $r['kind']); assert_eq('read_only', $r['reason']);
  assert_eq(0, rt_count(1, 'SELECT COUNT(*) FROM jobs'));
  assert_eq([], $GLOBALS['TS_MAIL_FAKE']);
  assert_true(mkt_member_read_only($m['id'], $w));
  db()->exec("UPDATE mkt_workspaces SET status = 'active' WHERE id = $w");
  assert_true(!mkt_member_read_only($m['id'], $w));
  // an expired plan with no purchased credits is read-only too (the M3 guard rule)
  db()->prepare('UPDATE users SET trial_ends = ? WHERE id = ?')->execute([now() - 10, $m['id']]);
  assert_true(mkt_member_read_only($m['id'], $w));
  assert_eq('read_only', mkt_route_mail(rt_mail())['reason']);
}
