<?php
declare(strict_types=1);

// QA runner (issue #85): runs every automated test of docs/QA_PLAN.md on a FRESH SEED at the commit you are on,
// and saves the evidence in docs/qa/<date>_<commit>/.
//
//   php bin/qa-run.php                  (stop `composer start` and `composer client` first: it starts its own servers)
//   php bin/qa-run.php --only consumer,newman     (just some suites)
//   php bin/qa-run.php --report-only docs/qa/<run>   (rebuild results.md after you added manual results)
//
// What it does, in this order, resetting the database (php bin/db-reset.php) before each suite:
//   baseline, consumer (+ SQL row checks), newman (Build 1 folder, then everything), contract check, format matrix,
//   composite check, rollback check, concurrency check, edge checks, migration check, browser workflow, log check.
// Each suite's full output goes into its own file. Then results.md lists EVERY test ID of the QA plan with
// pass / fail / not run, date, tester and defect link, and bugs.md has a ready-to-paste GitHub issue for each failure.
// The manual tests (UI-01 to UI-04) stay "NOT RUN" until you record them in manual_results.csv, see docs/qa/MANUAL_TESTS.md.
//
// It refuses to run with uncommitted changes (evidence must belong to an exact commit) unless you pass --allow-dirty.
// Needs: PHP (this), the database from Database/config.local.php, and for some suites Python with
// tests/requirements.txt (contract, matrix), tests/requirements-browser.txt + `playwright install chromium` (browser),
// and Newman (`npm install -g newman`). A suite whose tool is missing is listed as NOT RUN with the reason.
// Exit code: 0 = no suite failed, 1 = at least one failed, 2 = it could not start.

$root = dirname(__DIR__);
chdir($root);

const API_PORT = 8080;      // the suites and the CORS list expect these two ports
const CLIENT_PORT = 5500;

