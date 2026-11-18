<?php
declare(strict_types=1);

// Baseline checks for the QA plan that need the exact seed data (run them right after `php bin/db-reset.php`):
//
//   php tests/qa_baseline.php [--base=http://localhost:8080]
//
//   REG-01  GET /v1/movies/1 is Star Wars
//   REG-02  GET /v1/movies/9999 is a 404 in the standard error shape
//   REG-03  GET /v1/movies lists the 11 seed titles
//   Build 1 every Build 1 GET still works: all 11 titles one by one, the whole list page by page, and the two
//           pages that call them (movies.html, movie.html) still load
//   SEC-04  a wrong password for a real account and an unknown email get the SAME 401 message
//
// Exit code 0 = all good, 1 = a check failed, 2 = the API is not running.

$opts = getopt('', ['base:']);
$base = rtrim($opts['base'] ?? 'http://localhost:8080', '/');

$passed = 0;
$failed = 0;
function check(bool $ok, string $what): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [PASS] ' : '  [FAIL] ') . $what . "\n";
}

function call(string $method, string $path, ?array $json = null): array
{
    global $base;
    $headers = "Accept: application/json\r\n" . ($json !== null ? "Content-Type: application/json\r\n" : '');
    $body = @file_get_contents($base . $path, false, stream_context_create(['http' => [
        'method' => $method, 'header' => $headers, 'content' => $json !== null ? json_encode($json) : '', 'ignore_errors' => true, 'timeout' => 10,
    ]]));
    if ($body === false) {
        fwrite(STDERR, "The API is not running at {$base}. Start it with: composer start\n");
        exit(2);
    }
    $status = 0;
    $requestId = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
        if (stripos($h, 'X-Request-Id:') === 0) {
            $requestId = trim(substr($h, 13));
        }
    }
    $decoded = json_decode($body, true);
    return ['status' => $status, 'json' => is_array($decoded) ? $decoded : null, 'body' => $body, 'requestId' => $requestId];
}

echo "CineCritique QA baseline -> {$base}\n\n== regression on the seed data ==\n";

$res = call('GET', '/v1/movies/1');
check($res['status'] === 200 && ($res['json']['title'] ?? '') === 'Star Wars', "REG-01  GET /v1/movies/1 -> {$res['status']} " . ($res['json']['title'] ?? '?'));

$res = call('GET', '/v1/movies/9999');
check($res['status'] === 404 && ($res['json']['error']['code'] ?? '') === 'NOT_FOUND' && ($res['json']['error']['requestId'] ?? 'a') === $res['requestId'],
    "REG-02  GET /v1/movies/9999 -> {$res['status']} " . ($res['json']['error']['code'] ?? '?') . ', requestId matches X-Request-Id');

$res = call('GET', '/v1/movies');
check($res['status'] === 200 && ($res['json']['metadata']['totalItems'] ?? null) === 11, "REG-03  GET /v1/movies -> {$res['status']}, totalItems " . ($res['json']['metadata']['totalItems'] ?? '?'));

echo "\n== every Build 1 GET still works ==\n";
$ids = [];
for ($id = 1; $id <= 11; $id++) {
    $res = call('GET', "/v1/movies/{$id}");
    $ok = $res['status'] === 200 && ($res['json']['id'] ?? null) === $id && is_string($res['json']['title'] ?? null)
        && array_key_exists('releaseYear', $res['json']) && array_key_exists('averageRating', $res['json']);
    $ids[] = $ok;
}
check(count(array_filter($ids)) === 11, 'GET /v1/movies/{id} for the 11 seed titles: ' . count(array_filter($ids)) . ' of 11 are 200 with id, title, releaseYear and averageRating');

$seen = [];
$path = '/v1/movies?limit=3';
for ($i = 0; $i < 10 && $path !== null; $i++) {
    $res = call('GET', $path);
    foreach ($res['json']['data'] ?? [] as $m) {
        $seen[$m['id']] = true;
    }
    $path = $res['json']['links']['next'] ?? null;
}
check(count($seen) === 11, 'following links.next through the whole list (3 per page) reaches all ' . count($seen) . ' of 11 titles, none twice');

foreach (['/movies.html', '/movie.html?id=1', '/login.html'] as $page) {
    $res = call('GET', $page);
    check($res['status'] === 200 && stripos($res['body'], '<html') !== false, "page {$page} -> {$res['status']}");
}

echo "\n== SEC-04: a wrong password and an unknown email look the same ==\n";
$wrong = call('POST', '/v1/auth/login', ['email' => 'sam@example.com', 'password' => 'not-his-password']);
$unknown = call('POST', '/v1/auth/login', ['email' => 'ghost-' . bin2hex(random_bytes(4)) . '@example.com', 'password' => 'not-his-password']);
if ($wrong['status'] === 429 || $unknown['status'] === 429) {
    echo "  NOTE: the login rate limit is active (too many failed logins from this machine or for this email in the last 15 minutes).\n"
        . "        Not a bug in the answers: run php bin/db-reset.php, or wait 15 minutes, then run this again.\n";
}
check($wrong['status'] === 401 && $unknown['status'] === 401, "wrong password -> {$wrong['status']}, unknown email -> {$unknown['status']}");
check(($wrong['json']['error']['message'] ?? 'a') === ($unknown['json']['error']['message'] ?? 'b') && ($wrong['json']['error']['code'] ?? 'a') === ($unknown['json']['error']['code'] ?? 'b'),
    'same code and message: "' . ($wrong['json']['error']['message'] ?? '?') . '"');

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
