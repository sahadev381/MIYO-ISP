<?php
/** deploy/hold_static_count.php — how many on_hold anomalies are static users
 *  (the only ones cron_block_expired.php actually firewalls off). */
require '/var/www/html/isp-system/config.php';

$base = "COALESCE(c.on_hold,0)=1
         AND c.expiry <= DATE_ADD(CURDATE(), INTERVAL 5 YEAR)
         AND NOT EXISTS (SELECT 1 FROM radcheck rc WHERE rc.username=c.username
                         AND rc.attribute='Auth-Type' AND rc.value='Reject')";

$r = $conn->query("SELECT COALESCE(c.connection_type,'pppoe') t, COUNT(*) n,
                          SUM(CASE WHEN c.static_ip IS NOT NULL AND c.static_ip <> '' THEN 1 ELSE 0 END) with_ip
                   FROM customers c WHERE $base GROUP BY t");
if ($r) while ($x = $r->fetch_assoc())
    printf("  %-8s %4d  (with static_ip: %d)\n", $x['t'], $x['n'], $x['with_ip']);

echo "\n=== of the anomalies, how many are past expiry? ===\n";
$r = $conn->query("SELECT COALESCE(c.connection_type,'pppoe') t, COUNT(*) n
                   FROM customers c WHERE $base AND c.expiry <= CURDATE() GROUP BY t");
if ($r) while ($x = $r->fetch_assoc())
    printf("  %-8s %4d\n", $x['t'], $x['n']);

echo "\n=== anomalies NOT past expiry (would keep normal service) ===\n";
$r = $conn->query("SELECT username, expiry, COALESCE(connection_type,'pppoe') t
                   FROM customers c WHERE $base AND c.expiry > CURDATE()
                   ORDER BY expiry LIMIT 20");
if ($r && $r->num_rows) while ($x = $r->fetch_assoc())
    printf("  %-26s %s  %s\n", $x['username'], $x['expiry'], $x['t']);
else echo "  (none)\n";
