<?php
function test_totp_rfc6238_vector() { assert_eq('287082', totp_now('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 59)); assert_eq('081804', totp_now('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 1111111109)); }
function test_totp_verify_window() {
  $s = b32_random(); $GLOBALS['TS_NOW'] = 1800000000;
  assert_true(totp_verify($s, totp_now($s, 1800000000 - 30))); assert_true(!totp_verify($s, totp_now($s, 1800000000 - 90))); assert_true(!totp_verify($s, 'abcdef'));
}
