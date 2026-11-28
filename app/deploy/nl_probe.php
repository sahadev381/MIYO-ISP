<?php
/** nl_probe.php — inspect notification_log table (CLI only) */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

$r = $conn->query("SHOW TABLES LIKE 'notification_log'");
if (!$r || $r->num_rows === 0) {
    echo "notification_log table: MISSING\n";
    exit(1);
}
echo "=== notification_log columns ===\n";
$r = $conn->query("SHOW COLUMNS FROM notification_log");
while ($x = $r->fetch_assoc()) {
    printf("  %-14s %-28s null=%-4s default=%s\n", $x['Field'], $x['Type'], $x['Null'], $x['Default'] ?? 'NULL');
}

echo "\n=== indexes ===\n";
$r = $conn->query("SHOW INDEX FROM notification_log");
while ($x = $r->fetch_assoc()) {
    printf("  %-22s non_unique=%s col=%s seq=%s\n", $x['Key_name'], $x['Non_unique'], $x['Column_name'], $x['Seq_in_index']);
}

echo "\n=== row count ===\n";
$r = $conn->query("SELECT COUNT(*) FROM notification_log");
echo '  ' . $r->fetch_row()[0] . " rows\n";

echo "\n=== status distribution ===\n";
$r = $conn->query("SELECT status, COUNT(*) c FROM notification_log GROUP BY status ORDER BY c DESC");
if ($r) { while ($x = $r->fetch_assoc()) printf("  %-12s %d\n", $x['status'] === null ? '(null)' : $x['status'], $x['c']); }

echo "\n=== event distribution ===\n";
$r = $conn->query("SELECT event, COUNT(*) c FROM notification_log GROUP BY event ORDER BY c DESC");
if ($r) { while ($x = $r->fetch_assoc()) printf("  %-16s %d\n", $x['event'] === null ? '(null)' : $x['event'], $x['c']); }

echo "\n=== channel distribution ===\n";
$r = $conn->query("SELECT channel, COUNT(*) c FROM notification_log GROUP BY channel ORDER BY c DESC");
if ($r) { while ($x = $r->fetch_assoc()) printf("  %-12s %d\n", $x['channel'] === null ? '(null)' : $x['channel'], $x['c']); }

echo "\n=== last 5 rows ===\n";
$r = $conn->query("SELECT id, username, event, channel, recipient, status, LEFT(COALESCE(detail,''),40) d, created_at FROM notification_log ORDER BY id DESC LIMIT 5");
if ($r) {
    while ($x = $r->fetch_assoc()) {
        printf("  #%-5s %-16s %-14s %-6s %-22s %-8s %s\n",
            $x['id'], substr((string)$x['username'],0,16), (string)$x['event'],
            (string)$x['channel'], substr((string)$x['recipient'],0,22),
            (string)$x['status'], (string)$x['created_at']);
    }
}
