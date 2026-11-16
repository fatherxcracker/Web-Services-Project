<?php
declare(strict_types=1);

// Rebuilds the cinecritique database from scratch: Database/schema.sql, then Database/seed.sql.
// THIS DELETES ALL DATA (imported TMDB titles, new users, reviews...).
//
//   php bin/db-reset.php        (or: composer reset-db)
//
// Uses the DB_HOST / DB_USER / DB_PASS from Database/config.local.php, so it works
// without the mysql command line. Same result as importing both files in phpMyAdmin.
// Run it before the test suites: they expect the seed data (11 titles, 4 accounts, no failed logins).

$root = dirname(__DIR__);
$config = $root . '/Database/config.local.php';
if (!is_file($config)) {
    fwrite(STDERR, "Database/config.local.php is missing: copy Database/config.example.php to it first.\n");
    exit(1);
}
require $config;

try {
    // no database name: schema.sql creates cinecritique itself
    $pdo = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "Can't connect to MariaDB at " . DB_HOST . ". Is it running in WAMPoon?\n" . $e->getMessage() . "\n");
    exit(1);
}

foreach (['schema.sql', 'seed.sql'] as $file) {
    $sql = (string) file_get_contents($root . '/Database/' . $file);
    try {
        // each file is a list of statements ending in ";" (no procedures or triggers)
        foreach (splitStatements($sql) as $statement) {
            $pdo->exec($statement);
        }
    } catch (PDOException $e) {
        fwrite(STDERR, "Database/{$file} failed: " . $e->getMessage() . "\n");
        exit(1);
    }
    echo "loaded Database/{$file}\n";
}

$count = fn (string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM cinecritique.{$table}")->fetchColumn();
printf("done: %d titles, %d users, %d reviews, %d watchlist items\n",
    $count('movies'), $count('users'), $count('reviews'), $count('watchlist_items'));

// splits on ";" at the end of a statement, ignoring ";" inside quotes and "--" comments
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
