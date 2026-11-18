<?php
declare(strict_types=1);

// Rollback check (issue #80): a write that fails halfway must leave NOTHING half-changed.
//
//   php bin/db-reset.php            (fresh data)
//   composer start                  (the API on http://localhost:8080)
//   php tests/rollback_check.php    (or: --base=http://localhost:8080 --fake-port=8765 --no-evidence)
//
// Three parts. Every part counts the rows of movies, reviews, watchlist_items and users before and after,
// and also compares a fingerprint (an md5 of every row), so a changed value is noticed even when the counts match.
//
//   1. Movie DELETE (INT-04, INT-05). DELETE /v1/movies/{id} removes the watchlist entries, then the reviews,
//      then the movie, in one transaction. A temporary database TRIGGER makes the LAST delete (the movie) fail:
//      the API must answer 500, and the watchlist entries and reviews that were already deleted must be back.
//      Then the trigger is removed and the same request must work (204, all three tables cleaned up).
//   2. Rejected writes (INT-06). 401, 403, 404, 409, 415, 422 and 400 answers leave every table exactly as it was.
//   3. TMDB importer. The importer saves each TMDB page in one transaction. With the FAKE TMDB test double
//      (tests/fake-tmdb/router.php, fixture data, nothing from the real TMDB) it checks: a database failure in the
//      middle of a page leaves nothing of that page (inserts AND updates undone); TMDB failing on page 2 keeps
//      page 1 and nothing of page 2; broken TMDB data changes nothing; running the import again is safe.
//
// The test data is created and removed by this script (tmdb ids 99990001-99990010, a test movie named
// "Rollback check ..."). Needs the database settings of Database/config.local.php, PHP's curl extension and
// `composer install`. Starts its own fake TMDB on --fake-port (default 8765).
// Exit code 0 = all good, 1 = something failed, 2 = the environment is not ready.
// Writes docs/evidence/rollback_check.md (the row counts), or the file given with --evidence=FILE, unless --no-evidence is given.

use App\External\TmdbClient;
use App\External\TmdbImporter;
use App\Logging\Logger;

$opts = getopt('', ['base:', 'fake-port:', 'evidence:', 'no-evidence', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php tests/rollback_check.php [--base=http://localhost:8080] [--fake-port=8765] [--evidence=FILE | --no-evidence]\n";
    exit(0);
}
$base = rtrim($opts['base'] ?? 'http://localhost:8080', '/');
$fakePort = (int) ($opts['fake-port'] ?? 8765);
$root = dirname(__DIR__);

if (!extension_loaded('curl')) {
    fwrite(STDERR, "This check needs PHP's curl extension.\n");
    exit(2);
}
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Run `composer install` first.\n");
    exit(2);
}
require $root . '/vendor/autoload.php';
require $root . '/Database/db.php';

// ---------------------------------------------------------------------------------------
// helpers
// ---------------------------------------------------------------------------------------

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . "\n";
}

// one request to the API; $raw replaces the JSON body (to send broken JSON or another Content-Type)
function call(string $method, string $path, ?array $json = null, ?string $token = null, ?string $raw = null, string $contentType = 'application/json'): array
{
    global $base;
    $h = curl_init($base . $path);
    $headers = ['Accept: application/json'];
    $body = $raw ?? ($json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null);
    if ($body !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
        curl_setopt($h, CURLOPT_POSTFIELDS, $body);
    }
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    $text = (string) curl_exec($h);
    $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    curl_close($h);
    $decoded = json_decode($text, true);
    return ['status' => $status, 'json' => is_array($decoded) ? $decoded : null, 'body' => $text];
}

function login(string $name): string
{
    $res = call('POST', '/v1/auth/login', ['email' => "{$name}@example.com", 'password' => "{$name}-demo-2026"]);
    if ($res['status'] !== 200) {
        fwrite(STDERR, "Could not log in as {$name}@example.com ({$res['status']}). Reset the database first: php bin/db-reset.php\n");
        exit(2);
    }
    return $res['json']['token'];
}

const TABLES = ['movies' => 'movie_id', 'reviews' => 'review_id', 'watchlist_items' => 'user_id, movie_id', 'users' => 'user_id'];

