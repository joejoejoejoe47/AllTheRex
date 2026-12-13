<?php
/**
 * fetch_prices.php — pulls free commodity quotes (no API key), prices the UMU basket, stores a snapshot.
 *
 *   CLI:  php fetch_prices.php
 *   HTTP: https://alltherex.com/urbank/fetch_prices.php?key=SECRET     (SECRET = CRON_SECRET or ADMIN_PASSWORD from config.php)
 *   First run, to fill the graph with ~3 months of history:   ...?key=SECRET&backfill=1
 * Schedule it every 30-60 minutes (Plesk > Scheduled Tasks > "Fetch a URL").
 */
require_once __DIR__ . '/init.php';
require_once __DIR__ . '/functions.php';

$cli = php_sapi_name() === 'cli';
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    $key = (string)($_GET['key'] ?? '');
    $ok  = ($key !== '') && ((defined('CRON_SECRET') && hash_equals((string)CRON_SECRET, $key)) || hash_equals((string)ADMIN_PASSWORD, $key));
    if (!$ok) {
        http_response_code(403);
        exit("Forbidden: add ?key=<CRON_SECRET or ADMIN_PASSWORD from config.php>\n");
    }
}

$pdo = get_db();
$commodities = $pdo->query('SELECT * FROM commodities WHERE active = 1 ORDER BY sort_order, id')->fetchAll();
$priceCols = umu_columns($pdo, 'commodity_prices');

function umu_store_price(PDO $pdo, array $priceCols, int $id, float $price, float $raw, string $rawUnit, ?int $time, string $source): void
{
    $vals = ['commodity_id' => $id, 'price_per_basket_unit' => $price, 'raw_price' => $raw, 'raw_unit' => $rawUnit,
             'price_date' => $time ? gmdate('Y-m-d', $time) : null, 'source' => $source];
    $vals = array_intersect_key($vals, array_flip($priceCols));
    $pdo->prepare('INSERT INTO commodity_prices (' . implode(',', array_keys($vals)) . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')')
        ->execute(array_values($vals));
}

// ---------- history backfill (optional) ----------
if (!empty($_GET['backfill']) || ($cli && in_array('--backfill', $argv ?? [], true))) {
    $series = [];
    $manual = [];
    foreach ($commodities as $c) {
        $slug = $c['slug'];
        if (!isset(umu_sources()[$slug])) {                       // water or anything without a market: constant manual price
            $manual[$slug] = (float)($c['manual_price_usd'] ?? 0);
            continue;
        }
        $h = umu_history($slug, '3mo');
        if (!$h) {
            exit("Backfill stopped: no history for {$slug} (source unreachable). Nothing was written.\n");
        }
        ksort($h);
        $series[$slug] = $h;
    }
    $dates = [];
    foreach ($series as $h) { $dates += array_flip(array_keys($h)); }
    $dates = array_keys($dates);
    sort($dates);
    // Idempotent: drop earlier backfilled rows, then fill every calendar day that has no real snapshot.
    $pdo->exec("DELETE FROM umu_value_history WHERE detail_json LIKE '%\"backfill\":true%'");
    $info = $pdo->query('SELECT COUNT(*) n, MIN(computed_at) a, MAX(computed_at) b FROM umu_value_history')->fetch();
    echo "Existing real snapshots: {$info['n']}" . ($info['n'] ? " ({$info['a']} to {$info['b']})" : '') . "\n";
    echo 'Market history: ' . count($dates) . ' days' . ($dates ? " ({$dates[0]} to " . end($dates) . ')' : '') . "\n";
    $haveDay = [];
    foreach ($pdo->query('SELECT DISTINCT DATE(computed_at) d FROM umu_value_history') as $r) { $haveDay[$r['d']] = true; }
    $last = [];
    $written = 0;
    $ins = $pdo->prepare('INSERT INTO umu_value_history (value_usd, detail_json, computed_at) VALUES (?, ?, ?)');
    foreach ($dates as $d) {
        foreach ($series as $slug => $h) { if (isset($h[$d])) { $last[$slug] = $h[$d]; } }
        if (count($last) < count($series)) { continue; }          // wait until every commodity has a price
        if (isset($haveDay[$d])) { continue; }                    // a real snapshot already covers this day
        $total = 0.0; $detail = [];
        foreach ($commodities as $c) {
            try {
                $p = isset($series[$c['slug']]) ? umu_to_basket_unit($last[$c['slug']], $c['slug'], $c['basket_unit']) : $manual[$c['slug']];
            } catch (Throwable $e) { echo "  skip {$c['slug']}: {$e->getMessage()}\n"; continue; }
            $contrib = $p * (float)$c['basket_quantity'];
            $total += $contrib;
            $detail[$c['slug']] = ['display_name' => $c['display_name'], 'quantity' => (float)$c['basket_quantity'], 'unit' => $c['basket_unit'],
                                   'price_per_unit' => round($p, 6), 'contribution_usd' => round($contrib, 6), 'backfill' => true];
        }
        $ins->execute([$total, json_encode($detail), $d . ' 21:00:00']);
        $written++;
    }
    echo "Backfilled {$written} daily points from market history.\n\n";
}

