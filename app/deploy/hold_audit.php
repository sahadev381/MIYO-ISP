<?php
/**
 * deploy/hold_audit.php — find on_hold customers that are NOT in a real hold
 * state. A genuine hold (user_view.php HOLD action) sets:
 *   expiry = today + 10 years, hold_date = today, hold_expiry_snapshot = old expiry,
 *   and radcheck Auth-Type := Reject.
 * Any on_hold row missing those is a data anomaly that leaks free service,
 * because both cron_block_expired.php and the RADIUS EXPIRED-pool query skip
 * on_hold = 1.
 */
require '/var/www/html/isp-system/config.php';

echo "=== on_hold rows and whether they are a real hold ===\n";
$r = $conn->query("
    SELECT c.id, c.username, c.status, c.blocked, c.expiry,
           c.hold_date, c.hold_expiry_snapshot,
           (SELECT COUNT(*) FROM radcheck rc
             WHERE rc.username = c.username
               AND rc.attribute = 'Auth-Type' AND rc.value = 'Reject') AS has_reject,
           (SELECT COUNT(*) FROM radacct ra
             WHERE ra.username = c.username AND ra.acctstoptime IS NULL) AS live
    FROM customers c
    WHERE COALESCE(c.on_hold, 0) = 1
    ORDER BY c.expiry ASC
");
if (!$r) { echo "query failed: {$conn->error}\n"; exit(1); }

$total = 0; $bad = 0; $live_bad = 0;
printf("%-6s %-24s %-8s %-3s %-12s %-12s %-5s %-4s %s\n",
       'id','username','status','blk','expiry','hold_date','rej','live','verdict');
while ($x = $r->fetch_assoc()) {
    $total++;
    $has_snapshot = !empty($x['hold_expiry_snapshot']);
    $far_future   = strtotime($x['expiry']) > strtotime('+5 years');
    $ok = $has_snapshot && $far_future && $x['has_reject'] > 0;
    if (!$ok) {
        $bad++;
        if ($x['live'] > 0) $live_bad++;
    }
    printf("%-6s %-24s %-8s %-3s %-12s %-12s %-5s %-4s %s\n",
        $x['id'], $x['username'], $x['status'], $x['blocked'], $x['expiry'],
        $x['hold_date'] ?: '-', $x['has_reject'] ? 'Y' : 'n',
        $x['live'] ? 'ON' : '-', $ok ? 'ok' : '*** ANOMALY');
}
echo "\ntotal on_hold = $total, anomalies = $bad, of those ONLINE = $live_bad\n";

echo "\n=== anomalies that are also past expiry (free service right now) ===\n";
$q = $conn->query("
    SELECT c.username, c.expiry, c.status
    FROM customers c
    WHERE COALESCE(c.on_hold,0) = 1
      AND c.expiry <= CURDATE()
      AND c.status <> 'inactive'
");
if ($q && $q->num_rows) while ($x = $q->fetch_assoc())
    printf("  %-24s expiry=%s status=%s\n", $x['username'], $x['expiry'], $x['status']);
else echo "  (none)\n";
