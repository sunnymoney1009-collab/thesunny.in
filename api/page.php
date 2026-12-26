<?php
// Front controller for the server-rendered public pages (/projects.html, /p/<slug>, /sitemap.xml; nginx routes them here).
// All decisions live in api/lib/pages.php (dispatch_page + page_response, unit-tested); this file only sends the result.
require __DIR__ . '/boot.php';
try {
  $res = page_response(dispatch_page($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/'));
} catch (Throwable $e) {
  error_log('thesunny page: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
  $res = page_response([500, '<!DOCTYPE html><meta charset="utf-8"><title>Error</title><p>Something went wrong. Please try again.</p>', 'text/html; charset=utf-8']);
}
http_response_code($res['status']);
foreach ($res['headers'] as $name => $value) header($name . ': ' . $value);
echo $res['body'];
