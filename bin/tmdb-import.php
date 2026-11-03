<?php
declare(strict_types=1);

// Import popular (or top rated) movies and series from TMDB into the movies table.
//
//   php bin/tmdb-import.php                      5 pages of popular movies + 5 of popular series (~200 titles)
//   php bin/tmdb-import.php --pages=10           10 pages of each (~400 titles)
//   php bin/tmdb-import.php --type=movie         movies only (or --type=series)
//   php bin/tmdb-import.php --list=top_rated     top rated instead of popular
//   php bin/tmdb-import.php --refresh            fill in runtimes, posters etc. for titles that already have a tmdb_id
//                                                (one TMDB request per title: run it after an import)
//
// Safe to run again: titles already in the database are matched on (tmdb_id, type) and never
// duplicated or overwritten; only their empty fields are filled in.
// Needs TMDB_API_KEY in Database/config.local.php. Re-importing seed.sql removes imported titles.

use App\External\TmdbClient;
use App\External\TmdbImporter;
use App\Logging\Logger;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../Database/db.php';

const MAX_PAGES = 25; // 25 pages x 20 = 500 titles per type

$opts = getopt('', ['pages:', 'type:', 'list:', 'refresh', 'help']);

if (isset($opts['help'])) {
    echo "Usage: php bin/tmdb-import.php [--pages=1-" . MAX_PAGES . "] [--type=both|movie|series] [--list=popular|top_rated] [--refresh]\n";
    exit(0);
}

// validate the options before touching TMDB or the database
$errors = [];

$pages = filter_var($opts['pages'] ?? '5', FILTER_VALIDATE_INT);
if ($pages === false || $pages < 1 || $pages > MAX_PAGES) {
    $errors[] = '--pages must be a whole number from 1 to ' . MAX_PAGES;
}

$typeOpt = $opts['type'] ?? 'both';
$types = match ($typeOpt) {
    'both'   => ['movie', 'series'],
    'movie'  => ['movie'],
    'series' => ['series'],
    default  => null,
};
if ($types === null) {
    $errors[] = '--type must be both, movie or series';
}

$list = $opts['list'] ?? 'popular';
if (!in_array($list, ['popular', 'top_rated'], true)) {
    $errors[] = '--list must be popular or top_rated';
}

if ($errors) {
    fwrite(STDERR, implode("\n", $errors) . "\nRun with --help for usage.\n");
    exit(1);
}

$requestId = 'import-' . bin2hex(random_bytes(4));
$logger = new Logger();

try {
    $db = db_connect();
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to the database. Is MariaDB running in WAMPoon? ({$e->getMessage()})\n");
    exit(1);
}

$importer = new TmdbImporter($db, TmdbClient::fromConfig($logger), $requestId);
$out = fn (string $line) => print($line . "\n");

$logger->info($requestId, "TMDB import started (" . ($opts === [] ? 'defaults' : json_encode($opts)) . ')');

$total = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0];
$runs = isset($opts['refresh'])
    ? [fn () => $importer->refreshExisting($out)]
    : array_map(fn (string $t) => fn () => $importer->importList($t, $list, $pages, $out), $types);

foreach ($runs as $run) {
    foreach ($run() as $key => $n) {
        $total[$key] += $n;
    }
}

$summary = sprintf(
    'Done: %d new, %d updated, %d unchanged, %d failed step(s)',
    $total['inserted'], $total['updated'], $total['unchanged'], $total['failed']
);
echo $summary . "\n";
$logger->info($requestId, 'TMDB import finished: ' . $summary);

$changed = $total['inserted'] + $total['updated'];

if ($changed === 0 && $total['failed'] === 0) {
    echo isset($opts['refresh']) ? "Nothing left to fill in.\n" : "Everything was already imported.\n";
    exit(0);
}
if ($changed === 0) {
    echo (isset($opts['refresh']) ? 'Nothing could be filled in' : 'Nothing was imported')
        . ". Check TMDB_API_KEY and logs/app.log (search for {$requestId}).\n";
    exit(2);
}
exit(0);
