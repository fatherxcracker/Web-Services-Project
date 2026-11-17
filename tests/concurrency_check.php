<?php
declare(strict_types=1);

// Concurrency check (issue #79): two identical requests at the same moment must give ONE 201 and the
// rest 409, never a 500, and exactly one row in the database.
//
//   php bin/db-reset.php                                   (fresh data)
//   PHP_CLI_SERVER_WORKERS=8 php -S localhost:8080 -t public   (macOS / Linux: a server that handles requests in parallel)
//   php tests/concurrency_check.php                        (or: --base=http://localhost:8080 --requests=20 --rounds=10)
//
// Why a special server: "composer start" runs PHP's development server with ONE worker, so requests are handled
// one after the other and the second request always meets the normal "already exists" check. With
// PHP_CLI_SERVER_WORKERS=8 (not available on Windows) or with Apache (WAMPoon) the requests really overlap,
// both pass that check, and only the database's UNIQUE key stops the second one.
//
// For three routes it sends N identical requests at once (curl_multi), over several rounds:
//   POST /v1/auth/register        UNIQUE (email), UNIQUE (username)
//   POST /v1/movies/{id}/reviews  UNIQUE (user_id, movie_id)
//   POST /v1/me/watchlist         PRIMARY KEY (user_id, movie_id)
// and checks: exactly one 201, all others 409 CONFLICT, no 5xx, and exactly one row (counted in the database,
// with the settings of Database/config.local.php). Test rows are deleted again.
// Exit code 0 = all good, 1 = something failed, 2 = the API is not running.

if (!extension_loaded('curl')) {
    fwrite(STDERR, "This check needs PHP's curl extension (it sends the requests in parallel).\n");
    exit(2);
}

$opts = getopt('', ['base:', 'requests:', 'rounds:', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php tests/concurrency_check.php [--base=http://localhost:8080] [--requests=8] [--rounds=5]\n";
    exit(0);
}
$base = rtrim($opts['base'] ?? 'http://localhost:8080', '/');
$n = max(2, min(30, (int) ($opts['requests'] ?? 20)));
$rounds = max(1, min(30, (int) ($opts['rounds'] ?? 10)));

// ---------------------------------------------------------------------------------------
// helpers
// ---------------------------------------------------------------------------------------

function call(string $method, string $path, ?array $json = null, ?string $token = null): array
{
    return parallel([[$method, $path, $json, $token]])[0];
}

// sends every request at the same moment; returns [['status' => int, 'json' => ?array], ...] in the same order
function parallel(array $requests): array
{
    global $base;
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $i => [$method, $path, $json, $token]) {
        $h = curl_init($base . $path);
        $headers = ['Accept: application/json'];
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($h, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
        }
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($h, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_FORBID_REUSE   => true,   // a new connection for each request, so they really start together
            CURLOPT_FRESH_CONNECT  => true,
        ]);
        curl_multi_add_handle($multi, $h);
        $handles[$i] = $h;
    }

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) {
            curl_multi_select($multi, 0.05);
        }
    } while ($running && $status === CURLM_OK);

    $out = [];
    foreach ($handles as $i => $h) {
        $body = (string) curl_multi_getcontent($h);
        $decoded = json_decode($body, true);
        $out[$i] = ['status' => (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'json' => is_array($decoded) ? $decoded : null, 'body' => $body];
        curl_multi_remove_handle($multi, $h);
        curl_close($h);
    }
    curl_multi_close($multi);
    return $out;
}

function login(string $email, string $password): string
{
    $res = call('POST', '/v1/auth/login', ['email' => $email, 'password' => $password]);
    if ($res['status'] !== 200) {
        fwrite(STDERR, "Could not log in as {$email} ({$res['status']}). Reset the database first: php bin/db-reset.php\n");
        exit(2);
    }
    return $res['json']['token'];
}

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . "\n";
}

// the status codes of a batch, e.g. "201 x1, 409 x7"
function summary(array $results): string
{
    $counts = array_count_values(array_column($results, 'status'));
    ksort($counts);
    return implode(', ', array_map(fn($s, $c) => "{$s} x{$c}", array_keys($counts), $counts));
}

// one batch must be: exactly one 201, every other answer 409 CONFLICT, nothing 5xx
function expectOneWinner(array $results, string $what): bool
{
    $counts = array_count_values(array_column($results, 'status'));
    $codes = array_unique(array_map(fn($r) => $r['status'] === 409 ? ($r['json']['error']['code'] ?? '?') : 'ok', $results));
    $ok = ($counts[201] ?? 0) === 1 && ($counts[409] ?? 0) === count($results) - 1 && array_diff($codes, ['ok', 'CONFLICT']) === [];
    check($ok, $what . ': ' . summary($results));
    return $ok;
}

// ---------------------------------------------------------------------------------------
// start
// ---------------------------------------------------------------------------------------

