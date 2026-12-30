<?php
// auto_prepend_file for one php-cgi request started by tv_request() (tests/tv/helpers.php). Not used in production.
// Reads the spec file named by TV_TEST_SPEC:
//   central       => [path => response array | null]  answers of the fake thesunny.in (null = network error)
//   session_patch => [k => v]                          merged into the session before the page runs (e.g. old times)
// and writes the final session, its id and every central call to <spec>.out when the request ends (exit included).
$__spec = json_decode((string)file_get_contents((string)getenv('TV_TEST_SPEC')), true);
$GLOBALS['TV_TEST_CALLS'] = [];
$GLOBALS['TV_CENTRAL_FAKE'] = function (string $path, array $body) use ($__spec) {
    $GLOBALS['TV_TEST_CALLS'][] = ['path' => $path, 'body' => $body];
    return $__spec['central'][$path] ?? null;
};
session_start();
foreach ($__spec['session_patch'] ?? [] as $k => $v) $_SESSION[$k] = $v;
register_shutdown_function(function () {
    file_put_contents(getenv('TV_TEST_SPEC') . '.out', json_encode([
        'session_id' => session_status() === PHP_SESSION_ACTIVE ? session_id() : '',
        'session' => $_SESSION ?? [],
        'calls' => $GLOBALS['TV_TEST_CALLS'],
    ]));
});
unset($__spec);