$opts = getopt('', ['out:', 'only:', 'skip:', 'allow-dirty', 'report-only:', 'python:', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php bin/qa-run.php [--only a,b] [--skip a,b] [--out DIR] [--python PATH] [--allow-dirty]\n"
        . "       php bin/qa-run.php --report-only docs/qa/<run>\n"
        . "Suites: baseline consumer newman_b1 newman contract matrix composite rollback concurrency edge migration pages logcheck\n";
    exit(0);
}

// ---------------------------------------------------------------------------------------
// which suites cover which test ID of docs/QA_PLAN.md
// ---------------------------------------------------------------------------------------

const COVERS = [
    'REG-01' => ['baseline', 'newman_b1'], 'REG-02' => ['baseline', 'newman_b1'], 'REG-03' => ['baseline', 'newman_b1'],
    'REG-04' => ['edge'], 'REG-05' => ['newman', 'consumer'], 'REG-06' => ['consumer', 'newman'], 'REG-07' => ['consumer'], 'REG-08' => ['newman'],
    'SEC-01' => ['contract', 'sql'], 'SEC-02' => ['consumer', 'newman'], 'SEC-03' => ['consumer', 'sql'], 'SEC-04' => ['baseline', 'contract'],
    'SEC-05' => ['consumer', 'newman'], 'SEC-06' => ['consumer', 'newman'], 'SEC-07' => ['consumer', 'newman'], 'SEC-08' => ['consumer', 'newman'],
    'SEC-09' => ['consumer'], 'SEC-10' => ['consumer'], 'SEC-11' => ['consumer', 'newman'], 'SEC-12' => ['consumer', 'newman'],
    'SEC-13' => ['consumer', 'newman'], 'SEC-14' => ['consumer', 'newman'], 'SEC-15' => ['consumer', 'newman'], 'SEC-16' => ['consumer', 'newman'],
    'REP-01' => ['matrix', 'consumer'], 'REP-02' => ['matrix'], 'REP-03' => ['matrix'], 'REP-04' => ['matrix', 'consumer'],
    'REP-05' => ['matrix', 'consumer'], 'REP-06' => ['matrix', 'consumer'], 'REP-07' => ['contract', 'matrix'], 'REP-08' => ['edge'],
    'INT-01' => ['consumer', 'concurrency'], 'INT-02' => ['consumer', 'concurrency'], 'INT-03' => ['concurrency'], 'INT-04' => ['rollback'],
    'INT-05' => ['rollback'], 'INT-06' => ['rollback'], 'INT-07' => ['migration'], 'INT-08' => ['rollback'],
    'COM-01' => ['consumer', 'newman', 'composite'], 'COM-02' => ['newman'], 'COM-03' => ['composite'], 'COM-04' => ['composite'],
    'COM-05' => ['composite'], 'COM-06' => ['composite'],
    'LOG-01' => ['consumer', 'logcheck'], 'LOG-02' => ['logcheck'], 'LOG-03' => ['logcheck'], 'LOG-04' => ['logcheck'],
    'UI-05' => ['consumer'], 'UI-06' => ['pages'],
];
// done by a person, with a screenshot; the suites listed here only SUPPORT the manual result
const MANUAL = ['UI-01' => ['pages'], 'UI-02' => ['pages'], 'UI-03' => ['pages'], 'UI-04' => ['newman']];

// ---------------------------------------------------------------------------------------
// helpers
// ---------------------------------------------------------------------------------------

function q(string ...$parts): string
{
    return implode(' ', array_map('escapeshellarg', $parts));
}

function out(string $line = ''): void
{
    echo $line, "\n";
}

// runs a shell command, appending its output to $file; returns [exit code, seconds]
function capture(string $command, string $file, array $env = [], int $timeout = 900): array
{
    $start = microtime(true);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open($command . ' >> ' . escapeshellarg($file) . ' 2>&1', [0 => ['file', $null, 'r']], $pipes, getcwd(), array_merge(getenv(), $env));
    if (!is_resource($proc)) {
        return [127, 0.0];
    }
    while (true) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $code = $status['exitcode'];
            break;
        }
        if (microtime(true) - $start > $timeout) {
            proc_terminate($proc);
            file_put_contents($file, "\n[qa-run] stopped after {$timeout} seconds\n", FILE_APPEND);
            $code = -1;
            break;
        }
        usleep(100_000);
    }
    proc_close($proc);
    return [(int) $code, microtime(true) - $start];
}

function sh(string $command): string
{
    $lines = [];
    @exec($command . ' 2>&1', $lines, $code);
    return trim(implode("\n", $lines));
}

function lastLine(string $file): string
{
    $lines = array_values(array_filter(array_map('trim', is_file($file) ? file($file) : []), fn ($l) => $l !== ''));
    return $lines ? mb_substr((string) end($lines), 0, 110) : '';
}

function portOpen(int $port): bool
{
    // "localhost" is IPv6 (::1) on many Macs and IPv4 elsewhere: look at both
    foreach (['127.0.0.1', '[::1]'] as $host) {
        $s = @fsockopen($host, $port, $errno, $errstr, 0.3);
        if ($s) {
            fclose($s);
            return true;
        }
    }
    return false;
}

function startServer(string $docroot, int $port, bool $workers): mixed
{
    $env = array_merge(getenv(), $workers && PHP_OS_FAMILY !== 'Windows' ? ['PHP_CLI_SERVER_WORKERS' => '8'] : []);
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $proc = proc_open([PHP_BINARY, '-S', "localhost:{$port}", '-t', $docroot], [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, getcwd(), $env);
    for ($i = 0; $i < 60; $i++) {
        if (portOpen($port)) {
            return $proc;
        }
        usleep(100_000);
    }
    return null;
}

function stopServer(mixed $proc, int $port): void
{
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        @exec('pkill -f ' . escapeshellarg("localhost:{$port}") . ' 2>/dev/null');   // the worker processes of a parallel server
    }
}

