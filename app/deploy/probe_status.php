<?php
require_once __DIR__ . '/../config.php';
foreach (['status', 'expiry', 'on_hold', 'blocked'] as $c) {
    $r = $conn->query("SHOW COLUMNS FROM customers LIKE '$c'");
    $x = $r->fetch_assoc();
    printf("%-10s %-22s null=%s default=%s\n", $c, $x['Type'], $x['Null'], $x['Default'] ?? 'NULL');
}
echo "\n-- status distribution --\n";
$r = $conn->query("SELECT status, COUNT(*) c FROM customers GROUP BY status ORDER BY c DESC");
while ($x = $r->fetch_assoc()) printf("  %-12s %d\n", $x['status'], $x['c']);

echo "\n-- expired AND not inactive AND not on-hold (would go to EXPIRED pool) --\n";
$r = $conn->query("SELECT COUNT(*) c FROM customers
                   WHERE expiry < CURDATE() AND status <> 'inactive' AND COALESCE(on_hold,0)=0");
printf("  %d\n", $r->fetch_assoc()['c']);

echo "\n-- of those, how many have a radcheck Expiration row --\n";
$r = $conn->query("SELECT COUNT(DISTINCT rc.username) c
                   FROM customers cu JOIN radcheck rc ON rc.username = cu.username
                   WHERE rc.attribute='Expiration'
                     AND cu.expiry < CURDATE() AND cu.status <> 'inactive' AND COALESCE(cu.on_hold,0)=0");
printf("  %d\n", $r->fetch_assoc()['c']);
