<?php
/**
 * ============================================================================
 * Morse Exchange — Production PHP 8.1+ / PDO MySQL API Backend
 * ============================================================================
 * Hosted at https://alltherex.com/exchange/ next to Morse Chess and ComboCraft.
 *  - Database: the same MySQL as Morse Chess (settings found like ComboCraft,
 *    see app/settings.php). Exchange data is in zx_* tables.
 *  - Sign-in: the shared Morse account and morse_session cookie (app/morse.php).
 *  - Junior Investor trades spend/earn the shared Morse Coins (profiles.coins).
 *  - Graduated Investor (real money): card payments switched off until Stripe
 *    is set up (ZX_CARD_PAYMENTS, see app/settings.php). No card data is taken.
 *  - ENABLE_SIM_TICKS=false turns off the background price simulation.
 * ============================================================================
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');

ini_set('display_errors', '0');
// A fatal error (which try/catch cannot catch) still answers with JSON and a short code (no paths or messages).
register_shutdown_function(static function (): void {
    $e = error_get_last();
    if ($e !== null && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('[Morse Exchange fatal] ' . $e['message'] . ' @ ' . $e['file'] . ':' . $e['line']);
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo json_encode(['error' => 'Server error.', 'code' => 'F' . $e['type'] . '@' . basename((string) $e['file']) . ':' . $e['line']]);
    }
});

// alltherex.com deployment: same-origin only (no CORS), shared Morse sign-in and coins.
require __DIR__ . '/app/settings.php';
require __DIR__ . '/app/morse.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

const SESSION_TTL_DAYS = 30;

function envOrDefault(string $key, string $default): string
{
    $val = getenv($key);
    if ($val === false || $val === '') {
        return $_ENV[$key] ?? $_SERVER[$key] ?? $default;
    }
    return (string) $val;
}

function jsonResponse(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function safeUrl(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return 'https://morse.app';
    }
    if (preg_match('/^https?:\/\//i', $trimmed) === 1) {
        return substr($trimmed, 0, 250);
    }
    return substr('https://' . $trimmed, 0, 250);
}

function formatRelativeDate(?string $dateStr): string
{
    if (!$dateStr) {
        return 'Just now';
    }
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return 'Just now';
    }
    $diffSec = max(0, time() - $ts);
    if ($diffSec < 60) {
        return 'Just now';
    }
    if ($diffSec < 3600) {
        return floor($diffSec / 60) . 'm ago';
    }
    if ($diffSec < 86400) {
        return floor($diffSec / 3600) . 'h ago';
    }
    return floor($diffSec / 86400) . 'd ago';
}

function makeSvgLogo(string $bgHex, string $fgHex, string $iconPath): string
{
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120">'
        . '<rect width="120" height="120" fill="' . $bgHex . '"/>'
        . '<g fill="none" stroke="' . $fgHex . '" stroke-width="7" stroke-linecap="round" stroke-linejoin="round">'
        . $iconPath
        . '</g></svg>';
    return 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svg);
}

/* ---------------------------------------------------------------------------
   1. PDO MYSQL CONNECTION & AUTO-SCHEMA / SEEDING
--------------------------------------------------------------------------- */
function getPdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    [$cfg] = zxDbConfig();
    if (!zxHasDb($cfg)) {
        throw new RuntimeException('Morse Exchange: no database settings found.');
    }
    $host = $cfg['DB_HOST'] ?? '127.0.0.1';
    $port = $cfg['DB_PORT'] ?? '3306';
    if (!empty($cfg['DB_SOCKET'])) {
        $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $cfg['DB_SOCKET'], $cfg['DB_NAME']);
    } else {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $cfg['DB_NAME']);
    }
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $pdo = new PDO($dsn, $cfg['DB_USER'], $cfg['DB_PASS'] ?? '', $options);

    ensureSchemaAndSeed($pdo);
    return $pdo;
}

function generateInitialCandles(float $ipoPrice, int $count, float $drift, float $volScale): array
{
    $rows = [];
    $nowMs = (int) round(microtime(true) * 1000);
    $prev = $ipoPrice;

    for ($i = 0; $i < $count; $i++) {
        $t = $nowMs - ($count - 1 - $i) * 60000;
        $o = $prev;
        $randUnit = mt_rand() / mt_getrandmax();
        $c = max(0.25, round($o * (1.0 + ($randUnit - 0.48 + $drift) * $volScale), 2));
        $spreadRand = 0.4 + (mt_rand() / mt_getrandmax());
        $spread = max(0.08, abs($c - $o) * $spreadRand);
        $h = round(max($o, $c) + $spread * 0.6, 2);
        $l = max(0.15, round(min($o, $c) - $spread * 0.6, 2));
        $v = (int) floor(20 + (mt_rand() / mt_getrandmax()) * 100 + abs($c - $o) * 24);
        $rows[] = [$t, $o, $h, $l, $c, $v];
        $prev = $c;
    }

    return $rows;
}