function findPython(string $root, ?string $given): ?string
{
    $candidates = array_values(array_filter([$given, getenv('QA_PYTHON') ?: null, $root . '/.venv/bin/python', $root . '/.venv/Scripts/python.exe', 'python3', 'python']));
    foreach ($candidates as $c) {
        if (str_contains($c, '/') || str_contains($c, '\\')) {
            if (!is_file($c)) {
                continue;
            }
        }
        $v = sh(q($c) . ' -c "import sys; print(sys.version_info[0])"');
        if ($v === '3') {
            return $c;
        }
    }
    return null;
}

function pyHas(string $py, string $module): bool
{
    @exec(q($py) . ' -c ' . escapeshellarg("import {$module}") . ' 2>&1', $o, $code);
    return $code === 0;
}

function findNewman(): ?string
{
    foreach (['newman', 'npx --no-install newman'] as $c) {
        @exec($c . ' --version 2>&1', $o, $code);
        if ($code === 0 && $o !== []) {
            return $c;
        }
    }
    return null;
}

// ---------------------------------------------------------------------------------------
// the report (results.md, bugs.md): also used by --report-only
// ---------------------------------------------------------------------------------------

function planTests(string $root): array
{
    $tests = [];
    foreach (file($root . '/docs/QA_PLAN.md') ?: [] as $line) {
        if (preg_match('/^\| ([A-Z]{2,3}-\d{2}) \| (.+) \| ([^|]+) \| ([AM])\b/', $line, $m)) {
            $parts = explode(' | ', $m[2], 2);
            $tests[$m[1]] = ['test' => trim($m[2]), 'type' => $m[4]];
        }
    }
    return $tests;
}

function manualResults(string $dir): array
{
    $file = $dir . '/manual_results.csv';
    $results = [];
    if (!is_file($file)) {
        return $results;
    }
    $h = fopen($file, 'r');
    $header = fgetcsv($h, 0, ',', '"', '');
    while (($row = fgetcsv($h, 0, ',', '"', '')) !== false) {
        if ($header && count($row) >= count($header) && trim($row[0]) !== '') {
            $r = array_combine($header, array_slice($row, 0, count($header)));
            $results[trim($r['id'])] = $r;
        }
    }
    fclose($h);
    return $results;
}

function statusOf(array $keys, array $suites): string
{
    $state = 'PASS';
    foreach ($keys as $k) {
        $s = $suites[$k]['status'] ?? 'NOT RUN';
        if ($s === 'FAIL') {
            return 'FAIL';
        }
        if ($s !== 'PASS') {
            $state = 'NOT RUN';
        }
    }
    return $keys === [] ? 'NOT RUN' : $state;
}