// row counts and a fingerprint of every row of the four data tables
function snapshot(PDO $pdo): array
{
    $counts = [];
    $all = '';
    foreach (TABLES as $table => $order) {
        $rows = $pdo->query("SELECT * FROM {$table} ORDER BY {$order}")->fetchAll(PDO::FETCH_ASSOC);
        $counts[$table] = count($rows);
        $all .= $table . json_encode($rows);
    }
    return ['counts' => $counts, 'hash' => md5($all)];
}

// "12 / 15 / 6 / 5" = movies / reviews / watchlist / users
function line(array $snap): string
{
    return implode(' / ', $snap['counts']);
}

function count_where(PDO $pdo, string $sql, array $params = []): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

// rows for docs/evidence/rollback_check.md
$evidence = [];
function record(string $part, string $what, string $expected, bool $ok, array $before, array $after): void
{
    global $evidence;
    $evidence[] = [$part, $what, $expected, $ok ? 'PASS' : 'FAIL', line($before), line($after)];
}

// ---------------------------------------------------------------------------------------
// start
// ---------------------------------------------------------------------------------------

echo "CineCritique rollback check -> {$base}\n";
echo "(counts below are movies / reviews / watchlist_items / users)\n";

if (@file_get_contents($base . '/v1/movies?limit=1') === false) {
    fwrite(STDERR, "\nThe API is not running at {$base}. Start it with: composer start\n");
    exit(2);
}
try {
    $pdo = db_connect();
} catch (Throwable $e) {
    fwrite(STDERR, "\nCould not connect to the database: {$e->getMessage()}\n");
    exit(2);
}

$admin = login('admin');
$rita = login('rita');
$pat = login('pat');
$sam = login('sam');
$patId = 2;
$samId = 3;

$testMovieId = null;
$triggers = ['cc_rollback_movie_delete', 'cc_rollback_import_insert'];
$fake = null;

function cleanup(PDO $pdo): void
{
    global $testMovieId, $triggers;
    foreach ($triggers as $t) {
        $pdo->exec("DROP TRIGGER IF EXISTS {$t}");
    }
    if ($testMovieId !== null) {
        $pdo->prepare('DELETE FROM watchlist_items WHERE movie_id = ?')->execute([$testMovieId]);
        $pdo->prepare('DELETE FROM reviews WHERE movie_id = ?')->execute([$testMovieId]);
        $pdo->prepare('DELETE FROM movies WHERE movie_id = ?')->execute([$testMovieId]);
    }
    removeFixtureTitles($pdo);
}

function removeFixtureTitles(PDO $pdo): void
{
    $pdo->exec("DELETE FROM movies WHERE tmdb_id BETWEEN 99990001 AND 99990010 AND title LIKE 'Fixture %'");
}

