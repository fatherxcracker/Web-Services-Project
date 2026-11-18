<?php
declare(strict_types=1);

// Read-only SQL for the demo and for row checks: php bin/sql.php "SELECT COUNT(*) AS reviews FROM reviews"
// Uses Database/config.local.php (the same database as the API). Only SELECT, SHOW and DESCRIBE are accepted.

if ($argc < 2 || !preg_match('/^\s*(select|show|describe|desc)\b/i', $argv[1]) || str_contains($argv[1], ';')) {
    fwrite(STDERR, "Usage: php bin/sql.php \"SELECT ...\"   (read-only: one SELECT, SHOW or DESCRIBE statement, no semicolon)\n");
    exit(2);
}
require __DIR__ . '/../Database/db.php';

try {
    $rows = db_connect()->query($argv[1])->fetchAll();
} catch (Throwable $e) {
    fwrite(STDERR, 'SQL error: ' . ($e instanceof PDOException ? ($e->errorInfo[2] ?? 'query failed') : $e->getMessage()) . "\n");
    exit(1);
}
if ($rows === []) {
    echo "(no rows)\n";
    exit(0);
}
$cols = array_keys($rows[0]);
$width = [];
foreach ($cols as $c) {
    $width[$c] = max(mb_strlen($c), ...array_map(fn ($r) => mb_strlen((string) ($r[$c] ?? 'NULL')), $rows));
    $width[$c] = min($width[$c], 60);
}
$line = fn (array $cells) => '| ' . implode(' | ', array_map(fn ($c, $v) => str_pad(mb_strimwidth((string) $v, 0, 60, '...'), $width[$c]), $cols, $cells)) . " |\n";
echo $line($cols);
echo '|-' . implode('-|-', array_map(fn ($c) => str_repeat('-', $width[$c]), $cols)) . "-|\n";
foreach ($rows as $r) {
    echo $line(array_map(fn ($c) => $r[$c] ?? 'NULL', $cols));
}
echo count($rows) . ' row' . (count($rows) === 1 ? '' : 's') . "\n";
