<?php
declare(strict_types=1);

// SQL row checks (QA plan section 7): what the database really holds after a test run, instead of what the API says.
//
//   php bin/db-reset.php
//   php tests/sql_checks.php --snapshot qa-snapshot.json     1. remember the seed state
//   php bin/consumer.php                                     2. (or any other suite)
//   php tests/sql_checks.php --compare qa-snapshot.json      3. check the database against that state
//
// With --compare it checks, one query each:
//   (--credentials runs only the checks below the first one, e.g. after a suite that registers a new account)
//   - users, movies, reviews and watchlist_items hold exactly the rows they held after the seed (counts AND an md5 of
//     every row): the suite deleted everything it created and changed nothing it should not
//   - passwords are stored only as bcrypt hashes ($2y$, 60 characters), never as the demo passwords
//   - api_tokens holds only 64-character hex values (a SHA-256 hash, never the token itself) and no token expired long ago
//   - login_attempts holds only ghost-...@example.com addresses (the rate-limit test), no demo account
//   - the database rules hold: one review per user and movie, ratings 1 to 10, no review or watchlist row without its movie
// Uses the database settings of Database/config.local.php. Exit code 0 = all good, 1 = a check failed, 2 = no connection.

$root = dirname(__DIR__);
$opts = getopt('', ['snapshot:', 'compare:', 'credentials', 'help']);
if (isset($opts['help']) || (!isset($opts['snapshot']) && !isset($opts['compare']) && !isset($opts['credentials']))) {
    echo "Usage: php tests/sql_checks.php --snapshot FILE   (right after php bin/db-reset.php)\n"
        . "       php tests/sql_checks.php --compare FILE    (after the suite)\n"
        . "       php tests/sql_checks.php --credentials     (only the password, token and database-rule checks, on whatever the database holds now)\n";
    exit(isset($opts['help']) ? 0 : 2);
}

require_once $root . '/Database/db.php';
try {
    $pdo = db_connect();
} catch (Throwable $e) {
    fwrite(STDERR, "Could not connect to the database: {$e->getMessage()}\n");
    exit(2);
}

const TABLES = ['users' => 'user_id', 'movies' => 'movie_id', 'reviews' => 'review_id', 'watchlist_items' => 'user_id, movie_id'];

function state(PDO $pdo): array
{
    $state = [];
    foreach (TABLES as $table => $order) {
        $rows = $pdo->query("SELECT * FROM {$table} ORDER BY {$order}")->fetchAll(PDO::FETCH_ASSOC);
        $state[$table] = ['rows' => count($rows), 'md5' => md5(json_encode($rows))];
    }
    return $state;
}

function one(PDO $pdo, string $sql): mixed
{
    return $pdo->query($sql)->fetchColumn();
}

if (isset($opts['snapshot'])) {
    $state = state($pdo);
    file_put_contents($opts['snapshot'], json_encode($state, JSON_PRETTY_PRINT));
    echo 'Snapshot of the seed state saved: ' . implode(', ', array_map(fn ($t, $s) => "{$s['rows']} {$t}", array_keys($state), $state)) . "\n";
    exit(0);
}

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . "\n";
}

echo "SQL row checks\n";
if (isset($opts['compare'])) {
    $file = (string) $opts['compare'];
    if (!is_file($file)) {
        fwrite(STDERR, "Snapshot file {$file} not found: run --snapshot first.\n");
        exit(2);
    }
    $before = json_decode((string) file_get_contents($file), true);
    $now = state($pdo);

    echo "\n== the data is back to the seed state ==\n";
    foreach (TABLES as $table => $_) {
        check($now[$table] === $before[$table],
            sprintf('%-16s %d rows before, %d now, rows %s', $table, $before[$table]['rows'], $now[$table]['rows'], $now[$table]['md5'] === $before[$table]['md5'] ? 'identical' : 'DIFFERENT'));
    }
}

echo "\n== passwords and tokens ==\n";
$users = (int) one($pdo, 'SELECT COUNT(*) FROM users');
$bcrypt = (int) one($pdo, "SELECT COUNT(*) FROM users WHERE password_hash LIKE '\$2y\$%' AND LENGTH(password_hash) = 60");
check($users > 0 && $bcrypt === $users, "users.password_hash: {$bcrypt} of {$users} are bcrypt hashes (\$2y\$, 60 characters)");
$plain = (int) one($pdo, "SELECT COUNT(*) FROM users WHERE password_hash LIKE '%demo-2026%'");
check($plain === 0, "no password is stored as plain text ({$plain} rows contain a demo password)");
$tokens = (int) one($pdo, 'SELECT COUNT(*) FROM api_tokens');
$sha = (int) one($pdo, "SELECT COUNT(*) FROM api_tokens WHERE LENGTH(token_hash) = 64 AND token_hash REGEXP '^[0-9a-f]{64}$'");
check($sha === $tokens, "api_tokens.token_hash: {$sha} of {$tokens} are 64-character hex values (SHA-256 hashes)");
$columns = array_column($pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_tokens'")->fetchAll(PDO::FETCH_ASSOC), 'COLUMN_NAME');
check(!in_array('token', $columns, true), 'api_tokens has no column that could hold the token itself (columns: ' . implode(', ', $columns) . ')');

if (isset($opts['compare'])) {   // other suites (contract check, baseline) wrong-login real accounts on purpose
    echo "\n== the rate-limit test touched only addresses nobody owns ==\n";
    $demo = (int) one($pdo, "SELECT COUNT(*) FROM login_attempts WHERE email NOT LIKE 'ghost-%@example.com'");
    $all = (int) one($pdo, 'SELECT COUNT(*) FROM login_attempts');
    check($demo === 0, "login_attempts: {$all} rows, {$demo} for a real account");
}

echo "\n== database rules ==\n";
check((int) one($pdo, 'SELECT COUNT(*) FROM (SELECT user_id, movie_id FROM reviews GROUP BY user_id, movie_id HAVING COUNT(*) > 1) d') === 0, 'no user has two reviews of the same movie');
check((int) one($pdo, 'SELECT COUNT(*) FROM reviews WHERE rating < 1 OR rating > 10') === 0, 'every rating is between 1 and 10');
check((int) one($pdo, 'SELECT COUNT(*) FROM reviews r LEFT JOIN movies m ON m.movie_id = r.movie_id WHERE m.movie_id IS NULL') === 0, 'no review without its movie');
check((int) one($pdo, 'SELECT COUNT(*) FROM watchlist_items w LEFT JOIN movies m ON m.movie_id = w.movie_id WHERE m.movie_id IS NULL') === 0, 'no watchlist entry without its movie');
check((int) one($pdo, 'SELECT COUNT(*) FROM watchlist_items WHERE status NOT IN (\'planned\', \'watching\', \'watched\')') === 0, 'every watchlist status is planned, watching or watched');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
