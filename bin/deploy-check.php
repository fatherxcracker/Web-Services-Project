<?php
declare(strict_types=1);

// Deployment readiness check (issue #88; the checklist is in docs/DEPLOYMENT.md).
//
//   php bin/deploy-check.php                          1. the settings (Database/config.local.php, PHP, database)
//   php bin/deploy-check.php --config=PATH            1. the same, for another config file (e.g. the one on the server)
//   php bin/deploy-check.php --url=https://host       2. smoke tests against a RUNNING site (read-only requests)
//   php bin/deploy-check.php --url=... --login=email:password    also checks that bearer tokens reach PHP
//   php bin/deploy-check.php --config=... --url=...   both, one report
//
// Every line is PASS, WARN (works, but fix it before real users) or FAIL (not ready).
// Exit code: 0 = no FAIL, 1 = at least one FAIL, 2 = it could not run.
// "--local" says this is a development machine: http and localhost values are then reported as PASS notes, not problems.
// Nothing is changed in the database or on the site.

$root = dirname(__DIR__);
$opts = getopt('', ['config:', 'url:', 'login:', 'local', 'no-baseline', 'help']);
if (isset($opts['help']) || ($argc ?? 1) < 1) {
    echo "Usage: php bin/deploy-check.php [--config=PATH] [--url=https://host] [--login=email:password] [--local] [--no-baseline]\n";
    exit(0);
}
$local = isset($opts['local']);
$doConfig = isset($opts['config']) || !isset($opts['url']);
$doUrl = isset($opts['url']);

$counts = ['PASS' => 0, 'WARN' => 0, 'FAIL' => 0];
function result(string $level, string $what, string $detail = ''): void
{
    global $counts;
    $counts[$level]++;
    printf("  [%s] %s%s\n", $level, $what, $detail !== '' ? "  ({$detail})" : '');
}
function section(string $title): void
{
    echo "\n{$title}\n";
}

// ---------------------------------------------------------------------------------------
// 1. settings
// ---------------------------------------------------------------------------------------

