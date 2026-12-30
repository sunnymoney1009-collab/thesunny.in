<?php
// Local dev only: php -S 127.0.0.1:8798 tests/dev-router.php  (static from site/, /api/* to api/index.php)
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($p === '/projects' || $p === '/projects.html' || $p === '/sitemap.xml' || strpos($p, '/p/') === 0) { require __DIR__ . '/../api/page.php'; return true; }
if (strpos($p, '/uploads/') === 0 && getenv('TS_UPLOADS')) { $u = rtrim(getenv('TS_UPLOADS'), '/') . '/' . basename($p); if (is_file($u)) { header('Content-Type: image/webp'); readfile($u); } else http_response_code(404); return true; }
if (strpos($p, '/api/') === 0) { require __DIR__ . '/../api/index.php'; return true; }
$f = __DIR__ . '/../site' . $p;
if (is_dir($f)) $f = rtrim($f, '/') . '/index.html';
if (!is_file($f) && is_file($f . '.html')) $f .= '.html';
if (!is_file($f)) { http_response_code(404); readfile(__DIR__ . '/../site/404.html'); return true; }
$types = ['html' => 'text/html; charset=utf-8', 'css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'json' => 'application/json'];
header('Content-Type: ' . ($types[pathinfo($f, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
readfile($f); return true;