function ensureSchemaAndSeed(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $ddlList = [
        "CREATE TABLE IF NOT EXISTS zx_users (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          morse_user_id VARCHAR(64) NOT NULL,
          name VARCHAR(64) NOT NULL,
          handle VARCHAR(70) NOT NULL,
          account_type VARCHAR(16) NULL,
          grad_coins DECIMAL(18, 2) NOT NULL DEFAULT 0.00,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY zx_uq_users_morse (morse_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_coin_ledger (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          user_id BIGINT UNSIGNED NOT NULL,
          morse_user_id VARCHAR(64) NOT NULL,
          account_type VARCHAR(16) NOT NULL,
          delta DECIMAL(18, 2) NOT NULL,
          balance_after DECIMAL(18, 2) NOT NULL,
          reason VARCHAR(32) NOT NULL,
          ref VARCHAR(64) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY zx_idx_ledger_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_companies (
          id VARCHAR(48) PRIMARY KEY,
          official_name VARCHAR(80) NOT NULL,
          display_name VARCHAR(64) NOT NULL,
          ticker VARCHAR(8) NOT NULL,
          logo_data MEDIUMTEXT NOT NULL,
          home_url VARCHAR(255) NOT NULL,
          tips TEXT NOT NULL,
          founder_user_id BIGINT UNSIGNED NULL,
          founder_name VARCHAR(40) NOT NULL,
          founder_handle VARCHAR(32) NOT NULL,
          security_code_hash VARCHAR(255) NOT NULL,
          status VARCHAR(16) NOT NULL DEFAULT 'LIVE',
          is_demo TINYINT(1) NOT NULL DEFAULT 0,
          ipo_price DECIMAL(18, 2) NOT NULL,
          current_price DECIMAL(18, 2) NOT NULL,
          ipo_total_pool DECIMAL(18, 2) NULL,
          ipo_winner_name VARCHAR(64) NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY zx_uq_companies_ticker (ticker),
          CONSTRAINT zx_fk_companies_founder FOREIGN KEY (founder_user_id) REFERENCES zx_users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_candles (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          company_id VARCHAR(48) NOT NULL,
          ts_ms BIGINT NOT NULL,
          open_price DECIMAL(18, 2) NOT NULL,
          high_price DECIMAL(18, 2) NOT NULL,
          low_price DECIMAL(18, 2) NOT NULL,
          close_price DECIMAL(18, 2) NOT NULL,
          volume INT UNSIGNED NOT NULL DEFAULT 0,
          KEY idx_candles_company_ts (company_id, ts_ms),
          CONSTRAINT zx_fk_candles_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_holdings (
          user_id BIGINT UNSIGNED NOT NULL,
          company_id VARCHAR(48) NOT NULL,
          shares INT UNSIGNED NOT NULL DEFAULT 0,
          locked_shares INT UNSIGNED NOT NULL DEFAULT 0,
          avg_cost DECIMAL(18, 2) NOT NULL DEFAULT 0.00,
          updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (user_id, company_id),
          CONSTRAINT zx_fk_holdings_user FOREIGN KEY (user_id) REFERENCES zx_users (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_holdings_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_trades (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          user_id BIGINT UNSIGNED NOT NULL,
          company_id VARCHAR(48) NOT NULL,
          side ENUM('buy', 'sell') NOT NULL,
          shares INT UNSIGNED NOT NULL,
          unit_price DECIMAL(18, 2) NOT NULL,
          total_coins DECIMAL(18, 2) NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_trades_company_time (company_id, created_at),
          CONSTRAINT zx_fk_trades_user FOREIGN KEY (user_id) REFERENCES zx_users (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_trades_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_ipo_entries (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          company_id VARCHAR(48) NOT NULL,
          user_id BIGINT UNSIGNED NULL,
          participant_name VARCHAR(40) NOT NULL,
          initial_vote_price DECIMAL(18, 2) NOT NULL,
          predicted_price DECIMAL(18, 2) NOT NULL,
          bet_coins DECIMAL(18, 2) NOT NULL,
          undercover_weight INT UNSIGNED NOT NULL,
          is_winner TINYINT(1) NOT NULL DEFAULT 0,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_ipo_entries_company (company_id),
          CONSTRAINT zx_fk_ipo_entries_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_ipo_entries_user FOREIGN KEY (user_id) REFERENCES zx_users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_meetings (
          id VARCHAR(48) PRIMARY KEY,
          company_id VARCHAR(48) NOT NULL,
          title VARCHAR(120) NOT NULL,
          tag VARCHAR(32) NOT NULL,
          author_name VARCHAR(40) NOT NULL,
          body TEXT NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_meetings_company (company_id, created_at),
          CONSTRAINT zx_fk_meetings_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_meeting_replies (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          meeting_id VARCHAR(48) NOT NULL,
          user_id BIGINT UNSIGNED NULL,
          author_name VARCHAR(40) NOT NULL,
          shares_snapshot INT UNSIGNED NOT NULL DEFAULT 0,
          body VARCHAR(280) NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_replies_meeting (meeting_id, created_at),
          CONSTRAINT zx_fk_replies_meeting FOREIGN KEY (meeting_id) REFERENCES zx_meetings (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_replies_user FOREIGN KEY (user_id) REFERENCES zx_users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_proposals (
          id VARCHAR(48) PRIMARY KEY,
          company_id VARCHAR(48) NOT NULL,
          title VARCHAR(140) NOT NULL,
          description TEXT NOT NULL,
          option_a_label VARCHAR(80) NOT NULL,
          option_a_votes BIGINT UNSIGNED NOT NULL DEFAULT 0,
          option_b_label VARCHAR(80) NOT NULL,
          option_b_votes BIGINT UNSIGNED NOT NULL DEFAULT 0,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_proposals_company (company_id, created_at),
          CONSTRAINT zx_fk_proposals_company FOREIGN KEY (company_id) REFERENCES zx_companies (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS zx_proposal_votes (
          proposal_id VARCHAR(48) NOT NULL,
          user_id BIGINT UNSIGNED NOT NULL,
          option_idx TINYINT UNSIGNED NOT NULL,
          weight_shares INT UNSIGNED NOT NULL,
          created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (proposal_id, user_id),
          CONSTRAINT zx_fk_pvotes_proposal FOREIGN KEY (proposal_id) REFERENCES zx_proposals (id) ON DELETE CASCADE,
          CONSTRAINT zx_fk_pvotes_user FOREIGN KEY (user_id) REFERENCES zx_users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($ddlList as $sql) {
        $pdo->exec($sql);
    }

    $count = (int) $pdo->query('SELECT COUNT(*) FROM zx_companies')->fetchColumn();
    if ($count === 0) {
        $seeds = [
            [
                'id' => 'cmp_rook',
                'officialName' => 'Rook Signal Labs Ltd.',
                'displayName' => 'Rook Signal',
                'ticker' => 'ROOK',
                'logo' => makeSvgLogo('#0F172A', '#34D399', '<path d="M36 92h48M42 92V50h36v42M38 50V32h12v8h10v-8h10v8h12v18"/>'),
                'homeUrl' => 'https://rooksignal.morse.app',
                'tips' => 'Builds low-latency Morse chess clocks and telemetry relays. Watch for sharp volume spikes right after tournament weekends.',
                'founderName' => 'Elena Vance',
                'founderHandle' => '@evance',
                'securityCode' => 'rook123',
                'ipoPrice' => 28.00,
                'drift' => 0.008,
                'vol' => 0.024,
                'meeting' => ['m_rook_1', 'Q3 Relay Hardware Rollout & Tournament Roadmap', 'Roadmap Session', 'Our Version 4 optical Morse boards shipped to 14 chess clubs. Next month we open shareholder voting on whether to subsidize junior leagues.'],
                'proposal' => ['p_rook_1', 'Expand Morse Chess Arena sponsorships this quarter?', 'Allocates treasury coins to prize pools to boost brand adoption and trading volume.', 'Approve Sponsorships', 165, 'Save Treasury Coins', 78],
            ],
            [
                'id' => 'cmp_dash',
                'officialName' => 'DashDot Logistics Corp.',
                'displayName' => 'DashDot',
                'ticker' => 'DDOT',
                'logo' => makeSvgLogo('#ECFDF5', '#059669', '<path d="M22 66h18l10-26 14 44 12-30 8 12h14"/><circle cx="34" cy="36" r="5" fill="#059669" stroke="none"/>'),
                'homeUrl' => 'https://dashdot.morse.app',
                'tips' => 'Steady, defensive signal-routing utility with low drawdowns. Popular among long-term shareholders collecting governance influence.',
                'founderName' => 'Marcus Chen',
                'founderHandle' => '@mchen',
                'securityCode' => 'ddot123',
                'ipoPrice' => 16.50,
                'drift' => 0.005,
                'vol' => 0.018,
                'meeting' => ['m_dash_1', 'Uptime Report: 99.98% Across All Code Nodes', 'Announcement', 'Zero packet drops during peak blitz matches. Expanding bandwidth capacity in Q4.'],
                'proposal' => ['p_dash_1', 'Launch open API for community analytics bots?', 'Lets traders build custom Morse signal trackers on top of DashDot.', 'Open Public API', 210, 'Keep Internal Only', 64],
            ],
            [
                'id' => 'cmp_kron',
                'officialName' => 'Kronos Endgame Holdings',
                'displayName' => 'Kronos Grid',
                'ticker' => 'KRON',
                'logo' => makeSvgLogo('#EFF6FF', '#2563EB', '<path d="M28 84l8-42 24 20 24-20 8 42H28z"/><circle cx="60" cy="30" r="6" fill="#2563EB" stroke="none"/>'),
                'homeUrl' => 'https://kronosgrid.morse.app',
                'tips' => 'High-beta AI endgame solver studio. Expect wide red and green candles around model benchmark drops.',
                'founderName' => 'Sora Takahashi',
                'founderHandle' => '@sora_t',
                'securityCode' => 'kron123',
                'ipoPrice' => 54.00,
                'drift' => -0.004,
                'vol' => 0.032,
                'meeting' => ['m_kron_1', 'Neural Tablebase v2 Preview', 'Live Meeting', 'Compressed 7-piece endgame lookups by 60%. Community beta opens to all shareholders holding 5+ shares.'],
                'proposal' => ['p_kron_1', 'Require 5+ shares for early access to Solver v2?', 'Rewards loyal KRON holders with first-week testing rights.', 'Yes — 5+ Share Gate', 140, 'Open to Everyone', 112],
            ],
            [
                'id' => 'cmp_volt',
                'officialName' => 'Crimson Bolt Blitz Co.',
                'displayName' => 'Bolt Blitz',
                'ticker' => 'BOLT',
                'logo' => makeSvgLogo('#FEF2F2', '#E11D48', '<path d="M66 24L34 66h24l-4 30 32-42H62l4-30z"/>'),
                'homeUrl' => 'https://boltblitz.morse.app',
                'tips' => 'Runs 1-minute bullet tournaments funded in Morse coins. Momentum traders love its fast intraday swings.',
                'founderName' => 'Devon Brooks',
                'founderHandle' => '@dbrooks',
                'securityCode' => 'bolt123',
                'ipoPrice' => 12.00,
                'drift' => 0.011,
                'vol' => 0.035,
            ],
            [
                'id' => 'cmp_orb',
                'officialName' => 'Amber Orbit Clearinghouse',
                'displayName' => 'Amber Orbit',
                'ticker' => 'ORBT',
                'logo' => makeSvgLogo('#FFFBEB', '#D97706', '<circle cx="60" cy="60" r="26"/><path d="M22 60h76M60 22v76"/><circle cx="60" cy="60" r="8" fill="#D97706" stroke="none"/>'),
                'homeUrl' => 'https://amberorbit.morse.app',
                'tips' => 'Cross-league coin settlement desk. Tends to move steadily alongside overall market liquidity.',
                'founderName' => 'Nadia Patel',
                'founderHandle' => '@npatel',
                'securityCode' => 'orbt123',
                'ipoPrice' => 36.00,
                'drift' => 0.002,
                'vol' => 0.016,
            ],
        ];

        $insertComp = $pdo->prepare(
            'INSERT INTO zx_companies
             (id, official_name, display_name, ticker, logo_data, home_url, tips, founder_name, founder_handle, security_code_hash, status, is_demo, ipo_price, current_price)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'LIVE\', 1, ?, ?)'
        );
        $insertCandle = $pdo->prepare(
            'INSERT INTO zx_candles (company_id, ts_ms, open_price, high_price, low_price, close_price, volume) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $insertMeeting = $pdo->prepare(
            'INSERT INTO zx_meetings (id, company_id, title, tag, author_name, body) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insertProposal = $pdo->prepare(
            'INSERT INTO zx_proposals (id, company_id, title, description, option_a_label, option_a_votes, option_b_label, option_b_votes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($seeds as $s) {
            $candles = generateInitialCandles($s['ipoPrice'], 44, $s['drift'], $s['vol']);
            $lastPrice = $candles[count($candles) - 1][4];
            $insertComp->execute([
                $s['id'], $s['officialName'], $s['displayName'], $s['ticker'], $s['logo'],
                $s['homeUrl'], $s['tips'], $s['founderName'], $s['founderHandle'],
                password_hash($s['securityCode'], PASSWORD_DEFAULT), $s['ipoPrice'], $lastPrice,
            ]);
            foreach ($candles as $c) {
                $insertCandle->execute([$s['id'], $c[0], $c[1], $c[2], $c[3], $c[4], $c[5]]);
            }
            if (!empty($s['meeting'])) {
                [$mId, $mTitle, $mTag, $mBody] = $s['meeting'];
                $insertMeeting->execute([$mId, $s['id'], $mTitle, $mTag, $s['founderName'], $mBody]);
            }
            if (!empty($s['proposal'])) {
                [$pId, $pTitle, $pDesc, $aLbl, $aVotes, $bLbl, $bVotes] = $s['proposal'];
                $insertProposal->execute([$pId, $s['id'], $pTitle, $pDesc, $aLbl, $aVotes, $bLbl, $bVotes]);
            }
        }
    }

    $checked = true;
}

/* ---------------------------------------------------------------------------
   2. AUTHENTICATION & PRICE TICK HELPERS
--------------------------------------------------------------------------- */
/** Exchange profile for the signed-in Morse account (created on first visit). */
function getAuthenticatedUser(PDO $pdo): ?array
{
    $morse = zxMorseSessionUser($pdo);
    if ($morse === null) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id, morse_user_id, name, handle, account_type, grad_coins FROM zx_users WHERE morse_user_id = ? LIMIT 1');
    $stmt->execute([$morse['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        $pdo->prepare('INSERT IGNORE INTO zx_users (morse_user_id, name, handle) VALUES (?, ?, ?)')
            ->execute([$morse['id'], mb_substr($morse['name'], 0, 64), '@' . mb_substr($morse['name'], 0, 64)]);
        $stmt->execute([$morse['id']]);
        $row = $stmt->fetch();
    } elseif ((string) $row['name'] !== $morse['name']) {
        $pdo->prepare('UPDATE zx_users SET name = ?, handle = ? WHERE id = ?')
            ->execute([mb_substr($morse['name'], 0, 64), '@' . mb_substr($morse['name'], 0, 64), $row['id']]);
        $row['name'] = $morse['name'];
        $row['handle'] = '@' . $morse['name'];
    }
    if (!$row) {
        return null;
    }
    $user = [
        'id' => (int) $row['id'],
        'morse_user_id' => (string) $row['morse_user_id'],
        'name' => (string) $row['name'],
        'handle' => (string) $row['handle'],
        'account_type' => $row['account_type'] !== null ? (string) $row['account_type'] : null,
    ];
    $user['coins'] = zxBalance($pdo, $user);
    return $user;
}

function requireAuth(PDO $pdo): array
{
    $user = getAuthenticatedUser($pdo);
    if (!$user) {
        jsonResponse(401, ['error' => 'Please sign in to perform this action.']);
    }
    return $user;
}

/** Signed in AND has picked Junior or Graduated. */
function requireTrader(PDO $pdo): array
{
    $user = requireAuth($pdo);
    if ($user['account_type'] === null) {
        jsonResponse(409, ['error' => 'Pick Junior Investor or Graduated Investor first.', 'needsAccountType' => true]);
    }
    return $user;
}

/** Same-origin + custom header on every POST; CSRF token (bound to the HttpOnly session) once signed in. */
function requireSafePost(bool $needsCsrf): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== preg_replace('/:\d+$/', '', $host)) {
        jsonResponse(403, ['error' => 'Cross-site request blocked.']);
    }
    $site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($site !== '' && $site !== 'same-origin') {
        jsonResponse(403, ['error' => 'Cross-site request blocked.']);
    }
    if (($_SERVER['HTTP_X_MORSE_EXCHANGE'] ?? '') !== '1') {
        jsonResponse(403, ['error' => 'Request blocked. Reload the page and try again.']);
    }
    if ($needsCsrf) {
        $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $want = zxCsrfToken();
        if ($want === '' || !hash_equals($want, $sent)) {
            jsonResponse(403, ['error' => 'Your session changed. Reload the page and try again.']);
        }
    }
}

/* ---------------------------------------------------------------------------
   SHARED COINS
   Junior Investor  -> profiles.coins (the one Morse Coins balance shared with
                       Morse Chess and ComboCraft; whole coins, INT column)
   Graduated        -> zx_users.grad_coins (card-funded later; 0 until Stripe)
   Every change is a single conditional UPDATE inside the caller's
   transaction (no read-modify-write), so two requests can never spend the
   same coins twice. Every change is written to zx_coin_ledger.
--------------------------------------------------------------------------- */
function zxBalance(PDO $pdo, array $user): float
{
    if (($user['account_type'] ?? null) === 'graduated') {
        $s = $pdo->prepare('SELECT grad_coins FROM zx_users WHERE id = ?');
        $s->execute([$user['id']]);
        return (float) ($s->fetchColumn() ?: 0);
    }
    $s = $pdo->prepare('SELECT coins FROM profiles WHERE user_id = ?');
    $s->execute([$user['morse_user_id']]);
    return (float) ($s->fetchColumn() ?: 0);
}

function zxChangeCoins(PDO $pdo, array $user, int $delta, string $reason, ?string $ref): bool
{
    if ($delta === 0) {
        return true;
    }
    $grad = ($user['account_type'] ?? null) === 'graduated';
    if ($delta < 0) {
        $amt = -$delta;
        $stmt = $grad
            ? $pdo->prepare('UPDATE zx_users SET grad_coins = grad_coins - ? WHERE id = ? AND grad_coins >= ?')
            : $pdo->prepare('UPDATE profiles SET coins = coins - ? WHERE user_id = ? AND coins >= ?');
        $stmt->execute([$amt, $grad ? $user['id'] : $user['morse_user_id'], $amt]);
    } else {
        $stmt = $grad
            ? $pdo->prepare('UPDATE zx_users SET grad_coins = grad_coins + ? WHERE id = ?')
            : $pdo->prepare('UPDATE profiles SET coins = coins + ? WHERE user_id = ?');
        $stmt->execute([$delta, $grad ? $user['id'] : $user['morse_user_id']]);
    }
    if ($stmt->rowCount() !== 1) {
        return false;
    }
    $after = zxBalance($pdo, $user);
    $pdo->prepare('INSERT INTO zx_coin_ledger (user_id, morse_user_id, account_type, delta, balance_after, reason, ref) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$user['id'], $user['morse_user_id'], $grad ? 'graduated' : 'junior', $delta, $after, $reason, $ref]);
    return true;
}

function zxNoFundsMessage(array $user, int $need): string
{
    if (($user['account_type'] ?? null) === 'graduated' && !zxCardPaymentsEnabled()) {
        return 'Card payments coming soon. Graduated balances cannot be funded yet; switch to Junior Investor to trade with Morse Coins.';
    }
    return 'Insufficient Morse coins. Required: ' . number_format($need) . '.';
}

function zxAccountInfo(?array $user): array
{
    return [
        'signedIn' => $user !== null,
        'type' => $user['account_type'] ?? null,
        'needsType' => $user !== null && $user['account_type'] === null,
        'csrf' => $user !== null ? zxCsrfToken() : '',
        'cardPayments' => zxCardPaymentsEnabled(),
    ];
}

function recordPriceTick(PDO $pdo, string $companyId, float $currentPrice, float $pctMove, ?int $extraVolume = null): float
{
    $nextPrice = max(0.25, round($currentPrice * (1.0 + $pctMove), 2));
    $nowMs = (int) round(microtime(true) * 1000);
    $volAdd = max(2, $extraVolume ?? (int) floor(4 + (mt_rand() / mt_getrandmax()) * 18));

    $stmt = $pdo->prepare(
        'SELECT id, ts_ms, open_price, high_price, low_price, close_price, volume
         FROM zx_candles WHERE company_id = ? ORDER BY ts_ms DESC, id DESC LIMIT 1'
    );
    $stmt->execute([$companyId]);
    $last = $stmt->fetch();

    if (!$last || ($nowMs - (int) $last['ts_ms']) >= 15000) {
        $open = $last ? (float) $last['close_price'] : $currentPrice;
        $high = max($open, $nextPrice);
        $low = min($open, $nextPrice);
        $pdo->prepare(
            'INSERT INTO zx_candles (company_id, ts_ms, open_price, high_price, low_price, close_price, volume)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$companyId, $nowMs, $open, $high, $low, $nextPrice, $volAdd]);
    } else {
        $high = max((float) $last['high_price'], $nextPrice);
        $low = min((float) $last['low_price'], $nextPrice);
        $pdo->prepare(
            'UPDATE zx_candles SET high_price = ?, low_price = ?, close_price = ?, volume = volume + ? WHERE id = ?'
        )->execute([$high, $low, $nextPrice, $volAdd, (int) $last['id']]);
    }

    $pdo->prepare('UPDATE zx_companies SET current_price = ? WHERE id = ?')->execute([$nextPrice, $companyId]);
    return $nextPrice;
}

function maybeRunBackgroundSimTicks(PDO $pdo): void
{
    $enabled = strtolower(envOrDefault('ENABLE_SIM_TICKS', 'true')) !== 'false';
    if (!$enabled) {
        return;
    }
    $lockFile = sys_get_temp_dir() . '/morse_php_tick_ts.txt';
    $lastRun = is_file($lockFile) ? (float) @file_get_contents($lockFile) : 0.0;
    $now = microtime(true);
    if (($now - $lastRun) < 2.4) {
        return;
    }
    @file_put_contents($lockFile, (string) $now, LOCK_EX);

    try {
        $rows = $pdo->query('SELECT id, current_price FROM zx_companies')->fetchAll();
        foreach ($rows as $c) {
            $move = ((mt_rand() / mt_getrandmax()) - 0.5) * 0.015;
            recordPriceTick($pdo, (string) $c['id'], (float) $c['current_price'], $move);
        }
    } catch (Throwable $e) {
        // Non-blocking background tick
    }
}

function fetchFullMarketPayload(PDO $pdo, ?int $userId, ?array $authUser = null): array
{
    $companyRows = $pdo->query(
        'SELECT id, official_name, display_name, ticker, logo_data, home_url, tips,
                founder_name, founder_handle, status, is_demo, ipo_price, current_price,
                ipo_total_pool, ipo_winner_name
         FROM zx_companies ORDER BY created_at DESC'
    )->fetchAll();

    // Fetch recent candles per company cleanly without requiring MySQL 8 window functions
    $candlesByCompany = [];
    $candleStmt = $pdo->prepare(
        'SELECT ts_ms, open_price, high_price, low_price, close_price, volume
         FROM zx_candles WHERE company_id = ? ORDER BY ts_ms DESC, id DESC LIMIT 120'
    );
    foreach ($companyRows as $c) {
        $candleStmt->execute([$c['id']]);
        $list = array_reverse($candleStmt->fetchAll());
        $candlesByCompany[$c['id']] = array_map(static fn(array $r): array => [
            't' => (int) $r['ts_ms'],
            'o' => (float) $r['open_price'],
            'h' => (float) $r['high_price'],
            'l' => (float) $r['low_price'],
            'c' => (float) $r['close_price'],
            'v' => (int) $r['volume'],
        ], $list);
    }

    $meetingRows = $pdo->query(
        'SELECT id, company_id, title, tag, author_name, body, created_at FROM zx_meetings ORDER BY created_at DESC'
    )->fetchAll();

    $replyRows = $pdo->query(
        'SELECT meeting_id, author_name, shares_snapshot, body FROM zx_meeting_replies ORDER BY created_at ASC'
    )->fetchAll();

    $proposalRows = $pdo->query(
        'SELECT id, company_id, title, description, option_a_label, option_a_votes, option_b_label, option_b_votes
         FROM zx_proposals ORDER BY created_at DESC'
    )->fetchAll();

    $user = null;
    $portfolio = [];
    $userVotesMap = [];

    if ($userId !== null) {
        $uStmt = $pdo->prepare('SELECT id, morse_user_id, name, handle, account_type FROM zx_users WHERE id = ?');
        $uStmt->execute([$userId]);
        $uRow = $uStmt->fetch();
        if ($uRow) {
            $acct = ['id' => (int) $uRow['id'], 'morse_user_id' => (string) $uRow['morse_user_id'], 'account_type' => $uRow['account_type']];
            $user = [
                'id' => (int) $uRow['id'],
                'name' => (string) $uRow['name'],
                'handle' => (string) $uRow['handle'],
                'coins' => zxBalance($pdo, $acct),
                'accountType' => $uRow['account_type'],
            ];
        }

        $hStmt = $pdo->prepare('SELECT company_id, shares, locked_shares, avg_cost FROM zx_holdings WHERE user_id = ? AND shares > 0');
        $hStmt->execute([$userId]);
        foreach ($hStmt->fetchAll() as $h) {
            $portfolio[(string) $h['company_id']] = [
                'shares' => (int) $h['shares'],
                'lockedShares' => (int) $h['locked_shares'],
                'avgCost' => (float) $h['avg_cost'],
            ];
        }

        $vStmt = $pdo->prepare('SELECT proposal_id, option_idx FROM zx_proposal_votes WHERE user_id = ?');
        $vStmt->execute([$userId]);
        foreach ($vStmt->fetchAll() as $v) {
            $userVotesMap[(string) $v['proposal_id']] = (int) $v['option_idx'];
        }
    }

    $repliesByMeeting = [];
    foreach ($replyRows as $r) {
        $mId = (string) $r['meeting_id'];
        $repliesByMeeting[$mId][] = [
            'author' => (string) $r['author_name'],
            'shares' => (int) $r['shares_snapshot'],
            'text' => (string) $r['body'],
        ];
    }

    $meetingsByCompany = [];
    foreach ($meetingRows as $m) {
        $cId = (string) $m['company_id'];
        $mId = (string) $m['id'];
        $meetingsByCompany[$cId][] = [
            'id' => $mId,
            'title' => (string) $m['title'],
            'tag' => (string) $m['tag'],
            'date' => formatRelativeDate($m['created_at'] ?? null),
            'author' => (string) $m['author_name'],
            'body' => (string) $m['body'],
            'replies' => $repliesByMeeting[$mId] ?? [],
        ];
    }

    $proposalsByCompany = [];
    foreach ($proposalRows as $p) {
        $cId = (string) $p['company_id'];
        $pId = (string) $p['id'];
        $proposalsByCompany[$cId][] = [
            'id' => $pId,
            'title' => (string) $p['title'],
            'desc' => (string) $p['description'],
            'options' => [
                ['label' => (string) $p['option_a_label'], 'votes' => (int) $p['option_a_votes']],
                ['label' => (string) $p['option_b_label'], 'votes' => (int) $p['option_b_votes']],
            ],
            'userVotedIdx' => $userVotesMap[$pId] ?? null,
        ];
    }

    $companies = array_map(static function (array $c) use ($candlesByCompany, $meetingsByCompany, $proposalsByCompany): array {
        $cId = (string) $c['id'];
        $hasPool = $c['ipo_total_pool'] !== null;
        return [
            'id' => $cId,
            'officialName' => (string) $c['official_name'],
            'displayName' => (string) $c['display_name'],
            'ticker' => (string) $c['ticker'],
            'logo' => (string) $c['logo_data'],
            'homeUrl' => (string) $c['home_url'],
            'tips' => (string) $c['tips'],
            'founderName' => (string) $c['founder_name'],
            'founderHandle' => (string) $c['founder_handle'],
            'status' => (string) $c['status'],
            'isDemo' => (bool) $c['is_demo'],
            'ipoPrice' => (float) $c['ipo_price'],
            'currentPrice' => (float) $c['current_price'],
            'candles' => $candlesByCompany[$cId] ?? [],
            'ipoRecord' => $hasPool ? [
                'officialPrice' => (float) $c['ipo_price'],
                'totalPool' => (float) $c['ipo_total_pool'],
                'winnerName' => (string) ($c['ipo_winner_name'] ?? ''),
            ] : null,
            'meetings' => $meetingsByCompany[$cId] ?? [],
            'proposals' => $proposalsByCompany[$cId] ?? [],
        ];
    }, $companyRows);

    return [
        'user' => $user,
        'companies' => $companies,
        'portfolio' => $portfolio,
        'account' => zxAccountInfo($authUser ?? ($user !== null ? ['account_type' => $user['accountType']] : null)),
    ];
}

/* ---------------------------------------------------------------------------
   3. ROUTE DISPATCHER
--------------------------------------------------------------------------- */
try {
    $pdo = getPdo();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    $routeParam = trim((string) ($_GET['route'] ?? ''), '/');
    if ($routeParam === '') {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        if ($scriptDir !== '' && str_starts_with($path, $scriptDir)) {
            $path = substr($path, strlen($scriptDir));
        }
        $path = preg_replace('#^/api\.php#', '', $path);
        $path = preg_replace('#^/api#', '', (string) $path);
        $routeParam = trim((string) $path, '/');
    }

    $segments = $routeParam === '' ? [] : explode('/', $routeParam);

    if ($method === 'POST') {
        $isAuthRoute = $segments === ['auth', 'register'] || $segments === ['auth', 'login'];
        requireSafePost(!$isAuthRoute);
    }

    // GET /api/health
    if ($method === 'GET' && $segments === ['health']) {
        $pdo->query('SELECT 1');
        $pdo->query('SELECT 1 FROM profiles LIMIT 1');
        [, $src] = zxDbConfig();
        jsonResponse(200, ['ok' => true, 'db' => true, 'database' => 'mysql', 'runtime' => 'php', 'source' => $src, 'cardPayments' => zxCardPaymentsEnabled()]);
    }

    // GET /api/bootstrap
    if ($method === 'GET' && $segments === ['bootstrap']) {
        maybeRunBackgroundSimTicks($pdo);
        $user = getAuthenticatedUser($pdo);
        jsonResponse(200, fetchFullMarketPayload($pdo, $user['id'] ?? null, $user));
    }

    // POST /api/auth/register  — creates a real Morse account (same as Morse Chess / ComboCraft)
    if ($method === 'POST' && $segments === ['auth', 'register']) {
        $body = readJsonBody();
        $username = trim((string) ($body['handle'] ?? ''));
        $username = ltrim($username, '@');
        zxMorseSignUp($pdo, $username, (string) ($body['password'] ?? ''));
        $user = getAuthenticatedUser($pdo);
        jsonResponse(201, fetchFullMarketPayload($pdo, $user['id'] ?? null, $user));
    }

    // POST /api/auth/login  — Morse Chess / ComboCraft username + password
    if ($method === 'POST' && $segments === ['auth', 'login']) {
        $body = readJsonBody();
        $username = ltrim(trim((string) ($body['handle'] ?? '')), '@');
        zxMorseSignIn($pdo, $username, (string) ($body['password'] ?? ''));
        $user = getAuthenticatedUser($pdo);
        jsonResponse(200, fetchFullMarketPayload($pdo, $user['id'] ?? null, $user));
    }

    // POST /api/auth/logout  — ends the shared Morse session (same as signing out on Morse Chess)
    if ($method === 'POST' && $segments === ['auth', 'logout']) {
        zxEndMorseSession($pdo);
        jsonResponse(200, ['ok' => true, 'account' => zxAccountInfo(null)]);
    }

    // POST /api/account/type  {type: "junior" | "graduated"}
    if ($method === 'POST' && $segments === ['account', 'type']) {
        $user = requireAuth($pdo);
        $body = readJsonBody();
        $type = (string) ($body['type'] ?? '');
        if ($type !== 'junior' && $type !== 'graduated') {
            jsonResponse(400, ['error' => 'Pick Junior Investor or Graduated Investor.']);
        }
        if ($user['account_type'] !== null && $user['account_type'] !== $type) {
            // Keep the two balances separate: switch only with no open positions and no Graduated balance.
            $h = $pdo->prepare('SELECT COUNT(*) FROM zx_holdings WHERE user_id = ? AND shares > locked_shares');
            $h->execute([$user['id']]);
            $g = $pdo->prepare('SELECT grad_coins FROM zx_users WHERE id = ?');
            $g->execute([$user['id']]);
            if ((int) $h->fetchColumn() > 0 || (float) $g->fetchColumn() > 0) {
                jsonResponse(409, ['error' => 'Sell all your shares first to switch account type.']);
            }
        }
        $pdo->prepare('UPDATE zx_users SET account_type = ? WHERE id = ?')->execute([$type, $user['id']]);
        $user = getAuthenticatedUser($pdo);
        jsonResponse(200, fetchFullMarketPayload($pdo, $user['id'], $user));
    }

    // POST /api/payments/checkout — Stripe placeholder (Graduated Investor card top-up).
    // Switched off until Stripe is set up; never accepts card data (Stripe Checkout will host card entry).
    if ($method === 'POST' && $segments === ['payments', 'checkout']) {
        requireTrader($pdo);
        if (!zxCardPaymentsEnabled()) {
            jsonResponse(503, ['error' => 'Card payments coming soon.', 'cardPayments' => false]);
        }
        jsonResponse(501, ['error' => 'Card payments are switched on but Stripe Checkout is not wired up yet.']);
    }

    // POST /api/wallet/sync — refresh the shared Morse Coins balance (no free coins: they are real Morse Coins now)
    if ($method === 'POST' && $segments === ['wallet', 'sync']) {
        $user = requireAuth($pdo);
        jsonResponse(200, ['coins' => $user['coins']]);
    }

    // POST /api/trades
    if ($method === 'POST' && $segments === ['trades']) {
        $user = requireTrader($pdo);
        $body = readJsonBody();
        $companyId = trim((string) ($body['companyId'] ?? ''));
        $side = (($body['side'] ?? 'buy') === 'sell') ? 'sell' : 'buy';
        $qty = (int) floor((float) ($body['shares'] ?? 0));

        if ($companyId === '' || $qty < 1 || $qty > 1000000) {
            jsonResponse(400, ['error' => 'Enter a valid whole share quantity (1 to 1,000,000).']);
        }

        $pdo->beginTransaction();
        try {
            // Serialize this trader's orders.
            $pdo->prepare('SELECT id FROM zx_users WHERE id = ? FOR UPDATE')->execute([$user['id']]);

            $cStmt = $pdo->prepare('SELECT id, ticker, current_price FROM zx_companies WHERE id = ? FOR UPDATE');
            $cStmt->execute([$companyId]);
            $cRow = $cStmt->fetch();
            if (!$cRow) {
                $pdo->rollBack();
                jsonResponse(404, ['error' => 'Company not found.']);
            }

            // Orders fill at the price after their own market impact, and settle in whole
            // Morse Coins (buys round up, sells round down), so a buy-then-sell can never
            // create coins out of nothing.
            $price = (float) $cRow['current_price'];
            $impact = min(0.055, 0.004 + $qty * 0.0012);
            $fill = $side === 'buy' ? max(0.25, round($price * (1 + $impact), 2)) : max(0.25, round($price * (1 - $impact), 2));
            $total = $side === 'buy' ? (int) ceil(round($qty * $fill, 2)) : (int) floor(round($qty * $fill, 2));

            $hStmt = $pdo->prepare('SELECT shares, locked_shares, avg_cost FROM zx_holdings WHERE user_id = ? AND company_id = ? FOR UPDATE');
            $hStmt->execute([$user['id'], $companyId]);
            $hRow = $hStmt->fetch();
            $currentShares = $hRow ? (int) $hRow['shares'] : 0;
            $locked = $hRow ? (int) $hRow['locked_shares'] : 0;
            $currentAvg = $hRow ? (float) $hRow['avg_cost'] : 0.0;

            if ($side === 'buy') {
                if (!zxChangeCoins($pdo, $user, -$total, 'buy', $companyId)) {
                    $pdo->rollBack();
                    jsonResponse(400, ['error' => zxNoFundsMessage($user, $total)]);
                }
                $newShares = $currentShares + $qty;
                $newAvg = round((($currentShares * $currentAvg) + $total) / $newShares, 2);
                $pdo->prepare(
                    'INSERT INTO zx_holdings (user_id, company_id, shares, avg_cost) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE shares = VALUES(shares), avg_cost = VALUES(avg_cost)'
                )->execute([$user['id'], $companyId, $newShares, $newAvg]);
                recordPriceTick($pdo, $companyId, $price, $impact, $qty * 4);
            } else {
                $sellable = max(0, $currentShares - $locked);
                if ($qty > $sellable) {
                    $pdo->rollBack();
                    $msg = $locked > 0
                        ? "You can sell {$sellable} share(s) of {$cRow['ticker']} ({$locked} founder share(s) are locked)."
                        : "You only hold {$currentShares} share(s) of {$cRow['ticker']}.";
                    jsonResponse(400, ['error' => $msg]);
                }
                $remaining = $currentShares - $qty;
                if (!zxChangeCoins($pdo, $user, $total, 'sell', $companyId)) {
                    $pdo->rollBack();
                    jsonResponse(500, ['error' => 'Order failed. Please try again.']);
                }
                if ($remaining <= 0) {
                    $pdo->prepare('DELETE FROM zx_holdings WHERE user_id = ? AND company_id = ?')->execute([$user['id'], $companyId]);
                } else {
                    $pdo->prepare('UPDATE zx_holdings SET shares = ? WHERE user_id = ? AND company_id = ?')->execute([$remaining, $user['id'], $companyId]);
                }
                recordPriceTick($pdo, $companyId, $price, -$impact, $qty * 4);
            }

            $pdo->prepare(
                'INSERT INTO zx_trades (user_id, company_id, side, shares, unit_price, total_coins) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$user['id'], $companyId, $side, $qty, $fill, $total]);

            $pdo->commit();
            $payload = fetchFullMarketPayload($pdo, $user['id'], $user);
            jsonResponse(200, array_merge(['ok' => true, 'total' => $total, 'fillPrice' => $fill], $payload));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[Morse Exchange trade] ' . $e->getMessage());
            jsonResponse(500, ['error' => 'Order failed. Please try again.']);
        }
    }

    // POST /api/companies/ipo
    if ($method === 'POST' && $segments === ['companies', 'ipo']) {
        $user = requireTrader($pdo);
        $body = readJsonBody();

        $officialName = substr(trim((string) ($body['officialName'] ?? '')), 0, 80);
        $displayName = substr(trim((string) ($body['displayName'] ?? '')), 0, 64);
        $ticker = substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper(trim((string) ($body['ticker'] ?? '')))), 0, 5);
        $securityCode = trim((string) ($body['securityCode'] ?? ''));
        $logoData = trim((string) ($body['logo'] ?? ''));
        $homeUrl = safeUrl((string) ($body['homeUrl'] ?? ''));
        $tips = substr(trim((string) ($body['tips'] ?? '')), 0, 360);
        $initialVote = (float) ($body['initialVote'] ?? 0);
        $predictedPrice = (float) ($body['predictedPrice'] ?? 0);
        $betCoins = (int) floor((float) ($body['betCoins'] ?? 0));

        if (mb_strlen($officialName) < 2 || mb_strlen($displayName) < 2) {
            jsonResponse(400, ['error' => 'Valid official and display names are required.']);
        }
        if (strlen($ticker) < 2 || strlen($ticker) > 5) {
            jsonResponse(400, ['error' => 'Ticker must be 2–5 characters.']);
        }
        if (strlen($securityCode) < 4) {
            jsonResponse(400, ['error' => 'Security code must be at least 4 characters.']);
        }
        if (!is_finite($initialVote) || $initialVote < 1 || $initialVote > 100000) {
            jsonResponse(400, ['error' => 'Invalid IPO price vote.']);
        }
        if (!is_finite($predictedPrice) || $predictedPrice < 1 || $predictedPrice > 100000) {
            jsonResponse(400, ['error' => 'Invalid predicted IPO price.']);
        }
        if ($betCoins < 5) {
            jsonResponse(400, ['error' => 'Minimum IPO wager is 5 Morse coins.']);
        }
        if ($betCoins > 1000000) {
            jsonResponse(400, ['error' => 'Maximum IPO wager is 1,000,000 Morse coins.']);
        }
        if ($logoData !== '' && (strlen($logoData) > 600000 || preg_match('#^(data:image/(png|jpeg|jpg|gif|webp|svg\+xml)[;,]|https://)#i', $logoData) !== 1)) {
            jsonResponse(400, ['error' => 'Logo must be an uploaded image (under 600 KB).']);
        }
        // One IPO per account per day (each IPO pays a prediction pot in shared Morse Coins).
        $recent = $pdo->prepare('SELECT COUNT(*) FROM zx_companies WHERE founder_user_id = ? AND created_at > (NOW() - INTERVAL 1 DAY)');
        $recent->execute([$user['id']]);
        if ((int) $recent->fetchColumn() >= 1) {
            jsonResponse(429, ['error' => 'You can launch one IPO per day. Come back tomorrow!']);
        }

        $pdo->beginTransaction();
        try {
            $uStmt = $pdo->prepare('SELECT id, name, handle FROM zx_users WHERE id = ? FOR UPDATE');
            $uStmt->execute([$user['id']]);
            $uRow = $uStmt->fetch();

            $dupStmt = $pdo->prepare('SELECT id FROM zx_companies WHERE ticker = ? LIMIT 1');
            $dupStmt->execute([$ticker]);
            if ($dupStmt->fetch()) {
                $pdo->rollBack();
                jsonResponse(409, ['error' => "Ticker \"{$ticker}\" is already listed."]);
            }

            if (!zxChangeCoins($pdo, $user, -$betCoins, 'ipo_bet', $ticker)) {
                $pdo->rollBack();
                jsonResponse(400, ['error' => zxNoFundsMessage($user, $betCoins)]);
            }

            $rivalNames = ['Maya_Q', 'KnightFork', 'BlitzWolf', 'SignalFox'];
            $betChoices = [5, 10, 15, 20, 25, 40];
            $allEntries = [[
                'userId' => $user['id'],
                'name' => (string) $uRow['name'],
                'isUser' => true,
                'initialVote' => $initialVote,
                'predictedPrice' => $predictedPrice,
                'betCoins' => (float) $betCoins,
            ]];

            foreach ($rivalNames as $rName) {
                $rv = max(1.0, round($initialVote * (0.76 + (mt_rand() / mt_getrandmax()) * 0.48), 2));
                $rb = (float) $betChoices[array_rand($betChoices)];
                $rp = max(1.0, round($rv * (0.9 + (mt_rand() / mt_getrandmax()) * 0.22), 2));
                $allEntries[] = [
                    'userId' => null,
                    'name' => $rName,
                    'isUser' => false,
                    'initialVote' => $rv,
                    'predictedPrice' => $rp,
                    'betCoins' => $rb,
                ];
            }

            $totalPool = round(array_sum(array_column($allEntries, 'betCoins')), 2);

            // Undercover 3x Vote Rule behind the scenes: every 1 Morse coin bet adds 3 extra votes
            $weightedSum = 0.0;
            $totalWeight = 0.0;
            foreach ($allEntries as $e) {
                $undercoverVotes = $e['betCoins'] * 3.0;
                $weightedSum += $e['initialVote'] * 1.0 + $e['predictedPrice'] * $undercoverVotes;
                $totalWeight += 1.0 + $undercoverVotes;
            }

            $officialPrice = max(1.0, round($weightedSum / max(1.0, $totalWeight), 2));
            usort($allEntries, static function (array $a, array $b) use ($officialPrice): int {
                return abs($a['predictedPrice'] - $officialPrice) <=> abs($b['predictedPrice'] - $officialPrice);
            });
            $winner = $allEntries[0];

            if ($winner['isUser']) {
                zxChangeCoins($pdo, $user, (int) floor($totalPool), 'ipo_pot', $ticker);
            }

            $nowMs = (int) round(microtime(true) * 1000);
            $companyId = 'cmp_' . $nowMs . '_' . mt_rand(10, 99);
            $openPrice = round($officialPrice * 1.008, 2);

            $pdo->prepare(
                'INSERT INTO zx_companies
                 (id, official_name, display_name, ticker, logo_data, home_url, tips, founder_user_id, founder_name, founder_handle, security_code_hash, status, is_demo, ipo_price, current_price, ipo_total_pool, ipo_winner_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'NEW IPO\', 0, ?, ?, ?, ?)'
            )->execute([
                $companyId, $officialName, $displayName, $ticker, $logoData, $homeUrl, $tips,
                $user['id'], $uRow['name'], $uRow['handle'], password_hash($securityCode, PASSWORD_DEFAULT),
                $officialPrice, $openPrice, $totalPool, $winner['name'],
            ]);

            $cStmt = $pdo->prepare('INSERT INTO zx_candles (company_id, ts_ms, open_price, high_price, low_price, close_price, volume) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $cStmt->execute([$companyId, $nowMs - 15000, $officialPrice, round($officialPrice * 1.012, 2), round($officialPrice * 0.992, 2), $officialPrice, (int) floor($totalPool * 2)]);
            $cStmt->execute([$companyId, $nowMs, $officialPrice, round($officialPrice * 1.018, 2), round($officialPrice * 0.995, 2), $openPrice, (int) floor($totalPool)]);

            $eStmt = $pdo->prepare(
                'INSERT INTO zx_ipo_entries (company_id, user_id, participant_name, initial_vote_price, predicted_price, bet_coins, undercover_weight, is_winner)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($allEntries as $e) {
                $isWin = ($e['name'] === $winner['name'] && $e['predictedPrice'] === $winner['predictedPrice']) ? 1 : 0;
                $eStmt->execute([$companyId, $e['userId'], $e['name'], $e['initialVote'], $e['predictedPrice'], $e['betCoins'], (int) ($e['betCoins'] * 3), $isWin]);
            }

            // 10 founder shares: count for votes, but locked (cannot be sold for coins).
            $pdo->prepare('INSERT INTO zx_holdings (user_id, company_id, shares, locked_shares, avg_cost) VALUES (?, ?, 10, 10, ?)')->execute([$user['id'], $companyId, $officialPrice]);

            $pdo->prepare('INSERT INTO zx_meetings (id, company_id, title, tag, author_name, body) VALUES (?, ?, ?, ?, ?, ?)')->execute([
                'm_ipo_' . $nowMs,
                $companyId,
                "Official IPO Launch — Welcome to {$displayName}!",
                'Announcement',
                $uRow['name'],
                "We are officially live on the Morse Exchange at an opening IPO price of ◈ " . number_format($officialPrice, 2) . ". {$tips}",
            ]);

            $pdo->prepare('INSERT INTO zx_proposals (id, company_id, title, description, option_a_label, option_a_votes, option_b_label, option_b_votes) VALUES (?, ?, ?, ?, ?, 10, ?, 5)')->execute([
                'p_ipo_' . $nowMs,
                $companyId,
                "First Post-IPO Priority for {$displayName}?",
                'Shareholders vote with their holdings to steer our first milestone after launch.',
                'Focus on Rapid Growth',
                'Build Community Reserves',
            ]);

            $pdo->commit();

            $payload = fetchFullMarketPayload($pdo, $user['id'], $user);
            jsonResponse(201, array_merge([
                'companyId' => $companyId,
                'ipoResult' => [
                    'officialPrice' => $officialPrice,
                    'totalPool' => $totalPool,
                    'winnerName' => $winner['name'],
                    'userWon' => (bool) $winner['isUser'],
                    'yourGuess' => $predictedPrice,
                    'yourBet' => (float) $betCoins,
                ],
            ], $payload));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[Morse Exchange ipo] ' . $e->getMessage());
            jsonResponse(500, ['error' => 'IPO launch failed.']);
        }
    }

    // POST /api/companies/{id}/meetings
    if ($method === 'POST' && count($segments) === 3 && $segments[0] === 'companies' && $segments[2] === 'meetings') {
        $user = requireAuth($pdo);
        $body = readJsonBody();
        $companyId = $segments[1];
        $code = trim((string) ($body['securityCode'] ?? ''));
        $title = substr(trim((string) ($body['title'] ?? '')), 0, 120);
        $tag = substr(trim((string) ($body['tag'] ?? 'Live Meeting')), 0, 32);
        $mBody = substr(trim((string) ($body['body'] ?? '')), 0, 600);

        $stmt = $pdo->prepare('SELECT id, security_code_hash FROM zx_companies WHERE id = ? LIMIT 1');
        $stmt->execute([$companyId]);
        $comp = $stmt->fetch();
        if (!$comp) {
            jsonResponse(404, ['error' => 'Company not found.']);
        }
        if (!password_verify($code, (string) $comp['security_code_hash'])) {
            jsonResponse(403, ['error' => 'Incorrect company security code. Founder verification failed.']);
        }
        if (mb_strlen($title) < 3 || mb_strlen($mBody) < 6) {
            jsonResponse(400, ['error' => 'Please provide a meeting title and agenda notes.']);
        }

        $pdo->prepare('INSERT INTO zx_meetings (id, company_id, title, tag, author_name, body) VALUES (?, ?, ?, ?, ?, ?)')->execute([
            'm_' . time() . '_' . mt_rand(10, 99),
            $companyId,
            $title,
            $tag !== '' ? $tag : 'Live Meeting',
            $user['name'],
            $mBody,
        ]);

        jsonResponse(201, fetchFullMarketPayload($pdo, $user['id'], $user));
    }

    // POST /api/companies/{id}/meetings/{meetingId}/replies
    if ($method === 'POST' && count($segments) === 5 && $segments[0] === 'companies' && $segments[2] === 'meetings' && $segments[4] === 'replies') {
        $user = requireAuth($pdo);
        $body = readJsonBody();
        $companyId = $segments[1];
        $meetingId = $segments[3];
        $text = substr(trim((string) ($body['text'] ?? '')), 0, 280);
        if ($text === '') {
            jsonResponse(400, ['error' => 'Reply cannot be empty.']);
        }

        $hStmt = $pdo->prepare('SELECT shares FROM zx_holdings WHERE user_id = ? AND company_id = ?');
        $hStmt->execute([$user['id'], $companyId]);
        $sharesSnap = (int) ($hStmt->fetchColumn() ?: 0);

        $pdo->prepare('INSERT INTO zx_meeting_replies (meeting_id, user_id, author_name, shares_snapshot, body) VALUES (?, ?, ?, ?, ?)')->execute([
            $meetingId,
            $user['id'],
            $user['name'],
            $sharesSnap,
            $text,
        ]);

        jsonResponse(201, fetchFullMarketPayload($pdo, $user['id'], $user));
    }

    // POST /api/companies/{id}/proposals
    if ($method === 'POST' && count($segments) === 3 && $segments[0] === 'companies' && $segments[2] === 'proposals') {
        $user = requireAuth($pdo);
        $body = readJsonBody();
        $companyId = $segments[1];
        $code = trim((string) ($body['securityCode'] ?? ''));
        $title = substr(trim((string) ($body['title'] ?? '')), 0, 140);
        $desc = substr(trim((string) ($body['desc'] ?? 'Shareholder-weighted company decision.')), 0, 300);
        $optA = substr(trim((string) ($body['optA'] ?? 'Approve')), 0, 80);
        $optB = substr(trim((string) ($body['optB'] ?? 'Decline')), 0, 80);

        $stmt = $pdo->prepare('SELECT id, security_code_hash FROM zx_companies WHERE id = ? LIMIT 1');
        $stmt->execute([$companyId]);
        $comp = $stmt->fetch();
        if (!$comp) {
            jsonResponse(404, ['error' => 'Company not found.']);
        }
        if (!password_verify($code, (string) $comp['security_code_hash'])) {
            jsonResponse(403, ['error' => 'Incorrect company security code. Founder verification failed.']);
        }
        if (mb_strlen($title) < 4) {
            jsonResponse(400, ['error' => 'Enter a clear proposal question.']);
        }

        $pdo->prepare(
            'INSERT INTO zx_proposals (id, company_id, title, description, option_a_label, option_b_label) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            'p_' . time() . '_' . mt_rand(10, 99),
            $companyId,
            $title,
            $desc !== '' ? $desc : 'Shareholder-weighted company decision.',
            $optA !== '' ? $optA : 'Approve',
            $optB !== '' ? $optB : 'Decline',
        ]);

        jsonResponse(201, fetchFullMarketPayload($pdo, $user['id'], $user));
    }

    // POST /api/proposals/{proposalId}/vote
    if ($method === 'POST' && count($segments) === 3 && $segments[0] === 'proposals' && $segments[2] === 'vote') {
        $user = requireAuth($pdo);
        $body = readJsonBody();
        $proposalId = $segments[1];
        $optionIdx = (int) ($body['optionIdx'] ?? -1);
        if ($optionIdx !== 0 && $optionIdx !== 1) {
            jsonResponse(400, ['error' => 'Invalid vote option.']);
        }

        $pdo->beginTransaction();
        try {
            $pStmt = $pdo->prepare('SELECT id, company_id FROM zx_proposals WHERE id = ? FOR UPDATE');
            $pStmt->execute([$proposalId]);
            $prop = $pStmt->fetch();
            if (!$prop) {
                $pdo->rollBack();
                jsonResponse(404, ['error' => 'Proposal not found.']);
            }

            $hStmt = $pdo->prepare('SELECT shares FROM zx_holdings WHERE user_id = ? AND company_id = ?');
            $hStmt->execute([$user['id'], $prop['company_id']]);
            $myShares = (int) ($hStmt->fetchColumn() ?: 0);
            if ($myShares <= 0) {
                $pdo->rollBack();
                jsonResponse(400, ['error' => 'Buy shares of this company first to gain voting power.']);
            }

            $vStmt = $pdo->prepare('SELECT 1 FROM zx_proposal_votes WHERE proposal_id = ? AND user_id = ? LIMIT 1');
            $vStmt->execute([$proposalId, $user['id']]);
            if ($vStmt->fetch()) {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'You have already voted on this proposal.']);
            }

            $pdo->prepare('INSERT INTO zx_proposal_votes (proposal_id, user_id, option_idx, weight_shares) VALUES (?, ?, ?, ?)')->execute([
                $proposalId,
                $user['id'],
                $optionIdx,
                $myShares,
            ]);

            $col = $optionIdx === 0 ? 'option_a_votes' : 'option_b_votes';
            $pdo->prepare("UPDATE zx_proposals SET {$col} = {$col} + ? WHERE id = ?")->execute([$myShares, $proposalId]);

            $cStmt = $pdo->prepare('SELECT current_price FROM zx_companies WHERE id = ? FOR UPDATE');
            $cStmt->execute([$prop['company_id']]);
            // Votes add volume but no longer move the price (repeat votes could pump a stock for free coins).
            recordPriceTick($pdo, (string) $prop['company_id'], (float) $cStmt->fetchColumn(), 0.0, $myShares * 2);

            $pdo->commit();
            $payload = fetchFullMarketPayload($pdo, $user['id'], $user);
            jsonResponse(200, array_merge(['votedShares' => $myShares], $payload));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            jsonResponse(500, ['error' => 'Failed to record vote.']);
        }
    }

    jsonResponse(404, ['error' => 'Endpoint not found.']);
} catch (Throwable $e) {
    error_log('[Morse Exchange PHP API] ' . $e->getMessage());
    jsonResponse(500, ['error' => 'Server or MySQL connection error.']);
}