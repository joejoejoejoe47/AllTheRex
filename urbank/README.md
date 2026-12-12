# UMU Basket Tracker — deployment guide

Files in this bundle:

- `schema.sql` — creates the 3 tables and seeds the basket (gold, silver, water, crude oil, soybeans, lumber, corn) with the exact quantities you specified.
- `config.php` — **edit this first.** DB credentials + API key + admin password.
- `functions.php` — shared helpers (API call + unit conversion).
- `fetch_prices.php` — the worker. Pulls live prices and writes a new row to `commodity_prices` and `umu_value_history`. Run this on a schedule.
- `index.php` — the public dashboard at `alltherex.com/urbank/`.
- `admin_water.php` — small password form to update water's manual price (no market exists for potable water, so it can't be pulled from an API).

## 1. Database

1. In phpMyAdmin (linked from your GoDaddy panel), select or create your database.
2. Open the **SQL** tab, paste the contents of `schema.sql`, and run it.
3. Note the exact database name, username, and password GoDaddy assigned — you'll need them in step 3. The host is already `a2nlmysql55plsk.secureserver.net`, port `3306`.

## 2. Prices need no API key

`fetch_prices.php` reads free, keyless quotes: **Yahoo Finance** first, **Stooq** as a backup (front-month futures for gold, silver, crude, corn, soybeans, lumber, and the rest, about 15 minutes delayed). Each price is converted to the basket unit (troy oz to grams, cents to dollars, $/1000 board feet to $/board foot, and so on). Water has no market; set it with `admin_water.php`.

## 3. Configure

Copy `config.sample.php` to `config.php` on the server (it is not in git) and edit it:
```php
define('DB_NAME', '...');
define('DB_USER', '...');
define('DB_PASS', '...');
define('ADMIN_PASSWORD', '...');
```

## 4. Upload

Upload all files to `public_html/urbank/` on your host (FTP or the File Manager in cPanel). That gives you `alltherex.com/urbank/index.php` as the dashboard.

**Security note:** `config.php` holds real credentials. At minimum, set its file permission to 600. Better: move `config.php` one directory above `public_html` (outside the web root) and change the two `require_once __DIR__ . '/config.php'` lines in the other files to point to that path — then it can never be served directly even if PHP execution is misconfigured.

## 5. Schedule the price fetcher

Plesk > the domain > Scheduled Tasks > "Fetch a URL", every 30 or 60 minutes:
```
https://alltherex.com/urbank/fetch_prices.php?key=YOUR_SECRET
```
`YOUR_SECRET` is `CRON_SECRET` from `config.php` (add `define('CRON_SECRET', 'long-random-letters');`) or your `ADMIN_PASSWORD`. Without a valid key the URL answers 403.

## 6. First run

Open the URL once with `&backfill=1` added. It fills the graph with about 3 months of daily history from the same market data, then records the current prices. The page prints each commodity, the source used and the price per basket unit, so you can see exactly what worked. A commodity whose sources both fail keeps its last stored price and is listed under "Problems".

## Notes on the basket math

- Gold and silver are quoted in **troy ounces**; the code divides by 31.1034768 to get price-per-gram, matching your 0.001g / 0.01g basket units.
- Grains, cotton, sugar and coffee are quoted in **cents**; the conversion is built in (`functions.php`), along with bushel-to-tonne weights for baskets measured by weight.
- Crude oil and lumber map directly to barrel and board-foot, matching your basket units — no conversion needed.
- Water has **no exchange-traded price** anywhere; it's stored as a manually-edited value in the same table/schema so it behaves identically everywhere else in the app. Update it via `admin_water.php`, or swap in a real regional utility-rate feed later if you find one.
- Every fetch also writes a snapshot to `umu_value_history` so you get the USD-value time series shown in the chart, without needing to reconstruct it from raw commodity prices later.
