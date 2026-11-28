<?php
/** deploy/pick_ids.php — print candidate ids for bulk-update testing. */
require '/var/www/html/isp-system/config.php';

echo "plans:\n";
$r = $conn->query("SELECT id, name, speed FROM plans ORDER BY id LIMIT 6");
while ($x = $r->fetch_assoc()) printf("  %-4s %-28s %s\n", $x['id'], $x['name'], $x['speed']);

echo "\ncustomer_types:\n";
if ($conn->query("SHOW TABLES LIKE 'customer_types'")->num_rows) {
    $r = $conn->query("SELECT id, name FROM customer_types ORDER BY id LIMIT 5");
    if ($r && $r->num_rows) while ($x = $r->fetch_assoc()) printf("  %-4s %s\n", $x['id'], $x['name']);
    else echo "  (none)\n";
} else echo "  (table missing)\n";

echo "\nbranches:\n";
$r = $conn->query("SELECT id, name FROM branches ORDER BY id LIMIT 6");
while ($x = $r->fetch_assoc()) printf("  %-4s %s\n", $x['id'], $x['name']);

echo "\nfilter q=pnt_test matches: ";
$r = $conn->query("SELECT COUNT(*) c FROM customers c
                   LEFT JOIN plans p ON c.plan_id=p.id
                   LEFT JOIN branches b ON c.branch_id=b.id
                   WHERE c.username LIKE '%pnt_test%' OR c.full_name LIKE '%pnt_test%'
                      OR c.phone LIKE '%pnt_test%' OR c.address LIKE '%pnt_test%'
                      OR c.user_code LIKE '%pnt_test%' OR p.name LIKE '%pnt_test%'
                      OR b.name LIKE '%pnt_test%'");
echo $r->fetch_assoc()['c'] . "\n";