try {
    // =====================================================================================
    echo "\n== 1. movie DELETE fails halfway (INT-04, INT-05) ==\n";
    // =====================================================================================
    $pdo->prepare("INSERT INTO movies (type, title, release_year) VALUES ('movie', 'Rollback check movie', 2024)")->execute();
    $testMovieId = (int) $pdo->lastInsertId();
    $insReview = $pdo->prepare('INSERT INTO reviews (movie_id, user_id, rating, body) VALUES (?, ?, 7, ?)');
    $insReview->execute([$testMovieId, $patId, 'rollback check']);
    $insReview->execute([$testMovieId, $samId, 'rollback check']);
    $insWatch = $pdo->prepare("INSERT INTO watchlist_items (user_id, movie_id, status) VALUES (?, ?, 'planned')");
    $insWatch->execute([$patId, $testMovieId]);
    $insWatch->execute([$samId, $testMovieId]);

    $mine = fn () => [
        'movie'     => count_where($pdo, 'SELECT COUNT(*) FROM movies WHERE movie_id = ?', [$testMovieId]),
        'reviews'   => count_where($pdo, 'SELECT COUNT(*) FROM reviews WHERE movie_id = ?', [$testMovieId]),
        'watchlist' => count_where($pdo, 'SELECT COUNT(*) FROM watchlist_items WHERE movie_id = ?', [$testMovieId]),
    ];
    check($mine() === ['movie' => 1, 'reviews' => 2, 'watchlist' => 2], 'test movie #' . $testMovieId . ' has 1 movie row, 2 reviews, 2 watchlist entries');

    $before = snapshot($pdo);

    // the database refuses to delete THIS movie: the two deletes before it (watchlist, reviews) have already run
    $pdo->exec('DROP TRIGGER IF EXISTS cc_rollback_movie_delete');
    $pdo->exec(
        "CREATE TRIGGER cc_rollback_movie_delete BEFORE DELETE ON movies FOR EACH ROW
         BEGIN
             IF OLD.movie_id = {$testMovieId} THEN
                 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure (tests/rollback_check.php)';
             END IF;
         END"
    );

    $res = call('DELETE', "/v1/movies/{$testMovieId}", null, $admin);
    $after = snapshot($pdo);
    $ok = $res['status'] === 500 && ($res['json']['error']['code'] ?? '') === 'INTERNAL_ERROR';
    check($ok, "DELETE with a forced failure on the last step -> {$res['status']} " . ($res['json']['error']['code'] ?? '?'));
    check(!str_contains($res['body'], 'forced failure') && !str_contains($res['body'], 'SQLSTATE'), 'the 500 body shows no database message');
    check($mine() === ['movie' => 1, 'reviews' => 2, 'watchlist' => 2], 'rolled back: the movie, its 2 reviews and its 2 watchlist entries are all still there');
    check($after === $before, 'every table identical before and after (' . line($before) . ' -> ' . line($after) . ')');
    record('1. movie DELETE', 'forced failure on the last delete (the movie row)', '500, nothing changed', $ok && $after === $before, $before, $after);

    $pdo->exec('DROP TRIGGER IF EXISTS cc_rollback_movie_delete');
    $res = call('DELETE', "/v1/movies/{$testMovieId}", null, $admin);
    $afterDelete = snapshot($pdo);
    check($res['status'] === 204, "the same DELETE without the failure -> {$res['status']}");
    check($mine() === ['movie' => 0, 'reviews' => 0, 'watchlist' => 0], 'all three tables cleaned up (INT-04)');
    $exact = $afterDelete['counts']['movies'] === $before['counts']['movies'] - 1
        && $afterDelete['counts']['reviews'] === $before['counts']['reviews'] - 2
        && $afterDelete['counts']['watchlist_items'] === $before['counts']['watchlist_items'] - 2
        && $afterDelete['counts']['users'] === $before['counts']['users'];
    check($exact, 'exactly 1 movie, 2 reviews and 2 watchlist entries gone, nothing else (' . line($before) . ' -> ' . line($afterDelete) . ')');
    record('1. movie DELETE', 'the same DELETE with no failure', '204, only that movie\'s rows gone', $res['status'] === 204 && $exact, $before, $afterDelete);

    $res = call('DELETE', "/v1/movies/{$testMovieId}", null, $admin);
    $afterRepeat = snapshot($pdo);
    check($res['status'] === 404 && $afterRepeat === $afterDelete, "repeating the DELETE -> {$res['status']}, nothing changes (safe to repeat)");
    record('1. movie DELETE', 'repeat the DELETE', '404, nothing changed', $res['status'] === 404 && $afterRepeat === $afterDelete, $afterDelete, $afterRepeat);
    $testMovieId = null;

    // =====================================================================================
    echo "\n== 2. rejected writes change nothing (INT-06) ==\n";
    // =====================================================================================
    $pdo->prepare("INSERT INTO movies (type, title, release_year) VALUES ('movie', 'Rollback check movie 2', 2024)")->execute();
    $testMovieId = (int) $pdo->lastInsertId();
    $mid = $testMovieId;
    $r = call('POST', "/v1/movies/{$mid}/reviews", ['rating' => 6, 'body' => 'rollback check'], $pat);
    $patReview = $r['json']['id'] ?? 0;
    check($r['status'] === 201 && $patReview > 0, 'setup: pat reviews the test movie (201)');
    $r = call('POST', '/v1/me/watchlist', ['movieId' => $mid, 'status' => 'planned'], $pat);
    check($r['status'] === 201, 'setup: pat adds the test movie to the watchlist (201)');

    $good = ['title' => 'Should not exist', 'type' => 'movie', 'releaseYear' => 2024];
    // [what, method, path, json, token, raw body, content type, expected status]
    $cases = [
        ['create a movie with invalid fields',            'POST',   '/v1/movies', ['title' => '', 'type' => 'cartoon'], $rita, null, 'application/json', 422],
        ['create a movie, no token',                      'POST',   '/v1/movies', $good, null, null, 'application/json', 401],
        ['create a movie as a level-1 user',              'POST',   '/v1/movies', $good, $pat, null, 'application/json', 403],
        ['create a movie with broken JSON',               'POST',   '/v1/movies', null, $rita, '{"title": "Broken', 'application/json', 400],
        ['create a movie with a text/plain body',         'POST',   '/v1/movies', null, $rita, 'title=Nope', 'text/plain', 415],
        ['update a movie as a level-1 user',              'PUT',    "/v1/movies/{$mid}", $good, $pat, null, 'application/json', 403],
        ['update an unknown movie',                       'PUT',    '/v1/movies/99999', $good, $rita, null, 'application/json', 404],
        ['delete a movie as the curator',                 'DELETE', "/v1/movies/{$mid}", null, $rita, null, 'application/json', 403],
        ['delete a movie, no token',                      'DELETE', "/v1/movies/{$mid}", null, null, null, 'application/json', 401],
        ['delete an unknown movie as admin',              'DELETE', '/v1/movies/99999', null, $admin, null, 'application/json', 404],
        ['register with an existing email',               'POST',   '/v1/auth/register', ['username' => 'someone_new', 'email' => 'pat@example.com', 'password' => 'long-enough-pw'], null, null, 'application/json', 409],
        ['register with invalid fields',                  'POST',   '/v1/auth/register', ['username' => '', 'email' => 'not-an-email', 'password' => 'x'], null, null, 'application/json', 422],
        ['second review of the same movie',               'POST',   "/v1/movies/{$mid}/reviews", ['rating' => 9, 'body' => 'again'], $pat, null, 'application/json', 409],
        ['review with rating 11',                         'POST',   "/v1/movies/{$mid}/reviews", ['rating' => 11, 'body' => 'too high'], $sam, null, 'application/json', 422],
        ['review of an unknown movie',                    'POST',   '/v1/movies/99999/reviews', ['rating' => 5, 'body' => 'ghost'], $sam, null, 'application/json', 404],
        ["edit another user's review",                    'PUT',    "/v1/reviews/{$patReview}", ['rating' => 1, 'body' => 'hijacked'], $sam, null, 'application/json', 403],
        ["delete another user's review",                  'DELETE', "/v1/reviews/{$patReview}", null, $sam, null, 'application/json', 403],
        ['add a movie that is already on the watchlist',  'POST',   '/v1/me/watchlist', ['movieId' => $mid, 'status' => 'watched'], $pat, null, 'application/json', 409],
        ["add to another user's watchlist",               'POST',   "/v1/users/{$patId}/watchlist", ['movieId' => 1, 'status' => 'planned'], $sam, null, 'application/json', 403],
        ['add an unknown movie to the watchlist',         'POST',   '/v1/me/watchlist', ['movieId' => 99999, 'status' => 'planned'], $sam, null, 'application/json', 422],
    ];

    foreach ($cases as [$what, $method, $path, $json, $token, $raw, $type, $want]) {
        $b = snapshot($pdo);
        $res = call($method, $path, $json, $token, $raw, $type);
        $a = snapshot($pdo);
        $ok = $res['status'] === $want && $a === $b;
        check($ok, sprintf('%-48s -> %d (expected %d), tables %s', $what, $res['status'], $want, $a === $b ? 'unchanged' : 'CHANGED'));
        record('2. rejected write', $what, "{$want}, nothing changed", $ok, $b, $a);
    }

    // =====================================================================================
    echo "\n== 3. TMDB importer: one transaction per page ==\n";
    // =====================================================================================
    removeFixtureTitles($pdo);   // in case an earlier run was interrupted

    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $fake = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$fakePort}", '-t', $root . '/tests/fake-tmdb', $root . '/tests/fake-tmdb/router.php'],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes
    );
    $up = false;
    for ($i = 0; $i < 50 && is_resource($fake); $i++) {
        $s = @fsockopen('127.0.0.1', $fakePort, $errno, $errstr, 0.1);
        if ($s) {
            fclose($s);
            $up = true;
            break;
        }
        usleep(100_000);
    }
    if (!$up) {
        fwrite(STDERR, "Could not start the fake TMDB on port {$fakePort} (is the port in use? try --fake-port=...)\n");
        exit(2);
    }

    $logger = new Logger(sys_get_temp_dir() . '/cc_rollback_check.log');
    // runs the importer against one mode of the fake TMDB; returns [counts or null, the exception or null]
    $runImport = function (string $mode, int $pages) use ($pdo, $logger, $fakePort): array {
        $client = new TmdbClient('test-key', $logger, "http://127.0.0.1:{$fakePort}/{$mode}");
        $importer = new TmdbImporter($pdo, $client, 'rollback-check');
        try {
            return [$importer->importList('movie', 'popular', $pages, fn (string $l) => null), null];
        } catch (Throwable $e) {
            return [null, $e];
        }
    };
    $fixtureRows = fn () => count_where($pdo, "SELECT COUNT(*) FROM movies WHERE tmdb_id BETWEEN 99990001 AND 99990010 AND title LIKE 'Fixture %'");
    $titleNow = fn (int $tmdbId) => $pdo->query("SELECT title FROM movies WHERE tmdb_id = {$tmdbId}")->fetchColumn();

    // 3a. the database fails on the 4th title of page 1. Before it: a new title, an UPDATE of a title we already
    //     had (fills its empty synopsis and poster), and another new title. All of that must be undone.
    echo "-- 3a. database failure in the middle of a page\n";
    $pdo->exec("INSERT INTO movies (tmdb_id, type, title) VALUES (99990002, 'movie', 'Fixture existing title')");
    $pdo->exec('DROP TRIGGER IF EXISTS cc_rollback_import_insert');
    $pdo->exec(
        "CREATE TRIGGER cc_rollback_import_insert BEFORE INSERT ON movies FOR EACH ROW
         BEGIN
             IF NEW.tmdb_id = 99990004 THEN
                 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced failure (tests/rollback_check.php)';
             END IF;
         END"
    );
    $before = snapshot($pdo);
    [$counts, $err] = $runImport('import', 1);
    $after = snapshot($pdo);
    $ok = $err instanceof PDOException && $counts === null;
    check($ok, 'import stops with a database error: ' . ($err ? get_class($err) : 'no error'));
    check($after === $before, 'every table identical before and after (' . line($before) . ' -> ' . line($after) . ')');
    $untouched = $pdo->query('SELECT synopsis, poster_url FROM movies WHERE tmdb_id = 99990002')->fetch(PDO::FETCH_ASSOC);
    check($untouched === ['synopsis' => null, 'poster_url' => null], 'the title we already had was NOT filled in (its UPDATE was undone)');
    check($fixtureRows() === 1, 'the titles inserted before the failure are gone (1 fixture row left: the one we put there)');
    record('3. importer', 'database fails on the 4th title of page 1 (after 2 inserts and 1 update)', 'error, nothing changed', $ok && $after === $before, $before, $after);
    $pdo->exec('DROP TRIGGER IF EXISTS cc_rollback_import_insert');

    // 3b. the same import without the failure, then again (safe to retry)
    echo "-- 3b. the same import without the failure, then once more\n";
    $before = snapshot($pdo);
    [$counts, $err] = $runImport('import', 2);
    $afterFirst = snapshot($pdo);
    $ok = $err === null && $counts === ['inserted' => 9, 'updated' => 1, 'unchanged' => 0, 'failed' => 0] && $fixtureRows() === 10;
    check($ok, 'import of 2 pages: ' . json_encode($counts) . ", {$fixtureRows()} fixture rows");
    record('3. importer', 'the same import, no failure (10 titles, 1 already there)', '9 new, 1 updated', $ok, $before, $afterFirst);
    [$counts, $err] = $runImport('import', 2);
    $afterSecond = snapshot($pdo);
    $ok = $err === null && $counts === ['inserted' => 0, 'updated' => 0, 'unchanged' => 10, 'failed' => 0] && $afterSecond === $afterFirst;
    check($ok, 'the same import again: ' . json_encode($counts) . ', nothing changed (safe to retry)');
    record('3. importer', 'run the import again', '10 unchanged, nothing changed', $ok, $afterFirst, $afterSecond);

    // 3c. TMDB fails on page 2: page 1 stays (it was committed), nothing of page 2; running again finishes the job
    echo "-- 3c. TMDB fails on page 2\n";
    removeFixtureTitles($pdo);
    $before = snapshot($pdo);
    [$counts, $err] = $runImport('importpage2fail', 2);
    $after = snapshot($pdo);
    $page1 = count_where($pdo, 'SELECT COUNT(*) FROM movies WHERE tmdb_id BETWEEN 99990001 AND 99990005');
    $page2 = count_where($pdo, 'SELECT COUNT(*) FROM movies WHERE tmdb_id BETWEEN 99990006 AND 99990010');
    $ok = $err === null && ($counts['failed'] ?? 0) === 1 && $page1 === 5 && $page2 === 0;
    check($ok, "TMDB answers 500 on page 2: page 1 saved ({$page1} of 5 titles), page 2 nothing ({$page2} titles), failed=" . ($counts['failed'] ?? '?'));
    check($after['counts']['movies'] === $before['counts']['movies'] + 5, 'exactly 5 new rows (' . line($before) . ' -> ' . line($after) . ')');
    record('3. importer', 'TMDB answers 500 on page 2', 'page 1 saved (5 new), page 2 nothing', $ok, $before, $after);
    [$counts, $err] = $runImport('import', 2);
    $afterRetry = snapshot($pdo);
    $ok = $err === null && $counts === ['inserted' => 5, 'updated' => 0, 'unchanged' => 5, 'failed' => 0] && $fixtureRows() === 10;
    check($ok, 'run again when TMDB works: ' . json_encode($counts) . ' (page 1 not duplicated, page 2 added)');
    record('3. importer', 'run the import again after the failure', '5 new, 5 unchanged', $ok, $after, $afterRetry);

    // 3d. TMDB sends broken data: nothing at all is written
    echo "-- 3d. TMDB sends broken data\n";
    removeFixtureTitles($pdo);
    $before = snapshot($pdo);
    [$counts, $err] = $runImport('importbroken', 2);
    $after = snapshot($pdo);
    $ok = $err === null && ($counts['failed'] ?? 0) === 1 && ($counts['inserted'] ?? -1) === 0 && $after === $before;
    check($ok, 'broken list data: ' . json_encode($counts) . ', nothing changed');
    record('3. importer', 'TMDB sends broken JSON for the list', 'nothing changed', $ok, $before, $after);
} finally {
    if ($fake !== null && is_resource($fake)) {
        proc_terminate($fake);
        proc_close($fake);
    }
    cleanup($pdo);
}

