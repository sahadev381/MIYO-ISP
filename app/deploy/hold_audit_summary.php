<?php
/**
 * deploy/hold_audit_summary.php — counts only, for the on_hold anomaly.
 *
 * A real hold (user_view.php HOLD action) sets expiry = +10 years, stores
 * hold_date + hold_expiry_snapshot, and inserts radcheck Auth-Type := Reject.
 * Rows with on_hold=1 but a normal/past expiry and no Reject row are leaking
 * free service, because cron_block_expired.php and the RADIUS EXPIRED-pool
 * query both skip on_hold = 1.
 */
require '/var/www/html/isp-system/config.php';

function one(mysqli $c, string $sql): int {
    $r = $c->query($sql);
    if (!$r) { echo "  SQL ERROR: {$c->error}\n"; return -1; }
    return (int)($r->fetch_row()[0] ?? 0);
}

echo "=== on_hold population ===\n";
printf("  on_hold = 1 total                     %d\n",
    one($conn, "SELECT COUNT(*) FROM customers WHERE COALESCE(on_hold,0)=1"));

echo "\n=== how a real hold looks (expiry pushed +10y) ===\n";
printf("  on_hold AND expiry > today+5y         %d\n",
    one($conn, "SELECT COUNT(*) FROM customers WHERE COALESCE(on_hold,0)=1 AND expiry > DATE_ADD(CURDATE(), INTERVAL 5 YEAR)"));
printf("  on_hold AND has Auth-Type=Reject      %d\n",
    one($conn, "SELECT COUNT(*) FROM customers c WHERE COALESCE(c.on_hold,0)=1
                AND EXISTS (SELECT 1 FROM radcheck rc WHERE rc.username=c.username
                            AND rc.attribute='Auth-Type' AND rc.value='Reject')"));

echo "\n=== anomalies (on_hold but not actually held) ===\n";
$anom = "COALESCE(c.on_hold,0)=1
         AND c.expiry <= DATE_ADD(CURDATE(), INTERVAL 5 YEAR)
         AND NOT EXISTS (SELECT 1 FROM radcheck rc WHERE rc.username=c.username
                         AND rc.attribute='Auth-Type' AND rc.value='Reject')";
printf("  anomaly total                         %d\n", one($conn, "SELECT COUNT(*) FROM customers c WHERE $anom"));
printf("  ... of which expiry <= today          %d\n", one($conn, "SELECT COUNT(*) FROM customers c WHERE $anom AND c.expiry <= CURDATE()"));
printf("  ... of which status='inactive'        %d\n", one($conn, "SELECT COUNT(*) FROM customers c WHERE $anom AND c.status='inactive'"));
printf("  ... currently ONLINE (radacct)        %d\n",
    one($conn, "SELECT COUNT(DISTINCT c.id) FROM customers c
                JOIN radacct ra ON ra.username=c.username AND ra.acctstoptime IS NULL
                WHERE $anom"));

echo "\n=== do they currently hold a normal-pool IP? (free service check) ===\n";
$r = $conn->query("
    SELECT ra.framedipaddress ip, COUNT(*) n
    FROM customers c
    JOIN radacct ra ON ra.username=c.username AND ra.acctstoptime IS NULL
    WHERE $anom
    GROUP BY ra.framedipaddress
    ORDER BY n DESC LIMIT 8
");
if ($r && $r->num_rows) while ($x = $r->fetch_assoc())
    printf("  %-16s %d session(s)\n", $x['ip'], $x['n']);
else echo "  (none online)\n";

echo "\n=== when did hold_date get written? ===\n";
$r = $conn->query("
    SELECT hold_date, COUNT(*) n FROM customers
    WHERE COALESCE(on_hold,0)=1 GROUP BY hold_date ORDER BY n DESC LIMIT 6
");
if ($r) while ($x = $r->fetch_assoc())
    printf("  hold_date=%-12s %d\n", $x['hold_date'] ?: '(null)', $x['n']);