function report(string $dir, string $root): array
{
    $summary = json_decode((string) file_get_contents($dir . '/summary.json'), true);
    $suites = [];
    foreach ($summary['suites'] as $s) {
        $suites[$s['key']] = $s;
    }
    $env = $summary['environment'];
    $plan = planTests($root);
    $manual = manualResults($dir);
    $counts = ['PASS' => 0, 'FAIL' => 0, 'NOT RUN' => 0];

    $rows = [];
    foreach ($plan as $id => $t) {
        $isManual = isset(MANUAL[$id]);
        if ($isManual) {
            $m = $manual[$id] ?? null;
            $result = $m ? strtoupper(trim($m['result'])) : 'NOT RUN';
            $result = in_array($result, ['PASS', 'FAIL'], true) ? $result : 'NOT RUN';
            $by = 'manual' . (MANUAL[$id] ? ' (+ ' . implode(', ', MANUAL[$id]) . ')' : '');
            $tester = $m['tester'] ?? '';
            $date = $m['date'] ?? '';
            $defect = $m['defect'] ?? '';
            $note = $m['note'] ?? '';
        } else {
            $keys = COVERS[$id] ?? [];
            $result = statusOf($keys, $suites);
            $by = $keys ? implode(', ', $keys) : 'NOT MAPPED';
            $tester = $result === 'NOT RUN' ? '' : $summary['tester'];
            $date = $result === 'NOT RUN' ? '' : $summary['date'];
            $defect = '';
            $note = '';
        }
        $counts[$result]++;
        $label = preg_replace('/\s+/', ' ', str_replace('|', '/', $t['test']));
        $rows[] = sprintf('| %s | %s | %s | **%s** | %s | %s | %s | %s |', $id, mb_strimwidth($label, 0, 90, '...'), $by, $result, $date, $tester, $defect ?: ($result === 'FAIL' ? '(open an issue: see bugs.md)' : ''), str_replace('|', '/', $note));
    }

    $md = "# QA results\n\n"
        . "| | |\n|---|---|\n"
        . "| **Commit tested** | `{$env['commit']}` ({$env['subject']}) on branch `{$env['branch']}` |\n"
        . "| **Date** | {$summary['date']} |\n| **Tester** | {$summary['tester']} |\n"
        . "| **Data** | fresh seed before every suite (`php bin/db-reset.php`) |\n"
        . "| **Environment** | see [environment.txt](environment.txt) |\n"
        . "| **Tree** | " . ($env['dirty'] ? '**NOT CLEAN: results do not belong to an exact commit**' : 'clean') . " |\n\n"
        . "**{$counts['PASS']} passed, {$counts['FAIL']} failed, {$counts['NOT RUN']} not run** (of " . count($plan) . " test IDs in docs/QA_PLAN.md)\n\n"
        . "## Suites\n\n| Suite | Result | Time | Last line of its output | Evidence |\n|---|---|---|---|---|\n";
    foreach ($summary['suites'] as $s) {
        $files = implode(', ', array_map(fn ($f) => "[{$f}]({$f})", $s['files']));
        $md .= sprintf("| %s | **%s** | %s | %s | %s |\n", $s['label'], $s['status'], $s['seconds'] !== null ? $s['seconds'] . ' s' : '', str_replace('|', '/', $s['summary'] ?: ($s['reason'] ?? '')), $files);
    }
    $md .= "\n## Every test of the QA plan\n\n| ID | Test | Verified by | Result | Date | Tester | Defect | Note |\n|---|---|---|---|---|---|---|---|\n" . implode("\n", $rows) . "\n";
    file_put_contents($dir . '/results.md', $md);

    // a ready-to-paste GitHub issue for each failed suite
    $bugs = "# Bugs to open\n\nOne issue per failure (QA plan section 6: label `bug`, title starts with the test ID). Delete this file when none is left.\n";
    $any = false;
    foreach ($summary['suites'] as $s) {
        if ($s['status'] !== 'FAIL') {
            continue;
        }
        $any = true;
        $ids = array_keys(array_filter(COVERS, fn ($keys) => in_array($s['key'], $keys, true)));
        $tail = '';
        foreach ($s['files'] as $f) {
            if (is_file($dir . '/' . $f) && str_ends_with($f, '.txt')) {
                $lines = array_values(array_filter(file($dir . '/' . $f, FILE_IGNORE_NEW_LINES), fn ($l) => str_contains($l, '[FAIL]') || str_contains($l, 'FAIL ')));
                $tail .= implode("\n", array_slice($lines, 0, 12));
                break;
            }
        }
        $bugs .= "\n---\n\n**Title:** `" . ($ids[0] ?? strtoupper($s['key'])) . ": {$s['label']} fails on a fresh seed`\n\n**Severity:** (High: security hole, data loss, 500 / Medium: wrong status or data / Low: message or UI)\n\n"
            . "**Covers:** " . ($ids ? implode(', ', $ids) : '-') . "\n\n**Steps:** `php bin/db-reset.php`, then `{$s['command']}`\n\n**Expected:** every check passes (exit code 0)\n\n"
            . "**Actual:** exit code {$s['exit']}; " . ($s['summary'] ?: 'see the evidence file') . "\n\n```\n{$tail}\n```\n\n**Request ID:** (copy one from the output above, search logs/app.log)\n\n**Commit tested:** `{$env['commit']}`\n";
    }
    foreach ($manual as $id => $m) {
        if (strtoupper(trim($m['result'])) === 'FAIL' && trim($m['defect'] ?? '') === '') {
            $any = true;
            $bugs .= "\n---\n\n**Title:** `{$id}: " . ($plan[$id]['test'] ?? '') . " fails`\n\n**Steps / actual:** {$m['note']}\n\n**Commit tested:** `{$env['commit']}`\n";
        }
    }
    if (!$any) {
        $bugs .= "\nNo failures: nothing to open.\n";
    }
    file_put_contents($dir . '/bugs.md', $bugs);
    return $counts;
}