// ---------- live prices ----------
$umuValue = 0.0;
$breakdown = [];
$errors = [];
echo str_pad('commodity', 16) . str_pad('source', 9) . str_pad('quote', 14) . "USD per basket unit\n";

foreach ($commodities as $c) {
    $slug = $c['slug'];
    try {
        if (!isset(umu_sources()[$slug])) {                       // no market (water): manual price per basket unit
            $per = (float)($c['manual_price_usd'] ?? 0);
            if ($per <= 0) { throw new RuntimeException('no manual price set'); }
            umu_store_price($pdo, $priceCols, (int)$c['id'], $per, $per, 'manual', null, 'manual');
            $provider = 'manual'; $rawTxt = '-';
        } else {
            $q   = umu_latest_quote($slug);
            $per = umu_to_basket_unit($q['price'], $slug, $c['basket_unit']);
            umu_store_price($pdo, $priceCols, (int)$c['id'], $per, $q['price'], umu_sources()[$slug][2], $q['time'], $q['provider']);
            $provider = $q['provider']; $rawTxt = (string)$q['price'];
        }
        $contribution = $per * (float)$c['basket_quantity'];
        $umuValue += $contribution;
        $breakdown[$slug] = ['display_name' => $c['display_name'], 'quantity' => (float)$c['basket_quantity'], 'unit' => $c['basket_unit'],
                             'price_per_unit' => round($per, 6), 'contribution_usd' => round($contribution, 6)];
        echo str_pad($slug, 16) . str_pad($provider, 9) . str_pad($rawTxt, 14) . round($per, 6) . "\n";
    } catch (Throwable $e) {
        $errors[] = "{$slug}: {$e->getMessage()}";
        echo str_pad($slug, 16) . "FAILED, using last stored price\n";
        $last = $pdo->prepare('SELECT price_per_basket_unit FROM commodity_prices WHERE commodity_id = ? ORDER BY fetched_at DESC, id DESC LIMIT 1');
        $last->execute([$c['id']]);
        if (($row = $last->fetch())) {
            $per = (float)$row['price_per_basket_unit'];
            $contribution = $per * (float)$c['basket_quantity'];
            $umuValue += $contribution;
            $breakdown[$slug] = ['display_name' => $c['display_name'], 'quantity' => (float)$c['basket_quantity'], 'unit' => $c['basket_unit'],
                                 'price_per_unit' => round($per, 6), 'contribution_usd' => round($contribution, 6), 'stale' => true];
        }
    }
}

if ($umuValue > 0) {
    $pdo->prepare('INSERT INTO umu_value_history (value_usd, detail_json) VALUES (?, ?)')->execute([$umuValue, json_encode($breakdown)]);
}
echo "\nUMU value: $" . number_format($umuValue, 4) . "\n";
if ($errors) {
    echo "Problems:\n - " . implode("\n - ", $errors) . "\n";
}
