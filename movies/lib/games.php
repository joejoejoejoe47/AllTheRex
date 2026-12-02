<?php
declare(strict_types=1);

function movies_wheel_segments(): array
{
    return [
        'Quiet move',
        'Time scramble',
        'Open file',
        'Lamp question',
        'Seat story',
        'Blunder check',
    ];
}

function movies_games_all(): array
{
    static $games = null;
    if ($games !== null) {
        return $games;
    }
    $rows = movies_read_json(MOVIES_ROOT . '/games.json') ?? [];
    $games = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $slug = movies_slugify((string)($row['slug'] ?? ''));
        $name = clean_text((string)($row['name'] ?? ''), 80);
        if ($slug === '' || $name === '') {
            continue;
        }
        $kind = (string)($row['kind'] ?? 'chess');
        if (!in_array($kind, ['chess', 'football', 'craft', 'path', 'disc'], true)) {
            $kind = 'chess';
        }
        $state = (string)($row['state'] ?? 'none');
        if (!in_array($state, ['chess', 'football', 'none'], true)) {
            $state = 'none';
        }
        $href = (string)($row['href'] ?? '/');
        if (!preg_match('#^/[A-Za-z0-9_./-]*$#', $href) || str_contains($href, '..')) {
            $href = '/';
        }
        $games[] = [
            'slug' => $slug,
            'name' => $name,
            'blurb' => clean_text((string)($row['blurb'] ?? ''), 220),
            'href' => $href,
            'kind' => $kind,
            'state' => $state,
        ];
    }
    return $games;
}

function movies_game(string $slug): ?array
{
    foreach (movies_games_all() as $game) {
        if ($game['slug'] === $slug) {
            return $game;
        }
    }
    return null;
}

function movies_search_games(string $q): array
{
    $q = mb_strtolower(trim($q));
    if ($q === '') {
        return movies_games_all();
    }
    return array_values(array_filter(movies_games_all(), static function (array $game) use ($q): bool {
        $hay = mb_strtolower($game['name'] . ' ' . $game['blurb'] . ' ' . $game['slug']);
        return str_contains($hay, $q);
    }));
}

function movies_game_hay(array $game): string
{
    return mb_strtolower($game['name'] . ' ' . $game['blurb'] . ' ' . $game['slug']);
}

function movies_chess_env(): array
{
    $path = REX_ROOT . '/chess/app/.env';
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $out = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        $val = trim($val);
        if (strlen($val) >= 2 && ($val[0] === '"' || $val[0] === "'") && str_ends_with($val, $val[0])) {
            $val = substr($val, 1, -1);
        }
        if ($key !== '') {
            $out[$key] = $val;
        }
    }
    return $out;
}

