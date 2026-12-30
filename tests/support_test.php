<?php
function sp_user(string $email = 'sunny@mail.com'): array { signed_up_verified($email); return user_by_email($email); }
function sp_ticket(array $u, string $project = '', string $subject = 'Cannot login'): int { $r = call('ticket_create', $u, ['subject' => $subject, 'body' => 'Please help me', 'project' => $project]); assert_eq(true, $r['ok'], $r['msg'] ?? ''); return $r['id']; }

function test_ticket_create_mails_admin() {
  $u = sp_user(); $id = sp_ticket($u);
  $m = end($GLOBALS['TS_MAIL_FAKE']);
  assert_eq('info@thesunny.in', $m[0]); assert_eq("[Ticket #$id] Cannot login", $m[1]); assert_eq('sunny@mail.com', $m[3]);
  assert_eq('open', tickets_mine($u)[0]['status']);
}
function test_ticket_limits() {
  $u = sp_user();
  assert_eq(false, call('ticket_create', $u, ['subject' => 'ab', 'body' => 'hello'])['ok']);
  assert_eq(false, call('ticket_create', $u, ['subject' => 'Valid subject', 'body' => 'hello', 'project' => 'nope'])['ok']);
  for ($i = 0; $i < 5; $i++) sp_ticket($u);
  $r = call('ticket_create', $u, ['subject' => 'Sixth one', 'body' => 'hello']);
  assert_eq(false, $r['ok']); assert_eq('Too many new tickets. Please wait a while.', $r['msg']);
}
function test_ticket_of_other_user_404() {
  $a = sp_user('a@mail.com'); $b = sp_user('b@mail.com'); $id = sp_ticket($a);
  assert_eq(null, ticket_get($b, $id));
  assert_eq(false, call('ticket_reply', $b, $id, 'hijack')['ok']);
  assert_eq(false, call('ticket_close', $b, $id)['ok']);
  $t = ticket_get($a, $id); assert_eq('open', $t['status']); assert_eq(1, count($t['msgs']));
}
function test_staff_reply_marks_answered_mails_and_notifies() {
  $u = sp_user(); $id = sp_ticket($u); $n = count($GLOBALS['TS_MAIL_FAKE']);
  assert_eq(true, ticket_reply_staff($id, 'We fixed it', 'admin', 0, null)['ok']);
  assert_eq('answered', ticket_get($u, $id)['status']);
  $m = end($GLOBALS['TS_MAIL_FAKE']); assert_eq($n + 1, count($GLOBALS['TS_MAIL_FAKE']));
  assert_eq('sunny@mail.com', $m[0]); assert_eq("Reply to your ticket #$id", $m[1]); assert_true(str_contains($m[2], 'https://thesunny.in/desk.html#tickets'));
  $nt = notifications_mine($u); assert_eq(1, $nt['unread']); assert_eq('/desk.html#tickets', $nt['items'][0]['link']);
  $msgs = ticket_get($u, $id)['msgs']; assert_eq('You', $msgs[0]['author']); assert_eq('Support', $msgs[1]['author']);
}
function test_customer_reply_reopens() {
  $u = sp_user(); $id = sp_ticket($u); ticket_reply_staff($id, 'Done', 'admin', 0, null); $n = count($GLOBALS['TS_MAIL_FAKE']);
  assert_eq(true, call('ticket_reply', $u, $id, 'Still broken')['ok']);
  assert_eq('open', ticket_get($u, $id)['status']); assert_eq($n + 1, count($GLOBALS['TS_MAIL_FAKE']));
  ticket_close($u, $id); assert_eq('closed', ticket_get($u, $id)['status']);
  call('ticket_reply', $u, $id, 'One more'); assert_eq('open', ticket_get($u, $id)['status']);
}
function test_staff_scope_hides_other_projects() {
  $u = sp_user(); $h = sp_ticket($u, 'hrms'); $g = sp_ticket($u, 'gst-bill'); $none = sp_ticket($u, '');
  $ids = array_column(tickets_staff(['hrms']), 'id'); assert_eq([$h], $ids);
  assert_eq(null, ticket_get_staff($g, ['hrms'])); assert_eq(null, ticket_get_staff($none, ['hrms']));
  assert_eq(false, ticket_reply_staff($g, 'hi there', 'padmin', 5, ['hrms'])['ok']);
  assert_eq(false, ticket_status_staff($g, 'closed', ['hrms'])['ok']);
  assert_eq(3, count(tickets_staff(null)));
  assert_eq('sunny@mail.com', ticket_get_staff($g, null)['email']);
  assert_eq(0, count(tickets_staff([])));
  ticket_status_staff($h, 'closed', null); assert_eq([$h], array_column(tickets_staff(null, 'closed'), 'id'));
}
function test_notify_rejects_bad_link() {
  $u = sp_user();
  foreach (['javascript:alert(1)', '//evil.com', 'https://evil.com/', 'https://thesunny.in.evil.com/', 'http://thesunny.in/x', '/x y'] as $l) assert_eq(false, notify(null, 'hi', $l)['ok'], $l);
  foreach (['', '/plans.html', 'https://bill.thesunny.in/x', 'https://thesunny.in/desk.html#t'] as $l) assert_eq(true, notify((int)$u['id'], 'hi', $l)['ok'], $l);
  assert_eq(false, notify(null, str_repeat('a', 201))['ok']); assert_eq(false, notify(null, '  ')['ok']); assert_eq(false, notify(9999, 'hi')['ok']);
  notify(null, "line1\nline2"); assert_eq('line1 line2', db()->query('SELECT text FROM notifications ORDER BY id DESC')->fetchColumn());
}
function test_broadcast_only_for_users_who_existed() {
  $GLOBALS['TS_NOW'] = 1800000000; $a = sp_user('a@mail.com');
  $GLOBALS['TS_NOW'] += 100; notify(null, 'Maintenance tonight');
  $GLOBALS['TS_NOW'] += 100; $b = sp_user('b@mail.com');
  assert_eq(1, count(notifications_mine($a)['items'])); assert_eq(0, count(notifications_mine($b)['items']));
}
function test_read_all_clears_unread() {
  $u = sp_user(); notify(null, 'one'); notify((int)$u['id'], 'two');
  assert_eq(2, notifications_mine($u)['unread']);
  assert_eq(true, notifications_read_all($u)['ok']);
  $r = notifications_mine($u); assert_eq(0, $r['unread']); assert_eq(true, $r['items'][0]['read']);
  notify(null, 'three'); assert_eq(1, notifications_unread($u));
}
function test_me_has_unread_count() {
  $u = sp_user(); notify((int)$u['id'], 'hello'); $c = $GLOBALS['TS_COOKIE_OUT']['ts_sess'];
  $GLOBALS['TS_COOKIE_IN'] = ['ts_sess' => $c];
  assert_eq(1, call('me')['unread']);
}
function test_support_routes_need_login() {
  foreach (['/api/tickets', '/api/notifications'] as $p) assert_eq(401, call(fn() => route('GET', $p))['_status'] ?? 200);
}
