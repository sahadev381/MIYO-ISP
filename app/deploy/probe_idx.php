<?php
require_once __DIR__ . '/../config.php';

echo "=== indexes on customers ===\n";
$r = $conn->query("SHOW INDEX FROM customers");
while ($x = $r->fetch_assoc()) {
    printf("  %-24s seq=%s col=%-20s unique=%s\n",
        $x['Key_name'], $x['Seq_in_index'], $x['Column_name'], $x['Non_unique'] ? 'no' : 'YES');
}

echo "\n=== EXPLAIN of the new authorize_reply_query lookup ===\n";
$sql = "SELECT 2000000000 AS id, 'x' AS username,
               'Framed-Pool' AS attribute, 'EXPIRED' AS value, ':=' AS op
        FROM customers
        WHERE username = 'pnt_test'
          AND expiry < CURDATE()
          AND status <> 'inactive'
          AND COALESCE(on_hold, 0) = 0";
$r = $conn->query("EXPLAIN " . $sql);
while ($x = $r->fetch_assoc()) {
    printf("  table=%-12s type=%-8s key=%-18s rows=%-8s extra=%s\n",
        $x['table'], $x['type'], $x['key'] ?? '-', $x['rows'] ?? '-', $x['Extra'] ?? '-');
}

echo "\n=== customers.username column definition ===\n";
$r = $conn->query("SHOW COLUMNS FROM customers LIKE 'username'");
print_r($r->fetch_assoc());
