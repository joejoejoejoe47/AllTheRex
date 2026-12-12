<?php
/**
 * UMU helpers: free, keyless commodity quotes + unit conversion.
 *
 * Sources (no API key, no signup), tried in this order for every commodity:
 *   1. Yahoo Finance chart endpoint  (front-month futures / spot, ~15 min delayed)
 *   2. Stooq quote CSV               (same futures, independent backup)
 * Water has no market: its price is the manual value in commodities.manual_price_usd.
 */
if (!defined('DB_HOST')) {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/db.php';
}

/** slug => [yahoo symbol, stooq symbol, quote unit, quoted in cents?, grams per bushel (grains only)] */
function umu_sources(): array
{
    $map = [
        'gold'        => ['GC=F',  'gc.f', 'troy_oz', false, null],
        'silver'      => ['SI=F',  'si.f', 'troy_oz', false, null],
        'crude_oil'   => ['CL=F',  'cl.f', 'bbl',     false, null],
        'natural_gas' => ['NG=F',  'ng.f', 'mmbtu',   false, null],
        'copper'      => ['HG=F',  'hg.f', 'lb',      false, null],
        'aluminum'    => ['ALI=F', null,   'tonne',   false, null],
        'wheat'       => ['ZW=F',  'zw.f', 'bu',      true,  27215.5],
        'corn'        => ['ZC=F',  'zc.f', 'bu',      true,  25401.2],
        'soybeans'    => ['ZS=F',  'zs.f', 'bu',      true,  27215.5],
        'cotton'      => ['CT=F',  'ct.f', 'lb',      true,  null],
        'sugar'       => ['SB=F',  'sb.f', 'lb',      true,  null],
        'coffee'      => ['KC=F',  'kc.f', 'lb',      true,  null],
        'lumber'      => ['LBR=F', 'lb.f', '1000bf',  false, null],
    ];
    $alias = ['wti' => 'crude_oil', 'oil' => 'crude_oil', 'soybean' => 'soybeans', 'aluminium' => 'aluminum', 'natgas' => 'natural_gas'];
    foreach ($alias as $a => $to) {
        $map[$a] = $map[$to];
    }
    return $map;
}

/** unit name => [dimension, size in that dimension's base unit]. Bases: gram, barrel, bushel, board foot, MMBtu, gallon. */
function umu_units(): array
{
    return [
        'g' => ['mass', 1.0], 'gram' => ['mass', 1.0], 'grams' => ['mass', 1.0],
        'kg' => ['mass', 1000.0], 'kilogram' => ['mass', 1000.0],
        'oz' => ['mass', 28.349523125], 'ounce' => ['mass', 28.349523125],
        'troy_oz' => ['mass', 31.1034768], 'troy_ounce' => ['mass', 31.1034768], 'toz' => ['mass', 31.1034768],
        'lb' => ['mass', 453.59237], 'pound' => ['mass', 453.59237],
        't' => ['mass', 1000000.0], 'tonne' => ['mass', 1000000.0], 'metric_ton' => ['mass', 1000000.0], 'mt' => ['mass', 1000000.0],
        'bbl' => ['bbl', 1.0], 'barrel' => ['bbl', 1.0], 'barrels' => ['bbl', 1.0],
        'bu' => ['bu', 1.0], 'bushel' => ['bu', 1.0], 'bushels' => ['bu', 1.0],
        'bf' => ['bf', 1.0], 'board_foot' => ['bf', 1.0], 'board_feet' => ['bf', 1.0], 'board-foot' => ['bf', 1.0],
        '1000bf' => ['bf', 1000.0],
        'mmbtu' => ['mmbtu', 1.0],
        'gallon' => ['gal', 1.0], 'gal' => ['gal', 1.0], 'gallons' => ['gal', 1.0],
    ];
}

/**
 * USD per ONE basket unit, given a quote in USD (or cents) per quote unit.
 * Throws if the basket unit cannot be derived from the quote unit.
 */
function umu_to_basket_unit(float $quote, string $slug, string $basketUnit): float
{
    $src = umu_sources()[$slug] ?? null;
    if (!$src) {
        throw new RuntimeException("no free price source for '{$slug}'");
    }
    [, , $quoteUnit, $cents, $bushelGrams] = $src;
    $units = umu_units();
    $bu = strtolower(trim($basketUnit));
    if (!isset($units[$bu])) {
        throw new RuntimeException("unknown basket unit '{$basketUnit}' for {$slug}");
    }
    [$bDim, $bSize] = $units[$bu];
    [$qDim, $qSize] = $units[$quoteUnit];
    if ($qDim === 'bu' && $bDim === 'mass' && $bushelGrams) {      // grain quoted per bushel, basket in tonnes/kg
        $qDim = 'mass';
        $qSize = $bushelGrams;
    }
    if ($bDim !== $qDim) {
        throw new RuntimeException("cannot convert {$quoteUnit} to {$basketUnit} for {$slug}");
    }
    $usd = $cents ? $quote / 100.0 : $quote;
    return $usd * ($bSize / $qSize);
}

