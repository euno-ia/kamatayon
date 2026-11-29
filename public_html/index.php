<?php
declare(strict_types=1);
/*
 * DOCheck! Hostinger entry point.
 * Expected layout:
 *   domains/docheck.site/public_html/index.php
 *   domains/docheck.site/private/app/bootstrap.php
 */
$privateRoot = dirname(__DIR__) . '/private';
$bootstrap = $privateRoot . '/app/bootstrap.php';

if (!is_file($bootstrap)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'DOCheck deployment files are incomplete. Check the private folder placement.';
    exit;
}

require $bootstrap;

$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
if ($path === '/healthz') { header('Content-Type: text/plain'); echo 'ok'; exit; }   // for the host's health check; touches nothing

if (lc(env('FORCE_HTTPS')) === 'true' && !is_https()) {
    header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}
send_security_headers();
boot_session();

if ($path === '/api' || str_starts_with($path, '/api/')) {
    require $privateRoot . '/app/api.php';
    exit;
}

function render_app(bool $isAuthPage): never {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $view = dirname(__DIR__) . '/private/views/app.php';
    if (!is_file($view)) {
        http_response_code(500);
        echo 'DOCheck view file is missing.';
        exit;
    }
    require $view;
    exit;
}

if ($path === '/' || $path === '/index.php') {
    if (me_row()) { header('Location: /portal'); exit; }
    render_app(true);
}
if (preg_match('#^/reset/[^/]+$#', $path)) render_app(true);
if ($path === '/portal') {
    if (!me_row()) { header('Location: /'); exit; }
    render_app(false);
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
