<?php
// php tests/urbank_test.php   (no database needed)
foreach (['DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASS','ADMIN_PASSWORD'] as $c) { define($c, 'x'); }
require __DIR__ . '/../urbank/functions.php';
$pass = $fail = 0;
function ck(string $n, bool $ok): void { global $pass, $fail; echo ($ok ? '  ok   ' : '  FAIL ') . $n . "\n"; $ok ? $pass++ : $fail++; }
function near(float $a, float $b, float $eps = 1e-6): bool { return abs($a - $b) <= $eps * max(1.0, abs($b)); }

ck('gold: $2000/oz -> per gram', near(umu_to_basket_unit(2000, 'gold', 'g'), 2000 / 31.1034768));
ck('silver per gram', near(umu_to_basket_unit(25, 'silver', 'g'), 25 / 31.1034768));
ck('crude per barrel is unchanged', near(umu_to_basket_unit(70, 'crude_oil', 'barrel'), 70));
ck('wti alias works', near(umu_to_basket_unit(70, 'wti', 'bbl'), 70));
ck('corn cents/bu -> dollars/bushel', near(umu_to_basket_unit(450, 'corn', 'bushel'), 4.5));
ck('soybeans cents/bu -> dollars/bushel', near(umu_to_basket_unit(1000, 'soybeans', 'bushel'), 10));
ck('lumber $/1000bf -> per board foot', near(umu_to_basket_unit(600, 'lumber', 'board_foot'), 0.6));
ck('copper $/lb -> per tonne', near(umu_to_basket_unit(4, 'copper', 't'), 4 * 1000000 / 453.59237));
ck('wheat cents/bu -> per tonne', near(umu_to_basket_unit(600, 'wheat', 'tonne'), 6 * 1000000 / 27215.5));
ck('sugar cents/lb -> per lb', near(umu_to_basket_unit(20, 'sugar', 'lb'), 0.2));
ck('impossible conversion is an error', (function () { try { umu_to_basket_unit(1, 'gold', 'barrel'); return false; } catch (Throwable $e) { return true; } })());
ck('unknown commodity is an error', (function () { try { umu_to_basket_unit(1, 'water', 'gallon'); return false; } catch (Throwable $e) { return true; } })());

$yahoo = '{"chart":{"result":[{"meta":{"regularMarketPrice":2650.4,"regularMarketTime":1760000000}}]}}';
ck('yahoo quote parses', umu_parse_yahoo_quote($yahoo) === ['price' => 2650.4, 'time' => 1760000000]);
ck('yahoo garbage => null', umu_parse_yahoo_quote('not json') === null && umu_parse_yahoo_quote('{"chart":{"result":null}}') === null);
$stooq = "Symbol,Date,Time,Close\r\nGC.F,2026-12-11,21:59:55,2650.40\r\n";
ck('stooq quote parses', (umu_parse_stooq_quote($stooq)['price'] ?? 0) === 2650.4);
ck('stooq N/D => null', umu_parse_stooq_quote("Symbol,Date,Time,Close\nGC.F,N/D,N/D,N/D\n") === null);

$GLOBALS['UMU_HTTP'] = fn($u) => str_contains($u, 'yahoo') ? $yahoo : null;
$q = umu_latest_quote('gold');
ck('latest quote uses yahoo first', $q['provider'] === 'yahoo' && $q['price'] === 2650.4);
$GLOBALS['UMU_HTTP'] = fn($u) => str_contains($u, 'stooq') ? $stooq : null;
ck('falls back to stooq when yahoo is down', umu_latest_quote('gold')['provider'] === 'stooq');
$GLOBALS['UMU_HTTP'] = fn($u) => null;
ck('both down => exception', (function () { try { umu_latest_quote('gold'); return false; } catch (Throwable $e) { return true; } })());

$hist = '{"chart":{"result":[{"timestamp":[1759968000,1760054400,1760140800],"indicators":{"quote":[{"close":[2600,null,2650]}]}}]}}';
$GLOBALS['UMU_HTTP'] = fn($u) => $hist;
$h = umu_history('gold');
ck('history keeps real closes, drops nulls', count($h) === 2 && in_array(2650.0, $h, true));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
