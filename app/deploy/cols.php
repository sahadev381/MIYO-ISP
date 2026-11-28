<?php
require_once __DIR__ . '/../config.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$t = $argv[1] ?? 'customers';
echo "=== columns: $t ===\n";
$r = $conn->query("SHOW COLUMNS FROM `$t`");
while ($x = $r->fetch_assoc()) printf("  %-24s %-28s null=%s key=%s\n", $x['Field'], $x['Type'], $x['Null'], $x['Key']);
