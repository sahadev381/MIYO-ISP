<?php
/**
 * verify_expiry_rule.php — confirm the <= boundary is applied consistently.
 * Read-only.
 */
require_once __DIR__ . '/../config.php';

$q = fn($sql) => (int)$conn->query($sql)->fetch_assoc()['c'];

echo "=== boundary rule: expired when expiry <= CURDATE() ===\n";
printf("  today                     %s\n", date('Y-m-d'));

echo "\n=== buckets (must not overlap) ===\n";
$inactive = $q("SELECT COUNT(*) c FROM customers WHERE status IN ('inactive','blocked','disabled','deactivated')");
$expired  = $q("SELECT COUNT(*) c FROM customers WHERE expiry <= CURDATE() OR status='expired'");
$active   = $q("SELECT COUNT(*) c FROM customers WHERE status='active' AND (expiry IS NULL OR expiry > CURDATE())");
$total    = $q("SELECT COUNT(*) c FROM customers");
printf("  active    %6d\n", $active);
printf("  expired   %6d\n", $expired);
printf("  inactive  %6d\n", $inactive);
printf("  total     %6d\n", $total);
printf("  active+expired+inactive = %d  (may exceed total where buckets overlap)\n", $active + $expired + $inactive);

echo "\n=== expiring today (the case that was broken) ===\n";
printf("  expiry = CURDATE()        %6d\n", $q("SELECT COUNT(*) c FROM customers WHERE expiry = CURDATE()"));
printf("  of those, still status=active & blocked=0: %d\n",
    $q("SELECT COUNT(*) c FROM customers WHERE expiry = CURDATE() AND status='active' AND blocked=0"));

echo "\n=== the RADIUS predicate (must match 'expired' above) ===\n";
$routed = $q("SELECT COUNT(*) c FROM customers
              WHERE expiry <= CURDATE() AND status <> 'inactive' AND COALESCE(on_hold,0)=0");
printf("  routed to EXPIRED pool    %6d\n", $routed);

echo "\n=== expiring-in-7-days window (excludes today) ===\n";
printf("  > today and <= today+7    %6d\n",
    $q("SELECT COUNT(*) c FROM customers WHERE expiry > CURDATE() AND expiry <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)"));

echo "\n=== live sessions on the EXPIRED pool ===\n";
$r = $conn->query("SELECT username, framedipaddress, acctstarttime FROM radacct
                   WHERE acctstoptime IS NULL AND framedipaddress LIKE '10.10.10.%'");
$n = 0;
while ($x = $r->fetch_assoc()) { $n++; printf("  %-20s %-14s since %s\n", $x['username'], $x['framedipaddress'], $x['acctstarttime']); }
if (!$n) echo "  (none yet — existing sessions keep their old address until reconnect)\n";
