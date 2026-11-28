<?php
require_once __DIR__ . '/../config.php';

foreach (['auth_logs', 'login_attempts', 'activity_log'] as $t) {
    echo "=== $t ===\n";
    $r = $conn->query("SHOW TABLES LIKE '$t'");
    if (!$r || !$r->num_rows) { echo "  (missing)\n\n"; continue; }

    $r = $conn->query("SHOW COLUMNS FROM $t");
    $cols = [];
    while ($c = $r->fetch_assoc()) $cols[] = $c['Field'] . ':' . $c['Type'];
    echo "  cols: " . implode(', ', $cols) . "\n";

    $n = $conn->query("SELECT COUNT(*) c FROM $t")->fetch_assoc()['c'];
    echo "  rows: $n\n";
    if ($n) {
        $r = $conn->query("SELECT * FROM $t ORDER BY 1 DESC LIMIT 5");
        while ($x = $r->fetch_assoc()) echo "   " . json_encode($x) . "\n";
    }
    echo "\n";
}

echo "=== auth_logs event/status distribution ===\n";
$r = $conn->query("SELECT event, status, COUNT(*) c FROM auth_logs GROUP BY event, status");
while ($x = $r->fetch_assoc()) printf("  %-10s %-10s %d\n", $x['event'], $x['status'], $x['c']);

echo "\n=== login_attempts distribution ===\n";
$r = $conn->query("SELECT status, COUNT(*) c FROM login_attempts GROUP BY status");
while ($x = $r->fetch_assoc()) printf("  %-10s %d\n", $x['status'], $x['c']);

echo "\n=== other places that establish an admin session ===\n";
