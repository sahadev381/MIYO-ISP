<?php
require '/var/www/html/isp-system/config.php';

$n = $conn->query("
    SELECT COUNT(*) v FROM customers c
    WHERE c.expiry <= CURDATE()
      AND c.blocked = 0
      AND c.status != 'inactive'
      AND (c.on_hold IS NULL OR c.on_hold = 0)
")->fetch_assoc()['v'];
echo "cron_block_expired would block: $n customer(s)\n";

$s1 = $conn->prepare("UPDATE customers SET blocked=1, status='blocked' WHERE username=?");
echo $s1 ? "prepare UPDATE customers: OK\n" : "prepare UPDATE customers: FAIL " . $conn->error . "\n";
$s2 = $conn->prepare("DELETE FROM radcheck WHERE username=? AND attribute='Auth-Type'");
echo $s2 ? "prepare DELETE radcheck: OK\n" : "prepare DELETE radcheck: FAIL\n";

$r = $conn->query("
    SELECT c.username, c.expiry, COALESCE(c.connection_type,'pppoe') ct
    FROM customers c
    WHERE c.expiry <= CURDATE() AND c.blocked=0 AND c.status!='inactive'
      AND (c.on_hold IS NULL OR c.on_hold=0)
    ORDER BY c.expiry LIMIT 3
");
echo "sample:\n";
while ($x = $r->fetch_assoc()) echo "  " . json_encode($x) . "\n";
