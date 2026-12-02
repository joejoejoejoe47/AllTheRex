<?php
declare(strict_types=1);

/**
 * Local preview from the repo root:
 *   php -S 127.0.0.1:8877 -t . movies/dev-router.php
 * Then open http://127.0.0.1:8877/movies/
 */
$uri = rawurldecode((string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'));
if ($uri === '/movies') {
    header('Location: /movies/', true, 302);
    return true;
}
if (!str_starts_with($uri, '/movies/')) {
    return false;
}
$rel = substr($uri, strlen('/movies'));
if ($rel === '') {
    $rel = '/';
}
if (preg_match('#^/(data|lib|tests)(/|$)#', $rel) || preg_match('#^/(config\\.php|config\\.sample\\.php|dev-router\\.php)$#', $rel)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found\n";
    return true;
}
$file = __DIR__ . $rel;
if ($rel !== '/' && is_file($file) && !preg_match('/\\.php$/i', $file)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/movies/index.php';
require __DIR__ . '/index.php';
