<?php
declare(strict_types=1);

// Try the TMDB client from the command line (no web server needed):
//   php bin/tmdb-check.php 11            -> Star Wars (movie)
//   php bin/tmdb-check.php 1396 series   -> Breaking Bad (series)
// Uses TMDB_API_KEY from Database/config.local.php. Prints the same result the API will use.

use App\External\TmdbClient;
use App\Logging\Logger;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../Database/config.local.php';

$tmdbId = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT) : false;
$type = $argv[2] ?? 'movie';

if ($tmdbId === false) {
    fwrite(STDERR, "Usage: php bin/tmdb-check.php <tmdbId> [movie|series]\n");
    exit(1);
}

$client = TmdbClient::fromConfig(new Logger());
$result = $client->fetchDetails($tmdbId, $type, 'cli-' . bin2hex(random_bytes(4)));

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
exit($result['status'] === 'ok' ? 0 : 2);