echo "CineCritique concurrency check -> {$base} ({$n} identical requests at once, {$rounds} rounds)\n";

$ping = @file_get_contents($base . '/v1/movies?limit=1');
if ($ping === false) {
    fwrite(STDERR, "\nThe API is not running at {$base}.\nStart it with: PHP_CLI_SERVER_WORKERS=8 php -S localhost:8080 -t public\n");
    exit(2);
}

// the database, to count rows (same settings as the API)
$pdo = null;
try {
    require_once __DIR__ . '/../Database/db.php';
    $pdo = db_connect();
} catch (Throwable $e) {
    echo "  (no database connection: rows are counted through the API instead: {$e->getMessage()})\n";
}
function count_rows(?PDO $pdo, string $sql, array $params): ?int
{
    if ($pdo === null) {
        return null;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

$rita = login('rita@example.com', 'rita-demo-2026');
$admin = login('admin@example.com', 'admin-demo-2026');
$movies = [];
$userIds = [];
$fiveHundreds = 0;

try {
    for ($round = 1; $round <= $rounds; $round++) {
        echo "\n== round {$round} of {$rounds} ==\n";
        $tag = bin2hex(random_bytes(4));

        // 1. register: the same email AND username, N times
        $account = ['username' => "race_{$tag}", 'email' => "race_{$tag}@example.com", 'password' => 'long-enough-pw'];
        $res = parallel(array_fill(0, $n, ['POST', '/v1/auth/register', $account, null]));
        expectOneWinner($res, 'register');
        $fiveHundreds += count(array_filter($res, fn($r) => $r['status'] >= 500));
        $rows = count_rows($pdo, 'SELECT COUNT(*) FROM users WHERE email = ?', [$account['email']]);
        if ($rows !== null) {
            check($rows === 1, "register: {$rows} row in users for {$account['email']}");
            $userIds[] = (int) count_rows($pdo, 'SELECT user_id FROM users WHERE email = ?', [$account['email']]);
        }
        $token = login($account['email'], $account['password']);   // the winning account works

        // 2. review: the same user reviews the same movie, N times
        $movie = call('POST', '/v1/movies', ['title' => "Race {$tag}", 'type' => 'movie', 'releaseYear' => 2024], $rita);
        $movieId = $movie['json']['id'] ?? null;
        if (!is_int($movieId)) {
            check(false, "could not create a test movie ({$movie['status']})");
            continue;
        }
        $movies[] = $movieId;
        $res = parallel(array_fill(0, $n, ['POST', "/v1/movies/{$movieId}/reviews", ['rating' => 7, 'body' => 'race'], $token]));
        expectOneWinner($res, 'review');
        $fiveHundreds += count(array_filter($res, fn($r) => $r['status'] >= 500));
        $rows = count_rows($pdo, 'SELECT COUNT(*) FROM reviews WHERE movie_id = ?', [$movieId]);
        $viaApi = call('GET', "/v1/movies/{$movieId}/reviews")['json']['metadata']['totalItems'] ?? null;
        check(($rows ?? $viaApi) === 1 && $viaApi === 1, 'review: ' . ($rows ?? '?') . " row in reviews, the API lists {$viaApi}");

        // 3. watchlist: the same movie added to the same list, N times
        $res = parallel(array_fill(0, $n, ['POST', '/v1/me/watchlist', ['movieId' => $movieId, 'status' => 'planned'], $token]));
        expectOneWinner($res, 'watchlist');
        $fiveHundreds += count(array_filter($res, fn($r) => $r['status'] >= 500));
        $rows = count_rows($pdo, 'SELECT COUNT(*) FROM watchlist_items WHERE movie_id = ?', [$movieId]);
        $viaApi = call('GET', '/v1/me/watchlist?limit=50', null, $token)['json']['metadata']['totalItems'] ?? null;
        check(($rows ?? $viaApi) === 1 && $viaApi === 1, 'watchlist: ' . ($rows ?? '?') . " row in watchlist_items, the API lists {$viaApi}");
    }
} finally {
    // clean up: the test movies (with their reviews and watchlist entries), then the test users
    foreach ($movies as $id) {
        call('DELETE', "/v1/movies/{$id}", null, $admin);
    }
    if ($pdo !== null) {
        foreach ($userIds as $id) {
            try {
                foreach (['api_tokens', 'reviews', 'watchlist_items'] as $table) {
                    $pdo->prepare("DELETE FROM {$table} WHERE user_id = ?")->execute([$id]);
                }
                $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$id]);
            } catch (Throwable $e) {
                echo "  (could not delete test user #{$id}: {$e->getMessage()})\n";
            }
        }
    }
}

echo "\n";
check($fiveHundreds === 0, "no request ended in a 500 ({$fiveHundreds} did)");
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
