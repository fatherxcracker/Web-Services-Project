<?php
// your private settings; a fresh clone has only config.example.php (README, "Install from a fresh clone")
if (!is_file(__DIR__ . '/config.local.php')) {
    throw new RuntimeException('Database/config.local.php is missing: copy Database/config.example.php to it and fill it in');
}
require_once __DIR__ . '/config.local.php';

// connection to our db
function db_connect(): PDO {
    $dbName = getenv('DB_NAME') ?: DB_NAME;
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . $dbName . ";charset=utf8mb4";

    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
