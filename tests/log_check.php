<?php
declare(strict_types=1);

// Safe-logging check: logs/app.log must never contain a token, a password or an API key.
//
//   php tests/log_check.php --clear      1. empty logs/app.log
//   (run the consumer, Postman/Newman and tests/contract_check.py against the API)
//   php tests/log_check.php --save       2. search the log; --save also writes docs/evidence/log_check.txt
//
// It searches for:
//   - the words Bearer, password, api_key (any letter case)
//   - any 64-character hex string (a login token or its SHA-256 hash)
//   - every demo password from the README, and the real TMDB key and DB password from config.local.php
// It also checks the production settings (no PHP errors or stack traces in responses) and
// counts the AUTH lines, which show login, 401, 403 and 429 events are logged with user ids only.
// Exit code: 0 = clean, 1 = something found.

$root = dirname(__DIR__);
$logFile = $root . '/logs/app.log';
$args = array_slice($argv, 1);
$base = 'http://localhost:8080';
foreach ($args as $arg) {
    if (str_starts_with($arg, '--base=')) {
        $base = rtrim(substr($arg, 7), '/');
    }
}

if (in_array('--clear', $args, true)) {
    if (!is_dir(dirname($logFile))) {
        mkdir(dirname($logFile), 0775, true);
    }
    file_put_contents($logFile, '');
    echo "logs/app.log emptied. Now run the tests, then: php tests/log_check.php --save\n";
    exit(0);
}

$out = [];
$problems = 0;
$say = function (string $line) use (&$out): void {
    $out[] = $line;
    echo $line, "\n";
};

$say('Safe-logging check, ' . date('c'));
$say('');

// ---------------------------------------------------------------------------------------------
// 1. what must never appear in the log
// ---------------------------------------------------------------------------------------------
$log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
$lines = $log === '' ? [] : explode("\n", rtrim($log, "\n"));
$say('1. Search logs/app.log (' . count($lines) . ' lines)');
if (count($lines) < 50) {
    // an empty log is "clean" but proves nothing
    $problems++;
    $say('   [FAIL] fewer than 50 lines, so nothing was tested: run the consumer, Newman and the contract check first');
}

$searches = [
    'the word "Bearer"'        => '/bearer/i',
    'the word "password"'      => '/password/i',
    'the word "api_key"'       => '/api_key/i',
    'a 64-character hex token' => '/\b[0-9a-f]{64}\b/i',
];
foreach (['rita-demo-2026', 'pat-demo-2026', 'sam-demo-2026', 'admin-demo-2026'] as $demo) {
    $searches["demo password {$demo}"] = '/' . preg_quote($demo, '/') . '/';
}

// the real secrets, read from the (git-ignored) config, never printed
$config = $root . '/Database/config.local.php';
if (is_file($config)) {
    require_once $config;
}
foreach (['TMDB_API_KEY' => 'the TMDB API key', 'DB_PASS' => 'the database password'] as $const => $label) {
    $value = defined($const) ? (string) constant($const) : '';
    if (strlen($value) >= 4) {
        $searches["{$label} (value from config.local.php)"] = '/' . preg_quote($value, '/') . '/';
    } else {
        $say("   [skip] {$label}: not set in config.local.php");
    }
}

foreach ($searches as $label => $pattern) {
    $hits = preg_grep($pattern, $lines);
    if ($hits) {
        $problems++;
        $first = array_key_first($hits);
        $say(sprintf('   [FAIL] %s: %d line(s), first is line %d', $label, count($hits), $first + 1));
    } else {
        $say("   [ok]   {$label}: 0 lines");
    }
}

// ---------------------------------------------------------------------------------------------
// 2. auth events are logged, with user ids only
// ---------------------------------------------------------------------------------------------
$say('');
$say('2. AUTH lines (user ids only)');
$events = [
    'login ok'     => '/AUTH login ok user=\d+/',
    'login failed' => '/AUTH login failed/',
    'logout'       => '/AUTH logout user=\d+/',
    '401'          => '/AUTH 401 /',
    '403'          => '/AUTH 403 user=\d+/',
    '429'          => '/AUTH 429 /',
];
foreach ($events as $label => $pattern) {
    $hits = preg_grep($pattern, $lines);
    $example = $hits ? ' e.g. ' . preg_replace('/^\S+ \S+ /', '', $hits[array_key_first($hits)]) : '';
    $say(sprintf('   %-12s %4d%s', $label, count($hits), $example));
}

// ---------------------------------------------------------------------------------------------
// 3. production settings: PHP errors and stack traces never reach the client
// ---------------------------------------------------------------------------------------------
$say('');
$say('3. Production settings');
$index = (string) file_get_contents($root . '/public/index.php');
$settings = [
    "display_errors = 0 (public/index.php)"          => "ini_set('display_errors', '0')",
    "no arguments in stack traces (public/index.php)" => "ini_set('zend.exception_ignore_args', '1')",
    "Slim error details off (addErrorMiddleware(false, ...))" => 'addErrorMiddleware(false, false, false)',
];
foreach ($settings as $label => $needle) {
    $ok = str_contains($index, $needle);
    $problems += $ok ? 0 : 1;
    $say(($ok ? '   [ok]   ' : '   [FAIL] ') . $label);
}

// error responses from the running API must not show PHP internals
$probes = [
    ['POST', '/v1/auth/login', 'Content-Type: application/json', '{broken'],
    ['GET', '/v1/movies/abc', '', null],
    ['GET', '/v1/nothing-here', '', null],
    ['GET', '/v1/movies?sort=director', '', null],
];
foreach ($probes as [$method, $path, $header, $body]) {
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => trim("Accept: application/json\r\n{$header}"),
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $response = @file_get_contents($base . $path, false, $context);
    if ($response === false) {
        $say("   [skip] {$method} {$path}: API not running at {$base}");
        continue;
    }
    $status = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
    $leak = preg_match('/Stack trace|#0 |\.php|Exception|Warning:|Notice:|Fatal error/i', $response);
    $problems += $leak ? 1 : 0;
    $say(sprintf('   %s %s %s -> %d, %s', $leak ? '[FAIL]' : '[ok]  ', $method, $path, $status,
        $leak ? 'body shows PHP internals' : 'standard error body, no PHP internals'));
}

$say('');
$say($problems === 0 ? 'RESULT: clean, nothing sensitive found' : "RESULT: {$problems} problem(s) found");

if (in_array('--save', $args, true)) {
    $dir = $root . '/docs/evidence';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($dir . '/log_check.txt', implode(PHP_EOL, $out) . PHP_EOL);
    echo "\nsaved to docs/evidence/log_check.txt\n";
}

exit($problems === 0 ? 0 : 1);
