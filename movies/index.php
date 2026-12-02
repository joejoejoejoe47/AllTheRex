<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (str_ends_with($script, '/index.php')) {
        $uri = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
        $file = __DIR__ . $uri;
        if ($uri !== '/' && is_file($file) && !str_ends_with(strtolower($file), '.php')) {
            return false;
        }
    }
}

require __DIR__ . '/lib/bootstrap.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'HEAD') {
    $method = 'GET';
}
$path = movies_request_path();

if (preg_match('#^/(data|lib|tests)(/|$)#', $path) || preg_match('#^/(config\\.php|config\\.sample\\.php|dev-router\\.php)$#', $path)) {
    movies_message('Not found', 'That page is not on the shelf.', 404);
    exit;
}

try {
    movies_dispatch($method, $path);
} catch (Throwable $e) {
    error_log('[movies] ' . $e->getMessage());
    if (!headers_sent()) {
        movies_message('Something went wrong', 'The lamp flickered. Try the page again.', 500);
    }
}

function movies_dispatch(string $method, string $path): void
{
    if ($path === '/api/health' && $method === 'GET') {
        movies_json_out(['ok' => true, 'service' => 'morse-studios']);
    }
    if ($path === '/api/catalog' && $method === 'GET') {
        movies_json_out(movies_public_document());
    }
    if ($path === '/api/catalog' && $method === 'POST') {
        movies_api_catalog();
    }
    if ($path === '/api/live' && $method === 'GET') {
        $live = movies_live_settings();
        movies_json_out([
            'headline' => $live['headline'],
            'onAir' => $live['onAir'],
            'hasPicture' => $live['playbackUrl'] !== '',
        ]);
    }
    if ($path === '/api/games' && $method === 'GET') {
        $q = is_string($_GET['q'] ?? null) ? $_GET['q'] : '';
        movies_json_out(['games' => movies_search_games($q)]);
    }
    if ($path === '/api/board' && $method === 'GET') {
        $slug = movies_slugify((string)($_GET['game'] ?? ''));
        $state = movies_board_state($slug);
        if (!$state) {
            movies_json_out(['ok' => false, 'error' => 'No game with that name.'], 404);
        }
        movies_json_out($state);
    }
    if ($path === '/api/cue' && $method === 'GET') {
        movies_json_out(movies_cue());
    }
    if ($path === '/api/cue' && $method === 'POST') {
        movies_api_cue();
    }
    if ($path === '/api/me' && $method === 'GET') {
        $user = current_user();
        movies_json_out([
            'signedIn' => (bool)$user,
            'name' => $user['display_name'] ?? null,
            'owner' => movies_is_owner($user),
        ]);
    }

    if ($path === '/' && $method === 'GET') {
        movies_home();
        return;
    }
    if ($path === '/login') {
        movies_login($method);
        return;
    }
    if ($path === '/register') {
        movies_register($method);
        return;
    }
    if ($path === '/logout' && $method === 'POST') {
        movies_require_post();
        log_out();
        movies_redirect(movies_url(''));
    }
    if ($path === '/account' && $method === 'GET') {
        movies_account_page(movies_require_user(movies_url('account')));
        return;
    }
    if ($path === '/admin') {
        movies_admin($method);
        return;
    }
    if ($path === '/live' && $method === 'GET') {
        movies_require_user(movies_url('live'));
        movies_live_page();
        return;
    }
    if ($path === '/games' && $method === 'GET') {
        $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        if (mb_strlen($q) > 80) {
            $q = mb_substr($q, 0, 80);
        }
        movies_games_page($q);
        return;
    }
    if (preg_match('#^/games/([a-z0-9-]{1,80})$#', $path, $m) && $method === 'GET') {
        $game = movies_game($m[1]);
        if (!$game) {
            movies_message('No such game', 'That game is not on the Games Live list.', 404);
            return;
        }
        movies_require_user(movies_url('games/' . $game['slug']));
        $spin = null;
        if ((string)($_GET['spin'] ?? '') === '1') {
            $spin = random_int(0, count(movies_wheel_segments()) - 1);
        }
        movies_broadcast_page($game, $spin);
        return;
    }
    if (preg_match('#^/title/([a-z0-9-]{1,80})$#', $path, $m) && $method === 'GET') {
        $title = movies_title_by_slug($m[1]);
        if (!$title) {
            movies_message('Not on the shelf', 'That title has not been added.', 404);
            return;
        }
        movies_title_page($title);
        return;
    }
    if (preg_match('#^/(trailer|watch)/([a-z0-9-]{1,80})$#', $path, $m) && $method === 'GET') {
        $title = movies_title_by_slug($m[2]);
        if (!$title) {
            movies_message('Not on the shelf', 'That title has not been added.', 404);
            return;
        }
        if ($m[1] === 'watch') {
            movies_require_user(movies_url('watch/' . $title['slug']));
        }
        movies_player_page($title, $m[1] === 'trailer' ? 'trailer' : 'watch');
        return;
    }

    if (str_starts_with($path, '/api/')) {
        movies_json_out(['ok' => false, 'error' => 'Not found'], 404);
    }
    movies_message('Not found', 'That page is not on the shelf.', 404);
}

