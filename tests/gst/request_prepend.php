<?php
// auto_prepend_file for one php-cgi request started by gst_request() (tests/gst/helpers.php). Not used in production.
// Reads the spec file named by GST_TEST_SPEC:
//   central       => [path => response array | null]  answers of the fake thesunny.in (null = network error)
//   session_patch => [k => v]                          merged into the session before the page runs (e.g. old times)
//   nonce         => string                            when set, redeem answers {ok:false} unless body n equals it
//                                                      (as thesunny.in compares the grant's nonce hash, R7)
// and writes the final session, its id and every central call to <spec>.out when the request ends (exit included).
$__spec = json_decode((string)file_get_contents((string)getenv('GST_TEST_SPEC')), true);
$GLOBALS['GST_TEST_CALLS'] = [];
$GLOBALS['GST_CENTRAL_FAKE'] = function (string $path, array $body) use ($__spec) {
    $GLOBALS['GST_TEST_CALLS'][] = ['path' => $path, 'body' => $body];
    if ($path === '/api/sso/redeem' && isset($__spec['nonce']) && ($body['n'] ?? null) !== $__spec['nonce']) return ['ok' => false, 'msg' => 'Invalid or expired token.'];
    return $__spec['central'][$path] ?? null;
};
session_name('gstbill');
session_start();
foreach ($__spec['session_patch'] ?? [] as $k => $v) $_SESSION[$k] = $v;
register_shutdown_function(function () {
    file_put_contents(getenv('GST_TEST_SPEC') . '.out', json_encode([
        'session_id' => session_status() === PHP_SESSION_ACTIVE ? session_id() : '',
        'session' => $_SESSION ?? [],
        'calls' => $GLOBALS['GST_TEST_CALLS'],
    ]));
});
unset($__spec);