function configChecks(string $root, string $configPath, bool $local): void
{
    section("1. Settings: {$configPath}" . ($local ? '  (development machine: --local)' : ''));
    if (!is_file($configPath)) {
        result('FAIL', 'config file exists', 'not found; copy Database/config.example.php to it');
        return;
    }
    require_once $configPath;
    $get = fn (string $name, mixed $default = null) => defined($name) ? constant($name) : $default;

    // PHP
    result(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'PASS' : 'FAIL', 'PHP 8.1 or newer', PHP_VERSION);
    $missing = array_values(array_filter(['pdo_mysql', 'curl', 'dom', 'mbstring'], fn ($e) => !extension_loaded($e)));
    result($missing === [] ? 'PASS' : 'FAIL', 'PHP extensions pdo_mysql, curl, dom, mbstring', $missing ? 'missing: ' . implode(', ', $missing) : '');
    result(is_file($root . '/vendor/autoload.php') ? 'PASS' : 'FAIL', 'PHP packages installed (vendor/)', is_file($root . '/vendor/autoload.php') ? '' : 'run composer install --no-dev --optimize-autoloader');

    // errors never shown to clients
    $index = (string) @file_get_contents($root . '/public/index.php');
    $off = str_contains($index, "ini_set('display_errors', '0')") && str_contains($index, 'zend.exception_ignore_args');
    result($off ? 'PASS' : 'FAIL', 'display_errors off and stack-trace arguments hidden', $off ? 'set in public/index.php, so php.ini cannot turn it on' : 'public/index.php no longer sets them');
    $expose = filter_var(ini_get('expose_php'), FILTER_VALIDATE_BOOLEAN);
    result($expose ? 'WARN' : 'PASS', 'expose_php off (no X-Powered-By: PHP/x.y)', $expose ? 'set expose_php = Off in the server\'s php.ini' : '');

    // secrets
    $tracked = trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' ls-files Database/config.local.php 2>/dev/null'));
    result($tracked === '' ? 'PASS' : 'FAIL', 'config.local.php is not committed to git');
    $logs = $root . '/logs';
    $logsOk = is_dir($logs) && is_writable($logs);
    result($logsOk ? 'PASS' : 'FAIL', 'logs/ exists and is writable', $logsOk ? '' : 'create it and give the web server user write access');
    result(!str_starts_with(realpath($logs) ?: '', realpath($root . '/public') ?: '/nonexistent') ? 'PASS' : 'FAIL', 'logs/ is outside the public folder');

    // database
    $pass = (string) $get('DB_PASS', '');
    $user = (string) $get('DB_USER', '');
    if ($local) {
        result('PASS', 'database password', $pass === '' ? 'empty is fine on a development machine' : 'set');
    } elseif ($pass === '' || in_array(strtolower($pass), ['root', 'password', 'admin', 'mysql', '1234', '12345678', strtolower($user)], true)) {
        result('FAIL', 'strong database password', 'empty, default or the same as the user name');
    } elseif (strlen($pass) < 12) {
        result('WARN', 'strong database password', 'shorter than 12 characters');
    } else {
        result('PASS', 'strong database password', strlen($pass) . ' characters');
    }
    if (!$local) {
        result($user === 'root' ? 'WARN' : 'PASS', 'dedicated database user (not root)', $user === 'root' ? 'create a user with rights on this database only' : $user);
    }

    // CORS
    $cors = getenv('CORS_ALLOWED_ORIGINS') ?: (string) $get('CORS_ALLOWED_ORIGINS', '');
    $origins = array_values(array_filter(array_map('trim', explode(',', $cors))));
    if ($origins === []) {
        result($local ? 'PASS' : 'WARN', 'CORS origins are set explicitly', $local ? 'default: the client/ dashboard on :5500' : 'not set: only http://localhost:5500 is allowed; list the real https origin(s)');
    } elseif (in_array('*', $origins, true)) {
        result('FAIL', 'CORS never allows *', 'CORS_ALLOWED_ORIGINS contains *');
    } else {
        $devOrigins = array_filter($origins, fn ($o) => preg_match('#^https?://(localhost|127\.0\.0\.1)(:|$)#', $o));
        $plain = array_filter($origins, fn ($o) => str_starts_with($o, 'http://') && !preg_match('#^http://(localhost|127\.0\.0\.1)(:|$)#', $o));
        if ($plain) {
            result('FAIL', 'CORS origins use https', 'http origin: ' . implode(', ', $plain));
        } elseif ($devOrigins && !$local) {
            result('WARN', 'CORS origins are the real ones', 'still lists a development origin: ' . implode(', ', $devOrigins));
        } else {
            result('PASS', 'CORS origins are explicit' . ($local ? '' : ' and https'), implode(', ', $origins));
        }
    }

    // token lifetime
    $hours = defined('TOKEN_LIFETIME_HOURS') ? (int) constant('TOKEN_LIFETIME_HOURS') : 24;
    if ($hours < 1 || $hours > 720) {
        result('FAIL', 'token lifetime', "TOKEN_LIFETIME_HOURS={$hours} is outside 1..720 (the API clamps it to that range)");
    } elseif ($hours > 168) {
        result('FAIL', 'token lifetime is short', "{$hours} hours (more than a week)");
    } elseif ($hours > 24) {
        result('WARN', 'token lifetime is short', "{$hours} hours; 24 is the default");
    } else {
        result('PASS', 'token lifetime is short', "{$hours} hours" . (defined('TOKEN_LIFETIME_HOURS') ? '' : ' (default)'));
    }

    // TMDB
    result(trim((string) $get('TMDB_API_KEY', '')) !== '' ? 'PASS' : 'WARN', 'TMDB key set', trim((string) $get('TMDB_API_KEY', '')) !== '' ? '' : 'empty: the details endpoint answers "not_configured" (works, without posters and cast)');

    // database: connect, tables, engine, demo accounts
    try {
        $dbName = getenv('DB_NAME') ?: (string) $get('DB_NAME', 'cinecritique');
        $pdo = new PDO('mysql:host=' . $get('DB_HOST', 'localhost') . ';dbname=' . $dbName . ';charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } catch (Throwable $e) {
        result('FAIL', 'database connection', $e instanceof PDOException ? 'cannot connect: check DB_HOST, DB_USER, DB_PASS, DB_NAME and that MariaDB runs' : $e->getMessage());
        return;
    }
    result('PASS', 'database connection', 'MariaDB / MySQL ' . $pdo->query('SELECT VERSION()')->fetchColumn());
    $tables = $pdo->query("SELECT table_name AS t, engine AS e FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchAll();
    $have = array_column($tables, 'e', 't');
    $need = ['users', 'movies', 'reviews', 'watchlist_items', 'api_tokens', 'login_attempts'];
    $absent = array_values(array_diff($need, array_keys($have)));
    result($absent === [] ? 'PASS' : 'FAIL', 'all tables present (migration 003 applied)', $absent ? 'missing: ' . implode(', ', $absent) . '; see "Database: migration and reseed" in the README' : '');
    $notInno = array_keys(array_filter($have, fn ($e, $t) => in_array($t, $need, true) && strtolower((string) $e) !== 'innodb', ARRAY_FILTER_USE_BOTH));
    result($notInno === [] ? 'PASS' : 'FAIL', 'tables are InnoDB (transactions and foreign keys)', $notInno ? implode(', ', $notInno) : '');

    if (!in_array('users', array_keys($have), true)) {
        return;
    }
    // the demo passwords are published in the README: they must not work on a real site
    $demo = [];
    foreach ($pdo->query('SELECT email, password_hash FROM users')->fetchAll() as $u) {
        $prefix = strstr((string) $u['email'], '@', true);
        if ($prefix !== false && password_verify($prefix . '-demo-2026', (string) $u['password_hash'])) {
            $demo[] = $u['email'];
        }
    }
    if ($local) {
        result('PASS', 'demo accounts', $demo ? count($demo) . ' with the published demo passwords (fine for the demo)' : 'none left');
    } else {
        result($demo === [] ? 'PASS' : 'FAIL', 'no account still has a published demo password', $demo ? 'change or delete: ' . implode(', ', $demo) : '');
    }
}

// ---------------------------------------------------------------------------------------
// 2. smoke tests against a running site
// ---------------------------------------------------------------------------------------

function http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $h = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$h) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $text = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = $text === false ? curl_error($ch) : '';
    curl_close($ch);
    return ['status' => $status, 'headers' => $h, 'body' => is_string($text) ? $text : '', 'error' => $error, 'json' => is_string($text) ? json_decode($text, true) : null];
}

