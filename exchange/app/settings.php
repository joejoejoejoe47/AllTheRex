<?php
/**
 * Morse Exchange — private settings (this folder is blocked from the web).
 *
 * Database: the same MySQL as Morse Chess / ComboCraft. Settings are read the
 * same way ComboCraft reads them, DB_* keys only:
 *   1. real environment variables DB_* (or ZX_DB_*)
 *   2. exchange/app/.env
 *   3. the sibling apps' app/.env files: combocraft, chess, worlddomination
 * Exchange data lives in zx_* tables. Existing Morse tables are only read,
 * except profiles.coins (Junior Investor balance) and the Morse sign-in
 * tables (user / account / session), which are used exactly like Morse Chess.
 */

declare(strict_types=1);

const ZX_DB_KEYS = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_SOCKET'];

/* ---------------------------------------------------------------------------
   Graduated Investor (real money) — card payments are SWITCHED OFF.
   Planned model: a card purchase buys a trading coin balance for a Graduated
   account (zx_users.grad_coins). There is no cash-out. When Stripe is set up,
   set ZX_CARD_PAYMENTS=on and the STRIPE_* keys in exchange/app/.env (or the
   Plesk environment), then add the Stripe Checkout + webhook endpoints at the
   placeholder in api.php (route "payments/checkout"). Until then no card
   fields are shown and no card data is ever collected or stored.
--------------------------------------------------------------------------- */
function zxCardPaymentsEnabled(): bool
{
    $v = strtolower((string) (zxSetting('ZX_CARD_PAYMENTS') ?? 'off'));
    $stripeReady = (zxSetting('STRIPE_SECRET_KEY') ?? '') !== '' && (zxSetting('STRIPE_WEBHOOK_SECRET') ?? '') !== '';
    return in_array($v, ['1', 'on', 'true', 'yes'], true) && $stripeReady;
}

function zxAppRoot(): string
{
    return __DIR__;
}

/** @return array<string,string> */
function zxLoadEnvFile(string $path): array
{
    $out = [];
    if (!@is_file($path) || !@is_readable($path)) {
        return $out;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $key = trim(substr($line, 0, $eq));
        $val = trim(substr($line, $eq + 1));
        if (strlen($val) >= 2 && ($val[0] === '"' || $val[0] === "'") && substr($val, -1) === $val[0]) {
            $val = substr($val, 1, -1);
        }
        $out[$key] = $val;
    }
    return $out;
}

/** Non-DB setting (payments switch, Stripe placeholders): env, then exchange/app/.env only. */
function zxSetting(string $key): ?string
{
    $env = getenv($key);
    if ($env !== false && trim($env) !== '') {
        return trim($env);
    }
    static $own = null;
    if ($own === null) {
        $own = zxLoadEnvFile(zxAppRoot() . '/.env');
    }
    $v = $own[$key] ?? null;
    return ($v !== null && trim($v) !== '') ? trim($v) : null;
}

/** @param array<string,string> $data @return array<string,string> */
function zxDbKeysOnly(array $data): array
{
    $out = [];
    foreach (ZX_DB_KEYS as $key) {
        foreach ([$key, 'WD_' . $key, 'CC_' . $key, 'ZX_' . $key] as $alias) {
            if (isset($data[$alias]) && trim((string) $data[$alias]) !== '') {
                $out[$key] = (string) $data[$alias];
            }
        }
    }
    return $out;
}

/** @param array<string,string> $c */
function zxHasDb(array $c): bool
{
    return trim($c['DB_NAME'] ?? '') !== '' && trim($c['DB_USER'] ?? '') !== '';
}

/** @return array{0: array<string,string>, 1: string} DB settings and where they came from (no values). */
function zxDbConfig(): array
{
    $fromEnv = [];
    foreach (ZX_DB_KEYS as $key) {
        foreach (['ZX_' . $key, $key] as $name) {
            $v = getenv($name);
            if ($v !== false && trim($v) !== '') {
                $fromEnv[$key] = trim($v);
                break;
            }
        }
    }
    if (zxHasDb($fromEnv)) {
        return [$fromEnv, 'env'];
    }
    $own = zxDbKeysOnly(zxLoadEnvFile(zxAppRoot() . '/.env'));
    if (zxHasDb($own)) {
        return [$own, 'exchange_env'];
    }
    $siteRoot = dirname(zxAppRoot(), 2);
    foreach (['combocraft', 'chess', 'worlddomination'] as $app) {
        $path = $siteRoot . '/' . $app . '/app/.env';
        $real = @realpath($path);
        if ($real === false) {
            continue;
        }
        $norm = str_replace('\\', '/', $real);
        if (!str_ends_with($norm, '/' . $app . '/app/.env')) {
            continue;
        }
        $c = zxDbKeysOnly(zxLoadEnvFile($real));
        if (zxHasDb($c)) {
            return [$c, $app . '_env'];
        }
    }
    return [[], 'none'];
}
