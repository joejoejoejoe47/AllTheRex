<?php
// Copy this file to config.php ON THE SERVER and fill in real values. config.php is never committed.

// --- Database (Plesk > Databases) ---
define('DB_HOST', 'a2nlmysql55plsk.secureserver.net');
define('DB_PORT', 3306);
define('DB_NAME', 'urbank');
define('DB_USER', 'your_db_user');
define('DB_PASS', 'your_db_password');

// --- Password for admin_water.php and for fetch_prices.php?key=... ---
define('ADMIN_PASSWORD', 'choose-a-long-password');

// --- Optional separate secret for the scheduled fetch URL (letters and numbers) ---
// define('CRON_SECRET', 'long-random-letters-and-numbers');
