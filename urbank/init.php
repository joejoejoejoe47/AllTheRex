<?php
// Loads config.php (kept out of git) and the DB helper, or explains what is missing instead of a blank 500.
if (!is_file(__DIR__ . '/config.php')) {
    if (php_sapi_name() !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit("UMU setup: urbank/config.php is missing on the server.\n"
       . "Copy config.sample.php to config.php in the same folder and fill in the database login and passwords.\n");
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'ADMIN_PASSWORD'] as $c) {
    if (!defined($c)) {
        exit("UMU setup: config.php does not define {$c}. Compare it with config.sample.php.\n");
    }
}
