<?php
// Copy this file to config.local.php and fill in your own credentials
// since config.local.php is in our gitignore
define('DB_HOST', 'localhost');
define('DB_NAME', 'cinecritique');
define('DB_USER', 'root');
define('DB_PASS', '');

// TMDB API key (free): sign up at themoviedb.org, then Settings -> API -> "API Key".
// Leave it empty to run without TMDB; the API then reports TMDB as "not_configured".
define('TMDB_API_KEY', '');

// Optional: browser clients on another origin that may call the API (CORS), comma-separated.
// Leave it commented out to allow the client/ dashboard on port 5500 only.
// define('CORS_ALLOWED_ORIGINS', 'http://localhost:5500,http://127.0.0.1:5500');
