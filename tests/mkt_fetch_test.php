<?php
function test_ip_public_ranges() {
  foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', 'garbage'] as $ip) assert_true(!mkt_ip_public($ip), $ip);
  foreach (['8.8.8.8', '2606:4700:4700::1111', '::ffff:8.8.8.8'] as $ip) assert_true(mkt_ip_public($ip), $ip);
}
function test_fetch_refuses_private_host() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['10.0.0.5']]; $GLOBALS['MKT_FETCH_FAKE'] = fn() => throw new Exception('must not fetch');
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/'));
}
function test_fetch_refuses_mixed_private_answer() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34', '127.0.0.1']]; $GLOBALS['MKT_FETCH_FAKE'] = fn() => throw new Exception('must not fetch');
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/'));
}
function test_fetch_refuses_redirect_to_private() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34'], 'evil.abc.com' => ['127.0.0.1']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => ['code' => 302, 'headers' => ['location' => 'http://169.254.169.254/latest'], 'body' => ''];
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/'));
}
function test_fetch_refuses_redirect_to_rebound_private() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']]; $n = 0;
  $GLOBALS['MKT_FETCH_FAKE'] = function ($u) use (&$n) {
    if ($n++ === 0) { $GLOBALS['MKT_DNS_FAKE']['abc.com'] = ['127.0.0.1']; return ['code' => 302, 'headers' => ['location' => '/next'], 'body' => '']; }
    throw new Exception('must not fetch');
  };
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/'));
}
function test_fetch_pins_resolved_ip() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']]; $seen = [];
  $GLOBALS['MKT_FETCH_FAKE'] = function ($u, $ip) use (&$seen) { $seen[] = $ip; return ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => 'ok']; };
  $r = mkt_safe_fetch('https://abc.com/a', 'https://abc.com/'); assert_eq('ok', $r['body']); assert_eq('text/html', $r['type']); assert_eq(['93.184.216.34'], $seen);
}
function test_fetch_same_origin_only_and_http_to_https() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34'], 'other.com' => ['93.184.216.35']];
  assert_eq(null, mkt_safe_fetch('https://other.com/', 'https://abc.com/'));
  assert_eq(null, mkt_safe_fetch('ftp://abc.com/', 'https://abc.com/'));
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'http://abc.com/' ? ['code' => 301, 'headers' => ['location' => 'https://abc.com/'], 'body' => ''] : ['code' => 200, 'headers' => [], 'body' => 'yes'];
  assert_eq('https://abc.com/', mkt_safe_fetch('http://abc.com/', 'http://abc.com/')['url']);
}
function test_fetch_relative_redirect() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'https://abc.com/a/b' ? ['code' => 302, 'headers' => ['location' => '/c'], 'body' => ''] : ['code' => 200, 'headers' => [], 'body' => 'x'];
  assert_eq('https://abc.com/c', mkt_safe_fetch('https://abc.com/a/b', 'https://abc.com/')['url']);
}
function test_fetch_redirect_limit() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']]; $n = 0;
  $GLOBALS['MKT_FETCH_FAKE'] = function ($u) use (&$n) { $n++; return ['code' => 302, 'headers' => ['location' => 'https://abc.com/r' . $n], 'body' => '']; };
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/')); assert_eq(6, $n);
}
function test_fetch_body_cap_and_txt_fake() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn() => ['code' => 200, 'headers' => [], 'body' => str_repeat('a', 100)];
  assert_eq(100, strlen(mkt_safe_fetch('https://abc.com/', 'https://abc.com/', 100)['body']));
  $GLOBALS['MKT_TXT_FAKE'] = ['abc.com' => ['thesunny-verify=t']];
  assert_eq(['thesunny-verify=t'], mkt_dns_txt('abc.com')); assert_eq([], mkt_dns_txt('nope.com'));
}
function test_fetch_scheme_and_port_must_match_origin() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  foreach (['http://abc.com/', 'https://abc.com:6379/', 'https://abc.com:22/', 'http://abc.com:8080/'] as $loc) {
    $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'https://abc.com/' ? ['code' => 302, 'headers' => ['location' => $loc], 'body' => ''] : throw new Exception("must not fetch $u");
    assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/'), $loc);
  }
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'http://abc.com/' ? ['code' => 302, 'headers' => ['location' => 'https://abc.com:444/'], 'body' => ''] : throw new Exception('must not fetch');
  assert_eq(null, mkt_safe_fetch('http://abc.com/', 'http://abc.com/'));
}
function test_fetch_refuses_odd_hosts() {
  $GLOBALS['MKT_FETCH_FAKE'] = fn() => throw new Exception('must not fetch');
  foreach (['2130706433', '0x7f.1', '127.1', "caf\u{e9}.com", 'a_b.com', 'a!com'] as $h) {
    $GLOBALS['MKT_DNS_FAKE'] = [$h => ['93.184.216.34']];
    assert_eq(null, mkt_safe_fetch("http://$h/", "http://$h/"), $h);
  }
}
function test_fetch_oversize_body_is_null() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn() => ['code' => 200, 'headers' => [], 'body' => str_repeat('a', 11)];
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/', 10));
}
// The 15 s limit is the whole fetch (all hops), and each hop's transport timeout is the time left (M2 final review).
function test_fetch_deadline_covers_all_hops() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_CLOCK_FAKE'] = 1000.0; $timeouts = [];
  $GLOBALS['MKT_FETCH_FAKE'] = function ($u, $ip, $timeout = null) use (&$timeouts) {
    $timeouts[] = $timeout; $GLOBALS['MKT_CLOCK_FAKE'] += 8;
    return $u === 'https://abc.com/c' ? ['code' => 200, 'headers' => [], 'body' => 'x'] : ['code' => 302, 'headers' => ['location' => $u === 'https://abc.com/' ? '/b' : '/c'], 'body' => ''];
  };
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/'), 'third hop starts after 16 s');
  assert_eq([15.0, 7.0], $timeouts);
  $GLOBALS['MKT_CLOCK_FAKE'] = 2000.0; $timeouts = [];
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/', 2097152, 2005.0), 'caller deadline is shorter');
  assert_eq([5.0], $timeouts);
  $GLOBALS['MKT_CLOCK_FAKE'] = 3000.0; $timeouts = [];
  assert_eq('x', mkt_safe_fetch('https://abc.com/b', 'https://abc.com/')['body']);
  assert_eq([15.0, 7.0], $timeouts);
}
function test_fetch_reports_refused_cross_host_redirect() {
  $GLOBALS['MKT_DNS_FAKE'] = ['abc.com' => ['93.184.216.34'], 'www.abc.com' => ['93.184.216.34']];
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => $u === 'https://abc.com/' ? ['code' => 301, 'headers' => ['location' => 'https://www.abc.com/home?x=1'], 'body' => ''] : throw new Exception("must not fetch $u");
  $refused = 'unset';
  assert_eq(null, mkt_safe_fetch('https://abc.com/', 'https://abc.com/', 2097152, null, $refused));
  assert_eq('https://www.abc.com/', $refused);
  $GLOBALS['MKT_FETCH_FAKE'] = fn($u) => ['code' => 200, 'headers' => [], 'body' => 'ok'];
  mkt_safe_fetch('https://abc.com/', 'https://abc.com/', 2097152, null, $refused);
  assert_eq(null, $refused, 'reset on a normal fetch');
}