function movies_chess_pdo(): ?PDO
{
    static $tried = false;
    static $pdo = null;
    if ($tried) {
        return $pdo;
    }
    $tried = true;
    try {
        $env = movies_chess_env();
        $driver = strtolower($env['DB_DRIVER'] ?? 'mysql');
        if ($driver === 'sqlite') {
            $file = $env['DB_SQLITE'] ?? '';
            if ($file === '') {
                return null;
            }
            if ($file[0] !== '/' && !preg_match('#^[A-Za-z]:\\\\#', $file)) {
                $file = REX_ROOT . '/chess/app/' . ltrim($file, '/');
            }
            if (!is_file($file)) {
                return null;
            }
            $pdo = new PDO('sqlite:' . $file, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            return $pdo;
        }
        $name = $env['DB_NAME'] ?? '';
        $user = $env['DB_USER'] ?? '';
        if ($name === '' || $user === '') {
            return null;
        }
        $host = $env['DB_HOST'] ?? '127.0.0.1';
        $port = (int)($env['DB_PORT'] ?? 3306);
        $socket = $env['DB_SOCKET'] ?? '';
        $dsn = $socket !== ''
            ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, $name)
            : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
        $pdo = new PDO($dsn, $user, (string)($env['DB_PASS'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 2,
        ]);
        return $pdo;
    } catch (Throwable $e) {
        error_log('[movies] chess board unavailable');
        $pdo = null;
        return null;
    }
}

function movies_standby_state(array $game): array
{
    return [
        'ok' => true,
        'slug' => $game['slug'],
        'name' => $game['name'],
        'kind' => $game['kind'],
        'connected' => false,
        'source' => 'standby',
        'status' => 'standby',
        'label' => 'Standby',
        'white' => 'Open seat',
        'black' => 'Open seat',
        'fen' => 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1',
        'turn' => 'w',
        'lastSan' => '',
        'lastFrom' => '',
        'lastTo' => '',
        'score' => null,
        'board' => null,
        'phase' => '',
        'detail' => 'Waiting for a live board.',
    ];
}

function movies_chess_live(): ?array
{
    $pdo = movies_chess_pdo();
    if (!$pdo) {
        return null;
    }
    $sqlFull = "SELECT g.fen, g.status, g.turn, g.last_move_san, g.last_move_from, g.last_move_to,
                       g.white_clock_ms, g.black_clock_ms,
                       pw.username AS white_name, pb.username AS black_name
                FROM games g
                LEFT JOIN profiles pw ON pw.user_id = g.white_user_id
                LEFT JOIN profiles pb ON pb.user_id = g.black_user_id
                WHERE g.status = 'active'
                ORDER BY g.live_open DESC, g.turn_started_at DESC
                LIMIT 1";
    $sqlPlain = "SELECT g.fen, g.status, g.turn, g.last_move_san, g.last_move_from, g.last_move_to,
                        g.white_clock_ms, g.black_clock_ms,
                        pw.username AS white_name, pb.username AS black_name
                 FROM games g
                 LEFT JOIN profiles pw ON pw.user_id = g.white_user_id
                 LEFT JOIN profiles pb ON pb.user_id = g.black_user_id
                 WHERE g.status = 'active'
                 ORDER BY g.turn_started_at DESC
                 LIMIT 1";
    try {
        try {
            $row = $pdo->query($sqlFull)->fetch();
        } catch (Throwable $e) {
            $row = $pdo->query($sqlPlain)->fetch();
        }
    } catch (Throwable $e) {
        error_log('[movies] chess read failed');
        return null;
    }
    if (!$row) {
        return null;
    }
    $turn = ($row['turn'] ?? 'w') === 'b' ? 'b' : 'w';
    $white = trim((string)($row['white_name'] ?? '')) ?: 'White';
    $black = trim((string)($row['black_name'] ?? '')) ?: 'Black';
    $san = trim((string)($row['last_move_san'] ?? ''));
    return [
        'connected' => true,
        'source' => 'chess',
        'kind' => 'chess',
        'status' => (string)($row['status'] ?? 'active'),
        'label' => $san !== '' ? $san : ($turn === 'w' ? 'White to play' : 'Black to play'),
        'white' => $white,
        'black' => $black,
        'fen' => (string)($row['fen'] ?? ''),
        'turn' => $turn,
        'lastSan' => $san,
        'lastFrom' => (string)($row['last_move_from'] ?? ''),
        'lastTo' => (string)($row['last_move_to'] ?? ''),
        'score' => null,
        'clocks' => [
            'w' => isset($row['white_clock_ms']) ? (int)$row['white_clock_ms'] : null,
            'b' => isset($row['black_clock_ms']) ? (int)$row['black_clock_ms'] : null,
        ],
        'detail' => $turn === 'w' ? $white . ' to play' : $black . ' to play',
    ];
}

function movies_football_live(): ?array
{
    $pdo = movies_chess_pdo();
    if (!$pdo) {
        return null;
    }
    $sql = "SELECT g.state, g.status, pw.username AS white_name, pb.username AS black_name
            FROM football_games g
            LEFT JOIN profiles pw ON pw.user_id = g.white_user_id
            LEFT JOIN profiles pb ON pb.user_id = g.black_user_id
            WHERE g.status = 'active'
            ORDER BY g.updated_at DESC
            LIMIT 1";
    try {
        $row = $pdo->query($sql)->fetch();
    } catch (Throwable $e) {
        error_log('[movies] football read failed');
        return null;
    }
    if (!$row) {
        return null;
    }
    $state = json_decode((string)($row['state'] ?? ''), true);
    if (!is_array($state)) {
        return null;
    }
    $board = [];
    $rawBoard = $state['board'] ?? [];
    if (is_array($rawBoard)) {
        $r = 0;
        foreach ($rawBoard as $rank) {
            if ($r >= 14 || !is_array($rank)) {
                break;
            }
            $line = [];
            $f = 0;
            foreach ($rank as $cell) {
                if ($f >= 8) {
                    break;
                }
                if (is_array($cell) && isset($cell['side'], $cell['kind'])) {
                    $line[] = [
                        'side' => $cell['side'] === 'b' ? 'b' : 'w',
                        'kind' => substr((string)$cell['kind'], 0, 1),
                        'id' => substr((string)($cell['id'] ?? ''), 0, 8),
                    ];
                } else {
                    $line[] = null;
                }
                $f++;
            }
            $board[] = $line;
            $r++;
        }
    }
    $score = is_array($state['score'] ?? null) ? $state['score'] : ['w' => 0, 'b' => 0];
    $sw = (int)($score['w'] ?? 0);
    $sb = (int)($score['b'] ?? 0);
    $white = trim((string)($row['white_name'] ?? '')) ?: 'Home';
    $black = trim((string)($row['black_name'] ?? '')) ?: 'Away';
    $phase = clean_text((string)($state['phase'] ?? ''), 24);
    return [
        'connected' => true,
        'source' => 'football',
        'kind' => 'football',
        'status' => 'active',
        'label' => $sw . ' – ' . $sb,
        'white' => $white,
        'black' => $black,
        'fen' => '',
        'turn' => (($state['turn'] ?? 'w') === 'b') ? 'b' : 'w',
        'lastSan' => '',
        'score' => ['w' => $sw, 'b' => $sb],
        'board' => $board,
        'phase' => $phase,
        'detail' => $phase !== '' ? ucfirst($phase) : 'In play',
    ];
}

function movies_board_state(string $slug): ?array
{
    $game = movies_game($slug);
    if (!$game) {
        return null;
    }
    $state = movies_standby_state($game);
    $live = null;
    if ($game['state'] === 'chess') {
        $live = movies_chess_live();
    } elseif ($game['state'] === 'football') {
        $live = movies_football_live();
    } else {
        $state['detail'] = 'This game has no shared board feed. The picture beside it is the booth camera when one is set.';
    }
    if (is_array($live)) {
        $state = array_merge($state, $live);
    }
    $state['slug'] = $game['slug'];
    $state['name'] = $game['name'];
    if (!is_array($live)) {
        $state['kind'] = $game['kind'];
    }
    return $state;
}