// ---------------------------------------------------------------------------------------
// --report-only
// ---------------------------------------------------------------------------------------

if (isset($opts['report-only'])) {
    $dir = rtrim((string) $opts['report-only'], '/\\');
    if (!is_file($dir . '/summary.json')) {
        fwrite(STDERR, "{$dir}/summary.json not found: run php bin/qa-run.php first.\n");
        exit(2);
    }
    $counts = report($dir, $root);
    out("results.md rebuilt: {$counts['PASS']} passed, {$counts['FAIL']} failed, {$counts['NOT RUN']} not run");
    exit($counts['FAIL'] > 0 ? 1 : 0);
}

// ---------------------------------------------------------------------------------------
// before the run: commit, clean tree, ports, tools
// ---------------------------------------------------------------------------------------

if (!is_file($root . '/Database/config.local.php')) {
    fwrite(STDERR, "Database/config.local.php is missing: copy Database/config.example.php to it first.\n");
    exit(2);
}
$commit = sh('git rev-parse HEAD');
if (!preg_match('/^[0-9a-f]{40}$/', $commit)) {
    fwrite(STDERR, "This folder is not a git repository, so the evidence cannot name a commit.\n");
    exit(2);
}
$dirty = sh('git status --porcelain --untracked-files=no') !== '';
if ($dirty && !isset($opts['allow-dirty'])) {
    fwrite(STDERR, "There are uncommitted changes:\n" . sh('git status --short --untracked-files=no') . "\n\nQA evidence must belong to an exact commit. Commit or stash them (or pass --allow-dirty, and the results say so).\n");
    exit(2);
}
foreach ([API_PORT => 'composer start', CLIENT_PORT => 'composer client'] as $port => $what) {
    if (portOpen($port)) {
        fwrite(STDERR, "Port {$port} is already in use. Stop `{$what}` first: this script starts its own servers.\n");
        exit(2);
    }
}

$short = substr($commit, 0, 7);
$dir = rtrim((string) ($opts['out'] ?? "docs/qa/" . date('Y-m-d') . "_{$short}"), '/\\');
if (is_file($dir . '/summary.json') && !isset($opts['only'])) {
    fwrite(STDERR, "{$dir} already holds a run. Pick another --out or delete it.\n");
    exit(2);
}
if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
    fwrite(STDERR, "Could not create {$dir}\n");
    exit(2);
}
$dir = realpath($dir);

$php = PHP_BINARY;
$python = findPython($root, $opts['python'] ?? null);
$newman = findNewman();
$tester = sh('git config user.name') ?: (getenv('USER') ?: getenv('USERNAME') ?: 'unknown');
$only = isset($opts['only']) ? array_map('trim', explode(',', (string) $opts['only'])) : null;
$skip = isset($opts['skip']) ? array_map('trim', explode(',', (string) $opts['skip'])) : [];