function movies_require_post(): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        movies_message('Method not allowed', 'That action uses a form.', 405);
        exit;
    }
    if (!csrf_ok()) {
        movies_message('Session expired', 'Go back, refresh the page, and try again.', 400);
        exit;
    }
}

function movies_login(string $method): void
{
    if (current_user()) {
        $next = movies_safe_next(is_string($_GET['next'] ?? null) ? $_GET['next'] : movies_url(''));
        movies_redirect($next);
    }
    $error = '';
    $email = '';
    $next = movies_safe_next((string)($_GET['next'] ?? $_POST['next'] ?? ''));
    if ($method === 'POST') {
        movies_require_post();
        $email = (string)($_POST['email'] ?? '');
        $next = movies_safe_next((string)($_POST['next'] ?? ''));
        if (login_blocked()) {
            $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
        } elseif (($uid = check_credentials($email, (string)($_POST['password'] ?? ''))) !== null) {
            log_in($uid);
            movies_redirect($next);
        } else {
            note_failed_login();
            $error = 'That email and password don\'t match.';
        }
    }
    movies_auth_page('login', $error, $email, '', $next);
}

function movies_register(string $method): void
{
    if (current_user()) {
        movies_redirect(movies_url(''));
    }
    $error = '';
    $email = '';
    $name = '';
    $next = movies_safe_next((string)($_GET['next'] ?? $_POST['next'] ?? ''));
    if ($method === 'POST') {
        movies_require_post();
        $email = (string)($_POST['email'] ?? '');
        $name = (string)($_POST['name'] ?? '');
        $next = movies_safe_next((string)($_POST['next'] ?? ''));
        [$uid, $errs] = register_user($email, $name, (string)($_POST['password'] ?? ''));
        if ($uid) {
            log_in($uid);
            flash('Welcome to Morse Studios.');
            movies_redirect($next);
        }
        $error = implode(' ', $errs);
    }
    movies_auth_page('register', $error, $email, $name, $next);
}

