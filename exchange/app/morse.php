<?php
/**
 * Morse Exchange — shared Morse account sign-in (same as Morse Chess / ComboCraft).
 *
 * Uses the existing Morse tables exactly the way /chess and /combocraft do:
 *  - passwords: password_hash() of base64(sha256(password)) in `account`
 *    (providerId 'credential'); never stored or logged in plain text
 *  - sessions: random token in the HttpOnly `morse_session` cookie (path /,
 *    SameSite=Lax, Secure on https); only its sha256 is stored in `session`
 *  - coins: `profiles.coins` is the one shared Morse Coins balance
 * So signing in here signs you in to Morse Chess and ComboCraft too, and the
 * other way round.
 */

declare(strict_types=1);

const ZX_MORSE_COOKIE = 'morse_session';
const ZX_SESSION_DAYS = 30;
const ZX_USERNAME_RE = '/^[a-zA-Z0-9_]{8,20}$/';
const ZX_SYNTH_DOMAIN = '@players.moreschess.app';

function zxTs(int $ms): string
{
    $sec = intdiv($ms, 1000);
    return gmdate('Y-m-d H:i:s', $sec) . sprintf('.%03d', $ms - $sec * 1000);
}

function zxNowMs(): int
{
    return (int) floor(microtime(true) * 1000);
}

function zxIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    $fwd = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return $fwd === 'https' || str_starts_with($fwd, 'https,');
}

function zxClientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function zxMorseHash(string $password): string
{
    return password_hash(base64_encode(hash('sha256', $password, true)), PASSWORD_DEFAULT);
}

function zxMorseVerify(string $password, string $hash): bool
{
    return password_verify(base64_encode(hash('sha256', $password, true)), $hash);
}

function zxSessionToken(): string
{
    $t = $_COOKIE[ZX_MORSE_COOKIE] ?? '';
    return (is_string($t) && strlen($t) >= 20 && strlen($t) <= 200) ? $t : '';
}

/** CSRF token bound to the HttpOnly session cookie (page scripts on other sites cannot read or compute it). */
function zxCsrfToken(): string
{
    $t = zxSessionToken();
    return $t === '' ? '' : hash_hmac('sha256', 'morse-exchange-csrf', $t);
}

