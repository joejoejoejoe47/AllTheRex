<?php
require_once __DIR__ . '/init.php';
function js($v): string { return json_encode($v, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: 'null'; }

$pdo = get_db();

// Latest price per commodity
$commodities = $pdo->query("
    SELECT c.*, cp.price_per_basket_unit, cp.fetched_at
    FROM commodities c
    LEFT JOIN commodity_prices cp ON cp.id = (
        SELECT id FROM commodity_prices
        WHERE commodity_id = c.id
        ORDER BY fetched_at DESC LIMIT 1
    )
    WHERE c.active = 1
    ORDER BY c.sort_order
")->fetchAll();

$umuValue = 0.0;
$rows = [];
$latestFetch = null;
foreach ($commodities as $c) {
    $price = (float) ($c['price_per_basket_unit'] ?? 0);
    $contribution = $price * (float) $c['basket_quantity'];
    $umuValue += $contribution;
    if ($c['fetched_at'] && (!$latestFetch || $c['fetched_at'] > $latestFetch)) {
        $latestFetch = $c['fetched_at'];
    }
    $rows[] = [
        'slug'         => $c['slug'],
        'name'         => $c['display_name'],
        'qty'          => $c['basket_quantity'],
        'unit'         => $c['basket_unit'],
        'price'        => $price,
        'contribution' => $contribution,
    ];
}

// History for the charts: every point from the last 7 days, then one point per day (the last of that day) before that.
$raw = array_reverse($pdo->query("
    SELECT value_usd, computed_at, detail_json FROM umu_value_history
    ORDER BY computed_at DESC LIMIT 6000
")->fetchAll());
// Drop outliers (stray test rows, bad fetches): anything more than 3x above or below the median value of the whole history.
if (count($raw) >= 5) {
    $vals = array_map(fn($h) => (float) $h['value_usd'], $raw);
    sort($vals);
    $median = $vals[intdiv(count($vals), 2)];
    if ($median > 0) {
        $raw = array_values(array_filter($raw, fn($h) => (float) $h['value_usd'] > 0
            && (float) $h['value_usd'] <= $median * 3 && (float) $h['value_usd'] >= $median / 3));
    }
}
$cut = date('Y-m-d H:i:s', time() - 7 * 86400);
$perDay = [];
$history = [];
foreach ($raw as $h) {
    if ($h['computed_at'] >= $cut) {
        $history[] = $h;
    } else {
        $perDay[substr($h['computed_at'], 0, 10)] = $h;     // later rows overwrite earlier ones of the same day
    }
}
$history = array_merge(array_values($perDay), $history);

$chartLabels = array_map(fn($h) => $h['computed_at'], $history);
$chartValues = array_map(fn($h) => (float) $h['value_usd'], $history);
$stackSets = [];
$priceSets = [];
foreach ($rows as $r) {
    $details = array_map(fn($h) => json_decode((string) $h['detail_json'], true), $history);
    $stackSets[] = ['slug' => $r['slug'], 'name' => $r['name'], 'data' => array_map(
        fn($d) => isset($d[$r['slug']]['contribution_usd']) ? (float) $d[$r['slug']]['contribution_usd'] : null, $details)];
    $priceSets[] = ['slug' => $r['slug'], 'name' => $r['name'], 'data' => array_map(
        fn($d) => isset($d[$r['slug']]['price_per_unit']) ? (float) $d[$r['slug']]['price_per_unit'] : null, $details)];
}

$hasData = $umuValue > 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>UMU — Ur Monetary Unit Basket Tracker</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Zilla+Slab:wght@500;600;700&family=Inter:wght@400;500;600&family=IBM+Plex+Mono:wght@400;500;600&display=swap" rel="stylesheet">
<script src="vendor/chart.umd.js?v=4.4.4"></script>
<style>
  :root{
    --bg:#14171A;
    --panel:#1B1F23;
    --panel-line:#2A2F34;
    --ink:#EDE7D9;
    --muted:#8B9199;
    --brass:#C9A227;
    --brass-dim:#8A7325;
    --verdigris:#4E9F8B;
    --rust:#B5533C;
  }
  *{box-sizing:border-box;}
  body{
    margin:0;
    background:var(--bg);
    color:var(--ink);
    font-family:'Inter',sans-serif;
    -webkit-font-smoothing:antialiased;
  }
  .wrap{max-width:920px;margin:0 auto;padding:56px 24px 80px;}
  .eyebrow{
    font-family:'IBM Plex Mono',monospace;
    font-size:12px;
    letter-spacing:.14em;
    text-transform:uppercase;
    color:var(--brass);
    margin-bottom:10px;
  }
  h1{
    font-family:'Zilla Slab',serif;
    font-weight:600;
    font-size:20px;
    margin:0 0 40px;
    color:var(--muted);
    letter-spacing:.01em;
  }
  .hero-value{
    font-family:'Zilla Slab',serif;
    font-weight:700;
    font-size:clamp(48px,9vw,92px);
    line-height:1;
    margin:0;
    letter-spacing:-.01em;
  }
  .hero-sub{
    font-family:'IBM Plex Mono',monospace;
    color:var(--muted);
    font-size:13px;
    margin-top:14px;
  }
  .basket-formula{
    font-family:'IBM Plex Mono',monospace;
    font-size:12.5px;
    color:var(--muted);
    margin-top:6px;
    line-height:1.7;
  }

  /* composition dial — the signature element */
  .dial{
    display:flex;
    width:100%;
    height:14px;
    border-radius:7px;
    overflow:hidden;
    margin:36px 0 10px;
    border:1px solid var(--panel-line);
  }
  .dial-seg{height:100%;transition:filter .15s;}
  .dial-seg:hover{filter:brightness(1.25);}
  .dial-legend{
    display:flex;
    flex-wrap:wrap;
    gap:14px 22px;
    font-family:'IBM Plex Mono',monospace;
    font-size:11.5px;
    color:var(--muted);
    margin-bottom:44px;
  }
  .dial-legend span{display:inline-flex;align-items:center;gap:6px;}
  .swatch{width:9px;height:9px;border-radius:2px;display:inline-block;}

  .panel{
    background:var(--panel);
    border:1px solid var(--panel-line);
    border-radius:10px;
    padding:28px;
    margin-bottom:28px;
  }
  .panel h2{
    font-family:'Zilla Slab',serif;
    font-size:16px;
    font-weight:600;
    margin:0 0 20px;
    color:var(--ink);
  }
  table{width:100%;border-collapse:collapse;}
  th{
    text-align:left;
    font-family:'IBM Plex Mono',monospace;
    font-size:11px;
    letter-spacing:.08em;
    text-transform:uppercase;
    color:var(--muted);
    font-weight:500;
    padding:0 12px 10px 0;
    border-bottom:1px solid var(--panel-line);
  }
  td{
    padding:12px 12px 12px 0;
    border-bottom:1px solid var(--panel-line);
    font-size:14px;
  }
  tr:last-child td{border-bottom:none;}
  td.num, th.num{text-align:right;font-family:'IBM Plex Mono',monospace;}
  .commodity-name{font-weight:500;}
  .commodity-unit{color:var(--muted);font-size:12px;}

  #chart-wrap{height:260px;}
  #chart-wrap2{height:300px;}
  #chart-wrap3{height:320px;}
  .range{display:flex;gap:8px;margin:0 0 14px;}
  .range button{background:var(--panel);color:var(--muted);border:1px solid var(--panel-line);border-radius:999px;padding:6px 14px;font:500 12px 'IBM Plex Mono',monospace;cursor:pointer;}
  .range button.on{color:var(--bg);background:var(--brass);border-color:var(--brass);}

  .note{
    font-size:12.5px;
    color:var(--muted);
    line-height:1.6;
    margin-top:6px;
  }
  .warn{
    background:#2A1F16;
    border:1px solid var(--brass-dim);
    color:var(--brass);
    padding:16px 20px;
    border-radius:8px;
    font-family:'IBM Plex Mono',monospace;
    font-size:13px;
    margin-bottom:28px;
  }
  footer{
    font-family:'IBM Plex Mono',monospace;
    font-size:11.5px;
    color:var(--muted);
    margin-top:40px;
    border-top:1px solid var(--panel-line);
    padding-top:20px;
  }
</style>
</head>
<body>
<div class="wrap">

  <div class="eyebrow">Ur Monetary Unit · Basket Ledger</div>
  <h1>alltherex.com/urbank — a fully-backed commodity basket, priced live</h1>

  <?php if (!$hasData): ?>
    <div class="warn">
      No prices recorded yet. Run <code>fetch_prices.php?key=…&amp;backfill=1</code> once to populate the database, then reload this page.
    </div>
  <?php endif; ?>

  <p class="hero-value">1 UMU = $<?= number_format($umuValue, 4) ?></p>
  <p class="hero-sub">
    <?= $latestFetch ? 'Last priced ' . date('M j, Y g:i A T', strtotime($latestFetch)) : 'Awaiting first price fetch' ?>
  </p>
  <p class="basket-formula">
    <?= implode(' · ', array_map(fn($r) => rtrim(rtrim(number_format((float) $r['qty'], 4), '0'), '.') . ' ' . htmlspecialchars(str_replace('_', ' ', $r['unit'])) . ' ' . htmlspecialchars(strtolower($r['name'])), $rows)) ?>
  </p>

  <?php
    $colors = ['#C9A227','#B8B8B8','#3A3F44','#4E9F8B','#8A6A4A','#9AA5AD','#7A8F3F','#D2B65A','#C77B4A','#B5533C','#6B5B95'];
    $i = 0;
  ?>
  <div class="dial">
    <?php foreach ($rows as $r):
        $pct = $umuValue > 0 ? ($r['contribution'] / $umuValue * 100) : 0;
        $color = $colors[$i % count($colors)]; $i++;
    ?>
      <div class="dial-seg" style="width:<?= max($pct,0.5) ?>%;background:<?= $color ?>" title="<?= htmlspecialchars($r['name']) ?>: <?= number_format($pct,1) ?>%"></div>
    <?php endforeach; ?>
  </div>
  <div class="dial-legend">
    <?php $i = 0; foreach ($rows as $r):
        $pct = $umuValue > 0 ? ($r['contribution'] / $umuValue * 100) : 0;
        $color = $colors[$i % count($colors)]; $i++;
    ?>
      <span><span class="swatch" style="background:<?= $color ?>"></span><?= htmlspecialchars($r['name']) ?> · <?= number_format($pct,1) ?>%</span>
    <?php endforeach; ?>
  </div>

  <div class="panel">
    <h2>Basket composition</h2>
    <table>
      <thead>
        <tr>
          <th>Commodity</th>
          <th class="num">Quantity / UMU</th>
          <th class="num">Price / unit</th>
          <th class="num">Contribution</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="commodity-name"><?= htmlspecialchars($r['name']) ?></td>
          <td class="num"><?= rtrim(rtrim(number_format($r['qty'],3),'0'),'.') ?> <span class="commodity-unit"><?= htmlspecialchars($r['unit']) ?></span></td>
          <td class="num">$<?= number_format($r['price'], 4) ?></td>
          <td class="num">$<?= number_format($r['contribution'], 4) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p class="note">Prices are free, ~15-minute-delayed front-month futures quotes from Yahoo Finance (Stooq as a backup), converted to each basket unit. Water has no market, so its price is set by hand. The value is recalculated every time prices are fetched.</p>
  </div>

  <p class="note" id="chartstatus"><?= count($history) ?> saved points<?= $history ? ' · ' . htmlspecialchars(substr($history[0]['computed_at'], 0, 10)) . ' to ' . htmlspecialchars(substr(end($history)['computed_at'], 0, 10)) : '' ?><?= $history ? ' · latest value $' . number_format((float) end($history)['value_usd'], 4) : '' ?></p>
  <div class="range" id="range" role="group" aria-label="Time range">
    <button data-days="30">1M</button><button data-days="90">3M</button><button data-days="180">6M</button><button data-days="0" class="on">All</button>
  </div>

  <div class="panel">
    <h2>UMU value in USD over time</h2>
    <div id="chart-wrap"><canvas id="umuChart"></canvas></div>
  </div>

  <div class="panel">
    <h2>What each commodity contributes</h2>
    <div id="chart-wrap2"><canvas id="stackChart"></canvas></div>
    <p class="note">Stacked: the height is the UMU value, split by how many dollars of it each commodity accounts for.</p>
  </div>

  <div class="panel">
    <h2>Commodity prices over time</h2>
    <div id="chart-wrap3"><canvas id="priceChart"></canvas></div>
    <p class="note">Each line is that commodity's price, shown as the change since the start of the range (0% = where it began), so gold, oil and corn can be compared on one scale. Hover for the actual price per basket unit.</p>
  </div>

  <footer>
    UMU is a proposed fully-backed commodity currency. Prices shown are derived from futures markets and are illustrative, not an offer or redemption guarantee.
  </footer>
</div>

<script>
window.addEventListener('error', e => { const n = document.getElementById('chartstatus'); if (n) n.textContent += '  ·  chart error: ' + e.message; });
const labels   = <?= js($chartLabels) ?>;
const values   = <?= js($chartValues) ?>;
const stackSets = <?= js($stackSets) ?>;
const priceSets = <?= js($priceSets) ?>.filter(s => new Set(s.data.filter(v => v !== null)).size > 1);   // skip flat, hand-set prices (water)
const palette  = <?= js($colors) ?>;
const axis = { ticks: { color: '#8B9199', maxTicksLimit: 6 }, grid: { color: '#2A2F34' } };
const fmtDay = l => l.slice(0, 10);

function sliceFrom(days) {
  if (!days) return 0;
  const cut = new Date(Date.now() - days * 864e5).toISOString().slice(0, 10);
  const i = labels.findIndex(l => l.slice(0, 10) >= cut);
  return i < 0 ? 0 : i;
}
function indexed(arr, start) {            // % change vs the first real value in the range
  const base = arr.slice(start).find(v => v !== null && v > 0);
  return arr.slice(start).map(v => (v === null || !base) ? null : (v / base - 1) * 100);
}

if (typeof Chart === 'undefined') { document.getElementById('chartstatus').textContent += '  ·  chart library did not load (urbank/vendor/chart.umd.js missing?)'; }
const charts = {};
function build(start) {
  const L = labels.slice(start).map(fmtDay);
  const lineOpts = (extra = {}) => ({
    responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false }, ...extra,
  });
  Object.values(charts).forEach(c => c.destroy());

  charts.umu = new Chart(document.getElementById('umuChart'), {
    type: 'line',
    data: { labels: L, datasets: [{ label: 'UMU (USD)', data: values.slice(start), borderColor: '#C9A227',
      backgroundColor: 'rgba(201,162,39,0.08)', borderWidth: 2, pointRadius: values.length - start < 15 ? 4 : 0, tension: 0.25, fill: true }] },
    options: lineOpts({ plugins: { legend: { display: false }, tooltip: { callbacks: { label: c => '$' + c.parsed.y.toFixed(4) } } },
      scales: { x: axis, y: { ticks: { color: '#8B9199' }, grid: { color: '#2A2F34' } } } }),
  });

  charts.stack = new Chart(document.getElementById('stackChart'), {
    type: 'line',
    data: { labels: L, datasets: stackSets.map((s, i) => ({ label: s.name, data: s.data.slice(start), stack: 'umu', fill: true,
      pointRadius: 0, borderWidth: 1, borderColor: palette[i % palette.length], backgroundColor: palette[i % palette.length] + 'CC',
      tension: 0.2, spanGaps: true })) },
    options: lineOpts({ plugins: { legend: { labels: { color: '#8B9199', boxWidth: 10 } } },
      scales: { x: axis, y: { stacked: true, ticks: { color: '#8B9199' }, grid: { color: '#2A2F34' } } } }),
  });

  charts.price = new Chart(document.getElementById('priceChart'), {
    type: 'line',
    data: { labels: L, datasets: priceSets.map((s, i) => ({ label: s.name, data: indexed(s.data, start), raw: s.data.slice(start),
      pointRadius: 0, borderWidth: 2, borderColor: palette[i % palette.length], backgroundColor: palette[i % palette.length],
      tension: 0.2, spanGaps: true })) },
    options: lineOpts({ plugins: { legend: { labels: { color: '#8B9199', boxWidth: 10 } },
        tooltip: { callbacks: { label: c => c.dataset.label + ': ' + (c.parsed.y >= 0 ? '+' : '') + c.parsed.y.toFixed(1) + '%  ($' + Number(c.dataset.raw[c.dataIndex]).toFixed(4) + ')' } } },
      scales: { x: axis, y: { ticks: { color: '#8B9199', callback: v => v + '%' }, grid: { color: '#2A2F34' } } } }),
  });
}

document.querySelectorAll('#range button').forEach(b => b.addEventListener('click', () => {
  document.querySelectorAll('#range button').forEach(x => x.classList.toggle('on', x === b));
  build(sliceFrom(parseInt(b.dataset.days, 10)));
}));
build(0);
</script>
</body>
</html>