function umu_http_get(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12, CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; AllTheRex-UMU/1.0; +https://alltherex.com/urbank/)',
        CURLOPT_HTTPHEADER => ['Accept: application/json,text/csv,*/*'],
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($body !== false && $code >= 200 && $code < 300) ? (string)$body : null;
}

/** Hook for tests: set $GLOBALS['UMU_HTTP'] = fn(string $url): ?string */
function umu_fetch(string $url): ?string
{
    return isset($GLOBALS['UMU_HTTP']) ? ($GLOBALS['UMU_HTTP'])($url) : umu_http_get($url);
}

/** @return array{price:float,time:?int}|null */
function umu_parse_yahoo_quote(?string $body): ?array
{
    $meta = json_decode((string)$body, true)['chart']['result'][0]['meta'] ?? null;
    $p = $meta['regularMarketPrice'] ?? null;
    if (!is_numeric($p) || (float)$p <= 0) {
        return null;
    }
    return ['price' => (float)$p, 'time' => isset($meta['regularMarketTime']) ? (int)$meta['regularMarketTime'] : null];
}

/** @return array{price:float,time:?int}|null */
function umu_parse_stooq_quote(?string $body): ?array
{
    $lines = preg_split('/\r?\n/', trim((string)$body));
    if (count($lines) < 2) {
        return null;
    }
    $f = str_getcsv($lines[1]);                      // Symbol,Date,Time,Close
    if (count($f) < 4 || !is_numeric($f[3]) || (float)$f[3] <= 0) {
        return null;
    }
    $t = strtotime(($f[1] ?? '') . ' ' . ($f[2] ?? '') . ' UTC');
    return ['price' => (float)$f[3], 'time' => $t ?: null];
}

/** Latest quote for a slug from the first source that answers. @return array{price:float,time:?int,provider:string} */
function umu_latest_quote(string $slug): array
{
    $src = umu_sources()[$slug] ?? null;
    if (!$src) {
        throw new RuntimeException("no free price source for '{$slug}'");
    }
    $tried = [];
    if ($src[0]) {
        $q = umu_parse_yahoo_quote(umu_fetch('https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($src[0]) . '?range=1d&interval=1d'));
        if ($q) {
            return $q + ['provider' => 'yahoo'];
        }
        $tried[] = 'yahoo';
    }
    if ($src[1]) {
        $q = umu_parse_stooq_quote(umu_fetch('https://stooq.com/q/l/?' . http_build_query(['s' => $src[1], 'f' => 'sd2t2c', 'h' => 1, 'e' => 'csv'])));
        if ($q) {
            return $q + ['provider' => 'stooq'];
        }
        $tried[] = 'stooq';
    }
    throw new RuntimeException('no quote from ' . implode(' or ', $tried ?: ['any source']));
}

/** Daily closes for charting history: [ 'YYYY-MM-DD' => close ] from Yahoo. */
function umu_history(string $slug, string $range = '3mo'): array
{
    $src = umu_sources()[$slug] ?? null;
    if (!$src || !$src[0]) {
        return [];
    }
    $body = umu_fetch('https://query1.finance.yahoo.com/v8/finance/chart/' . rawurlencode($src[0]) . '?range=' . rawurlencode($range) . '&interval=1d');
    $r = json_decode((string)$body, true)['chart']['result'][0] ?? null;
    $ts = $r['timestamp'] ?? [];
    $cl = $r['indicators']['quote'][0]['close'] ?? [];
    $out = [];
    foreach ($ts as $i => $t) {
        if (isset($cl[$i]) && is_numeric($cl[$i]) && (float)$cl[$i] > 0) {
            $out[gmdate('Y-m-d', (int)$t)] = (float)$cl[$i];
        }
    }
    return $out;
}

/** Column names of a table (so the scripts work with whichever schema version is installed). */
function umu_columns(PDO $pdo, string $table): array
{
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`') as $r) {
        $cols[] = $r['Field'];
    }
    return $cols;
}
