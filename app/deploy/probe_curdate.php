<?php
require_once __DIR__ . '/../config.php';

echo "PHP date()        : " . date('Y-m-d H:i:s') . "\n";
echo "PHP date_default_tz: " . date_default_timezone_get() . "\n";

$r = $conn->query("SELECT NOW() n, CURDATE() c, @@global.time_zone gtz, @@session.time_zone stz");
$x = $r->fetch_assoc();
echo "MySQL NOW()       : {$x['n']}\n";
echo "MySQL CURDATE()   : {$x['c']}\n";
echo "MySQL global tz   : {$x['gtz']}\n";
echo "MySQL session tz  : {$x['stz']}\n";

echo "\n-- the actual predicate for pnt_test --\n";
$r = $conn->query("SELECT username, expiry,
                          (expiry < CURDATE()) AS is_less,
                          status, on_hold,
                          IF(expiry < CURDATE() AND status <> 'inactive' AND COALESCE(on_hold,0)=0, 1, 0) AS goes_to_expired
                   FROM customers WHERE username='pnt_test'");
print_r($r->fetch_assoc());

echo "\n-- live session --\n";
$r = $conn->query("SELECT radacctid, acctstarttime, acctstoptime, framedipaddress
                   FROM radacct WHERE username='pnt_test' ORDER BY radacctid DESC LIMIT 3");
while ($x = $r->fetch_assoc()) {
    printf("  #%d start=%s stop=%s ip=%s\n", $x['radacctid'], $x['acctstarttime'], $x['acctstoptime'] ?? 'LIVE', $x['framedipaddress']);
}
