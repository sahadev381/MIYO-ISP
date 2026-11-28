<?php
/**
 * probe_expired_pool.php — read-only diagnostic for the EXPIRED pool routing.
 * Usage: php deploy/probe_expired_pool.php [username]
 */
require_once __DIR__ . '/../config.php';

$u = $argv[1] ?? 'pnt_test';

echo "=== customers row: $u ===\n";
$st = $conn->prepare("SELECT username, full_name, expiry, status, blocked, plan_id,
                             connection_type, static_ip, router_nas_id, on_hold
                      FROM customers WHERE username = ?");
$st->bind_param('s', $u);
$st->execute();
$row = $st->get_result()->fetch_assoc();
if (!$row) { echo "NOT FOUND\n"; exit(1); }
foreach ($row as $k => $v) {
    printf("  %-18s %s\n", $k, $v === null ? 'NULL' : $v);
}
echo "  TODAY              " . date('Y-m-d') . "\n";
echo "  EXPIRED?           " . (($row['expiry'] && $row['expiry'] < date('Y-m-d')) ? 'YES' : 'no') . "\n";

echo "\n=== radcheck for $u ===\n";
$r = $conn->prepare("SELECT id, attribute, op, value FROM radcheck WHERE username = ? ORDER BY id");
$r->bind_param('s', $u);
$r->execute();
$rs = $r->get_result();
$n = 0;
while ($x = $rs->fetch_assoc()) { $n++; printf("  #%d %s %s %s\n", $x['id'], $x['attribute'], $x['op'], $x['value']); }
if (!$n) echo "  (none)\n";

echo "\n=== radreply for $u ===\n";
$r = $conn->prepare("SELECT id, attribute, op, value FROM radreply WHERE username = ? ORDER BY id");
$r->bind_param('s', $u);
$r->execute();
$rs = $r->get_result();
$n = 0;
while ($x = $rs->fetch_assoc()) { $n++; printf("  #%d %s %s %s\n", $x['id'], $x['attribute'], $x['op'], $x['value']); }
if (!$n) echo "  (none)\n";

echo "\n=== radusergroup for $u ===\n";
$r = $conn->prepare("SELECT id, groupname, priority FROM radusergroup WHERE username = ?");
$r->bind_param('s', $u);
$r->execute();
$rs = $r->get_result();
$n = 0;
while ($x = $rs->fetch_assoc()) { $n++; printf("  #%d group=%s prio=%s\n", $x['id'], $x['groupname'], $x['priority']); }
if (!$n) echo "  (none)\n";

echo "\n=== radgroupreply (all groups) ===\n";
$rs = $conn->query("SELECT id, groupname, attribute, op, value FROM radgroupreply ORDER BY groupname, id");
$n = 0;
while ($x = $rs->fetch_assoc()) {
    if (stripos($x['attribute'], 'Pool') !== false || stripos($x['value'], 'EXPIRED') !== false || $n < 12) {
        printf("  %-14s %-24s %s %s\n", $x['groupname'], $x['attribute'], $x['op'], $x['value']);
    }
    $n++;
}
echo "  (total radgroupreply rows: $n)\n";

echo "\n=== distinct Framed-Pool values in radreply ===\n";
$rs = $conn->query("SELECT value, COUNT(*) c FROM radreply WHERE attribute='Framed-Pool' GROUP BY value ORDER BY c DESC");
while ($x = $rs->fetch_assoc()) printf("  %-20s %d\n", $x['value'], $x['c']);

echo "\n=== radacct latest session for $u ===\n";
$r = $conn->prepare("SELECT radacctid, acctstarttime, acctstoptime, framedipaddress,
                            nasipaddress, acctterminatecause, callingstationid
                     FROM radacct WHERE username = ? ORDER BY radacctid DESC LIMIT 3");
$r->bind_param('s', $u);
$r->execute();
$rs = $r->get_result();
$n = 0;
while ($x = $rs->fetch_assoc()) {
    $n++;
    printf("  #%d start=%s stop=%s ip=%s nas=%s cause=%s mac=%s\n",
        $x['radacctid'], $x['acctstarttime'], $x['acctstoptime'] ?? 'LIVE',
        $x['framedipaddress'], $x['nasipaddress'], $x['acctterminatecause'] ?? '', $x['callingstationid']);
}
if (!$n) echo "  (no sessions)\n";

echo "\n=== nas rows ===\n";
$rs = $conn->query("SELECT id, nasname, shortname, type, description FROM nas ORDER BY id");
while ($x = $rs->fetch_assoc()) {
    printf("  #%d %-16s %-14s %-10s %s\n", $x['id'], $x['nasname'], $x['shortname'] ?? '', $x['type'] ?? '', $x['description'] ?? '');
}

echo "\n=== expired customers that are NOT blocked ===\n";
$rs = $conn->query("SELECT COUNT(*) c FROM customers
                    WHERE expiry < CURDATE() AND blocked = 0
                      AND status != 'inactive' AND (on_hold IS NULL OR on_hold = 0)");
printf("  %d\n", $rs->fetch_assoc()['c']);

echo "\n=== blocked customers count ===\n";
$rs = $conn->query("SELECT COUNT(*) c FROM customers WHERE blocked = 1");
printf("  %d\n", $rs->fetch_assoc()['c']);
