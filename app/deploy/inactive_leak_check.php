<?php
/**
 * deploy/inactive_leak_check.php — does status='inactive' actually stop service?
 *
 * The EXPIRED-pool query in queries.conf has `AND status <> 'inactive'`, so an
 * inactive customer never receives Framed-Pool=EXPIRED. Unless a
 * radcheck Auth-Type := Reject exists, they authenticate onto the NORMAL pool.
 */
require '/var/www/html/isp-system/config.php';

function one(mysqli $c, string $sql): int {
    $r = $c->query($sql);
    if (!$r) { echo "  SQL ERROR: {$c->error}\n"; return -1; }
    return (int)($r->fetch_row()[0] ?? 0);
}

echo "=== status distribution ===\n";
$r = $conn->query("SELECT status, COUNT(*) n FROM customers GROUP BY status ORDER BY n DESC");
while ($x = $r->fetch_assoc()) printf("  %-12s %d\n", $x['status'], $x['n']);

echo "\n=== inactive customers ===\n";
$inact = "c.status = 'inactive'";
printf("  total inactive                                  %d\n", one($conn, "SELECT COUNT(*) FROM customers c WHERE $inact"));
printf("  ... with a Cleartext-Password                   %d\n",
    one($conn, "SELECT COUNT(*) FROM customers c WHERE $inact AND EXISTS
                (SELECT 1 FROM radcheck rc WHERE rc.username=c.username AND rc.attribute='Cleartext-Password')"));
printf("  ... with Auth-Type Reject (properly blocked)    %d\n",
    one($conn, "SELECT COUNT(*) FROM customers c WHERE $inact AND EXISTS
                (SELECT 1 FROM radcheck rc WHERE rc.username=c.username AND rc.attribute='Auth-Type' AND rc.value='Reject')"));

$leak = "$inact
         AND EXISTS (SELECT 1 FROM radcheck rc WHERE rc.username=c.username AND rc.attribute='Cleartext-Password')
         AND NOT EXISTS (SELECT 1 FROM radcheck rc WHERE rc.username=c.username AND rc.attribute='Auth-Type' AND rc.value='Reject')";
printf("\n  LEAK (can authenticate, no reject)              %d\n", one($conn, "SELECT COUNT(*) FROM customers c WHERE $leak"));
printf("  ... of those currently ONLINE                   %d\n",
    one($conn, "SELECT COUNT(DISTINCT c.username) FROM customers c
                JOIN radacct ra ON ra.username=c.username AND ra.acctstoptime IS NULL
                WHERE $leak"));

echo "\n=== sample leaking inactive accounts ===\n";
$r = $conn->query("SELECT c.username, c.expiry, c.blocked FROM customers c WHERE $leak ORDER BY c.expiry DESC LIMIT 10");
if ($r && $r->num_rows) while ($x = $r->fetch_assoc())
    printf("  %-28s expiry=%-12s blocked=%s\n", $x['username'], $x['expiry'], $x['blocked']);
else echo "  (none)\n";