// environment.txt
require_once $root . '/Database/db.php';
$dbVersion = '?';
try {
    $dbVersion = (string) db_connect()->query('SELECT VERSION()')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, "Could not connect to the database ({$e->getMessage()}). Is MariaDB / MySQL running?\n");
    exit(2);
}
$environment = [
    'commit' => $commit, 'branch' => sh('git rev-parse --abbrev-ref HEAD'), 'subject' => sh('git log -1 --format=%s'), 'dirty' => $dirty,
];
file_put_contents($dir . '/environment.txt', implode("\n", [
    'Commit:    ' . $commit . ' (' . $environment['subject'] . ')',
    'Branch:    ' . $environment['branch'],
    'Tree:      ' . ($dirty ? 'NOT CLEAN' : 'clean'),
    'Date:      ' . date('c'),
    'Tester:    ' . $tester,
    'OS:        ' . php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
    'PHP:       ' . PHP_VERSION,
    'Database:  ' . $dbVersion,
    'Python:    ' . ($python ? sh(q($python) . ' --version') : 'not found'),
    'Newman:    ' . ($newman ? sh($newman . ' --version') : 'not found'),
    'Node:      ' . sh('node --version'),
    'Browser:   ' . ($python && pyHas($python, 'playwright') ? 'Playwright ' . sh(q($python) . ' -m playwright --version') : 'Playwright not installed'),
    'Servers:   php -S localhost:' . API_PORT . ' (' . (PHP_OS_FAMILY === 'Windows' ? 'one worker' : '8 workers') . '), php -S localhost:' . CLIENT_PORT,
    '',
]));

out("QA run at commit {$short} ({$environment['subject']})");
out("Evidence goes to " . str_replace($root . '/', '', $dir));
if ($dirty) {
    out('WARNING: uncommitted changes (--allow-dirty): the results will say so.');
}

$api = startServer($root . '/public', API_PORT, true);
$client = startServer($root . '/client', CLIENT_PORT, false);
if ($api === null || $client === null) {
    stopServer($api, API_PORT);
    stopServer($client, CLIENT_PORT);
    fwrite(STDERR, "Could not start the servers on ports " . API_PORT . ' and ' . CLIENT_PORT . ".\n");
    exit(2);
}
register_shutdown_function(function () use (&$api, &$client) {
    stopServer($api, API_PORT);
    stopServer($client, CLIENT_PORT);
});

capture(q($php, 'tests/log_check.php', '--clear'), $dir . '/reset.log');

function resetDb(string $php, string $dir): bool
{
    [$code] = capture(q($php, 'bin/db-reset.php'), $dir . '/reset.log');
    return $code === 0;
}

// ---------------------------------------------------------------------------------------
// the suites
// ---------------------------------------------------------------------------------------

$results = [];

// records one suite: runs $body (returns [exit code, seconds, files, command]) or notes why it could not run
function suite(string $key, string $label, callable $body, ?string $notRunReason = null): void
{
    global $results, $only, $skip, $dir;
    if (($only !== null && !in_array($key, $only, true)) || in_array($key, $skip, true)) {
        return;
    }
    $entry = ['key' => $key, 'label' => $label, 'status' => 'NOT RUN', 'exit' => null, 'seconds' => null, 'summary' => '', 'files' => [], 'command' => '', 'reason' => $notRunReason];
    if ($notRunReason === null) {
        fwrite(STDOUT, sprintf('  %-34s ', $label));
        [$code, $seconds, $files, $command, $summaryFile] = $body();
        $entry['exit'] = $code;
        $entry['seconds'] = round($seconds, 1);
        $entry['files'] = $files;
        $entry['command'] = $command;
        $entry['summary'] = lastLine($dir . '/' . $summaryFile);
        // exit 2 = the suite could not start (missing history, privilege, tool): not a failure, but not evidence either
        $entry['status'] = $code === 0 ? 'PASS' : ($code === 2 ? 'NOT RUN' : 'FAIL');
        if ($code === 2) {
            $entry['reason'] = 'could not start, see ' . ($files[0] ?? 'its output file');
        }
        out($entry['status'] . '  ' . $entry['summary']);
    } else {
        out(sprintf('  %-34s NOT RUN  %s', $label, $notRunReason));
    }
    $results[$key] = $entry;
}

// plain suite: reset, run one command, keep its output in $file
$plain = function (string $key, string $label, array|string $command, string $file, array $env = [], bool $reset = true, ?string $skipReason = null) use ($php, $dir) {
    suite($key, $label, function () use ($command, $file, $env, $reset, $php, $dir) {
        if ($reset && !resetDb($php, $dir)) {
            return [1, 0.0, [$file], 'php bin/db-reset.php', $file];
        }
        @unlink($dir . '/' . $file);
        $cmd = is_array($command) ? q(...$command) : $command;
        [$code, $seconds] = capture($cmd, $dir . '/' . $file, $env);
        return [$code, $seconds, [$file], trim(preg_replace('#' . preg_quote(PHP_BINARY, '#') . '#', 'php', $cmd)), $file];
    }, $skipReason);
};

