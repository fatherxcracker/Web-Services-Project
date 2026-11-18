<?php
declare(strict_types=1);

// Migration check (QA plan INT-07): migrations 002 and 003 run twice on an existing database,
// with no errors and no data lost.
//
//   php tests/migration_check.php
//
// It never touches the cinecritique database. It builds two scratch databases next to it
// (cinecritique_mig_check and cinecritique_mig_fresh) and drops them again at the end:
//   1. the BUILD 1 database, taken from git history (commit 72d98c5: schema.sql + seed.sql), plus one
//      duplicate review, because migration 003 is documented to keep only the oldest of those
//   2. migration 002 twice, migration 003 twice (the second run of each must change nothing)
//   3. what was there before is still there (users, movies, watchlist, reviews, the oldest of duplicates)
//   4. the migrated database has the same tables, columns and indexes as a fresh install of schema.sql
//
// Needs the full git history (not a shallow clone) and a MySQL user that may CREATE and DROP databases
// (the one in Database/config.local.php; root in WAMPoon and MAMP).
// Exit code 0 = all good, 1 = something failed, 2 = the environment is not ready.

$root = dirname(__DIR__);
$opts = getopt('', ['build1:', 'repo:', 'keep', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php tests/migration_check.php [--build1=72d98c5] [--keep]\n";
    exit(0);
}
$rev = (string) ($opts['build1'] ?? '72d98c5');
$repo = (string) ($opts['repo'] ?? $root);
const OLD_DB = 'cinecritique_mig_check';
const FRESH_DB = 'cinecritique_mig_fresh';

$config = $root . '/Database/config.local.php';
if (!is_file($config)) {
    fwrite(STDERR, "Database/config.local.php is missing.\n");
    exit(2);
}
require $config;

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . "\n";
}

// splits on ";" at the end of a statement, ignoring ";" inside quotes and "--" comments (same as bin/db-reset.php)
function splitStatements(string $sql): array
{
    $statements = [];
    $current = '';
    $quote = null;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        if ($quote === null && $char === '-' && ($sql[$i + 1] ?? '') === '-') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $length : $end;
            $current .= "\n";
            continue;
        }
        if ($quote !== null) {
            $current .= $char;
            if ($char === '\\') {
                $current .= $sql[++$i] ?? '';
            } elseif ($char === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
        }
        if ($char === ';') {
            if (trim($current) !== '') {
                $statements[] = trim($current);
            }
            $current = '';
            continue;
        }
        $current .= $char;
    }
    if (trim($current) !== '') {
        $statements[] = trim($current);
    }
    return $statements;
}

// runs a SQL file; returns null when it worked, or the error message
function runSql(PDO $pdo, string $sql): ?string
{
    try {
        foreach (splitStatements($sql) as $statement) {
            $stmt = $pdo->query($statement);
            if ($stmt instanceof PDOStatement) {
                $stmt->fetchAll();      // a SELECT (like the "nothing to do" notes) must be read to the end
                $stmt->closeCursor();
            }
        }
        return null;
    } catch (PDOException $e) {
        return $e->getMessage();
    }
}

// points a schema/seed file at a scratch database instead of cinecritique
function retarget(string $sql, string $db): string
{
    return preg_replace('/^(CREATE DATABASE IF NOT EXISTS|USE)\s+cinecritique\s*;/mi', '$1 ' . $db . ';', $sql);
}

function fromGit(string $repo, string $rev, string $path): ?string
{
    $cmd = sprintf('git -C %s show %s 2>&1', escapeshellarg($repo), escapeshellarg($rev . ':' . $path));
    exec($cmd, $lines, $code);
    return $code === 0 ? implode("\n", $lines) . "\n" : null;
}

function rows(PDO $pdo, string $sql): array
{
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------------------------------
echo "CineCritique migration check (INT-07): Build 1 database -> migration 002 -> migration 003, each run twice\n";

$schema1 = fromGit($repo, $rev, 'Database/schema.sql');
$seed1 = fromGit($repo, $rev, 'Database/seed.sql');
if ($schema1 === null || $seed1 === null) {
    fwrite(STDERR, "\nCould not read the Build 1 files from git (commit {$rev}). This check needs the full git history:\n  git fetch --unshallow\n");
    exit(2);
}
$mig2 = (string) file_get_contents($root . '/Database/migrations/002_build2.sql');
$mig3 = (string) file_get_contents($root . '/Database/migrations/003_build3.sql');

try {
    $server = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDERR, "\nCan't connect to the database server: {$e->getMessage()}\n");
    exit(2);
}

