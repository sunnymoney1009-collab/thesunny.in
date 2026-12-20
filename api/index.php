<?php
// Front controller for https://thesunny.in/api/* (and nginx auth_request /api/auth-check).
require __DIR__ . '/boot.php';
header('X-Content-Type-Options: nosniff');
try {
  json_out(route($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/'));
} catch (Throwable $e) {
  error_log('thesunny api: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
  json_out(['ok' => false, 'msg' => 'Something went wrong. Please try again.'], 500);
}
