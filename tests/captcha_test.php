<?php
function cap_answer(array $c): string { [$a, $b] = array_map('intval', explode('+', $c['q'])); return (string)($a + $b); }
function with_key(): void { $f = sys_get_temp_dir() . '/ts-test-captcha.key'; file_put_contents($f, str_repeat('k', 64)); putenv("TS_CAPTCHA_KEY=$f"); }
function test_captcha_right_answer() { with_key(); $c = captcha_new(); assert_true(captcha_check(cap_answer($c), $c['token'])); }
function test_captcha_wrong_answer() { with_key(); $c = captcha_new(); assert_true(!captcha_check('99', $c['token'])); }
function test_captcha_single_use() { with_key(); $c = captcha_new(); captcha_check(cap_answer($c), $c['token']); assert_true(!captcha_check(cap_answer($c), $c['token']), 'reused'); }
function test_captcha_expired() { with_key(); $c = captcha_new(); $GLOBALS['TS_NOW'] = time() + 1801; assert_true(!captcha_check(cap_answer($c), $c['token'])); }
function test_captcha_garbage_token() { with_key(); assert_true(!captcha_check('5', 'abc')); assert_true(!captcha_check('5', '')); }
function test_mail_fake_capture() {
  assert_true(mail_send('a@b.co', 'Hello subject', "body"));
  assert_eq(1, count($GLOBALS['TS_MAIL_FAKE'])); assert_eq('Hello subject', $GLOBALS['TS_MAIL_FAKE'][0][1]);
}
function test_mail_fake_dir_writes_txt_file() {
  $d = sys_get_temp_dir() . '/ts-mailfake-' . bin2hex(random_bytes(4)); mkdir($d);
  unset($GLOBALS['TS_MAIL_FAKE']); putenv("TS_MAIL_FAKE_DIR=$d");
  try {
    assert_true(mail_send('a@b.co', 'Dir subject', "line one\nCode 123456", 'r@b.co'));
    $files = glob("$d/*.txt"); assert_eq(1, count($files));
    $t = file_get_contents($files[0]);
    assert_true(strpos($t, "To: a@b.co\n") === 0); assert_true(strpos($t, 'Subject: Dir subject') !== false);
    assert_true(strpos($t, 'Reply-To: r@b.co') !== false); assert_true(strpos($t, 'Code 123456') !== false);
  } finally { putenv('TS_MAIL_FAKE_DIR'); array_map('unlink', glob("$d/*")); rmdir($d); $GLOBALS['TS_MAIL_FAKE'] = []; }
}
function test_mail_fake_dir_missing_dir_is_ignored() {
  unset($GLOBALS['TS_MAIL_FAKE']); putenv('TS_MAIL_FAKE_DIR=' . sys_get_temp_dir() . '/ts-no-such-dir-xyz');
  $tried = false; try { mail_send('a@b.co', 'S', 'b'); } catch (Throwable $e) { $tried = true; } finally { putenv('TS_MAIL_FAKE_DIR'); $GLOBALS['TS_MAIL_FAKE'] = []; }
  assert_true($tried, 'falls through to SMTP when the dir does not exist');
}
