<?php
// The only door the phone gets into a standalone Cantoria: this one page. Everything else on the computer's Cantoria stays out of reach.
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_file(__DIR__ . '/karaoke_standalone.json') && ($p === '/' || $p === '/phone.php')) { require __DIR__ . '/phone.php'; return true; }
// The QR square, for a browser ON THIS COMPUTER only: it carries the phone key. Anything arriving through Tailscale carries X-Forwarded-For and is refused.
if ($p === '/square' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true) && empty($_SERVER['HTTP_X_FORWARDED_FOR'])
    && preg_match('/^(127\.0\.0\.1|localhost)(:\d+)?$/', (string)($_SERVER['HTTP_HOST'] ?? ''))) {
    $f = is_file(__DIR__ . '/phone_square.html') ? __DIR__ . '/phone_square.html' : (getenv('HOME') ?: '') . '/.cantoria_phone_square.html';
    if (is_file($f)) {
        header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store'); header('X-Frame-Options: DENY');
        echo str_replace(['on your iPhone', 'your iPhone camera'], ['on your iPhone or iPad', 'the camera of the iPhone or iPad'], file_get_contents($f));
        return true;
    }
}
http_response_code(404); return true;