out("\nRunning (fresh seed before each suite):");

$plain('baseline', 'Baseline: seed data, Build 1 GETs', [$php, 'tests/qa_baseline.php'], 'qa_baseline.txt');

// consumer, then the SQL row checks against the seed state
suite('consumer', 'PHP consumer (sections 1-8)', function () use ($php, $dir) {
    resetDb($php, $dir);
    capture(q($php, 'tests/sql_checks.php', '--snapshot', $dir . '/seed_snapshot.json'), $dir . '/sql_row_checks.txt');
    @unlink($dir . '/consumer.txt');
    [$code, $seconds] = capture(q($php, 'bin/consumer.php'), $dir . '/consumer.txt');
    return [$code, $seconds, ['consumer.txt'], 'php bin/consumer.php', 'consumer.txt'];
});
suite('sql', 'SQL row checks (after consumer, after contract)', function () use ($php, $dir, &$results) {
    // part 1: the database is back to the seed state after the consumer; part 2 runs after the contract check
    $file = $dir . '/sql_row_checks.txt';
    file_put_contents($file, "== after bin/consumer.php ==\n", FILE_APPEND);
    [$code, $seconds] = is_file($dir . '/seed_snapshot.json')
        ? capture(q($php, 'tests/sql_checks.php', '--compare', $dir . '/seed_snapshot.json'), $file)
        : [1, 0.0];
    return [$code, $seconds, ['sql_row_checks.txt'], 'php tests/sql_checks.php --compare seed_snapshot.json', 'sql_row_checks.txt'];
});
// the consumer left the database in its final state: the "sql" suite above looked at it before anything else ran

$newmanReason = $newman === null ? 'Newman is not installed (npm install -g newman)' : null;
$folderName = '1. Build 1 regression (item GET, list GET)';
$collection = 'docs/CineCritique.postman_collection.json';
$plain('newman_b1', 'Newman: Build 1 GETs only', $newman ? $newman . ' run ' . $collection . ' --folder ' . escapeshellarg($folderName) . ' --color off --reporters cli,json --reporter-json-export ' . escapeshellarg($dir . '/newman_build1_report.json') : '', 'newman_build1.txt', [], true, $newmanReason);
$plain('newman', 'Newman: whole collection', $newman ? $newman . ' run ' . $collection . ' --color off --reporters cli,json --reporter-json-export ' . escapeshellarg($dir . '/newman_report.json') : '', 'newman.txt', [], true, $newmanReason);
foreach (['newman_b1' => 'newman_build1_report.json', 'newman' => 'newman_report.json'] as $key => $report) {
    if (isset($results[$key]) && is_file($dir . '/' . $report)) {
        $stats = json_decode((string) file_get_contents($dir . '/' . $report), true)['run']['stats'] ?? [];
        $results[$key]['summary'] = sprintf('%d requests, %d assertions, %d failed', $stats['requests']['total'] ?? 0, $stats['assertions']['total'] ?? 0, $stats['assertions']['failed'] ?? 0);
        $results[$key]['files'][] = $report;
    }
}

$pyReason = $python === null ? 'Python 3 not found (activate the .venv or pass --python)' : null;
$contractReason = $pyReason ?? (!pyHas((string) $python, 'openapi_core') ? 'openapi-core is not installed (pip install -r tests/requirements.txt)' : null);
$plain('contract', 'Contract check (OpenAPI)', [$python ?? 'python', 'tests/contract_check.py'], 'contract_check.txt', [], true, $contractReason);
// the contract check registers a new account: check its password hash and the tokens in the database now
if (isset($results['contract'])) {
    $file = $dir . '/sql_row_checks.txt';
    file_put_contents($file, "\n== after tests/contract_check.py (registers contract_user) ==\n", FILE_APPEND);
    [$code] = capture(q($php, 'tests/sql_checks.php', '--credentials'), $file);
    if ($code !== 0 && isset($results['sql'])) {
        $results['sql']['status'] = 'FAIL';
        $results['sql']['summary'] = 'a credentials check failed after the contract check, see sql_row_checks.txt';
    }
}

