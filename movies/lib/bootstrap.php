<?php
declare(strict_types=1);

/**
 * Morse Studios bootstrap.
 * Reuses the AllTheRex account helpers (lib/auth.php) and the rexsid session
 * so a sign-in here is an AllTheRex sign-in. When the site has no config.php
 * (local preview), accounts fall back to a SQLite file under movies/data/.
 */

if (!defined('REX_ROOT')) {
    define('REX_ROOT', dirname(__DIR__, 2));
}
if (!defined('MOVIES_ROOT')) {
    define('MOVIES_ROOT', dirname(__DIR__));
}

require_once REX_ROOT . '/lib/db.php';
require_once REX_ROOT . '/lib/schema.php';
require_once REX_ROOT . '/lib/helpers.php';
require_once REX_ROOT . '/lib/auth.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/games.php';
require_once __DIR__ . '/render.php';

function movies_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $file = MOVIES_ROOT . '/config.php';
    $loaded = is_file($file) ? require $file : [];
    $cfg = is_array($loaded) ? $loaded : [];
    return $cfg;
}

function movies_sqlite_path(): string
{
    $env = getenv('MOVIES_SQLITE');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    $cfg = movies_config();
    if (!empty($cfg['sqlite_path']) && is_string($cfg['sqlite_path'])) {
        return $cfg['sqlite_path'];
    }
    return MOVIES_ROOT . '/data/accounts.sqlite';
}

function movies_using_site_database(): bool
{
    $c = rex_config();
    return $c['db_name'] !== '' && $c['db_user'] !== '';
}

function movies_connect(): PDO
{
    if (isset($GLOBALS['REX_PDO']) && $GLOBALS['REX_PDO'] instanceof PDO) {
        return $GLOBALS['REX_PDO'];
    }
    if (movies_using_site_database()) {
        return db();
    }
    $path = movies_sqlite_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        rex_fatal('Morse Studios could not create its local account folder.');
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $GLOBALS['REX_PDO'] = $pdo;
    rex_install($pdo);
    return $pdo;
}

function movies_session(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    session_name('rexsid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function movies_base(): string
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/movies/index.php'));
    $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
    return ($dir === '' || $dir === '.') ? '' : $dir;
}

function movies_url(string $path = ''): string
{
    $path = ltrim($path, '/');
    $base = movies_base();
    return ($base === '' ? '' : $base) . '/' . $path;
}

function movies_asset(string $file): string
{
    $full = MOVIES_ROOT . '/assets/' . ltrim($file, '/');
    $v = is_file($full) ? (string)filemtime($full) : '1';
    return movies_url('assets/' . ltrim($file, '/')) . '?v=' . $v;
}

function movies_request_path(): string
{
    $uri = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $uri = rawurldecode($uri);
    $base = movies_base();
    if ($base !== '' && ($uri === $base || str_starts_with($uri, $base . '/'))) {
        $uri = substr($uri, strlen($base));
        if ($uri === false || $uri === '') {
            $uri = '/';
        }
    }
    if ($uri === '/index.php') {
        $p = $_GET['p'] ?? '';
        if (is_string($p) && $p !== '') {
            $uri = '/' . ltrim($p, '/');
        }
    }
    $uri = preg_replace('#/+#', '/', $uri) ?? '/';
    if (str_contains($uri, '..') || str_contains($uri, '\\')) {
        return '/';
    }
    $uri = rtrim($uri, '/');
    return $uri === '' ? '/' : $uri;
}

function movies_safe_next(?string $next): string
{
    $next = (string)$next;
    if ($next === '' || str_contains($next, '..') || str_contains($next, '\\') || str_contains($next, '//')) {
        return movies_url('');
    }
    $base = movies_base();
    $prefix = ($base === '' ? '' : $base);
    if ($next === $prefix || $next === $prefix . '/') {
        return movies_url('');
    }
    $pattern = '#^' . preg_quote($prefix, '#') . '(/[A-Za-z0-9._/-]*)?(\\?[A-Za-z0-9._=&%-]*)?$#';
    if ($prefix !== '' && preg_match($pattern, $next)) {
        return $next;
    }
    return movies_url('');
}

function movies_redirect(string $path): never
{
    header('Location: ' . $path);
    exit;
}

function movies_is_owner(?array $user): bool
{
    if (!$user) {
        return false;
    }
    $name = strtolower(trim((string)($user['display_name'] ?? '')));
    if ($name === 'mastergus') {
        return true;
    }
    $email = strtolower(trim((string)($user['email'] ?? '')));
    $list = movies_config()['owner_emails'] ?? [];
    if (!is_array($list)) {
        return false;
    }
    foreach ($list as $item) {
        if ($email !== '' && $email === strtolower(trim((string)$item))) {
            return true;
        }
    }
    return false;
}

function movies_booth_authorized(): bool
{
    $token = trim((string)(movies_config()['narration_token'] ?? ''));
    $presented = '';
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/^Bearer\s+(\S+)/i', $auth, $m)) {
        $presented = $m[1];
    }
    if ($presented === '') {
        $presented = trim((string)($_SERVER['HTTP_X_MORSE_BOOTH'] ?? ''));
    }
    if ($token !== '' && strlen($token) >= 16 && $presented !== '' && hash_equals($token, $presented)) {
        return true;
    }
    return movies_is_owner(current_user()) && csrf_ok();
}

function movies_json_body(): ?array
{
    $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
    if (!str_contains($type, 'application/json')) {
        return null;
    }
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function movies_json_out(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function movies_require_user(string $next): array
{
    $user = current_user();
    if (!$user) {
        movies_redirect(movies_url('login') . '?next=' . rawurlencode($next));
    }
    return $user;
}

function movies_security_headers(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Content-Security-Policy: ' . implode('; ', [
        "default-src 'self'",
        "script-src 'self'",
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com",
        "font-src https://fonts.gstatic.com data:",
        "img-src 'self' https: data:",
        "media-src 'self' https: blob:",
        "frame-src https:",
        "connect-src 'self' https:",
        "worker-src 'self' blob:",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
    ]));
}

if (!defined('MOVIES_LIBRARY')) {
    if (PHP_SAPI !== 'cli') {
        movies_security_headers();
        movies_session();
        movies_connect();
    }
}
