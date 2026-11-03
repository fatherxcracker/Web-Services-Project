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