if ($contractReason === null) {   // format_matrix needs its output folder before it starts
    @mkdir($dir . '/format_matrix', 0775, true);
}
$plain('matrix', 'Format matrix (JSON / XML / YAML)', [$python ?? 'python', 'tests/format_matrix.py', '--out', $dir . '/format_matrix'], 'format_matrix.txt', [], true, $contractReason);
if (isset($results['matrix']) && is_dir($dir . '/format_matrix')) {
    $results['matrix']['files'][] = 'format_matrix/format_matrix.md';
}

$plain('composite', 'Composite check (fake TMDB)', [$php, 'tests/composite_check.php'], 'composite_check.txt');
$plain('rollback', 'Rollback check (forced failures)', [$php, 'tests/rollback_check.php', '--evidence=' . $dir . '/rollback_check.md'], 'rollback_check.txt');
if (isset($results['rollback'])) {
    $results['rollback']['files'][] = 'rollback_check.md';
}
$plain('concurrency', 'Concurrency check (parallel requests)', [$php, 'tests/concurrency_check.php'], 'concurrency_check.txt');
$plain('edge', 'Edge checks (empty database, database down)', [$php, 'tests/edge_checks.php'], 'edge_checks.txt', [], false);
$plain('migration', 'Migration check (002 and 003 twice)', [$php, 'tests/migration_check.php'], 'migration_check.txt', [], false);

$browserReason = $pyReason ?? (!pyHas((string) $python, 'playwright') ? 'Playwright is not installed (pip install -r tests/requirements-browser.txt; playwright install chromium)' : null);
$plain('pages', 'Browser workflow (pages + dashboard)', [$python ?? 'python', 'tests/pages_workflow.py', '--screenshots', $dir . '/screenshots'], 'pages_workflow.txt', [], true, $browserReason);
if (isset($results['pages']) && is_dir($dir . '/screenshots')) {
    $results['pages']['files'][] = 'screenshots/';
}

// last: the log must be clean after everything that ran above
$plain('logcheck', 'Safe-logging check (logs/app.log)', [$php, 'tests/log_check.php'], 'log_check.txt', [], false);

// ---------------------------------------------------------------------------------------
// save and report
// ---------------------------------------------------------------------------------------

$ordered = [];
foreach (['baseline', 'consumer', 'sql', 'newman_b1', 'newman', 'contract', 'matrix', 'composite', 'rollback', 'concurrency', 'edge', 'migration', 'pages', 'logcheck'] as $k) {
    if (isset($results[$k])) {
        $ordered[] = $results[$k];
    }
}
file_put_contents($dir . '/summary.json', json_encode([
    'date' => date('Y-m-d'), 'tester' => $tester, 'environment' => $environment, 'suites' => $ordered,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
@unlink($dir . '/seed_snapshot.json');
$counts = report($dir, $root);

$failed = array_filter($ordered, fn ($s) => $s['status'] === 'FAIL');
$notRun = array_filter($ordered, fn ($s) => $s['status'] === 'NOT RUN');
out("\nTest IDs: {$counts['PASS']} passed, {$counts['FAIL']} failed, {$counts['NOT RUN']} not run (the manual ones UI-01 to UI-04 until you record them)");
out('Results:  ' . str_replace($root . '/', '', $dir) . '/results.md');
if ($failed) {
    out('FAILED:   ' . implode(', ', array_column($failed, 'label')) . '  -> bugs.md has an issue draft for each');
}
if ($notRun) {
    out('NOT RUN: ' . implode(', ', array_column($notRun, 'label')));
}
exit($failed ? 1 : 0);
