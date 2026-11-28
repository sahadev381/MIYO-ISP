<?php
/**
 * deploy/exp_today_detail.php — list customers whose expiry is today, with the
 * flags cron_block_expired.php looks at, so we can explain any that survive.
 */
require '/var/www/html/isp-system/config.php';

$r = $conn->query("
    SELECT id, username, status, blocked, COALESCE(on_hold,0) on_hold,
           expiry, plan_id, branch_id
    FROM customers
    WHERE expiry = CURDATE()
    ORDER BY status, username
");
if (!$r) { echo "query failed: {$conn->error}\n"; exit(1); }

printf("%-6s %-22s %-10s %-3s %-3s %-12s\n", 'id', 'username', 'status', 'blk', 'hld', 'expiry');
$n = 0;
while ($x = $r->fetch_assoc()) {
    $n++;
    printf("%-6s %-22s %-10s %-3s %-3s %-12s\n",
        $x['id'], $x['username'], $x['status'], $x['blocked'], $x['on_hold'], $x['expiry']);
}
echo "total: $n\n";

echo "\n=== radcheck Auth-Type rejects among them ===\n";
$q = $conn->query("
    SELECT rc.username, rc.attribute, rc.value
    FROM radcheck rc
    JOIN customers c ON c.username = rc.username
    WHERE c.expiry = CURDATE() AND rc.attribute = 'Auth-Type'
");
if ($q && $q->num_rows) while ($x = $q->fetch_assoc())
    echo "  {$x['username']}  {$x['attribute']}={$x['value']}\n";
else echo "  (none)\n";

echo "\n=== cron_block.log tail ===\n";
$log = '/var/www/html/isp-system/logs/cron_block.log';
if (is_readable($log)) {
    $lines = file($log);
    foreach (array_slice($lines, -8) as $l) echo '  ' . rtrim($l) . "\n";
} else echo "  (not readable)\n";