// the test left nothing behind
$left = count_where($pdo, "SELECT COUNT(*) FROM movies WHERE title LIKE 'Rollback check%' OR (tmdb_id BETWEEN 99990001 AND 99990010)");
$triggersLeft = count_where($pdo, "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'cc_rollback_%'");
echo "\n== cleanup ==\n";
check($left === 0 && $triggersLeft === 0, "test data and temporary triggers removed ({$left} rows, {$triggersLeft} triggers left)");

// ---------------------------------------------------------------------------------------
// evidence
// ---------------------------------------------------------------------------------------

if (!isset($opts['no-evidence'])) {
    $md = "# Rollback evidence (issue #80)\n\n"
        . "Written by `php tests/rollback_check.php`. Counts are **movies / reviews / watchlist_items / users** before and after each step. "
        . "The check also compares a fingerprint (md5) of every row of those four tables, so a changed value would show even when the counts match. "
        . "The importer scenarios use a FAKE TMDB (`tests/fake-tmdb/router.php`, fixture data). The forced failures are temporary database triggers that the script removes again.\n\n"
        . "| Part | Step | Expected | Result | Before | After |\n|---|---|---|---|---|---|\n";
    foreach ($evidence as $row) {
        $md .= '| ' . implode(' | ', array_map(fn ($c) => str_replace('|', '/', (string) $c), $row)) . " |\n";
    }
    $md .= "\nResult: **{$passed} checks passed, {$failed} failed.**\n";
    $target = (string) ($opts['evidence'] ?? $root . '/docs/evidence/rollback_check.md');
    file_put_contents($target, $md);
    echo "\nEvidence written to " . ($opts['evidence'] ?? 'docs/evidence/rollback_check.md') . "\n";
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