function smokeChecks(string $root, string $base, bool $local, ?string $login, bool $baseline): void
{
    $base = rtrim($base, '/');
    $parts = parse_url($base);
    $host = $parts['host'] ?? '';
    $https = ($parts['scheme'] ?? '') === 'https';
    $isLocalHost = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    section("2. Smoke tests: {$base}");

    $first = http('GET', "{$base}/v1/movies?limit=1");
    if ($first['error'] !== '') {
        result('FAIL', 'the site answers', $first['error']);
        return;
    }

    // HTTPS
    if ($https) {
        result('PASS', 'served over https');
        $hsts = $first['headers']['strict-transport-security'] ?? '';
        result($hsts !== '' ? 'PASS' : 'WARN', 'HSTS header (Strict-Transport-Security)', $hsts ?: 'add it in public/.htaccess once https works');
        $plain = http('GET', 'http://' . ($parts['host'] ?? '') . '/v1/movies?limit=1');
        if ($plain['status'] === 0) {
            result('PASS', 'plain http is refused or closed');
        } elseif (in_array($plain['status'], [301, 302, 307, 308], true) && str_starts_with($plain['headers']['location'] ?? '', 'https://')) {
            result('PASS', 'plain http redirects to https', (string) $plain['status']);
        } else {
            result('FAIL', 'plain http redirects to https', "http:// answered {$plain['status']}; tokens would travel in clear text");
        }
    } elseif ($local || $isLocalHost) {
        result('PASS', 'https', 'http on a local machine is fine; a real site needs https (docs/DEPLOYMENT.md)');
    } else {
        result('FAIL', 'served over https', 'http on a public host: bearer tokens and passwords travel in clear text');
    }

    // the API answers like the contract says
    $ok = $first['status'] === 200 && is_array($first['json']) && isset($first['json']['data'], $first['json']['metadata']);
    result($ok ? 'PASS' : 'FAIL', 'GET /v1/movies: 200 with data and metadata', (string) $first['status']);
    $r = http('GET', "{$base}/v1/movies/99999999");
    result($r['status'] === 404 && ($r['json']['error']['code'] ?? '') === 'NOT_FOUND' ? 'PASS' : 'FAIL', 'unknown movie: 404 JSON error', (string) $r['status']);
    $r = http('GET', "{$base}/v1/nothing-here");
    result($r['status'] === 404 && is_array($r['json']) ? 'PASS' : 'FAIL', 'unknown route: 404 in JSON, not the web server\'s page', (string) $r['status']);
    $r = http('GET', "{$base}/v1/auth/me");
    result($r['status'] === 401 && is_array($r['json']) ? 'PASS' : 'FAIL', 'protected route without a token: 401', (string) $r['status']);
    $r = http('POST', "{$base}/v1/auth/login", ['Content-Type: application/json'], '{"email": broken');
    $leak = preg_match('/Stack trace|#0 |\.php|SQLSTATE|PDOException|vendor\/|\/home\/|\/Users\/|C:\\\\/i', $r['body']);
    result($r['status'] >= 400 && $r['status'] < 500 && is_array($r['json']) && !$leak ? 'PASS' : 'FAIL', 'broken JSON body: 4xx JSON, no path or trace', (string) $r['status']);

    // bearer tokens reach PHP (Apache drops the Authorization header unless public/.htaccess passes it on)
    if ($login !== null && str_contains($login, ':')) {
        [$email, $password] = explode(':', $login, 2);
        $l = http('POST', "{$base}/v1/auth/login", ['Content-Type: application/json'], json_encode(['email' => $email, 'password' => $password]));
        $token = $l['json']['token'] ?? null;
        if (!is_string($token)) {
            result('FAIL', 'login with --login credentials', "status {$l['status']}");
        } else {
            $me = http('GET', "{$base}/v1/auth/me", ["Authorization: Bearer {$token}"]);
            result($me['status'] === 200 ? 'PASS' : 'FAIL', 'Authorization header reaches PHP (a bearer token is accepted)', $me['status'] === 200 ? '' : "{$me['status']}: the web server drops the header; see public/.htaccess");
            http('POST', "{$base}/v1/auth/logout", ["Authorization: Bearer {$token}"]);
        }
    } else {
        result('WARN', 'Authorization header reaches PHP', 'not checked: add --login=email:password of an account on that site');
    }

    // files that must never be downloadable
    $secrets = ['/Database/config.local.php', '/Database/config.example.php', '/Database/schema.sql', '/composer.json', '/composer.lock', '/vendor/autoload.php', '/logs/app.log', '/.git/HEAD', '/.env', '/bin/db-reset.php', '/src/Auth/Auth.php', '/tests/rollback_check.php'];
    $exposed = [];
    foreach ($secrets as $path) {
        $r = http('GET', $base . $path);
        if ($r['status'] === 200 || str_contains($r['body'], '<?php') || str_contains($r['body'], 'DB_PASS')) {
            $exposed[] = $path;
        }
    }
    result($exposed === [] ? 'PASS' : 'FAIL', 'config, source, vendor, logs and .git cannot be downloaded', $exposed ? 'READABLE: ' . implode(', ', $exposed) . ' (set DocumentRoot to public/ or use the root .htaccess)' : count($secrets) . ' paths answer 403 or 404');
    $r = http('GET', "{$base}/assets/");
    result(!str_contains($r['body'], 'Index of') ? 'PASS' : 'FAIL', 'no directory listing', (string) $r['status']);

    // CORS
    $r = http('OPTIONS', "{$base}/v1/movies", ['Origin: https://evil.example', 'Access-Control-Request-Method: GET']);
    $allow = $r['headers']['access-control-allow-origin'] ?? '';
    result($allow === '' ? 'PASS' : 'FAIL', 'CORS: an unlisted origin gets no Access-Control-Allow-Origin', $allow ? "allowed: {$allow}" : (string) $r['status']);
    $r = http('GET', "{$base}/v1/movies?limit=1", ['Origin: https://evil.example']);
    result(($r['headers']['access-control-allow-origin'] ?? '') !== '*' ? 'PASS' : 'FAIL', 'CORS: never *');

    // what the server tells strangers
    $powered = $first['headers']['x-powered-by'] ?? '';
    result($powered === '' ? 'PASS' : 'WARN', 'no X-Powered-By header', $powered ? "{$powered}: set expose_php = Off" : '');
    $server = $first['headers']['server'] ?? '';
    result(preg_match('#/\d#', $server) ? 'WARN' : 'PASS', 'web server version hidden', $server ? "Server: {$server}" . (preg_match('#/\d#', $server) ? ' (Apache: ServerTokens Prod)' : '') : '');
    result(($first['headers']['x-request-id'] ?? '') !== '' ? 'PASS' : 'FAIL', 'X-Request-Id on every response');

    // the Build 1 read-only checks, as a smoke test of the real data
    if ($baseline) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/qa_baseline.php') . ' --base=' . escapeshellarg($base) . ' 2>&1';
        exec($cmd, $lines, $code);
        $last = trim((string) end($lines));
        $bad = array_values(array_filter(array_map('trim', $lines), fn ($l) => str_starts_with($l, '[FAIL]') || str_starts_with($l, 'NOTE:')));
        result($code === 0 ? 'PASS' : 'FAIL', 'Build 1 GETs (tests/qa_baseline.php, read-only)', $last);
        if ($code !== 0) {
            foreach ($bad as $line) {
                echo "         {$line}\n";
            }
            echo "         run php tests/qa_baseline.php for the full output; a 429 means the login rate limit (php bin/db-reset.php resets it)\n";
        }
    }
}

echo "CineCritique deployment check\n";
if ($doConfig) {
    configChecks($root, $opts['config'] ?? $root . '/Database/config.local.php', $local);
}
if ($doUrl) {
    if (!extension_loaded('curl')) {
        fwrite(STDERR, "The curl extension is needed for --url\n");
        exit(2);
    }
    smokeChecks($root, (string) $opts['url'], $local, $opts['login'] ?? null, !isset($opts['no-baseline']));
}

echo "\n{$counts['PASS']} PASS, {$counts['WARN']} WARN, {$counts['FAIL']} FAIL\n";
echo $counts['FAIL'] > 0 ? "NOT READY: fix the FAIL lines above.\n" : ($counts['WARN'] > 0 ? "Ready to demo; fix the WARN lines before real users.\n" : "READY.\n");
exit($counts['FAIL'] > 0 ? 1 : 0);
