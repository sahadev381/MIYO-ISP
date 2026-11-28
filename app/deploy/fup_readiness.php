<?php
/**
 * fup_readiness.php — report FUP configuration state (CLI only)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }
require_once dirname(__DIR__) . '/config.php';

function row(mysqli $c, string $label, string $sql): void
{
    $r = $c->query($sql);
    if (!$r) { echo str_pad($label, 46) . " QUERY FAILED: " . $c->error . "\n"; return; }
    $v = $r->fetch_row();
    echo str_pad($label, 46) . ' ' . ($v[0] ?? 'NULL') . "\n";
    $r->free();
}

echo "=== FUP READINESS REPORT ===\n\n";

row($conn, 'Total plans', "SELECT COUNT(*) FROM plans");
row($conn, 'Plans with any FUP limit > 0', "SELECT COUNT(*) FROM plans WHERE fup1_limit>0 OR fup2_limit>0 OR fup3_limit>0");
row($conn, 'Total customers', "SELECT COUNT(*) FROM customers");
row($conn, 'Active customers', "SELECT COUNT(*) FROM customers WHERE status='active'");
row($conn, 'Active customers on FUP plans', "
    SELECT COUNT(*) FROM customers c JOIN plans p ON c.plan_id=p.id
    WHERE c.status='active' AND (p.fup1_limit>0 OR p.fup2_limit>0 OR p.fup3_limit>0)");
row($conn, 'Customers with orphan plan_id', "
    SELECT COUNT(*) FROM customers c LEFT JOIN plans p ON c.plan_id=p.id WHERE p.id IS NULL");
row($conn, 'user_usage rows', "SELECT COUNT(*) FROM user_usage");

echo "\n--- fup_reset distribution ---\n";
$r = $conn->query("SELECT COALESCE(fup_reset,'(null)') AS r, COUNT(*) c FROM plans GROUP BY fup_reset ORDER BY c DESC");
if ($r) { while ($x = $r->fetch_assoc()) printf("  %-12s %d\n", $x['r'], $x['c']); $r->free(); }

echo "\n--- sample plans (first 8) ---\n";
$r = $conn->query("SELECT id,name,speed,fup_reset,fup1_limit,fup1_speed,fup2_limit,fup2_speed,fup3_limit,fup3_speed FROM plans ORDER BY id LIMIT 8");
if ($r) {
    printf("  %-4s %-22s %-12s %-8s %-9s %-9s %-9s\n", 'id','name','speed','reset','fup1_lim','fup2_lim','fup3_lim');
    while ($x = $r->fetch_assoc()) {
        printf("  %-4s %-22s %-12s %-8s %-9s %-9s %-9s\n",
            $x['id'], substr((string)$x['name'],0,22), (string)$x['speed'],
            (string)$x['fup_reset'], (string)$x['fup1_limit'], (string)$x['fup2_limit'], (string)$x['fup3_limit']);
    }
    $r->free();
}

echo "\n--- customers per plan (top 6) ---\n";
$r = $conn->query("SELECT p.id, p.name, COUNT(c.id) n FROM plans p LEFT JOIN customers c ON c.plan_id=p.id GROUP BY p.id,p.name ORDER BY n DESC LIMIT 6");
if ($r) { while ($x = $r->fetch_assoc()) printf("  plan %-4s %-24s %d customers\n", $x['id'], substr((string)$x['name'],0,24), $x['n']); $r->free(); }

echo "\nDONE\n";
