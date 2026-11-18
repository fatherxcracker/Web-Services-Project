<?php
declare(strict_types=1);

// Edge checks for the QA plan: two situations the normal suites cannot create on the real database.
//
//   php tests/edge_checks.php
//
//   REG-04  GET /v1/movies on an EMPTY database (Database/empty_fixture.sql, which builds the scratch database
//           cinecritique_test): 200, data [], totalItems 0, and an unknown movie is a clean 404
//   REP-08  the database is NOT AVAILABLE (the API is pointed at a database that does not exist): every answer is a
//           500 in the standard error shape, with no SQL, file path, class name or stack trace in the body,
//           in JSON and in XML, and the real reason is in logs/app.log under the same request ID
//
// It starts its own API servers on ports 8093 and 8094 (db.php reads the DB_NAME environment variable), so the
// cinecritique database and `composer start` are never touched. The scratch database is dropped again.
// Exit code 0 = all good, 1 = something failed, 2 = the environment is not ready.

$root = dirname(__DIR__);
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

function startServer(int $port, array $env)
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', dirname(__DIR__) . '/public'],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
        $pipes, dirname(__DIR__), array_merge(getenv(), $env)
    );
    for ($i = 0; $i < 50 && is_resource($proc); $i++) {
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($s) {
            fclose($s);
            return $proc;
        }
        usleep(100_000);
    }
    fwrite(STDERR, "Could not start a server on port {$port} (is the port in use?)\n");
    exit(2);
}

function get(int $port, string $method, string $path, array $headers = [], ?string $body = null): array
{
    $h = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($h, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers + ['Accept: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($h, CURLOPT_POSTFIELDS, $body);
    }
    $raw = (string) curl_exec($h);
    $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
    $text = substr($raw, (int) curl_getinfo($h, CURLINFO_HEADER_SIZE));
    curl_close($h);
    $decoded = json_decode($text, true);
    return ['status' => $status, 'body' => $text, 'json' => is_array($decoded) ? $decoded : null];
}

if (!extension_loaded('curl')) {
    fwrite(STDERR, "This check needs PHP's curl extension.\n");
    exit(2);
}
try {
    $server = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fwrite(STDERR, "Can't connect to the database server: {$e->getMessage()}\n");
    exit(2);
}

$servers = [];
try {
    // =====================================================================================
    echo "REG-04: an empty database\n";
    // =====================================================================================
    $sql = (string) file_get_contents($root . '/Database/empty_fixture.sql');
    $sql = preg_replace('#/\*.*?\*/#s', '', $sql);                 // the comment line at the top
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        $server->exec($statement);
    }
    $servers[] = startServer(8093, ['DB_NAME' => 'cinecritique_test']);
    $res = get(8093, 'GET', '/v1/movies');
    check($res['status'] === 200, "GET /v1/movies on the empty database -> {$res['status']}");
    check(($res['json']['data'] ?? null) === [], 'data is an empty list: ' . json_encode($res['json']['data'] ?? '?'));
    check(($res['json']['metadata']['totalItems'] ?? null) === 0, 'metadata.totalItems is 0');
    $res = get(8093, 'GET', '/v1/movies?page=3&limit=5&sort=rating&order=desc');
    check($res['status'] === 200 && ($res['json']['data'] ?? null) === [], "an empty database with page, limit and sort -> {$res['status']}, empty page");
    $res = get(8093, 'GET', '/v1/movies/1');
    check($res['status'] === 404 && ($res['json']['error']['code'] ?? '') === 'NOT_FOUND', "GET /v1/movies/1 -> {$res['status']} NOT_FOUND");

    // =====================================================================================
    echo "\nREP-08: the database is not available\n";
    // =====================================================================================
    $missing = 'cinecritique_missing_' . bin2hex(random_bytes(3));
    $servers[] = startServer(8094, ['DB_NAME' => $missing]);
    $leaks = ['SQLSTATE', 'PDO', 'mysql', 'MariaDB', 'Access denied', 'Unknown database', $missing, 'Stack trace', '#0 ', '.php', '/home/', '/Users/', 'C:\\', 'vendor/'];
    $cases = [
        ['GET', '/v1/movies', [], null, 'JSON'],
        ['GET', '/v1/movies/1', [], null, 'JSON'],
        ['GET', '/v1/movies/1/details', [], null, 'JSON'],
        ['GET', '/v1/movies/1/reviews', [], null, 'JSON'],
        ['POST', '/v1/auth/login', ['Content-Type: application/json'], '{"email":"rita@example.com","password":"x"}', 'JSON'],
        ['GET', '/v1/movies', ['Accept: application/xml'], null, 'XML'],
    ];
    foreach ($cases as [$method, $path, $headers, $body, $format]) {
        $res = get(8094, $method, $path, $headers, $body);
        $found = array_values(array_filter($leaks, fn ($needle) => stripos($res['body'], $needle) !== false));
        $shape = $format === 'XML'
            ? str_contains($res['body'], '<code>INTERNAL_ERROR</code>') && str_contains($res['body'], '<requestId>')
            : ($res['json']['error']['code'] ?? '') === 'INTERNAL_ERROR' && isset($res['json']['error']['requestId']);
        check($res['status'] === 500 && $shape && $found === [],
            sprintf('%-4s %-24s %s -> %d, standard error shape%s', $method, $path, $format, $res['status'], $found ? ', LEAKS: ' . implode(', ', $found) : ', nothing leaked'));
    }
    $res = get(8094, 'GET', '/v1/movies');
    $requestId = $res['json']['error']['requestId'] ?? '';
    $log = is_file($root . '/logs/app.log') ? (string) file_get_contents($root . '/logs/app.log') : '';
    $line = '';
    foreach (array_reverse(explode("\n", $log)) as $l) {
        if ($requestId !== '' && str_contains($l, "[{$requestId}]") && str_contains($l, 'PDOException')) {
            $line = $l;
            break;
        }
    }
    check($line !== '' && str_contains($line, $missing), 'the real reason is in logs/app.log under the same request ID: ' . ($line !== '' ? substr(preg_replace('/^\S+ \S+ \[\w+\] /', '', $line), 0, 100) . '...' : 'no log line found'));
} finally {
    foreach ($servers as $proc) {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
    $server->exec('DROP DATABASE IF EXISTS cinecritique_test');
    echo "\n  scratch database cinecritique_test dropped (cinecritique itself was never touched)\n";
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
