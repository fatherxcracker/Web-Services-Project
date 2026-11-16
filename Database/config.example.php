<?php
// Copy this file to config.local.php and fill in your own values.
// config.local.php is git-ignored, so real passwords and keys are never committed.
//   copy Database\config.example.php Database\config.local.php      (Windows)
//   cp Database/config.example.php Database/config.local.php          (macOS / Linux)

// --- Database (required) ---------------------------------------------------------------------
// WAMPoon's MariaDB defaults: user root, no password.
// bin/db-reset.php and schema.sql always use the database name cinecritique.
define('DB_HOST', 'localhost');
define('DB_NAME', 'cinecritique');
define('DB_USER', 'root');
define('DB_PASS', '');

// --- TMDB (optional) -------------------------------------------------------------------------
// Free API key: sign up at themoviedb.org, then Settings -> API -> "API Key".
// Empty: the API runs without TMDB and reports it as "not_configured".
// tests/composite_check.php needs some value here (any text works, the fake TMDB ignores it).
define('TMDB_API_KEY', '');

// --- CORS (optional) -------------------------------------------------------------------------
// Browser clients on another origin that may call the API, comma-separated. Never '*'.
// Commented out: only the client/ dashboard on port 5500 is allowed.
// define('CORS_ALLOWED_ORIGINS', 'http://localhost:5500,http://127.0.0.1:5500');

// --- Login tokens (optional) -----------------------------------------------------------------
// How many hours a login token stays valid, from 1 to 720. Commented out: 24.
// define('TOKEN_LIFETIME_HOURS', 24);