function movies_admin(string $method): void
{
    $user = movies_require_user(movies_url('admin'));
    if (!movies_is_owner($user)) {
        movies_message('Closed desk', 'The shelf is edited by the house account.', 403);
        return;
    }
    if ($method === 'POST') {
        movies_require_post();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save-title') {
            $slug = (string)($_POST['slug'] ?? '');
            $existing = ($slug !== '' && movies_title_by_slug($slug)) ? $slug : null;
            [$errors, $row] = movies_title_from_input($_POST, $existing);
            if ($errors) {
                movies_admin_page([
                    'errors' => $errors,
                    'which' => 'title',
                    'form' => $_POST,
                    'edit' => $existing ? movies_title_by_slug($existing) : null,
                ]);
                return;
            }
            movies_save_title($row);
            flash('Saved ' . $row['title'] . '.');
            movies_redirect(movies_url('admin'));
        }
        if ($action === 'delete-title') {
            $slug = movies_slugify((string)($_POST['slug'] ?? ''));
            if (movies_title_by_slug($slug)) {
                movies_delete_title($slug);
                flash('Removed from the shelf.');
            }
            movies_redirect(movies_url('admin'));
        }
        if ($action === 'save-live') {
            $errors = movies_save_live($_POST);
            if ($errors) {
                movies_admin_page(['errors' => $errors, 'which' => 'live']);
                return;
            }
            flash('The lamp is updated.');
            movies_redirect(movies_url('admin'));
        }
        if ($action === 'save-narration') {
            $errors = movies_save_narration($_POST);
            if ($errors) {
                movies_admin_page(['errors' => $errors, 'which' => 'narration']);
                return;
            }
            flash('Narrator updated.');
            movies_redirect(movies_url('admin'));
        }
        if ($action === 'save-cameras') {
            $errors = movies_save_cameras($_POST);
            if ($errors) {
                movies_admin_page(['errors' => $errors, 'which' => 'cameras']);
                return;
            }
            flash('Cameras updated.');
            movies_redirect(movies_url('admin'));
        }
        movies_message('Unknown action', 'That shelf action is not recognised.', 400);
        return;
    }
    $edit = null;
    $confirm = '';
    if (isset($_GET['edit'])) {
        $edit = movies_title_by_slug(movies_slugify((string)$_GET['edit']));
    }
    if (isset($_GET['delete'])) {
        $slug = movies_slugify((string)$_GET['delete']);
        if (movies_title_by_slug($slug)) {
            $confirm = $slug;
        }
    }
    movies_admin_page(['edit' => $edit, 'confirm' => $confirm]);
}

function movies_api_catalog(): void
{
    if (!movies_booth_authorized()) {
        movies_json_out(['ok' => false, 'error' => 'The shelf desk is closed.'], 403);
    }
    $body = movies_json_body();
    if ($body === null) {
        movies_json_out(['ok' => false, 'error' => 'Send JSON.'], 400);
    }
    if (!empty($body['delete'])) {
        $raw = trim((string)($body['slug'] ?? ''));
        $slug = movies_slugify($raw);
        if ($raw === '' || !movies_title_by_slug($slug)) {
            movies_json_out(['ok' => false, 'error' => 'No title with that slug.'], 404);
        }
        movies_delete_title($slug);
        movies_json_out(['ok' => true, 'deleted' => $slug]);
    }
    $existing = null;
    if (!empty($body['slug']) && movies_title_by_slug((string)$body['slug'])) {
        $existing = (string)$body['slug'];
    }
    [$errors, $row] = movies_title_from_input($body, $existing);
    if ($errors) {
        movies_json_out(['ok' => false, 'errors' => $errors], 422);
    }
    movies_save_title($row);
    movies_json_out(['ok' => true, 'title' => $row]);
}

function movies_api_cue(): void
{
    $body = movies_json_body();
    $text = '';
    $back = movies_url('games');
    if ($body !== null) {
        if (!movies_booth_authorized()) {
            movies_json_out(['ok' => false, 'error' => 'The booth is closed.'], 403);
        }
        $text = (string)($body['text'] ?? '');
    } else {
        movies_require_post();
        if (!movies_is_owner(current_user())) {
            movies_message('Closed booth', 'Only the house account can send a booth line.', 403);
            return;
        }
        $text = (string)($_POST['text'] ?? '');
        $back = movies_safe_next((string)($_POST['back'] ?? ''));
    }
    $err = movies_save_cue($text);
    if ($body !== null) {
        if ($err) {
            movies_json_out(['ok' => false, 'error' => $err], 422);
        }
        movies_json_out(['ok' => true, 'cue' => movies_cue()]);
    }
    if ($err) {
        flash($err, 'err');
    } else {
        flash('Booth line sent.');
    }
    movies_redirect($back);
}
