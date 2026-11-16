<?php
declare(strict_types=1);

// Composite failure-policy check for GET /v1/movies/{id}/details
//
// Runs the API against tests/fake-tmdb/router.php, a TEST DOUBLE that pretends to be TMDB
// (fixture data, nothing from the real TMDB), once per scenario: success, slow, broken JSON,
// wrong shape, oversized, quota (429), bad key (401), not found (404), server error (500),
// a redirect, and TMDB not reachable at all.
//
// For each one it records the HTTP status, tmdb.status / tmdb.reason, how long it took,
// whether our own data (movie + reviews) still came back, and the server log line.
//
//   Start MariaDB (seeded database), then from the project folder:
//   php tests/composite_check.php
//
// It starts its own servers on ports 8765 (fake TMDB) and 8091 (API), so `composer start`
// on 8080 can keep running. Exit code 0 = every scenario behaved as expected.

$root = dirname(__DIR__);
$php = PHP_BINARY;
$fakePort = 8765;
$apiPort = 8091;
$movieId = 1;

// scenario => [what the fake does, expected tmdb.status, expected reason (null when ok)]
$scenarios = [
    'ok'           => ['normal answer',            'ok',          null],
    'malformed'    => ['broken JSON',              'unavailable', 'bad_response'],
    'wrongshape'   => ['JSON with no title',       'unavailable', 'bad_response'],
    'oversized'    => ['1.2 MB body (limit 1 MB)', 'unavailable', 'bad_response'],
    'quota'        => ['429 rate limit',           'unavailable', 'rate_limited'],
    'unauthorized' => ['401 bad API key',          'unavailable', 'unauthorized'],
    'notfound'     => ['404 unknown id',           'unavailable', 'not_found'],
    'servererror'  => ['500 server error',         'unavailable', 'upstream_error'],
    'redirect'     => ['302 to another host',      'unavailable', 'upstream_error'],
    'down'         => ['nothing listening',        'unavailable', 'unreachable'],
    // last: the fake server answers one request at a time, so its 6-second wait must not delay the others
    'slow'         => ['waits 6 s (timeout is 3)', 'unavailable', 'timeout'],
];

function startServer(string $php, int $port, string $docroot, ?string $router, array $env): array
{
    $cmd = [$php, '-S', "127.0.0.1:$port", '-t', $docroot];
    if ($router !== null) {
        $cmd[] = $router;
    }
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Could not start a server on port $port\n");
        exit(2);
    }
    // wait until it accepts connections (up to 5 s)
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($s) {
            fclose($s);
            return [$proc, $pipes];
        }
        usleep(100_000);
    }
    fwrite(STDERR, "Server on port $port did not start (is the port already in use?)\n");
    exit(2);
}

function stopServer(array $server): void
{
    proc_terminate($server[0]);
    proc_close($server[0]);
}

function get(string $url): array
{
    $ctx = stream_context_create(['http' => [
        'method' => 'GET', 'header' => "Accept: application/json\r\n", 'ignore_errors' => true, 'timeout' => 20,
    ]]);
    $start = microtime(true);
    $body = @file_get_contents($url, false, $ctx);
    $ms = (microtime(true) - $start) * 1000;
    $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    $status = 0;
    $requestId = '';
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $h, $m)) $status = (int) $m[1];
        if (stripos($h, 'X-Request-Id:') === 0) $requestId = trim(substr($h, 13));
    }
    return ['status' => $status, 'json' => json_decode((string) $body, true), 'ms' => $ms, 'requestId' => $requestId];
}

function logLine(string $root, string $requestId): string
{
    $lines = @file($root . '/logs/app.log', FILE_IGNORE_NEW_LINES) ?: [];
    foreach (array_reverse($lines) as $line) {
        if ($requestId !== '' && str_contains($line, "[$requestId]") && str_contains($line, 'TMDB')) {
            return preg_replace('/^\S+ /', '', $line);   // drop the timestamp
        }
    }
    return '(no TMDB log line)';
}

echo "Composite check: GET /v1/movies/$movieId/details against a FAKE TMDB (test double, fixture data)\n\n";

$env = getenv();
$fake = startServer($php, $fakePort, $root . '/tests/fake-tmdb', $root . '/tests/fake-tmdb/router.php', $env);

$failures = 0;
$rows = [];
$logs = [];
try {
    foreach ($scenarios as $mode => [$what, $wantStatus, $wantReason]) {
        // 'down' points at a port where nothing listens
        $base = $mode === 'down' ? 'http://127.0.0.1:9/' : "http://127.0.0.1:$fakePort/$mode";
        $api = startServer($php, $apiPort, $root . '/public', null, array_merge($env, ['TMDB_BASE_URL' => $base]));
        try {
            $res = get("http://127.0.0.1:$apiPort/v1/movies/$movieId/details");
        } finally {
            stopServer($api);
        }

        $d = $res['json'] ?? [];
        $tmdb = $d['tmdb'] ?? [];
        $ownData = ($d['movie']['id'] ?? null) === $movieId && isset($d['reviews']['totalItems']);
        $ok = $res['status'] === 200 && $ownData
            && ($tmdb['status'] ?? null) === $wantStatus
            && ($tmdb['reason'] ?? null) === $wantReason
            && $res['ms'] < 5000;                                   // never stuck waiting on TMDB
        if ($wantStatus === 'ok') {
            $ok = $ok && !empty($tmdb['data']['cast']);
        }
        $failures += $ok ? 0 : 1;

        $rows[] = [
            $ok ? 'PASS' : 'FAIL', $mode, $what, (string) $res['status'],
            ($tmdb['status'] ?? '?') . ($tmdb['reason'] ?? null ? ' / ' . $tmdb['reason'] : ''),
            sprintf('%.1f s', $res['ms'] / 1000), $ownData ? 'yes' : 'NO',
        ];
        $logs[$mode] = logLine($root, $res['requestId']);

        if (($tmdb['reason'] ?? null) === 'not_configured') {
            stopServer($fake);
            fwrite(STDERR, "\nTMDB_API_KEY is not set in Database/config.local.php, so the API never calls TMDB.\n"
                . "Any value works for this check (the fake ignores it), e.g. define('TMDB_API_KEY', 'test');\n");
            exit(2);
        }
        if ($res['status'] === 0 || $res['status'] >= 500) {
            stopServer($fake);
            fwrite(STDERR, "\nThe API answered {$res['status']} - is MariaDB running with the seeded database?\n");
            exit(2);
        }
    }
} finally {
    stopServer($fake);
}

$header = ['', 'scenario', 'fake TMDB does', 'HTTP', 'tmdb', 'time', 'our data'];
$widths = array_map(fn ($i) => max(array_map(fn ($r) => strlen($r[$i]), array_merge([$header], $rows))), array_keys($header));
$line = fn ($r) => implode('  ', array_map(fn ($v, $w) => str_pad($v, $w), $r, $widths));
echo $line($header), "\n", str_repeat('-', array_sum($widths) + 12), "\n";
foreach ($rows as $r) {
    echo $line($r), "\n";
}

echo "\nServer log line for each scenario (logs/app.log, found by the request ID):\n";
foreach ($logs as $mode => $l) {
    printf("  %-13s %s\n", $mode, $l);
}

$total = count($scenarios);
echo "\n", $total - $failures, " of $total scenarios behaved as expected: HTTP 200, our movie and reviews\n";
echo "always returned, TMDB problems reported in tmdb.reason, never longer than about 3 seconds.\n";
exit($failures === 0 ? 0 : 1);