function zxSetSessionCookie(string $token, int $expiresSec): void
{
    if (!headers_sent()) {
        setcookie(ZX_MORSE_COOKIE, $token, [
            'expires' => $expiresSec,
            'path' => '/',
            'secure' => zxIsHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    if ($token === '') {
        unset($_COOKIE[ZX_MORSE_COOKIE]);
    } else {
        $_COOKIE[ZX_MORSE_COOKIE] = $token;
    }
}

/** @return array{id:string,name:string}|null The signed-in Morse account from the shared cookie. */
function zxMorseSessionUser(PDO $pdo): ?array
{
    $token = zxSessionToken();
    if ($token === '') {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT s.`expiresAt` AS expiresAt, u.`id` AS uid, u.`name` AS name, p.`username` AS username
         FROM `session` s JOIN `user` u ON u.`id` = s.`userId`
         LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
         WHERE s.`token` = ? LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $exp = strtotime((string) $row['expiresAt'] . ' UTC');
    if ($exp !== false && $exp < time()) {
        return null;
    }
    $name = (string) ($row['username'] ?: $row['name'] ?: 'Morse player');
    return ['id' => (string) $row['uid'], 'name' => $name];
}

function zxStartMorseSession(PDO $pdo, string $userId): void
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $now = zxNowMs();
    $expires = $now + ZX_SESSION_DAYS * 86400 * 1000;
    $pdo->prepare(
        'INSERT INTO `session` (`id`, `expiresAt`, `token`, `createdAt`, `updatedAt`, `ipAddress`, `userAgent`, `userId`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        bin2hex(random_bytes(16)),
        zxTs($expires),
        hash('sha256', $token),
        zxTs($now),
        zxTs($now),
        zxClientIp(),
        mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
        $userId,
    ]);
    zxSetSessionCookie($token, intdiv($expires, 1000));
}

function zxEndMorseSession(PDO $pdo): void
{
    $token = zxSessionToken();
    if ($token !== '') {
        try {
            $pdo->prepare('DELETE FROM `session` WHERE `token` = ?')->execute([hash('sha256', $token)]);
        } catch (Throwable $e) {
        }
    }
    zxSetSessionCookie('', time() - 3600);
}

/** Same sliding-window throttle table Morse Chess uses. Throws via jsonResponse when over the limit. */
function zxThrottle(PDO $pdo, string $bucket, int $limit, int $windowSec, bool $record): void
{
    try {
        $now = zxNowMs();
        $stmt = $pdo->prepare('SELECT `hits`, `window_start` FROM `auth_throttle` WHERE `bucket` = ?');
        $stmt->execute([$bucket]);
        $row = $stmt->fetch();
        $start = $row ? strtotime((string) $row['window_start'] . ' UTC') : false;
        if (!$row || $start === false || ($start + $windowSec) * 1000 < $now) {
            if ($record) {
                $pdo->prepare(
                    'INSERT INTO `auth_throttle` (`bucket`, `hits`, `window_start`) VALUES (?, 1, ?)
                     ON DUPLICATE KEY UPDATE `hits` = 1, `window_start` = VALUES(`window_start`)'
                )->execute([$bucket, zxTs($now)]);
            }
            return;
        }
        if ((int) $row['hits'] >= $limit) {
            jsonResponse(429, ['error' => 'Too many attempts. Try again in a few minutes.']);
        }
        if ($record) {
            $pdo->prepare('UPDATE `auth_throttle` SET `hits` = `hits` + 1 WHERE `bucket` = ?')->execute([$bucket]);
        }
    } catch (PDOException $e) {
        // Throttle table missing: fail open, a valid password is still required.
    }
}

/** Morse Chess sign-in: username (or email) + password. Returns the Morse user id. */
function zxMorseSignIn(PDO $pdo, string $username, string $password): string
{
    $username = trim($username);
    if ($username === '') {
        jsonResponse(400, ['error' => 'Enter your Morse username.']);
    }
    if (strlen($password) < 8 || strlen($password) > 128) {
        jsonResponse(401, ['error' => 'No Morse account with that username and password.']);
    }
    $bucket = 'zx-signin:' . sha1(zxClientIp() . '|' . strtolower($username));
    zxThrottle($pdo, $bucket, 10, 600, false);
    if (str_contains($username, '@')) {
        $email = strtolower($username);
    } else {
        $f = $pdo->prepare('SELECT u.`email` FROM `user` u JOIN `profiles` p ON p.`user_id` = u.`id` WHERE p.`username_lc` = ? LIMIT 1');
        $f->execute([strtolower($username)]);
        $email = strtolower((string) ($f->fetchColumn() ?: (strtolower($username) . ZX_SYNTH_DOMAIN)));
    }
    $stmt = $pdo->prepare(
        'SELECT u.`id` AS id, a.`password` AS pw FROM `user` u
         JOIN `account` a ON a.`userId` = u.`id` AND a.`providerId` = ?
         WHERE u.`email` = ? LIMIT 1'
    );
    $stmt->execute(['credential', $email]);
    $row = $stmt->fetch();
    if (!$row || !is_string($row['pw'] ?? null) || !zxMorseVerify($password, (string) $row['pw'])) {
        zxThrottle($pdo, $bucket, 10, 600, true);
        jsonResponse(401, ['error' => 'No Morse account with that username and password.']);
    }
    zxStartMorseSession($pdo, (string) $row['id']);
    return (string) $row['id'];
}

/** Morse Chess sign-up: the same account rows /chess and /combocraft create. Returns the Morse user id. */
function zxMorseSignUp(PDO $pdo, string $username, string $password): string
{
    $username = trim($username);
    if (!preg_match(ZX_USERNAME_RE, $username)) {
        jsonResponse(400, ['error' => 'Usernames are 8–20 letters, numbers, or underscores.']);
    }
    if (strlen($password) < 8) {
        jsonResponse(400, ['error' => 'Password must be at least 8 characters.']);
    }
    if (strlen($password) > 128) {
        jsonResponse(400, ['error' => 'Password is too long.']);
    }
    zxThrottle($pdo, 'zx-signup:' . zxClientIp(), 10, 3600, true);
    $email = strtolower($username) . ZX_SYNTH_DOMAIN;
    $c1 = $pdo->prepare('SELECT 1 FROM `user` WHERE `email` = ? LIMIT 1');
    $c1->execute([$email]);
    $c2 = $pdo->prepare('SELECT 1 FROM `profiles` WHERE `username_lc` = ? LIMIT 1');
    $c2->execute([strtolower($username)]);
    if ($c1->fetch() || $c2->fetch()) {
        jsonResponse(409, ['error' => 'That username is already taken. If it is yours, switch to Sign In.']);
    }
    $id = bin2hex(random_bytes(16));
    $now = zxTs(zxNowMs());
    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO `user` (`id`, `name`, `email`, `emailVerified`, `image`, `createdAt`, `updatedAt`) VALUES (?, ?, ?, 0, NULL, ?, ?)')
            ->execute([$id, $username, $email, $now, $now]);
        $pdo->prepare('INSERT INTO `account` (`id`, `accountId`, `providerId`, `userId`, `password`, `createdAt`, `updatedAt`) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([bin2hex(random_bytes(16)), $id, 'credential', $id, zxMorseHash($password), $now, $now]);
        $pdo->prepare(
            'INSERT INTO `profiles` (user_id, username, username_lc, score, last_seen, created_at, equipped_board, elo_scaled, coins, coins_ready, owned_boards)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0, 0, ?)'
        )->execute([$id, $username, strtolower($username), 1200, $now, $now, 'lodge', '']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[morse exchange signup] ' . $e->getMessage());
        jsonResponse(422, ['error' => 'Could not create that account. Try a different username.']);
    }
    zxStartMorseSession($pdo, $id);
    return $id;
}