try {
    foreach ([OLD_DB, FRESH_DB] as $db) {
        $server->exec("DROP DATABASE IF EXISTS {$db}");
    }
} catch (PDOException $e) {
    fwrite(STDERR, "\nThe database user in config.local.php may not create scratch databases: {$e->getMessage()}\n");
    exit(2);
}

try {
    // =====================================================================================
    echo "\n== 1. the Build 1 database ==\n";
    // =====================================================================================
    $err = runSql($server, retarget($schema1, OLD_DB)) ?? runSql($server, retarget($seed1, OLD_DB));
    check($err === null, "Build 1 schema.sql + seed.sql (commit {$rev}) loaded into " . OLD_DB . ($err ? ": {$err}" : ''));
    if ($err !== null) {
        throw new RuntimeException('no Build 1 database');
    }
    $db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . OLD_DB . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $has = fn (string $table, string $column) => (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}'"
    )->fetchColumn() === 1;
    check(!$has('watchlist_items', 'status') && !$has('users', 'role'), 'it is a real Build 1 database: no watchlist_items.status, no users.role');

    // Build 1 allowed the same user to review a movie twice: add one, to see what 003 does with it
    $db->exec("INSERT INTO reviews (movie_id, user_id, rating, body) VALUES (1, 1, 2, 'duplicate written in Build 1')");
    $before = [
        'users'     => rows($db, 'SELECT user_id, username, email, level FROM users ORDER BY user_id'),
        'movies'    => rows($db, 'SELECT movie_id, type, title, release_year, runtime_minutes, genre, synopsis FROM movies ORDER BY movie_id'),
        'watchlist' => rows($db, 'SELECT user_id, movie_id FROM watchlist_items ORDER BY user_id, movie_id'),
        'reviews'   => rows($db, 'SELECT review_id, movie_id, user_id, rating, body FROM reviews ORDER BY review_id'),
    ];
    $pairs = [];
    foreach ($before['reviews'] as $r) {            // the oldest (lowest id) review of each user + movie pair must survive
        $pairs[$r['user_id'] . '-' . $r['movie_id']] ??= $r['review_id'];
    }
    printf("         before: %d users, %d movies, %d watchlist entries, %d reviews (%d distinct user+movie pairs)\n",
        count($before['users']), count($before['movies']), count($before['watchlist']), count($before['reviews']), count($pairs));

    // =====================================================================================
    echo "\n== 2. migration 002 (Build 1 -> Build 2), twice ==\n";
    // =====================================================================================
    $err = runSql($db, $mig2);
    check($err === null, 'first run: no error' . ($err ? " ({$err})" : ''));
    check($has('watchlist_items', 'status'), 'watchlist_items.status exists');
    $afterFirst = rows($db, 'SELECT * FROM watchlist_items ORDER BY user_id, movie_id');
    $movies2 = rows($db, 'SELECT movie_id, tmdb_id FROM movies ORDER BY movie_id');
    check(count($afterFirst) === count($before['watchlist']) && array_unique(array_column($afterFirst, 'status')) === ['planned'],
        'every watchlist entry is still there, status "planned"');
    check(count(array_filter(array_column($movies2, 'tmdb_id'))) === count(array_filter($before['movies'], fn ($m) => $m['movie_id'] <= 11)),
        'the seed titles got their TMDB ids');
    $err = runSql($db, $mig2);
    check($err === null, 'second run: no error' . ($err ? " ({$err})" : ''));
    check(rows($db, 'SELECT * FROM watchlist_items ORDER BY user_id, movie_id') === $afterFirst && rows($db, 'SELECT movie_id, tmdb_id FROM movies ORDER BY movie_id') === $movies2,
        'second run changed nothing');

    // =====================================================================================
    echo "\n== 3. migration 003 (Build 2 -> Build 3), twice ==\n";
    // =====================================================================================
    $err = runSql($db, $mig3);
    check($err === null, 'first run: no error' . ($err ? " ({$err})" : ''));
    $snapshot = fn () => md5(json_encode([
        rows($db, 'SELECT * FROM users ORDER BY user_id'), rows($db, 'SELECT * FROM movies ORDER BY movie_id'),
        rows($db, 'SELECT * FROM reviews ORDER BY review_id'), rows($db, 'SELECT * FROM watchlist_items ORDER BY user_id, movie_id'),
    ]));
    $afterFirst = $snapshot();
    $err = runSql($db, $mig3);
    check($err === null, 'second run: no error' . ($err ? " ({$err})" : ''));
    check($snapshot() === $afterFirst, 'second run changed no row in users, movies, reviews or watchlist_items');

    // =====================================================================================
    echo "\n== 4. no data lost ==\n";
    // =====================================================================================
    $users = rows($db, 'SELECT user_id, username, email, level FROM users ORDER BY user_id');
    check(array_slice($users, 0, count($before['users'])) === $before['users'], 'the ' . count($before['users']) . ' Build 1 users are unchanged (id, username, email, level)');
    check(count($users) === count($before['users']) + 1 && ($users[count($users) - 1]['email'] ?? '') === 'admin@example.com', 'plus the admin account');
    check(rows($db, 'SELECT movie_id, type, title, release_year, runtime_minutes, genre, synopsis FROM movies ORDER BY movie_id') === $before['movies'], 'every movie is unchanged');
    check(rows($db, 'SELECT user_id, movie_id FROM watchlist_items ORDER BY user_id, movie_id') === $before['watchlist'], 'every watchlist entry is unchanged');
    $reviews = rows($db, 'SELECT review_id, movie_id, user_id, rating, body FROM reviews ORDER BY review_id');
    $expected = array_values(array_filter($before['reviews'], fn ($r) => $pairs[$r['user_id'] . '-' . $r['movie_id']] === $r['review_id']));
    check($reviews === $expected, 'reviews: ' . count($reviews) . ' of ' . count($before['reviews']) . ' kept, exactly the oldest of each user + movie pair (documented in 003)');
    $hashes = array_column(rows($db, "SELECT password_hash FROM users WHERE email IN ('rita@example.com','pat@example.com','sam@example.com','admin@example.com')"), 'password_hash');
    check(count($hashes) === 4 && count(array_filter($hashes, fn ($h) => str_starts_with($h, '$2y$') && strlen($h) === 60)) === 4, 'the four demo accounts have real bcrypt password hashes');

    // =====================================================================================
    echo "\n== 5. same structure as a fresh install ==\n";
    // =====================================================================================
    $schema = (string) file_get_contents($root . '/Database/schema.sql');
    $err = runSql($server, retarget($schema, FRESH_DB));
    check($err === null, 'Database/schema.sql loaded into ' . FRESH_DB . ($err ? ": {$err}" : ''));
    $describe = function (string $schemaName) use ($server): array {
        $cols = [];
        foreach (rows($server, "SELECT TABLE_NAME t, COLUMN_NAME c, COLUMN_TYPE ty, IS_NULLABLE n, COLUMN_DEFAULT d, EXTRA e FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '{$schemaName}'") as $r) {
            $cols[] = "{$r['t']}.{$r['c']} {$r['ty']} null={$r['n']} default=" . var_export($r['d'], true) . " {$r['e']}";
        }
        $idx = [];
        foreach (rows($server, "SELECT TABLE_NAME t, INDEX_NAME i, NON_UNIQUE u, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '{$schemaName}' GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE") as $r) {
            $idx[] = "{$r['t']} index {$r['i']} unique=" . ($r['u'] ? 'no' : 'yes') . " ({$r['cols']})";
        }
        $tables = array_column(rows($server, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$schemaName}'"), 'TABLE_NAME');
        sort($cols);
        sort($idx);
        sort($tables);
        return ['tables' => $tables, 'columns' => $cols, 'indexes' => $idx];
    };
    $migrated = $describe(OLD_DB);
    $fresh = $describe(FRESH_DB);
    foreach (['tables', 'columns', 'indexes'] as $kind) {
        $missing = array_diff($fresh[$kind], $migrated[$kind]);
        $extra = array_diff($migrated[$kind], $fresh[$kind]);
        check($missing === [] && $extra === [], sprintf('%s: %d, identical to a fresh install', $kind, count($migrated[$kind]))
            . ($missing ? "\n         missing after migration: " . implode('; ', $missing) : '')
            . ($extra ? "\n         only after migration: " . implode('; ', $extra) : ''));
    }
} catch (Throwable $e) {
    $failed++;
    echo "\n  [FAIL] stopped early: {$e->getMessage()}\n";
} finally {
    if (!isset($opts['keep'])) {
        foreach ([OLD_DB, FRESH_DB] as $db) {
            $server->exec("DROP DATABASE IF EXISTS {$db}");
        }
        echo "\n  scratch databases dropped (cinecritique itself was never touched)\n";
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
